<?php
// Shared code for member accounts (sign-in, requests, password links, admin).
// Not a page: .htaccess refuses requests for files starting with "_".
//
// Member records live in a folder OUTSIDE the website (next to the document root),
// so they can never be downloaded and are untouched by deploys. Passwords are stored
// only as password_hash() hashes; emailed links carry one-time tokens stored as hashes.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

const SITE_HOST = 'ethanallencondos.org';
const ADMIN_EMAIL = 'admin@ethanallencondos.org';
const MIN_PASSWORD = 10;

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');

// The 19 Ethan Allen Condominium homes.
const UNITS = ['1002A', '1002B', '1003A', '1003B', '1003C', '1003D', '1004A', '1004B', '1110', '1111A', '1111B', '1112A', '1112B', '1113A', '1113B', '1114A', '1114B', '1115A', '1115B'];
function display_name($m) {
  $f = explode(' ', trim((string) ($m['name'] ?? '')))[0];
  $u = (string) ($m['unit'] ?? '');
  return $u === '' ? $f : "$f $u";
}
// Sign-in username: first name plus home, like Mary1113B. Spaces and letter case don't matter.
function username($m) { return str_replace(' ', '', display_name($m)); }
function norm_user($u) { return strtolower(preg_replace('/\s+/u', '', (string) $u)); }
function unit_label($u) { return $u . ' Ethan Allen Avenue'; }
function unit_options($sel = '', $blank = 'Choose your home') { $o = '<option value="">' . h($blank) . '</option>'; foreach (UNITS as $u) $o .= '<option value="' . $u . '"' . ($sel === $u ? ' selected' : '') . '>' . h(unit_label($u)) . '</option>'; return $o; }

function dev() { return (bool) getenv('EAC_DEV'); }
function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

// ---- Storage -------------------------------------------------------------------

function data_dir() {
  static $dir = null;
  if ($dir !== null) return $dir;
  $dir = getenv('EAC_DATA_DIR') ?: dirname(rtrim($_SERVER['DOCUMENT_ROOT'], '/')) . '/.ethanallencondos-members';
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
    // Fallback: a blocked folder inside the site (only if the home folder is not writable).
    $dir = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/.members-data';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    if (!is_file("$dir/.htaccess")) @file_put_contents("$dir/.htaccess", "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
  }
  return $dir;
}

function db_empty() { return ['members' => [], 'tokens' => [], 'throttle' => []]; }

function db_read() {
  $f = data_dir() . '/members.json';
  if (!is_file($f)) return db_empty();
  $d = json_decode((string) file_get_contents($f), true);
  return is_array($d) ? $d + db_empty() : db_empty();
}

// Runs $fn(&$db) under an exclusive lock and saves the result atomically.
function db_update(callable $fn) {
  $dir = data_dir();
  $lock = fopen("$dir/members.lock", 'c');
  flock($lock, LOCK_EX);
  $db = db_read();
  $now = time();
  $db['tokens'] = array_values(array_filter($db['tokens'], function ($t) use ($now) { return $t['exp'] > $now; }));
  foreach ($db['throttle'] as $k => $t) if ($t['t'] < $now - 86400) unset($db['throttle'][$k]);
  $result = $fn($db);
  $tmp = "$dir/members.json." . bin2hex(random_bytes(4));
  file_put_contents($tmp, json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  @chmod($tmp, 0600);
  rename($tmp, "$dir/members.json");
  flock($lock, LOCK_UN);
  fclose($lock);
  return $result;
}

function find_member($db, $field, $value) {
  foreach ($db['members'] as $i => $m) if ($m[$field] === $value) return $i;
  return null;
}

function norm_email($e) { return strtolower(trim((string) $e)); }
function valid_email($e) { return strlen($e) <= 200 && filter_var($e, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n]/', $e); }
function clean($s, $max) { return mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $s)), 0, $max); }
function new_id() { return bin2hex(random_bytes(8)); }

// ---- One-time links ------------------------------------------------------------

// Returns the raw token for the emailed link; only its hash is stored.
function make_token(&$db, $memberId, $purpose, $ttl) {
  $db['tokens'] = array_values(array_filter($db['tokens'], function ($t) use ($memberId) { return $t['m'] !== $memberId; }));
  $raw = bin2hex(random_bytes(24));
  $db['tokens'][] = ['h' => hash('sha256', $raw), 'm' => $memberId, 'p' => $purpose, 'exp' => time() + $ttl];
  return $raw;
}

