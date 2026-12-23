<?php
// Administrators only: a shared To do list of requests and follow-ups.
// Items are added here, show in the administrator's To do on the dashboard,
// and leave the list when marked done. Done items are kept below.
require __DIR__ . '/_lib.php';

$me = require_admin();
const TODO_TYPES = ['Request for association records', 'Request for an agenda item', 'Request for a special meeting',
  'Absentee ballot request', 'Proxy designation', 'Maintenance follow-up', 'Formal complaint to the board', 'Proposed rule or bylaw amendment'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $action = (string) ($_POST['action'] ?? '');
  if ($action === 'add') {
    $type = (string) ($_POST['type'] ?? '');
    $unit = (string) ($_POST['unit'] ?? '');
    $date = (string) ($_POST['date'] ?? '');
    $text = trim(mb_substr((string) ($_POST['text'] ?? ''), 0, 2000));
    if (!in_array($type, TODO_TYPES, true)) $error = 'Please choose what kind of item this is.';
    elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $error = 'Please give the date.';
    else {
      $item = ['id' => new_id(), 'type' => $type, 'unit' => in_array($unit, UNITS, true) ? $unit : '', 'date' => $date, 'text' => $text, 'by' => $me['id'], 'done' => ''];
      db_update(function (&$db) use ($item) { $db['admin_todo'][] = $item; });
      flash('Added to the list.');
      redirect(account_url('admin-todo'));
    }
  }
  if ($action === 'done' || $action === 'reopen') {
    $id = (string) ($_POST['id'] ?? '');
    db_update(function (&$db) use ($id, $action) {
      foreach ($db['admin_todo'] ?? [] as $i => $x) if ($x['id'] === $id) $db['admin_todo'][$i]['done'] = $action === 'done' ? date('c') : '';
    });
    flash($action === 'done' ? 'Marked done.' : 'Put back on the list.');
    redirect(account_url('admin-todo'));
  }
}

function todo_row($x) {
  $done = $x['done'] !== '';
  return '<div class="acct-row corr-row"><div><strong>' . h($x['type']) . '</strong><span class="when">' . h(date('M j, Y', strtotime($x['date'])))
    . ($x['unit'] !== '' ? ' · ' . h($x['unit']) : '') . ($done ? ' · Done ' . h(date('M j, Y', strtotime($x['done']))) : '') . '</span>'
    . ($x['text'] !== '' ? '<p class="corr-text">' . nl2br(h($x['text'])) . '</p>' : '')
    . '</div><div class="corr-side"><form method="post" action="admin-todo" class="corr-act">' . csrf_field()
    . '<input type="hidden" name="id" value="' . h($x['id']) . '"><input type="hidden" name="action" value="' . ($done ? 'reopen' : 'done') . '">'
    . '<button type="submit" class="btn btn-ghost">' . ($done ? 'Put back' : 'Done') . '</button></form></div></div>';
}

$all = db_read()['admin_todo'] ?? [];
$open = array_filter($all, function ($x) { return $x['done'] === ''; });
$done = array_reverse(array_filter($all, function ($x) { return $x['done'] !== ''; }));
usort($open, function ($a, $b) { return strcmp($a['date'], $b['date']); });

$options = '<option value="">Choose one</option>';
foreach (TODO_TYPES as $t) $options .= '<option>' . h($t) . '</option>';

$html = flash() . ($error ? msg(h($error), 'error') : '')
  . '<section class="admin-sec"><h2>Open <span class="count">' . count($open) . '</span></h2>'
  . ($open ? implode('', array_map('todo_row', $open)) : '<p class="hint">Nothing waiting.</p>') . '</section>'
  . '<section class="admin-sec"><h2>Add an item</h2><form class="form-card" method="post" action="admin-todo">' . csrf_field() . '
<input type="hidden" name="action" value="add">
<label for="type">What is it?</label><select id="type" name="type" required>' . $options . '</select>
<label for="unit">Home <span class="opt">(optional)</span></label><select id="unit" name="unit">' . unit_options('', 'No particular home') . '</select>
<label for="date">Date received</label><input type="date" id="date" name="date" required value="' . date('Y-m-d') . '">
<label for="text">Notes <span class="opt">(optional)</span></label><textarea id="text" name="text" rows="4" maxlength="2000"></textarea>
<button type="submit" class="btn">Add to the list</button></form></section>'
  . ($done ? '<section class="admin-sec"><details><summary>Done (' . count($done) . ')</summary>' . implode('', array_map('todo_row', $done)) . '</details></section>' : '');

page('Admin to do', $html, 200, 'Only administrators can see this list.', 'Admin <em>to do</em>');
