<?php
// Radio Caroline Player v2 - shared helpers.
// Copyright (C) BlueWave Projects and Services 2017-2026

if (!defined('RCP')) { http_response_code(403); exit; }
require_once __DIR__ . '/../config.php';

date_default_timezone_set('UTC');

// Data folder outside the web root: two levels above the site's document
// root (player/ is <site-docroot>/player). RCP_DATA_DIR overrides it,
// for example for local testing.
function rcp_data_dir(): string {
    umask(0077);
    $dir = getenv('RCP_DATA_DIR');
    if (!$dir) {
        $dir = dirname(__DIR__, 4) . '/radioplayer-data';
    }
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

function rcp_cache_path(string $name): string {
    $dir = rcp_data_dir() . '/cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir . '/' . preg_replace('/[^a-z0-9_.-]/', '_', $name);
}

// Return cached bytes younger than $ttl, else call $fill under a lock so
// many listeners cause one upstream request. A failed fill returns the
// stale copy if there is one.
function rcp_cached(string $name, int $ttl, callable $fill): ?string {
    $path = rcp_cache_path($name);
    $fresh = is_file($path) && (time() - filemtime($path)) < $ttl;
    if ($fresh) {
        return file_get_contents($path);
    }
    $lock = fopen($path . '.lock', 'c');
    if ($lock) {
        flock($lock, LOCK_EX);
        clearstatcache(true, $path);
        if (is_file($path) && (time() - filemtime($path)) < $ttl) {
            flock($lock, LOCK_UN);
            fclose($lock);
            return file_get_contents($path);
        }
    }
    $data = $fill();
    if ($data !== null) {
        $tmp = $path . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, $data);
        rename($tmp, $path);
    } elseif (is_file($path)) {
        $data = file_get_contents($path);
    }
    if ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $data;
}

// Open a source and read its response headers (and optionally some audio).
// Returns ['ok'=>bool, 'name'=>, 'br'=>, 'type'=>, 'error'=>, 'body'=>].
function rcp_open_source(string $key, int $bytes = 0): array {
    $src = RCP_SOURCES[$key] ?? null;
    if (!$src) {
        return ['ok' => false, 'error' => 'unknown source'];
    }
    $ctx = stream_context_create([
        'http' => [
            'timeout' => 6,
            'header' => "Icy-MetaData: 0\r\n",
            // A browser-like agent, so the check sees what listeners get
            // (Shoutcast answers browsers differently from other clients).
            'user_agent' => 'Mozilla/5.0 (compatible; OnboardWiFi-RadioCarolinePlayer/2)',
            'follow_location' => 0,
            'ignore_errors' => true,
        ],
    ]);
    $h = @fopen($src['url'], 'rb', false, $ctx);
    if ($h === false) {
        return ['ok' => false, 'error' => 'could not connect'];
    }
    $meta = stream_get_meta_data($h);
    $headers = $meta['wrapper_data'] ?? [];
    $name = null; $br = null; $type = null; $status = 0;
    foreach ($headers as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) { $status = (int) $m[1]; continue; }
        $p = strpos($line, ':');
        if ($p === false) continue;
        $k = strtolower(trim(substr($line, 0, $p)));
        $v = trim(substr($line, $p + 1));
        if ($k === 'icy-name') $name = $v;
        elseif ($k === 'icy-br') $br = (int) $v;
        elseif ($k === 'content-type') $type = strtolower(trim(explode(';', $v)[0]));
    }
    $body = '';
    if ($bytes > 0 && $status === 200) {
        stream_set_timeout($h, 6);
        while (!feof($h) && strlen($body) < $bytes) {
            $chunk = fread($h, 8192);
            if ($chunk === false || $chunk === '') {
                $info = stream_get_meta_data($h);
                if (!empty($info['timed_out'])) break;
                if ($chunk === false) break;
                usleep(50000);
                continue;
            }
            $body .= $chunk;
        }
    }
    fclose($h);
    $ok = $status === 200
        && $name === $src['expect_name']
        && $br === $src['expect_br']
        && is_string($type) && strpos($type, 'audio/') === 0;
    $err = null;
    if (!$ok) {
        $err = $status !== 200 ? "HTTP $status"
             : "expected '{$src['expect_name']}' {$src['expect_br']}k, got '" . ($name ?? '?') . "' " . ($br ?? '?') . 'k';
    }
    return ['ok' => $ok, 'name' => $name, 'br' => $br, 'type' => $type, 'error' => $err, 'body' => $body];
}

