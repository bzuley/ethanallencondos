<?php
// Surveys: the EACA Board writes and sends them, and each owner answers once.
// Results show totals and written answers, never who gave them.
require __DIR__ . '/_lib.php';
require_once __DIR__ . '/_push.php';
require __DIR__ . '/_groups.php';

$me = require_member();
$board = is_board_member($me);
$id = (string) ($_GET['id'] ?? $_POST['id'] ?? '');
const QMAX = 8;
const CMAX = 8;
// New questions are Yes or No, or multiple choice ("one"). Either can have a comment box ('comment'), kept as the question's
// id plus "_c". Older surveys may use the other types.
const QTYPES = ['yn' => 'Yes or No', 'one' => 'Multiple choice', 'many' => 'Choose any', 'text' => 'Written answer'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $action = (string) ($_POST['action'] ?? '');

  if ($action === 'answer') {
    $res = srv_update(function (&$d) use ($id, $me) {
      srv_close_due($d);
      $i = find_survey($d, $id);
      if ($i === null || $d['surveys'][$i]['status'] !== 'open') return 'This survey is closed.';
      $s = $d['surveys'][$i];
      if (srv_answered($s, $me)) return 'You already answered this survey.';
      $ans = [];
      foreach ($s['questions'] as $q) {
        $v = $_POST['q'][$q['id']] ?? null;
        if ($q['type'] === 'text') { $v = trim(mb_substr((string) $v, 0, 2000)); if ($v !== '') $ans[$q['id']] = $v; }
        elseif ($q['type'] !== 'many') { if (is_string($v) && in_array($v, $q['options'], true)) $ans[$q['id']] = $v; }
        else { $v = array_values(array_intersect($q['options'], (array) $v)); if ($v) $ans[$q['id']] = $v; }
        $c = empty($q['comment']) ? '' : ($_POST['c'][$q['id']] ?? '');
        $c = is_string($c) ? trim(mb_substr($c, 0, 2000)) : '';
        if ($c !== '') $ans[$q['id'] . '_c'] = $c;
      }
      if (!$ans) return 'Answer at least one question.';
      // Answers go in at a random place, apart from the list of who answered.
      array_splice($d['surveys'][$i]['answers'], random_int(0, count($s['answers'])), 0, [$ans]);
      $d['surveys'][$i]['responded'][] = srv_who($me, $id);
      shuffle($d['surveys'][$i]['responded']);
      return 'Thank you. Your answers were received.';
    });
    flash($res);
    redirect(account_url('surveys?id=' . rawurlencode($id)));
  }

  if (!$board) { flash('Only EACA Board members can manage surveys.'); redirect(account_url('surveys')); }

  if ($action === 'create') {
    $title = clean($_POST['title'] ?? '', 120);
    $intro = trim(mb_substr((string) ($_POST['intro'] ?? ''), 0, 2000));
    $deadline = strtotime((string) ($_POST['deadline'] ?? '') . ' 23:59:59');
    $qs = [];
    for ($k = 0; $k < QMAX; $k++) {
      $text = clean($_POST['qt'][$k] ?? '', 300);
      if ($text === '') continue;
      $type = ($_POST['qk'][$k] ?? '') === 'one' ? 'one' : 'yn';
      $opts = ['Yes', 'No'];
      if ($type === 'one') {
        $opts = array_slice(array_values(array_unique(array_filter(array_map(function ($o) { return is_string($o) ? clean($o, 120) : ''; }, (array) ($_POST['qo'][$k] ?? [])), 'strlen'))), 0, CMAX);
        if (count($opts) < 2) { flash('Question ' . ($k + 1) . ' needs at least two different choices.'); redirect(account_url('surveys?new=1#new')); }
      }
      $qs[] = ['id' => new_id(), 'text' => $text, 'type' => $type, 'options' => $opts, 'comment' => !empty($_POST['qc'][$k])];
    }
    if ($title === '' || !$qs) { flash('Add a title and at least one question.'); redirect(account_url('surveys?new=1#new')); }
    if (!$deadline || $deadline <= time()) { flash('Choose a closing date in the future.'); redirect(account_url('surveys?new=1#new')); }
    $sid = srv_update(function (&$d) use ($title, $intro, $deadline, $qs, $me) {
      $sid = new_id();
      $d['surveys'][] = ['id' => $sid, 'title' => $title, 'intro' => $intro, 'deadline' => $deadline, 'questions' => $qs, 'status' => 'draft', 'created' => time(), 'by' => $me['name'], 'answers' => [], 'responded' => []];
      return $sid;
    });
    flash('Draft saved. Check it, then send it.');
    redirect(account_url('surveys?id=' . $sid));
  }

  $i = find_survey(srv_read(), $id);
  if ($i === null) { flash('That survey no longer exists.'); redirect(account_url('surveys')); }

  if ($action === 'send') {
    $s = srv_update(function (&$d) use ($i) { if ($d['surveys'][$i]['status'] !== 'draft') return null; $d['surveys'][$i]['status'] = 'open'; $d['surveys'][$i]['opened'] = time(); return $d['surveys'][$i]; });
    if ($s) {
      $url = account_url('surveys?id=' . $s['id']);
      try { push_send('surveys', 'Survey: ' . mb_substr($s['title'], 0, 50), 'Answer by ' . date('M j', $s['deadline']) . '. Tap to answer.', $url); } catch (Throwable $e) {}
      $n = 0;
      if (!empty($_POST['email'])) foreach (db_read()['members'] as $m) if ($m['status'] === 'active' && empty($m['limited'])) {
        send_mail($m['email'], 'EACA survey: ' . $s['title'], "Hello {$m['name']},\n\nThe EACA Board sent a survey.\n\n{$s['title']}\n" . ($s['intro'] !== '' ? "\n{$s['intro']}\n" : '') . "\nPlease answer by " . date('F j, Y', $s['deadline']) . ". Answers are counted without names.\n\nAnswer here (sign in first): " . abs_url($url));
        $n++;
      }
      flash('Survey sent' . ($n ? ", and emailed to $n owners" : '') . '. It also appears on every owner’s dashboard.');
    }
    redirect(account_url('surveys?id=' . rawurlencode($id)));
  }
  if ($action === 'close') {
    srv_update(function (&$d) use ($i) { if ($d['surveys'][$i]['status'] === 'open') { $d['surveys'][$i]['status'] = 'closed'; $d['surveys'][$i]['closed'] = time(); } });
    flash('Survey closed.');
    redirect(account_url('surveys?id=' . rawurlencode($id)));
  }
  if ($action === 'delete') {
    srv_update(function (&$d) use ($i) { array_splice($d['surveys'], $i, 1); });
    flash('Survey deleted.');
    redirect(account_url('surveys'));
  }
  redirect(account_url('surveys'));
}

