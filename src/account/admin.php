<?php
// Administrator page: approve or decline account requests, add owners, manage members.
require __DIR__ . '/_lib.php';
require __DIR__ . '/_ballots.php';
require_once __DIR__ . '/_push.php';
require __DIR__ . '/_homes.php';

$me = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $action = (string) ($_POST['action'] ?? '');
  $id = (string) ($_POST['id'] ?? '');
  $home = homes_action($action);
  if ($home !== null) {
    flash($home);
    redirect(account_url('admin') . '#' . (in_array($_POST['unit'] ?? '', UNITS, true) ? 'home-' . $_POST['unit'] : 'homes'));
  }
  $result = db_update(function (&$db) use ($action, $id, $me) {
    if ($action === 'add') {
      $name = clean($_POST['name'] ?? '', 40);
      $unit = in_array($_POST['unit'] ?? '', UNITS, true) ? $_POST['unit'] : '';
      $address = $unit === '' ? '' : unit_label($unit);
      $email = norm_email($_POST['email'] ?? '');
      if ($name === '' || !valid_email($email)) return 'Enter a name and a valid email address.';
      $m = ['id' => new_id(), 'name' => $name, 'address' => $address, 'unit' => $unit, 'email' => $email, 'note' => '', 'status' => 'invited', 'admin' => !empty($_POST['admin']), 'created' => date('c')];
      $db['members'][] = $m;
      send_password_link($db, $m, 'invite');
      return "Added $name and emailed an invitation.";
    }
    // Document requests from restricted owners.
    if ($action === 'grant' || $action === 'deny') {
      $k = null;
      foreach ($db['doc_requests'] ?? [] as $n => $r) if ($r['id'] === (string) ($_POST['rid'] ?? '')) $k = $n;
      if ($k === null) return 'That request was already handled.';
      $r = $db['doc_requests'][$k];
      array_splice($db['doc_requests'], $k, 1);
      $j = find_member($db, 'id', $r['m']);
      if ($j === null) return 'That account no longer exists.';
      $m = $db['members'][$j];
      if ($action === 'grant') {
        $db['members'][$j]['docs'] = array_values(array_unique(array_merge((array) ($m['docs'] ?? []), [$r['file']])));
        send_mail($m['email'], 'Your document request', "Hello {$m['name']},\n\nYour request was approved. You can open this document in the document library:\n\n{$r['title']}\n" . abs_url(portal_url('documents.html')));
        return "Approved. {$m['name']} can now open “{$r['title']}”.";
      }
      send_mail($m['email'], 'Your document request', "Hello {$m['name']},\n\nYour request for this document wasn’t approved:\n\n{$r['title']}");
      return "Declined. {$m['name']} was emailed.";
    }
    $i = find_member($db, 'id', $id);
    if ($i === null) return 'That account no longer exists.';
    $m = $db['members'][$i];
    $admins = count(array_filter($db['members'], function ($x) { return !empty($x['admin']) && $x['status'] !== 'pending'; }));
    switch ($action) {
      case 'approve':
        if ($m['status'] !== 'pending') return 'That request was already handled.';
        $db['members'][$i]['status'] = 'invited';
        $db['members'][$i]['approved'] = date('c');
        if (empty($m['unit']) && in_array($m['req_unit'] ?? '', UNITS, true)) $db['members'][$i]['unit'] = $m['req_unit'];
        send_password_link($db, $db['members'][$i], 'invite');
        return "Approved {$m['name']}. They’ve been emailed a link to choose a password.";
      case 'decline':
        if ($m['status'] !== 'pending') return 'That request was already handled.';
        array_splice($db['members'], $i, 1);
        return "Declined the request from {$m['name']}. No email was sent.";
      case 'resend':
        if ($m['status'] !== 'invited') return 'That member has already set a password.';
        send_password_link($db, $m, 'invite');
        return "Sent a new invitation to {$m['email']}.";
      case 'admin':
        if (!empty($m['admin']) && $admins <= 1) return 'There must be at least one administrator.';
        $db['members'][$i]['admin'] = empty($m['admin']);
        return empty($m['admin']) ? "{$m['name']} is now an administrator." : "{$m['name']} is no longer an administrator.";
      case 'board':
        $db['members'][$i]['board'] = empty($m['board']);
        return empty($m['board']) ? "{$m['name']} is now marked as an EACA Board member." : "{$m['name']} is no longer marked as an EACA Board member.";
      case 'limited':
        if (!empty($m['admin']) || !empty($m['board'])) return 'Administrators and EACA Board members can’t be restricted owners.';
        $db['members'][$i]['limited'] = empty($m['limited']);
        return empty($m['limited']) ? "{$m['name']} is now a restricted owner." : "{$m['name']} is no longer a restricted owner.";
      case 'unit':
        $u = (string) ($_POST['unit'] ?? '');
        if ($u !== '' && !in_array($u, UNITS, true)) return 'Choose a unit from the list.';
        $db['members'][$i]['unit'] = $u;
        return $u === '' ? "Removed the unit from {$m['name']}’s account." : "{$m['name']} is linked to " . unit_label($u) . '.';
      case 'remove':
        if ($m['id'] === $me['id']) return 'You can’t remove your own account.';
        if (!empty($m['admin']) && $admins <= 1) return 'There must be at least one administrator.';
        array_splice($db['members'], $i, 1);
        $db['tokens'] = array_values(array_filter($db['tokens'], function ($t) use ($m) { return $t['m'] !== $m['id']; }));
        push_update(function (&$d) use ($m) { $d['subs'] = array_values(array_filter($d['subs'], function ($x) use ($m) { return $x['m'] !== $m['id']; })); });
        return "Removed {$m['name']}. They can no longer sign in.";
    }
    return 'Unknown action.';
  });
  flash($result);
  redirect(account_url('admin'));
}

