<?php
// EACA Board members: prepare, send and review ballots for a vote without a meeting.
// Administrators who are not EACA Board members may create test ballots only.
require __DIR__ . '/_lib.php';
require __DIR__ . '/_ballots.php';

$me = require_ballot_manager();
$board = is_board($me);

// CSV of ballot records (EACA Board and administrators only).
if (isset($_GET['csv'])) {
  $d = bal_load();
  $i = find_ballot($d, (string) $_GET['csv']);
  if ($i === null || $d['ballots'][$i]['status'] === 'draft') { http_response_code(404); exit; }
  $b = $d['ballots'][$i];
  header('Content-Type: text/csv; charset=utf-8');
  header('Content-Disposition: attachment; filename="ballot-' . $b['id'] . '.csv"');
  header('Cache-Control: no-store');
  $f = fopen('php://output', 'w');
  $head = ['Unit', 'Cast by', 'Received', 'Receipt'];
  foreach ($b['measures'] as $k => $ms) $head[] = 'Item ' . ($k + 1) . ': ' . $ms['text'];
  fputcsv($f, $head);
  foreach ($b['votes'] as $v) {
    $row = [unit_label($v['unit']), $v['name'], date('c', $v['t']), $v['receipt']];
    foreach ($b['measures'] as $ms) $row[] = ($v['choices'][$ms['id']] ?? '') === 'for' ? 'For' : 'Against';
    fputcsv($f, $row);
  }
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $action = (string) ($_POST['action'] ?? '');
  $id = (string) ($_POST['id'] ?? '');
  $back = 'ballot-admin.php';

  if ($action === 'create') {
    $title = clean($_POST['title'] ?? '', 120);
    $intro = mb_substr(trim(str_replace("\r\n", "\n", (string) ($_POST['intro'] ?? ''))), 0, 3000);
    $info = clean($_POST['info'] ?? '', 500);
    $quorum = (int) ($_POST['quorum'] ?? QUORUM_DEFAULT);
    $test = !$board || !empty($_POST['test']);
    $deadline = strtotime((string) ($_POST['deadline'] ?? ''));
    $measures = [];
    foreach ((array) ($_POST['m'] ?? []) as $row) {
      $text = clean($row['text'] ?? '', 500);
      if ($text === '') continue;
      if (count($measures) >= 10) break;
      $basis = (string) ($row['basis'] ?? 'cast');
      $pct = $basis === 'all67' ? 67 : ($basis === 'all80' ? 80 : 50);
      $measures[] = ['id' => new_id(), 'text' => $text, 'basis' => $basis === 'cast' ? 'cast' : 'all', 'pct' => $pct];
    }
    $err = '';
    if ($title === '' || !$measures) $err = 'Add a title and at least one item to vote on.';
    elseif ($info === '') $err = 'Explain how an owner can share information about the vote with all owners. The law requires it.';
    elseif ($quorum < QUORUM_DEFAULT || $quorum > count(UNITS)) $err = 'The quorum must be between ' . QUORUM_DEFAULT . ' and 19 units.';
    elseif (!$deadline) $err = 'Choose a return deadline.';
    if ($err) { flash($err); redirect($back); }
    $nid = new_id();
    bal_update(function (&$d) use ($nid, $title, $intro, $info, $quorum, $test, $deadline, $measures, $me) {
      $d['ballots'][] = ['id' => $nid, 'title' => $title, 'intro' => $intro, 'info' => $info, 'quorum' => $quorum, 'test' => $test,
        'deadline' => $deadline, 'measures' => $measures, 'status' => 'draft', 'created' => time(), 'by' => $me['name'],
        'votes' => [], 'log' => [['t' => time(), 'e' => 'Draft created by ' . $me['name']]]];
    });
    flash('Draft saved. Review it below, then send it.');
    redirect($back . '?id=' . $nid);
  }

  $result = bal_update(function (&$d) use ($action, $id, $me, $board) {
    $i = find_ballot($d, $id);
    if ($i === null) return ['That ballot no longer exists.', null];
    $b = $d['ballots'][$i];
    if (empty($b['test']) && !$board) return ['Only EACA Board members can manage official ballots.', null];
    switch ($action) {
      case 'open':
        if ($b['status'] !== 'draft') return ['That ballot was already sent.', null];
        if (empty($b['test']) && $b['deadline'] < time() + MIN_DAYS * 86400) return ['The return deadline must be at least ' . MIN_DAYS . ' days after the ballot is sent. Delete this draft and make a new one with a later deadline.', null];
        if ($b['deadline'] <= time()) return ['The deadline has already passed. Delete this draft and make a new one.', null];
        $d['ballots'][$i]['status'] = 'open';
        $d['ballots'][$i]['opened'] = time();
        $d['ballots'][$i]['log'][] = ['t' => time(), 'e' => 'Sent by ' . $me['name']];
        return ['', $d['ballots'][$i]];
      case 'delete':
        $closedYear = $b['status'] === 'closed' && time() >= ($b['closed'] ?? 0) + 365 * 86400;
        if ($b['status'] !== 'draft' && empty($b['test']) && !$closedYear) return ['Official ballot records must be kept for one year after the vote (27A V.S.A. § 3-118).', null];
        array_splice($d['ballots'], $i, 1);
        return ['Deleted “' . $b['title'] . '”.', null];
      case 'paper':
        // A paper ballot an owner returned, entered by an EACA Board member.
        if ($b['status'] !== 'open') return ['Paper ballots can be recorded only while the ballot is open.', null];
        $unit = (string) ($_POST['unit'] ?? '');
        $owner = clean($_POST['owner'] ?? '', 100);
        if (!in_array($unit, UNITS, true) || $owner === '') return ['Choose the unit and enter the owner’s name as signed on the paper ballot.', null];
        foreach (unit_votes($b, $unit) as $v) if (strcasecmp($v['name'], $owner) === 0) return ['A ballot from ' . $owner . ' for ' . unit_label($unit) . ' was already recorded.', null];
        $clean = [];
        foreach ($b['measures'] as $ms) {
          $c = strtolower(trim((string) ($_POST['c'][$ms['id']] ?? '')));
          if (!in_array($c, ['for', 'against'], true)) return ['Type For or Against for every item, as marked on the paper ballot.', null];
          $clean[$ms['id']] = $c;
        }
        $receipt = strtoupper(substr(bin2hex(random_bytes(5)), 0, 8));
        $d['ballots'][$i]['votes'][] = ['unit' => $unit, 'm' => 'paper', 'name' => $owner, 'paper' => true, 'by' => $me['name'], 't' => time(), 'choices' => $clean, 'receipt' => $receipt];
        $d['ballots'][$i]['log'][] = ['t' => time(), 'e' => 'Paper ballot for ' . $unit . ' recorded by ' . $me['name']];
        return ['Recorded the paper ballot from ' . $owner . ' for ' . unit_label($unit) . '. Receipt ' . $receipt . '.', null];
      case 'close':
        if (empty($b['test']) || $b['status'] !== 'open') return ['Official ballots stay open until the deadline stated on the ballot.', null];
        $d['ballots'][$i]['status'] = 'closed';
        $d['ballots'][$i]['closed'] = time();
        $d['ballots'][$i]['log'][] = ['t' => time(), 'e' => 'Test ballot closed early by ' . $me['name']];
        return ['Closed the test ballot.', null];
    }
    return ['Unknown action.', null];
  });
  [$text, $sent] = $result;
  if ($sent) {
    // Deliver the ballot notice. Test ballots go only to the person who sent them.
    $to = !empty($sent['test']) ? [$me] : ballot_recipients(db_read());
    $items = '';
    foreach ($sent['measures'] as $k => $ms) $items .= ($k + 1) . '. ' . $ms['text'] . "\n   To approve: " . basis_text($ms) . ".\n";
    $body = "A ballot is open for a vote without a meeting.\n\n" . $sent['title'] . "\n\n" . ($sent['intro'] !== '' ? $sent['intro'] . "\n\n" : '') . $items
      . "\nReturn by: " . fmt_time($sent['deadline']) . " Eastern\nQuorum: at least {$sent['quorum']} of the 19 units must return a ballot for the vote to count.\n"
      . "Sharing information with all owners: {$sent['info']}\n\n" . str_replace('’', "'", CO_RULE) . " Once submitted, a ballot can't be changed.\n\nVote here (sign in first): " . abs_url(account_url('ballots.php?id=' . $sent['id']));
    foreach ($to as $m) send_mail($m['email'], (!empty($sent['test']) ? '[TEST] ' : '') . 'EACA ballot: ' . $sent['title'], "Hello {$m['name']},\n\n" . $body);
    $n = count($to);
    bal_update(function (&$d) use ($sent, $n) { $i = find_ballot($d, $sent['id']); if ($i !== null) { $d['ballots'][$i]['delivered'] = $n; $d['ballots'][$i]['log'][] = ['t' => time(), 'e' => "Emailed to $n member" . ($n === 1 ? '' : 's')]; } });
    $text = 'Ballot sent. Emailed to ' . $n . ' member' . ($n === 1 ? '' : 's') . '.';
  }
  flash($text);
  redirect($back . ($action === 'delete' ? '' : '?id=' . rawurlencode($id)));
}

