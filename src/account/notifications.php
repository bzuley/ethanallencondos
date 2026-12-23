<?php
// Member page: turn notifications on for this device and choose which kinds to get.
require __DIR__ . '/_lib.php';
require __DIR__ . '/_push.php';

$me = require_member();

// Only the push services of the major browsers. Anything else is refused, so the server
// never sends requests to addresses a visitor makes up.
function allowed_endpoint($url) {
  $u = parse_url((string) $url);
  if (($u['scheme'] ?? '') !== 'https' || empty($u['host']) || strlen($url) > 1000) return false;
  $host = strtolower($u['host']);
  foreach (['fcm.googleapis.com', 'updates.push.services.mozilla.com', 'push.services.mozilla.com', 'web.push.apple.com'] as $h) if ($host === $h) return true;
  foreach (['.push.apple.com', '.notify.windows.com'] as $suffix) if (substr($host, -strlen($suffix)) === $suffix) return true;
  return false;
}

function json_out($a, $code = 200) { http_response_code($code); header('Content-Type: application/json'); header('Cache-Control: no-store'); echo json_encode($a); exit; }

// The dashboard asks for this to turn notifications on with one tap.
if (isset($_GET['key'])) json_out(['key' => vapid_public_b64(), 'csrf' => csrf()]);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = (string) ($_POST['action'] ?? '');
  if (in_array($action, ['subscribe', 'unsubscribe', 'test', 'ack'], true)) {
    start_session();
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'])) json_out(['error' => 'Reload the page and try again.'], 400);
    // A notice or new document acknowledged in To do. Kept on the account, so it clears on every device.
    if ($action === 'ack') {
      // One id, or several from Dismiss all.
      $ids = array_slice(array_map('strval', (array) ($_POST['id'] ?? [])), 0, 200);
      foreach ($ids as $nid) if (!preg_match('/^(doc:[\w\/.()\#=:%?\-]{1,200}|[a-zA-Z0-9_-]{1,40})$/', $nid)) json_out(['error' => 'Unknown notice.'], 400);
      db_update(function (&$db) use ($me, $ids) {
        $i = find_member($db, 'id', $me['id']);
        if ($i === null) return;
        $a = $db['members'][$i]['acked'] ?? [];
        foreach ($ids as $nid) if (!in_array($nid, $a, true)) $a[] = $nid;
        $db['members'][$i]['acked'] = array_slice($a, -1000);
      });
      json_out(['ok' => true]);
    }
    $endpoint = (string) ($_POST['endpoint'] ?? '');
    if ($action === 'subscribe') {
      $p256dh = b64u_dec($_POST['p256dh'] ?? '');
      $auth = b64u_dec($_POST['auth'] ?? '');
      if (!allowed_endpoint($endpoint) || !$p256dh || strlen($p256dh) !== 65 || !$auth || strlen($auth) !== 16) json_out(['error' => 'This browser sent a subscription the site can’t use.'], 400);
      push_update(function (&$d) use ($me, $endpoint) {
        $d['subs'] = array_values(array_filter($d['subs'], function ($s) use ($endpoint) { return $s['endpoint'] !== $endpoint; }));
        $d['subs'][] = ['m' => $me['id'], 'endpoint' => $endpoint, 'p256dh' => $_POST['p256dh'], 'auth' => $_POST['auth'], 'added' => date('c'), 'agent' => clean($_SERVER['HTTP_USER_AGENT'] ?? '', 200)];
      });
      json_out(['ok' => true]);
    }
    if ($action === 'unsubscribe') {
      push_update(function (&$d) use ($me, $endpoint) {
        $d['subs'] = array_values(array_filter($d['subs'], function ($s) use ($me, $endpoint) { return !($s['m'] === $me['id'] && $s['endpoint'] === $endpoint); }));
      });
      json_out(['ok' => true]);
    }
    [$n] = push_send('test', 'Notifications are on', 'This is a test from Ethan Allen Condos.', portal_url('index.html'), $me['id']);
    json_out(['ok' => true, 'sent' => $n]);
  }
  // Category choices (an ordinary form).
  check_csrf();
  if ($action === 'roster') {
    $hide = !empty($_POST['hide_roster']);
    db_update(function (&$db) use ($me, $hide) {
      $i = find_member($db, 'id', $me['id']);
      if ($i !== null) $db['members'][$i]['hide_roster'] = $hide;
    });
    flash('Your roster choice is saved.');
    redirect(account_url('notifications'));
  }
  $chosen = array_values(array_intersect(array_keys(NOTIFY_CATS), (array) ($_POST['cat'] ?? [])));
  db_update(function (&$db) use ($me, $chosen) {
    $i = find_member($db, 'id', $me['id']);
    if ($i !== null) $db['members'][$i]['notify'] = $chosen;
  });
  flash('Your notification choices are saved.');
  redirect(account_url('notifications'));
}

