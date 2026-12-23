<?php
// Manage members: the administrator's private record of each home. People (with or without an
// account), their contact details, and notes such as accessibility needs and tech support.
// Saved with the member records, outside the website. Nothing here is ever shown to other members.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

const NOTE_KINDS = ['Accessibility', 'Tech support', 'Other'];

// Handles the forms in this section. Returns a message, or null if the action is not one of ours.
function homes_action($action) {
  if (!in_array($action, ['person', 'person-delete', 'home-note', 'home-note-delete', 'people-import'], true)) return null;
  $unit = in_array($_POST['unit'] ?? '', UNITS, true) ? $_POST['unit'] : '';
  $id = (string) ($_POST['pid'] ?? '');
  if ($action === 'person') {
    $p = ['id' => $id ?: new_id(), 'unit' => $unit, 'name' => clean($_POST['name'] ?? '', 80), 'phone' => clean($_POST['phone'] ?? '', 40),
      'email' => clean($_POST['email'] ?? '', 200), 'note' => clean($_POST['note'] ?? '', 500)];
    if ($p['name'] === '') return 'Enter a name.';
    db_update(function (&$db) use ($p) {
      foreach ($db['people'] ?? [] as $i => $x) if ($x['id'] === $p['id']) { $db['people'][$i] = $p; return; }
      $db['people'][] = $p;
    });
    return "Saved {$p['name']}.";
  }
  if ($action === 'home-note') {
    $kind = in_array($_POST['kind'] ?? '', NOTE_KINDS, true) ? $_POST['kind'] : 'Other';
    $text = trim(mb_substr((string) ($_POST['text'] ?? ''), 0, 4000));
    if ($text === '') return 'Write the note first.';
    $n = ['id' => new_id(), 'type' => $kind, 'unit' => $unit, 'person' => '', 'date' => date('Y-m-d'), 'title' => '', 'text' => $text, 'updated' => date('c')];
    db_update(function (&$db) use ($n) { $db['admin_notes'][] = $n; });
    return 'Note saved.';
  }
  if ($action === 'person-delete' || $action === 'home-note-delete') {
    $key = $action === 'person-delete' ? 'people' : 'admin_notes';
    db_update(function (&$db) use ($key, $id) { $db[$key] = array_values(array_filter($db[$key] ?? [], function ($x) use ($id) { return $x['id'] !== $id; })); });
    return 'Deleted.';
  }
  // A list in CSV form: home, name, phone, email, note. A person already on record is left as they are.
  $f = $_FILES['file'] ?? null;
  if (!$f || ($f['error'] ?? 4) !== UPLOAD_ERR_OK || $f['size'] > 100000 || !preg_match('/\.csv$/i', $f['name'])) return 'Choose a .csv file under 100 KB.';
  $in = fopen($f['tmp_name'], 'r');
  $head = array_map(function ($c) { return strtolower(trim((string) $c, " \t\xEF\xBB\xBF")); }, (array) fgetcsv($in, null, ',', '"', ''));
  if (!in_array('name', $head, true)) return 'The first row needs the column names, including “name”.';
  $rows = [];
  while (($r = fgetcsv($in, null, ',', '"', '')) !== false) {
    $c = [];
    foreach ($head as $i => $k) $c[$k] = (string) ($r[$i] ?? '');
    if (!mb_check_encoding(implode('', $c), 'UTF-8') || clean($c['name'] ?? '', 80) === '') continue;
    $u = strtoupper(trim($c['home'] ?? ''));
    $rows[] = ['id' => new_id(), 'unit' => in_array($u, UNITS, true) ? $u : '', 'name' => clean($c['name'], 80), 'phone' => clean($c['phone'] ?? '', 40),
      'email' => clean($c['email'] ?? '', 200), 'note' => clean($c['note'] ?? '', 500)];
  }
  $added = db_update(function (&$db) use ($rows) {
    $have = [];
    foreach ($db['people'] ?? [] as $x) $have[$x['unit'] . '|' . mb_strtolower($x['name'])] = true;
    $n = 0;
    foreach ($rows as $p) {
      $k = $p['unit'] . '|' . mb_strtolower($p['name']);
      if (!isset($have[$k])) { $db['people'][] = $p; $have[$k] = true; $n++; }
    }
    return $n;
  });
  return "Added $added " . ($added === 1 ? 'person' : 'people') . '.';
}

function home_form($action, $fields, $label, $class = 'mini', $confirm = '', $extra = '') {
  $o = '<form method="post" action="admin"' . ($confirm ? ' onsubmit="return confirm(\'' . h($confirm) . '\')"' : '') . '>' . csrf_field() . '<input type="hidden" name="action" value="' . $action . '">';
  foreach ($fields as $k => $v) $o .= '<input type="hidden" name="' . $k . '" value="' . h($v) . '">';
  return $o . $extra . '<button type="submit" class="' . $class . '">' . $label . '</button></form>';
}

