<?php
// Now playing as JSON: nowplaying.php?stream=<source key>
// While audio plays the page adds page=<page stream>&on=1, which keeps the
// listening session in the visitor log alive (rcp_log_play; at most one line
// per session, not one per poll).
// Only the metadata URLs in config.php are fetched; cached for a few seconds.
// Copyright (C) BlueWave Projects and Services 2017-2026
define('RCP', 1);
require __DIR__ . '/lib/common.php';

$key = isset($_GET['stream']) && is_string($_GET['stream']) ? $_GET['stream'] : '';
if (!isset(RCP_SOURCES[$key])) {
    rcp_json(['error' => 'unknown stream'], 400);
    exit;
}
// Any request can move page views that were never confirmed to the bots log.
rcp_views_sweep();
$page = isset($_GET['page']) && is_string($_GET['page']) ? $_GET['page'] : '';
if ($page !== '' && ($_GET['on'] ?? '') === '1' && isset(RCP_STREAMS[$page])) {
    rcp_log_play($page, $key);
}
$meta = RCP_SOURCES[$key]['meta'];
$title = rcp_cached('np-' . md5($meta) . '.txt', RCP_NOWPLAYING_TTL, function () use ($meta) {
    $ctx = stream_context_create(['http' => [
        'timeout' => 3,
        'user_agent' => 'OnboardWiFi-RadioCarolinePlayer/2',
    ]]);
    $t = @file_get_contents($meta, false, $ctx, 0, 1024);
    return $t === false ? null : trim($t);
});
$title = trim((string) $title);
rcp_json([
    'stream' => $key,
    'title' => $title !== '' ? $title : null,
    'updated' => gmdate('c'),
]);
