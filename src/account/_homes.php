<?php
// The household list on the Neighbors page. Members see what neighbors chose to share. Administrators
// and EACA Board members also see and keep the private record of each home: people (with or without
// an account), contact details and notes. Saved with the member records, outside the website.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

const NOTE_KINDS = ['Accessibility', 'Tech support', 'Other'];
const PERSON_ROLES = ['Owner', 'Renter', 'Household member'];
const CONTACT_PREFS = ['Phone', 'Text', 'Email', 'Mail'];
// Every contact field on a household record, in the order they are shown.
const PERSON_FIELDS = ['role' => 'Role', 'phone' => 'Phone', 'phone2' => 'Other phone', 'email' => 'Email', 'mailing' => 'Mailing address', 'prefers' => 'Prefers', 'emergency' => 'Emergency contact'];

// A note is about the house (it stays with the address) or about the family (it follows the people).
// A family note lists who it is about: record ids, and 'm:ID' for people who sign in.
function family_keys($people) {
  $keys = [];
  foreach ($people as $x) {
    if (!empty($x['p'])) $keys[] = $x['p']['id'];
    if (!empty($x['m'])) $keys[] = 'm:' . $x['m']['id'];
    if (!empty($x['p']['account'])) $keys[] = 'm:' . $x['p']['account'];
  }
  return array_values(array_unique($keys));
}
function family_now($db, $u) { return $u === '' ? [] : family_keys(array_filter(home_people($db, $u), function ($x) { return !$x['left']; })); }
function family_note($n, $keys) { return !empty($n['family']) && array_intersect($n['family'], $keys); }
function house_note($n, $u) { return empty($n['family']) && $n['unit'] === $u; }

// Who may see and keep the private records.
function is_staff($m) { return !empty($m['admin']) || !empty($m['board']); }

// Handles the forms in this section. Returns a message, or null if the action is not one of ours.
function homes_action($action, $me) {
  if (!in_array($action, ['person', 'person-merge', 'person-move', 'person-out', 'person-back', 'person-delete', 'home-note', 'home-note-about', 'home-note-delete'], true)) return null;
  if (!is_staff($me)) return 'Only administrators and EACA Board members can change household records.';
  $admin = !empty($me['admin']);
  // Merging and deleting can’t be undone, so they stay with the administrator.
  if (!$admin && in_array($action, ['person-merge', 'person-delete', 'home-note-delete'], true)) return 'Only an administrator can do that.';
  $unit = in_array($_POST['unit'] ?? '', UNITS, true) ? $_POST['unit'] : '';
  $id = (string) ($_POST['pid'] ?? '');
  if ($action === 'person') {
    $p = ['id' => $id ?: new_id(), 'unit' => $unit, 'name' => clean($_POST['name'] ?? '', 80), 'phone' => clean($_POST['phone'] ?? '', 40),
      'email' => clean($_POST['email'] ?? '', 200), 'note' => clean($_POST['note'] ?? '', 500),
      'phone2' => clean($_POST['phone2'] ?? '', 40), 'mailing' => clean($_POST['mailing'] ?? '', 200), 'emergency' => clean($_POST['emergency'] ?? '', 200),
      'role' => in_array($_POST['role'] ?? '', PERSON_ROLES, true) ? $_POST['role'] : '', 'prefers' => in_array($_POST['prefers'] ?? '', CONTACT_PREFS, true) ? $_POST['prefers'] : ''];
    if ($p['name'] === '') return 'Enter a name.';
    $account = (string) ($_POST['account'] ?? '');
    if ($account !== '') $p['account'] = $account;
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_POST['left'] ?? '')) ? $_POST['left'] : '';
    if (!empty($_POST['gone'])) $p['left'] = $date ?: date('Y-m-d');
    elseif (isset($_POST['has_gone'])) $p['left'] = '';
    db_update(function (&$db) use ($p, $account, $admin) {
      // Someone who signs in takes their account to the home chosen here. Only an administrator can move an account.
      if ($account !== '') {
        $j = find_member($db, 'id', $account);
        if ($j !== null) { if ($admin) $db['members'][$j]['unit'] = $p['unit']; else $p['unit'] = (string) ($db['members'][$j]['unit'] ?? ''); }
      }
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
      $kept = $into === null ? $id : $db['people'][$into]['id'];
      foreach ($db['admin_notes'] ?? [] as $i => $n) if (in_array($id, $n['family'] ?? [], true)) $db['admin_notes'][$i]['family'][] = $kept;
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
    $n = ['id' => new_id(), 'type' => $kind, 'unit' => $unit, 'person' => '', 'date' => date('Y-m-d'), 'title' => $admin ? '' : 'From ' . display_name($me), 'text' => $text, 'updated' => date('c')];
    $family = ($_POST['about'] ?? '') === 'family';
    return db_update(function (&$db) use ($n, $unit, $family) {
      if ($family && !($n['family'] = family_now($db, $unit))) return 'Nobody lives there yet, so there is no family to attach the note to.';
      $db['admin_notes'][] = $n;
      return 'Note saved.';
    });
  }
  // Switches a note between the house and the family living there now.
  if ($action === 'home-note-about') {
    return db_update(function (&$db) use ($id, $unit) {
      foreach ($db['admin_notes'] ?? [] as $i => $n) {
        if ($n['id'] !== $id) continue;
        if (!empty($n['family'])) { unset($db['admin_notes'][$i]['family']); $db['admin_notes'][$i]['unit'] = $unit; return 'Now a house note.'; }
        $keys = family_now($db, $unit);
        if (!$keys) return 'Nobody lives there yet.';
        $db['admin_notes'][$i]['family'] = $keys;
        return 'Now a family note.';
      }
      return 'That note is gone.';
    });
  }
  $key = $action === 'person-delete' ? 'people' : 'admin_notes';
  db_update(function (&$db) use ($key, $id) {
    // A family note goes when the last person it is about is deleted.
    if ($key === 'people') foreach ($db['people'] ?? [] as $p) {
      if ($p['id'] !== $id) continue;
      $gone = array_merge([$id], empty($p['account']) ? [] : ['m:' . $p['account']]);
      foreach ($db['admin_notes'] ?? [] as $i => $n) {
        if (empty($n['family']) || !array_intersect($n['family'], $gone)) continue;
        $rest = array_values(array_diff($n['family'], $gone));
        if ($rest) $db['admin_notes'][$i]['family'] = $rest; else unset($db['admin_notes'][$i]);
      }
    }
    $db[$key] = array_values(array_filter($db[$key] ?? [], function ($x) use ($id) { return $x['id'] !== $id; }));
  });
  return 'Deleted.';
}