$cats = member_cats($me);

$list = '';
foreach (NOTIFY_CATS as $k => [$label, $desc, $always]) {
  if (is_limited($me) && !in_array($k, LIMITED_CATS, true)) continue;
  $list .= '<label class="check notify-cat"><input type="checkbox" name="cat[]" value="' . $k . '"' . (in_array($k, $cats, true) ? ' checked' : '') . ($always ? ' checked disabled' : '') . '><span><strong>' . h($label) . '</strong><small>' . h($desc) . '</small></span></label>';
}

$html = flash() . '<div id="phoneOnly" hidden><section class="admin-sec"><h2>Phone notifications</h2>
<p class="soft">Notifications pop up on your phone, even when the site isn’t open. They don’t change what you see on the website.</p>
<div class="form-card" id="pushCard" data-key="' . h(vapid_public_b64()) . '" data-csrf="' . h(csrf()) . '">
  <p id="pushStatus">Checking this device…</p>
  <p class="btn-row"><button class="btn" type="button" id="pushOn" hidden>Turn on notifications</button> <button class="btn btn-ghost" type="button" id="pushTest" hidden>Send a test</button> <button class="btn btn-ghost" type="button" id="pushOff" hidden>Turn off on this device</button></p>
  <p class="soft">Turn them on separately on each phone.</p>
</div></section>
<section class="admin-sec"><h2>Which notifications to get</h2>
<p class="soft">For every phone where notifications are on.</p>
<form class="form-card" method="post" action="notifications">' . csrf_field() . $list . '
  <button class="btn" type="submit">Save choices</button>
</form></section>
</div>
<section class="admin-sec" id="roster"><h2>Board roster</h2>
<p class="soft">The EACA Board and the site administrator keep a roster of every home. You can hide your contact details from the board. Your name and home stay listed, and the administrator can still see your details.</p>
<form class="form-card" method="post" action="notifications">' . csrf_field() . '<input type="hidden" name="action" value="roster">
  <label class="check"><input type="checkbox" name="hide_roster" value="1"' . (!empty($me['hide_roster']) ? ' checked' : '') . '> Hide my contact details from the board</label>
  <button class="btn" type="submit">Save</button>
</form></section>
<section class="admin-sec" id="pw"><h2>Password</h2>
<form class="form-card" method="post" action="password">' . csrf_field() . '
  <input type="email" name="username" autocomplete="username" value="' . h($me['email']) . '" hidden>
  <label for="current">Current password</label>
  <input id="current" name="current" type="password" autocomplete="current-password" required>
  <label for="password">New password</label>
  <input id="password" name="password" type="password" autocomplete="new-password" minlength="' . MIN_PASSWORD . '" required aria-describedby="pwhint">
  <p class="hint" id="pwhint">At least ' . MIN_PASSWORD . ' characters.</p>
  <label for="confirm">Type the new password again</label>
  <input id="confirm" name="confirm" type="password" autocomplete="new-password" minlength="' . MIN_PASSWORD . '" required>
  <button class="btn" type="submit">Change password</button>
