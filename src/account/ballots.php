<?php
// Owners: see open ballots, vote once per unit, and see results after a ballot closes.
// Test ballots are visible only to EACA Board members and administrators.
require __DIR__ . '/_lib.php';
require __DIR__ . '/_ballots.php';
require_once __DIR__ . '/_push.php';
require_once __DIR__ . '/_groups.php';
require_once __DIR__ . '/_library.php';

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
    $list[] = ['title' => (!empty($b['test']) ? '[Test] ' : '') . $b['title'], 'deadline' => fmt_time($b['deadline']), 'url' => account_url('ballots?id=' . $b['id']), 'voted' => (bool) $voted];
  }
  // EACA Board members: agenda requests in the Owner Forum not yet marked reviewed.
  $f = data_dir() . '/issues.json';
  $iss = is_file($f) ? (json_decode((string) file_get_contents($f), true)['issues'] ?? []) : [];
  $agendaItems = [];
  if (is_board($me) && !is_limited($me)) {
    // Support is counted in homes, the same way the Owner Forum counts it. Votes are stored under codes.
    $key = is_file(data_dir() . '/issues.key') ? (string) file_get_contents(data_dir() . '/issues.key') : '';
    $all = db_read()['members'];
    foreach ($iss as $x) {
      if (($x['goal'] ?? '') !== 'agenda' || !empty($x['reviewed']) || !empty($x['resolved'])) continue;
      $homes = [];
      foreach ($all as $mm) if (($mm['status'] ?? '') === 'active' && !empty($mm['unit']) && ($x['votes'][hash_hmac('sha256', $mm['id'] . '|v:' . $x['id'], $key)] ?? 0) > 0) $homes[$mm['unit']] = 1;
      $agendaItems[] = ['title' => $x['title'], 'note' => 'Support: ' . count($homes) . ' of 19 homes · Added ' . date('M j', strtotime($x['created'])) . (!empty($x['name']) ? ' by ' . $x['name'] : '')];
    }
  }
  // Administrators: recommendations waiting for approval.
  $recsPending = null;
  if (!empty($me['admin']) && !is_limited($me)) {
    $f = data_dir() . '/recs.json';
    $recsPending = 0;
    foreach (is_file($f) ? (json_decode((string) file_get_contents($f), true)['recs'] ?? []) : [] as $x)
      $recsPending += empty($x['pending']) ? 0 : 1;
  }
  // Administrators: people waiting for an account.
  $acctPending = empty($me['admin']) ? 0 : count(array_filter(db_read()['members'], function ($m) { return $m['status'] === 'pending'; }));
  // Administrators: documents waiting to go in the library.
  $docsPending = empty($me['admin']) || is_limited($me) ? 0 : count(array_filter(lib_read()['docs'], function ($x) { return $x['status'] === 'pending'; }));
  // Surveys this member hasn't answered, and committees with new messages.
  $surveys = [];
  if (!is_limited($me)) foreach (srv_load()['surveys'] as $s) if ($s['status'] === 'open' && !srv_answered($s, $me)) $surveys[] = ['url' => account_url('surveys?id=' . $s['id']), 'title' => $s['title'], 'deadline' => date('M j', $s['deadline'])];
  $committees = [];
  if (!is_limited($me)) foreach (com_read()['committees'] as $c) if (com_member($c, $me) && ($n = com_unread($c, $me))) $committees[] = ['url' => account_url('committees?id=' . $c['id'] . '#chat'), 'name' => $c['name'], 'n' => $n];
  // Notices stay until this member acknowledges them, whether or not they get phone notifications. After a year they drop off.
  $notices = [];
  foreach ((push_read()['log'] ?? []) as $e) {
    if (empty($e['notice']) || strtotime($e['t']) < time() - 365 * 86400 || in_array($e['id'], $me['acked'] ?? [], true)) continue;
    if (is_limited($me) && !in_array($e['cat'], LIMITED_CATS, true)) continue;
    $notices[] = ['id' => $e['id'], 'title' => $e['title'], 'body' => $e['body'], 'url' => $e['url'], 'when' => date('M j', strtotime($e['t']))];
  }
  // Special meeting: once 4 homes are willing, each of them is told who the others are.
  if (!is_limited($me)) {
    $members = db_read()['members'];
    foreach ($iss as $x) {
      if (($x['goal'] ?? '') !== 'special' || !empty($x['resolved']) || !in_array($me['id'], $x['backers'] ?? [], true) || in_array('sm' . $x['id'], $me['acked'] ?? [], true)) continue;
      $names = []; $homes = [];
      foreach ($members as $mm) if (in_array($mm['id'], $x['backers'], true) && ($mm['status'] ?? '') === 'active' && !empty($mm['unit'])) { $names[] = display_name($mm); $homes[$mm['unit']] = 1; }
      if (count($homes) >= 4) array_unshift($notices, ['id' => 'sm' . $x['id'], 'title' => count($homes) . ' homes are willing to call a special meeting: ' . $x['title'],
        'body' => 'Willing: ' . implode(', ', $names) . '. To require the meeting, ask the EACA Secretary to call it.', 'url' => portal_url('issues.html'), 'when' => 'Owner Forum']);
    }
  }
  $pushOn = false;
  foreach ((push_read()['subs'] ?? []) as $sub) if (($sub['m'] ?? '') === $me['id']) { $pushOn = true; break; }
  echo json_encode(['ballots' => $list, 'optedIn' => !empty($me['ebal']), 'ballotChosen' => isset($me['ballot_via']) || !empty($me['ebal']), 'pushOn' => $pushOn, 'agendaItems' => $agendaItems, 'recsPending' => $recsPending, 'acctPending' => $acctPending, 'docsPending' => $docsPending, 'surveys' => $surveys, 'committees' => $committees, 'notices' => $notices, 'documents' => lib_feed($me), 'acked' => array_values(array_filter($me['acked'] ?? [], function ($a) { return strpos($a, 'doc:') === 0; })), 'csrf' => csrf()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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
      'file' => account_url('ballots?id=' . $b['id']), 'source' => 'EACA ballot without a meeting',
      'summary' => $t['returned'] . ' of 19 units returned a ballot. Quorum ' . ($t['quorum'] ? 'met' : 'not met') . '. ' . implode('. ', $parts)];
  }
  echo json_encode(['documents' => array_merge($docs, lib_feed($me))], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'via') {
  check_csrf();
  $via = (string) ($_POST['via'] ?? '');
  if (!isset(VIA_LABEL[$via])) redirect(account_url('ballots'));
  if ($via !== 'paper' && empty($me['ebal']) && empty($_POST['agree'])) { flash('To get ballots by email or app notification, check the box to accept the agreement.'); redirect(account_url('ballots#ebal')); }
  db_update(function (&$db) use ($me, $via) {
    $i = find_member($db, 'id', $me['id']);
    if ($i === null) return;
    $db['members'][$i]['ballot_via'] = $via;
    if ($via === 'paper') unset($db['members'][$i]['ebal']);
    elseif (empty($db['members'][$i]['ebal'])) $db['members'][$i]['ebal'] = date('c');
  });
  flash($via === 'paper' ? 'Saved. EACA will deliver your ballots on paper.' : ($via === 'email' ? 'Saved. You’ll get each ballot by email, with a link to vote here.' : 'Saved. You’ll get a notification when a ballot opens. Tap it to vote.'));
  redirect(account_url('ballots'));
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
    if (empty($b['test']) && empty($me['ebal'])) return ['Choose email or app notification on the Ballots page to vote here. Otherwise EACA will deliver your ballot on paper.', null];
    if (empty($b['test'])) $unit = (string) ($me['unit'] ?? '');
    elseif (!$manager) return ['That ballot is not available.', null];
    if (!in_array($unit, UNITS, true)) return ['Your account isn’t linked to a unit yet. Ask the site administrator to add it.', null];
    // Official: each owner once. Test: up to two ballots per unit, to try the co-owner rule.
    if (empty($b['test']) ? my_vote($b, $me['id'], $unit) : count(unit_votes($b, $unit)) >= 2) return ['You already submitted a ballot for ' . unit_label($unit) . '. It can’t be changed.', null];
    if (empty($b['test']) && ($prior = owner_voted($b, $unit, $me['name'], norm_email($me['email'])))) return ['A ballot from you for ' . unit_label($unit) . ' was already received by ' . vote_route($prior) . '. Each owner votes once, and it can’t be changed.', null];
    $clean = [];
    foreach ($b['measures'] as $ms) {
      $c = strtolower(trim((string) ($choices[$ms['id']] ?? '')));
      if (!in_array($c, ['for', 'against'], true)) return ['Type For or Against for every item.', null];
      $clean[$ms['id']] = $c;
    }
    $receipt = strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
    $d['ballots'][$i]['votes'][] = ['unit' => $unit, 'm' => $me['id'], 'name' => $me['name'], 'em' => norm_email($me['email']), 't' => time(), 'choices' => $clean, 'receipt' => $receipt];
    $d['ballots'][$i]['log'][] = ['t' => time(), 'e' => 'Ballot received for ' . $unit];
    return ['Your ballot for ' . unit_label($unit) . ' was received. Receipt ' . $receipt . '.', [$b, $unit, $clean, $receipt]];
  });
  [$text, $mail] = $result;
  if ($mail) {
    [$b, $unit, $clean, $receipt] = $mail;
    $lines = '';
    foreach ($b['measures'] as $k => $ms) $lines .= ($k + 1) . '. ' . $ms['text'] . "\n   Your vote: " . ($clean[$ms['id']] === 'for' ? 'For' : 'Against') . "\n";
    send_mail($me['email'], (!empty($b['test']) ? '[TEST] ' : '') . 'Ballot received: ' . $b['title'],
      "Hello {$me['name']},\n\nThe ballot for " . unit_label($unit) . " was received on " . fmt_time(time()) . " Eastern.\n\n$lines\nReceipt: $receipt\n\n" . audit_head_line() . "\n\nBallots can't be changed once submitted. Keep this email for your records.");
  }
  flash($text);
  redirect(account_url('ballots' . ($id ? '?id=' . rawurlencode($id) : '')));
}

