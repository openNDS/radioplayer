/* North test mode (/player/?north=test), ported from v1's ?north=test page.
   Loaded only on the test page. Use North runs the normal level check;
   Use Flashback checks and plays Flashback as a stand-in on-air North feed;
   Open North anyway plays the North feed with no check. */
(function () {
    'use strict';
    var R = window.RCP;
    if (!R || !R.cfg.northTest) return;
    var CFG = R.cfg, audio = R.audio;
    var $ = function (id) { return document.getElementById(id); };
    var btn = { north: $('north-test-real'), flashback: $('north-test-flashback'), force: $('north-test-force') };
    var levelEl = $('north-test-level'), feedEl = $('north-test-feed'), resultEl = $('north-test-result');
    var northStatus = $('north-status');
    var choice = 'north';      // which feed the level reading follows
    var generation = 0;

    var MOUNTS = { north: 'north', quiet: 'rc128', main: 'rc128', flashback: 'fb128' };
    var NAMES = { north: 'North feed', quiet: 'main channel (North fallback)', flashback: 'Flashback (stand-in for North)' };

    function dbText(level) { return level.db === -Infinity ? '-inf dB' : level.db.toFixed(1) + ' dB'; }
    function mark(which) {
        Object.keys(btn).forEach(function (k) { if (btn[k]) btn[k].setAttribute('aria-pressed', String(k === which)); });
    }
    function showLevel(feed, level, loud) {
        if (!levelEl) return;
        levelEl.textContent = (feed === 'flashback' ? 'Flashback' : 'North') + ': ' + dbText(level) +
            ' (peak ' + level.peak.toFixed(3) + ', on-air threshold ' + R.onAirPeak + ') — ' +
            (loud ? 'on air' : 'silent') + ', read ' + new Date().toLocaleTimeString('en-GB', { timeZone: 'Europe/London' }) + ' UK';
    }
    function showFeed() {
        if (!feedEl) return;
        var src = R.currentSource();
        if (!src) { feedEl.textContent = 'nothing yet'; return; }
        feedEl.textContent = (NAMES[src] || src) + ' · /' + (MOUNTS[src] || src) + '/ · ' +
            (audio.paused ? 'paused' : (audio.readyState > 2 ? 'playing' : 'buffering'));
    }
    document.addEventListener('rcp:source', showFeed);
    ['playing', 'pause', 'waiting', 'emptied', 'canplay'].forEach(function (ev) { audio.addEventListener(ev, showFeed); });

    // The normal start-up check (player.js) reports its reading here too.
    document.addEventListener('rcp:northlevel', function (e) {
        if (choice !== 'north') return;
        var d = e.detail;
        showLevel('north', d.level, d.loud);
        if (resultEl) resultEl.textContent = d.loud
            ? 'North is on air (' + dbText(d.level) + '). Playing the North feed.'
            : 'North is silent (' + dbText(d.level) + '). Playing the main channel.';
    });

    function useNorth() {
        choice = 'north'; mark('north'); var g = ++generation;
        if (resultEl) resultEl.textContent = 'Listening to the North stream…';
        R.readNorthProbe().then(function (level) {
            if (g === generation) R.applyNorthLevel(level);   // fires rcp:northlevel
        }).catch(fail(g));
    }

    function useFlashback() {
        choice = 'flashback'; mark('flashback'); var g = ++generation;
        if (resultEl) resultEl.textContent = 'Listening to Flashback…';
        R.readNorthProbe('flashback').then(function (level) {
            if (g !== generation) return;
            var loud = level.peak >= R.onAirPeak;
            showLevel('flashback', level, loud);
            if (loud) {
                R.playProxyKey('flashback');
                R.setTrackSurl('flashback');
                R.setPlayerTitle(CFG.northTitle);
                if (northStatus) northStatus.textContent = '';
                if (resultEl) resultEl.textContent = 'Flashback is on air (' + dbText(level) + '). Playing it as North.';
            } else {
                R.playProxyKey('quiet');
                R.setTrackSurl('quiet');
                R.setPlayerTitle(CFG.scheduleTitle);
                if (resultEl) resultEl.textContent = 'Flashback is silent (' + dbText(level) + '). Playing the main channel.';
            }
            R.log('North test: Flashback', dbText(level), loud ? 'on air' : 'silent');
        }).catch(fail(g));
    }

    function openNorthAnyway() {
        choice = 'force'; mark('force'); generation++;
        R.playProxyKey('north');
        R.setTrackSurl('north');
        R.setPlayerTitle(CFG.northTitle);
        if (northStatus) northStatus.textContent = '';
        if (resultEl) resultEl.textContent = 'Opened the North feed without a level check.';
        R.log('North test: forced the North feed');
        readout();
    }

    function fail(g) {
        return function (err) {
            if (g !== generation) return;
            R.log('North test probe failed:', err);
            if (resultEl) resultEl.textContent = 'Level check failed: ' + (err && err.message ? err.message : err);
        };
    }

    // Live reading: re-read the level of the followed feed every 30 s for
    // display only (the server refreshes its sample once a minute).
    function readout() {
        var feed = choice === 'flashback' ? 'flashback' : 'north';
        R.readNorthProbe(feed).then(function (level) {
            showLevel(feed, level, level.peak >= R.onAirPeak);
        }).catch(function (err) { if (levelEl) levelEl.textContent = 'reading failed: ' + (err && err.message ? err.message : err); });
    }
    setInterval(readout, 30000);

    if (btn.north) btn.north.addEventListener('click', useNorth);
    if (btn.flashback) btn.flashback.addEventListener('click', useFlashback);
    if (btn.force) btn.force.addEventListener('click', openNorthAnyway);
    mark('north');
    showFeed();
})();