// Cached identity check of one source.
function rcp_check_source(string $key): array {
    if (!isset(RCP_SOURCES[$key])) {
        return ['ok' => false, 'error' => 'unknown source'];
    }
    $json = rcp_cached('check-' . $key . '.json', RCP_CHECK_TTL, function () use ($key) {
        $r = rcp_open_source($key, 0);
        unset($r['body']);
        $r['checked'] = gmdate('c');
        // Do not cache a connection failure for the full TTL.
        if (!$r['ok'] && ($r['error'] ?? '') === 'could not connect') {
            return null;
        }
        return json_encode($r);
    });
    $r = $json ? json_decode($json, true) : null;
    return is_array($r) ? $r : ['ok' => false, 'error' => 'could not connect'];
}

// ── Visitor log ──────────────────────────────────────────────────
// Monthly files in the data folder, one line per event, comma-space separated:
//
//   date, user agent, IP, stream                    (before 2.0.1: page load or switch)
//   date, user agent, IP, stream, view              page load of /player/ whose scripts ran
//   date, user agent, IP, stream, switch            stream changed in place (hit.php)
//   date, user agent, IP, stream, play, feed        audio really playing (see rcp_log_play)
//
// The first four fields are the same as v1's rcnlog.php and 2.0.0, so old
// readers still work. feed is what the listener actually hears: north-live,
// north-fallback (North silent, main channel playing), main or flashback.
//
// Declared bots and non-browser clients go to bots-YYYY-MM.log (same format)
// instead of visits-YYYY-MM.log, so nothing is dropped but the visitor log is
// not swamped. Since 2.0.2beta the bots log also gets:
//   - HEAD requests of /player/ (scanners; they never run the page), as "view";
//   - page loads whose scripts never ran (no "js" confirmation from the page
//     within RCP_VIEW_CONFIRM seconds), as "view, nojs", with the time of the
//     page load. See rcp_log_view().
// A "view" in the visitor log with no later "play" from the same IP is a
// browser that ran the page but never played audio.
// Append-only under flock; files older than RCP_LOG_KEEP_MONTHS months are
// removed when a new month starts.

// Declared crawlers, link previewers, scanners and tools, plus "Mozilla/5.0
// (compatible; ...)" (a bot's way of saying it is not a browser) and one fixed
// fake iPhone agent seen from many addresses that never runs the player.
// Anything that does not start like a browser ("Mozilla/5.0 (") is also
// treated as automated.
const RCP_BOT_UA = '~bot\b|bot/|crawl|spider|slurp|scan|preview|fetch|curl|wget|python|java/|go-http|libwww|'
    . 'httpclient|okhttp|axios|headless|phantom|lighthouse|facebookexternalhit|facebookcatalog|meta-external|'
    . 'embedly|google-lens|googleother|google-inspectiontool|mediapartners|apis-google|feedfetcher|panscient|'
    . 'nsplayer|netcraft|censys|zgrab|masscan|nmap|nuclei|petalbot|yandex|baiduspider|duckduck|applebot|'
    . 'claudebot|gptbot|chatgpt|oai-searchbot|perplexity|ccbot|bytespider|amazonbot|semrush|ahrefs|mj12|'
    . 'dotbot|dataforseo|ia_archiver|archive\.org|whatsapp|telegram|discord|slack|twitter|linkedin|'
    . 'skypeuri|riverbot|bingpreview|ips-agent|\(compatible; (?!msie)|iphone os 13_2_3 like mac os x~i';

function rcp_is_bot(string $agent): bool {
    $agent = trim($agent);
    if ($agent === '' || $agent === 'Unknown' || $agent === 'Mozilla/5.0') return true;
    if (strncmp($agent, 'Mozilla/5.0 (', 13) !== 0) return true;
    return (bool) preg_match(RCP_BOT_UA, $agent);
}

function rcp_client(): array {
    $clean = function ($s) { return str_replace(["\r", "\n", ', '], [' ', ' ', ' '], (string) $s); };
    return [
        $clean($_SERVER['HTTP_USER_AGENT'] ?? 'Unknown'),
        $clean($_SERVER['REMOTE_ADDR'] ?? 'Unknown'),
    ];
}

