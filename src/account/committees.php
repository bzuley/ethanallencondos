<?php
// Committees: the EACA Board creates them and chooses their members. Each committee has a
// conversation and a document collection, open only to its members and EACA Board members.
require __DIR__ . '/_lib.php';
require_once __DIR__ . '/_push.php';
require __DIR__ . '/_groups.php';

$me = require_member();
$board = is_board_member($me);
$id = (string) ($_GET['id'] ?? $_POST['id'] ?? '');

function when_short($t) { return date('M j, Y g:i A', $t); }
function member_names($ids) {
  $out = [];
  foreach (db_read()['members'] as $m) if (in_array($m['id'], $ids, true)) $out[] = display_name($m);
  sort($out);
  return $out;
}

// ---- A file from a committee's collection ----
if (isset($_GET['file'])) {
  $d = com_read();
  $i = find_committee($d, $id);
  if ($i === null || !com_can_see($d['committees'][$i], $me)) { http_response_code(404); exit; }
  foreach ($d['committees'][$i]['files'] ?? [] as $f) {
    if ($f['id'] !== $_GET['file']) continue;
    $path = com_dir($id) . '/' . basename($f['stored']);
    if (!is_file($path)) break;
    $ext = strtolower(pathinfo($f['stored'], PATHINFO_EXTENSION));
    header('Content-Type: ' . COM_TYPES[$ext]);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    $inline = in_array($ext, ['pdf', 'png', 'jpg', 'jpeg', 'webp'], true);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace('"', '', $f['name']) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
  }
  http_response_code(404);
  exit;
}

