<?php
// First-time setup: creates the administrator account for ADMIN_EMAIL and mails it a
// password link. Only works while no administrator exists, and the link goes only to
// that mailbox, so a stranger reaching this page can't take over the portal.
require __DIR__ . '/_lib.php';

$hasAdmin = function ($db) { foreach ($db['members'] as $m) if (!empty($m['admin'])) return true; return false; };
if ($hasAdmin(db_read())) redirect(account_url('login.php'));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  if (!throttled('setup', 5, 3600)) {
    db_update(function (&$db) use ($hasAdmin) {
      throttle_add($db, 'setup', 3600);
      if ($hasAdmin($db)) return;
      $i = find_member($db, 'email', ADMIN_EMAIL);
      if ($i === null) {
        $db['members'][] = ['id' => new_id(), 'name' => 'Site administrator', 'address' => '', 'email' => ADMIN_EMAIL, 'note' => '', 'status' => 'invited', 'admin' => true, 'created' => date('c')];
        $i = count($db['members']) - 1;
      }
      $db['members'][$i]['admin'] = true;
      if ($db['members'][$i]['status'] === 'pending') $db['members'][$i]['status'] = 'invited';
      send_password_link($db, $db['members'][$i], $db['members'][$i]['status'] === 'active' ? 'reset' : 'invite');
    });
  }
  page('Check the admin mailbox', '<p>We sent a link to <strong>' . ADMIN_EMAIL . '</strong>. Open it to choose the administrator password. The link works once, for 7 days.</p><p>Don’t see it? Check the spam folder.</p>');
  exit;
}

page('Set up the member portal', '
<form class="form-card" method="post" action="setup.php">' . csrf_field() . '
  <p>The member portal has no administrator yet. The administrator approves account requests and manages members.</p>
  <p>The administrator account uses <strong>' . ADMIN_EMAIL . '</strong>. We’ll email that mailbox a link to choose its password.</p>
  <button class="btn" type="submit">Email the setup link</button>
</form>', 200, 'One-time setup.');