$db = db_read();
$pending = array_filter($db['members'], function ($m) { return $m['status'] === 'pending'; });
$members = array_filter($db['members'], function ($m) { return !in_array($m['status'], ['pending', 'unverified'], true); });
usort($members, function ($a, $b) { return strcasecmp($a['address'] . $a['name'], $b['address'] . $b['name']); });

$button = function ($action, $id, $label, $class = '', $confirm = '') {
  return '<form method="post" action="admin"' . ($confirm ? ' onsubmit="return confirm(\'' . h($confirm) . '\')"' : '') . '>' . csrf_field()
    . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="id" value="' . h($id) . '">'
    . '<button type="submit" class="mini ' . $class . '">' . $label . '</button></form>';
};

$html = flash();

$html .= '<section class="admin-sec"><h2>Account requests</h2>';
if (!$pending) $html .= '<p class="soft">No requests waiting.</p>';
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

$html .= '<section class="admin-sec"><h2>Members <span class="count">' . count($members) . '</span></h2>';
foreach ($members as $m) {
  $tags = ($m['status'] === 'invited' ? '<span class="tag wait">Invited, no password yet</span>' : '') . (!empty($m['admin']) ? '<span class="tag">Administrator</span>' : '') . (!empty($m['board']) ? '<span class="tag">EACA Board</span>' : '') . (!empty($m['limited']) ? '<span class="tag">Restricted owner</span>' : '') . (!empty($m['ebal']) ? '<span class="tag">Ballots by ' . (($m['ballot_via'] ?? '') === 'email' ? 'email' : 'app notification') . '</span>' : '');
  $uopts = '<option value="">No unit</option>';
  foreach (UNITS as $u) $uopts .= '<option value="' . $u . '"' . (($m['unit'] ?? '') === $u ? ' selected' : '') . '>' . h(unit_label($u)) . '</option>';
  $unitForm = '<form method="post" action="admin" class="unit-form">' . csrf_field() . '<input type="hidden" name="action" value="unit"><input type="hidden" name="id" value="' . h($m['id']) . '"><label class="sr-only" for="u' . h($m['id']) . '">Unit</label><select id="u' . h($m['id']) . '" name="unit">' . $uopts . '</select><button type="submit" class="mini">Save unit</button></form>';
  $acts = ($m['status'] === 'invited' ? $button('resend', $m['id'], 'Resend invitation') : '')
    . $unitForm
    . $button('board', $m['id'], empty($m['board']) ? 'Mark as EACA Board' : 'Unmark EACA Board')
    . $button('limited', $m['id'], empty($m['limited']) ? 'Make restricted owner' : 'Remove restriction')
    . $button('admin', $m['id'], empty($m['admin']) ? 'Make administrator' : 'Remove administrator')
    . ($m['id'] === $me['id'] ? '' : $button('remove', $m['id'], 'Remove', 'danger', 'Remove ' . $m['name'] . '? They will no longer be able to sign in.'));
  $html .= '<div class="acct-row"><div><strong>' . h($m['name']) . ($m['id'] === $me['id'] ? ' (you)' : '') . '</strong><span>Username: ' . h(username($m)) . '</span>' . ($m['address'] ? '<span>' . h($m['address']) . '</span>' : '')
    . '<span>' . h($m['email']) . '</span>' . ($tags ? '<span class="tags">' . $tags . '</span>' : '') . '</div><div class="acct-actions">' . $acts . '</div></div>';
}
$html .= '</section>';

$html .= homes_html($db);

$html .= '<section class="admin-sec"><h2>Add an owner</h2>
<form class="form-card" method="post" action="admin">' . csrf_field() . '
  <input type="hidden" name="action" value="add">
  <label for="name">First name</label><input id="name" name="name" required maxlength="40">
  <label for="address">Home address</label><select id="address" name="unit">' . unit_options('', 'No home yet') . '</select>
  <label for="email">Email</label><input id="email" name="email" type="email" required>
  <label class="check"><input type="checkbox" name="admin" value="1"> Make this person an administrator</label>
  <button class="btn" type="submit">Add and email an invitation</button>
</form></section>';

$html .= '<p class="soft">Member accounts and home records on this page are visible only to administrators. Members choose what neighbors see on their own Neighbors page. When a home is sold, remove the seller’s account.</p>';

$html .= '<p><a class="panel-link" href="styles">Style guide <span aria-hidden="true">→</span></a></p>';
$html .= '<script>var t=document.getElementById(location.hash.slice(1));if(t&&t.tagName==="DETAILS"){t.open=true;t.scrollIntoView()}</script>';
page('Manage members', $html, 200, 'Approve requests, add owners, and remove accounts.');