</form></section>
<script>
(function () {
  // Phones only. Other devices see just the password section.
  var ua = navigator.userAgent;
  if (!((/iPhone|iPod/.test(ua) || /Android.*Mobile/.test(ua)) && !/OculusBrowser|Quest|VR /.test(ua))) return;
  document.getElementById("phoneOnly").hidden = false;
  var card = document.getElementById("pushCard"), status = document.getElementById("pushStatus");
  var on = document.getElementById("pushOn"), off = document.getElementById("pushOff"), test = document.getElementById("pushTest");
  var ios = /iPhone|iPad|iPod/.test(navigator.userAgent) || (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1);
  var standalone = window.matchMedia("(display-mode: standalone), (display-mode: minimal-ui)").matches || navigator.standalone === true;
  function say(t) { status.textContent = t; }
  function post(data) {
    var f = new FormData(); f.append("csrf", card.dataset.csrf);
    for (var k in data) f.append(k, data[k]);
    return fetch("notifications", { method: "POST", body: f, credentials: "same-origin" }).then(function (r) { return r.json(); });
  }
  function key(b64) {
    var s = atob((b64 + "===".slice((b64.length + 3) % 4)).replace(/-/g, "+").replace(/_/g, "/")), a = new Uint8Array(s.length);
    for (var i = 0; i < s.length; i++) a[i] = s.charCodeAt(i);
    return a;
  }
  function b64(buf) { return btoa(String.fromCharCode.apply(null, new Uint8Array(buf))).replace(/\+/g, "-").replace(/\//g, "_").replace(/=+$/, ""); }
  function show(sub) {
    on.hidden = !!sub; off.hidden = test.hidden = !sub;
    say(sub ? "Notifications are on for this device." : "Notifications are off for this device.");
  }
  if (!("serviceWorker" in navigator) || !("PushManager" in window) || !("Notification" in window)) {
    say(ios && !standalone ? "On iPhone and iPad, add the app to your home screen first, then open it from there and come back to this page." : "This browser can’t receive notifications.");
    return;
  }
  // If blocked, check again when the person comes back from their settings, so no reload is needed.
  if (Notification.permission === "denied") {
    say("Your phone or browser is blocking notifications from this site. Turn them on in its settings, then come back here.");
    var recheck = function () { if (Notification.permission !== "denied") { document.removeEventListener("visibilitychange", recheck); window.removeEventListener("focus", recheck); start(); } };
    document.addEventListener("visibilitychange", recheck); window.addEventListener("focus", recheck);
    return;
  }
  start();
  function start() {
  navigator.serviceWorker.register("/sw.js").then(function () { return navigator.serviceWorker.ready; }).then(function (reg) {
    reg.pushManager.getSubscription().then(function (sub) {
      if (sub) post({ action: "subscribe", endpoint: sub.endpoint, p256dh: b64(sub.getKey("p256dh")), auth: b64(sub.getKey("auth")) });
      show(sub);
    });
    on.addEventListener("click", function () {
      say("Asking for permission…");
      Notification.requestPermission().then(function (p) {
        if (p !== "granted") { say("Permission was not given, so notifications stay off."); return; }
        return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key(card.dataset.key) }).then(function (sub) {
          return post({ action: "subscribe", endpoint: sub.endpoint, p256dh: b64(sub.getKey("p256dh")), auth: b64(sub.getKey("auth")) }).then(function (r) {
            if (r.error) { say(r.error); sub.unsubscribe(); return; }
            show(sub);
          });
        });
      }).catch(function () { say("Something went wrong. Please try again."); });
    });
    off.addEventListener("click", function () {
      reg.pushManager.getSubscription().then(function (sub) {
        if (!sub) return show(null);
        return post({ action: "unsubscribe", endpoint: sub.endpoint }).then(function () { return sub.unsubscribe(); }).then(function () { show(null); });
      });
    });
    test.addEventListener("click", function () {
      say("Sending a test…");
      post({ action: "test" }).then(function (r) { say(r.sent ? "Test sent. It should arrive in a few seconds." : "The test could not be delivered. Turn notifications off and on again."); });
    });
  });
  }
})();
</script>';

page('Settings', $html, 200, 'Your password, the board roster, and notifications on your phone.');
