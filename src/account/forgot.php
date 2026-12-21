<?php
require __DIR__ . '/_lib.php';

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $email = norm_email($_POST['email'] ?? '');
  if (!valid_email($email)) {
    $error = 'Please enter a valid email address.';
  } elseif (throttled('forgot-ip:' . client_ip(), 6, 3600) || throttled('forgot-email:' . $email, 3, 3600)) {
    $error = 'Too many requests. Please try again in an hour.';
  } else {
    db_update(function (&$db) use ($email) {
      throttle_add($db, 'forgot-ip:' . client_ip(), 3600);
      throttle_add($db, 'forgot-email:' . $email, 3600);
      // An email can be shared, so each account on it gets its own link.
      foreach ($db['members'] as $m) {
        if ($m['email'] !== $email) continue;
        if ($m['status'] === 'active') send_password_link($db, $m, 'reset');
        elseif ($m['status'] === 'invited') send_password_link($db, $m, 'invite');
      }
    });
    page('Check your email', '<p>If that address belongs to a member account, we’ve sent it a link to choose a new password. The link works for 30 days.</p><p>Don’t see it? Check your spam folder, or write to <a href="mailto:' . ADMIN_EMAIL . '">' . ADMIN_EMAIL . '</a>.</p><p><a href="login">Back to sign-in</a></p>');
    exit;
  }
}

page('Reset your password', ($error ? msg(h($error), 'error') : '') . '
<form class="form-card" method="post" action="forgot">' . csrf_field() . '
  <label for="email">Your account email</label>
  <input id="email" name="email" type="email" autocomplete="email" required>
  <button class="btn" type="submit">Email me a link</button>
  <p class="form-links"><a href="login">Back to sign-in</a></p>
</form>', 200, 'We’ll email you a link to choose a new password.');
