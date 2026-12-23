<?php
// Administrators only: private notes about members and homes, such as the working roster,
// accessibility needs and tech support. Notes are saved with the member records, in a folder
// outside the website. They are never in the code repository and never on a public page.
require __DIR__ . '/_lib.php';

require_admin();
const NOTE_TYPES = ['Member roster', 'Accessibility', 'Tech support', 'Other'];
const NOTE_MAX = 40000;
$error = '';
$form = ['id' => '', 'type' => '', 'unit' => '', 'person' => '', 'date' => date('Y-m-d'), 'title' => '', 'text' => ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $action = (string) ($_POST['action'] ?? '');
  $id = (string) ($_POST['id'] ?? '');
  if ($action === 'delete') {
    if (empty($_POST['sure'])) flash('Tick the box to confirm, then delete.');
    else {
      db_update(function (&$db) use ($id) { $db['admin_notes'] = array_values(array_filter($db['admin_notes'] ?? [], function ($x) use ($id) { return $x['id'] !== $id; })); });
      flash('Note deleted.');
    }
    redirect(account_url('admin-notes'));
  }
  if ($action === 'save') {
    foreach (['type', 'unit', 'person', 'date', 'title', 'text'] as $k) $form[$k] = (string) ($_POST[$k] ?? '');
    $form['id'] = $id;
    // A text or Markdown file fills the note.
    $f = $_FILES['file'] ?? null;
    if ($f && ($f['error'] ?? 4) !== UPLOAD_ERR_NO_FILE) {
      if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > NOTE_MAX || !preg_match('/\.(md|txt)$/i', $f['name'])) $error = 'Choose a .md or .txt file under 40 KB.';
      else {
        $form['text'] = (string) file_get_contents($f['tmp_name']);
        if (!mb_check_encoding($form['text'], 'UTF-8')) { $form['text'] = ''; $error = 'That file isn’t plain text.'; }
        if (trim($form['title']) === '' && preg_match('/^#\s+(.+)$/m', $form['text'], $t)) $form['title'] = $t[1];
      }
    }
    $form['text'] = trim(str_replace("\r\n", "\n", $form['text']));
    $title = clean($form['title'], 120);
    if (!$error) {
      if (!in_array($form['type'], NOTE_TYPES, true)) $error = 'Please choose what kind of note this is.';
      elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $form['date'])) $error = 'Please give the date.';
      elseif ($title === '' && $form['text'] === '') $error = 'Add a title or some notes.';
      elseif (mb_strlen($form['text']) > NOTE_MAX) $error = 'That note is too long.';
    }
    if (!$error) {
      $note = ['id' => $id ?: new_id(), 'type' => $form['type'], 'unit' => in_array($form['unit'], UNITS, true) ? $form['unit'] : '',
        'person' => clean($form['person'], 80), 'date' => $form['date'], 'title' => $title, 'text' => $form['text'], 'updated' => date('c')];
      db_update(function (&$db) use ($note) {
        foreach ($db['admin_notes'] ?? [] as $i => $x) if ($x['id'] === $note['id']) { $db['admin_notes'][$i] = $note; return; }
        $db['admin_notes'][] = $note;
      });
      flash('Note saved.');
      redirect(account_url('admin-notes'));
    }
  }
}

$all = db_read()['admin_notes'] ?? [];
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && isset($_GET['edit'])) foreach ($all as $x) if ($x['id'] === $_GET['edit']) $form = $x + $form;

// Headings, lists, tables and web links from Markdown. Everything is escaped first.
function note_inline($s) {
  return preg_replace(['/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/', '/\*\*(.+?)\*\*/'], ['<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>', '<strong>$1</strong>'], h($s));
}
function note_html($text) {
  $out = ''; $rows = []; $items = [];
  $flush = function () use (&$out, &$rows, &$items) {
    if ($rows) {
      $head = array_shift($rows);
      $out .= '<div class="scroll"><table><thead><tr>' . implode('', array_map(function ($c) { return '<th>' . note_inline($c) . '</th>'; }, $head)) . '</tr></thead><tbody>'
        . implode('', array_map(function ($r) { return '<tr>' . implode('', array_map(function ($c) { return '<td>' . note_inline($c) . '</td>'; }, $r)) . '</tr>'; }, $rows)) . '</tbody></table></div>';
      $rows = [];
    }
    if ($items) { $out .= '<ul>' . implode('', $items) . '</ul>'; $items = []; }
  };
  foreach (explode("\n", $text) as $line) {
    $line = trim($line);
    if (preg_match('/^\|(.*)\|$/', $line, $m)) {
      if ($items) $flush();
      $cells = array_map('trim', explode('|', $m[1]));
      if (preg_match('/^[-: ]+$/', implode('', $cells)) && strpos($line, '-') !== false) continue;
      if (implode('', $cells) !== '') $rows[] = $cells;
    } elseif (preg_match('/^[-*]\s+(.+)$/', $line, $m)) {
      if ($rows) $flush();
      $items[] = '<li>' . note_inline($m[1]) . '</li>';
    } else {
      $flush();
      if (preg_match('/^(#{1,6})\s+(.+)$/', $line, $m)) $out .= '<h' . (strlen($m[1]) < 3 ? 3 : 4) . '>' . note_inline($m[2]) . '</h' . (strlen($m[1]) < 3 ? 3 : 4) . '>';
      elseif ($line !== '') $out .= '<p class="corr-text">' . note_inline($line) . '</p>';
    }
  }
  $flush();
  return $out;
}

