<?php
// Community issues: members post issues, vote thumbs up or down, and comment.
// JSON API used by portal/issues.html. Signed-in members only.
// Posts and comments show the poster's name (from Dec 21, 2026; earlier ones stay anonymous).
// Votes show totals only. Ownership is checked with keyed hashes,
// so the page can show totals and let people change or delete their own entries.
require __DIR__ . '/_lib.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('X-LiteSpeed-Cache-Control: no-cache');

function out($a, $code = 200) {
  http_response_code($code);
  echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

$m = current_member();
if (!$m) out(['error' => 'Please sign in again.'], 401);
if (is_limited($m)) out(['error' => 'Not available on this account.'], 403);

// ---- Storage (its own file and lock, next to members.json) ----

function iss_empty() { return ['issues' => []]; }

function iss_read() {
  $f = data_dir() . '/issues.json';
  if (!is_file($f)) return iss_empty();
  $d = json_decode((string) file_get_contents($f), true);
  return is_array($d) ? $d + iss_empty() : iss_empty();
}

function iss_update(callable $fn) {
  $dir = data_dir();
  $lock = fopen("$dir/issues.lock", 'c');
  flock($lock, LOCK_EX);
  $d = iss_read();
  $r = $fn($d);
  $tmp = "$dir/issues.json." . bin2hex(random_bytes(4));
  file_put_contents($tmp, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  @chmod($tmp, 0600);
  rename($tmp, "$dir/issues.json");
  flock($lock, LOCK_UN);
  fclose($lock);
  return $r;
}

// A per-site secret, so stored hashes can't be matched to members from the file alone.
function iss_key() {
  $f = data_dir() . '/issues.key';
  if (!is_file($f)) { @file_put_contents($f, bin2hex(random_bytes(32))); @chmod($f, 0600); }
  return (string) file_get_contents($f);
}

function who($member, $scope) { return hash_hmac('sha256', $member['id'] . '|' . $scope, iss_key()); }

function text_block($s, $max) {
  $s = str_replace(["\r\n", "\r"], "\n", (string) $s);
  $s = preg_replace("/[ \t]+/u", ' ', $s);
  $s = preg_replace("/\n{3,}/u", "\n\n", $s);
  return mb_substr(trim($s), 0, $max);
}

// What the person posting is looking for. The person who posted can later escalate to a special meeting.
const GOALS = ['discuss', 'advice', 'agenda', 'special'];

// Set by the person who posted (or the administrator). A status never sends anything to the EACA Board.
const STATUSES = ['discussion' => 'Open for discussion', 'gathering' => 'Gathering support', 'submitted' => 'Submitted to the board',
  'awaiting' => 'Awaiting response', 'review' => 'Under review', 'resolved' => 'Resolved', 'closed' => 'Closed without resolution'];
const CLOSED = ['resolved', 'closed'];
const FILE_MAX = 6 * 1024 * 1024;
const FILES_PER_ISSUE = 5;

function status_of($x) {
  if (!empty($x['status'])) return $x['status'];
  if (!empty($x['resolved'])) return 'resolved';
  return in_array($x['goal'] ?? '', ['agenda', 'special'], true) ? 'gathering' : 'discussion';
}

function last_activity($x) {
  $d = [$x['created'], $x['active'] ?? '', $x['escalated'] ?? '', $x['reviewed'] ?? '', $x['resolved'] ?? ''];
  foreach (array_merge($x['comments'], $x['updates'] ?? []) as $c) $d[] = $c['created'];
  return max($d);
}

// How many different homes have a thumbs up. Votes are stored under coded identifiers,
// so each active member's code is checked against them. Only the count leaves the server.
function homes_up($x, $members) {
  $homes = [];
  foreach ($members as $mm) {
    if (($mm['status'] ?? '') !== 'active' || empty($mm['unit'])) continue;
    if (($x['votes'][who($mm, 'v:' . $x['id'])] ?? 0) > 0) $homes[$mm['unit']] = 1;
  }
  return count($homes);
}

// Homes willing to call a special meeting: thumbs up given after being told names are shared.
function backers($x, $members) {
  $ids = array_values($x['backers'] ?? []);
  $list = [];
  foreach ($members as $mm) if (in_array($mm['id'], $ids, true) && ($mm['status'] ?? '') === 'active' && !empty($mm['unit'])) $list[$mm['id']] = ['unit' => $mm['unit'], 'name' => display_name($mm)];
  return $list;
}

function file_dir() {
  $d = data_dir() . '/issue-files';
  if (!is_dir($d)) @mkdir($d, 0700, true);
  return $d;
}
function drop_file($f) { @unlink(file_dir() . '/' . basename($f['file'])); }

// Saves a photo or PDF. Photos are redrawn, which removes location and camera details.
function save_upload($u) {
  if (!$u || ($u['error'] ?? 1) !== UPLOAD_ERR_OK || $u['size'] > FILE_MAX || !is_uploaded_file($u['tmp_name'])) return ['error' => 'The file didn’t upload. Photos and PDFs up to 6 MB work.'];
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($u['tmp_name']);
  $fid = new_id();
  if ($mime === 'application/pdf') {
    if (!move_uploaded_file($u['tmp_name'], file_dir() . "/$fid.pdf")) return ['error' => 'The file couldn’t be saved.'];
    $ext = 'pdf';
  } elseif (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    $info = @getimagesize($u['tmp_name']);
    if (!$info || $info[0] * $info[1] > 40000000) return ['error' => 'That photo is too large. Try a smaller one.'];
    $img = @imagecreatefromstring((string) file_get_contents($u['tmp_name']));
    if (!$img) return ['error' => 'That photo couldn’t be read.'];
    $turn = [3 => 180, 6 => 270, 8 => 90][$mime === 'image/jpeg' && function_exists('exif_read_data') ? (int) (@exif_read_data($u['tmp_name'])['Orientation'] ?? 1) : 1] ?? 0;
    if ($turn) $img = imagerotate($img, $turn, 0);
    if (max(imagesx($img), imagesy($img)) > 2000) $img = imagescale($img, (int) round(imagesx($img) * 2000 / max(imagesx($img), imagesy($img))));
    if (!imagejpeg($img, file_dir() . "/$fid.jpg", 85)) return ['error' => 'The file couldn’t be saved.'];
    $ext = 'jpg';
  } else return ['error' => 'Attach a photo (JPEG, PNG or WebP) or a PDF.'];
  @chmod(file_dir() . "/$fid.$ext", 0600);
  $name = clean(pathinfo((string) $u['name'], PATHINFO_FILENAME), 60);
  return ['id' => $fid, 'file' => "$fid.$ext", 'name' => ($name !== '' ? $name : 'Attachment') . ".$ext", 'created' => date('Y-m-d')];
}

function find_issue($d, $id) {
  foreach ($d['issues'] as $i => $x) if ($x['id'] === $id) return $i;
  return null;
}

function view($d, $m) {
  $admin = !empty($m['admin']);
  $list = [];
  $members = db_read()['members'];
  foreach ($d['issues'] as $x) {
    $up = 0; $down = 0;
    foreach ($x['votes'] as $v) { if ($v > 0) $up++; elseif ($v < 0) $down++; }
    $comments = [];
    foreach ($x['comments'] as $c) {
      $comments[] = ['id' => $c['id'], 'text' => $c['text'], 'created' => $c['created'], 'name' => $c['name'] ?? null, 'mine' => $c['by'] === who($m, 'c:' . $c['id'])];
    }
    $mine = $x['by'] === who($m, 'i:' . $x['id']);
    $back = ($x['goal'] ?? '') === 'special' ? backers($x, $members) : [];
    $willing = count(array_unique(array_column($back, 'unit')));
    $list[] = ['id' => $x['id'], 'title' => $x['title'], 'body' => $x['body'], 'created' => $x['created'], 'name' => $x['name'] ?? null, 'goal' => $x['goal'] ?? 'discuss', 'escalated' => $x['escalated'] ?? null, 'reviewed' => $x['reviewed'] ?? null, 'resolved' => $x['resolved'] ?? null,
      'canManage' => $mine || $admin,
      // Names go only to people who are themselves on the list, once 4 homes are.
      'backing' => isset($back[$m['id']]), 'backers' => $willing >= 4 && isset($back[$m['id']]) ? array_column($back, 'name') : [],
      'status' => status_of($x), 'active' => last_activity($x), 'homes' => homes_up($x, $members), 'summary' => $x['summary'] ?? '',
      'updates' => $x['updates'] ?? [],
      'files' => array_map(function ($f) { return ['id' => $f['id'], 'name' => $f['name']]; }, $x['files'] ?? []),
      'up' => $up, 'down' => $down, 'vote' => $x['votes'][who($m, 'v:' . $x['id'])] ?? 0,
      'mine' => $mine, 'ignored' => !empty($x['ignored'][who($m, 'x:' . $x['id'])]), 'canDelete' => $mine || $admin, 'comments' => $comments];
  }
  return ['issues' => $list, 'statuses' => STATUSES, 'csrf' => csrf(), 'admin' => $admin, 'board' => !empty($m['board'])];
}

// An attached file. Only signed-in members can open it.
if (isset($_GET['file'])) {
  foreach (iss_read()['issues'] as $x) foreach ($x['files'] ?? [] as $f) {
    if ($f['id'] !== (string) $_GET['file'] || !is_file($path = file_dir() . '/' . basename($f['file']))) continue;
    header('Content-Type: ' . (substr($path, -4) === '.pdf' ? 'application/pdf' : 'image/jpeg'));
    header('Cache-Control: private, no-store');
    header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode($f['name']));
    readfile($path);
    exit;
  }
  out(['error' => 'That file is no longer here.'], 404);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(view(iss_read(), $m));

// ---- Changes ----

if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) out(['error' => 'That file is too large. Photos and PDFs up to 6 MB work.'], 413);
if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'])) out(['error' => 'This page expired. Reload it and try again.'], 400);

$action = (string) ($_POST['action'] ?? '');
$id = (string) ($_POST['id'] ?? '');

if ($action === 'create') {
  $title = clean($_POST['title'] ?? '', 120);
  $body = text_block($_POST['body'] ?? '', 2000);
  $goal = in_array($_POST['goal'] ?? '', GOALS, true) ? $_POST['goal'] : 'discuss';
  if ($title === '' || $body === '') out(['error' => 'Add a title and an explanation.'], 422);
  if (throttled('issue:' . $m['id'], 5, 86400)) out(['error' => 'You can post up to 5 issues a day. Please try again tomorrow.'], 429);
  db_update(function (&$db) use ($m) { throttle_add($db, 'issue:' . $m['id'], 86400); });
  iss_update(function (&$d) use ($m, $title, $body, $goal) {
    $nid = new_id();
    $d['issues'][] = ['id' => $nid, 'title' => $title, 'body' => $body, 'goal' => $goal, 'name' => display_name($m), 'created' => date('Y-m-d'), 'by' => who($m, 'i:' . $nid), 'votes' => [], 'comments' => []];
  });
} elseif ($action === 'escalate') {
  $ok = iss_update(function (&$d) use ($m, $id) {
    $i = find_issue($d, $id);
    if ($i === null || $d['issues'][$i]['by'] !== who($m, 'i:' . $id)) return false;
    if (($d['issues'][$i]['goal'] ?? '') !== 'special') { $d['issues'][$i]['goal'] = 'special'; $d['issues'][$i]['escalated'] = date('Y-m-d'); if (status_of($d['issues'][$i]) === 'discussion') $d['issues'][$i]['status'] = 'gathering'; }
    return true;
  });
  if (!$ok) out(['error' => 'Only the person who posted an issue can escalate it.'], 403);
} elseif ($action === 'review') {
  // EACA Board members mark an agenda request reviewed, or undo it.
  if (empty($m['board'])) out(['error' => 'Only EACA Board members can mark agenda requests reviewed.'], 403);
  $on = !empty($_POST['v']);
  $ok = iss_update(function (&$d) use ($id, $on) {
    $i = find_issue($d, $id);
    if ($i === null || ($d['issues'][$i]['goal'] ?? '') !== 'agenda') return false;
    if ($on) $d['issues'][$i]['reviewed'] = date('Y-m-d'); else unset($d['issues'][$i]['reviewed']);
    return true;
  });
  if (!$ok) out(['error' => 'That agenda request no longer exists.'], 404);
} elseif (in_array($action, ['status', 'progress', 'attach', 'unattach'], true)) {
  // Only the person who posted, or the site administrator.
  $admin = !empty($m['admin']);
  $i = find_issue($now = iss_read(), $id);
  if ($i === null) out(['error' => 'That issue no longer exists.'], 404);
  if (!$admin && $now['issues'][$i]['by'] !== who($m, 'i:' . $id)) out(['error' => 'Only the person who posted an issue can update it.'], 403);
  $text = text_block($_POST['text'] ?? '', 1000);
  $new = null;
  if ($action === 'status') {
    $status = (string) ($_POST['status'] ?? '');
    if (!isset(STATUSES[$status])) out(['error' => 'Choose a status.'], 422);
    if (in_array($status, CLOSED, true) && $text === '') out(['error' => 'Before closing, say how the issue was resolved, or why it wasn’t.'], 422);
  } elseif ($action === 'progress' && $text === '') {
    out(['error' => 'Write the update first.'], 422);
  } elseif ($action === 'attach') {
    if (count($now['issues'][$i]['files'] ?? []) >= FILES_PER_ISSUE) out(['error' => 'An issue can have up to 5 attachments.'], 422);
    $new = save_upload($_FILES['file'] ?? null);
    if (isset($new['error'])) out($new, 422);
  }
  iss_update(function (&$d) use ($m, $id, $action, $text, $new) {
    $i = find_issue($d, $id);
    if ($i === null) return false;
    $x = &$d['issues'][$i];
    $x['active'] = date('Y-m-d');
    if ($action === 'status') {
      $status = $_POST['status'];
      if (in_array($status, CLOSED, true)) { $x['resolved'] = date('Y-m-d'); $x['summary'] = $text; } else unset($x['resolved'], $x['summary']);
      if ($status !== status_of($x) || empty($x['status'])) $x['updates'][] = ['id' => new_id(), 'text' => 'Status: ' . STATUSES[$status] . (in_array($status, CLOSED, true) ? "\n" . $text : ''), 'name' => display_name($m), 'created' => date('Y-m-d')];
      $x['status'] = $status;
    } elseif ($action === 'progress') {
      $x['updates'][] = ['id' => new_id(), 'text' => $text, 'name' => display_name($m), 'created' => date('Y-m-d')];
    } elseif ($action === 'attach') {
      $x['files'][] = $new;
    } else {
      foreach ($x['files'] ?? [] as $j => $f) if ($f['id'] === (string) ($_POST['fid'] ?? '')) { drop_file($f); array_splice($x['files'], $j, 1); break; }
    }
    return true;
  });
} elseif ($action === 'ignore') {
  // Hides an issue for this member only, on every device. Stored under a coded identifier.
  $on = !empty($_POST['v']);
  $ok = iss_update(function (&$d) use ($m, $id, $on) {
    $i = find_issue($d, $id);
    if ($i === null) return false;
    $k = who($m, 'x:' . $id);
    if ($on) $d['issues'][$i]['ignored'][$k] = 1; else unset($d['issues'][$i]['ignored'][$k]);
    return true;
  });
  if (!$ok) out(['error' => 'That issue no longer exists.'], 404);
} elseif ($action === 'vote') {
  $v = (int) ($_POST['v'] ?? 0);
  if (!in_array($v, [-1, 0, 1], true)) out(['error' => 'Invalid vote.'], 422);
  $share = !empty($_POST['share']);
  $ok = iss_update(function (&$d) use ($m, $id, $v, $share) {
    $i = find_issue($d, $id);
    if ($i === null || ($d['issues'][$i]['goal'] ?? 'discuss') === 'discuss') return false;
    $k = who($m, 'v:' . $id);
    if ($v === 0) unset($d['issues'][$i]['votes'][$k]); else $d['issues'][$i]['votes'][$k] = $v;
    if ($v === 1 && $share && ($d['issues'][$i]['goal'] ?? '') === 'special') $d['issues'][$i]['backers'][$k] = $m['id'];
    else unset($d['issues'][$i]['backers'][$k]);
    return true;
  });
  if (!$ok) out(['error' => 'Discussion posts don’t take votes.'], 404);
} elseif ($action === 'comment') {
  $text = text_block($_POST['text'] ?? '', 1000);
  if ($text === '') out(['error' => 'Write a comment first.'], 422);
  if (throttled('comment:' . $m['id'], 30, 86400)) out(['error' => 'You can post up to 30 comments a day. Please try again tomorrow.'], 429);
  db_update(function (&$db) use ($m) { throttle_add($db, 'comment:' . $m['id'], 86400); });
  $ok = iss_update(function (&$d) use ($m, $id, $text) {
    $i = find_issue($d, $id);
    if ($i === null) return false;
    $cid = new_id();
    $d['issues'][$i]['comments'][] = ['id' => $cid, 'text' => $text, 'name' => display_name($m), 'created' => date('Y-m-d'), 'by' => who($m, 'c:' . $cid)];
    return true;
  });
  if (!$ok) out(['error' => 'That issue no longer exists.'], 404);
} elseif ($action === 'delete') {
  $cid = (string) ($_POST['cid'] ?? '');
  $admin = !empty($m['admin']);
  $ok = iss_update(function (&$d) use ($m, $id, $cid, $admin) {
    $i = find_issue($d, $id);
    if ($i === null) return false;
    if ($cid === '') {
      if (!$admin && $d['issues'][$i]['by'] !== who($m, 'i:' . $id)) return false;
      foreach ($d['issues'][$i]['files'] ?? [] as $f) drop_file($f);
      array_splice($d['issues'], $i, 1);
      return true;
    }
    foreach ($d['issues'][$i]['comments'] as $j => $c) {
      if ($c['id'] !== $cid) continue;
      if (!$admin && $c['by'] !== who($m, 'c:' . $cid)) return false;
      array_splice($d['issues'][$i]['comments'], $j, 1);
      return true;
    }
    return false;
  });
  if (!$ok) out(['error' => 'That could not be deleted.'], 403);
} else {
  out(['error' => 'Unknown action.'], 400);
}

out(view(iss_read(), $m));
