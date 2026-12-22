<?php
// Member page: report a mistake on the site. The administrator gets an email.
// Each member sees their own reports. The administrator sees all of them.
require __DIR__ . '/_lib.php';

$me = require_member();
$isAdmin = !empty($me['admin']);
const SHOT_MAX = 6 * 1024 * 1024;
const SHOT_TYPES = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'];

function shot_dir() {
  $d = data_dir() . '/corrections';
  if (!is_dir($d)) @mkdir($d, 0700, true);
  return $d;
}

// Screenshot: only the person who sent it and the administrator can see it.
if (isset($_GET['img'])) {
  $id = (string) $_GET['img'];
  foreach (db_read()['corrections'] ?? [] as $c) {
    if ($c['id'] === $id && !empty($c['image']) && ($isAdmin || $c['m'] === $me['id'])) {
      $f = shot_dir() . '/' . basename($c['image']);
      if (!is_file($f)) break;
      $ext = pathinfo($f, PATHINFO_EXTENSION);
      header('Content-Type: ' . ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'][$ext]);
      header('X-Content-Type-Options: nosniff');
      header('Cache-Control: private, no-store');
      header('Content-Disposition: inline; filename="screenshot.' . $ext . '"');
      readfile($f);
      exit;
    }
  }
  http_response_code(404);
  exit;
}

// The form lives on the Contacts page. It asks for its security token here.
$inline = ($_POST['from'] ?? '') === 'contact';
function reply_json($a) { header('Content-Type: application/json'); header('Cache-Control: private, no-store'); echo json_encode($a); exit; }
if (isset($_GET['token'])) reply_json(['csrf' => csrf()]);
// Members report from the Contacts page. This page stays for the administrator's list,
// and for restricted accounts, which can't open Contacts.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !$isAdmin && !is_limited($me)) {
  $q = clean($_GET['page'] ?? '', 300);
  redirect('../portal/contact.html' . ($q !== '' ? '?page=' . urlencode($q) : '') . '#correct');
}

