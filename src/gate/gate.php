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
// Addresses have no ".html". Old links that have it move to the short address.
if ($rel !== null && $ext === 'html' && preg_match('#\.html$#', $path) && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
  header('Location: ' . portal_url($rel) . ($query !== '' ? "?$query" : ''), true, 301);
  exit;
}
if ($rel !== null && $ext === '' && preg_match('#^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$#', $rel) && is_file(__DIR__ . "/$rel.html")) { $rel .= '.html'; $ext = 'html'; }

$member = current_member();
if (!$member) {
  if ($ext === 'html' || $ext === '') redirect(account_url('login') . '?next=' . rawurlencode(preg_replace(['#(^|/)index\.html$#', '#\.html$#'], ['$1', ''], $rel) . ($query !== '' ? "?$query" : '')));
  http_response_code(403);
  header('Cache-Control: no-store');
  exit('Sign in required.');
}

// Restricted owners: listed pages and data only. Document files once an administrator approves a request.
if (is_limited($member) && $rel !== null) {
  $ok = $ext === 'html' ? in_array($rel, LIMITED_PAGES, true) : (in_array($rel, LIMITED_FILES, true) || (strpos($rel, 'docs/') === 0 && limited_has_doc($member, $rel)));
  if (!$ok) {
    if ($ext === 'html') redirect(portal_url('index.html'));
    http_response_code(403);
    header('Cache-Control: no-store');
    exit('Not available on this account.');
  }
}

$types = ['html' => 'text/html; charset=utf-8', 'json' => 'application/json', 'pdf' => 'application/pdf', 'webp' => 'image/webp',
  'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/csv; charset=utf-8',
  'doc' => 'application/msword', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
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
$panel = account_panel($member);
$html = str_replace('<!--account-->', $panel, file_get_contents($file));
$html = preg_replace('#<a class="nav-signout".*?</a>#s', '', $html);
$html = access_html($html, $member);
$note = flash();
$html = str_replace('<!--flash-->', $note ? '<div class="toast">' . $note . '</div>' : '', $html);
echo $html;
