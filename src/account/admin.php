<?php
// Administrator actions: account and document requests, and sign-in accounts. The forms are on the Neighbors page.
require __DIR__ . '/_lib.php';
require __DIR__ . '/_ballots.php';
require_once __DIR__ . '/_push.php';
require __DIR__ . '/_homes.php';

$me = require_admin();

// Return to the home that was just changed.
function home_anchor() {
  $u = $_POST['unit'] ?? $_POST['back'] ?? '';
  return '?home=' . (in_array($u, UNITS, true) ? $u : 'none');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $action = (string) ($_POST['action'] ?? '');
  $id = (string) ($_POST['id'] ?? '');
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
        $old = (string) ($m['unit'] ?? '');
        $there = array_filter($db['people'] ?? [], function ($p) use ($old) { return $p['unit'] === $old && !person_left($p); });
        $k = record_for($m, $there);
        if ($k !== null && $u !== '') $db['people'][$k]['unit'] = $u;
        $db['members'][$i]['unit'] = $u;
        return $u === '' ? "Removed the unit from {$m['name']}’s account." : "{$m['name']} is linked to " . unit_label($u) . '.';
      case 'moveout':
        if ($m['id'] === $me['id']) return 'You can’t move your own account out here.';
        if (!empty($m['admin']) && $admins <= 1) return 'There must be at least one administrator.';
        $unit = (string) ($m['unit'] ?? '');
        $here = array_filter($db['people'] ?? [], function ($p) use ($unit) { return $p['unit'] === $unit && !person_left($p); });
        $k = record_for($m, $here);
        if ($k === null) $db['people'][] = ['id' => new_id(), 'unit' => $unit, 'name' => $m['name'], 'phone' => (string) ($m['phone'] ?? ''), 'email' => $m['email'], 'note' => '', 'account' => $m['id'], 'left' => date('Y-m-d')];
        else $db['people'][$k]['left'] = date('Y-m-d');
        // The account then goes the same way as a removed one.
      case 'remove':
        if ($m['id'] === $me['id']) return 'You can’t remove your own account.';
        if (!empty($m['admin']) && $admins <= 1) return 'There must be at least one administrator.';
        array_splice($db['members'], $i, 1);
        $db['tokens'] = array_values(array_filter($db['tokens'], function ($t) use ($m) { return $t['m'] !== $m['id']; }));
        push_update(function (&$d) use ($m) { $d['subs'] = array_values(array_filter($d['subs'], function ($x) use ($m) { return $x['m'] !== $m['id']; })); });
        return $action === 'moveout' ? "{$m['name']} moved out. Their sign-in is closed and they’re listed under past residents." : "Removed {$m['name']}. They can no longer sign in.";
    }
    return 'Unknown action.';
  });
  flash($result);
  redirect(account_url('neighbors') . (isset($_POST['unit']) || isset($_POST['back']) ? home_anchor() : ''));
}

// Requests and households are both on the Neighbors page. Older links and emails still point here.
redirect(account_url('neighbors') . (isset($_GET['home']) ? '?home=' . (in_array($_GET['home'], UNITS, true) ? $_GET['home'] : 'none') : ''));
