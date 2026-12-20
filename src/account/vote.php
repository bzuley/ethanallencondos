<?php
// Email voters: accept the electronic ballot agreement (?a=) or vote on a ballot (?t=).
// No sign-in. Each link carries a random token; only its hash is stored.
require __DIR__ . '/_lib.php';
require __DIR__ . '/_ballots.php';

header('Cache-Control: no-store');
$a = (string) ($_GET['a'] ?? $_POST['a'] ?? '');
$t = (string) ($_GET['t'] ?? $_POST['t'] ?? '');

if (throttled('vote-ip:' . client_ip(), 60, 3600)) { page('Please try again later', '<p>Too many attempts. Please wait an hour and try again.</p>', 429); exit; }
$bad = function () {
  db_update(function (&$db) { throttle_add($db, 'vote-ip:' . client_ip(), 3600); });
  page('Link not valid', '<p>This link isn’t valid or is no longer active. If you need a new one, contact the EACA Board.</p>', 404);
  exit;
};

// ---- Agreement ----
if ($a !== '') {
  if (!valid_token($a)) $bad();
  $find = function ($d) use ($a) { foreach ($d['voters'] ?? [] as $i => $v) if (!empty($v['ah']) && hash_equals($v['ah'], token_hash($a))) return $i; return null; };
  if ($find(bal_read()) === null) $bad();
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $in = ($_POST['action'] ?? '') === 'agree';
    if ($in && empty($_POST['agree'])) { flash('Check the box to accept the agreement.'); redirect(account_url('vote.php?a=' . $a)); }
    bal_update(function (&$d) use ($find, $in) {
      $i = $find($d);
      if ($i === null) return;
      $d['voters'][$i]['agreed'] = $in ? time() : null;
    });
    flash($in ? 'Thank you. You’ll receive EACA ballots by email.' : 'You’ve withdrawn. EACA will deliver future ballots to you on paper.');
    redirect(account_url('vote.php?a=' . $a));
  }
  $v = bal_read()['voters'][$find(bal_read())];
  $html = flash() . '<section class="admin-sec ballot"><p>For <strong>' . h($v['name']) . '</strong>, ' . h(unit_label($v['unit'])) . '</p>';
  if (!empty($v['agreed'])) {
    $html .= '<p>You accepted this agreement on ' . h(date('M j, Y', $v['agreed'])) . '.</p>' . ebal_agreement()
      . '<form method="post" action="vote.php" onsubmit="return confirm(\'Withdraw? EACA will deliver future ballots to you on paper.\')">' . csrf_field() . '<input type="hidden" name="a" value="' . h($a) . '"><input type="hidden" name="action" value="withdraw"><button type="submit" class="mini">Withdraw</button></form>';
  } else {
    $html .= '<form class="form-card ebal-form" method="post" action="vote.php">' . csrf_field() . '<input type="hidden" name="a" value="' . h($a) . '"><input type="hidden" name="action" value="agree">'
      . str_replace('through this website', 'by email', ebal_agreement()) . '<label class="check"><input type="checkbox" name="agree" value="1" required> I agree</label><button class="btn" type="submit">Receive ballots by email</button></form>'
      . '<p class="soft">This is optional. If you don’t accept, EACA will deliver your ballots on paper.</p>';
  }
  page('Ballots by email', $html . '</section>', 200, 'EACA votes held without a meeting.');
  exit;
}

