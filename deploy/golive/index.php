<?php
// Site front page after go-live: send listeners to the v2
// player in /player/. Installed by ./deploy.sh --go-live --go; the old
// index.php is kept in the backups folder for --rollback.
// The target host is fixed; the request's Host header is never echoed.
// Copyright (C) BlueWave Projects and Services 2017-2026
$streams = ['north', 'main', 'flashback'];
$s = isset($_GET['stream']) && is_string($_GET['stream']) && in_array($_GET['stream'], $streams, true)
    ? $_GET['stream'] : 'north';
$target = 'https://onboard-wifi.net/player/?stream=' . $s;
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Location: ' . $target, true, 302);
?>
<!DOCTYPE html>
<html lang="en-GB">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="refresh" content="0;url=<?= htmlspecialchars($target, ENT_QUOTES) ?>">
<title>Radio Caroline Player</title>
</head>
<body>
<p><a href="<?= htmlspecialchars($target, ENT_QUOTES) ?>">Open the Radio Caroline Player</a></p>
</body>
</html>
