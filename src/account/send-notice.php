<?php
// Administrator page: send a notification to members who chose that kind of notice.
require __DIR__ . '/_lib.php';
require __DIR__ . '/_push.php';

$me = require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $cat = (string) ($_POST['cat'] ?? '');
  $title = clean($_POST['title'] ?? '', 60);
  $body = clean($_POST['body'] ?? '', 240);
  $page = (string) ($_POST['page'] ?? 'index.html');
  if (!isset(NOTIFY_CATS[$cat]) || $title === '' || $body === '') { flash('Choose a kind of notice and fill in the title and message.'); redirect(account_url('send-notice')); }
  if (!preg_match('/^[a-z0-9-]+\.html(#[a-z0-9-]+)?$/', $page)) $page = 'index.html';
  if (!throttled('notice:' . $me['id'], 20, 3600)) {
    db_update(function (&$db) use ($me) { throttle_add($db, 'notice:' . $me['id'], 3600); });
    // Logged with its message, so every member also sees it in To do on the dashboard.
    [$devices, $members] = push_send($cat, $title, $body, portal_url($page), null, ['notice' => true, 'id' => new_id(), 'body' => $body, 'url' => portal_url($page)]);
    flash("Sent to $members member" . ($members === 1 ? '' : 's') . '.');
  } else {
    flash('Too many notices in the last hour. Try again later.');
  }
  redirect(account_url('send-notice'));
}

$db = db_read();
$push = push_read();
$counts = [];
foreach (NOTIFY_CATS as $k => $v) $counts[$k] = 0;
$withDevice = [];
foreach ($push['subs'] as $s) $withDevice[$s['m']] = true;
foreach ($db['members'] as $m) {
  if ($m['status'] !== 'active' || empty($withDevice[$m['id']])) continue;
  foreach (member_cats($m) as $c) if (isset($counts[$c])) $counts[$c]++;
}

$opts = '';
foreach (NOTIFY_CATS as $k => [$label]) $opts .= '<option value="' . $k . '">' . h($label) . ' (' . $counts[$k] . ' member' . ($counts[$k] === 1 ? '' : 's') . ')</option>';
$pages = ['index.html' => 'Portal home', 'calendar.html' => 'Calendar', 'documents.html' => 'Documents', 'finances.html' => 'Budgets', 'fees.html' => 'Dues and fee history', 'reserves.html' => 'Reserves', 'maintenance.html' => 'Maintenance', 'governance.html' => 'Governance', 'participation.html' => 'Participation', 'issues.html' => 'Owner Forum'];
$popts = '';
foreach ($pages as $f => $l) if (is_file(dirname(__DIR__) . '/portal/' . $f) || dev()) $popts .= '<option value="' . $f . '">' . h($l) . '</option>';

$log = '';
foreach (array_slice($push['log'], 0, 10) as $e) {
  $log .= '<div class="acct-row"><div><strong>' . h($e['title']) . '</strong><span>' . h(NOTIFY_CATS[$e['cat']][0] ?? $e['cat']) . ' · ' . h(date('M j, Y, g:i A', strtotime($e['t']))) . '</span><span>Sent to ' . (int) $e['members'] . ' member' . ((int) $e['members'] === 1 ? '' : 's') . '</span></div></div>';
}

$html = flash() . '<section class="admin-sec"><h2>New notice</h2>
<form class="form-card" method="post" action="send-notice" onsubmit="return confirm(\'Send this notice now?\')">' . csrf_field() . '
  <label for="cat">Kind of notice</label><select id="cat" name="cat" required>' . $opts . '</select>
  <label for="title">Title</label><input id="title" name="title" required maxlength="60" placeholder="e.g., Meeting Monday at 6 PM">
  <label for="body">Message</label><textarea id="body" name="body" required maxlength="240" rows="3" placeholder="e.g., The EACA Board meets Monday, February 22, at 6:00 PM via Zoom."></textarea>
  <label for="page">Opens this page when tapped</label><select id="page" name="page">' . $popts . '</select>
  <button class="btn" type="submit">Send notice</button>
</form>
<p class="soft">Every notice also shows in each member’s To do list until they acknowledge it. Numbers show members who have phone notifications turned on for that kind of notice. Urgent notices go to every phone with notifications turned on.</p></section>
<section class="admin-sec"><h2>Recent notices</h2>' . ($log ?: '<p class="soft">None sent yet.</p>') . '</section>';

page('Send a notice', $html, 200, 'Send a notice to members’ phones and their To do list.');