// ---- Voting ----
if (!valid_token($t)) $bad();
$locate = function ($d) use ($t) {
  $th = token_hash($t);
  foreach ($d['ballots'] as $i => $b) foreach ($b['etok'] ?? [] as $hh => $vid) if (hash_equals($hh, $th)) return [$i, $vid];
  return null;
};
$loc = $locate(bal_load());
if (!$loc) $bad();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $choices = is_array($_POST['c'] ?? null) ? $_POST['c'] : [];
  $res = bal_update(function (&$d) use ($locate, $choices) {
    $loc = $locate($d);
    if (!$loc) return ['That link is no longer active.', null];
    [$i, $vid] = $loc;
    $b = $d['ballots'][$i];
    $vi = find_voter($d, $vid);
    if ($vi === null) return ['That link is no longer active.', null];
    $voter = $d['voters'][$vi];
    if ($b['status'] !== 'open') return ['This ballot is closed. Your vote was not counted.', null];
    foreach ($b['votes'] as $v) if ($v['m'] === 'email:' . $vid) return ['Your ballot was already received. It can’t be changed.', null];
    if (empty($b['test']) && ($prior = owner_voted($b, $voter['unit'], $voter['name'], $voter['email']))) return ['A ballot from you for ' . unit_label($voter['unit']) . ' was already received by ' . vote_route($prior) . '. Each owner votes once, and it can’t be changed.', null];
    $clean = [];
    foreach ($b['measures'] as $ms) {
      $c = strtolower(trim((string) ($choices[$ms['id']] ?? '')));
      if (!in_array($c, ['for', 'against'], true)) return ['Type For or Against for every item.', null];
      $clean[$ms['id']] = $c;
    }
    $receipt = strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
    $d['ballots'][$i]['votes'][] = ['unit' => $voter['unit'], 'm' => 'email:' . $vid, 'name' => $voter['name'], 'em' => $voter['email'], 'email' => true, 't' => time(), 'choices' => $clean, 'receipt' => $receipt];
    $d['ballots'][$i]['log'][] = ['t' => time(), 'e' => 'Email ballot received for ' . $voter['unit']];
    return ['Your ballot for ' . unit_label($voter['unit']) . ' was received. Receipt ' . $receipt . '.', [$b, $voter, $clean, $receipt]];
  });
  [$text, $mail] = $res;
  if ($mail) {
    [$b, $voter, $clean, $receipt] = $mail;
    $lines = '';
    foreach ($b['measures'] as $k => $ms) $lines .= ($k + 1) . '. ' . $ms['text'] . "\n   Your vote: " . ($clean[$ms['id']] === 'for' ? 'For' : 'Against') . "\n";
    send_mail($voter['email'], (!empty($b['test']) ? '[TEST] ' : '') . 'Ballot received: ' . $b['title'],
      "Hello {$voter['name']},\n\nThe ballot for " . unit_label($voter['unit']) . " was received on " . fmt_time(time()) . " Eastern.\n\n$lines\nReceipt: $receipt\n\n" . audit_head_line() . "\n\nBallots can't be changed once submitted. Keep this email for your records.");
  }
  flash($text);
  redirect(account_url('vote.php?t=' . $t));
}

$d = bal_load();
[$i, $vid] = $locate($d);
$b = $d['ballots'][$i];
$vi = find_voter($d, $vid);
if ($vi === null) $bad();
$voter = $d['voters'][$vi];
$mine = null;
foreach ($b['votes'] as $v) if ($v['m'] === 'email:' . $vid) $mine = $v;

$html = flash() . (!empty($b['test']) ? '<p class="ballot-test" role="note"><strong>Test ballot</strong> Not an official EACA vote.</p>' : '') . '<section class="admin-sec ballot">';
if ($b['intro'] !== '') $html .= '<p class="ballot-intro">' . nl2br(h($b['intro'])) . '</p>';
$html .= ballot_statements($b);
if ($mine) {
  $html .= msg('Your ballot was received on ' . h(fmt_time($mine['t'])) . '. Receipt ' . h($mine['receipt']) . '.');
} elseif ($b['status'] !== 'open') {
  $html .= msg('This ballot is closed.', 'error');
} else {
  $html .= '<form class="form-card ballot-form" method="post" action="vote.php" onsubmit="return confirm(\'Submit this ballot? It can’t be changed afterward.\')">' . csrf_field()
    . '<input type="hidden" name="t" value="' . h($t) . '"><p>Voting as <strong>' . h($voter['name']) . '</strong> for <strong>' . h(unit_label($voter['unit'])) . '</strong></p>';
  foreach ($b['measures'] as $k => $ms) {
    $html .= '<fieldset class="measure"><legend>' . (count($b['measures']) > 1 ? ($k + 1) . '. ' : '') . h($ms['text']) . '</legend>'
      . '<label for="c' . $k . '">Type For or Against</label><input id="c' . $k . '" name="c[' . h($ms['id']) . ']" required autocomplete="off" autocapitalize="words" pattern="\\s*([Ff][Oo][Rr]|[Aa][Gg][Aa][Ii][Nn][Ss][Tt])\\s*" title="Type For or Against"></fieldset>';
  }
  $html .= '<button class="btn" type="submit">Submit ballot</button></form>';
}
$html .= '<p class="soft">This link is just for you. Don’t forward it.</p></section>';
page($b['title'], $html, 200, $b['status'] === 'open' ? 'Open until ' . h(fmt_time($b['deadline'])) . ' Eastern' : 'Closed');
