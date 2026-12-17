<?php
// Serves every file in the member portal, but only to a signed-in member.
// portal/.htaccess sends all portal requests here.
require __DIR__ . '/../account/_lib.php';

$prefix = portal_url();
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
$query = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY);
if ($path === rtrim($prefix, '/')) redirect($prefix);
$rel = strpos($path, $prefix) === 0 ? substr($path, strlen($prefix)) : null;
if ($rel === '' || ($rel !== null && substr($rel, -1) === '/')) $rel .= 'index.html';
$ext = strtolower(pathinfo((string) $rel, PATHINFO_EXTENSION));

$member = current_member();
if (!$member) {
  if ($ext === 'html') redirect(account_url('login.php') . '?next=' . rawurlencode($rel . ($query !== '' ? "?$query" : '')));
  http_response_code(403);
  header('Cache-Control: no-store');
  exit('Sign in required.');
}

$types = ['html' => 'text/html; charset=utf-8', 'json' => 'application/json', 'pdf' => 'application/pdf', 'webp' => 'image/webp',
  'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/csv; charset=utf-8',
  'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
$file = null;
if ($rel !== null && isset($types[$ext]) && preg_match('#^[A-Za-z0-9._\- /]+$#', $rel) && !preg_match('#(^|/)\.#', $rel)) {
  $real = realpath(__DIR__ . '/' . $rel);
  if ($real && strpos($real, __DIR__ . '/') === 0 && is_file($real)) $file = $real;
}
if (!$file) {
  http_response_code(404);
  header('Cache-Control: no-store');
  if ($ext === 'html' || $ext === '') { page('Page not found', '<p>That page isn’t in the member portal.</p><p><a href="' . h(portal_url('index.html')) . '">Go to the member portal</a></p>', 404); }
  exit;
}

header('Content-Type: ' . $types[$ext]);
header('X-LiteSpeed-Cache-Control: no-cache');
if ($ext !== 'html') {
  header('Cache-Control: private, max-age=300');
  // No Content-Length here: LiteSpeed compresses text responses (JSON, CSV, TXT), and a
  // length for the uncompressed file left browsers waiting for bytes that never came.
  if (!in_array($ext, ['json', 'txt', 'csv'], true)) header('Content-Length: ' . filesize($file));
  readfile($file);
  exit;
}

// Pages: fill in the account panel at the foot of the menu.
header('Cache-Control: private, no-store');
$panel = '<div class="drawer-foot account-panel"><p class="acct-who">Signed in as <strong>' . h($member['name']) . '</strong></p>'
  . (!empty($member['admin']) ? '<a class="acct-item" href="' . h(account_url('admin.php')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/></svg>Manage members</a><a class="acct-item" href="' . h(account_url('send-notice.php')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 2 11 13M22 2l-7 20-4-9-9-4 20-7z"/></svg>Send a notice</a>' : '')
  . '<a class="acct-item" href="' . h(account_url('notifications.php')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 0 1-3.4 0"/></svg>Notifications</a>'
  . '<a class="acct-item" href="' . h(account_url('password.php')) . '"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="7.5" cy="15.5" r="4.5"/><path d="m10.7 12.3 9.8-9.8M17 6l3 3M15 8l2 2"/></svg>Change password</a>'
  . '<form method="post" action="' . h(account_url('logout.php')) . '">' . csrf_field() . '<button type="submit" class="acct-item signout"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"/></svg>Sign out</button></form></div>';
$html = str_replace('<!--account-->', $panel, file_get_contents($file));
$html = preg_replace('#<a class="nav-signout".*?</a>#s', '', $html);
$note = flash();
$html = str_replace('<!--flash-->', $note ? '<div class="toast">' . $note . '</div>' : '', $html);
echo $html;
