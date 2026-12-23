<?php
// Manage homes: the administrator's private record of each home. People (with or without an
// account), their contact details, and notes such as accessibility needs and tech support.
// Saved with the member records, outside the website. Nothing here is ever shown to other members.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

const NOTE_KINDS = ['Accessibility', 'Tech support', 'Other'];
const PERSON_ROLES = ['Owner', 'Renter', 'Household member'];
const CONTACT_PREFS = ['Phone', 'Text', 'Email', 'Mail'];
// Every contact field on a household record, in the order they are shown.
const PERSON_FIELDS = ['role' => 'Role', 'phone' => 'Phone', 'phone2' => 'Other phone', 'email' => 'Email', 'mailing' => 'Mailing address', 'prefers' => 'Prefers', 'emergency' => 'Emergency contact'];

// Handles the forms in this section. Returns a message, or null if the action is not one of ours.
function homes_action($action) {
  if (!in_array($action, ['person', 'person-merge', 'person-move', 'person-out', 'person-back', 'person-delete', 'home-note', 'home-note-delete', 'people-import'], true)) return null;
  $unit = in_array($_POST['unit'] ?? '', UNITS, true) ? $_POST['unit'] : '';
  $id = (string) ($_POST['pid'] ?? '');
  if ($action === 'person') {
    $p = ['id' => $id ?: new_id(), 'unit' => $unit, 'name' => clean($_POST['name'] ?? '', 80), 'phone' => clean($_POST['phone'] ?? '', 40),
      'email' => clean($_POST['email'] ?? '', 200), 'note' => clean($_POST['note'] ?? '', 500),
      'phone2' => clean($_POST['phone2'] ?? '', 40), 'mailing' => clean($_POST['mailing'] ?? '', 200), 'emergency' => clean($_POST['emergency'] ?? '', 200),
      'role' => in_array($_POST['role'] ?? '', PERSON_ROLES, true) ? $_POST['role'] : '', 'prefers' => in_array($_POST['prefers'] ?? '', CONTACT_PREFS, true) ? $_POST['prefers'] : '',
      'hide' => !empty($_POST['hide'])];
    if ($p['name'] === '') return 'Enter a name.';
    db_update(function (&$db) use ($p) {
      foreach ($db['people'] ?? [] as $i => $x) if ($x['id'] === $p['id']) { $db['people'][$i] = $p + $x; return; }
      $db['people'][] = $p;
    });
    return "Saved {$p['name']}.";
  }
  // Folds a duplicate entry into another person, or into a sign-in account. Nothing typed is thrown away.
  if ($action === 'person-merge') {
    [$type, $to] = array_pad(explode(':', (string) ($_POST['into'] ?? ''), 2), 2, '');
    return db_update(function (&$db) use ($id, $type, $to) {
      $find = function ($pid) use (&$db) { foreach ($db['people'] ?? [] as $i => $x) if ($x['id'] === $pid) return $i; return null; };
      $from = $find($id);
      $into = null; $m = null;
      if ($type === 'p') $into = $find($to);
      if ($type === 'm') {
        $j = find_member($db, 'id', $to);
        if ($j !== null) {
          $m = $db['members'][$j];
          $others = array_filter($db['people'] ?? [], function ($p) use ($m, $id) { return $p['id'] !== $id && $p['unit'] === ($m['unit'] ?? '') && !person_left($p); });
          $into = record_for($m, $others);
        }
      }
      if ($from === null || ($into === null && $m === null) || $into === $from) return 'Choose who this is the same person as.';
      $a = $db['people'][$from];
      // The account has no record of its own yet, so this entry becomes it.
      if ($into === null) {
        $db['people'][$from] = array_merge($a, ['unit' => (string) ($m['unit'] ?? ''), 'account' => $m['id'], 'left' => '']);
        $_POST['unit'] = $m['unit'] ?? '';
        return "Merged {$a['name']} with the account for {$m['name']}.";
      }
      $b = $db['people'][$into];
      $extra = [];
      foreach (['phone', 'phone2'] as $k) {
        $v = (string) ($a[$k] ?? '');
        $digits = function ($s) { return preg_replace('/\D/', '', (string) $s); };
        if ($v === '' || in_array($digits($v), [$digits($b['phone'] ?? ''), $digits($b['phone2'] ?? '')], true)) continue;
        if (($b['phone'] ?? '') === '') $b['phone'] = $v;
        elseif (($b['phone2'] ?? '') === '') $b['phone2'] = $v;
        else $extra[] = "Also phone $v";
      }
      foreach (['email', 'mailing', 'emergency', 'role', 'prefers'] as $k) {
        $v = (string) ($a[$k] ?? '');
        if ($v === '') continue;
        if (($b[$k] ?? '') === '') $b[$k] = $v;
        elseif (strcasecmp($b[$k], $v) !== 0) $extra[] = 'Also ' . strtolower(PERSON_FIELDS[$k]) . " $v";
      }
      if (strcasecmp($a['name'], $b['name']) !== 0) $extra[] = "Also listed as {$a['name']}";
      $b['note'] = implode('. ', array_filter(array_merge([$b['note'], $a['note']], $extra)));
      $b['hide'] = !empty($a['hide']) || !empty($b['hide']);
      if ($m !== null) $b['account'] = $m['id'];
      elseif (empty($b['account']) && !empty($a['account'])) $b['account'] = $a['account'];
      $db['people'][$into] = $b;
      array_splice($db['people'], $from, 1);
      $_POST['unit'] = $b['unit'];
      return "Merged {$a['name']} into {$b['name']}.";
    });
  }
  if ($action === 'person-move') {
    if ($unit === '') return 'Choose the home first.';
    db_update(function (&$db) use ($id, $unit) { foreach ($db['people'] ?? [] as $i => $x) if ($x['id'] === $id) $db['people'][$i]['unit'] = $unit; });
    return 'Moved to ' . unit_label($unit) . '.';
  }
  // Moving out keeps the person in the home's history.
  if ($action === 'person-out' || $action === 'person-back') {
    db_update(function (&$db) use ($id, $action) {
      foreach ($db['people'] ?? [] as $i => $x) if ($x['id'] === $id) $db['people'][$i]['left'] = $action === 'person-out' ? date('Y-m-d') : '';
    });
    return $action === 'person-out' ? 'Moved to past residents.' : 'Moved back to current residents.';
  }
  if ($action === 'home-note') {
    $kind = in_array($_POST['kind'] ?? '', NOTE_KINDS, true) ? $_POST['kind'] : 'Other';
    $text = trim(mb_substr((string) ($_POST['text'] ?? ''), 0, 4000));
    if ($text === '') return 'Write the note first.';
    $n = ['board' => !empty($_POST['board']), 'id' => new_id(), 'type' => $kind, 'unit' => $unit, 'person' => '', 'date' => date('Y-m-d'), 'title' => '', 'text' => $text, 'updated' => date('c')];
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
  $pick = function ($label, $name, $list) use ($p) { $o = '<option value="">Not recorded</option>'; foreach ($list as $v) $o .= '<option' . (($p[$name] ?? '') === $v ? ' selected' : '') . '>' . $v . '</option>'; return '<label>' . $label . '<select name="' . $name . '">' . $o . '</select></label>'; };
  return $i('Name', 'name') . $pick('Role', 'role', PERSON_ROLES) . $i('Phone', 'phone', 'tel', 40) . $i('Other phone', 'phone2', 'tel', 40) . $i('Email', 'email', 'email', 200)
    . $i('Mailing address, if different', 'mailing', 'text', 200) . $pick('Prefers to be reached by', 'prefers', CONTACT_PREFS) . $i('Emergency contact name and phone', 'emergency', 'text', 200) . $i('Note (administrators only)', 'note', 'text', 500)
    . '<label>Home<select name="unit">' . unit_options($p['unit'] ?? '', 'No home on record') . '</select></label>'
    . '<label class="check"><input type="checkbox" name="hide" value="1"' . (!empty($p['hide']) ? ' checked' : '') . '> Hide contact details from the board</label>';
}

function contact_line($phone, $email) {
  return ($phone !== '' ? '<a href="tel:' . h(preg_replace('/[^0-9+]/', '', $phone)) . '">' . h($phone) . '</a>' : '')
    . ($phone !== '' && $email !== '' ? ' · ' : '') . ($email !== '' ? '<a href="mailto:' . h($email) . '">' . h($email) . '</a>' : '');
}

// A person has left if they were moved out, or were recorded as a former resident before moving out was tracked.
function person_left($p) { return isset($p['left']) ? $p['left'] !== '' : (bool) preg_match('/^Former (resident|owner)/i', $p['note']); }

// The record that belongs to an account: the same home, with the same email or first name.
function record_for($m, $people) {
  foreach ($people as $k => $p) if (($p['account'] ?? '') === $m['id']) return $k;
  $people = array_filter($people, function ($p) { return empty($p['account']); });
  foreach ($people as $k => $p) if ($p['email'] !== '' && strcasecmp($p['email'], (string) $m['email']) === 0) return $k;
  $first = function ($n) { return mb_strtolower(explode(' ', trim((string) $n))[0]); };
  foreach ($people as $k => $p) if ($first($p['name']) === $first($m['name'])) return $k;
  return null;
}

function person_tools($p, $u, $left) {
  return '<details><summary>Edit</summary><form class="form-card" method="post" action="admin">' . csrf_field() . '<input type="hidden" name="action" value="person"><input type="hidden" name="pid" value="' . h($p['id']) . '">' . person_fields($p) . '<button type="submit" class="btn">Save</button></form>'
    . '<div class="acct-actions">' . home_form($left ? 'person-back' : 'person-out', ['pid' => $p['id'], 'unit' => $u], $left ? 'Living here again' : 'Moved out')
    . home_form('person-delete', ['pid' => $p['id'], 'unit' => $u], 'Delete for good', 'mini danger', 'Delete ' . $p['name'] . ' from this home’s records, including the history?') . '</div></details>';
}

// The picker for merging one entry into another person or account. $choices: value => label, keyed by home.
function merge_form($p, $u, $choices) {
  $o = '<option value="">Choose a person</option>';
  uksort($choices, function ($a, $b) use ($u) { return ($b === $u) <=> ($a === $u) ?: strcmp($a, $b); });
  foreach ($choices as $unit => $list) foreach ($list as $value => $label) if ($value !== 'p:' . $p['id']) $o .= '<option value="' . h($value) . '">' . h($label . ' · ' . ($unit === '' ? 'no home' : $unit)) . '</option>';
  return '<details><summary>Merge</summary>' . home_form('person-merge', ['pid' => $p['id'], 'unit' => $u], 'Merge', 'mini', 'Merge ' . $p['name'] . ' into the person chosen? This entry goes away.',
    '<label for="mg' . h($p['id']) . '">' . h($p['name']) . ' is the same person as</label><select id="mg' . h($p['id']) . '" name="into" required>' . $o . '</select>') . '</details>';
}

// $account: draws the sign-in details and controls for one account.
function homes_html($db, $account) {
  $notes = $db['admin_notes'] ?? [];
  $accounts = array_filter($db['members'], function ($m) { return !in_array($m['status'], ['pending', 'unverified'], true); });
  $out = '<section class="admin-sec" id="homes"><h2>Homes</h2><p class="soft">People move in and out. Notes and past residents stay with the home. Only administrators can see this.</p>';
  $choices = [];
  foreach ($accounts as $m) $choices[in_array($m['unit'] ?? '', UNITS, true) ? $m['unit'] : '']['m:' . $m['id']] = $m['name'] . ' (sign-in account)';
  foreach ($db['people'] ?? [] as $p) $choices[$p['unit']]['p:' . $p['id']] = $p['name'];
  foreach (array_merge(UNITS, ['']) as $u) {
    $here = []; $past = [];
    foreach ($db['people'] ?? [] as $p) if ($p['unit'] === $u) { if (person_left($p)) $past[] = $p; else $here[] = $p; }
    $mine = array_filter($notes, function ($n) use ($u) { return $n['unit'] === $u; });
    $acc = array_filter($accounts, function ($m) use ($u) { return (in_array($m['unit'] ?? '', UNITS, true) ? $m['unit'] : '') === $u; });
    $names = []; $body = '';
    foreach ($acc as $m) {
      $k = record_for($m, $here);
      $p = $k === null ? null : $here[$k];
      if ($p !== null) unset($here[$k]);
      $names[] = $p['name'] ?? $m['name'];
      $phone = (string) ($m['phone'] ?? '') !== '' ? $m['phone'] : ($p['phone'] ?? '');
      $body .= '<div class="home-person">' . $account($m, $p['name'] ?? $m['name'], contact_line((string) $phone, (string) $m['email']))
        . ($p !== null ? (($p['phone2'] ?? '') !== '' ? '<p>Other: ' . contact_line($p['phone2'], '') . '</p>' : '') . ($p['note'] !== '' ? '<p class="soft">' . h($p['note']) . '</p>' : '') . person_tools($p, $u, false)
          : '<details><summary>Add contact details</summary><form class="form-card" method="post" action="admin">' . csrf_field() . '<input type="hidden" name="action" value="person">' . person_fields(['unit' => $u, 'name' => $m['name'], 'email' => $m['email'], 'phone' => $phone]) . '<button type="submit" class="btn">Save</button></form></details>') . '</div>';
    }
    $card = function ($p, $left) use ($u) {
      return '<div class="home-person"><strong>' . h($p['name']) . '</strong>' . (($p['left'] ?? '') !== '' ? ' <span class="soft">Moved out ' . h(date('M Y', strtotime($p['left']))) . '</span>' : '')
        . '<p>' . contact_line($p['phone'], $p['email']) . '</p>' . (($p['phone2'] ?? '') !== '' ? '<p>Other: ' . contact_line($p['phone2'], '') . '</p>' : '') . ($p['note'] !== '' ? '<p class="soft">' . h($p['note']) . '</p>' : '') . person_tools($p, $u, $left) . '</div>';
    };
    foreach ($here as $p) {
      $names[] = $p['name'];
      $one = substr($card($p, false), 0, -6) . merge_form($p, $u, $choices) . '</div>';
      if ($u === '') $one = substr($one, 0, -6) . home_form('person-move', ['pid' => $p['id']], 'Move to this home', 'mini', '', '<label class="sr-only" for="mv' . h($p['id']) . '">Home for ' . h($p['name']) . '</label><select id="mv' . h($p['id']) . '" name="unit" required>' . unit_options('', 'Choose a home') . '</select>') . '</div>';
      $body .= $one;
    }
    foreach (array_reverse($mine) as $n) $body .= '<div class="home-note"><p class="soft">' . h(implode(' · ', array_filter([$n['type'], date('M j, Y', strtotime($n['date'])), $n['person'], $n['title'], !empty($n['board']) ? 'Board can see' : 'Admin only']))) . '</p><p class="corr-text">' . nl2br(h($n['text'])) . '</p>'
      . home_form('home-note-delete', ['pid' => $n['id'], 'unit' => $u], 'Delete note', 'mini danger', 'Delete this note?') . '</div>';
    if ($past) $body .= '<details><summary>Past residents (' . count($past) . ')</summary>' . implode('', array_map(function ($p) use ($card) { return $card($p, true); }, $past)) . '</details>';
    $kinds = '';
    foreach (NOTE_KINDS as $k) $kinds .= '<option>' . h($k) . '</option>';
    $body .= '<details><summary>Add a note</summary><form class="form-card" method="post" action="admin">' . csrf_field() . '<input type="hidden" name="action" value="home-note"><input type="hidden" name="unit" value="' . $u . '"><label>Kind<select name="kind">' . $kinds . '</select></label><label>Note<textarea name="text" rows="4" maxlength="4000" required></textarea></label><label class="check"><input type="checkbox" name="board" value="1"> The board can see this note</label><button type="submit" class="btn">Save note</button></form></details>'
      . '<details><summary>Add a person</summary><form class="form-card" method="post" action="admin">' . csrf_field() . '<input type="hidden" name="action" value="person">' . person_fields(['unit' => $u]) . '<button type="submit" class="btn">Add person</button></form></details>'
      . ($u === '' ? '' : '<details><summary>Invite someone to sign in</summary><form class="form-card" method="post" action="admin">' . csrf_field() . '<input type="hidden" name="action" value="add"><input type="hidden" name="unit" value="' . $u . '"><label>First name<input name="name" required maxlength="40"></label><label>Email<input name="email" type="email" required></label><label class="check"><input type="checkbox" name="admin" value="1"> Make this person an administrator</label><button type="submit" class="btn">Add and email an invitation</button></form></details>');
    $count = count($mine);
    $out .= '<details class="home" id="home-' . ($u ?: 'none') . '"><summary><strong>' . h($u === '' ? 'No home on record' : unit_label($u)) . '</strong><span>' . h($names ? implode(', ', $names) : 'Nobody on record') . ($count ? ' · ' . $count . ($count === 1 ? ' note' : ' notes') : '') . '</span></summary>' . $body . '</details>';
  }
  return $out . '<details class="home"><summary><strong>Add people from a list</strong><span>Upload a .csv file</span></summary><form class="form-card" method="post" action="admin" enctype="multipart/form-data">' . csrf_field()
    . '<input type="hidden" name="action" value="people-import"><label>File with the columns home, name, phone, email, note<input type="file" name="file" accept=".csv,text/csv" required></label><button type="submit" class="btn">Add these people</button></form></details></section>';
}
