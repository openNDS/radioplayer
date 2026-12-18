<?php
// Radio Caroline Player v2 - configuration.
// Copyright (C) BlueWave Projects and Services 2017-2026
//
// Shoutcast sends browsers (a "Mozilla" user agent) its HTML status page
// for /mount/; the ";stream.mp3" suffix asks for the audio itself.
//
// Every source is checked against its stream headers (icy-name, icy-br)
// before the page uses it. stream.radiocaroline.net plays the main stream
// for any path it does not know, so a wrong path would otherwise play the
// wrong station without any error.

// The player's version: the ONE place it is set. 2.0.0beta on v2 now;
// 2.0.0 at release; 2.0.1beta on the 2.0.1beta branch. deploy.sh adds the
// commit hash (player/VERSION), so the footer reads e.g. "2.0.0beta (3efbefa)".
const RCP_RELEASE = '2.0.2beta';

if (!defined('RCP')) { http_response_code(403); exit; }

const RCP_CANONICAL = 'https://onboard-wifi.net/player/';
const RCP_HOST      = 'onboard-wifi.net';

// Audio sources. 'expect_name' must equal the icy-name header exactly.
const RCP_SOURCES = [
    'north' => [
        'url'         => 'https://stream.radiocaroline.net/north/;stream.mp3',
        'meta'        => 'https://stream.radiocaroline.net/north/currentsong?sid=1',
        'expect_name' => 'Radio Caroline North',
        'expect_br'   => 128,
        'label'       => 'Radio Caroline North',
    ],
    // North is silent between its broadcasts: play the main channel instead.
    'quiet' => [
        'url'         => 'https://stream.radiocaroline.net/rc128/;stream.mp3',
        'meta'        => 'https://stream.radiocaroline.net/rc128/currentsong?sid=1',
        'expect_name' => 'Radio Caroline',
        'expect_br'   => 128,
        'label'       => 'the Radio Caroline main channel',
    ],
    'main' => [
        'url'         => 'https://stream.radiocaroline.net/rc128/;stream.mp3',
        'meta'        => 'https://stream.radiocaroline.net/rc128/currentsong?sid=1',
        'expect_name' => 'Radio Caroline',
        'expect_br'   => 128,
        'label'       => 'Radio Caroline',
    ],
    'flashback' => [
        'url'         => 'https://stream.radiocaroline.net/fb128/;stream.mp3',
        'meta'        => 'https://stream.radiocaroline.net/fb128/currentsong?sid=1',
        'expect_name' => 'Radio Caroline Flashback',
        'expect_br'   => 128,
        'label'       => 'Radio Caroline Flashback',
    ],
];

// Page streams (the ?stream= values). 'alt' is the banner's alternative text.
const RCP_STREAMS = [
    'north' => [
        'tab'    => 'North',
        'name'   => 'Radio Caroline North',
        'title'  => 'Radio Caroline North',
        'banner' => 'mvcaroline',
        'alt'    => 'MV Caroline, Radio Caroline North, at anchor off the Isle of Man. Image created by Webby (Grok Bot)',
        'source' => 'north',   // chosen by the level probe: north or quiet
    ],
    'main' => [
        'tab'    => 'Main',
        'name'   => 'Radio Caroline',
        'title'  => 'Radio Caroline',
        'banner' => 'ross-on-mooring',
        'alt'    => 'MV Ross Revenge, Radio Caroline, at anchor. Image created by Webby (Grok Bot)',
        'source' => 'main',
    ],
    'flashback' => [
        'tab'    => 'Flashback',
        'name'   => 'Radio Caroline Flashback',
        'title'  => 'Radio Caroline Flashback',
        'banner' => 'flashback',
        'alt'    => 'Mi Amigo, Radio Caroline, at anchor in the North Sea. Image created by Webby (Grok Bot)',
        'source' => 'flashback',
    ],
];
const RCP_DEFAULT_STREAM = 'north';

const RCP_NORTH_TITLE    = 'Radio Caroline North Player';
const RCP_SCHEDULE_TITLE = 'See Schedule for next Caroline North programmes';

// Caching (seconds)
const RCP_NOWPLAYING_TTL = 20;
const RCP_PROBE_TTL      = 60;
const RCP_CHECK_TTL      = 600;
const RCP_PROBE_BYTES    = 65536;

// Visitor log: monthly files, kept this many months besides the current one.
const RCP_LOG_KEEP_MONTHS = 3;
// A listening session ends after this many quiet seconds (see rcp_log_play).
const RCP_LISTEN_GAP = 1800;
// A page view not confirmed by the page's script within this many seconds
// is moved to the bots log as "view, nojs".
const RCP_VIEW_CONFIRM = 600;
