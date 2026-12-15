<?php
require __DIR__ . '/_lib.php';

$m = require_member();
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $cur = (string) ($_POST['current'] ?? '');
  $p1 = (string) ($_POST['password'] ?? '');
  $p2 = (string) ($_POST['confirm'] ?? '');
  if (!password_verify($cur, $m['hash'])) $error = 'Your current password isn’t right.';
  elseif (mb_strlen($p1) < MIN_PASSWORD) $error = 'Please use at least ' . MIN_PASSWORD . ' characters.';
  elseif (strlen($p1) > 200) $error = 'That password is too long.';
  elseif ($p1 !== $p2) $error = 'The two new passwords don’t match.';
  else {
    $m = db_update(function (&$db) use ($m, $p1) {
      $j = find_member($db, 'id', $m['id']);
      $db['members'][$j]['hash'] = password_hash($p1, PASSWORD_DEFAULT);
      $db['members'][$j]['pwv'] = ($db['members'][$j]['pwv'] ?? 0) + 1;
      return $db['members'][$j];
    });
    sign_in($m); // other devices are signed out
    flash('Your password is changed. Other devices have been signed out.');
    redirect(portal_url('index.html'));
  }
}

page('Change password', ($error ? msg(h($error), 'error') : '') . '
<form class="form-card" method="post" action="password.php">' . csrf_field() . '
  <input type="email" name="username" autocomplete="username" value="' . h($m['email']) . '" hidden>
  <label for="current">Current password</label>
  <input id="current" name="current" type="password" autocomplete="current-password" required>
  <label for="password">New password</label>
  <input id="password" name="password" type="password" autocomplete="new-password" minlength="' . MIN_PASSWORD . '" required aria-describedby="pwhint">
  <p class="hint" id="pwhint">At least ' . MIN_PASSWORD . ' characters.</p>
  <label for="confirm">Type the new password again</label>
  <input id="confirm" name="confirm" type="password" autocomplete="new-password" minlength="' . MIN_PASSWORD . '" required>
  <button class="btn" type="submit">Change password</button>
  <p class="form-links"><a href="' . h(portal_url('index.html')) . '">Back to the member portal</a></p>
</form>', 200, 'Signed in as ' . h($m['email']) . '.');
