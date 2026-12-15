<?php
require __DIR__ . '/_lib.php';

$next = safe_next($_GET['next'] ?? $_POST['next'] ?? '');
$go = portal_url($next ?: 'index.html');
if (current_member()) redirect($go);

$db = db_read();
if (!$db['members']) redirect(account_url('setup.php'));

$error = '';
$email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $email = norm_email($_POST['email'] ?? '');
  $pass = (string) ($_POST['password'] ?? '');
  $ipKey = 'login-ip:' . client_ip();
  $emailKey = 'login-email:' . $email;
  if (throttled($ipKey, 20, 900) || throttled($emailKey, 6, 900)) {
    $error = 'Too many attempts. Please wait 15 minutes and try again, or reset your password.';
  } else {
    $i = find_member($db, 'email', $email);
    $m = $i === null ? null : $db['members'][$i];
    // Verify against a dummy hash when there is no account, so timing reveals nothing.
    $ok = password_verify($pass, $m['hash'] ?? '$2y$10$ekKz80rwvx8WqfSQ9W//V.F72zOdAaq3RHQlcOy1YGFKFQwB4.b1e');
    if ($ok && $m && $m['status'] === 'active') {
      if (password_needs_rehash($m['hash'], PASSWORD_DEFAULT)) {
        db_update(function (&$db) use ($m, $pass) { $j = find_member($db, 'id', $m['id']); if ($j !== null) $db['members'][$j]['hash'] = password_hash($pass, PASSWORD_DEFAULT); });
      }
      db_update(function (&$db) use ($m, $emailKey) { unset($db['throttle'][hash('sha256', $emailKey)]); $j = find_member($db, 'id', $m['id']); if ($j !== null) $db['members'][$j]['last_login'] = date('c'); });
      sign_in($m);
      redirect($go);
    }
    db_update(function (&$db) use ($ipKey, $emailKey) { throttle_add($db, $ipKey, 900); throttle_add($db, $emailKey, 900); });
    $error = 'That email and password don’t match an active account.';
  }
}

$out = isset($_GET['out']) ? msg('You’re signed out.') : '';
page('Member sign-in', $out . flash() . ($error ? msg(h($error), 'error') : '') . '
<form class="form-card" method="post" action="login.php">' . csrf_field() . '
  <input type="hidden" name="next" value="' . h($next) . '">
  <label for="email">Email</label>
  <input id="email" name="email" type="email" autocomplete="username" required value="' . h($email) . '">
  <label for="password">Password</label>
  <input id="password" name="password" type="password" autocomplete="current-password" required>
  <button class="btn" type="submit">Sign in</button>
  <p class="form-links"><a href="forgot.php">Forgot your password?</a></p>
</form>
<div class="form-aside">
  <h2>New here?</h2>
  <p>Accounts are for Ethan Allen Condominium owners. <a href="request.php">Request an account</a>, and you’ll get an email once it’s approved.</p>
</div>', 200, 'Sign in to see our community’s documents, finances, meetings, and the homeowner guide.');
