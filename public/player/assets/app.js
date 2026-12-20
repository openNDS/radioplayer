/*
 * Radio Caroline Player v2 - page behaviour: stream picker, play button,
 * clock, Media Session, periodic North re-check. The recovery logic lives
 * in player.js (window.RCP).
 * Copyright (C) BlueWave Projects and Services 2017-2026
 */
(function () {
    'use strict';
    document.documentElement.classList.add('js');
    var R = window.RCP;
    if (!R) return;
    var CFG = R.cfg;

    // Tell the server the page's scripts ran, so the page view counts as a
    // browser visit (views never confirmed go to the bots log). Once per
    // page, including a tab restored from the browser's cache.
    function confirmView() {
        if (CFG.northTest || !CFG.hitUrl) return;   // the test page is never logged
        try {
            var fd = new FormData();
            fd.append('event', 'js');
            fd.append('stream', CFG.stream);
            if (navigator.sendBeacon) navigator.sendBeacon(CFG.hitUrl, fd);
            else fetch(CFG.hitUrl, { method: 'POST', body: fd, keepalive: true });
        } catch (e) { /* logging must never break playback */ }
    }
    confirmView();
    window.addEventListener('pageshow', function (e) { if (e.persisted) confirmView(); });
    var audio = R.audio;
    var log = R.log;

    var playBtn = document.getElementById('playBtn');
    var volWrap = document.getElementById('volume-wrap');
    var vol = document.getElementById('volume');
    var onair = document.getElementById('onair');
    var stateEl = document.getElementById('logline-state');
    var stationEl = document.getElementById('logline-station');
    var trackTitle = '';

    log('Radio Caroline Player', CFG.version);

    // ── Clock (UK time) ──────────────────────────────────────────
    var clk = document.getElementById('digiclk');
    function clock() {
        if (!clk) return;
        try {
            clk.textContent = new Date().toLocaleTimeString('en-GB', { timeZone: 'Europe/London' });
        } catch (e) {
            clk.textContent = new Date().toLocaleTimeString();
        }
    }
    clock();
    setInterval(clock, 1000);

    // ── Play button and volume ───────────────────────────────────
    function syncButton() {
        if (!playBtn) return;
        var playing = !audio.paused;
        playBtn.classList.toggle('is-playing', playing);
        playBtn.setAttribute('aria-label', playing ? 'Pause' : 'Play');
        if ('mediaSession' in navigator) {
            navigator.mediaSession.playbackState = playing ? 'playing' : 'paused';
        }
    }
    if (playBtn) {
        playBtn.hidden = false;
        playBtn.addEventListener('click', function () {
            if (audio.paused) {
                if (!audio.getAttribute('src')) { R.start(); return; }
                audio.play().catch(function (err) { log('Play failed:', err); });
            } else {
                audio.pause();
            }
        });
    }
    ['play', 'playing', 'pause', 'ended', 'emptied'].forEach(function (ev) {
        audio.addEventListener(ev, syncButton);
    });

    if (vol && volWrap) {
        var saved = parseFloat(localStorage.getItem('rcpVolume'));
        if (!isNaN(saved)) { audio.volume = saved; vol.value = saved; }
        // iOS ignores element volume; only show the slider where it works.
        var before = audio.volume;
        audio.volume = before === 1 ? 0.99 : before;
        var works = Math.abs(audio.volume - (before === 1 ? 0.99 : before)) < 0.001;
        audio.volume = before;
        if (works) {
            volWrap.hidden = false;
            vol.addEventListener('input', function () {
                audio.volume = parseFloat(vol.value);
                localStorage.setItem('rcpVolume', vol.value);
            });
        }
    }

    // ── Status line ──────────────────────────────────────────────
    function updateLogline() {
        var src = R.currentSource();
        var st = CFG.streams[CFG.stream];
        var state = 'TUNING';
        if (src) {
            // On North anything but the main-channel fallback is on air (the
            // test page can play Flashback as a stand-in North feed).
            if (CFG.stream === 'north') state = src === 'quiet' ? 'NORTH SILENT' : 'ON AIR';
            else state = 'LIVE';
        }
        if (stateEl) stateEl.textContent = state;
        if (stationEl) {
            stationEl.textContent = (CFG.stream === 'north' && src === 'quiet')
                ? 'MAIN CHANNEL' : st.tab.toUpperCase();
        }
        updateOnair();
    }
    // The masthead dot: green while the chosen stream is really playing
    // (Main, Flashback, North on air); red while the North tab is playing the
    // main channel because North is silent; dim while tuning or paused.
    function updateOnair() {
        if (!onair) return;
        var src = R.currentSource();
        var playing = !!src && !audio.paused && !audio.ended && audio.readyState > 2;
        var fallback = playing && CFG.stream === 'north' && src === 'quiet';
        onair.classList.toggle('is-live', playing && !fallback);
        onair.classList.toggle('is-fallback', fallback);
    }
    ['playing', 'pause', 'ended', 'emptied', 'waiting', 'stalled', 'canplay'].forEach(function (ev) {
        audio.addEventListener(ev, updateOnair);
    });
    document.addEventListener('rcp:source', function () { updateLogline(); updateMediaSession(); });

    // ── Media Session (lock screen and notification controls) ─────
    function updateMediaSession() {
        if (!('mediaSession' in navigator) || !window.MediaMetadata) return;
        var st = CFG.streams[CFG.stream];
        var src = R.currentSource();
        var artist = (CFG.stream === 'north' && src === 'quiet') ? 'Radio Caroline (North is silent)' : st.name;
        var art = new URL(st.banner, window.location.href).toString();
        navigator.mediaSession.metadata = new MediaMetadata({
            title: trackTitle || st.name,
            artist: artist,
            album: 'OnboardWiFi · Radio Caroline Player',
            artwork: [{ src: art, sizes: st.size[0] + 'x' + st.size[1], type: 'image/jpeg' }]
        });
    }
    document.addEventListener('rcp:track', function (e) {
        trackTitle = e.detail && e.detail.title && e.detail.title !== 'No track information available' ? e.detail.title : '';
        updateMediaSession();
    });

    var order = Object.keys(CFG.streams);
    function cycle(step) {
        var i = order.indexOf(CFG.stream);
        switchStream(order[(i + step + order.length) % order.length], true);
    }
    if ('mediaSession' in navigator) {
        var ms = navigator.mediaSession;
        var set = function (action, fn) { try { ms.setActionHandler(action, fn); } catch (e) { /* unsupported */ } };
        set('play', function () {
            if (!audio.getAttribute('src')) { R.start(); return; }
            audio.play().catch(function (err) { log('Play failed:', err); });
        });
        set('pause', function () { audio.pause(); });
        set('stop', function () { audio.pause(); });
        set('previoustrack', function () { cycle(-1); });
        set('nexttrack', function () { cycle(1); });
    }

    // ── Stream picker ────────────────────────────────────────────
    var links = document.querySelectorAll('.streams a[data-stream]');
    var banner = document.getElementById('banner');
    var bannerWebp = document.getElementById('banner-webp');
    var stationName = document.getElementById('station-name');
    var northStatus = document.getElementById('north-status');
    var trackEl = document.getElementById('track');
    var playerEl = document.getElementById('player');
    // Without JavaScript North plays the main channel, so the page is served
    // with the schedule line; with it, say we are checking until the probe answers.
    if (CFG.stream === 'north' && !R.currentSource()) R.setPlayerTitle('Checking whether North is on air…');

    function updateChrome(key) {
        var st = CFG.streams[key];
        if (playerEl) playerEl.setAttribute('data-stream', key);
        if (onair) onair.classList.remove('is-live', 'is-fallback');   // tuning until the new stream plays
        links.forEach(function (a) {
            if (a.getAttribute('data-stream') === key) a.setAttribute('aria-current', 'page');
            else a.removeAttribute('aria-current');
        });
        if (bannerWebp) bannerWebp.srcset = st.bannerWebp;
        if (banner) {
            banner.src = st.banner;
            banner.width = st.size[0];
            banner.height = st.size[1];
            banner.alt = st.alt;
        }
        if (stationName) stationName.textContent = st.name;
        if (northStatus) northStatus.textContent = '';
        if (trackEl) trackEl.textContent = '…';
        trackTitle = '';
        document.title = st.title + ' · Radio Caroline Player';
        R.setPlayerTitle(key === 'north' ? 'Checking whether North is on air…' : st.title + ' Player');
        var canon = document.querySelector('link[rel="canonical"]');
        if (canon) canon.href = new URL('?stream=' + key, canon.href).toString();
    }

    function logHit(key) {
        if (CFG.northTest) return;   // the test page is never logged
        try {
            var fd = new FormData();
            fd.append('stream', key);
            if (navigator.sendBeacon) navigator.sendBeacon(CFG.hitUrl, fd);
            else fetch(CFG.hitUrl, { method: 'POST', body: fd, keepalive: true });
        } catch (e) { /* logging must never break playback */ }
    }

    function switchStream(key, push) {
        if (!CFG.streams[key] || key === CFG.stream) return;
        log('Stream change:', CFG.stream, '→', key);
        CFG.stream = key;
        northVotes = [];
        updateChrome(key);
        updateLogline();
        if (push) history.pushState({ stream: key }, '', '?stream=' + key);
        logHit(key);
        R.start();
    }

    links.forEach(function (a) {
        a.addEventListener('click', function (e) {
            if (CFG.northTest) return;   // test page: plain links, a normal page load
            if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
            e.preventDefault();
            switchStream(a.getAttribute('data-stream'), true);
        });
    });
    window.addEventListener('popstate', function () {
        var key = new URL(window.location.href).searchParams.get('stream') || 'north';
        switchStream(CFG.streams[key] ? key : 'north', false);
    });

    // ── North re-check every 5 minutes ───────────────────────────
    // Switch between North and the main channel only after two probes in
    // a row disagree with what is playing.
    var northVotes = [];
    function recheckNorth() {
        if (CFG.stream !== 'north' || CFG.northTest || R.isUserPaused()) return;
        var src = R.currentSource();
        if (src !== 'north' && src !== 'quiet') return;
        R.readNorthProbe().then(function (level) {
            if (CFG.stream !== 'north') return;
            var loud = level.peak >= 0.01;
            var playingLoud = R.currentSource() === 'north';
            if (loud === playingLoud) { northVotes = []; return; }
            northVotes.push(loud);
            log('North re-check: ' + (loud ? 'on air' : 'silent') + ' (' + northVotes.length + '/2)');
            if (northVotes.length >= 2 && northVotes[northVotes.length - 1] === northVotes[northVotes.length - 2]) {
                northVotes = [];
                R.applyNorthLevel(level);
            }
        }).catch(function (err) {
            log('North re-check failed:', err);
        });
    }
    setInterval(recheckNorth, CFG.recheckMs || 300000);

    updateLogline();
    R.start();
})();