function find_token($db, $raw) {
  if (!is_string($raw) || !preg_match('/^[a-f0-9]{48}$/', $raw)) return null;
  $hash = hash('sha256', $raw);
  foreach ($db['tokens'] as $t) if (hash_equals($t['h'], $hash) && $t['exp'] > time()) return $t;
  return null;
}

// ---- Rate limits ---------------------------------------------------------------

function client_ip() { return $_SERVER['REMOTE_ADDR'] ?? ''; }

// True if $key has reached $limit events within $window seconds.
function throttled($key, $limit, $window) {
  $t = db_read()['throttle'][hash('sha256', $key)] ?? null;
  return $t && $t['t'] > time() - $window && $t['n'] >= $limit;
}

function throttle_add(&$db, $key, $window) {
  $k = hash('sha256', $key);
  $t = $db['throttle'][$k] ?? null;
  if (!$t || $t['t'] <= time() - $window) $t = ['n' => 0, 't' => time()];
  $t['n']++;
  $db['throttle'][$k] = $t;
}

// ---- Sessions ------------------------------------------------------------------

function https() { return ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['SERVER_PORT'] ?? '') === '443'; }

function start_session() {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  $dir = data_dir() . '/sessions';
  if (!is_dir($dir)) @mkdir($dir, 0700, true);
  session_save_path($dir);
  ini_set('session.use_strict_mode', '1');
  ini_set('session.use_only_cookies', '1');
  ini_set('session.gc_maxlifetime', (string) (60 * 60 * 24 * 30));
  ini_set('session.gc_probability', '1');
  ini_set('session.gc_divisor', '100');
  session_name('eac_member');
  session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 30, 'path' => '/', 'secure' => https(), 'httponly' => true, 'samesite' => 'Lax']);
  session_start();
}

function csrf() {
  start_session();
  if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
  return $_SESSION['csrf'];
}

function csrf_field() { return '<input type="hidden" name="csrf" value="' . h(csrf()) . '">'; }

function check_csrf() {
  start_session();
  if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'])) {
    page('Please try again', '<p>This form expired. Go back, reload the page, and try again.</p>', 400);
    exit;
  }
}

// The signed-in member, or null. A password change or removal ends other sessions.
function current_member() {
  start_session();
  $id = $_SESSION['mid'] ?? null;
  if (!$id) return null;
  $db = db_read();
  $i = find_member($db, 'id', $id);
  if ($i !== null) {
    $m = $db['members'][$i];
    if ($m['status'] === 'active' && ($m['pwv'] ?? 0) === ($_SESSION['pwv'] ?? -1)) return $m;
  }
  unset($_SESSION['mid'], $_SESSION['pwv']);
  return null;
}

function sign_in($m) {
  start_session();
  session_regenerate_id(true);
  $_SESSION['mid'] = $m['id'];
  $_SESSION['pwv'] = $m['pwv'] ?? 0;
}

function require_member() {
  $m = current_member();
  if (!$m) { redirect(account_url('login')); }
  // Restricted owners reach only ballots, their settings and document requests. Anything else goes back to the dashboard.
  if (is_limited($m) && !in_array(basename($_SERVER['SCRIPT_NAME'] ?? ''), LIMITED_SCRIPTS, true)) redirect(portal_url('index.html'));
  return $m;
}

// ---- Restricted owners -----------------------------------------------------------
// A restricted owner votes and sees basic guides, the service directory, the calendar, the Declaration and Bylaws,
// and the document list. Each document file is sent only after an administrator approves a request for it.
const LIMITED_PAGES = ['index.html', 'guide.html', 'first-week.html', 'directory.html', 'calendar.html', 'schedule.html', 'declaration-bylaws.html', 'documents.html'];
const LIMITED_FILES = ['data/calendar.json', 'data/documents.json', 'data/contacts.json', 'data/eaca-records-classification.pdf'];
const LIMITED_SCRIPTS = ['ballots.php', 'vote.php', 'notifications.php', 'password.php', 'logout.php', 'privacy.php', 'doc-request.php'];
function is_limited($m) { return !empty($m['limited']); }
function doc_base($f) { return preg_replace('/#.*$/', '', (string) $f); }
function limited_has_doc($m, $f) { return in_array(doc_base($f), (array) ($m['docs'] ?? []), true); }
// Pages carry two versions of some parts: <!--full-->…<!--/full--> and <!--lim-->…<!--/lim-->. Keep the one for this member.
function access_html($html, $m) {
  $lim = is_limited($m);
  $html = preg_replace($lim ? '#<!--full-->.*?<!--/full-->#s' : '#<!--lim-->.*?<!--/lim-->#s', '', $html);
  $html = preg_replace('#<!--/?(full|lim)-->#', '', $html);
  if ($lim) $html = preg_replace('#<html\b#', '<html data-access="limited" data-docs="' . h(json_encode(array_values((array) ($m['docs'] ?? [])), JSON_UNESCAPED_SLASHES)) . '"', $html, 1);
  return $html;
}

