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
  header('Content-Length: ' . filesize($file));
  readfile($file);
  exit;
}

// Pages: fill in the account panel at the foot of the menu.
header('Cache-Control: private, no-store');
$panel = '<div class="drawer-foot account-panel"><p>Signed in as <strong>' . h($member['name']) . '</strong></p><p class="acct-links">'
  . (!empty($member['admin']) ? '<a href="' . h(account_url('admin.php')) . '">Manage members</a>' : '')
  . '<a href="' . h(account_url('password.php')) . '">Change password</a></p>'
  . '<form method="post" action="' . h(account_url('logout.php')) . '">' . csrf_field() . '<button type="submit" class="signout">Sign out</button></form></div>';
$html = str_replace('<!--account-->', $panel, file_get_contents($file));
$note = flash();
$html = str_replace('<!--flash-->', $note ? '<div class="toast">' . $note . '</div>' : '', $html);
echo $html;