function home_form($action, $fields, $label, $class = 'mini', $confirm = '', $extra = '') {
  $o = '<form method="post" action="neighbors"' . ($confirm ? ' onsubmit="return confirm(\'' . h($confirm) . '\')"' : '') . '>' . csrf_field() . '<input type="hidden" name="action" value="' . $action . '">';
  foreach ($fields as $k => $v) $o .= '<input type="hidden" name="' . $k . '" value="' . h($v) . '">';
  return $o . $extra . '<button type="submit" class="' . $class . '">' . $label . '</button></form>';
}

function person_fields($p) {
  $i = function ($label, $name, $type = 'text', $max = 80) use ($p) { return '<label>' . $label . '<input type="' . $type . '" name="' . $name . '" maxlength="' . $max . '" value="' . h($p[$name] ?? '') . '"' . ($name === 'name' ? ' required' : '') . '></label>'; };
  $pick = function ($label, $name, $list) use ($p) { $o = '<option value="">Not recorded</option>'; foreach ($list as $v) $o .= '<option' . (($p[$name] ?? '') === $v ? ' selected' : '') . '>' . $v . '</option>'; return '<label>' . $label . '<select name="' . $name . '">' . $o . '</select></label>'; };
  return $i('Name', 'name') . $pick('Role', 'role', PERSON_ROLES) . $i('Phone', 'phone', 'tel', 40) . $i('Other phone', 'phone2', 'tel', 40) . $i('Email', 'email', 'email', 200)
    . $i('Mailing address, if different', 'mailing', 'text', 200) . $pick('Prefers to be reached by', 'prefers', CONTACT_PREFS) . $i('Emergency contact name and phone', 'emergency', 'text', 200) . $i('Note', 'note', 'text', 500)
    . '<label>Home<select name="unit">' . unit_options($p['unit'] ?? '', 'No home on record') . '</select></label>';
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
  return '<details><summary>Edit</summary><form class="form-card" method="post" action="neighbors">' . csrf_field() . '<input type="hidden" name="action" value="person"><input type="hidden" name="pid" value="' . h($p['id']) . '">' . person_fields($p) . '<button type="submit" class="btn">Save</button></form>'
    . '<div class="acct-actions">' . home_form($left ? 'person-back' : 'person-out', ['pid' => $p['id'], 'unit' => $u], $left ? 'Living here again' : 'Moved out')
    . home_form('person-delete', ['pid' => $p['id'], 'unit' => $u], 'Delete for good', 'mini danger', 'Delete ' . $p['name'] . ' from this home’s records, including the history?') . '</div></details>';
}

