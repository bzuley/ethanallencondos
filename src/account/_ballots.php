<?php
// Shared code for EACA ballots (votes without a meeting, 27A V.S.A. § 3-110(d) and Bylaws § 2.12).
// Not a page: .htaccess refuses requests for files starting with "_".
//
// Ballots live in ballots.json next to members.json, outside the website.
// One vote per unit, decided by most of the unit's voting owners. Owners opt in to vote electronically.
// Paper ballots are recorded by the EACA Board. A ballot can't be changed once cast (§ 3-110(d)(5)).
// Each vote records the unit, the member who cast it and the time, because ballots are
// association records owners may inspect (§ 3-118(a)(11)). Those records are shown
// only to EACA Board members and administrators.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }

date_default_timezone_set('America/New_York');

// The 19 units (EACA Declaration § 4.2). Each has an equal 5.263% allocated interest (§ 4.3),
// so each unit has one equal vote.
const UNITS = ['1002A', '1002B', '1003A', '1003B', '1003C', '1003D', '1004A', '1004B', '1110', '1111A', '1111B', '1112A', '1112B', '1113A', '1113B', '1114A', '1114B', '1115A', '1115B'];
const QUORUM_DEFAULT = 4;   // 20% of 19 votes, rounded up (Bylaws § 2.10)
const MIN_DAYS = 3;         // deadline at least 3 days after delivery (§ 3-110(d)(4)(C))

function unit_label($u) { return $u . ' Ethan Allen Avenue'; }

function is_board($m) { return !empty($m['board']); }
function can_manage_ballots($m) { return is_board($m) || !empty($m['admin']); }

function require_ballot_manager() {
  $m = require_member();
  if (!can_manage_ballots($m)) { page('Not available', '<p>Only EACA Board members can manage ballots.</p><p><a href="' . h(account_url('ballots.php')) . '">Back to ballots</a></p>', 403); exit; }
  return $m;
}

// ---- Storage ----

function bal_read() {
  $f = data_dir() . '/ballots.json';
  $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
  return is_array($d) ? $d + ['ballots' => []] : ['ballots' => []];
}