// Prefill the page from the link the member followed, if it was a page on this site.
$ref = parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''));
$fromPage = (($ref['host'] ?? '') . (isset($ref['port']) ? ':' . $ref['port'] : '') === ($_SERVER['HTTP_HOST'] ?? '') && !preg_match('#/account/#', $ref['path'] ?? '/account/')) ? $ref['path'] : '';
$v = ['page' => clean($_GET['page'] ?? $fromPage, 300), 'text' => ''];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  // A file larger than the server allows empties the whole form.
  if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $error = 'That screenshot is too large. Try a smaller one, or send the report without it.';
  } else {
    check_csrf();
    $action = (string) ($_POST['action'] ?? 'send');

    if ($isAdmin && $action === 'delete') {
      $id = (string) ($_POST['id'] ?? '');
      db_update(function (&$db) use ($id) {
        foreach ($db['corrections'] ?? [] as $i => $c) if ($c['id'] === $id) {
          if (!empty($c['image'])) @unlink(shot_dir() . '/' . basename($c['image']));
          array_splice($db['corrections'], $i, 1);
          break;
        }
      });
      flash('Deleted the report.');
      redirect(account_url('corrections#all'));
    }

    if ($isAdmin && in_array($action, ['fixed', 'open'], true)) {
      $id = (string) ($_POST['id'] ?? '');
      $note = clean($_POST['note'] ?? '', 500);
      db_update(function (&$db) use ($id, $action, $note) {
        foreach ($db['corrections'] ?? [] as $i => $c) if ($c['id'] === $id) {
          $db['corrections'][$i]['status'] = $action;
          $db['corrections'][$i]['reply'] = $note;
          $db['corrections'][$i]['updated'] = date('c');
        }
      });
      flash($action === 'fixed' ? 'Marked as fixed.' : 'Reopened.');
      redirect(account_url('corrections#all'));
    }

    $v = ['page' => clean($_POST['page'] ?? '', 300), 'text' => trim(mb_substr((string) ($_POST['text'] ?? ''), 0, 3000))];
    $file = $_FILES['shot'] ?? null;
    $hasFile = $file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    $type = null;
    if ($v['text'] === '') {
      $error = 'Please describe what needs correcting.';
    } elseif ($hasFile && in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
      $error = 'That screenshot is too large. Try a smaller one, or send the report without it.';
    } elseif ($hasFile && ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > SHOT_MAX || !is_uploaded_file($file['tmp_name']))) {
      $error = 'The screenshot didn’t upload. Please try again.';
    } elseif ($hasFile && (!($info = @getimagesize($file['tmp_name'])) || !isset(SHOT_TYPES[$info[2]]))) {
      $error = 'The screenshot must be a PNG, JPEG or WebP image.';
    } elseif (throttled('correction:' . $me['id'], 10, 86400)) {
      $error = 'You’ve sent 10 reports today. Please try again tomorrow.';
    } else {
      $id = new_id();
      $image = '';
      if ($hasFile) {
        $image = $id . '.' . SHOT_TYPES[$info[2]];
        if (!move_uploaded_file($file['tmp_name'], shot_dir() . '/' . $image)) $image = '';
        else @chmod(shot_dir() . '/' . $image, 0600);
      }
      $entry = ['id' => $id, 'm' => $me['id'], 'name' => $me['name'], 'email' => $me['email'], 'page' => $v['page'], 'text' => $v['text'], 'image' => $image, 'time' => date('c'), 'status' => 'open'];
      db_update(function (&$db) use ($entry, $me) {
        throttle_add($db, 'correction:' . $me['id'], 86400);
        $db['corrections'][] = $entry;
      });
      mail_admins('Website correction from ' . $me['name'],
        "{$me['name']} ({$me['email']}) sent a correction.\n\nPage: " . ($v['page'] ?: '(not given)') . "\n\n{$v['text']}\n\n"
        . ($image ? "Screenshot: " . abs_url(account_url('corrections?img=' . $id)) . "\n\n" : '')
        . "All reports:\n" . abs_url(account_url('corrections#all')));
      if ($inline) reply_json(['ok' => true]);
      flash('Thank you. Your report was sent to the site administrator.');
      redirect(account_url('corrections#mine'));
    }
  }
}

if ($inline && $error) reply_json(['error' => $error]);

function when($iso) { return date('M j, Y', strtotime($iso)); }

function row($c, $isAdmin) {
  $fixed = ($c['status'] ?? 'open') === 'fixed';
  $out = '<div class="acct-row corr-row"><div>'
    . ($isAdmin ? '<strong>' . h($c['name']) . '</strong><span>' . h($c['email']) . '</span>' : '')
    . '<span class="when">' . h(when($c['time'])) . ($c['page'] ? ' · ' . h($c['page']) : '') . '</span>'
    . '<p class="corr-text">' . nl2br(h($c['text'])) . '</p>'
    . (!empty($c['image']) ? '<a class="corr-shot" href="corrections?img=' . h($c['id']) . '" target="_blank" rel="noopener"><img src="corrections?img=' . h($c['id']) . '" alt="Screenshot sent with this report" loading="lazy"></a>' : '')
    . (!empty($c['reply']) ? '<p class="corr-reply"><strong>Reply:</strong> ' . h($c['reply']) . '</p>' : '')
    . '</div><div class="corr-side"><span class="tag' . ($fixed ? '' : ' wait') . '">' . ($fixed ? 'Fixed' : 'Open') . '</span>';
  if ($isAdmin) {
    $out .= '<form method="post" action="corrections" class="corr-act">' . csrf_field()
      . '<input type="hidden" name="id" value="' . h($c['id']) . '"><input type="hidden" name="action" value="' . ($fixed ? 'open' : 'fixed') . '">'
      . '<input type="text" name="note" maxlength="500" placeholder="Reply (optional)" aria-label="Reply" value="' . h($c['reply'] ?? '') . '">'
      . '<button type="submit" class="btn btn-ghost">' . ($fixed ? 'Reopen' : 'Mark fixed') . '</button></form>';
    $out .= '<form method="post" action="corrections" class="corr-act" onsubmit="return confirm(\'Delete this report and its screenshot?\')">' . csrf_field()
      . '<input type="hidden" name="id" value="' . h($c['id']) . '"><input type="hidden" name="action" value="delete"><button type="submit" class="btn btn-ghost">Delete</button></form>';
  }
  return $out . '</div></div>';
}

