<?php
// Old player entry points after bookmark redirect: send listeners to the v2
// player in /player/. Installed by ./deploy.sh --redirect-old --go; the old
// files are kept in the backups folder for --rollback.
// The target host is fixed; the request's Host header is never echoed.
// Stream-specific aliases keep their original default when ?stream= is absent.
// Copyright (C) BlueWave Projects and Services 2017-2026
$streams = ['north', 'main', 'flashback'];
$defaults = [
    'radiocarolineplayer.php' => 'north',
    'radiocarolineplayer-http.php' => 'north',
    'radiocaroline.php' => 'main',
    'rcacc.php' => 'main',
    'radiocarolinenorth.php' => 'north',
    'carolineflashback.php' => 'flashback',
    'radiocarolineflashback.php' => 'flashback',
];
$base = basename(__FILE__);
$default = isset($defaults[$base]) ? $defaults[$base] : 'north';
$s = isset($_GET['stream']) && is_string($_GET['stream']) && in_array($_GET['stream'], $streams, true)
    ? $_GET['stream'] : $default;
$target = 'https://onboard-wifi.net/player/?stream=' . $s;
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Location: ' . $target, true, 301);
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