function bal_update(callable $fn) {
  $dir = data_dir();
  $lock = fopen("$dir/ballots.lock", 'c');
  flock($lock, LOCK_EX);
  $d = bal_read();
  bal_close_due($d);
  $r = $fn($d);
  $tmp = "$dir/ballots.json." . bin2hex(random_bytes(4));
  file_put_contents($tmp, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
  @chmod($tmp, 0600);
  rename($tmp, "$dir/ballots.json");
  flock($lock, LOCK_UN);
  fclose($lock);
  return $r;
}

// Closes open ballots whose deadline has passed. Returns true if any changed.
function bal_close_due(&$d) {
  $changed = false;
  foreach ($d['ballots'] as &$b) {
    if ($b['status'] === 'open' && time() >= $b['deadline']) {
      $b['status'] = 'closed';
      $b['closed'] = $b['deadline'];
      $b['log'][] = ['t' => $b['deadline'], 'e' => 'Closed at the deadline'];
      $changed = true;
    }
  }
  return $changed;
}

// Read for display, closing any ballot past its deadline first.
function bal_load() {
  $d = bal_read();
  foreach ($d['ballots'] as $b) if ($b['status'] === 'open' && time() >= $b['deadline']) return bal_update(function (&$d) { return $d; });
  return $d;
}

function find_ballot($d, $id) {
  foreach ($d['ballots'] as $i => $b) if ($b['id'] === $id) return $i;
  return null;
}

// ---- Rules ----

function basis_text($ms) {
  $rule = $ms['basis'] === 'all'
    ? 'at least ' . (int) ceil($ms['pct'] * count(UNITS) / 100) . ' of all ' . count(UNITS) . ' units must vote for it'
    : 'more of the ballots cast on it must be for it than against';
  return !empty($ms['type']) ? $ms['type'] . ', ' . $rule : ucfirst($rule);
}

// Ballots returned for a unit (one per owner who voted).
function unit_votes($b, $unit) {
  return array_values(array_filter($b['votes'], function ($v) use ($unit) { return $v['unit'] === $unit; }));
}

function my_vote($b, $memberId, $unit) {
  foreach ($b['votes'] as $v) if ($v['m'] === $memberId && $v['unit'] === $unit) return $v;
  return null;
}

// A unit's vote on one item: the answer most of its voting owners chose. An even split
// has no majority, so the unit abstains on that item (Bylaws § 2.7 · 27A V.S.A. § 3-110(b)(2)).
// Owners accept this rule when they opt in to electronic ballots.
function unit_choice($b, $unit, $msId) {
  $n = ['for' => 0, 'against' => 0];
  foreach (unit_votes($b, $unit) as $v) { $c = $v['choices'][$msId] ?? ''; if (isset($n[$c])) $n[$c]++; }
  return $n['for'] > $n['against'] ? 'for' : ($n['against'] > $n['for'] ? 'against' : 'abstain');
}

const CO_RULE = 'Each unit has one vote. If more than one owner of a unit votes, the answer chosen by most of them counts. If they are evenly split on an item, the unit’s vote on that item counts as abstaining.';

// The agreement owners accept to vote electronically. Paper ballots remain available.
// How a member gets ballots: paper (default), email, or an app notification. Email and app need the agreement.
const VIA_LABEL = ['paper' => 'Paper ballot', 'email' => 'Email', 'push' => 'App notification'];
function ballot_via($m) {
  if (empty($m['ebal'])) return 'paper';
  return ($m['ballot_via'] ?? '') === 'email' ? 'email' : 'push';
}

function ebal_agreement() {
  return '<div class="ebal-terms"><p><strong>Electronic ballot agreement</strong></p><p>I choose to receive and return EACA ballots electronically through this website. I understand that:</p><ul>'
    . '<li>This is optional. If I choose paper, EACA must deliver my ballot on paper.</li>'
    . '<li>' . h(CO_RULE) . ' I agree to this rule for my unit.</li>'
    . '<li>Once I submit a ballot, it can’t be changed or withdrawn.</li>'
    . '<li>My ballot records my name, unit, answers and the time. These are EACA records kept for at least one year. EACA Board members can see them, and owners may ask to inspect them.</li>'
    . '<li>I can switch back to paper at any time on this page. It applies to ballots sent after I switch.</li></ul></div>';
}

function units_returned($b) { return array_values(array_unique(array_map(function ($v) { return $v['unit']; }, $b['votes']))); }

// Totals and outcome for each measure, counted by unit.
function tally($b) {
  $units = units_returned($b);
  $quorum = count($units) >= $b['quorum'];
  $out = [];
  foreach ($b['measures'] as $ms) {
    $n = ['for' => 0, 'against' => 0, 'abstain' => 0];
    foreach ($units as $u) $n[unit_choice($b, $u, $ms['id'])]++;
    $passes = $ms['basis'] === 'all' ? ($n['for'] * 100 >= $ms['pct'] * count(UNITS)) : ($n['for'] > $n['against']);
    $out[$ms['id']] = $n + ['passes' => $quorum && $passes];
  }
  return ['returned' => count($units), 'quorum' => $quorum, 'measures' => $out];
}

function tally_line($r) { return 'For ' . $r['for'] . ' · Against ' . $r['against'] . ($r['abstain'] ? ' · Abstain ' . $r['abstain'] . ' (co-owners evenly split)' : ''); }

function fmt_time($t) { return date('M j, Y, g:i A', $t); }

// The statements every ballot must carry (§ 3-110(d)(3), (d)(4)).
function ballot_statements($b) {
  $h = '<ul class="ballot-facts">'
    . '<li><strong>Return by</strong> ' . h(fmt_time($b['deadline'])) . ' Eastern. Ballots received after this are not counted.</li>'
    . '<li><strong>Quorum</strong> At least ' . (int) $b['quorum'] . ' of the 19 units must return a ballot for the vote to count.</li>';
  foreach ($b['measures'] as $k => $ms) $h .= '<li><strong>To approve ' . (count($b['measures']) > 1 ? 'item ' . ($k + 1) : 'this item') . '</strong> ' . h(basis_text($ms)) . '.</li>';
  $h .= '<li><strong>Sharing information with all owners</strong> ' . h($b['info']) . '</li>'
    . '<li><strong>Co-owners</strong> ' . h(CO_RULE) . '</li><li><strong>Final</strong> Once a ballot is submitted, it can’t be changed or withdrawn.</li></ul>';
  return $h;
}

// Members who receive an official ballot electronically: active, with a unit, opted in.
function ballot_recipients($db) {
  return array_values(array_filter($db['members'], function ($m) { return $m['status'] === 'active' && !empty($m['unit']) && !empty($m['ebal']); }));
}


// ---- Email voters (owners without a portal account) ----
// Saved by the EACA Board. Each accepts the electronic ballot agreement once, from an emailed link,
// and then receives each ballot with a private voting link. Links carry random tokens stored only as hashes.

function email_voters($d, $test) {
  return array_values(array_filter($d['voters'] ?? [], function ($v) use ($test) { return !empty($v['agreed']) && !empty($v['test']) === $test; }));
}

function find_voter($d, $id) {
  foreach ($d['voters'] ?? [] as $i => $v) if ($v['id'] === $id) return $i;
  return null;
}

function token_hash($raw) { return hash('sha256', (string) $raw); }
function valid_token($raw) { return is_string($raw) && preg_match('/^[a-f0-9]{48}$/', $raw); }

// Emails the agreement link. Returns the raw token; only its hash is stored on the voter.
function send_agreement_link(&$v) {
  $raw = bin2hex(random_bytes(24));
  $v['ah'] = token_hash($raw);
  send_mail($v['email'], (!empty($v['test']) ? '[TEST] ' : '') . 'Vote on EACA ballots by email',
    "Hello {$v['name']},\n\nThe EACA Board can send you ballots by email for votes held without a meeting, for " . unit_label($v['unit']) . ".\n\n"
    . "To receive ballots by email, read and accept the agreement here:\n\n" . abs_url(account_url('vote.php?a=' . $raw)) . "\n\n"
    . "This is optional. If you don't accept, EACA will deliver your ballots on paper. You can use the same link later to withdraw.");
  return $raw;
}

// Units with no owner receiving ballots electronically (portal or email). EACA must deliver these on paper.
function paper_units($db, $d) {
  $e = array_map(function ($m) { return $m['unit']; }, ballot_recipients($db));
  foreach (email_voters($d, false) as $v) $e[] = $v['unit'];
  return array_values(array_diff(UNITS, $e));
}

// Owner names on file for a unit, to address a paper ballot.
function unit_owner_names($db, $d, $unit) {
  $n = [];
  foreach ($db['members'] as $m) if (($m['unit'] ?? '') === $unit && $m['status'] === 'active') $n[] = $m['name'];
  foreach ($d['voters'] ?? [] as $v) if ($v['unit'] === $unit && empty($v['test'])) $n[] = $v['name'];
  return array_values(array_unique($n));
}
