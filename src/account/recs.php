<?php
// Homeowner recommendations: members share a provider, vote thumbs up or down, and comment.
// JSON API used by portal/directory.html. Signed-in members only, not restricted accounts.
// Names show on recommendations and comments. Votes show totals only.
// Members submit a provider, a thumbs up or down and their experience. Recommendations and comments
// show to others only after an administrator approves them. The administrator adds company details.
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

function rec_read() {
  $f = data_dir() . '/recs.json';
  $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
  return is_array($d) ? $d + ['recs' => []] : ['recs' => []];
}

function rec_update(callable $fn) {
  $dir = data_dir();
  $lock = fopen("$dir/recs.lock", 'c');
  flock($lock, LOCK_EX);
  $d = rec_read();
  $r = $fn($d);
  $tmp = "$dir/recs.json." . bin2hex(random_bytes(4));
  file_put_contents($tmp, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  @chmod($tmp, 0600);
  rename($tmp, "$dir/recs.json");
  flock($lock, LOCK_UN);
  fclose($lock);
  return $r;
}

function text_block($s, $max) {
  $s = str_replace(["\r\n", "\r"], "\n", (string) $s);
  $s = preg_replace("/[ \t]+/u", ' ', $s);
  $s = preg_replace("/\n{3,}/u", "\n\n", $s);
  return mb_substr(trim($s), 0, $max);
}

function find_rec($d, $id) {
  foreach ($d['recs'] as $i => $x) if ($x['id'] === $id) return $i;
  return null;
}

function view($d, $m) {
  $admin = !empty($m['admin']);
  $list = [];
  foreach ($d['recs'] as $x) {
    $mine = $x['by'] === $m['id'];
    $pending = !empty($x['pending']);
    if ($pending && !$admin && !$mine) continue;
    $comments = [];
    foreach ($x['comments'] as $c) {
      $own = $c['by'] === $m['id'];
      if (!empty($c['pending']) && !$admin && !$own) continue;
      $comments[] = ['id' => $c['id'], 'text' => $c['text'], 'created' => $c['created'], 'name' => $c['name'], 'mine' => $own, 'pending' => !empty($c['pending'])];
    }
    $list[] = ['id' => $x['id'], 'provider' => $x['provider'], 'service' => $x['service'] ?? '', 'phone' => $x['phone'] ?? '', 'web' => $x['web'] ?? '', 'body' => $x['body'], 'created' => $x['created'], 'name' => $x['name'], 'pending' => $pending,
      'up' => count(array_filter($x['votes'], function ($v) { return $v > 0; })), 'down' => count(array_filter($x['votes'], function ($v) { return $v < 0; })),
      'vote' => $x['votes'][$m['id']] ?? 0, 'mine' => $mine, 'canDelete' => $mine || $admin, 'comments' => $comments];
  }
  return ['recs' => $list, 'csrf' => csrf(), 'admin' => $admin];
}

// Tells the administrators something is waiting. The email carries no member text.
function ask_approval($m) {
  if (!empty($m['admin'])) return;
  mail_admins('A recommendation is waiting for approval', display_name($m) . " posted in Homeowner recommendations.\n\nReview it here:\n" . abs_url(portal_url('directory.html#recommendations')));
}

function limit($m, $kind, $max, $error) {
  if (throttled("$kind:" . $m['id'], $max, 86400)) out(['error' => $error], 429);
  db_update(function (&$db) use ($m, $kind) { throttle_add($db, "$kind:" . $m['id'], 86400); });
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') out(view(rec_read(), $m));

if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'])) out(['error' => 'This page expired. Reload it and try again.'], 400);

$action = (string) ($_POST['action'] ?? '');
$id = (string) ($_POST['id'] ?? '');

if ($action === 'create') {
  $provider = clean($_POST['provider'] ?? '', 120);
  $body = text_block($_POST['body'] ?? '', 1500);
  $v = (int) ($_POST['v'] ?? 0);
  if ($provider === '' || $body === '' || !in_array($v, [-1, 1], true)) out(['error' => 'Add the provider, a thumbs up or down and your experience.'], 422);
  limit($m, 'rec', 10, 'You can add up to 10 recommendations a day. Please try again tomorrow.');
  rec_update(function (&$d) use ($m, $provider, $body, $v) {
    $d['recs'][] = ['id' => new_id(), 'provider' => $provider, 'service' => '', 'phone' => '', 'web' => '', 'body' => $body, 'name' => display_name($m), 'created' => date('Y-m-d'), 'by' => $m['id'], 'pending' => empty($m['admin']), 'votes' => [$m['id'] => $v], 'comments' => []];
  });
  ask_approval($m);
} elseif ($action === 'approve') {
  if (empty($m['admin'])) out(['error' => 'Only the administrator can approve.'], 403);
  $cid = (string) ($_POST['cid'] ?? '');
  $ok = rec_update(function (&$d) use ($id, $cid) {
    $i = find_rec($d, $id);
    if ($i === null) return false;
    if ($cid === '') { $d['recs'][$i]['pending'] = false; return true; }
    foreach ($d['recs'][$i]['comments'] as $j => $c) if ($c['id'] === $cid) { $d['recs'][$i]['comments'][$j]['pending'] = false; return true; }
    return false;
  });
  if (!$ok) out(['error' => 'That is no longer there.'], 404);
} elseif ($action === 'details') {
  if (empty($m['admin'])) out(['error' => 'Only the administrator can add company details.'], 403);
  $provider = clean($_POST['provider'] ?? '', 120);
  $service = clean($_POST['service'] ?? '', 60);
  $phone = clean($_POST['phone'] ?? '', 30);
  $web = clean($_POST['web'] ?? '', 200);
  if ($provider === '') out(['error' => 'Add the provider.'], 422);
  if ($web !== '' && !preg_match('#^https?://#i', $web)) $web = "https://$web";
  if ($web !== '' && !filter_var($web, FILTER_VALIDATE_URL)) out(['error' => 'Check the website address.'], 422);
  $ok = rec_update(function (&$d) use ($id, $provider, $service, $phone, $web) {
    $i = find_rec($d, $id);
    if ($i === null) return false;
    $d['recs'][$i] = array_merge($d['recs'][$i], ['provider' => $provider, 'service' => $service, 'phone' => $phone, 'web' => $web]);
    return true;
  });
  if (!$ok) out(['error' => 'That recommendation no longer exists.'], 404);
} elseif ($action === 'vote') {
  $v = (int) ($_POST['v'] ?? 0);
  if (!in_array($v, [-1, 0, 1], true)) out(['error' => 'Invalid vote.'], 422);
  $ok = rec_update(function (&$d) use ($m, $id, $v) {
    $i = find_rec($d, $id);
    if ($i === null || !empty($d['recs'][$i]['pending'])) return false;
    if ($v === 0) unset($d['recs'][$i]['votes'][$m['id']]); else $d['recs'][$i]['votes'][$m['id']] = $v;
    return true;
  });
  if (!$ok) out(['error' => 'That recommendation no longer exists.'], 404);
} elseif ($action === 'comment') {
  $text = text_block($_POST['text'] ?? '', 1000);
  if ($text === '') out(['error' => 'Write a comment first.'], 422);
  limit($m, 'comment', 30, 'You can post up to 30 comments a day. Please try again tomorrow.');
  $ok = rec_update(function (&$d) use ($m, $id, $text) {
    $i = find_rec($d, $id);
    if ($i === null || !empty($d['recs'][$i]['pending'])) return false;
    $d['recs'][$i]['comments'][] = ['id' => new_id(), 'text' => $text, 'name' => display_name($m), 'created' => date('Y-m-d'), 'by' => $m['id'], 'pending' => empty($m['admin'])];
    return true;
  });
  if (!$ok) out(['error' => 'That recommendation no longer exists.'], 404);
  ask_approval($m);
} elseif ($action === 'delete') {
  $cid = (string) ($_POST['cid'] ?? '');
  $admin = !empty($m['admin']);
  $ok = rec_update(function (&$d) use ($m, $id, $cid, $admin) {
    $i = find_rec($d, $id);
    if ($i === null) return false;
    if ($cid === '') {
      if (!$admin && $d['recs'][$i]['by'] !== $m['id']) return false;
      array_splice($d['recs'], $i, 1);
      return true;
    }
    foreach ($d['recs'][$i]['comments'] as $j => $c) {
      if ($c['id'] !== $cid) continue;
      if (!$admin && $c['by'] !== $m['id']) return false;
      array_splice($d['recs'][$i]['comments'], $j, 1);
      return true;
    }
    return false;
  });
  if (!$ok) out(['error' => 'That could not be deleted.'], 403);
} else {
  out(['error' => 'Unknown action.'], 400);
}

out(view(rec_read(), $m));
