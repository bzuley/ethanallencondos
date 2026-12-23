<?php
// Members choose what neighbors see about them, and see what neighbors chose to share.
// Nothing is shared until a member turns it on. The administrator's own records are never used here.
require __DIR__ . '/_lib.php';

$me = require_member();
const SHARE = ['name' => 'My first name', 'phone' => 'My phone number', 'email' => 'My email address'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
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

$rows = '';
$active = array_filter(db_read()['members'], function ($m) { return $m['status'] === 'active' && !empty($m['share']) && !empty($m['unit']); });
usort($active, function ($a, $b) { return strcmp($a['unit'], $b['unit']); });
foreach ($active as $m) {
  $s = (array) $m['share'];
  $bits = [];
  if (in_array('phone', $s, true) && !empty($m['phone'])) $bits[] = '<a href="tel:' . h(preg_replace('/[^0-9+]/', '', $m['phone'])) . '">' . h($m['phone']) . '</a>';
  if (in_array('email', $s, true)) $bits[] = '<a href="mailto:' . h($m['email']) . '">' . h($m['email']) . '</a>';
  if (!$bits && !in_array('name', $s, true)) continue;
  $rows .= '<div class="acct-row"><div><strong>' . h((in_array('name', $s, true) ? $m['name'] . ', ' : '') . unit_label($m['unit'])) . '</strong>' . implode('', array_map(function ($b) { return '<span>' . $b . '</span>'; }, $bits)) . '</div></div>';
}

$html = flash() . '<section class="admin-sec"><h2>What you share</h2>
<p class="soft">Nothing here is shared until you tick it. Your first name and unit number still show on anything you post.</p>
<form class="form-card" method="post" action="neighbors">' . csrf_field() . '
<label for="phone">Your phone number <span class="opt">(optional)</span></label><input type="tel" id="phone" name="phone" maxlength="40" autocomplete="tel" value="' . h($me['phone'] ?? '') . '">
' . $checks . '<button type="submit" class="btn">Save choices</button></form></section>
<section class="admin-sec"><h2>Shared by neighbors</h2>' . ($rows ?: '<p class="hint">Nobody has shared anything yet.</p>') . '</section>';

page('Neighbors', $html, 200, 'Choose what neighbors can see about you.');
