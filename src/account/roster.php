<?php
// The master roster, by home, for administrators and EACA Board members.
// The board does not see contact details someone chose to hide, or notes marked for administrators only.
require __DIR__ . '/_lib.php';
require_once __DIR__ . '/_groups.php';
require __DIR__ . '/_homes.php';

$me = require_member();
$admin = !empty($me['admin']);
if (!$admin && !is_board_member($me)) { page('Not available', '<p>Only EACA Board members and the site administrator can open the roster.</p>', 403); exit; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $unit = in_array($_POST['unit'] ?? '', UNITS, true) ? $_POST['unit'] : '';
  $text = trim(mb_substr((string) ($_POST['text'] ?? ''), 0, 4000));
  if ($unit === '' || $text === '') flash('Write the note first.');
  else {
    $n = ['id' => new_id(), 'type' => in_array($_POST['kind'] ?? '', NOTE_KINDS, true) ? $_POST['kind'] : 'Other', 'unit' => $unit, 'person' => '', 'date' => date('Y-m-d'),
      'title' => $admin ? '' : 'From ' . display_name($me), 'text' => $text, 'updated' => date('c'), 'board' => !$admin || !empty($_POST['board'])];
    $family = ($_POST['about'] ?? '') === 'family';
    flash(db_update(function (&$db) use ($n, $unit, $family) {
      if ($family && !($n['family'] = family_now($db, $unit))) return 'Nobody lives there yet, so there is no family to attach the note to.';
      $db['admin_notes'][] = $n;
      return 'Note saved.';
    }));
  }
  redirect(account_url('roster') . ($unit ? '#home-' . $unit : ''));
}

$db = db_read();
$accounts = array_filter($db['members'], function ($m) { return !in_array($m['status'], ['pending', 'unverified'], true); });
$digits = function ($s) { return preg_replace('/\D/', '', (string) $s); };
$words = function ($s) { return preg_split('/[^\p{L}]+/u', mb_strtolower((string) $s), -1, PREG_SPLIT_NO_EMPTY); };
// Has this person hidden their details? Matched generously, so a nickname can't reveal them.
$hidden = function ($p) use ($accounts, $digits, $words) {
  if (!empty($p['hide'])) return true;
  foreach ($accounts as $m) {
    if (empty($m['hide_roster'])) continue;
    if (($p['account'] ?? '') === $m['id']) return true;
    if ($p['email'] !== '' && strcasecmp($p['email'], (string) $m['email']) === 0) return true;
    if ($digits($m['phone'] ?? '') !== '' && in_array($digits($m['phone']), [$digits($p['phone']), $digits($p['phone2'] ?? '')], true)) return true;
    if (($p['unit'] === ($m['unit'] ?? '') || $p['unit'] === '') && array_intersect($words($m['name']), $words($p['name']))) return true;
  }
  return false;
};

$line = function ($k, $v) {
  if (($k === 'phone' || $k === 'phone2')) $v = '<a href="tel:' . h(preg_replace('/[^0-9+]/', '', $v)) . '">' . h($v) . '</a>';
  elseif ($k === 'email') $v = '<a href="mailto:' . h($v) . '">' . h($v) . '</a>';
  else $v = h($v);
  return '<dt>' . PERSON_FIELDS[$k] . '</dt><dd>' . $v . '</dd>';
};
$card = function ($name, $fields, $hide, $note) use ($admin, $line) {
  $o = '<div class="home-person"><strong>' . h($name) . '</strong>' . ($hide ? ' <span class="tag">' . ($admin ? 'Hidden from the board' : 'Contact details hidden') . '</span>' : '');
  if ($admin || !$hide) {
    $rows = '';
    foreach (PERSON_FIELDS as $k => $label) if (($fields[$k] ?? '') !== '') $rows .= $line($k, $fields[$k]);
    $o .= $rows ? '<dl class="roster-fields">' . $rows . '</dl>' : '<p class="soft">No contact details recorded.</p>';
  }
  return $o . ($admin && $note !== '' ? '<p class="soft">' . h($note) . '</p>' : '') . '</div>';
};

$out = flash() . ($admin ? '<p><a class="panel-link" href="admin#homes">Edit in Manage homes <span aria-hidden="true">→</span></a></p>' : '');
foreach (UNITS as $u) {
  $here = array_filter($db['people'] ?? [], function ($p) use ($u) { return $p['unit'] === $u && !person_left($p); });
  $body = '';
  foreach ($accounts as $m) {
    if (($m['unit'] ?? '') !== $u) continue;
    $k = record_for($m, $here);
    $p = $k === null ? ['unit' => $u, 'name' => $m['name'], 'phone' => '', 'email' => '', 'note' => ''] : $here[$k];
    if ($k !== null) unset($here[$k]);
    $p['email'] = $p['email'] ?: $m['email'];
    $p['phone'] = !empty($m['phone']) ? $m['phone'] : $p['phone'];
    $body .= $card($p['name'], $p, !empty($m['hide_roster']) || $hidden($p), $p['note']);
  }
  foreach ($here as $p) $body .= $card($p['name'], $p, $hidden($p), $p['note']);
  $now = family_now($db, $u);
  foreach (array_reverse($db['admin_notes'] ?? []) as $n) {
    $family = family_note($n, $now);
    if ((!$family && !house_note($n, $u)) || (!$admin && empty($n['board']))) continue;
    $body .= '<div class="home-note"><p class="soft">' . h(implode(' · ', array_filter([$family ? 'Family' : 'House', $n['type'], date('M j, Y', strtotime($n['date'])), $n['title'], $admin && empty($n['board']) ? 'Admin only' : '']))) . '</p><p class="corr-text">' . nl2br(h($n['text'])) . '</p></div>';
  }
  $kinds = '';
  foreach (NOTE_KINDS as $k) $kinds .= '<option>' . h($k) . '</option>';
  $out .= '<section class="admin-sec roster-home" id="home-' . $u . '"><h2>' . h($u) . '</h2>' . ($body ?: '<p class="hint">Nobody on record.</p>')
    . '<details><summary>Add a note</summary><form class="form-card" method="post" action="roster">' . csrf_field() . '<input type="hidden" name="unit" value="' . $u . '">' . about_field((bool) $now) . '<label>Kind<select name="kind">' . $kinds . '</select></label><label>Note<textarea name="text" rows="4" maxlength="4000" required></textarea></label>'
    . ($admin ? '<label class="check"><input type="checkbox" name="board" value="1"> The board can see this note</label>' : '<p class="hint">The board and administrators can see this note.</p>') . '<button type="submit" class="btn">Save note</button></form></details></section>';
}

page('Roster', $out, 200, '', null, false);
