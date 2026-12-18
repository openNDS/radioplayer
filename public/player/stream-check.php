<?php
// Identity check of one source (icy-name and icy-br), cached 10 minutes.
// stream-check.php?source=<key>
// Copyright (C) BlueWave Projects and Services 2017-2026
define('RCP', 1);
require __DIR__ . '/lib/common.php';

$key = isset($_GET['source']) && is_string($_GET['source']) ? $_GET['source'] : '';
if (!isset(RCP_SOURCES[$key])) {
    rcp_json(['ok' => false, 'error' => 'unknown source'], 400);
    exit;
}
$r = rcp_check_source($key);
rcp_json(['source' => $key, 'ok' => (bool) $r['ok'], 'name' => $r['name'] ?? null,
          'br' => $r['br'] ?? null, 'error' => $r['error'] ?? null]);
