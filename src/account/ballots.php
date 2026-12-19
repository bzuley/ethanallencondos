<?php
// Owners: see open ballots, vote once per unit, and see results after a ballot closes.
// Test ballots are visible only to EACA Board members and administrators.
require __DIR__ . '/_lib.php';
require __DIR__ . '/_ballots.php';
require_once __DIR__ . '/_push.php';

$me = require_member();
$manager = can_manage_ballots($me);
$visible = function ($b) use ($manager) { return $b['status'] !== 'draft' && (empty($b['test']) || $manager); };

// Dashboard feed: open ballots this member can see, and whether they have voted.
if (isset($_GET['open'])) {
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  $list = [];
  foreach (bal_load()['ballots'] as $b) {
    if ($b['status'] !== 'open' || !$visible($b)) continue;
    $voted = empty($b['test']) && !empty($me['unit']) && my_vote($b, $me['id'], $me['unit']);
    $list[] = ['title' => (!empty($b['test']) ? '[Test] ' : '') . $b['title'], 'deadline' => fmt_time($b['deadline']), 'url' => account_url('ballots.php?id=' . $b['id']), 'voted' => (bool) $voted];
  }
  $pushOn = false;
  foreach ((push_read()['subs'] ?? []) as $sub) if (($sub['m'] ?? '') === $me['id']) { $pushOn = true; break; }
  echo json_encode(['ballots' => $list, 'optedIn' => !empty($me['ebal']), 'pushOn' => $pushOn], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

// Document library feed: closed ballots with totals and outcomes only (no names or unit votes).
if (isset($_GET['library'])) {
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  $docs = [];
  foreach (bal_load()['ballots'] as $b) {
    if ($b['status'] !== 'closed' || !$visible($b)) continue;
    $t = tally($b);
    $parts = [];
    foreach ($b['measures'] as $k => $ms) { $r = $t['measures'][$ms['id']]; $parts[] = (count($b['measures']) > 1 ? ($k + 1) . '. ' : '') . $ms['text'] . ': ' . ($r['passes'] ? 'Approved' : 'Not approved') . '. ' . tally_line($r); }
    $day = date('Y-m-d', $b['closed']);
    $docs[] = ['category' => 'Ballot results', 'title' => (!empty($b['test']) ? '[Test] ' : '') . 'Ballot results, ' . $b['title'], 'date' => $day, 'added' => $day,
      'file' => account_url('ballots.php?id=' . $b['id']), 'source' => 'EACA ballot without a meeting',
      'summary' => $t['returned'] . ' of 19 units returned a ballot. Quorum ' . ($t['quorum'] ? 'met' : 'not met') . '. ' . implode('. ', $parts)];
  }
  echo json_encode(['documents' => $docs], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['optin', 'optout'], true)) {
  check_csrf();
  $in = $_POST['action'] === 'optin';
  if ($in && empty($_POST['agree'])) { flash('Check the box to accept the agreement.'); redirect(account_url('ballots.php')); }
  db_update(function (&$db) use ($me, $in) {
    $i = find_member($db, 'id', $me['id']);
    if ($i === null) return;
    if ($in) $db['members'][$i]['ebal'] = date('c'); else unset($db['members'][$i]['ebal']);
  });
  flash($in ? 'You’ve opted in to electronic ballots.' : 'You’ve withdrawn from electronic ballots. EACA will deliver future ballots to you on paper.');
  redirect(account_url('ballots.php'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $id = (string) ($_POST['id'] ?? '');
  $unit = (string) ($_POST['unit'] ?? '');
  $choices = is_array($_POST['c'] ?? null) ? $_POST['c'] : [];
  $result = bal_update(function (&$d) use ($id, $unit, $choices, $me, $manager, $visible) {
    $i = find_ballot($d, $id);
    if ($i === null || !$visible($d['ballots'][$i])) return ['That ballot is not available.', null];
    $b = $d['ballots'][$i];
    if ($b['status'] !== 'open') return ['This ballot is closed. Your vote was not counted.', null];
    // Official ballots: the member votes for the unit on their account. Test ballots: a manager picks any unit.
    if (empty($b['test']) && empty($me['ebal'])) return ['Opt in to electronic ballots first. The agreement is on the Ballots page.', null];
    if (empty($b['test'])) $unit = (string) ($me['unit'] ?? '');
    elseif (!$manager) return ['That ballot is not available.', null];
    if (!in_array($unit, UNITS, true)) return ['Your account isn’t linked to a unit yet. Ask the site administrator to add it.', null];
    // Official: each owner once. Test: up to two ballots per unit, to try the co-owner rule.
    if (empty($b['test']) ? my_vote($b, $me['id'], $unit) : count(unit_votes($b, $unit)) >= 2) return ['You already submitted a ballot for ' . unit_label($unit) . '. It can’t be changed.', null];
    $clean = [];
    foreach ($b['measures'] as $ms) {
      $c = strtolower(trim((string) ($choices[$ms['id']] ?? '')));
      if (!in_array($c, ['for', 'against'], true)) return ['Type For or Against for every item.', null];
      $clean[$ms['id']] = $c;
    }
    $receipt = strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
    $d['ballots'][$i]['votes'][] = ['unit' => $unit, 'm' => $me['id'], 'name' => $me['name'], 't' => time(), 'choices' => $clean, 'receipt' => $receipt];
    $d['ballots'][$i]['log'][] = ['t' => time(), 'e' => 'Ballot received for ' . $unit];
    return ['Your ballot for ' . unit_label($unit) . ' was received. Receipt ' . $receipt . '.', [$b, $unit, $clean, $receipt]];
  });
  [$text, $mail] = $result;
  if ($mail) {
    [$b, $unit, $clean, $receipt] = $mail;
    $lines = '';
    foreach ($b['measures'] as $k => $ms) $lines .= ($k + 1) . '. ' . $ms['text'] . "\n   Your vote: " . ($clean[$ms['id']] === 'for' ? 'For' : 'Against') . "\n";
    send_mail($me['email'], (!empty($b['test']) ? '[TEST] ' : '') . 'Ballot received: ' . $b['title'],
      "Hello {$me['name']},\n\nThe ballot for " . unit_label($unit) . " was received on " . fmt_time(time()) . " Eastern.\n\n$lines\nReceipt: $receipt\n\nBallots can't be changed once submitted. Keep this email for your records.");
  }
  flash($text);
  redirect(account_url('ballots.php' . ($id ? '?id=' . rawurlencode($id) : '')));
}

$d = bal_load();
$id = (string) ($_GET['id'] ?? '');
$test = '<p class="ballot-test" role="note"><strong>Test ballot</strong> Not an official EACA vote. Visible only to EACA Board members and administrators.</p>';

if ($id !== '') {
  $i = find_ballot($d, $id);
  if ($i === null || !$visible($d['ballots'][$i])) { page('Ballot not found', '<p>That ballot is not available.</p><p><a href="ballots.php">All ballots</a></p>', 404); exit; }
  $b = $d['ballots'][$i];
  $html = flash() . (!empty($b['test']) ? $test : '');
  $html .= '<section class="admin-sec ballot">';
  if ($b['intro'] !== '') $html .= '<p class="ballot-intro">' . nl2br(h($b['intro'])) . '</p>';
  $html .= ballot_statements($b);

  if ($b['status'] === 'open') {
    $myUnit = (string) ($me['unit'] ?? '');
    $mine = empty($b['test']) && $myUnit ? my_vote($b, $me['id'], $myUnit) : null;
    $co = empty($b['test']) && $myUnit && !$mine && unit_votes($b, $myUnit);
    if ($mine) {
      $html .= msg('A ballot for ' . h(unit_label($myUnit)) . ' was received on ' . h(fmt_time($mine['t'])) . '. Receipt ' . h($mine['receipt']) . '.');
    } elseif (empty($b['test']) && empty($me['ebal'])) {
      $html .= msg('To vote here, first opt in to electronic ballots on the <a href="ballots.php">Ballots page</a>. Otherwise EACA will deliver your ballot on paper.', 'error');
    } elseif (empty($b['test']) && !$myUnit) {
      $html .= msg('Your account isn’t linked to a unit yet, so you can’t vote. Ask the site administrator to add it.', 'error');
    } else {
      $html .= '<form class="form-card ballot-form" method="post" action="ballots.php" onsubmit="return confirm(\'Submit this ballot? It can’t be changed afterward.\')">' . csrf_field()
        . '<input type="hidden" name="id" value="' . h($b['id']) . '">';
      if (!empty($b['test'])) {
        $opts = '';
        foreach (UNITS as $u) { $n = count(unit_votes($b, $u)); if ($n < 2) $opts .= '<option value="' . $u . '">' . h(unit_label($u)) . ($n ? ' (second co-owner)' : '') . '</option>'; }
        $html .= '<label for="unit">Vote as (testing only)</label><select id="unit" name="unit" required>' . $opts . '</select>';
      } else {
        $html .= '<p>Voting as <strong>' . h($me['name']) . '</strong> for <strong>' . h(unit_label($myUnit)) . '</strong></p>'
          . ($co ? '<p class="soft">Another owner of your unit has voted. ' . h(CO_RULE) . '</p>' : '');
      }
      foreach ($b['measures'] as $k => $ms) {
        $html .= '<fieldset class="measure"><legend>' . (count($b['measures']) > 1 ? ($k + 1) . '. ' : '') . h($ms['text']) . '</legend>'
          . '<label for="c' . $k . '">Type For or Against</label><input id="c' . $k . '" name="c[' . h($ms['id']) . ']" required autocomplete="off" autocapitalize="words" pattern="\\s*([Ff][Oo][Rr]|[Aa][Gg][Aa][Ii][Nn][Ss][Tt])\\s*" title="Type For or Against"></fieldset>';
      }
      $html .= '<button class="btn" type="submit">Submit ballot</button></form>';
    }
    $html .= '<p class="soft">Results are shown after the ballot closes.</p>';
  } else {
    $t = tally($b);
    $html .= '<h2>Results</h2><p>' . $t['returned'] . ' of 19 units returned a ballot. Quorum of ' . (int) $b['quorum'] . ' ' . ($t['quorum'] ? 'was met.' : 'was not met, so no item passed.') . '</p>';
    foreach ($b['measures'] as $k => $ms) {
      $r = $t['measures'][$ms['id']];
      $html .= '<div class="acct-row"><div><strong>' . (count($b['measures']) > 1 ? ($k + 1) . '. ' : '') . h($ms['text']) . '</strong><span>' . h(tally_line($r)) . '</span><span>' . h(basis_text($ms)) . '.</span></div>'
        . '<div><span class="tag' . ($r['passes'] ? '' : ' wait') . '">' . ($r['passes'] ? 'Approved' : 'Not approved') . '</span></div></div>';
    }
    $html .= '<p class="soft">Closed ' . h(fmt_time($b['closed'])) . '. Ballot records are kept for at least one year, and owners may ask to inspect them (27A V.S.A. § 3-118).</p>';
  }
  $html .= '<p><a href="ballots.php">All ballots</a></p></section>';
  page($b['title'], $html, 200, $b['status'] === 'open' ? 'Open until ' . h(fmt_time($b['deadline'])) . ' Eastern' : 'Closed');
  exit;
}

$open = ''; $closed = '';
foreach (array_reverse($d['ballots']) as $b) {
  if (!$visible($b)) continue;
  $row = '<div class="acct-row"><div><strong><a href="ballots.php?id=' . h($b['id']) . '">' . h($b['title']) . '</a></strong>'
    . '<span>' . ($b['status'] === 'open' ? 'Return by ' . h(fmt_time($b['deadline'])) : 'Closed ' . h(fmt_time($b['closed']))) . '</span>'
    . (!empty($b['test']) ? '<span class="tags"><span class="tag wait">Test</span></span>' : '') . '</div></div>';
  if ($b['status'] === 'open') $open .= $row; else $closed .= $row;
}
$optin = !empty($me['ebal'])
  ? '<section class="admin-sec"><h2>Electronic ballots</h2><p>You opted in on ' . h(date('M j, Y', strtotime($me['ebal']))) . '.</p>' . ebal_agreement()
    . '<form method="post" action="ballots.php" onsubmit="return confirm(\'Withdraw from electronic ballots? EACA will deliver future ballots to you on paper.\')">' . csrf_field() . '<input type="hidden" name="action" value="optout"><button type="submit" class="mini">Withdraw</button></form></section>'
  : '<section class="admin-sec" id="ebal"><h2>Electronic ballots</h2><form class="form-card ebal-form" method="post" action="ballots.php">' . csrf_field() . '<input type="hidden" name="action" value="optin">'
    . ebal_agreement() . '<label class="check"><input type="checkbox" name="agree" value="1" required> I agree</label><button class="btn" type="submit">Opt in to electronic ballots</button></form>'
    . '<p class="soft">Opting in is not required. Without it, you’ll receive ballots on paper.</p></section>';
$html = flash() . $optin
  . '<section class="admin-sec"><h2>Open ballots</h2>' . ($open ?: '<p class="soft">No ballots are open.</p>') . '</section>'
  . '<section class="admin-sec"><h2>Closed ballots</h2>' . ($closed ?: '<p class="soft">None yet.</p>') . '</section>'
  . ($manager ? '<p><a class="panel-link" href="ballot-admin.php">Manage ballots <span aria-hidden="true">→</span></a></p>' : '')
  . '<p class="soft">EACA can hold a vote by paper or electronic ballot without a meeting (27A V.S.A. § 3-110(d) · Bylaws § 2.12). Each unit has one vote.</p>';
page('Ballots', $html, 200, 'Vote on EACA matters without a meeting.');
