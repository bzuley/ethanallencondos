<?php
require __DIR__ . '/_lib.php';

$raw = (string) ($_GET['t'] ?? $_POST['t'] ?? '');
$db = db_read();
$t = find_token($db, $raw);
if ($t && $t['p'] === 'verify') $t = null;
$i = $t ? find_member($db, 'id', $t['m']) : null;
if ($i === null) {
  page('Link expired', '<p>This link has expired or was already used.</p><p><a href="forgot">Get a new link</a> · <a href="login">Sign in</a></p>', 410);
  exit;
}
$m = $db['members'][$i];
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $p1 = (string) ($_POST['password'] ?? '');
  $p2 = (string) ($_POST['confirm'] ?? '');
  if (mb_strlen($p1) < MIN_PASSWORD) $error = 'Please use at least ' . MIN_PASSWORD . ' characters.';
  elseif (strlen($p1) > 200) $error = 'That password is too long.';
  elseif ($p1 !== $p2) $error = 'The two passwords don’t match.';
  else {
    $m = db_update(function (&$db) use ($raw, $p1) {
      $t = find_token($db, $raw);
      if ($t && $t['p'] === 'verify') $t = null;
      $j = $t ? find_member($db, 'id', $t['m']) : null;
      if ($j === null) return null;
      // The first password starts the account. A later reset keeps the original date.
      if (empty($db['members'][$j]['hash'])) $db['members'][$j]['joined'] = date('c');
      $db['members'][$j]['hash'] = password_hash($p1, PASSWORD_DEFAULT);
      $db['members'][$j]['status'] = 'active';
      $db['members'][$j]['pwv'] = ($db['members'][$j]['pwv'] ?? 0) + 1;
      $db['members'][$j]['last_login'] = date('c');
      $id = $db['members'][$j]['id'];
      $db['tokens'] = array_values(array_filter($db['tokens'], function ($x) use ($id) { return $x['m'] !== $id; }));
      return $db['members'][$j];
    });
    if (!$m) { redirect(account_url('set-password?t=' . $raw)); }
    sign_in($m);
    flash('Your password is set. Welcome to the member portal.');
    redirect(portal_url('index.html'));
  }
}

$invite = $t['p'] === 'invite';
page($invite ? 'Choose your password' : 'Choose a new password', ($error ? msg(h($error), 'error') : '') . '
<form class="form-card" method="post" action="set-password">' . csrf_field() . '
  <input type="hidden" name="t" value="' . h($raw) . '">
  <input type="email" name="username" autocomplete="username" value="' . h($m['email']) . '" hidden>
  <label for="password">New password</label>
  <input id="password" name="password" type="password" autocomplete="new-password" minlength="' . MIN_PASSWORD . '" required aria-describedby="pwhint">
  <p class="hint" id="pwhint">At least ' . MIN_PASSWORD . ' characters. A short phrase is easy to remember.</p>
  <label for="confirm">Type it again</label>
  <input id="confirm" name="confirm" type="password" autocomplete="new-password" minlength="' . MIN_PASSWORD . '" required>
  <button class="btn" type="submit">Save password</button>
</form>', 200, 'For ' . h($m['email']) . '.');