// Append one finished line to a monthly log, creating it private.
function rcp_log_append(string $kind, string $month, string $line): void {
    $dir = rcp_data_dir();
    $file = "$dir/$kind-$month.log";
    $new = !is_file($file);
    $fh = @fopen($file, 'a');
    if (!$fh) return;
    if (flock($fh, LOCK_EX)) {
        fwrite($fh, $line);
        fflush($fh);
        flock($fh, LOCK_UN);
    }
    fclose($fh);
    if ($new) {
        @chmod($file, 0600);
        rcp_log_prune($dir);
    }
}

// Write one line for this request: the visitor log for browsers, the bots
// log for declared bots, and always the bots log when $bots is true.
function rcp_log_line(array $fields, bool $bots = false): void {
    [$agent, $ip] = rcp_client();
    $kind = ($bots || rcp_is_bot($agent)) ? 'bots' : 'visits';
    $clean = function ($s) { return preg_replace('/[^a-z0-9_-]/', '', strtolower((string) $s)); };
    $line = gmdate('d/m/Y H:i:s') . ', ' . $agent . ', ' . $ip;
    foreach ($fields as $f) {
        $line .= ', ' . $clean($f);
    }
    rcp_log_append($kind, gmdate('Y-m'), $line . "\n");
}

function rcp_is_head(): bool {
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD';
}