// The picker for merging a duplicate into the person being looked at elsewhere. $choices: value => label.
function merge_form($p, $u, $choices) {
  $o = '<option value="">Choose a person</option>';
  foreach ($choices as $value => $label) if ($value !== 'p:' . $p['id']) $o .= '<option value="' . h($value) . '">' . h($label) . '</option>';
  return '<section class="admin-sec"><h2>Duplicate?</h2>' . home_form('person-merge', ['pid' => $p['id'], 'unit' => $u], 'Merge', 'btn btn-ghost', 'Merge ' . $p['name'] . ' into the person chosen? This entry goes away.',
    '<label for="into">' . h($p['name']) . ' is the same person as</label><select id="into" name="into" required>' . $o . '</select>') . '</section>';
}

function home_url($u, $person = '') { return 'neighbors?home=' . ($u === '' ? 'none' : $u) . ($person !== '' ? '&person=' . rawurlencode($person) : ''); }
function back_link($href, $label) { return '<a class="back-link" href="' . h($href) . '"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12H4M11 5l-7 7 7 7"/></svg><span>' . h($label) . '</span></a>'; }

// Everyone at one home: ['key', 'name', 'p' => record or null, 'm' => account or null, 'left'].
function home_people($db, $u) {
  $records = array_filter($db['people'] ?? [], function ($p) use ($u) { return $p['unit'] === $u; });
  $here = array_filter($records, function ($p) { return !person_left($p); });
  $out = [];
  foreach ($db['members'] as $m) {
    if (in_array($m['status'], ['pending', 'unverified'], true) || (in_array($m['unit'] ?? '', UNITS, true) ? $m['unit'] : '') !== $u) continue;
    $k = record_for($m, $here);
    $p = $k === null ? null : $here[$k];
    if ($k !== null) unset($here[$k]);
    $out[] = ['key' => $p['id'] ?? 'm:' . $m['id'], 'name' => $p['name'] ?? $m['name'], 'p' => $p, 'm' => $m, 'left' => false];
  }
  foreach ($here as $p) $out[] = ['key' => $p['id'], 'name' => $p['name'], 'p' => $p, 'm' => null, 'left' => false];
  foreach ($records as $p) if (person_left($p)) $out[] = ['key' => $p['id'], 'name' => $p['name'], 'p' => $p, 'm' => null, 'left' => true];
  return $out;
}

// Gray text is private. What neighbors can see is wrapped to show in the main text color.
function seen($v) { return '<span class="shared">' . h($v) . '</span>'; }

// Has this member chosen to show neighbors this value?
function is_shared($m, $field, $value = '') {
  if (!$m || !in_array($field, (array) ($m['share'] ?? []), true)) return false;
  if ($field === 'phone') return preg_replace('/\D/', '', $value) === preg_replace('/\D/', '', (string) ($m['phone'] ?? ''));
  if ($field === 'email') return strcasecmp($value, (string) $m['email']) === 0;
  return true;
}

function acct_button($action, $id, $label, $class = '', $confirm = '', $extra = '') {
  return '<form method="post" action="admin"' . ($confirm ? ' onsubmit="return confirm(\'' . h($confirm) . '\')"' : '') . '>' . csrf_field()
    . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="id" value="' . h($id) . '">' . $extra
    . '<button type="submit" class="mini ' . $class . '">' . $label . '</button></form>';
}

