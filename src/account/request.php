<?php
require __DIR__ . '/_lib.php';
require __DIR__ . '/_access.php';

if (current_member()) redirect(portal_url('index.html'));
if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect(account_url('login.php#request'));

$v = ['name' => '', 'address' => '', 'email' => '', 'note' => ''];
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $v = ['name' => clean($_POST['name'] ?? '', 100), 'address' => clean($_POST['address'] ?? '', 120), 'email' => norm_email($_POST['email'] ?? ''), 'note' => clean($_POST['note'] ?? '', 500)];
  $done = '<p>Thank you. The site administrator will check your request against the list of owners. You’ll get an email at the address you gave once your account is ready.</p><p><a href="login.php">Back to sign-in</a></p>';
  if (($_POST['website'] ?? '') !== '') { page('Request sent', $done); exit; } // spam trap
  if ($v['name'] === '' || $v['address'] === '' || !valid_email($v['email'])) {
    $error = 'Please fill in your name, home address, and a valid email address.';
  } elseif (throttled('request-ip:' . client_ip(), 5, 3600)) {
    $error = 'Too many requests from this connection. Please try again in an hour.';
  } else {
    $new = db_update(function (&$db) use ($v) {
      throttle_add($db, 'request-ip:' . client_ip(), 3600);
      if (find_member($db, 'email', $v['email']) !== null) return false; // already known: say nothing different
      if (count(array_filter($db['members'], function ($m) { return $m['status'] === 'pending'; })) >= 50) return false;
      $db['members'][] = ['id' => new_id(), 'name' => $v['name'], 'address' => $v['address'], 'email' => $v['email'], 'note' => $v['note'], 'status' => 'pending', 'admin' => false, 'created' => date('c')];
      return true;
    });
    if ($new) {
      send_mail(ADMIN_EMAIL, 'Member portal request: ' . $v['name'],
        "A new member portal account was requested.\n\nName: {$v['name']}\nHome address: {$v['address']}\nEmail: {$v['email']}\nNote: " . ($v['note'] ?: '(none)') . "\n\nApprove or decline it here:\n" . abs_url(account_url('admin.php')));
    }
    page('Request sent', $done);
    exit;
  }
}

access_page(['req_error' => $error, 'v' => $v]);
