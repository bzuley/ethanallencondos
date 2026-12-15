<?php
require __DIR__ . '/_lib.php';

if (current_member()) redirect(portal_url('index.html'));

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

page('Request an account', ($error ? msg(h($error), 'error') : '') . '
<form class="form-card" method="post" action="request.php">' . csrf_field() . '
  <label for="name">Full name</label>
  <input id="name" name="name" autocomplete="name" required maxlength="100" value="' . h($v['name']) . '">
  <label for="address">Home address</label>
  <input id="address" name="address" autocomplete="street-address" required maxlength="120" placeholder="e.g., 1003 Ethan Allen Ave., Unit B" value="' . h($v['address']) . '">
  <label for="email">Email</label>
  <input id="email" name="email" type="email" autocomplete="email" required value="' . h($v['email']) . '">
  <label for="note">Anything else? <span class="opt">(optional)</span></label>
  <textarea id="note" name="note" rows="3" maxlength="500" placeholder="For example, if you co-own your home with someone else">' . h($v['note']) . '</textarea>
  <div class="hp" aria-hidden="true"><label for="website">Leave this empty</label><input id="website" name="website" tabindex="-1" autocomplete="off"></div>
  <button class="btn" type="submit">Send request</button>
  <p class="form-links"><a href="login.php">Already have an account? Sign in</a></p>
</form>
<div class="form-aside">
  <h2>Who can join</h2>
  <p>Accounts are for owners of the 19 Ethan Allen Condominium homes. Each request is checked by hand before it’s approved.</p>
  <p>Your name, address, and email are used only to manage your account. They aren’t shown to other members.</p>
</div>', 200, 'For Ethan Allen Condominium homeowners.');