$d = bal_load();
$id = (string) ($_GET['id'] ?? '');
$test = '<p class="ballot-test" role="note"><strong>Test ballot</strong> Not an official EACA vote. Visible only to EACA Board members and administrators.</p>';

if ($id !== '') {
  $i = find_ballot($d, $id);
  if ($i === null || !$visible($d['ballots'][$i])) { page('Ballot not found', '<p>That ballot is not available.</p><p><a href="ballots">All ballots</a></p>', 404); exit; }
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
      $html .= msg('To vote here, first opt in to electronic ballots on the <a href="ballots">Ballots page</a>. Otherwise EACA will deliver your ballot on paper.', 'error');
    } elseif (empty($b['test']) && !$myUnit) {
      $html .= msg('Your account isn’t linked to a unit yet, so you can’t vote. Ask the site administrator to add it.', 'error');
    } else {
      $html .= '<form class="form-card ballot-form" method="post" action="ballots" onsubmit="return confirm(\'Submit this ballot? It can’t be changed afterward.\')">' . csrf_field()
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
  $html .= '<p><a href="ballots">All ballots</a></p></section>';
  if ($b['status'] === 'open') $html = '<p class="soft">Open until ' . h(fmt_time($b['deadline'])) . ' Eastern</p>' . $html;
  page($b['title'], $html, 200, $b['status'] === 'open' ? 'Open until ' . h(fmt_time($b['deadline'])) . ' Eastern' : 'Closed');
  exit;
}

