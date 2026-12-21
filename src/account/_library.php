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
// Approved files, in the shape the Document library lists. Restricted owners get none.
function lib_feed($m) {
  if (is_limited($m)) return [];
  $out = [];
  foreach (lib_read()['docs'] as $x) if ($x['status'] === 'approved') $out[] = ['category' => $x['category'], 'title' => $x['title'], 'date' => $x['date'], 'added' => $x['added'],
    'file' => account_url('add-document?get=' . $x['id']), 'source' => 'Added by ' . $x['by']];
  return $out;
}
