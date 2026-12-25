<?php
// EACA Board members and administrators add files to the Document library.
// A Board member's file waits for an administrator to approve it, so nothing private gets posted by mistake.
require __DIR__ . '/_lib.php';
require __DIR__ . '/_push.php';
require_once __DIR__ . '/_groups.php';
require_once __DIR__ . '/_library.php';

$me = require_member();
$admin = !empty($me['admin']);
$can = !is_limited($me) && ($admin || is_board_member($me));

// Send a file. Approved files open for every signed-in member, others only for administrators and whoever added them.
if (isset($_GET['get'])) {
  foreach (lib_read()['docs'] as $x) {
    if ($x['id'] !== $_GET['get'] || is_limited($me) || !($x['status'] === 'approved' || $admin || $x['m'] === $me['id'])) continue;
    $path = lib_dir() . '/' . basename($x['stored']);
    if (!is_file($path)) break;
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    header('Content-Type: ' . (LIB_TYPES[$ext] ?? 'application/octet-stream'));
    header('Content-Disposition: ' . (in_array($ext, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], true) ? 'inline' : 'attachment') . '; filename="' . str_replace('"', '', $x['name']) . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store');
    readfile($path);
    exit;
  }
  // A file that has moved into the site's own files.
  $to = lib_moved()[(string) $_GET['get']] ?? null;
  if ($to) redirect(portal_url($to));
  page('Not found', '<p>That document isn’t available.</p>', 404);
  exit;
}

if (!$can) { page('Not available', '<p>Only EACA Board members and administrators can add documents.</p>', 403); exit; }

$cats = lib_categories();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $action = (string) ($_POST['action'] ?? '');
  $id = (string) ($_POST['id'] ?? '');
  if ($action === 'add') {
    $f = $_FILES['doc'] ?? null;
    $ext = strtolower(pathinfo((string) ($f['name'] ?? ''), PATHINFO_EXTENSION));
    $title = clean($_POST['title'] ?? '', 160);
    $cat = (string) ($_POST['cat'] ?? '');
    $date = (string) ($_POST['date'] ?? '');
    $code = (string) ($_POST['code'] ?? '');
    if ($code === '') $code = lib_suggest($title);
    $body = (string) ($_POST['body'] ?? 'EACA');
    $year = preg_match('/^20\d\d$/', (string) ($_POST['year'] ?? '')) ? $_POST['year'] : '';
    $creator = clean($_POST['creator'] ?? '', 80);
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) flash('Choose a file first.');
    elseif (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > LIB_MAX) flash('That file is too large. Files can be up to 10 MB.');
    elseif ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) flash('The file didn’t upload. Please try again.');
    elseif (!isset(LIB_TYPES[$ext])) flash('That kind of file can’t be added. Use PDF, Word, Excel, PowerPoint, an image, or a text or CSV file.');
    elseif ($ext === 'pdf' && file_get_contents($f['tmp_name'], false, null, 0, 5) !== '%PDF-') flash('That PDF couldn’t be read.');
    elseif (in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true) && !@getimagesize($f['tmp_name'])) flash('That image couldn’t be read.');
    elseif (!isset(lib_scheme()['bodies'][$body]) || ($code !== '' && !isset(lib_scheme()['codes'][$code]))) flash('Choose the body and record type from the lists.');
    elseif ($title === '' || !in_array($cat, $cats, true) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) flash('Fill in the title, category and date.');
    else {
      $fid = new_id();
      if (move_uploaded_file($f['tmp_name'], lib_dir() . "/$fid.$ext")) {
        @chmod(lib_dir() . "/$fid.$ext", 0600);
        $name = preg_replace('/[^\w .()\-]+/u', '_', basename((string) $f['name']));
        $doc = ['id' => $fid, 'stored' => "$fid.$ext", 'name' => $name, 'title' => $title, 'category' => $cat, 'date' => $date, 'm' => $me['id'], 'by' => display_name($me), 't' => time(), 'status' => 'pending', 'added' => '', 'body' => $body, 'code' => $code, 'year' => $year, 'creator' => $creator];
        lib_update(function (&$d) use ($doc) { $d['docs'][] = $doc; });
        if (!$admin) push_admins('Document waiting for approval', "\u{201C}" . mb_substr($title, 0, 80) . "\u{201D} from " . display_name($me) . '. Tap to check it.', account_url('add-document#waiting'));
        flash($admin ? 'Saved privately. Check the file and its number below, then approve it to publish.' : 'Sent for approval. It appears in the library once an administrator approves it.');
      } else flash('The file didn’t save. Please try again.');
    }
  } elseif ($action === 'approve' && $admin) {
    $code = (string) ($_POST['code'] ?? '');
    if (!isset(lib_scheme()['codes'][$code])) flash('Choose a record type, then approve.');
    else {
      lib_update(function (&$d) use ($id, $me, $code) {
        foreach ($d['docs'] as &$x) if ($x['id'] === $id && $x['status'] === 'pending') {
          $x['code'] = $code; $x += ['body' => 'EACA', 'year' => ''];
          $x['call'] = lib_number($x, $d['used'] ?? []); $d['used'][] = $x['call'];
          $x['status'] = 'approved'; $x['added'] = date('Y-m-d'); $x['approvedBy'] = display_name($me);
        }
      });
      flash('Document approved. It is now in the library.');
    }
  } elseif ($action === 'remove') {
    lib_update(function (&$d) use ($id, $me, $admin) {
      foreach ($d['docs'] as $i => $x) if ($x['id'] === $id && ($admin || ($x['m'] === $me['id'] && $x['status'] === 'pending'))) { @unlink(lib_dir() . '/' . basename($x['stored'])); array_splice($d['docs'], $i, 1); break; }
    });
    flash('Document removed.');
  }
  lib_sync();
  redirect(account_url('add-document'));
}
lib_sync();