$open = ''; $closed = '';
foreach (array_reverse($d['ballots']) as $b) {
  if (!$visible($b)) continue;
  $row = '<div class="acct-row"><div><strong><a href="ballots?id=' . h($b['id']) . '">' . h($b['title']) . '</a></strong>'
    . '<span>' . ($b['status'] === 'open' ? 'Return by ' . h(fmt_time($b['deadline'])) : 'Closed ' . h(fmt_time($b['closed']))) . '</span>'
    . (!empty($b['test']) ? '<span class="tags"><span class="tag wait">Test</span></span>' : '') . '</div></div>';
  if ($b['status'] === 'open') $open .= $row; else $closed .= $row;
}
$cur = ballot_via($me);
$chosen = isset($me['ballot_via']) || !empty($me['ebal']);
$radio = function ($v, $desc) use ($cur, $chosen) {
  return '<label class="via-opt"><input type="radio" name="via" value="' . $v . '"' . ($chosen && $cur === $v ? ' checked' : '') . ' required><span><strong>' . VIA_LABEL[$v] . '</strong><small>' . $desc . '</small></span></label>';
};
$optin = '<section class="admin-sec" id="ebal"><h2>How you get ballots</h2>'
  . ($chosen ? '<p>Your choice: <strong>' . VIA_LABEL[$cur] . '</strong>' . (!empty($me['ebal']) ? ', agreement accepted ' . h(date('M j, Y', strtotime($me['ebal']))) : '') . '.</p>' : '<p>Choose how EACA delivers your ballots. You can change this at any time.</p>')
  . '<form class="form-card ebal-form" method="post" action="ballots">' . csrf_field() . '<input type="hidden" name="action" value="via"><fieldset class="via"><legend class="sr-only">Ballot delivery</legend>'
  . $radio('paper', 'Delivered to your home. Sign and return it.')
  . $radio('email', 'An email when a ballot opens, with a link to vote here.')
  . $radio('push', 'A notification on your phone or computer. Tap it to vote here. If no device has <a href="notifications">notifications</a> turned on, you’ll get an email instead.')
  . '</fieldset>'
  . (empty($me['ebal']) ? '<div class="via-agree" id="viaAgree" hidden>' . ebal_agreement() . '<label class="check"><input type="checkbox" name="agree" value="1"> I agree</label></div>'
    . '<script>(function(){var f=document.querySelector(".ebal-form"),a=document.getElementById("viaAgree");if(!f||!a)return;var c=a.querySelector("input");function u(){var v=(f.querySelector("input[name=via]:checked")||{}).value;var need=v==="email"||v==="push";a.hidden=!need;c.required=need;}f.addEventListener("change",u);u();})();</script>' : '<details><summary>Electronic ballot agreement</summary>' . ebal_agreement() . '</details>')
  . '<button class="btn" type="submit">Save</button></form></section>';
