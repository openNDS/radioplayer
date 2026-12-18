<?php
// Radio Caroline Player v2 - the page.
// Copyright (C) BlueWave Projects and Services 2017-2026
define('RCP', 1);
require __DIR__ . '/lib/common.php';

$stream = isset($_GET['stream']) && is_string($_GET['stream']) && isset(RCP_STREAMS[$_GET['stream']])
    ? $_GET['stream'] : RCP_DEFAULT_STREAM;
$query = '?stream=' . $stream;

// Canonical host: www and plain HTTP go to https://onboard-wifi.net/player/.
// Only these two host names are matched; the redirect never echoes the Host header.
$host = strtolower($_SERVER['HTTP_HOST'] ?? '');
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
if ($host === 'www.' . RCP_HOST || ($host === RCP_HOST && !$https)) {
    header('Location: ' . RCP_CANONICAL . $query, true, 301);
    exit;
}

// North test mode (v1's ?north=test): only on the North stream, only the
// exact value "test". Not logged, not indexed, no effect on other visitors.
$northTest = $stream === 'north' && isset($_GET['north']) && is_string($_GET['north']) && $_GET['north'] === 'test';

if (!$northTest) {
    rcp_log_visit($stream);
}

$version = rcp_version();
$s = RCP_STREAMS[$stream];
$h = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
$asset = function ($p) {
    $f = __DIR__ . '/' . $p;
    return $p . (is_file($f) ? '?v=' . substr(md5_file($f), 0, 8) : '');
};

$sources = [];
foreach (RCP_SOURCES as $k => $src) {
    $sources[$k] = ['url' => $src['url'], 'label' => $src['label']];
}
$streams = [];
foreach (RCP_STREAMS as $k => $st) {
    $streams[$k] = [
        'tab' => $st['tab'], 'name' => $st['name'], 'title' => $st['title'], 'source' => $st['source'],
        'banner' => 'assets/img/' . $st['banner'] . '.jpg',
        'size' => @getimagesize(__DIR__ . '/assets/img/' . $st['banner'] . '.jpg') ?: [800, 348],
        'bannerWebp' => 'assets/img/' . $st['banner'] . '.webp',
        'alt' => $st['alt'],
    ];
}
$cfg = [
    'stream' => $stream,
    'sources' => $sources,
    'streams' => $streams,
    'nowPlayingUrl' => 'nowplaying.php',
    'northProbeUrl' => 'north-probe.php',
    'checkUrl' => 'stream-check.php',
    'hitUrl' => 'hit.php',
    'northTitle' => RCP_NORTH_TITLE,
    'scheduleTitle' => RCP_SCHEDULE_TITLE,
    'recheckMs' => 300000,
    'stayAwakeAlwaysOn' => true,
    'version' => $version,
    'northTest' => $northTest,
];
// No-JS fallback: North starts on the main channel, as v1 did outside a broadcast.
$bsize = $streams[$stream]['size'];
$noscriptSource = $stream === 'north' ? 'quiet' : $s['source'];
$ukTime = (new DateTime('now', new DateTimeZone('Europe/London')))->format('H:i:s');

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');
if ($northTest) {
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
}
?>
<!DOCTYPE html>
<html lang="en-GB">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $h($s['title']) ?> · Radio Caroline Player</title>
<meta name="description" content="Listen to Radio Caroline North, Radio Caroline and Radio Caroline Flashback live, with automatic reconnection on boats, campsites and patchy networks. OnboardWiFi by BlueWave.">
<?php if ($northTest): ?>
<meta name="robots" content="noindex, nofollow">
<?php endif; ?>
<link rel="canonical" href="<?= $h(RCP_CANONICAL . $query) ?>">
<meta name="theme-color" content="#142235">
<meta property="og:type" content="website">
<meta property="og:title" content="<?= $h($s['title']) ?> · Radio Caroline Player">
<meta property="og:description" content="Radio Caroline live streams with automatic reconnection. OnboardWiFi by BlueWave.">
<meta property="og:url" content="<?= $h(RCP_CANONICAL . $query) ?>">
<meta property="og:image" content="<?= $h(RCP_CANONICAL . 'assets/img/' . $s['banner'] . '.jpg') ?>">
<link rel="icon" href="favicon.ico" sizes="16x16">
<link rel="preload" href="assets/fonts/fraunces-roman.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= $h($asset('assets/player.css')) ?>">
<script id="rcp-config" type="application/json"><?= json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="<?= $h($asset('assets/player.js')) ?>" defer></script>
<script src="<?= $h($asset('assets/app.js')) ?>" defer></script>
<?php if ($northTest): ?>
<script src="<?= $h($asset('assets/north-test.js')) ?>" defer></script>
<?php endif; ?>
</head>
<body>
<a class="skip" href="#player">Skip to the player</a>
<div class="sheet">
  <header class="masthead">
    <div class="brand">
      <span class="onair" id="onair" aria-hidden="true"></span>
      <div>
        <p class="kicker"><?= $northTest ? '<strong class="kicker--test">North test mode · not the public player</strong>' : 'OnboardWiFi · Live streams' ?></p>
        <h1 class="title">Radio Caroline <em>Player</em></h1>
      </div>
    </div>
    <svg class="rose" viewBox="-50 -50 100 100" aria-hidden="true" focusable="false">
      <circle r="44" fill="none" stroke="currentColor" stroke-width="1"/>
      <circle r="36" fill="none" stroke="currentColor" stroke-width=".6" stroke-dasharray="1.5 2.2"/>
      <path d="M0-46 5-5 0 0Z" fill="currentColor"/><path d="M0-46-5-5 0 0Z" fill="none" stroke="currentColor" stroke-width=".8"/>
      <path d="M0 46-5 5 0 0Z" fill="currentColor"/><path d="M0 46 5 5 0 0Z" fill="none" stroke="currentColor" stroke-width=".8"/>
      <path d="M46 0 5 5 0 0Z" fill="currentColor"/><path d="M46 0 5-5 0 0Z" fill="none" stroke="currentColor" stroke-width=".8"/>
      <path d="M-46 0-5-5 0 0Z" fill="currentColor"/><path d="M-46 0-5 5 0 0Z" fill="none" stroke="currentColor" stroke-width=".8"/>
      <text y="-30" text-anchor="middle" font-size="9" fill="currentColor">N</text>
    </svg>
  </header>

  <main id="player" class="player" data-stream="<?= $h($stream) ?>">
    <nav class="streams" aria-label="Streams">
