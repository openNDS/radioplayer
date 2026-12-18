<?php
// Logs a stream change made in place (no page load): POST stream=<key>.
// Play beacon when audio really starts: POST event=play, stream=<key>, source=<source key>.
// Page script ran (confirms the page view): POST event=js, stream=<key>.
// Copyright (C) BlueWave Projects and Services 2017-2026
define('RCP', 1);
require __DIR__ . '/lib/common.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}
$key = isset($_POST['stream']) && is_string($_POST['stream']) ? $_POST['stream'] : '';
$event = isset($_POST['event']) && is_string($_POST['event']) ? $_POST['event'] : '';
$source = isset($_POST['source']) && is_string($_POST['source']) ? $_POST['source'] : '';
if (isset(RCP_STREAMS[$key])) {
    if ($event === 'play') {
        rcp_log_play($key, $source);
    } elseif ($event === 'js') {
        rcp_log_view_confirmed($key);
    } else {
        rcp_log_visit($key, 'switch');
    }
}
http_response_code(204);