$d = bal_load();
$id = (string) ($_GET['id'] ?? '');
$testNote = '<p class="ballot-test" role="note"><strong>Test ballot</strong> Not an official EACA vote. Visible only to EACA Board members and administrators, and emailed only to the sender.</p>';
$btn = function ($action, $id, $label, $class = '', $confirm = '') {
  return '<form method="post" action="ballot-admin.php"' . ($confirm ? ' onsubmit="return confirm(\'' . h($confirm) . '\')"' : '') . '>' . csrf_field()
    . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="id" value="' . h($id) . '">'
    . '<button type="submit" class="mini ' . $class . '">' . $label . '</button></form>';
};

if ($id !== '') {
  $i = find_ballot($d, $id);
  if ($i === null) { page('Ballot not found', '<p>That ballot no longer exists.</p><p><a href="ballot-admin.php">Manage ballots</a></p>', 404); exit; }
  $b = $d['ballots'][$i];
  $official = empty($b['test']);
  $html = flash() . (!$official ? $testNote : '') . '<section class="admin-sec ballot">';
  if ($b['intro'] !== '') $html .= '<p class="ballot-intro">' . nl2br(h($b['intro'])) . '</p>';
  $html .= '<ol class="ballot-items">';
  foreach ($b['measures'] as $ms) $html .= '<li>' . h($ms['text']) . '</li>';
  $html .= '</ol>' . ballot_statements($b);
  $acts = '';
  if ($b['status'] === 'draft') {
    $n = $official ? count(ballot_recipients(db_read())) : 1;
    $html .= '<p>Sending emails this ballot to <strong>' . $n . ' member' . ($n === 1 ? '' : 's') . '</strong>' . ($official ? ' who opted in to electronic ballots' : ' (you)') . '.</p>';
    if ($official) { $pu = paper_units(db_read()); $html .= $pu ? '<p><strong>Paper ballots needed</strong> No owner of these units has opted in, so EACA must deliver their ballots on paper: ' . h(implode(', ', $pu)) . '.</p>' : '<p>Every unit has an owner who opted in.</p>'; }
    $acts .= $btn('open', $b['id'], 'Send ballot', 'primary', 'Send this ballot now? It can’t be edited afterward.') . $btn('delete', $b['id'], 'Delete draft', 'danger', 'Delete this draft?');
  } elseif ($b['status'] === 'open') {
    $html .= '<p><strong>' . count(units_returned($b)) . ' of 19</strong> units have returned a ballot. Results are hidden until the ballot closes.</p>';
    $popts = '';
    foreach (UNITS as $u) $popts .= '<option value="' . $u . '">' . h(unit_label($u)) . '</option>';
    $pitems = '';
    foreach ($b['measures'] as $k => $ms) $pitems .= '<label for="p' . $k . '">' . ($k + 1) . '. ' . h($ms['text']) . ' (type For or Against)</label><input id="p' . $k . '" name="c[' . h($ms['id']) . ']" required autocomplete="off" pattern="\\s*([Ff][Oo][Rr]|[Aa][Gg][Aa][Ii][Nn][Ss][Tt])\\s*" title="Type For or Against">';
    $html .= '<details class="paper-ballot"><summary>Record a paper ballot</summary><form class="form-card" method="post" action="ballot-admin.php" onsubmit="return confirm(\'Record this paper ballot? It can’t be changed afterward.\')">' . csrf_field()
      . '<input type="hidden" name="action" value="paper"><input type="hidden" name="id" value="' . h($b['id']) . '">'
      . '<label for="punit">Unit</label><select id="punit" name="unit" required>' . $popts . '</select>'
      . '<label for="powner">Owner’s name, as signed</label><input id="powner" name="owner" required maxlength="100">'
      . $pitems . '<button class="btn" type="submit">Record paper ballot</button></form><p class="soft">Keep the signed paper ballot with EACA records for at least one year.</p></details>';
    if (!$official) $acts .= $btn('close', $b['id'], 'Close test ballot now', '', 'Close this test ballot now?') . $btn('delete', $b['id'], 'Delete', 'danger', 'Delete this test ballot?');
  } else {
    $t = tally($b);
    $html .= '<h2>Results</h2><p>' . $t['returned'] . ' of 19 units returned a ballot. Quorum of ' . (int) $b['quorum'] . ' ' . ($t['quorum'] ? 'was met.' : 'was not met, so no item passed.') . '</p>';
    foreach ($b['measures'] as $k => $ms) {
      $r = $t['measures'][$ms['id']];
      $html .= '<div class="acct-row"><div><strong>' . ($k + 1) . '. ' . h($ms['text']) . '</strong><span>' . h(tally_line($r)) . '</span><span>' . h(basis_text($ms)) . '.</span></div><div><span class="tag' . ($r['passes'] ? '' : ' wait') . '">' . ($r['passes'] ? 'Approved' : 'Not approved') . '</span></div></div>';
    }
    $keep = ($b['closed'] ?? time()) + 365 * 86400;
    if (!$official || time() >= $keep) $acts .= $btn('delete', $b['id'], 'Delete', 'danger', 'Delete this ballot and its records?');
    elseif ($official) $html .= '<p class="soft">Keep these records until at least ' . h(date('M j, Y', $keep)) . ' (27A V.S.A. § 3-118).</p>';
  }
  if ($b['status'] !== 'draft') {
    $rows = '';
    foreach ($b['votes'] as $v) {
      $c = [];
      foreach ($b['measures'] as $k => $ms) $c[] = ($k + 1) . ': ' . (($v['choices'][$ms['id']] ?? '') === 'for' ? 'For' : 'Against');
      $rows .= '<tr><td>' . h($v['unit']) . '</td><td>' . h($v['name']) . (!empty($v['paper']) ? '<br><span class="cite">Paper, recorded by ' . h($v['by']) . '</span>' : '') . '</td><td>' . h(fmt_time($v['t'])) . '</td><td>' . ($b['status'] === 'closed' ? h(implode(' · ', $c)) : '<em>Hidden until closed</em>') . '</td><td>' . h($v['receipt']) . '</td></tr>';
    }
    $html .= '<h2>Ballot records</h2><p class="soft">Visible only to EACA Board members and administrators. Owners may ask to inspect these records.</p>'
      . ($rows ? '<div class="scroll"><table><thead><tr><th>Unit</th><th>Cast by</th><th>Received</th><th>Votes</th><th>Receipt</th></tr></thead><tbody>' . $rows . '</tbody></table></div>' : '<p class="soft">No ballots returned yet.</p>')
      . ($b['status'] === 'closed' && $rows ? '<p><a class="panel-link" href="ballot-admin.php?csv=' . h($b['id']) . '">Download records (CSV) <span aria-hidden="true">→</span></a></p>' : '');
  }
  $log = '';
  foreach ($b['log'] as $e) $log .= '<li>' . h(fmt_time($e['t'])) . ' · ' . h($e['e']) . '</li>';
  $html .= ($acts ? '<div class="acct-actions">' . $acts . '</div>' : '') . '<h2>History</h2><ul class="ballot-log">' . $log . '</ul><p><a href="ballot-admin.php">All ballots</a></p></section>';
  page($b['title'], $html, 200, ucfirst($b['status']) . ($official ? '' : ' · Test'));
  exit;
}