// ---- Changes ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) { flash('That file is too large. Files can be up to 10 MB.'); redirect(account_url('committees?id=' . rawurlencode($id) . '#files')); }
  check_csrf();
  $action = (string) ($_POST['action'] ?? '');
  $back = account_url('committees' . ($id !== '' ? '?id=' . rawurlencode($id) : ''));

  // EACA Board: create, change and remove committees.
  if (in_array($action, ['create', 'save', 'remove'], true)) {
    if (!$board) { flash('Only EACA Board members can set up committees.'); redirect(account_url('committees')); }
    $name = clean($_POST['name'] ?? '', 80);
    $purpose = clean($_POST['purpose'] ?? '', 400);
    $active = array_column(array_filter(db_read()['members'], function ($m) { return $m['status'] === 'active'; }), 'id');
    $members = array_values(array_intersect((array) ($_POST['members'] ?? []), $active));
    if ($action !== 'remove' && $name === '') { flash('Give the committee a name.'); redirect($back); }
    $added = com_update(function (&$d) use ($action, $id, $name, $purpose, $members, $me) {
      if ($action === 'create') {
        $d['committees'][] = ['id' => new_id(), 'name' => $name, 'purpose' => $purpose, 'members' => $members, 'created' => time(), 'by' => $me['name'], 'messages' => [], 'files' => [], 'seen' => []];
        return [end($d['committees'])['id'], $members];
      }
      $i = find_committee($d, $id);
      if ($i === null) return null;
      if ($action === 'remove') {
        foreach ($d['committees'][$i]['files'] ?? [] as $f) @unlink(com_dir($id) . '/' . basename($f['stored']));
        @rmdir(com_dir($id));
        array_splice($d['committees'], $i, 1);
        return null;
      }
      $new = array_values(array_diff($members, $d['committees'][$i]['members'] ?? []));
      $d['committees'][$i]['name'] = $name;
      $d['committees'][$i]['purpose'] = $purpose;
      $d['committees'][$i]['members'] = $members;
      return [$id, $new];
    });
    // Tell newly added members by email.
    if ($added) {
      [$cid, $new] = $added;
      foreach (db_read()['members'] as $m) if (in_array($m['id'], $new, true)) {
        send_mail($m['email'], 'You were added to the ' . $name . ' committee',
          "Hello {$m['name']},\n\nThe EACA Board added you to the $name committee." . ($purpose !== '' ? "\n\nPurpose: $purpose" : '') . "\n\nThe committee's conversation and documents are here (sign in first):\n" . abs_url(account_url('committees?id=' . $cid)));
      }
    }
    flash($action === 'create' ? 'Committee created.' : ($action === 'remove' ? 'Committee removed.' : 'Committee saved.'));
    redirect($action === 'remove' ? account_url('committees') : account_url('committees?id=' . rawurlencode($added[0] ?? $id)));
  }

  // Members and EACA Board: post, upload, delete their own.
  $d = com_read();
  $i = find_committee($d, $id);
  if ($i === null || !com_can_see($d['committees'][$i], $me)) { flash('That committee is not available.'); redirect(account_url('committees')); }
  $c = $d['committees'][$i];

  if ($action === 'post') {
    $text = trim(mb_substr(str_replace("\r\n", "\n", (string) ($_POST['text'] ?? '')), 0, 2000));
    if ($text === '') redirect($back . '#chat');
    if (throttled('com-post:' . $me['id'], 120, 86400)) { flash('You’ve posted a lot today. Please try again tomorrow.'); redirect($back . '#chat'); }
    db_update(function (&$db) use ($me) { throttle_add($db, 'com-post:' . $me['id'], 86400); });
    com_update(function (&$d) use ($id, $me, $text) {
      $i = find_committee($d, $id);
      if ($i === null) return;
      $seq = ($d['committees'][$i]['seq'] ?? 0) + 1;
      $d['committees'][$i]['seq'] = $seq;
      $d['committees'][$i]['messages'][] = ['id' => new_id(), 'n' => $seq, 'm' => $me['id'], 'name' => display_name($me), 't' => time(), 'text' => $text];
      $d['committees'][$i]['seen'][$me['id']] = $d['committees'][$i]['seq'] ?? 0;
    });
    foreach (db_read()['members'] as $m) if ($m['id'] !== $me['id'] && $m['status'] === 'active' && in_array($m['id'], $c['members'] ?? [], true))
      notify_member($m, 'committees', $c['name'] . ': ' . display_name($me), mb_substr($text, 0, 100), account_url('committees?id=' . $id . '#chat'));
    redirect($back . '#chat');
  }
  if ($action === 'delmsg') {
    $mid = (string) ($_POST['mid'] ?? '');
    com_update(function (&$d) use ($id, $mid, $me, $board) {
      $i = find_committee($d, $id);
      foreach ($d['committees'][$i]['messages'] as $j => $x) if ($x['id'] === $mid && ($x['m'] === $me['id'] || $board)) { array_splice($d['committees'][$i]['messages'], $j, 1); break; }
    });
    redirect($back . '#chat');
  }
  if ($action === 'upload') {
    $f = $_FILES['doc'] ?? null;
    $ext = strtolower(pathinfo((string) ($f['name'] ?? ''), PATHINFO_EXTENSION));
    $title = clean($_POST['title'] ?? '', 120);
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) flash('Choose a file first.');
    elseif (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > COM_MAX) flash('That file is too large. Files can be up to 10 MB.');
    elseif ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) flash('The file didn’t upload. Please try again.');
    elseif (!isset(COM_TYPES[$ext])) flash('That kind of file can’t be added. Use PDF, Word, Excel, PowerPoint, an image, or a text or CSV file.');
    elseif (in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true) && !@getimagesize($f['tmp_name'])) flash('That image couldn’t be read.');
    elseif ($ext === 'pdf' && file_get_contents($f['tmp_name'], false, null, 0, 5) !== '%PDF-') flash('That PDF couldn’t be read.');
    else {
      $fid = new_id();
      $stored = $fid . '.' . $ext;
      if (move_uploaded_file($f['tmp_name'], com_dir($id) . '/' . $stored)) {
        @chmod(com_dir($id) . '/' . $stored, 0600);
        $name = preg_replace('/[^\w .()\-]+/u', '_', basename((string) $f['name']));
        com_update(function (&$d) use ($id, $fid, $stored, $name, $title, $me, $f) {
          $i = find_committee($d, $id);
          if ($i !== null) $d['committees'][$i]['files'][] = ['id' => $fid, 'stored' => $stored, 'name' => $name, 'title' => $title ?: $name, 'size' => (int) $f['size'], 'm' => $me['id'], 'by' => $me['name'], 't' => time()];
        });
        flash('Document added.');
      } else flash('The file didn’t save. Please try again.');
    }
    redirect($back . '#files');
  }
  if ($action === 'delfile') {
    $fid = (string) ($_POST['fid'] ?? '');
    com_update(function (&$d) use ($id, $fid, $me, $board) {
      $i = find_committee($d, $id);
      foreach ($d['committees'][$i]['files'] as $j => $x) if ($x['id'] === $fid && ($x['m'] === $me['id'] || $board)) { @unlink(com_dir($id) . '/' . basename($x['stored'])); array_splice($d['committees'][$i]['files'], $j, 1); break; }
    });
    flash('Document removed.');
    redirect($back . '#files');
  }
  redirect($back);
}

