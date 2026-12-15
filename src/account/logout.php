<?php
require __DIR__ . '/_lib.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $_SESSION = [];
  $p = session_get_cookie_params();
  setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
  session_destroy();
  redirect(account_url('login.php?out=1'));
}
if (!current_member()) redirect(account_url('login.php'));
page('Sign out', '<form class="form-card" method="post" action="logout.php">' . csrf_field() . '<p>Sign out of the member portal on this device?</p><button class="btn" type="submit">Sign out</button></form>');
