<?php
// Confirms a new account request's email, then sends the request to the administrators.
require __DIR__ . '/_lib.php';
require_once __DIR__ . '/_push.php';

$raw = (string) ($_GET['t'] ?? '');
$m = db_update(function (&$db) use ($raw) {
  $t = find_token($db, $raw);
  if (!$t || $t['p'] !== 'verify') return null;
  $i = find_member($db, 'id', $t['m']);
  if ($i === null || $db['members'][$i]['status'] !== 'unverified') return null;
  $db['members'][$i]['status'] = 'pending';
  $db['tokens'] = array_values(array_filter($db['tokens'], function ($x) use ($t) { return $x['h'] !== $t['h']; }));
  return $db['members'][$i];
});
if (!$m) {
  page('Link expired', '<p>This link has expired or was already used.</p><p><a href="login#request">Request an account</a> · <a href="login">Sign in</a></p>', 410);
  exit;
}
mail_admins('Member portal request: ' . $m['name'],
  "A new member portal account was requested. The email address was confirmed.\n\nName: {$m['name']}\nHome address: {$m['address']}\nEmail: {$m['email']}\n\nApprove or decline it here:\n" . abs_url(account_url('neighbors#requests')));
push_admins('New account request', $m['name'] . ', ' . $m['address'] . '. Tap to approve or decline.', account_url('neighbors#requests'));
page('Email confirmed', '<p>Thank you. Your email is confirmed and your request was sent. The site administrator will check it against the list of owners. You’ll get an email once your account is ready.</p><p><a href="login">Back to sign-in</a></p>');
