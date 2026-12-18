/*
 * Radio Caroline Player v2 - recovery and watchdog logic.
 * Ported from radiocarolineplayer.php v1.1.0beta (inline script), behaviour
 * unchanged. Differences from v1:
 *  - audio comes straight from the HTTPS streams in the page config, not
 *    from stream_proxy.php;
 *  - the now-playing iframe is replaced by a JSON fetch (same refresh points);
 *  - the North level probe reads a short sample cached by the server
 *    (north-probe.php) instead of a per-listener proxy read;
 *  - the ?north=test harness is not ported.
 * The one-hour LiteSpeed cut only affected the proxy. The `ended` restart
 * is kept: it is harmless on a direct stream and still covers an origin
 * that closes the connection.
 * Copyright (C) BlueWave Projects and Services 2017-2026
 */
(function () {
    'use strict';

    var cfgEl = document.getElementById('rcp-config');
    var CFG = cfgEl ? JSON.parse(cfgEl.textContent) : { sources: {}, stream: 'north' };

    // One-liner to switch modes (was an inline script in v1):
    // true = always on + button hidden, false = user toggle + button visible
    var stayAwakeAlwaysOn = CFG.stayAwakeAlwaysOn !== false;

    var aliveInterval = null;
    var audio = document.getElementById('rcp-audio');

    // Timestamp helper
    function getTimestamp() {
        var now = new Date();
        var pad = function (n) { return String(n).padStart(2, '0'); };
        var ms = String(now.getMilliseconds()).padStart(3, '0');
        return now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' +
               pad(now.getDate()) + ' ' + pad(now.getHours()) + ':' +
               pad(now.getMinutes()) + ':' + pad(now.getSeconds()) + '.' + ms;
    }

    function log() {
        var args = Array.prototype.slice.call(arguments);
        args.unshift('[' + getTimestamp() + ']');
        console.log.apply(console, args);
    }

    if (!audio) {
        log('Warning: Audio element not found on script start');
        return;
    }

    // ── Sources ─────────────────────────────────────────────────────
    // currentSource is the CFG.sources key now in the audio element.
    var currentSource = '';
    var trackSource = '';

    function sourceUrl(key, bust) {
        var src = CFG.sources[key];
        if (!src) return '';
        var url = new URL(src.url, window.location.href);
        if (bust) url.searchParams.set('_t', String(bust));
        return url.toString();
    }

    // ── Now playing (was the rcgettrack.php iframe) ─────────────────
    var trackEl = document.getElementById('track');

    function refreshTrackIframe() {
        if (!trackSource || !CFG.nowPlayingUrl) return;
        var url = new URL(CFG.nowPlayingUrl, window.location.href);
        url.searchParams.set('stream', trackSource);
        // While audio is really playing, say which page it is on: the server
        // keeps one "play" line per listening session (not one per poll).
        if (isPlayingNow() && currentSource === trackSource) {
            url.searchParams.set('page', CFG.stream);
            url.searchParams.set('on', '1');
        }
        url.searchParams.set('t', String(Date.now()));
        fetch(url.toString(), { cache: 'no-store' }).then(function (res) {
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return res.json();
        }).then(function (data) {
            var title = (data && data.title) ? data.title : 'No track information available';
            if (trackEl) trackEl.textContent = title;
            document.dispatchEvent(new CustomEvent('rcp:track', { detail: { title: title } }));
            log('Track refreshed: ' + title);
        }).catch(function (err) {
            log('Track refresh failed:', err);
        });
    }

    function setTrackSurl(key) {
        trackSource = key;
        refreshTrackIframe();
    }

    function isPlayingNow() {
        return !CFG.northTest && playbackStarted && !audio.paused && !userPaused;
    }

    // Play beacon: audio really started on this page stream and source. The
    // server writes it once per listening session; this only skips repeats.
    var lastPlayKey = '';
    var lastPlayAt = 0;
    function reportPlay() {
        if (CFG.northTest || !CFG.hitUrl || !currentSource) return;
        var key = CFG.stream + '|' + currentSource;
        if (key === lastPlayKey && Date.now() - lastPlayAt < 10 * 60000) return;
        lastPlayKey = key;
        lastPlayAt = Date.now();
        try {
            var fd = new FormData();
            fd.append('event', 'play');
            fd.append('stream', CFG.stream);
            fd.append('source', currentSource);
            if (navigator.sendBeacon) navigator.sendBeacon(CFG.hitUrl, fd);
            else fetch(CFG.hitUrl, { method: 'POST', body: fd, keepalive: true });
        } catch (e) { /* logging must never break playback */ }
    }

    // The v1 iframe reloaded itself every 60 s.
    setInterval(refreshTrackIframe, 60000);

    // ── State ───────────────────────────────────────────────────────
    var statusEl = document.getElementById('status');
    var wasStalled = false;
    var stallStartTime = 0;
    var lastResetTime = 0;
    var MIN_VISIBLE_MS = 1500;
    // Reload only after playback has been stuck this long. A mesh hop of a
    // second or two keeps the Shoutcast burst already in the element.
    var STUCK_RESET_MS = 9000;
    var hideTimeout = null;
    var recoveryLogged = false;
    var userPaused = false;
    var suppressPause = false;
    var playbackStarted = false;
    var lastAdvanceTime = 0;
    var lastAdvanceWall = Date.now();
    // An intentional feed change stops currentTime for a moment. Hold the
    // stuck-playback reload across that gap.
    var ignoreStuckUntil = 0;

    var stayAwake = stayAwakeAlwaysOn || (localStorage.getItem('stayAwake') === 'true');
    var stayAwakeBtn = document.getElementById('stayAwakeBtn');

    // If always-on mode → hide button and force enabled
    if (stayAwakeAlwaysOn) {
        if (stayAwakeBtn) stayAwakeBtn.style.display = 'none';
        stayAwake = true;
    } else if (stayAwakeBtn) {
        // Normal toggle mode
        stayAwakeBtn.textContent = stayAwake ? 'Select Stay Awake' : 'Select Allow Sleep';
        stayAwakeBtn.style.backgroundColor = stayAwake ? '#4CAF50' : '';
        stayAwakeBtn.addEventListener('click', function () {
            stayAwake = !stayAwake;
            localStorage.setItem('stayAwake', stayAwake);
            stayAwakeBtn.textContent = stayAwake ? 'Select Stay Awake' : 'Select Allow Sleep';
            stayAwakeBtn.style.backgroundColor = stayAwake ? '#4CAF50' : '';
            log('Stay Awake mode:', stayAwake ? 'ENABLED' : 'DISABLED');
            if (stayAwake) keepMediaAlive();
            else if (aliveInterval) clearInterval(aliveInterval);
        });
    }

    // Safe keep-alive: touch properties, no-op seek (no play/pause).
    // Stuck playback is handled by the watchdog below, which waits through
    // a short mesh hop instead of reloading here.
    function keepMediaAlive() {
        if (aliveInterval) clearInterval(aliveInterval);
        if (!stayAwake) return;

        aliveInterval = setInterval(function () {
            if (!audio) return;
            void audio.currentTime;
            void audio.readyState;
            void audio.buffered.length;

            log('Stay Awake heartbeat – media context kept alive (safe read-only)');
        }, 5000);
    }

    // Start keep-alive if enabled
    if (stayAwake) keepMediaAlive();

    function showReconnecting() {
        if (!statusEl) return;
        if (statusEl.hidden) {
            statusEl.hidden = false;
            stallStartTime = Date.now();
            if (hideTimeout) clearTimeout(hideTimeout);
            hideTimeout = setTimeout(hideReconnecting, 10000);
        }
    }

    function hideReconnecting() {
        if (!statusEl) return;
        if (hideTimeout) clearTimeout(hideTimeout);
        var timeShown = Date.now() - stallStartTime;
        if (timeShown >= MIN_VISIBLE_MS) {
            statusEl.hidden = true;
        } else {
            setTimeout(hideReconnecting, MIN_VISIBLE_MS - timeShown);
        }
    }

    function noteAdvance() {
        if (!audio) return;
        var t = audio.currentTime;
        if (t > lastAdvanceTime + 0.1) {
            lastAdvanceTime = t;
            lastAdvanceWall = Date.now();
        }
    }

    function forceResetAndPlay(reason) {
        if (!audio) {
            log('Audio element missing – cannot reset');
            return;
        }
        if (userPaused) {
            log('Reset skipped - user paused (' + reason + ')');
            return;
        }

        var now = Date.now();
        if (now - lastResetTime < STUCK_RESET_MS) {
            log('Reset skipped - too soon after last reset (' + reason + ')');
            return;
        }
        lastResetTime = now;
        lastAdvanceTime = 0;
        lastAdvanceWall = now;

        log('Forcing reset (' + reason + ')');
        // pause() and load() both emit pause. Ignore those so a reset is
        // not stored as the listener pressing pause.
        suppressPause = true;
        audio.pause();

        var url = currentSource ? sourceUrl(currentSource, now)
                                : new URL(audio.currentSrc || audio.src, window.location.href).toString();
        audio.removeAttribute('src');
        audio.load();
        audio.src = url;

        setTimeout(function () {
            suppressPause = false;
            if (!audio || userPaused) return;

            audio.play().catch(function (err) {
                log('Play failed after forced reset (' + reason + '):', err);
            });
        }, 800);
    }

    // True when currentTime moved. A late timer still counts: the old
    // 0.15–0.25s window treated a slow callback as a stall.
    function isAudioReallyPlaying() {
        if (!audio || audio.paused || userPaused) return Promise.resolve(false);

        var t1 = audio.currentTime;

        return new Promise(function (resolve) {
            setTimeout(function () {
                if (!audio) {
                    resolve(false);
                    return;
                }
                var advanced = audio.currentTime - t1;
                var isAdvancing = advanced > 0.05;

                log('isAudioReallyPlaying check: advanced ' + advanced.toFixed(3) + 's → ' + (isAdvancing ? 'YES' : 'NO'));
                resolve(isAdvancing);
            }, 200);
        });
    }

    // ──────────────────────────────────────────────────────────────
    // Events
    // ──────────────────────────────────────────────────────────────

    window.addEventListener('online', function () {
        log('Network reconnected – leaving the stream up');
        refreshTrackIframe();
    });

    window.addEventListener('offline', function () {
        log('Network lost');
        wasStalled = true;
        recoveryLogged = false;
        showReconnecting();
    });

    audio.addEventListener('waiting', function () {
        log('Audio waiting');
        wasStalled = true;
        recoveryLogged = false;
        showReconnecting();
    });

    audio.addEventListener('stalled', function () {
        log('Audio stalled');
        wasStalled = true;
        recoveryLogged = false;
        showReconnecting();
    });

    audio.addEventListener('error', function (e) {
        // An empty src (during a reset) also fires error; ignore it.
        if (!audio.getAttribute('src')) return;
        log('Audio error:', e);
        if (audio.error) {
            var msg = audio.error.message || '(no message)';
            if (msg && msg.trim() !== '') {
                log('Error details → code:', audio.error.code, 'message:', msg);
            } else {
                log('Error details → code:', audio.error.code, '(message suppressed by browser privacy settings)');
            }
        }
        wasStalled = true;
        recoveryLogged = false;
        showReconnecting();

        forceResetAndPlay('error event');
    });

    audio.addEventListener('pause', function () {
        if (suppressPause) return;
        if (!navigator.onLine || wasStalled) {
            log('Pause during stall – recovery stays armed');
            return;
        }
        // v1: LiteSpeed killed the proxy after 3600s, the burst played out
        // and the element paused with `ended` set straight after. A listener
        // pause leaves `ended` false. Kept for an origin that closes.
        setTimeout(function () {
            if (!audio || suppressPause || audio.ended || !audio.paused) return;
            if (!navigator.onLine || wasStalled) return;
            userPaused = true;
            hideStreamLoading();
            log('User pause – recovery suspended');
        }, 50);
    });

    audio.addEventListener('ended', function () {
        log('Stream ended – starting it again');
        wasStalled = true;
        recoveryLogged = false;
        showReconnecting();
        forceResetAndPlay('stream ended');
    });

    function showStreamLoading(message) {
        var box = document.getElementById('stream-loading');
        var label = document.getElementById('stream-loading-label');
        var bar = document.getElementById('stream-loading-bar');
        if (label && message) label.textContent = message;
        if (bar) bar.style.animationPlayState = 'running';
        if (box) box.hidden = false;
    }

    function hideStreamLoading() {
        var box = document.getElementById('stream-loading');
        if (box) box.hidden = true;
    }

    audio.addEventListener('loadstart', function () {
        if (!userPaused && audio.getAttribute('src')) showStreamLoading('Loading stream…');
    });

    audio.addEventListener('play', function () {
        userPaused = false;
    });

    audio.addEventListener('playing', function () {
        playbackStarted = true;
        reportPlay();
        hideStreamLoading();
        noteAdvance();
        if (wasStalled) {
            log('Recovery via playing');
            wasStalled = false;
            hideReconnecting();
            refreshTrackIframe();
        }
    });

    // Autoplay can be blocked while the element stays paused. Say so instead of
    // leaving the bar moving. A stream that is still buffering is not paused.
    function armAutoplayHint() {
        setTimeout(function () {
            if (!audio || playbackStarted || userPaused || !audio.paused) return;
            var label = document.getElementById('stream-loading-label');
            var bar = document.getElementById('stream-loading-bar');
            if (label) label.textContent = 'Press play to start the stream.';
            if (bar) bar.style.animationPlayState = 'paused';
        }, 3000);
    }

    audio.addEventListener('timeupdate', function () {
        noteAdvance();
        if (wasStalled && audio.currentTime > 0 && !recoveryLogged) {
            log('Recovery via timeupdate');
            wasStalled = false;
            recoveryLogged = true;
            hideReconnecting();
            refreshTrackIframe();
        }
    });

    // Tab wake-up recovery – safe, defensive
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') {
            log('Tab became visible – checking playback');

            if (userPaused) {
                log('User paused – leaving playback alone');
                return;
            }

            isAudioReallyPlaying().then(function (reallyPlaying) {
                if (reallyPlaying) {
                    log('Audio is ACTUALLY playing – no action needed');
                    refreshTrackIframe();
                    return;
                }

                log('Playback not advancing – nudging play()');
                var playPromise = audio.play();
                if (playPromise !== undefined) {
                    playPromise.catch(function (err) { log('Nudge play failed:', err); });
                }
            });
        }
    });

    // Reload only when time has stopped while the listener still expects audio.
    setInterval(function () {
        if (!audio || userPaused || !navigator.onLine) return;
        if (Date.now() < ignoreStuckUntil) return;
        if (!playbackStarted && !wasStalled) return;

        noteAdvance();
        var stuckMs = Date.now() - lastAdvanceWall;
        if (stuckMs < STUCK_RESET_MS) return;
        if (Date.now() - lastResetTime < STUCK_RESET_MS) return;

        log('Playback stuck for ' + (stuckMs / 1000).toFixed(1) + 's, paused:', audio.paused);
        forceResetAndPlay('playback stuck');
    }, 2000);

    // ── North ──────────────────────────────────────────────────────
    // Peak louder than -40 dB means the stand-in is a programme, not the idle carrier.
    var NORTH_ON_AIR_PEAK = 0.01;

    function holdRecoveryForSwitch() {
        ignoreStuckUntil = Date.now() + STUCK_RESET_MS;
        lastAdvanceWall = Date.now();
        lastAdvanceTime = 0;
    }

    // Every source is checked by the server against its stream headers
    // (icy-name, icy-br) before it is played. A wrong URL on
    // stream.radiocaroline.net plays the main stream without an error.
    var verified = {};
    var retryTimer = null;
    var wantedSource = '';

    function verifySource(key) {
        if (verified[key]) return verified[key];
        var url = new URL(CFG.checkUrl, window.location.href);
        url.searchParams.set('source', key);
        verified[key] = fetch(url.toString(), { cache: 'no-store' }).then(function (res) {
            return res.json();
        }).then(function (d) {
            if (!d || !d.ok) {
                delete verified[key];
                return { ok: false, error: (d && d.error) || 'check failed' };
            }
            return d;
        }, function (err) {
            delete verified[key];
            return { ok: false, error: String(err) };
        });
        return verified[key];
    }

    function showSourceError(text) {
        var el = document.getElementById('stream-error');
        if (!el) return;
        el.textContent = text || '';
        el.hidden = !text;
    }

    // Was playProxyKey(): check a source, then put it in the element and play it.
    function playProxyKey(key) {
        if (!audio || !CFG.sources[key]) return;
        if (currentSource === key && audio.getAttribute('src')) return;
        wantedSource = key;
        if (retryTimer) { clearTimeout(retryTimer); retryTimer = null; }
        verifySource(key).then(function (d) {
            if (wantedSource !== key) return;
            if (!d.ok) {
                log('Source check failed for ' + key + ':', d.error);
                showSourceError('This stream could not be checked (' + d.error + '). Trying again shortly.');
                retryTimer = setTimeout(function () { if (wantedSource === key) playProxyKey(key); }, 15000);
                return;
            }
            showSourceError('');
            playCheckedSource(key);
        });
    }

    function playCheckedSource(key) {
        suppressPause = true;
        holdRecoveryForSwitch();
        currentSource = key;
        audio.src = sourceUrl(key, Date.now());
        document.dispatchEvent(new CustomEvent('rcp:source', { detail: { source: key } }));
        var playPromise = audio.play();
        if (playPromise !== undefined) {
            playPromise.catch(function (err) { log('Play failed:', err); });
        }
        setTimeout(function () { suppressPause = false; }, 800);
    }

    function setPlayerTitle(text) {
        var el = document.getElementById('player-title');
        if (el) el.textContent = text;
    }

    // The server reads a short sample of the North stream (cached, so this is
    // not one upstream read per listener) and the browser measures its level.
    function readNorthProbe(feed) {
        var url = new URL(CFG.northProbeUrl, window.location.href);
        if (feed && feed !== 'north') url.searchParams.set('feed', feed);   // test page only
        url.searchParams.set('_t', String(Date.now()));
        return fetch(url.toString(), { cache: 'no-store' }).then(function (res) {
            if (!res.ok) throw new Error('Probe failed (' + res.status + ')');
            return res.arrayBuffer();
        }).then(function (buf) {
            if (buf.byteLength < 8192) throw new Error('Probe was too short');
            var Ctx = window.AudioContext || window.webkitAudioContext;
            var ctx = new Ctx();
            return new Promise(function (resolve, reject) {
                ctx.decodeAudioData(buf.slice(0), resolve, reject);
            }).then(function (decoded) {
                var peak = 0;
                for (var ch = 0; ch < decoded.numberOfChannels; ch++) {
                    var samples = decoded.getChannelData(ch);
                    for (var i = 0; i < samples.length; i += 32) {
                        var amp = Math.abs(samples[i]);
                        if (amp > peak) peak = amp;
                    }
                }
                if (ctx.close) ctx.close();
                return {
                    peak: peak,
                    db: 20 * Math.log10(peak || 1e-8),
                    duration: decoded.duration
                };
            }, function (err) {
                if (ctx.close) ctx.close();
                throw err;
            });
        });
    }

    function applyNorthLevel(level) {
        var loud = level.peak >= NORTH_ON_AIR_PEAK;
        var dbText = (level.db === -Infinity ? '-inf' : level.db.toFixed(1));
        var northStatusEl = document.getElementById('north-status');
        if (loud) {
            playProxyKey('north');
            setTrackSurl('north');
            setPlayerTitle(CFG.northTitle);
            if (northStatusEl) northStatusEl.textContent = '';
        } else {
            playProxyKey('quiet');
            setTrackSurl('quiet');
            setPlayerTitle(CFG.scheduleTitle);
            if (northStatusEl) {
                northStatusEl.textContent = 'North is silent (' + dbText + ' dB). Playing ' + CFG.sources.quiet.label + '.';
            }
        }
        log('North probe', dbText, loud ? 'on air' : 'silent');
        document.dispatchEvent(new CustomEvent('rcp:northlevel', { detail: { feed: 'north', level: level, loud: loud } }));
        return loud;
    }

    // ── Start ──────────────────────────────────────────────────────
    function start() {
        showStreamLoading('Loading stream…');
        armAutoplayHint();
        if (CFG.stream === 'north') {
            // v1 started the quiet feed and let the probe replace it.
            readNorthProbe().then(applyNorthLevel).catch(function (err) {
                log('North probe failed:', err);
                playProxyKey('quiet');
                setTrackSurl('quiet');
                setPlayerTitle(CFG.scheduleTitle);
            });
        } else {
            playProxyKey(CFG.stream);
            setTrackSurl(CFG.stream);
        }
    }

    // Exposed for the page script (stream picker, Media Session).
    window.RCP = {
        cfg: CFG,
        log: log,
        audio: audio,
        start: start,
        playProxyKey: playProxyKey,
        setTrackSurl: setTrackSurl,
        setPlayerTitle: setPlayerTitle,
        readNorthProbe: readNorthProbe,
        applyNorthLevel: applyNorthLevel,
        onAirPeak: NORTH_ON_AIR_PEAK,
        refreshTrack: refreshTrackIframe,
        currentSource: function () { return currentSource; },
        verifySource: verifySource,
        isUserPaused: function () { return userPaused; },
        setUserPaused: function (v) { userPaused = !!v; }
    };
})();