$about = '<section class="admin-sec" id="about"><h2>Votes without a meeting</h2>'
  . '<p><span class="label law">Vermont law</span> <span class="label doc">EACA documents</span> EACA can hold a vote by ballot instead of at a meeting. Every owner entitled to vote gets a paper or electronic ballot. Each ballot lists the proposed actions, how many responses are needed, the percent needed to pass, and the deadline, which is at least 3 days after the ballot is delivered. Each unit has one vote. <span class="cite">27A V.S.A. § 3-110(d) · Bylaws § 2.12</span></p>'
  . '<p>These ballots are not for votes taken at a meeting. To vote at a meeting you can’t attend, ask for an absentee ballot at least 3 days before the meeting, or give someone your proxy. <span class="cite">27A V.S.A. § 3-110(b)(4), (c)</span></p>'
  . '<p><a class="panel-link" href="' . h(portal_url('participation.html#voting')) . '">How to vote when you can’t attend <span aria-hidden="true">→</span></a></p></section>';
$html = flash()
  . '<section class="admin-sec">' . ($open ?: '<p class="soft">No ballots are open.</p>')
  . ($manager ? '<p><a class="panel-link" href="ballot-admin">Manage ballots <span aria-hidden="true">→</span></a></p>' : '') . '</section>'
  . $optin
  . ($closed ? '<section class="admin-sec"><h2>Closed ballots</h2>' . $closed . '</section>' : '')
  . $about;
page('Ballots', $html, 200, 'Vote on EACA matters without a meeting.');
