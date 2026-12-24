<?php
// Push notifications: VAPID keys, device subscriptions, member choices, and sending.
// Not a page: .htaccess refuses requests for files starting with "_".
// Messages are encrypted for each device (RFC 8291) and signed with this site's key (RFC 8292),
// using only PHP's built-in OpenSSL and cURL, so nothing extra has to be installed on the host.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

// key => [label, description, always on]
// Restricted owners get only these.
const LIMITED_CATS = ['urgent', 'meetings', 'maintenance'];
const NOTIFY_CATS = [
  'urgent'      => ['Urgent notices', 'Emergencies and time-sensitive notices. Always on.', true],
  'meetings'    => ['Meeting reminders', 'EACA Board and annual meetings.', false],
  'minutes'     => ['Minutes and agendas', 'When new meeting minutes or agendas are posted.', false],
  'maintenance' => ['Maintenance notices', 'Work on the buildings and grounds, and water or power shutoffs.', false],
  'surveys'     => ['Surveys', 'When the EACA Board sends a survey.', false],
  'committees'  => ['Committee messages', 'New messages in committees you serve on.', false],
];

function b64u($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec($s) { return base64_decode(strtr((string) $s, '-_', '+/') . str_repeat('=', (4 - strlen((string) $s) % 4) % 4), true); }

// ---- Storage (a separate file from member records) -------------------------------

function push_read() {
  $f = data_dir() . '/push.json';
  $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
  return is_array($d) ? $d + ['subs' => [], 'log' => []] : ['subs' => [], 'log' => []];
}

function push_update(callable $fn) {
  $dir = data_dir();
  $lock = fopen("$dir/push.lock", 'c');
  flock($lock, LOCK_EX);
  $d = push_read();
  $result = $fn($d);
  $tmp = "$dir/push.json." . bin2hex(random_bytes(4));
  file_put_contents($tmp, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  @chmod($tmp, 0600);
  rename($tmp, "$dir/push.json");
  flock($lock, LOCK_UN);
  fclose($lock);
  return $result;
}

// A member's chosen categories. New members get everything.
function member_cats($m) {
  $c = $m['notify'] ?? array_keys(NOTIFY_CATS);
  foreach (NOTIFY_CATS as $k => $v) if ($v[2] && !in_array($k, $c, true)) $c[] = $k;
  return empty($m['limited']) ? $c : array_values(array_intersect($c, LIMITED_CATS));
}

// ---- Keys ------------------------------------------------------------------------

function ec_raw_public($key) {
  $d = openssl_pkey_get_details($key)['ec'];
  return "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
}

function ec_new() { return openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']); }

// The site's VAPID key pair, made once and kept with the member records.
function vapid() {
  static $v = null;
  if ($v) return $v;
  $f = data_dir() . '/vapid.pem';
  if (!is_file($f)) {
    openssl_pkey_export(ec_new(), $pem);
    $tmp = "$f." . bin2hex(random_bytes(4));
    file_put_contents($tmp, $pem);
    @chmod($tmp, 0600);
    if (!is_file($f)) rename($tmp, $f); else @unlink($tmp);
  }
  $key = openssl_pkey_get_private((string) file_get_contents($f));
  return $v = ['key' => $key, 'public' => ec_raw_public($key)];
}

function vapid_public_b64() { return b64u(vapid()['public']); }

function raw_to_pem_public($raw) {
  $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
  return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

// OpenSSL returns a DER signature; JWT ES256 wants r and s, 32 bytes each.
function der_to_raw_sig($der) {
  $pos = 2;
  if (ord($der[1]) & 0x80) $pos += ord($der[1]) & 0x7f;
  $out = '';
  for ($i = 0; $i < 2; $i++) {
    $len = ord($der[$pos + 1]);
    $int = ltrim(substr($der, $pos + 2, $len), "\0");
    $out .= str_pad($int, 32, "\0", STR_PAD_LEFT);
    $pos += 2 + $len;
  }
  return $out;
}

function vapid_header($endpoint) {
  $u = parse_url($endpoint);
  $aud = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
  $data = b64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.' . b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => 'mailto:' . ADMIN_EMAIL]));
  openssl_sign($data, $sig, vapid()['key'], OPENSSL_ALGO_SHA256);
  return 'vapid t=' . $data . '.' . b64u(der_to_raw_sig($sig)) . ', k=' . vapid_public_b64();
}

// ---- Encryption (aes128gcm) ------------------------------------------------------

function push_encrypt($payload, $uaPublic, $authSecret) {
  $as = ec_new();
  $asPublic = ec_raw_public($as);
  $shared = openssl_pkey_derive(openssl_pkey_get_public(raw_to_pem_public($uaPublic)), $as, 32);
  if ($shared === false) throw new RuntimeException('Bad device key');
  $prkKey = hash_hmac('sha256', $shared, $authSecret, true);
  $ikm = hash_hmac('sha256', "WebPush: info\0" . $uaPublic . $asPublic . "\x01", $prkKey, true);
  $salt = random_bytes(16);
  $prk = hash_hmac('sha256', $ikm, $salt, true);
  $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
  $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);
  $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
  return $salt . pack('N', 4096) . chr(65) . $asPublic . $ct . $tag;
}

// Sends one message to one device. Returns the HTTP status (0 on network failure).
function push_send_one($sub, $payload, $ttl = 86400) {
  $body = push_encrypt($payload, b64u_dec($sub['p256dh']), b64u_dec($sub['auth']));
  $ch = curl_init($sub['endpoint']);
  curl_setopt_array($ch, [
    CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
    CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: ' . $ttl, 'Urgency: normal', 'Authorization: ' . vapid_header($sub['endpoint'])],
  ]);
  curl_exec($ch);
  $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  curl_close($ch);
  return $code;
}

// Sends to every administrator who turned on notifications on a device. A failure never stops the page.
function push_admins($title, $body, $url) {
  foreach (db_read()['members'] as $m) if (!empty($m['admin']) && $m['status'] === 'active') {
    try { push_send('admin', $title, $body, $url, $m['id']); } catch (Throwable $e) {}
  }
}

// Sends to every device of every active member who chose $cat (or to one member only).
// Devices the push service reports as gone are removed. Returns [devices reached, members reached].
function push_send($cat, $title, $body, $url, $onlyMember = null, $logExtra = []) {
  $db = db_read();
  $active = [];
  foreach ($db['members'] as $m) {
    if ($m['status'] !== 'active') continue;
    if ($onlyMember !== null && $m['id'] !== $onlyMember) continue;
    if ($onlyMember === null && !in_array($cat, member_cats($m), true)) continue;
    $active[$m['id']] = true;
  }
  $payload = json_encode(['title' => $title, 'body' => $body, 'url' => $url, 'tag' => $cat . '-' . time()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  $sent = 0; $members = []; $gone = [];
  foreach (push_read()['subs'] as $s) {
    if (empty($active[$s['m']])) continue;
    try { $code = push_send_one($s, $payload); } catch (Throwable $e) { $code = 0; }
    if ($code >= 200 && $code < 300) { $sent++; $members[$s['m']] = true; }
    elseif ($code === 404 || $code === 410) $gone[] = $s['endpoint'];
  }
  if ($gone || $onlyMember === null) push_update(function (&$d) use ($gone, $cat, $title, $sent, $members, $onlyMember, $logExtra) {
    $d['subs'] = array_values(array_filter($d['subs'], function ($s) use ($gone) { return !in_array($s['endpoint'], $gone, true); }));
    if ($onlyMember === null) {
      array_unshift($d['log'], ['t' => date('c'), 'cat' => $cat, 'title' => $title, 'devices' => $sent, 'members' => count($members)] + $logExtra);
      $d['log'] = array_slice($d['log'], 0, 500);
    }
  });
  return [$sent, count($members)];
}