$list = '';
foreach (array_reverse($d['ballots']) as $b) {
  $state = $b['status'] === 'draft' ? 'Draft' : ($b['status'] === 'open' ? 'Open until ' . fmt_time($b['deadline']) . ' · ' . count(units_returned($b)) . ' of 19 returned' : 'Closed ' . fmt_time($b['closed']));
  $list .= '<div class="acct-row"><div><strong><a href="ballot-admin.php?id=' . h($b['id']) . '">' . h($b['title']) . '</a></strong><span>' . h($state) . '</span>'
    . (!empty($b['test']) ? '<span class="tags"><span class="tag wait">Test</span></span>' : '') . '</div></div>';
}

$min = date('Y-m-d\TH:i', time() + MIN_DAYS * 86400 + 3600);
$basis = '<option value="cast">More than half of ballots cast</option><option value="all67">67% of all units (EACA Declaration amendment)</option><option value="all80">80% of all units (Bylaws amendment)</option>';
$measureRow = function ($k) use ($basis) {
  return '<fieldset class="measure"><legend>Item ' . ($k + 1) . '</legend>'
    . '<textarea name="m[' . $k . '][text]" rows="2" maxlength="500" required placeholder="e.g., Approve repainting all exterior doors in 2027."></textarea>'
    . '<label for="b' . $k . '">Needed to approve</label><select id="b' . $k . '" name="m[' . $k . '][basis]">' . $basis . '</select>'
    . ($k ? '<button type="button" class="mini remove-item">Remove item</button>' : '') . '</fieldset>';
};
// One item to start. "Add an item" copies the template, up to 10 items.
$measureRows = '<div id="items">' . $measureRow(0) . '</div>'
  . '<template id="itemTpl">' . $measureRow(99) . '</template>'
  . '<button type="button" class="mini add-item" id="addItem">+ Add an item</button>'
  . '<script>(function(){var box=document.getElementById("items"),tpl=document.getElementById("itemTpl").innerHTML,add=document.getElementById("addItem");'
  . 'function renum(){var f=box.querySelectorAll("fieldset");f.forEach(function(x,k){x.querySelector("legend").textContent="Item "+(k+1);x.querySelector("textarea").name="m["+k+"][text]";var s=x.querySelector("select");s.name="m["+k+"][basis]";s.id="b"+k;x.querySelector("label").htmlFor="b"+k;});add.hidden=f.length>=10;}'
  . 'add.addEventListener("click",function(){box.insertAdjacentHTML("beforeend",tpl);renum();box.lastElementChild.querySelector("textarea").focus();});'
  . 'box.addEventListener("click",function(e){if(e.target.classList.contains("remove-item")){e.target.closest("fieldset").remove();renum();}});})();</script>';