$d = srv_load();
$i = $id !== '' ? find_survey($d, $id) : null;
$state = function ($s) { return $s['status'] === 'draft' ? 'Draft' : ($s['status'] === 'open' ? 'Open until ' . date('M j, Y', $s['deadline']) : 'Closed ' . date('M j, Y', $s['closed'] ?? $s['deadline'])); };

if ($i !== null && srv_shows($d['surveys'][$i], $me)) {
  $s = $d['surveys'][$i];
  $html = flash() . '<section class="admin-sec"><p class="soft">' . h($state($s)) . '</p>' . ($s['intro'] !== '' ? '<p>' . nl2br(h($s['intro'])) . '</p>' : '') . '</section>';
  $answered = srv_answered($s, $me);
  if ($s['status'] === 'open' && !$answered) {
    $form = '';
    foreach ($s['questions'] as $k => $q) {
      $form .= '<fieldset class="survey-q"><legend>' . ($k + 1) . '. ' . h($q['text']) . '</legend>';
      if ($q['type'] === 'text') $form .= '<textarea name="q[' . h($q['id']) . ']" rows="3" maxlength="2000" aria-label="Your answer"></textarea>';
      else foreach ($q['options'] as $o) $form .= '<label class="check"><input type="' . ($q['type'] === 'many' ? 'checkbox' : 'radio') . '" name="q[' . h($q['id']) . ']' . ($q['type'] === 'many' ? '[]' : '') . '" value="' . h($o) . '"> ' . h($o) . '</label>';
      if (!empty($q['comment'])) $form .= '<label for="c' . h($q['id']) . '">Comment <span class="opt">(optional)</span></label><textarea id="c' . h($q['id']) . '" name="c[' . h($q['id']) . ']" rows="3" maxlength="2000"></textarea>';
      $form .= '</fieldset>';
    }
    $html .= '<section class="admin-sec"><form class="form-card" method="post" action="surveys">' . csrf_field() . '<input type="hidden" name="id" value="' . h($s['id']) . '"><input type="hidden" name="action" value="answer">' . $form
      . '<p class="hint">Your answers are counted without your name. You can answer once, and you can skip any question.</p><button class="btn" type="submit">Send answers</button></form></section>';
  } elseif ($s['status'] !== 'draft') {
    $html .= msg($answered ? 'You answered this survey.' : 'This survey is closed.');
  }
  if ($board) {
    $res = '';
    foreach ($s['questions'] as $k => $q) {
      $res .= '<div class="survey-res"><h3>' . ($k + 1) . '. ' . h($q['text']) . (in_array($q['type'], ['yn', 'one'], true) ? '' : ' <span class="soft">(' . h(QTYPES[$q['type']]) . ')</span>') . '</h3>';
      if ($q['type'] === 'text') {
        $t = array_values(array_filter(array_map(function ($a) use ($q) { return $a[$q['id']] ?? null; }, $s['answers'])));
        $res .= $t ? '<ul class="survey-text">' . implode('', array_map(function ($x) { return '<li>' . nl2br(h($x)) . '</li>'; }, $t)) . '</ul>' : '<p class="soft">No written answers.</p>';
      } else {
        $count = array_fill_keys($q['options'], 0);
        foreach ($s['answers'] as $a) foreach ((array) ($a[$q['id']] ?? []) as $v) if (isset($count[$v])) $count[$v]++;
        $max = max(1, count($s['answers']));
        foreach ($count as $o => $n) $res .= '<div class="survey-bar"><span>' . h($o) . '</span><span class="bar"><i style="width:' . round($n * 100 / $max) . '%"></i></span><strong>' . $n . '</strong></div>';
        $c = array_values(array_filter(array_map(function ($a) use ($q) { return $a[$q['id'] . '_c'] ?? null; }, $s['answers'])));
        if ($c) $res .= '<p class="soft">Comments</p><ul class="survey-text">' . implode('', array_map(function ($x) { return '<li>' . nl2br(h($x)) . '</li>'; }, $c)) . '</ul>';
      }
      $res .= '</div>';
    }
    $html .= '<section class="admin-sec" id="results"><h2>Results</h2><p>' . count($s['responded']) . ' owner' . (count($s['responded']) === 1 ? '' : 's') . ' answered. Visible to EACA Board members only. Answers have no names.</p>' . $res . '</section>';
    $btn = function ($act, $label, $confirm = '', $extra = '') use ($s) { return '<form method="post" action="surveys"' . ($confirm ? ' onsubmit="return confirm(\'' . h($confirm) . '\')"' : '') . '>' . csrf_field() . '<input type="hidden" name="id" value="' . h($s['id']) . '"><input type="hidden" name="action" value="' . $act . '">' . $extra . '<button class="btn' . ($act === 'send' ? '' : ' btn-ghost') . '" type="submit">' . $label . '</button></form>'; };
    $acts = '';
    if ($s['status'] === 'draft') $acts .= $btn('send', 'Send survey', 'Send this survey to all owners now?', '<label class="check"><input type="checkbox" name="email" value="1" checked> Also email every owner</label>');
    if ($s['status'] === 'open') $acts .= $btn('close', 'Close survey now', 'Close this survey now? No more answers will be taken.');
    $acts .= $btn('delete', 'Delete survey', 'Delete this survey and its answers?');
    $html .= '<section class="admin-sec"><h2>Manage</h2><div class="acct-actions">' . $acts . '</div>' . ($s['status'] === 'draft' ? '<p class="hint">Sending notifies owners who turned on survey notifications, and adds the survey to every owner’s dashboard.</p>' : '') . '</section>';
  }
  $html .= '<p><a href="surveys">All surveys</a></p>';
  page($s['title'], $html, 200, 'Survey');
  exit;
}