// ---- Pages ----
$actives = array_values(array_filter(db_read()['members'], function ($m) { return $m['status'] === 'active'; }));
usort($actives, function ($a, $b) { return strcasecmp($a['name'], $b['name']); });
$picker = function ($chosen) use ($actives) {
  $o = '<fieldset class="pick-members"><legend>Members</legend>';
  foreach ($actives as $m) $o .= '<label class="check"><input type="checkbox" name="members[]" value="' . h($m['id']) . '"' . (in_array($m['id'], $chosen, true) ? ' checked' : '') . '> ' . h(display_name($m)) . (!empty($m['board']) ? ' <span class="soft">(EACA Board)</span>' : '') . '</label>';
  return $o . '</fieldset>';
};

$d = com_read();
$i = $id !== '' ? find_committee($d, $id) : null;

if ($i !== null) {
  $c = $d['committees'][$i];
  $names = member_names($c['members'] ?? []);
  $html = flash() . '<section class="admin-sec"><p>' . ($c['purpose'] !== '' ? h($c['purpose']) : '<span class="soft">No purpose written yet.</span>') . '</p><p class="soft">Members: ' . ($names ? h(implode(', ', $names)) : 'none yet') . '</p></section>';
  if (!com_can_see($c, $me)) {
    $html .= '<p>This committee’s conversation and documents are open to its members and EACA Board members.</p><p><a href="committees">All committees</a></p>';
    page($c['name'], $html, 200, 'Committee');
    exit;
  }
  com_update(function (&$d) use ($id, $me) { $i = find_committee($d, $id); if ($i !== null) $d['committees'][$i]['seen'][$me['id']] = $d['committees'][$i]['seq'] ?? 0; });

  $msgs = '';
  $dn = [];
  foreach (db_read()['members'] as $mm) $dn[$mm['id']] = display_name($mm);
  foreach ($c['messages'] ?? [] as $x) {
    $mine = $x['m'] === $me['id'];
    $msgs .= '<div class="chat-msg' . ($mine ? ' mine' : '') . '"><div class="chat-who">' . ($mine ? 'You' : h($dn[$x['m']] ?? $x['name'])) . ' · <time>' . h(when_short($x['t'])) . '</time>'
      . (($mine || $board) ? ' · <form method="post" action="committees" class="inline-form" onsubmit="return confirm(\'Delete this message?\')">' . csrf_field() . '<input type="hidden" name="id" value="' . h($id) . '"><input type="hidden" name="action" value="delmsg"><input type="hidden" name="mid" value="' . h($x['id']) . '"><button class="link-btn" type="submit">Delete</button></form>' : '')
      . '</div><div class="chat-text">' . nl2br(h($x['text'])) . '</div></div>';
  }
  $html .= '<section class="admin-sec" id="chat"><h2>Conversation</h2><div class="chat">' . ($msgs ?: '<p class="soft">No messages yet. Start the conversation.</p>') . '</div>
<form class="form-card chat-form" method="post" action="committees">' . csrf_field() . '<input type="hidden" name="id" value="' . h($id) . '"><input type="hidden" name="action" value="post">
<label for="msg" class="sr">Message</label><textarea id="msg" name="text" rows="3" maxlength="2000" required placeholder="Write to the committee"></textarea>
<button class="btn" type="submit">Send</button></form></section>';

  $files = '';
  foreach (array_reverse($c['files'] ?? []) as $f) {
    $files .= '<div class="acct-row"><div><strong><a href="committees?id=' . h($id) . '&amp;file=' . h($f['id']) . '" target="_blank" rel="noopener">' . h($f['title']) . '</a></strong><span>' . h($f['name']) . ' · ' . h(number_format($f['size'] / 1024 / 1024, 1)) . ' MB</span><span class="when">Added by ' . h($f['by']) . ', ' . h(date('M j, Y', $f['t'])) . '</span></div>'
      . (($f['m'] === $me['id'] || $board) ? '<form method="post" action="committees" onsubmit="return confirm(\'Remove this document?\')">' . csrf_field() . '<input type="hidden" name="id" value="' . h($id) . '"><input type="hidden" name="action" value="delfile"><input type="hidden" name="fid" value="' . h($f['id']) . '"><button class="btn btn-ghost" type="submit">Remove</button></form>' : '') . '</div>';
  }
  $html .= '<section class="admin-sec" id="files"><h2>Documents</h2>' . ($files ?: '<p class="soft">No documents yet.</p>') . '
<form class="form-card" method="post" action="committees" enctype="multipart/form-data">' . csrf_field() . '<input type="hidden" name="id" value="' . h($id) . '"><input type="hidden" name="action" value="upload">
<label for="dtitle">Title <span class="opt">(optional)</span></label><input id="dtitle" name="title" maxlength="120">
<label for="doc">File</label><input type="file" id="doc" name="doc" required accept=".pdf,.doc,.docx,.xlsx,.pptx,.png,.jpg,.jpeg,.webp,.txt,.csv">
<p class="hint">PDF, Word, Excel, PowerPoint, images, text or CSV, up to 10 MB. Only committee members and EACA Board members can open these.</p>
<button class="btn" type="submit">Add document</button></form></section>';

  if ($board) {
    $html .= '<section class="admin-sec" id="setup"><h2>Committee setup</h2><form class="form-card" method="post" action="committees">' . csrf_field() . '<input type="hidden" name="id" value="' . h($id) . '"><input type="hidden" name="action" value="save">
<label for="cname">Name</label><input id="cname" name="name" maxlength="80" required value="' . h($c['name']) . '">
<label for="cpurpose">Purpose</label><textarea id="cpurpose" name="purpose" rows="2" maxlength="400">' . h($c['purpose']) . '</textarea>' . $picker($c['members'] ?? []) . '
<p class="hint">Members added here get an email with a link to the committee.</p><button class="btn" type="submit">Save</button></form>
<form method="post" action="committees" onsubmit="return confirm(\'Remove this committee, its conversation and its documents?\')">' . csrf_field() . '<input type="hidden" name="id" value="' . h($id) . '"><input type="hidden" name="action" value="remove"><button class="btn btn-ghost" type="submit">Remove committee</button></form></section>';
  }
  $html .= '<p><a href="committees">All committees</a></p>';
  // Show the newest messages first on arrival.
  $html .= '<script>(function(){var c=document.querySelector(".chat");if(c)c.scrollTop=c.scrollHeight;})();</script>';
  page($c['name'], $html, 200, 'Committee');
  exit;
}