<?php foreach (RCP_STREAMS as $k => $st): ?>
      <a href="?stream=<?= $h($k) ?>" data-stream="<?= $h($k) ?>"<?= $k === $stream ? ' aria-current="page"' : '' ?>><?= $h($st['tab']) ?></a>
<?php endforeach; ?>
    </nav>

    <figure class="banner">
      <picture>
        <source id="banner-webp" type="image/webp" srcset="<?= $h('assets/img/' . $s['banner'] . '.webp') ?>">
        <img id="banner" src="<?= $h('assets/img/' . $s['banner'] . '.jpg') ?>" width="<?= (int) $bsize[0] ?>" height="<?= (int) $bsize[1] ?>" alt="<?= $h($s['alt']) ?>">
      </picture>
    </figure>

    <p class="logline" id="logline"><span id="logline-state">TUNING</span><span class="sep"> · </span><span id="logline-station"><?= $h(strtoupper($s['tab'])) ?></span> · 128 kbps MP3</p>

    <div class="deck">
      <button type="button" class="play" id="playBtn" aria-label="Play" hidden>
        <svg class="i-play" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 4.5v15l12.5-7.5z" fill="currentColor"/></svg>
        <svg class="i-pause" viewBox="0 0 24 24" aria-hidden="true"><path d="M6.5 4.5h4v15h-4zM13.5 4.5h4v15h-4z" fill="currentColor"/></svg>
      </button>
      <div class="deck__info">
        <h2 class="station" id="station-name"><?= $h($s['name']) ?></h2>
        <p class="player-title" id="player-title"><?= $stream === 'north' ? $h(RCP_SCHEDULE_TITLE) : $h($s['title'] . ' Player') ?></p>
      </div>
      <label class="volume" id="volume-wrap" hidden><span>Volume</span><input type="range" id="volume" min="0" max="1" step="0.05" value="1"></label>
    </div>

    <div id="stream-loading" class="loading" role="status" aria-live="polite" hidden>
      <span id="stream-loading-label">Loading stream…</span>
      <span class="loading__track"><span id="stream-loading-bar"></span></span>
    </div>
    <p id="status" class="reconnecting" role="status" aria-live="polite" hidden>Reconnecting…</p>
    <p id="stream-error" class="error" role="alert" hidden></p>
    <p id="north-status" class="north-status" aria-live="polite"></p>

    <section class="nowplaying" aria-labelledby="np-label">
      <h2 class="label" id="np-label">Now playing</h2>
      <p id="track" aria-live="polite">…</p>
    </section>

<?php if ($northTest): ?>
    <section class="ntest" id="north-test" aria-labelledby="ntest-title">
      <h2 class="ntest__title" id="ntest-title">North test mode — not the public player</h2>
      <div class="ntest__buttons" role="group" aria-label="North test feed">
        <button type="button" class="button" id="north-test-real" aria-pressed="false">Use North</button>
        <button type="button" class="button" id="north-test-flashback" aria-pressed="false">Use Flashback</button>
        <button type="button" class="button" id="north-test-force" aria-pressed="false">Open North anyway</button>
      </div>
      <dl class="ntest__facts">
        <dt>Level</dt><dd id="north-test-level">…</dd>
        <dt>Playing</dt><dd id="north-test-feed">…</dd>
      </dl>
      <p class="ntest__result" id="north-test-result" aria-live="polite">Checking the North stream…</p>
      <p class="ntest__note">Use Flashback plays Flashback as a stand-in on-air North feed. Not logged; the 5-minute re-check is off here.</p>
    </section>
<?php endif; ?>
    <audio id="rcp-audio" class="native" controls preload="none"></audio>
    <noscript>
      <audio class="native" controls preload="none" src="<?= $h(RCP_SOURCES[$noscriptSource]['url']) ?>"></audio>
      <p class="hint">JavaScript is off, so automatic reconnection and the North on-air check are not running.</p>
    </noscript>

    <button id="stayAwakeBtn" class="button" type="button">Stay Awake</button>

    <p class="hint">Audio may pause when screen turns off (power saving).<br>Wake screen or use notification controls to resume.</p>

    <p class="clock"><span class="label">UK time</span> <time id="digiclk"><?= $h($ukTime) ?></time></p>

    <p class="official"><a href="https://radiocaroline.co.uk" target="_blank" rel="noopener">Visit the official Radio Caroline website.</a></p>
  </main>

  <footer class="foot">
    <p class="foot__live">All streams are live UK time.</p>
    <p class="foot__by">OnboardWiFi: By BlueWave.</p>
    <p class="foot__small"><span id="version"><?= $h($version) ?></span><br>&copy; BlueWave Projects and Services 2015-<?= gmdate('Y') ?></p>
  </footer>
</div>
</body>
</html>