$cat = in_array($_GET['cat'] ?? '', NOTE_TYPES, true) ? $_GET['cat'] : '';
$q = trim((string) ($_GET['q'] ?? ''));
$shown = array_filter($all, function ($x) use ($cat, $q) {
  return ($cat === '' || $x['type'] === $cat) && ($q === '' || mb_stripos(implode(' ', [$x['title'], $x['person'], $x['unit'], $x['text']]), $q) !== false);
});
usort($shown, function ($a, $b) { return strcmp($b['date'] . $b['updated'], $a['date'] . $a['updated']); });

$rows = '';
foreach ($shown as $x) {
  $meta = implode(' · ', array_filter([$x['type'], date('M j, Y', strtotime($x['date'])), $x['unit'], $x['person']]));
  $rows .= '<details class="note-item"><summary><strong>' . h($x['title'] !== '' ? $x['title'] : mb_strimwidth($x['text'], 0, 60, '…')) . '</strong><span>' . h($meta) . '</span></summary>'
    . note_html($x['text'])
    . '<p><a class="btn btn-ghost" href="admin-notes?edit=' . h($x['id']) . '#edit">Edit</a></p>'
    . '<form method="post" action="admin-notes" class="note-del">' . csrf_field() . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . h($x['id']) . '">'
    . '<label><input type="checkbox" name="sure" value="1"> Delete this note for good</label> <button type="submit" class="btn btn-ghost">Delete</button></form></details>';
}

$options = function ($list, $sel, $blank) { $o = '<option value="">' . $blank . '</option>'; foreach ($list as $t) $o .= '<option' . ($t === $sel ? ' selected' : '') . '>' . h($t) . '</option>'; return $o; };
$editing = $form['id'] !== '';
$editor = '<section class="admin-sec" id="edit"><h2>' . ($editing ? 'Edit note' : 'Add a note') . '</h2><form class="form-card" method="post" action="admin-notes" enctype="multipart/form-data">' . csrf_field() . '
<input type="hidden" name="action" value="save"><input type="hidden" name="id" value="' . h($form['id']) . '">
<label for="type">Kind of note</label><select id="type" name="type" required>' . $options(NOTE_TYPES, $form['type'], 'Choose one') . '</select>
<label for="title">Title</label><input type="text" id="title" name="title" maxlength="120" value="' . h($form['title']) . '">
<label for="person">Person <span class="opt">(optional)</span></label><input type="text" id="person" name="person" maxlength="80" value="' . h($form['person']) . '">
<label for="unit">Home <span class="opt">(optional)</span></label><select id="unit" name="unit">' . unit_options($form['unit'], 'No particular home') . '</select>
<label for="date">Date</label><input type="date" id="date" name="date" required value="' . h($form['date']) . '">
<label for="text">Notes</label><textarea id="text" name="text" rows="10">' . h($form['text']) . '</textarea>
<label for="file">Or upload a file <span class="opt">(.md or .txt, replaces the notes above)</span></label><input type="file" id="file" name="file" accept=".md,.txt,text/markdown,text/plain">
<button type="submit" class="btn">Save note</button>' . ($editing ? ' <a class="panel-link" href="admin-notes">Cancel</a>' : '') . '</form></section>';

$list = '<section class="admin-sec"><h2>Saved <span class="count">' . count($shown) . '</span></h2>
<form class="form-card" method="get" action="admin-notes"><label for="cat">Kind</label><select id="cat" name="cat">' . $options(NOTE_TYPES, $cat, 'All kinds') . '</select>
<label for="q">Search</label><input type="search" id="q" name="q" value="' . h($q) . '"><button type="submit" class="btn btn-ghost">Show</button></form>'
  . ($rows ?: '<p class="hint">' . ($all ? 'No notes match.' : 'No notes yet.') . '</p>') . '</section>';

$html = flash() . ($error ? msg(h($error), 'error') : '') . ($editing || $error ? $editor . $list : $list . $editor);

page('Admin notes', $html, 200, 'Only administrators can see these notes.', 'Admin <em>notes</em>');
