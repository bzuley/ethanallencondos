<?php
// "Last reviewed" dates. Every member sees them. Only an administrator can set one,
// and only to the current month. Saved with the member data, so deploys don't undo it.
require __DIR__ . '/_lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-LiteSpeed-Cache-Control: no-cache');
function out($a, $code = 200) { http_response_code($code); echo json_encode($a); exit; }

$m = current_member();
if (!$m) out(['error' => 'Please sign in again.'], 401);
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$page = (string) ($post ? ($_POST['page'] ?? '') : ($_GET['page'] ?? ''));
if (!preg_match('/^[a-z-]{1,40}$/', $page)) out(['error' => 'Unknown page.'], 400);

if ($post) {
  if (empty($m['admin'])) out(['error' => 'Only an administrator can change this date.'], 403);
  if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'])) out(['error' => 'Reload the page and try again.'], 400);
  $month = (new DateTime('now', new DateTimeZone('America/New_York')))->format('F Y');
  db_update(function (&$db) use ($page, $month) { $db['reviewed'][$page] = $month; });
  out(['date' => $month]);
}

$a = ['date' => db_read()['reviewed'][$page] ?? null, 'admin' => !empty($m['admin'])];
if ($a['admin']) $a['csrf'] = csrf();
out($a);