// ── Page views and the no-JS check ───────────────────────────────
// A page load is not logged straight away. If it is a HEAD request or a
// declared bot it goes to the bots log at once. Otherwise it waits as a
// small pending file in cache/views until the page's script confirms it
// (hit.php, event=js), which writes the "view" line with the time of the
// page load. Pending views never confirmed within RCP_VIEW_CONFIRM seconds
// are moved to the bots log as "view, nojs" by the next log request
// (rcp_views_sweep). Nothing is set in the browser.
function rcp_views_dir(): string {
    $dir = rcp_data_dir() . '/cache/views';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

function rcp_log_view(string $stream): void {
    rcp_views_sweep();
    [$agent, $ip] = rcp_client();
    if (rcp_is_head() || rcp_is_bot($agent)) {
        rcp_log_line([$stream, 'view'], true);
        return;
    }
    $rec = json_encode(['t' => time(), 'agent' => $agent, 'ip' => $ip, 'stream' => $stream]);
    @file_put_contents(rcp_views_dir() . '/' . bin2hex(random_bytes(12)) . '.json', $rec, LOCK_EX);
}

// The page's script ran: confirm the oldest pending view from this browser
// and address, whatever stream it opened (the script may confirm after an
// in-place stream change). With none pending, and none just expired for this
// client, it is a tab restored from the browser's cache without a page load,
// or a confirmation that arrived after the wait: log it as a view now.
function rcp_log_view_confirmed(string $stream): void {
    [$agent, $ip] = rcp_client();
    if (rcp_is_bot($agent)) {
        // The page load was already logged to the bots log.
        rcp_views_sweep();
        return;
    }
    $dir = rcp_views_dir();
    $lock = @fopen($dir . '/.lock', 'c');
    if ($lock) flock($lock, LOCK_EX);
    $best = null;
    foreach (glob($dir . '/*.json') ?: [] as $f) {
        $r = json_decode((string) @file_get_contents($f), true);
        if (!is_array($r) || ($r['ip'] ?? '') !== $ip || ($r['agent'] ?? '') !== $agent) continue;
        if (time() - (int) $r['t'] >= RCP_VIEW_CONFIRM) continue;   // expired: swept below
        if ($best === null || $r['t'] < $best[1]['t']) $best = [$f, $r];
    }
    $done = $dir . '/done-' . sha1($ip . '|' . $agent);
    if ($best !== null) {
        @touch($done);   // a repeated confirmation of this page is ignored
        @unlink($best[0]);
        $r = $best[1];
        rcp_log_append('visits', gmdate('Y-m', (int) $r['t']),
            gmdate('d/m/Y H:i:s', (int) $r['t']) . ', ' . $r['agent'] . ', ' . $r['ip'] . ', '
            . preg_replace('/[^a-z0-9_-]/', '', (string) $r['stream']) . ", view\n");
    } else {
        $late = $dir . '/late-' . sha1($ip . '|' . $agent);
        clearstatcache(true, $late);
        clearstatcache(true, $done);
        $again = is_file($done) && time() - filemtime($done) < 5;
        if (!$again && !(is_file($late) && time() - filemtime($late) < RCP_VIEW_CONFIRM)) {
            rcp_log_line([$stream, 'view']);
        }
        @unlink($late);
    }
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    rcp_views_sweep();
}

// Move pending views older than RCP_VIEW_CONFIRM to the bots log.
function rcp_views_sweep(): void {
    $dir = rcp_views_dir();
    $files = glob($dir . '/*.json') ?: [];
    $old = array_filter($files, fn($f) => time() - (int) @filemtime($f) >= RCP_VIEW_CONFIRM);
    if ($old) {
        $lock = @fopen($dir . '/.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        foreach ($old as $f) {
            $r = json_decode((string) @file_get_contents($f), true);
            if (!@unlink($f) || !is_array($r)) continue;   // confirmed meanwhile
            $t = (int) ($r['t'] ?? time());
            rcp_log_append('bots', gmdate('Y-m', $t),
                gmdate('d/m/Y H:i:s', $t) . ', ' . ($r['agent'] ?? 'Unknown') . ', ' . ($r['ip'] ?? 'Unknown')
                . ', ' . preg_replace('/[^a-z0-9_-]/', '', (string) ($r['stream'] ?? '')) . ", view, nojs\n");
            // A confirmation arriving later must not log this view twice.
            @touch($dir . '/late-' . sha1(($r['ip'] ?? '') . '|' . ($r['agent'] ?? '')));
        }
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }
    foreach (array_merge(glob($dir . '/late-*') ?: [], glob($dir . '/done-*') ?: []) as $f) {
        if (time() - (int) @filemtime($f) > 2 * RCP_VIEW_CONFIRM) @unlink($f);
    }
}

// A page load ($event 'view') or an in-place stream change ('switch').
// An in-place stream change ('switch'); also sweeps unconfirmed views.
function rcp_log_visit(string $stream, string $event = 'switch'): void {
    rcp_views_sweep();
    rcp_log_line([$stream, $event]);
}

// What the listener hears for a page stream and the source in the player.
function rcp_feed(string $stream, string $source): ?string {
    if ($stream === 'north') {
        if ($source === 'north') return 'north-live';
        if ($source === 'quiet') return 'north-fallback';
        return null;
    }
    return (isset(RCP_STREAMS[$stream]) && RCP_STREAMS[$stream]['source'] === $source) ? $source : null;
}

// Audio is really playing: called by the play beacon (hit.php) and by the
// now-playing poll while audio plays (nowplaying.php, once a minute). One
// "play" line per listening session: the same IP, browser, stream and feed
// write nothing more until they have been quiet for RCP_LISTEN_GAP seconds.
// So a tab restored after a long sleep or on a new address is counted, a
// feed change (North going on air or silent) is a new line, and a poll a
// minute never means a line a minute. The session marks are empty files in
// the cache folder, named by a hash; nothing is set in the browser.
function rcp_log_play(string $stream, string $source): void {
    $feed = rcp_feed($stream, $source);
    if ($feed === null) return;
    rcp_views_sweep();
    [$agent, $ip] = rcp_client();
    $dir = rcp_data_dir() . '/cache/listen';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $mark = $dir . '/' . sha1($ip . '|' . $agent . '|' . $stream . '|' . $feed);
    clearstatcache(true, $mark);
    $seen = is_file($mark) ? filemtime($mark) : 0;
    @touch($mark);
    if ($seen && time() - $seen < RCP_LISTEN_GAP) return;
    rcp_log_line([$stream, 'play', $feed]);
    // Tidy marks for sessions that ended long ago.
    foreach (glob($dir . '/*') ?: [] as $f) {
        if (time() - (int) @filemtime($f) > 2 * RCP_LISTEN_GAP) @unlink($f);
    }
}

function rcp_log_prune(string $dir): void {
    $cutoff = gmdate('Y-m', strtotime('first day of -' . RCP_LOG_KEEP_MONTHS . ' months'));
    foreach (glob("$dir/*-*.log") ?: [] as $f) {
        if (preg_match('/\/(visits|bots)-(\d{4}-\d{2})\.log$/', $f, $m) && $m[2] < $cutoff) {
            @unlink($f);
        }
    }
}

// "2.0.0beta (3efbefa)": the release from config.php plus the commit hash
// that deploy.sh writes to player/VERSION ("dev" when run from the repo).
function rcp_build(): string {
    $f = __DIR__ . '/../VERSION';
    $v = is_file($f) ? trim((string) file_get_contents($f)) : '';
    return ($v !== '' && preg_match('/^[0-9a-f]{7,40}(-dirty)?$/', $v)) ? $v : 'dev';
}
function rcp_version(): string {
    return RCP_RELEASE . ' (' . rcp_build() . ')';
}

function rcp_json(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