$btn = function ($action, $id, $label, $confirm = '') {
  return '<form method="post" action="add-document"' . ($confirm ? ' onsubmit="return confirm(\'' . h($confirm) . '\')"' : '') . '>' . csrf_field() . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="id" value="' . h($id) . '"><button class="btn" type="submit">' . $label . '</button></form>';
};
// Record types, grouped by class.
$types = function ($chosen) {
  $s = lib_scheme(); $o = ''; $letter = '';
  foreach ($s['codes'] as $k => $v) {
    if ($k[0] !== $letter) { $o .= ($letter ? '</optgroup>' : '') . '<optgroup label="' . h($k[0] . ' · ' . $s['classes'][$k[0]]) . '">'; $letter = $k[0]; }
    $o .= '<option value="' . $k . '"' . ($k === $chosen ? ' selected' : '') . '>' . h($k . ' ' . $v['label'] . ($v['general'] ? ', general' : '')) . '</option>';
  }
  return $o . '</optgroup>';
};
$bodies = '';
foreach (lib_scheme()['bodies'] as $k => $v) $bodies .= '<option value="' . h($k) . '">' . h("$k · $v") . '</option>';
$rows = ['pending' => '', 'approved' => ''];
foreach (array_reverse(lib_read()['docs']) as $x) {
  if (!$admin && $x['m'] !== $me['id']) continue;
  $pending = $x['status'] === 'pending';
  $rows[$x['status']] .= '<div class="acct-row"><div><strong><a href="add-document?get=' . h($x['id']) . '">' . h($x['title']) . '</a></strong><span>' . h($x['category']) . ' · dated ' . h(date('M j, Y', strtotime($x['date']))) . ' · added by ' . h($x['by']) . ($pending ? ' · waiting for approval' : '') . (!empty($x['call']) ? ' · ' . h($x['call']) : ($pending && lib_call($x + ['code' => '', 'body' => '']) ? ' · proposed ' . h(lib_call($x)) : '')) . '</span></div>'
    . ($admin && $pending ? '<form method="post" action="add-document" onsubmit="return confirm(\'Show this document to all signed-in members?\')">' . csrf_field() . '<input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="' . h($x['id']) . '"><select name="code" aria-label="Record type" required><option value="">Record type</option>' . $types($x['code'] ?? '') . '</select><button class="btn" type="submit">Approve</button></form>' : '')
    . ($admin || $pending ? $btn('remove', $x['id'], 'Remove', 'Remove this document?') : '') . '</div>';
}
$opts = '';
foreach ($cats as $c) $opts .= '<option>' . h($c) . '</option>';
$html = flash()
  . ($rows['pending'] ? '<section class="admin-sec" id="waiting"><h2>Waiting for approval</h2>' . $rows['pending'] . '</section>' : '')
  . '<section class="admin-sec">
<p class="soft">Check the file first. Leave out anything with a homeowner’s private information, such as account balances, phone numbers or email addresses.</p>
<form class="form-card" method="post" action="add-document" enctype="multipart/form-data">' . csrf_field() . '<input type="hidden" name="action" value="add">
  <label for="doc">File, up to 10 MB</label><input type="file" id="doc" name="doc" required accept=".pdf,.doc,.docx,.xlsx,.pptx,.png,.jpg,.jpeg,.webp,.txt,.csv">
  <label for="title">Title</label><input id="title" name="title" required maxlength="160" placeholder="e.g., EACA meeting minutes, February 22, 2027">
  <label for="cat">Category</label><select id="cat" name="cat" required><option value="">Choose a category</option>' . $opts . '</select>
  <label for="date">Date of the document (for statements, the period ending date)</label><input type="date" id="date" name="date" required>
  <label for="body">Whose business is it?</label><select id="body" name="body">' . $bodies . '</select>
  <label for="code">Record type</label><select id="code" name="code"><option value="">Suggest from the title</option>' . $types('') . '</select>
  <label for="year">Fiscal year, for budgets only</label><input id="year" name="year" inputmode="numeric" pattern="20[0-9]{2}" placeholder="2027">
  <label for="creator">Creator, if known</label><input id="creator" name="creator" maxlength="80">
  <button class="btn" type="submit">' . ($admin ? 'Save for review' : 'Send for approval') . '</button>
</form></section>'
  . ($rows['approved'] ? '<section class="admin-sec"><h2>In the library</h2><p class="soft">Each night these move to the site’s permanent files with the other documents. After that they no longer show here, so remove a mistake the same day.</p>' . $rows['approved'] . '</section>' : '');

page('Add a document', $html, 200, 'Add a file to the Document library.');
