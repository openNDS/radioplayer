<?php
// North level probe: a short sample of the North stream, read by the
// server at most once a minute and shared by every listener. The browser
// decodes it and measures the level (v1's check, unchanged).
// Copyright (C) BlueWave Projects and Services 2017-2026
define('RCP', 1);
require __DIR__ . '/lib/common.php';

// ?feed= is only used by the North test page (?north=test): Flashback is a
// loud stand-in for North. Anything other than these two values is refused.
$feeds = ['north' => 'north-probe.mp3', 'flashback' => 'flashback-probe.mp3'];
$feed = $_GET['feed'] ?? 'north';
if (!is_string($feed) || !isset($feeds[$feed])) {
    rcp_json(['error' => 'unknown feed'], 400);
    exit;
}

$failed = null;
$data = rcp_cached($feeds[$feed], RCP_PROBE_TTL, function () use (&$failed, $feed) {
    $r = rcp_open_source($feed, RCP_PROBE_BYTES);
    if (!$r['ok']) { $failed = $r['error']; return null; }
    if (strlen($r['body']) < 8192) { $failed = 'short read'; return null; }
    return $r['body'];
});
if ($data === null || $data === '') {
    rcp_json(['error' => 'North probe failed', 'detail' => $failed], 502);
    exit;
}
header('Content-Type: audio/mpeg');
header('Cache-Control: no-store');
header('Content-Length: ' . strlen($data));
echo $data;