function require_admin() {
  $m = require_member();
  if (empty($m['admin'])) { page('Not available', '<p>Only the site administrator can open this page.</p><p><a href="' . h(portal_url('index.html')) . '">Back to the member portal</a></p>', 403); exit; }
  return $m;
}

// ---- URLs, pages, mail ---------------------------------------------------------

// Both account/ and portal/ sit one level below the site root (which is /preview-…/ before launch).
function site_base() { return rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME']))), '/'); }
function account_url($p = '') { return site_base() . '/account/' . $p; }
// Portal addresses have no ".html": finances.html#lines becomes finances#lines, index.html becomes the folder.
function portal_url($p = '') { return site_base() . '/portal/' . preg_replace(['#(^|/)index\.html(?=$|[?\#])#', '#\.html(?=$|[?\#])#'], ['$1', ''], (string) $p); }
// Links in emails always use the real domain, never the request's Host header.
function abs_url($path) { return (dev() ? 'http://' . $_SERVER['HTTP_HOST'] : 'https://' . SITE_HOST) . $path; }

function redirect($url) { header('Location: ' . $url, true, 303); exit; }

// Where to go after signing in: a page inside the portal only.
function safe_next($n) {
  $n = (string) $n;
  return ($n !== '' && strlen($n) < 300 && preg_match('#^[A-Za-z0-9._\-/?=&%+]+$#', $n) && strpos($n, '..') === false && strpos($n, '//') === false) ? $n : '';
}

// $heading: optional HTML for the h1 (e.g. a two-tone title with <em>), otherwise the escaped title.
// $photo false: a working screen with a small title and no picture, so the content shows at once.
function page($title, $content, $status = 200, $lede = '', $heading = null, $photo = true) {
  http_response_code($status);
  header('Cache-Control: no-store');
  $band = '<header class="hero hero-page"><div class="hero-photo"><picture><source media="(max-width: 800px)" srcset="../assets/img/chickadees-snow-800.webp"><img src="../assets/img/chickadees-snow-1600.webp" alt="" fetchpriority="high"></picture></div><div class="hero-text"><h1>' . ($heading ?? h($title)) . '</h1>' . ($lede ? '<p class="lede">' . $lede . '</p>' : '') . '</div></header>';
  if (!$photo) $band = '<h1 class="work-title">' . h($title) . '</h1>';
  // Signed-in members get the same menu as the portal. Sign-in pages have none.
  $member = current_member();
  $shell = file_get_contents(__DIR__ . ($member && is_file(__DIR__ . '/_shell-member.html') ? '/_shell-member.html' : '/_shell.html'));
  if ($member) $shell = preg_replace('#<a class="nav-signout".*?</a>#s', '', str_replace('<!--account-->', account_panel($member), $shell));
  $shell = $member ? access_html($shell, $member) : $shell;
  echo str_replace(['<!--title-->', '<!--content-->'], [h($title) . ' — Ethan Allen Condos', $band . '<div class="account-body">' . $content . '</div>'], $shell);
}

// The account links at the foot of the menu.
function account_panel($member) {
  // Committees shows for EACA Board members and committee members. Surveys shows for EACA Board members.
  // Owners reach open surveys and new committee messages from their dashboard to-do.
  require_once __DIR__ . '/_groups.php';
  $board = is_board_member($member);
  $lim = is_limited($member);
  $showCom = $board;
  if (!$showCom && !$lim) foreach (com_read()['committees'] as $c) if (com_member($c, $member)) { $showCom = true; break; }
  return '<div class="drawer-foot account-panel"><p class="acct-who">Signed in as <strong>' . h(display_name($member)) . '</strong></p>'
  . (!empty($member['admin']) ? '<a class="acct-item" href="' . h(account_url('admin-todo')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 6h11M9 12h11M9 18h11M4 6l1 1 2-2M4 12l1 1 2-2M4 18l1 1 2-2"/></svg>Admin to do</a>' : '')
  . (!empty($member['admin']) ? '<a class="acct-item" href="' . h(account_url('admin')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/></svg>Manage homes</a><a class="acct-item" href="' . h(account_url('send-notice')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 2 11 13M22 2l-7 20-4-9-9-4 20-7z"/></svg>Send a notice</a>' : '')
  . (!$lim ? '<a class="acct-item" href="' . h(account_url('neighbors')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l9-8 9 8M5 9.5V21h14V9.5M10 21v-6h4v6"/></svg>Neighbors</a>' : '')
  . ($board || !empty($member['admin']) ? '<a class="acct-item" href="' . h(account_url('roster')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/></svg>Roster</a>' : '')
  . ('<a class="acct-item" href="' . h(account_url('ballots')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 21h16M6 17V9h12v8M9 9V4h6v5M10 13l1.5 1.5L14 12"/></svg>Ballots</a>')
  . ($showCom ? '<a class="acct-item" href="' . h(account_url('committees')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.5"/><circle cx="17" cy="9" r="2.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M15 14.5a5 5 0 0 1 6.5 4.8"/></svg>Committees</a>' : '')
  . ($board ? '<a class="acct-item" href="' . h(account_url('surveys')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="3" width="16" height="18" rx="2"/><path d="M8 8h8M8 12h8M8 16h5"/></svg>Surveys</a>' : '')
  . ($board || (!$lim && !empty($member['admin'])) ? '<a class="acct-item" href="' . h(account_url('add-document')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4M7 9l5-5 5 5M5 20h14"/></svg>Add a document</a>' : '')
  . '<a class="acct-item" href="' . h(account_url('notifications')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z"/></svg>Settings</a>'
  . '<form method="post" action="' . h(account_url('logout')) . '">' . csrf_field() . '<button type="submit" class="acct-item signout"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>Sign out</button></form></div>';
}


function msg($text, $kind = 'ok') { return '<p class="form-msg ' . $kind . '" role="' . ($kind === 'error' ? 'alert' : 'status') . '">' . $text . '</p>'; }

function flash($text = null) {
  start_session();
  if ($text !== null) { $_SESSION['flash'] = $text; return ''; }
  $f = $_SESSION['flash'] ?? '';
  unset($_SESSION['flash']);
  return $f ? msg(h($f)) : '';
}

// Site alerts go to every active member with the Administrator role, or the site mailbox if there are none.
function mail_admins($subject, $body, $db = null) {
  $to = [];
  foreach (($db ?? db_read())['members'] as $m) if (!empty($m['admin']) && ($m['status'] ?? '') === 'active' && !empty($m['email'])) $to[] = $m['email'];
  if (!$to) $to = [ADMIN_EMAIL];
  foreach (array_unique($to) as $e) send_mail($e, $subject, $body);
}
function send_mail($to, $subject, $body) {
  $body .= "\n\n— Ethan Allen Condos\nhttps://" . SITE_HOST . "\nThis message was sent by the member portal. Questions: " . ADMIN_EMAIL . "\n";
  if (dev()) {
    file_put_contents(data_dir() . '/outbox.log', "To: $to\nSubject: $subject\n\n$body\n-----\n", FILE_APPEND);
    return true;
  }
  $headers = implode("\r\n", [
    'From: Ethan Allen Condos <' . ADMIN_EMAIL . '>',
    'Reply-To: ' . ADMIN_EMAIL,
    'MIME-Version: 1.0',
    'Content-Type: text/plain; charset=UTF-8',
    'Content-Transfer-Encoding: 8bit',
  ]);
  return mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . ADMIN_EMAIL);
}

// Emails a member the link to choose a password (new account) or reset it.
function send_password_link(&$db, $m, $purpose) {
  $ttl = $purpose === 'invite' ? 7 * 86400 : 30 * 86400;
  $raw = make_token($db, $m['id'], $purpose, $ttl);
  $link = abs_url(account_url('set-password?t=' . $raw));
  if ($purpose === 'invite') {
    send_mail($m['email'], 'Your Ethan Allen Condos member portal account',
      "Hello {$m['name']},\n\nYour member portal account is ready. Choose your password here (the link works once, for 7 days):\n\n$link\n\nAfterward, sign in at " . abs_url(account_url('login')) . " with your username and password.\n\nYour username is your first name plus your unit number: " . username($m));
  } else {
    send_mail($m['email'], 'Reset your Ethan Allen Condos password',
      "Hello {$m['name']},\n\nSomeone asked to reset the password for this member portal account. To choose a new password, open this link (it works once, for 30 days):\n\n$link\n\nIf you didn't ask, ignore this email. Your password stays the same.\n\nYour username is " . username($m) . ".");
  }
}
