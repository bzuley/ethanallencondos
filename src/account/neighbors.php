<?php
// The one list of households. Members choose what neighbors see about them; nothing is shared until
// they turn it on. Administrators and EACA Board members also see the private records here.
require __DIR__ . '/_lib.php';
require_once __DIR__ . '/_groups.php';
require __DIR__ . '/_homes.php';

$me = require_member();
if (is_limited($me)) { page('Not available', '<p>This page isn’t available for your account.</p>', 403); exit; }
const SHARE = ['name' => 'My first name', 'phone' => 'My phone number', 'email' => 'My email address'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $done = homes_action((string) ($_POST['action'] ?? ''), $me);
  if ($done !== null) {
    flash($done);
    $u = $_POST['unit'] ?? '';
    redirect(account_url('neighbors') . '?home=' . (in_array($u, UNITS, true) ? $u : 'none'));
  }
  $share = array_values(array_intersect(array_keys(SHARE), (array) ($_POST['share'] ?? [])));
  $phone = clean($_POST['phone'] ?? '', 40);
  if ($phone !== '' && !preg_match('/^[0-9+()\-. ]{7,40}$/', $phone)) flash('That phone number doesn’t look right. Nothing was changed.');
  else {
    db_update(function (&$db) use ($me, $share, $phone) {
      $i = find_member($db, 'id', $me['id']);
      if ($i !== null) { $db['members'][$i]['phone'] = $phone; $db['members'][$i]['share'] = $share; }
    });
    flash('Your choices are saved.');
  }
  redirect(account_url('neighbors'));
}

$mine = (array) ($me['share'] ?? []);
$checks = '';
foreach (SHARE as $k => $label) $checks .= '<label class="check"><input type="checkbox" name="share[]" value="' . $k . '"' . (in_array($k, $mine, true) ? ' checked' : '') . '> ' . h($label) . '</label>';

$db = db_read();
$html = flash();
if (isset($_GET['home'])) $html .= homes_html($db, $me);
else {
  $waiting = count(array_filter($db['members'], function ($m) { return $m['status'] === 'pending'; }));
  if (!empty($me['admin']) && $waiting) $html .= '<p><a class="panel-link" href="admin">Account requests (' . $waiting . ') <span aria-hidden="true">→</span></a></p>';
  $html .= '<section class="admin-sec"><details><summary>Your profile and what you share</summary>
<p class="soft">Neighbors see only what you tick. Administrators and the EACA Board also keep private household records.</p>
<form class="form-card" method="post" action="neighbors">' . csrf_field() . '
<label for="phone">Your phone number <span class="opt">(optional)</span></label><input type="tel" id="phone" name="phone" maxlength="40" autocomplete="tel" value="' . h($me['phone'] ?? '') . '">
' . $checks . '<button type="submit" class="btn">Save choices</button></form></details></section>'
    . homes_html($db, $me) . unit_map();
}

page('Neighbors', $html, 200);
