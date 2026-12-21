<?php
// Restricted owners ask for a document file here. An administrator approves or declines it on the admin page.
// One tap, no message: the request carries only the document.
require __DIR__ . '/_lib.php';

$me = require_member();
$lib = json_decode((string) @file_get_contents(__DIR__ . '/../portal/data/documents.json'), true)['documents'] ?? [];
$f = doc_base($_GET['f'] ?? $_POST['f'] ?? '');
$doc = null;
foreach ($lib as $d) if (!empty($d['file']) && doc_base($d['file']) === $f && strpos($f, 'docs/') === 0) { $doc = $d; break; }
$back = '<p><a href="' . h(portal_url('documents.html')) . '">Back to the document library</a></p>';
if (!$doc) { page('Document not found', '<p>That document isn’t in the library.</p>' . $back, 404); exit; }
if (!is_limited($me) || limited_has_doc($me, $f)) redirect(portal_url($doc['file']));

$pending = function ($db) use ($me, $f) {
  foreach ($db['doc_requests'] ?? [] as $r) if ($r['m'] === $me['id'] && $r['file'] === $f) return true;
  return false;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  check_csrf();
  $result = db_update(function (&$db) use ($me, $f, $doc, $pending) {
    if ($pending($db)) return 'You already asked for this document.';
    $mine = array_filter($db['doc_requests'] ?? [], function ($r) use ($me) { return $r['m'] === $me['id']; });
    if (count($mine) >= 5) return 'You have 5 requests waiting. You can ask for more once those are answered.';
    $db['doc_requests'][] = ['id' => new_id(), 'm' => $me['id'], 'file' => $f, 'title' => $doc['title'], 't' => time()];
    send_mail(ADMIN_EMAIL, 'Document request', "A member asked for a document:\n\n{$doc['title']}\n\nApprove or decline it here:\n" . abs_url(account_url('admin#doc-requests')));
    return 'Request sent. You’ll get an email when it’s answered.';
  });
  flash($result);
  redirect(portal_url('documents.html'));
}

$waiting = $pending(db_read());
page('Request a document', flash()
  . '<section class="admin-sec"><h2>' . h($doc['title']) . '</h2><p class="soft">' . h($doc['category']) . ($doc['date'] ? ' · ' . h($doc['date']) : '') . '</p>'
  . ($doc['summary'] ? '<p>' . h($doc['summary']) . '</p>' : '')
  . ($waiting ? msg('You already asked for this document. You’ll get an email when it’s answered.')
    : '<form method="post" action="doc-request">' . csrf_field() . '<input type="hidden" name="f" value="' . h($f) . '"><button class="btn" type="submit">Request this document</button></form>')
  . '</section>' . $back, 200, 'Documents on this account are sent by request. An administrator reviews each one.');
