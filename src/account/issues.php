<?php
// Community issues: members post issues, vote thumbs up or down, and comment.
// JSON API used by portal/issues.html. Signed-in members only.
// Posts and comments show the poster's name (from Dec 21, 2026; earlier ones stay anonymous).
// Votes show totals only. Ownership is checked with keyed hashes,
// so the page can show totals and let people change or delete their own entries.
require __DIR__ . '/_lib.php';

header('Content-Type: application/json; charset=utf-8');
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

function find_issue($d, $id) {
  foreach ($d['issues'] as $i => $x) if ($x['id'] === $id) return $i;
  return null;
}

function view($d, $m) {
  $admin = !empty($m['admin']);
  $list = [];
  foreach ($d['issues'] as $x) {
    $up = 0; $down = 0;
    foreach ($x['votes'] as $v) { if ($v > 0) $up++; elseif ($v < 0) $down++; }
    $comments = [];
    foreach ($x['comments'] as $c) {
      $comments[] = ['id' => $c['id'], 'text' => $c['text'], 'created' => $c['created'], 'name' => $c['name'] ?? null, 'mine' => $c['by'] === who($m, 'c:' . $c['id'])];
    }
    $mine = $x['by'] === who($m, 'i:' . $x['id']);
    $list[] = ['id' => $x['id'], 'title' => $x['title'], 'body' => $x['body'], 'created' => $x['created'], 'name' => $x['name'] ?? null, 'goal' => $x['goal'] ?? 'discuss', 'escalated' => $x['escalated'] ?? null, 'reviewed' => $x['reviewed'] ?? null, 'resolved' => $x['resolved'] ?? null,
      'canResolve' => $mine || $admin,
      'up' => $up, 'down' => $down, 'vote' => $x['votes'][who($m, 'v:' . $x['id'])] ?? 0,
      'mine' => $mine, 'ignored' => !empty($x['ignored'][who($m, 'x:' . $x['id'])]), 'canDelete' => $mine || $admin, 'comments' => $comments];
  }
  return ['issues' => $list, 'csrf' => csrf(), 'admin' => $admin, 'board' => !empty($m['board'])];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(view(iss_read(), $m));

// ---- Changes ----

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
    if (($d['issues'][$i]['goal'] ?? '') !== 'special') { $d['issues'][$i]['goal'] = 'special'; $d['issues'][$i]['escalated'] = date('Y-m-d'); }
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
} elseif ($action === 'resolve') {
  // The person who posted, or the site administrator, marks an issue resolved or reopens it.
  $on = !empty($_POST['v']);
  $admin = !empty($m['admin']);
  $ok = iss_update(function (&$d) use ($m, $id, $on, $admin) {
    $i = find_issue($d, $id);
    if ($i === null || (!$admin && $d['issues'][$i]['by'] !== who($m, 'i:' . $id))) return false;
    if ($on) $d['issues'][$i]['resolved'] = date('Y-m-d'); else unset($d['issues'][$i]['resolved']);
    return true;
  });
  if (!$ok) out(['error' => 'Only the person who posted an issue can mark it resolved.'], 403);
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
  $ok = iss_update(function (&$d) use ($m, $id, $v) {
    $i = find_issue($d, $id);
    if ($i === null || ($d['issues'][$i]['goal'] ?? 'discuss') === 'discuss') return false;
    $k = who($m, 'v:' . $id);
    if ($v === 0) unset($d['issues'][$i]['votes'][$k]); else $d['issues'][$i]['votes'][$k] = $v;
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