// The sign-in details and controls for one account. Administrators only.
function account_controls($m, $me) {
  $back = '<input type="hidden" name="back" value="' . h($m['unit'] ?? '') . '">';
  $b = function ($action, $label, $class = '', $confirm = '') use ($m, $back) { return acct_button($action, $m['id'], $label, $class, $confirm, $back); };
  $tags = '<span class="tag">Signs in as ' . h(username($m)) . '</span>' . ($m['status'] === 'invited' ? '<span class="tag wait">Invited, no password yet</span>' : '') . (!empty($m['admin']) ? '<span class="tag">Administrator</span>' : '') . (!empty($m['board']) ? '<span class="tag">EACA Board</span>' : '') . (!empty($m['limited']) ? '<span class="tag">Restricted owner</span>' : '') . (!empty($m['ebal']) ? '<span class="tag">Ballots by ' . (($m['ballot_via'] ?? '') === 'email' ? 'email' : 'app notification') . '</span>' : '');
  $acts = ($m['status'] === 'invited' ? $b('resend', 'Resend invitation') : '')
    . $b('board', empty($m['board']) ? 'Mark as EACA Board' : 'Unmark EACA Board')
    . $b('limited', empty($m['limited']) ? 'Make restricted owner' : 'Remove restriction')
    . $b('admin', empty($m['admin']) ? 'Make administrator' : 'Remove administrator')
    . ($m['id'] === $me['id'] ? '' : (empty($m['unit']) ? '' : $b('moveout', 'Moved out', '', $m['name'] . ' moved out? Their sign-in closes and they stay in this home’s history.')) . $b('remove', 'Remove account', 'danger', 'Remove ' . $m['name'] . '’s account? Nothing is added to the home’s history.'));
  return '<span class="tags">' . $tags . '</span><div class="acct-actions">' . $acts . '</div>';
}

function person_row($u, $x) {
  $phone = (string) ($x['m']['phone'] ?? '') ?: (string) ($x['p']['phone'] ?? '');
  $email = (string) ($x['m']['email'] ?? '') ?: (string) ($x['p']['email'] ?? '');
  $m = $x['m'];
  $lines = '';
  foreach (['phone' => $phone, 'email' => $email] as $field => $v) if ($v !== '') $lines .= '<small>' . (is_shared($m, $field, $v) ? seen($v) : h($v)) . '</small>';
  return '<a class="person-row" href="' . h(home_url($u, $x['key'])) . '"><span><strong' . (is_shared($m, 'name') ? '' : ' class="soft"') . '>' . h($x['name']) . '</strong>' . ($lines ?: '<small>No contact details</small>') . '</span><span aria-hidden="true">›</span></a>';
}

// What this home’s members chose to share.
function shared_at($db, $u) {
  $out = [];
  foreach ($db['members'] as $m) {
    if ($m['status'] !== 'active' || empty($m['share']) || ($m['unit'] ?? '') !== $u) continue;
    $x = ['name' => is_shared($m, 'name') ? $m['name'] : '', 'phone' => is_shared($m, 'phone', (string) ($m['phone'] ?? '')) ? (string) ($m['phone'] ?? '') : '', 'email' => is_shared($m, 'email', $m['email']) ? $m['email'] : ''];
    if (implode('', $x) !== '') $out[] = $x;
  }
  return $out;
}