$html = flash()
  . (!$board ? $testNote : '')
  . '<section class="admin-sec"><h2>Ballots</h2>' . ($list ?: '<p class="soft">No ballots yet.</p>') . '</section>'
  . '<section class="admin-sec"><h2>New ballot</h2>
<form class="form-card ballot-new" method="post" action="ballot-admin.php">' . csrf_field() . '
  <input type="hidden" name="action" value="create">
  <label for="title">Title</label><input id="title" name="title" required maxlength="120" placeholder="e.g., Exterior door repainting">
  <label for="intro">Explanation (optional)</label><textarea id="intro" name="intro" rows="4" maxlength="3000"></textarea>
  ' . $measureRows . '
  <label for="deadline">Return deadline (Eastern)</label><input id="deadline" name="deadline" type="datetime-local" required' . ($board ? ' min="' . $min . '"' : '') . '>
  <label for="quorum">Quorum (units that must return a ballot)</label><input id="quorum" name="quorum" type="number" min="' . QUORUM_DEFAULT . '" max="19" value="' . QUORUM_DEFAULT . '" required>
  <label for="info">How an owner can share information about the vote with all owners</label><textarea id="info" name="info" rows="2" maxlength="500" required placeholder="e.g., Email a statement to the property manager by March 1. It will be sent to all owners within 2 days."></textarea>
  ' . ($board ? '<label class="check"><input type="checkbox" name="test" value="1"> Test ballot (not official, emailed only to you)</label>' : '') . '
  <button class="btn" type="submit">Save draft</button>
</form></section>
<p class="soft">Rules built in: owners opt in to electronic ballots, one vote per unit (most of the unit’s voting owners decide, an even split abstains), paper ballots recorded by the EACA Board, typed answers, the signed-in owner recorded on each ballot, no changes after submitting, a deadline at least 3 days after sending, a quorum of at least 4 of 19 units (Bylaws § 2.10), and records kept for one year (27A V.S.A. §§ 3-110(d), 3-118 · Bylaws § 2.12). Budgets and special assessments are considered at a meeting of the owners (27A V.S.A. § 3-123), so don’t use a ballot for those without advice.</p>';

page('Manage ballots', $html, 200, $board ? 'Prepare and send a vote without a meeting.' : 'Test the ballot tool. Only EACA Board members can send official ballots.');
