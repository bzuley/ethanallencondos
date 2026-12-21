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
  $done = '<p>Thank you. Check your email for a link to confirm your address.</p><p>Once you confirm it, the site administrator will check your request against the list of owners. You’ll get another email once your account is ready.</p><p><a href="login">Back to sign-in</a></p>';
  if (($_POST['website'] ?? '') !== '') { page('Request sent', $done); exit; } // spam trap
  if ($v['name'] === '' || $v['unit'] === '' || !valid_email($v['email'])) {
    $error = 'Please fill in your first name, choose your home, and enter a valid email address.';
  } elseif (throttled('request-ip:' . client_ip(), 5, 3600)) {
    $error = 'Too many requests from this connection. Please try again in an hour.';
  } else {
    $link = db_update(function (&$db) use ($v) {
      throttle_add($db, 'request-ip:' . client_ip(), 3600);
      // Drop requests whose email was never confirmed.
      $db['members'] = array_values(array_filter($db['members'], function ($m) { return $m['status'] !== 'unverified' || strtotime($m['created']) > time() - 365 * 86400; }));
      // Homes and emails can be shared, so every request is kept. A repeat of an unconfirmed request resends its link.
      $i = null;
      foreach ($db['members'] as $k => $m) if ($m['status'] === 'unverified' && $m['email'] === $v['email'] && $m['req_unit'] === $v['unit'] && strcasecmp($m['name'], $v['name']) === 0) $i = $k;
      if ($i === null) {
        if (count(array_filter($db['members'], function ($m) { return in_array($m['status'], ['pending', 'unverified'], true); })) >= 50) return null;
        $db['members'][] = ['id' => new_id(), 'name' => $v['name'], 'address' => unit_label($v['unit']), 'req_unit' => $v['unit'], 'email' => $v['email'], 'note' => '', 'status' => 'unverified', 'admin' => false, 'created' => date('c')];
        $i = count($db['members']) - 1;
      }
      return abs_url(account_url('verify?t=' . make_token($db, $db['members'][$i]['id'], 'verify', 365 * 86400)));
    });
    if ($link) {
      send_mail($v['email'], 'Confirm your email for the Ethan Allen Condos member portal',
        "Hello {$v['name']},\n\nTo confirm your email and send your account request, open this link (it works once, for a year):\n\n$link\n\nIf you didn't ask for an account, ignore this email.");
    }
    page('Request sent', $done);
    exit;
  }
}

access_page(['req_error' => $error, 'v' => $v]);