$rows = '';
foreach (array_reverse($d['surveys']) as $s) {
  if (!srv_shows($s, $me)) continue;
  $tag = $s['status'] === 'open' ? (srv_answered($s, $me) ? '<span class="tag">Answered</span>' : '<span class="tag wait">Answer</span>') : '';
  $rows .= '<div class="acct-row"><div><strong><a href="surveys?id=' . h($s['id']) . '">' . h($s['title']) . '</a></strong><span class="when">' . h($state($s)) . '</span></div>' . $tag . '</div>';
}
$html = flash() . '<section class="admin-sec">' . ($rows ?: '<p class="soft">No surveys yet.</p>');
if ($board) {
  $question = function ($k) {
    $choice = function ($n) { return '<input name="qo[]" maxlength="120" aria-label="Choice ' . $n . '" placeholder="Choice ' . $n . '" data-choice' . ($n < 3 ? ' required' : '') . ' disabled>'; };
    return '<fieldset class="measure"><legend>Question ' . ($k + 1) . '</legend>'
      . '<input name="qt[]" maxlength="300" required aria-label="Question" data-text>'
      . '<label>Answer type<select name="qk[]" data-kind><option value="yn">Yes or No</option><option value="one">Multiple choice</option></select></label>'
      . '<div class="choices" hidden>' . $choice(1) . $choice(2) . '<button type="button" class="mini add-item" data-addchoice>+ Add a choice</button></div>'
      . '<label class="check"><input type="checkbox" name="qc[]" value="1" data-comment> Add a comment box</label>'
      . ($k ? '<button type="button" class="mini remove-item">Remove question</button>' : '') . '</fieldset>';
  };
  // One question to start. "Add a question" copies the template, up to QMAX, as on Manage ballots.
  $qs = '<div id="items">' . $question(0) . '</div><template id="itemTpl">' . $question(99) . '</template>'
    . '<button type="button" class="mini add-item" id="addItem">+ Add a question</button><p class="hint" id="itemMax">Up to ' . QMAX . ' questions.</p>'
    . '<script>(function(){var max=' . QMAX . ',cmax=' . CMAX . ',' . <<<'JS'
box=document.getElementById("items"),tpl=document.getElementById("itemTpl").innerHTML,add=document.getElementById("addItem"),note=document.getElementById("itemMax");
function choices(x){return [].slice.call(x.querySelectorAll("[data-choice]"));}
// Numbers the questions, and shows the choices only for multiple choice.
function renum(){
  var f=box.querySelectorAll("fieldset");
  f.forEach(function(x,k){
    x.querySelector("legend").textContent="Question "+(k+1);
    x.querySelector("[data-text]").name="qt["+k+"]";
    x.querySelector("[data-kind]").name="qk["+k+"]";
    x.querySelector("[data-comment]").name="qc["+k+"]";
    var many=x.querySelector("[data-kind]").value==="one",c=choices(x);
    x.querySelector(".choices").hidden=!many;
    c.forEach(function(i){i.name="qo["+k+"][]";i.disabled=!many;});
    x.querySelector("[data-addchoice]").hidden=c.length>=cmax;
  });
  add.hidden=f.length>=max;
  note.textContent=f.length>=max?"That’s the limit of "+max+" questions.":"Up to "+max+" questions.";
}
add.addEventListener("click",function(){box.insertAdjacentHTML("beforeend",tpl);renum();box.lastElementChild.querySelector("[data-text]").focus();});
box.addEventListener("change",function(e){if(e.target.matches("[data-kind]")){renum();if(e.target.value==="one")choices(e.target.closest("fieldset"))[0].focus();}});
// Two choices that read the same are caught here, before anything typed could be lost.
box.addEventListener("input",function(e){
  if(!e.target.matches("[data-choice]"))return;
  var seen={};
  choices(e.target.closest("fieldset")).forEach(function(i){var v=i.value.trim();i.setCustomValidity(i.required&&!v?"Type a choice.":v&&seen["_"+v]?"This choice is already listed.":"");seen["_"+v]=1;});
});
box.addEventListener("click",function(e){
  var x=e.target.closest("fieldset");
  if(e.target.matches(".remove-item")){x.remove();renum();if(!add.hidden)add.focus();}
  if(e.target.matches("[data-addchoice]")){
    var c=choices(x),i=c[c.length-1].cloneNode();
    i.value="";i.required=false;i.setCustomValidity("");i.placeholder="Choice "+(c.length+1);i.setAttribute("aria-label",i.placeholder);
    e.target.before(i);renum();i.focus();
  }
});
renum();
JS
    . '})();</script>';
  $html .= add_form('New survey', !$rows, '<form class="form-card" method="post" action="surveys">' . csrf_field() . '<input type="hidden" name="action" value="create">
<label for="stitle">Title</label><input id="stitle" name="title" maxlength="120" required>
<label for="sintro">Introduction <span class="opt">(optional)</span></label><textarea id="sintro" name="intro" rows="3" maxlength="2000"></textarea>
<label for="sdead">Closes at the end of</label><input id="sdead" name="deadline" type="date" required min="' . date('Y-m-d', time() + 86400) . '">' . $qs . '
<p class="hint">This saves a draft. You can check it before sending. Owners’ answers are counted without names.</p><button class="btn" type="submit">Save draft</button></form>');
}
$html .= '</section>';
page('Surveys', $html, 200, $board ? 'Write and send surveys to owners. Results show totals, not names.' : 'Surveys from the EACA Board. Answers are counted without names.');