$list = '';
foreach ($d['committees'] as $c) {
  $names = member_names($c['members'] ?? []);
  $open = com_can_see($c, $me);
  $n = $open ? com_unread($c, $me) : 0;
  $list .= '<div class="acct-row"><div><strong><a href="committees?id=' . h($c['id']) . '">' . h($c['name']) . '</a></strong>' . ($c['purpose'] !== '' ? '<span>' . h($c['purpose']) . '</span>' : '') . '<span class="when">Members: ' . ($names ? h(implode(', ', $names)) : 'none yet') . '</span></div>'
    . ($n ? '<span class="tag">' . $n . ' new</span>' : (com_member($c, $me) ? '<span class="tag">Member</span>' : '')) . '</div>';
}
$html = flash() . '<section class="admin-sec"><h2>Committees</h2>' . ($list ?: '<p class="soft">No committees yet.</p>') . '</section>';
if ($board) {
  $html .= '<section class="admin-sec" id="new"><h2>New committee</h2><form class="form-card" method="post" action="committees">' . csrf_field() . '<input type="hidden" name="action" value="create">
<label for="cname">Name</label><input id="cname" name="name" maxlength="80" required>
<label for="cpurpose">Purpose</label><textarea id="cpurpose" name="purpose" rows="2" maxlength="400"></textarea>' . $picker([]) . '
<p class="hint">Members get an email with a link to the committee. Only members and EACA Board members can see its conversation and documents.</p>
<button class="btn" type="submit">Create committee</button></form></section>';
}
page('Committees', $html, 200, 'Committees of EACA owners, set up by the EACA Board. Each has its own conversation and documents.');
