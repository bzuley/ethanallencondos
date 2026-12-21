<?php
// Administrators only: every style on the site, grouped by set, each sample described in its own words.
// _styles.html is a snapshot made from the live pages. Regenerate it after style changes.
require __DIR__ . '/_lib.php';

require_admin();

$css = '<style>.sg-item{margin:0 0 28px}.sg-item > .key{margin:0 0 8px}.sg-sample{transform:translateZ(0);contain:paint;overflow:hidden;padding:4px 0}</style>';
page('Style guide', $css . file_get_contents(__DIR__ . '/_styles.html'), 200, 'Every style on the site, and what it means.');
