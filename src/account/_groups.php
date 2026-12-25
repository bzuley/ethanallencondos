<?php
// Shared code for committees and surveys. Not a page: .htaccess refuses files starting with "_".
//
// Committees: the EACA Board creates them and chooses members from portal accounts.
// Each has a conversation and a document collection, open only to its members and EACA Board members.
// Other owners see each committee's name, purpose and members.
//
// Surveys: the EACA Board writes and sends them. Each owner answers once. Answers are stored
// apart from the list of who answered, in no particular order, so results show totals only.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

date_default_timezone_set('America/New_York');

function is_board_member($m) { return !empty($m['board']); }

function grp_read($name, $empty) {
  $f = data_dir() . "/$name.json";
  $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
  return is_array($d) ? $d + $empty : $empty;
}

function grp_update($name, $empty, callable $fn) {
  $dir = data_dir();
  $lock = fopen("$dir/$name.lock", 'c');
  flock($lock, LOCK_EX);
  $d = grp_read($name, $empty);
  $r = $fn($d);
  $tmp = "$dir/$name.json." . bin2hex(random_bytes(4));
  file_put_contents($tmp, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  @chmod($tmp, 0600);
  rename($tmp, "$dir/$name.json");
  flock($lock, LOCK_UN);
  fclose($lock);
  return $r;
}

// ---- Committees ----

function com_read() { return grp_read('committees', ['committees' => []]); }
function com_update(callable $fn) { return grp_update('committees', ['committees' => []], $fn); }

function find_committee($d, $id) {
  foreach ($d['committees'] as $i => $c) if ($c['id'] === $id) return $i;
  return null;
}

function com_member($c, $m) { return in_array($m['id'], $c['members'] ?? [], true); }
function com_can_see($c, $m) { return com_member($c, $m) || is_board_member($m); }

function com_dir($cid) {
  $d = data_dir() . '/committee-files/' . preg_replace('/[^a-f0-9]/', '', $cid);
  if (!is_dir($d)) @mkdir($d, 0700, true);
  return $d;
}

// Messages posted since this member last opened the committee.
function com_unread($c, $m) {
  $seen = $c['seen'][$m['id']] ?? 0;
  $n = 0;
  foreach ($c['messages'] ?? [] as $x) if (($x['n'] ?? 0) > $seen && $x['m'] !== $m['id']) $n++;
  return $n;
}

// Files a committee may keep: documents, spreadsheets, slides, images and plain text.
const COM_TYPES = ['pdf' => 'application/pdf', 'doc' => 'application/msword',
  'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
  'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp',
  'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/csv; charset=utf-8'];
const COM_MAX = 10 * 1024 * 1024;

// ---- Surveys ----

function srv_read() { return grp_read('surveys', ['surveys' => []]); }
function srv_update(callable $fn) { return grp_update('surveys', ['surveys' => []], $fn); }

function find_survey($d, $id) {
  foreach ($d['surveys'] as $i => $s) if ($s['id'] === $id) return $i;
  return null;
}

// Who answered is kept as coded identifiers, so the list can't be read as names.
function srv_key() {
  $f = data_dir() . '/surveys.key';
  if (!is_file($f)) { @file_put_contents($f, bin2hex(random_bytes(32))); @chmod($f, 0600); }
  return (string) file_get_contents($f);
}
function srv_who($m, $sid) { return hash_hmac('sha256', $m['id'] . '|' . $sid, srv_key()); }
function srv_answered($s, $m) { return in_array(srv_who($m, $s['id']), $s['responded'] ?? [], true); }

// Which surveys a member sees. The EACA Board sees all. Owners see open surveys, and closed ones only if
// their account had started before the survey closed.
function srv_shows($s, $m) {
  if (is_board_member($m)) return true;
  if ($s['status'] === 'open') return true;
  return $s['status'] === 'closed' && ($s['closed'] ?? $s['deadline']) >= strtotime($m['joined'] ?? $m['created'] ?? '2000-01-01');
}

// Closes surveys past their deadline. Returns true if any changed.
function srv_close_due(&$d) {
  $changed = false;
  foreach ($d['surveys'] as &$s) if ($s['status'] === 'open' && !empty($s['deadline']) && time() >= $s['deadline']) { $s['status'] = 'closed'; $s['closed'] = $s['deadline']; $changed = true; }
  return $changed;
}
function srv_load() {
  $d = srv_read();
  foreach ($d['surveys'] as $s) if ($s['status'] === 'open' && !empty($s['deadline']) && time() >= $s['deadline']) return srv_update(function (&$d) { srv_close_due($d); return $d; });
  return $d;
}

// Push to one member if they chose that kind of notification.
function notify_member($m, $cat, $title, $body, $url) {
  if (!function_exists('push_send') || !in_array($cat, member_cats($m), true)) return;
  try { push_send($cat, $title, $body, $url, $m['id']); } catch (Throwable $e) {}
}
