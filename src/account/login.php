<?php
require __DIR__ . '/_lib.php';
require __DIR__ . '/_access.php';

$next = safe_next($_GET['next'] ?? $_POST['next'] ?? '');
$go = portal_url($next ?: 'index.html');
if (current_member()) redirect($go);

$db = db_read();
if (!$db['members']) redirect(account_url('setup'));

$error = '';
$email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $email = trim((string) ($_POST['email'] ?? ''));
  $pass = (string) ($_POST['password'] ?? '');
  $byEmail = strpos($email, '@') !== false;
  $key = $byEmail ? norm_email($email) : norm_user($email);
  $ipKey = 'login-ip:' . client_ip();
  $emailKey = 'login-email:' . $key;
  if (throttled($ipKey, 20, 900) || throttled($emailKey, 6, 900)) {
    $error = 'Too many attempts. Please wait 15 minutes and try again, or reset your password.';
  } else {
    // Sign in by username (first name plus home) or by email.
    $cands = [];
    foreach ($db['members'] as $x) {
      if ($key !== '' && ($byEmail ? $x['email'] === $key : norm_user(username($x)) === $key)) $cands[] = $x;
    }
    $m = null;
    foreach ($cands as $x) if (password_verify($pass, $x['hash'] ?? '')) { $m = $x; break; }
    // Verify against a dummy hash when there is no account, so timing reveals nothing.
    if (!$cands) password_verify($pass, '$2y$10$ekKz80rwvx8WqfSQ9W//V.F72zOdAaq3RHQlcOy1YGFKFQwB4.b1e');
    if ($m && $m['status'] === 'active') {
      if (password_needs_rehash($m['hash'], PASSWORD_DEFAULT)) {
        db_update(function (&$db) use ($m, $pass) { $j = find_member($db, 'id', $m['id']); if ($j !== null) $db['members'][$j]['hash'] = password_hash($pass, PASSWORD_DEFAULT); });
      }
      db_update(function (&$db) use ($m, $emailKey) { unset($db['throttle'][hash('sha256', $emailKey)]); $j = find_member($db, 'id', $m['id']); if ($j !== null) $db['members'][$j]['last_login'] = date('c'); });
      sign_in($m);
      redirect($go);
    }
    db_update(function (&$db) use ($ipKey, $emailKey) { throttle_add($db, $ipKey, 900); throttle_add($db, $emailKey, 900); });
    $error = 'That username and password don’t match an active account.';
  }
}

$out = isset($_GET['out']) ? msg('You’re signed out.') : '';
access_page(['next' => $next, 'email' => $email, 'login_error' => $error, 'top' => $out . flash()]);
