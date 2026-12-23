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

// Approved files, in the shape the Document library lists. Restricted owners get none.
function lib_feed($m) {
  if (is_limited($m)) return [];
  $out = [];
  foreach (lib_read()['docs'] as $x) if ($x['status'] === 'approved') $out[] = ['category' => $x['category'], 'title' => $x['title'], 'date' => $x['date'], 'added' => $x['added'],
    'file' => account_url('add-document?get=' . $x['id']), 'source' => 'Added by ' . $x['by'], 'call' => $x['call'] ?? '', 'creator' => $x['creator'] ?? ''];
  return $out;
}