function person_fields($p) {
  $i = function ($label, $name, $type = 'text', $max = 80) use ($p) { return '<label>' . $label . '<input type="' . $type . '" name="' . $name . '" maxlength="' . $max . '" value="' . h($p[$name] ?? '') . '"' . ($name === 'name' ? ' required' : '') . '></label>'; };
  return $i('Name', 'name') . $i('Phone', 'phone', 'tel', 40) . $i('Email', 'email', 'email', 200) . $i('Private note', 'note', 'text', 500)
    . '<label>Home<select name="unit">' . unit_options($p['unit'] ?? '', 'No home on record') . '</select></label>';
}

function contact_line($phone, $email) {
  return ($phone !== '' ? '<a href="tel:' . h(preg_replace('/[^0-9+]/', '', $phone)) . '">' . h($phone) . '</a>' : '')
    . ($phone !== '' && $email !== '' ? ' · ' : '') . ($email !== '' ? '<a href="mailto:' . h($email) . '">' . h($email) . '</a>' : '');
}

function homes_html($db) {
  $people = $db['people'] ?? [];
  $notes = $db['admin_notes'] ?? [];
  $accounts = array_filter($db['members'], function ($m) { return !in_array($m['status'], ['pending', 'unverified'], true); });
  $out = '<section class="admin-sec" id="homes"><h2>Homes</h2><p class="soft">Private to administrators. Members never see this.</p>';
  foreach (array_merge(UNITS, ['']) as $u) {
    $here = array_filter($people, function ($p) use ($u) { return $p['unit'] === $u; });
    $mine = array_filter($notes, function ($n) use ($u) { return $n['unit'] === $u; });
    $acc = $u === '' ? [] : array_filter($accounts, function ($m) use ($u) { return ($m['unit'] ?? '') === $u; });
    $names = array_unique(array_merge(array_map(function ($p) { return $p['name']; }, $here), array_map(function ($m) { return $m['name']; }, $acc)));
    $body = '';
    foreach ($acc as $m) $body .= '<div class="home-person"><strong>' . h($m['name']) . '</strong> <span class="tag">Has an account</span><p>' . contact_line((string) ($m['phone'] ?? ''), (string) $m['email']) . '</p></div>';
    foreach ($here as $p) $body .= '<div class="home-person"><strong>' . h($p['name']) . '</strong><p>' . contact_line($p['phone'], $p['email']) . '</p>' . ($p['note'] !== '' ? '<p class="soft">' . h($p['note']) . '</p>' : '')
      . '<details><summary>Edit</summary><form class="form-card" method="post" action="admin">' . csrf_field() . '<input type="hidden" name="action" value="person"><input type="hidden" name="pid" value="' . h($p['id']) . '">' . person_fields($p) . '<button type="submit" class="btn">Save</button></form>'
      . home_form('person-delete', ['pid' => $p['id'], 'unit' => $u], 'Delete this person', 'mini danger', 'Delete ' . $p['name'] . ' from your records?') . '</details></div>';
    foreach (array_reverse($mine) as $n) $body .= '<div class="home-note"><p class="soft">' . h(implode(' · ', array_filter([$n['type'], date('M j, Y', strtotime($n['date'])), $n['person'], $n['title']]))) . '</p><p class="corr-text">' . nl2br(h($n['text'])) . '</p>'
      . home_form('home-note-delete', ['pid' => $n['id'], 'unit' => $u], 'Delete note', 'mini danger', 'Delete this note?') . '</div>';
    $kinds = '';
    foreach (NOTE_KINDS as $k) $kinds .= '<option>' . h($k) . '</option>';
    $body .= '<details><summary>Add a note</summary><form class="form-card" method="post" action="admin">' . csrf_field() . '<input type="hidden" name="action" value="home-note"><input type="hidden" name="unit" value="' . $u . '"><label>Kind<select name="kind">' . $kinds . '</select></label><label>Note<textarea name="text" rows="4" maxlength="4000" required></textarea></label><button type="submit" class="btn">Save note</button></form></details>'
      . '<details><summary>Add a person</summary><form class="form-card" method="post" action="admin">' . csrf_field() . '<input type="hidden" name="action" value="person">' . person_fields(['unit' => $u]) . '<button type="submit" class="btn">Add person</button></form></details>';
    $count = count($mine);
    $out .= '<details class="home" id="home-' . ($u ?: 'none') . '"><summary><strong>' . h($u === '' ? 'No home on record' : unit_label($u)) . '</strong><span>' . h($names ? implode(', ', $names) : 'No name yet') . ($count ? ' · ' . $count . ($count === 1 ? ' note' : ' notes') : '') . '</span></summary>' . $body . '</details>';
  }
  return $out . '<details class="home"><summary><strong>Add people from a list</strong><span>Upload a .csv file</span></summary><form class="form-card" method="post" action="admin" enctype="multipart/form-data">' . csrf_field()
    . '<input type="hidden" name="action" value="people-import"><label>File with the columns home, name, phone, email, note<input type="file" name="file" accept=".csv,text/csv" required></label><button type="submit" class="btn">Add these people</button></form></details></section>';
}