// Account and document requests waiting for the administrator. Empty when there are none.
function requests_html($db) {
  $pending = array_filter($db['members'], function ($m) { return $m['status'] === 'pending'; });
  $button = 'acct_button';
  $html = '';
  if ($pending) {
    $html .= '<section class="admin-sec" id="requests"><h2>Account requests</h2>';
    foreach ($pending as $m) {
      $same = [];
      foreach ($db['members'] as $x) {
        if ($x['id'] === $m['id'] || $x['status'] === 'unverified') continue;
        if ($x['email'] === $m['email']) $same['email'] = 'Same email as ' . display_name($x);
        if (($x['unit'] ?? $x['req_unit'] ?? '') === ($m['req_unit'] ?? '') && strcasecmp(explode(' ', trim($x['name']))[0], explode(' ', trim($m['name']))[0]) === 0) $same['name'] = 'Same name and home as another account';
      }
      $html .= '<div class="acct-row"><div><strong>' . h($m['name']) . '</strong><span>' . h($m['address']) . '</span><span>' . h($m['email']) . '</span>'
        . implode('', array_map(function ($t) { return '<span class="tag wait">' . h($t) . '</span>'; }, $same))
        . ($m['note'] ? '<span class="note">“' . h($m['note']) . '”</span>' : '') . '<span class="when">Requested ' . h(date('M j, Y', strtotime($m['created']))) . '</span></div>'
        . '<div class="acct-actions">' . $button('approve', $m['id'], 'Approve', 'primary') . $button('decline', $m['id'], 'Decline', '', 'Decline this request? No email is sent.') . '</div></div>';
    }
    $html .= '</section>';
  }

  $reqs = $db['doc_requests'] ?? [];
  if ($reqs) {
    $html .= '<section class="admin-sec" id="doc-requests"><h2>Document requests <span class="count">' . count($reqs) . '</span></h2>';
    foreach ($reqs as $r) {
      $j = find_member($db, 'id', $r['m']);
      $rb = function ($action, $label, $class = '') use ($r) { return '<form method="post" action="admin">' . csrf_field() . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="rid" value="' . h($r['id']) . '"><button type="submit" class="mini ' . $class . '">' . $label . '</button></form>'; };
      $html .= '<div class="acct-row"><div><strong>' . h($r['title']) . '</strong><span>' . h($j === null ? 'Removed account' : $db['members'][$j]['name']) . '</span><span class="when">Requested ' . h(date('M j, Y', $r['t'])) . '</span></div>'
        . '<div class="acct-actions">' . $rb('grant', 'Approve', 'primary') . $rb('deny', 'Decline') . '</div></div>';
    }
    $html .= '</section>';
  }
  return $html;
}

// The map of the homes, for reference under the list.
function unit_map() {
  return '<figure class="unit-map"><img src="../assets/img/unit-map.webp" width="837" height="1880" loading="lazy" alt="Map of Ethan Allen Avenue between Burlington Road and Winooski Road. Three-bedroom homes: 1002A and 1002B (built 1939), 1003A to 1003D (1922), 1004A and 1004B (1938), and 1110 (1895). Two-bedroom homes: 1111A and 1111B (1908), 1112A and 1112B (1898), 1113A and 1113B (1900), 1114A and 1114B (1894), 1115A and 1115B (1894). Buildings 1005 to 1007 are CHT (1939). Exteriors are brick, except 1003, which is wood."></figure>';
}

// Buildings in outlined boxes, under the side of Ethan Allen Avenue they stand on.
// $tiles: street number (or 'none') => that building's tiles.
function home_sides($tiles) {
  $box = function ($t) { return '<div class="bldg">' . implode('', $t) . '</div>'; };
  $out = '';
  foreach (['South side Ethan Allen' => [1002, 1003, 1004], 'North side Ethan Allen' => [1110, 1111, 1112, 1113, 1114, 1115]] as $side => $numbers) {
    $out .= '<div class="side"><h3>' . $side . '</h3><div class="home-tiles">' . implode('', array_map(function ($n) use ($tiles, $box) { return $box($tiles[$n]); }, $numbers)) . '</div></div>';
  }
  return $out . ($tiles['none'] ? '<div class="home-tiles">' . $box($tiles['none']) . '</div>' : '');
}

function about_field($family) {
  return '<label>About<select name="about"><option value="house">The house (stays with the address)</option>' . ($family ? '<option value="family">The family (moves with them)</option>' : '') . '</select></label>';
}

// $top: what sits between the search box and the list.
function homes_html($db, $me, $top = '') {
  $staff = is_staff($me);
  $want = (string) ($_GET['home'] ?? '');
  // The list of homes.
  if (!in_array($want, UNITS, true) && !($staff && $want === 'none')) {
    $tiles = ['none' => []];
    foreach (array_merge(UNITS, $staff ? [''] : []) as $u) {
      $label = $u === '' ? 'No home yet' : $u;
      $open = []; $closed = [];
      if ($staff) {
        foreach (home_people($db, $u) as $x) if (!$x['left']) { if (is_shared($x['m'], 'name')) $open[] = $x['name']; else $closed[] = $x['name']; }
        $names = array_merge($open, $closed);
        $sub = $u === '' ? count($names) . ' people' : (!$names ? 'Nobody on record' : implode(', ', array_merge(array_map('seen', $open), array_map('h', $closed))));
      } else {
        $shared = shared_at($db, $u);
        $names = array_values(array_filter(array_map(function ($x) { return $x['name']; }, $shared)));
        $sub = $names ? h(implode(', ', $names)) : ($shared ? 'Contact shared' : 'Nothing shared');
      }
      if ($u === '' && !$names) continue;
      // Homes that share a building (the same street number) sit together.
      $tiles[$u === '' ? 'none' : (int) $u][] = '<a class="home-tile" data-find="' . h(mb_strtolower($label . ' ' . implode(' ', $names))) . '" href="' . h(home_url($u)) . '"><strong>' . h($label) . '</strong><span>' . $sub . '</span></a>';
    }
    return '<section class="admin-sec" id="homes"><label class="sr" for="findHome">Find a person or home</label><input id="findHome" class="find-home" type="search" placeholder="Find a person or home">' . $top
      . ($staff ? '<p class="hint">Gray is private: only administrators and the EACA Board see it. <span class="shared">Brighter text is what neighbors can see.</span></p>' : '')
      . home_sides($tiles) . '</section>'
      . '<script>document.getElementById("findHome").addEventListener("input",function(e){var q=e.target.value.trim().toLowerCase();document.querySelectorAll(".home-tile").forEach(function(t){t.hidden=t.dataset.find.indexOf(q)<0})})</script>';
  }
  // A member looking at one home sees only what was shared.
  if (!$staff) {
    $rows = '';
    foreach (shared_at($db, $want) as $x) $rows .= '<div class="acct-row"><div><strong>' . h($x['name'] ?: 'Neighbor') . '</strong><span>' . contact_line($x['phone'], $x['email']) . '</span></div></div>';
    return '<section class="admin-sec">' . back_link('neighbors#homes', 'All homes') . '<h2>' . h(unit_label($want)) . '</h2>' . ($rows ?: '<p class="hint">Nothing shared yet.</p>') . '</section>';
  }
  $admin = !empty($me['admin']);
  $u = $want === 'none' ? '' : $want;
  $title = $u === '' ? 'No home yet' : unit_label($u);
  $people = home_people($db, $u);
  $who = (string) ($_GET['person'] ?? '');

  // One person, or a new one: everything about them on one screen.
  if ($who !== '') {
    $x = null;
    foreach ($people as $y) if ($y['key'] === $who) $x = $y;
    if ($who !== 'new' && $x === null) return '<section class="admin-sec">' . back_link(home_url($u), $title) . '<p class="hint">That person is no longer listed here.</p></section>';
    $m = $x['m'] ?? null;
    $p = $x['p'] ?? ['unit' => $u, 'name' => $m['name'] ?? '', 'email' => $m['email'] ?? '', 'phone' => $m['phone'] ?? '', 'note' => ''];
    $gone = $x && $x['left'];
    $out = '<section class="admin-sec">' . back_link(home_url($u), $title) . '<h2>' . h($x['name'] ?? 'Add a person') . '</h2><p class="hint">Only administrators and the EACA Board see this form.' . ($m !== null && !empty($m['share']) ? ' Neighbors see their ' . h(implode(', ', (array) $m['share'])) . ', which they chose to share.' : ' Neighbors see nothing from it.') . '</p><form class="form-card person-form" method="post" action="neighbors">' . csrf_field()
      . '<input type="hidden" name="action" value="person"><input type="hidden" name="pid" value="' . h($p['id'] ?? '') . '"><input type="hidden" name="account" value="' . h($m['id'] ?? '') . '">' . person_fields($p);
    // Someone who signs in moves out with the button under Sign-in, which also closes the account.
    if ($m === null && $who !== 'new') $out .= '<input type="hidden" name="has_gone" value="1"><label class="check"><input type="checkbox" name="gone" value="1"' . ($gone ? ' checked' : '') . '> No longer lives here</label><label>Moved out on <span class="opt">(optional)</span><input type="date" name="left" value="' . h($p['left'] ?? '') . '"></label>';
    $out .= '<button type="submit" class="btn">Save</button></form></section>';
    if ($m !== null && $admin) $out .= '<section class="admin-sec"><h2>Sign-in</h2><div class="home-person">' . account_controls($m, $me) . '</div></section>';
    if ($x && $m === null && $admin) {
      $choices = [];
      foreach (array_merge(UNITS, ['']) as $other) foreach (home_people($db, $other) as $y) $choices[($y['p'] === null ? 'm:' . $y['m']['id'] : 'p:' . $y['p']['id'])] = $y['name'] . ' · ' . ($other ?: 'no home');
      $out .= merge_form($p, $u, $choices) . '<section class="admin-sec">' . home_form('person-delete', ['pid' => $p['id'], 'unit' => $u], 'Delete for good', 'mini danger', 'Delete ' . $p['name'] . ' from the records, including the history? Family notes about only this person are deleted too.') . '</section>';
    }
    return $out;
  }

  // One home.
  $current = array_filter($people, function ($x) { return !$x['left']; });
  $past = array_filter($people, function ($x) { return $x['left']; });
  $rows = implode('', array_map(function ($x) use ($u) { return person_row($u, $x); }, $current));
  $out = '<section class="admin-sec">' . back_link('neighbors#homes', 'All homes') . '<h2>' . h($title) . '</h2>' . ($rows ?: '<p class="hint">Nobody on record.</p>')
    . '<p class="home-actions"><a class="btn" href="' . h(home_url($u, 'new')) . '">Add a person</a></p>';
  $notes = array_reverse($db['admin_notes'] ?? []);
  $now = family_keys($current);
  $before = array_diff(family_keys($past), $now);
  $show = function ($list) use ($u, $now, $admin) {
    $o = '';
    foreach ($list as $n) $o .= '<div class="home-note"><p class="soft">' . h(implode(' · ', array_filter([$n['type'], date('M j, Y', strtotime($n['date'])), $n['person'], $n['title']]))) . '</p><p class="corr-text soft">' . nl2br(h($n['text'])) . '</p><div class="acct-actions">'
      . (!empty($n['family']) ? home_form('home-note-about', ['pid' => $n['id'], 'unit' => $u], 'Make it a house note') : ($now && $u !== '' ? home_form('home-note-about', ['pid' => $n['id'], 'unit' => $u], 'Make it a family note') : ''))
      . ($admin ? home_form('home-note-delete', ['pid' => $n['id'], 'unit' => $u], 'Delete note', 'mini danger', 'Delete this note?') : '') . '</div></div>';
    return $o;
  };
  $family = array_filter($notes, function ($n) use ($now) { return family_note($n, $now); });
  $former = array_filter($notes, function ($n) use ($now, $before) { return family_note($n, $before) && !family_note($n, $now); });
  $house = array_filter($notes, function ($n) use ($u) { return house_note($n, $u); });
  if ($past) $out .= '<details><summary>Past residents (' . count($past) . ')</summary>' . implode('', array_map(function ($x) use ($u) { return person_row($u, $x); }, $past)) . $show($former) . '</details>';
  $out .= '</section>';
  if ($family) $out .= '<section class="admin-sec"><h2>Family notes</h2><p class="hint">These move with the family.</p>' . $show($family) . '</section>';
  if ($house) $out .= '<section class="admin-sec"><h2>House notes</h2><p class="hint">These stay with the address.</p>' . $show($house) . '</section>';
  $kinds = '';
  foreach (NOTE_KINDS as $k) $kinds .= '<option>' . h($k) . '</option>';
  $out .= '<section class="admin-sec"><h2>Add a note</h2><form class="form-card person-form" method="post" action="neighbors">' . csrf_field() . '<input type="hidden" name="action" value="home-note"><input type="hidden" name="unit" value="' . $u . '">' . about_field($now && $u !== '') . '<label>New note<textarea name="text" rows="3" maxlength="4000" required></textarea></label><label>Kind<select name="kind">' . $kinds . '</select></label><button type="submit" class="btn">Save note</button></form></section>';
  if ($u !== '' && $admin) $out .= '<section class="admin-sec"><details><summary>Invite someone to sign in</summary><form class="form-card person-form" method="post" action="admin">' . csrf_field() . '<input type="hidden" name="action" value="add"><input type="hidden" name="unit" value="' . $u . '"><label>First name<input name="name" required maxlength="40"></label><label>Email<input name="email" type="email" required></label><label class="check"><input type="checkbox" name="admin" value="1"> Make this person an administrator</label><button type="submit" class="btn">Add and email an invitation</button></form></details></section>';
  return $out;
}
