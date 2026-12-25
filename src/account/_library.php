<?php
// Files added to the Document library through the site. Kept with the member records, outside the website.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(404); exit; }
require_once __DIR__ . '/_groups.php';

const LIB_MAX = 10485760;
const LIB_TYPES = ['pdf' => 'application/pdf', 'doc' => 'application/msword', 'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
  'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/csv; charset=utf-8'];

function lib_read() { return grp_read('library', ['docs' => []]); }
function lib_update(callable $fn) { return grp_update('library', ['docs' => []], $fn); }
function lib_dir() { $d = data_dir() . '/library'; if (!is_dir($d)) @mkdir($d, 0700, true); return $d; }
function lib_categories() {
  $j = json_decode((string) @file_get_contents(dirname(__DIR__) . '/portal/data/documents.json'), true);
  return $j['categories'] ?? ['Meeting minutes', 'Meeting agendas', 'Budgets', 'Financial reports', 'Contracts', 'Insurance documents', 'EACA policies'];
}
// Classification (data/classification.json): bodies, codes and call numbers.
function lib_scheme() {
  static $s = null;
  if ($s === null) $s = json_decode((string) @file_get_contents(dirname(__DIR__) . '/portal/data/classification.json'), true) ?: ['bodies' => [], 'classes' => [], 'codes' => []];
  return $s;
}
// A first guess from the title. An administrator checks it before the file is published.
function lib_suggest($title) {
  foreach (['reconcil' => 'F.043', 'reserve.*statement' => 'F.042', 'operating.*statement' => 'F.041', 'alternative.*budget' => 'F.023', '(proposed|draft).*budget' => 'F.021', 'amended.*budget' => 'F.024', 'budget' => 'F.022',
    'annual meeting minutes' => 'M.011', 'special.*minutes' => 'M.012', 'board.*minutes' => 'M.013', 'minutes' => 'M.015', 'packet' => 'M.032', 'agenda' => 'M.020', 'notes' => 'M.036', 'invoice' => 'F.071', 'receipt' => 'F.072',
    'tax return' => 'F.081', 'audit' => 'F.091', 'balance sheet' => 'F.031', 'income' => 'F.032', 'management (contract|agreement)' => 'C.011', 'estimate|bid' => 'C.032', 'agreement|contract' => 'C.020',
    'polic(y|ies) renewal' => 'I.015', 'insurance' => 'I.010', 'declaration' => 'G.010', 'bylaw' => 'G.020', 'rule' => 'G.030', 'resolution' => 'G.041', 'notice' => 'A.032', 'letter' => 'A.031'] as $re => $code)
    if (preg_match('/' . $re . '/i', $title)) return $code;
  return '';
}
// Budgets carry the fiscal year, statements the month they end, everything else the day.
function lib_call($x) {
  if (empty($x['code']) || empty($x['body'])) return '';
  $k = substr($x['code'], 0, 4);
  $stamp = $k === 'F.02' ? substr((string) ($x['year'] ?: substr($x['date'], 0, 4)), 2) : date(in_array($k, ['F.03', 'F.04'], true) ? 'ym' : 'ymd', strtotime($x['date']));
  return $x['body'] . ' ' . $x['code'] . ' ' . $stamp;
}
// Numbers are never reused, including those of removed files.
function lib_number($x, $used) {
  $base = lib_call($x);
  if ($base === '') return '';
  $j = json_decode((string) @file_get_contents(dirname(__DIR__) . '/portal/data/documents.json'), true);
  $taken = array_merge($used, array_column($j['documents'] ?? [], 'call'));
  for ($n = 1, $call = $base; in_array($call, $taken, true); ) $call = sprintf('%s-%02d', $base, ++$n);
  return $call;
}

// Approved files move into the site's own files (docs/ and data/documents.json on GitHub), like every other document.
// They are set out in a blocked folder that the nightly "Library" job on GitHub can read. Waiting files are never put there.
// Once the site is published with a file in place, the copies here are deleted.
function lib_out_dir() {
  $d = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/.library-out';
  if (!is_dir($d)) @mkdir($d, 0755, true);
  if (!is_file("$d/.htaccess")) @file_put_contents("$d/.htaccess", "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
  return $d;
}
// Files already among the site's own, by the id they had here.
function lib_moved() {
  static $m = null;
  if ($m === null) {
    $m = [];
    foreach ((json_decode((string) @file_get_contents(dirname(__DIR__) . '/portal/data/documents.json'), true)['documents'] ?? []) as $x)
      if (!empty($x['lib']) && is_file(dirname(__DIR__) . '/portal/' . $x['file'])) $m[$x['lib']] = $x['file'];
  }
  return $m;
}
function lib_sync() {
  $moved = lib_moved();
  $isMoved = function ($x) use ($moved) { return $x['status'] === 'approved' && isset($moved[$x['id']]); };
  if (array_filter(lib_read()['docs'], $isMoved)) lib_update(function (&$d) use ($isMoved) {
    foreach ($d['docs'] as $x) if ($isMoved($x)) @unlink(lib_dir() . '/' . basename($x['stored']));
    $d['docs'] = array_values(array_filter($d['docs'], function ($x) use ($isMoved) { return !$isMoved($x); }));
  });
  $list = [];
  foreach (lib_read()['docs'] as $x) if ($x['status'] === 'approved' && is_file(lib_dir() . '/' . basename($x['stored'])))
    $list[] = ['lib' => $x['id'], 'stored' => basename($x['stored']), 'category' => $x['category'], 'title' => $x['title'], 'date' => $x['date'], 'added' => $x['added'], 'call' => $x['call'] ?? '', 'creator' => $x['creator'] ?? '', 'source' => 'Added by ' . $x['by']];
  $out = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/.library-out';
  $json = json_encode(['documents' => $list], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  if (!$list && !is_dir($out)) return;
  if ((string) @file_get_contents("$out/index.json") === $json) return;
  $out = lib_out_dir();
  if (!is_file("$out/.htaccess")) return; // never set files out unprotected
  $keep = array_column($list, 'stored');
  foreach (glob("$out/*") ?: [] as $f) if (basename($f) !== 'index.json' && !in_array(basename($f), $keep, true)) @unlink($f);
  foreach ($keep as $f) if (!is_file("$out/$f")) @copy(lib_dir() . "/$f", "$out/$f");
  @file_put_contents("$out/index.json", $json, LOCK_EX);
}

// Approved files, in the shape the Document library lists. Restricted owners get none.
function lib_feed($m) {
  if (is_limited($m)) return [];
  lib_sync();
  $out = [];
  foreach (lib_read()['docs'] as $x) if ($x['status'] === 'approved') $out[] = ['category' => $x['category'], 'title' => $x['title'], 'date' => $x['date'], 'added' => $x['added'],
    'file' => account_url('add-document?get=' . $x['id']), 'source' => 'Added by ' . $x['by'], 'call' => $x['call'] ?? '', 'creator' => $x['creator'] ?? ''];
  return $out;
}