$all = array_reverse(db_read()['corrections'] ?? []);
$mine = array_filter($all, function ($c) use ($me) { return $c['m'] === $me['id']; });

$html = flash() . ($error ? msg(h($error), 'error') : '')
  . '<section class="admin-sec" id="send"><h2>Send a correction</h2>
<form class="form-card" method="post" action="corrections" enctype="multipart/form-data" id="corrForm">' . csrf_field() . '
<input type="hidden" name="action" value="send">
<label for="page">Page or section <span class="opt">(optional)</span></label>
<input type="text" id="page" name="page" maxlength="300" value="' . h($v['page']) . '" placeholder="For example, Finances, Where the money goes">
<label for="text">What needs correcting?</label>
<textarea id="text" name="text" rows="6" maxlength="3000" required placeholder="What it says now, what it should say, and where you found that, if you know">' . h($v['text']) . '</textarea>
<label for="shot">Screenshot <span class="opt">(optional)</span></label>
<input type="file" id="shot" name="shot" accept="image/png,image/jpeg,image/webp">
<p class="hint">PNG, JPEG or WebP. Large images are made smaller before sending.</p>
<button type="submit" class="btn">Send to the site administrator</button>
</form></section>
<section class="admin-sec" id="mine"><h2>Your reports</h2>'
  . ($mine ? implode('', array_map(function ($c) { return row($c, false); }, $mine)) : '<p class="hint">You haven’t sent any reports yet.</p>')
  . '</section>';

if ($isAdmin) {
  $open = count(array_filter($all, function ($c) { return ($c['status'] ?? 'open') !== 'fixed'; }));
  $html .= '<section class="admin-sec" id="all"><h2>All reports <span class="tag' . ($open ? ' wait' : '') . '">' . $open . ' open</span></h2>'
    . ($all ? implode('', array_map(function ($c) { return row($c, true); }, $all)) : '<p class="hint">No reports yet.</p>')
    . '</section>';
}

// Shrink big phone screenshots in the browser so they fit the server's upload limit.
$html .= <<<'JS'
<script>
(function () {
  var form = document.getElementById('corrForm'), input = document.getElementById('shot');
  if (!form || !input || !window.DataTransfer || !HTMLCanvasElement.prototype.toBlob) return;
  input.addEventListener('change', function () {
    var f = input.files[0];
    if (!f || f.size <= 1500000 || !/^image\//.test(f.type)) return;
    var img = new Image(), url = URL.createObjectURL(f);
    img.onload = function () {
      var s = Math.min(1, 2400 / Math.max(img.naturalWidth, img.naturalHeight));
      var c = document.createElement('canvas');
      c.width = Math.round(img.naturalWidth * s); c.height = Math.round(img.naturalHeight * s);
      c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
      URL.revokeObjectURL(url);
      c.toBlob(function (b) {
        if (!b || b.size >= f.size) return;
        var dt = new DataTransfer();
        dt.items.add(new File([b], f.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }));
        input.files = dt.files;
      }, 'image/jpeg', 0.85);
    };
    img.src = url;
  });
})();
</script>
JS;

page('Submit a correction', $html, 200, 'See something wrong on the site? Tell the site administrator. Your reports and their status are listed below the form.');
