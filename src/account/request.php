<?php
require __DIR__ . '/_lib.php';
require __DIR__ . '/_access.php';

if (current_member()) redirect(portal_url('index.html'));
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect(account_url('login#request'));

$v = ['name' => '', 'unit' => '', 'email' => ''];
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $v = ['name' => clean($_POST['name'] ?? '', 40), 'unit' => in_array($_POST['unit'] ?? '', UNITS, true) ? $_POST['unit'] : '', 'email' => norm_email($_POST['email'] ?? '')];
  $done = '<p>Thank you. The site administrator will check your request against the list of owners. You’ll get an email at the address you gave once your account is ready.</p><p><a href="login">Back to sign-in</a></p>';
  if (($_POST['website'] ?? '') !== '') { page('Request sent', $done); exit; } // spam trap
  if ($v['name'] === '' || $v['unit'] === '' || !valid_email($v['email'])) {
    $error = 'Please fill in your first name, choose your home, and enter a valid email address.';
  } elseif (throttled('request-ip:' . client_ip(), 5, 3600)) {
    $error = 'Too many requests from this connection. Please try again in an hour.';
  } else {
    $new = db_update(function (&$db) use ($v) {
      throttle_add($db, 'request-ip:' . client_ip(), 3600);
      if (find_member($db, 'email', $v['email']) !== null) return false; // already known: say nothing different
      if (count(array_filter($db['members'], function ($m) { return $m['status'] === 'pending'; })) >= 50) return false;
      $db['members'][] = ['id' => new_id(), 'name' => $v['name'], 'address' => unit_label($v['unit']), 'req_unit' => $v['unit'], 'email' => $v['email'], 'note' => '', 'status' => 'pending', 'admin' => false, 'created' => date('c')];
      return true;
    });
    if ($new) {
      send_mail(ADMIN_EMAIL, 'Member portal request: ' . $v['name'],
        "A new member portal account was requested.\n\nName: {$v['name']}\nHome address: " . unit_label($v['unit']) . "\nEmail: {$v['email']}\n\nApprove or decline it here:\n" . abs_url(account_url('admin')));
    }
    page('Request sent', $done);
    exit;
  }
}

access_page(['req_error' => $error, 'v' => $v]);
