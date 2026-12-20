# Radio Player

A resilient web player for live internet radio streams, by BlueWave Projects and Services. Author and maintainer: Rob White.

The player was developed with testing generic player ideas in mind, and uses the Radio Caroline streams as a working example. A generic version, configurable for other stations and streams, will be released in the future.

> **This is NOT an official Radio Caroline player.** It is an independent project and is not affiliated with, endorsed by or connected to Radio Caroline. The Radio Caroline name, logos, photographs and audio streams belong to their respective owners. Other names and marks belong to their owners.

The live working example runs at https://onboard-wifi.net/player/.

## Features

- Plays HTTPS audio streams directly in the browser, with no proxy.
- Recovers automatically from stalls, dropped connections and network changes, which matters on boats, campsites and patchy mobile links.
- Several streams to choose from (in the working example: North, Main and Flashback), switchable on the page without a reload.
- Checks each stream's identity from its stream headers before playing, so a wrong or missing stream is not played silently.
- For a stream that is only on air at times (North in the working example), the player checks the signal level and plays a fallback stream while it is silent, re-checking every few minutes.
- Shows the current track ("now playing"), a UK clock, and the on-air or fallback state.
- Media Session support for lock-screen and notification controls, and an optional stay-awake mode.
- Works without JavaScript through a plain audio control (with limited features).
- A test mode for the on-air/silent switching (`?north=test` in the working example). It is not logged and is marked `noindex`.
- Security headers and a strict Content-Security-Policy for the player folder.
- A visitor log kept outside the web root (see below). No cookies are used.

## Requirements

- A web server with PHP 8.0 or later (developed and tested with PHP 8.2) and Apache-style `.htaccess` support.
- PHP with the OpenSSL/stream wrappers able to reach the audio streams over HTTPS.
- A writable data folder outside the web root, for the cache and the logs.
- Streams served over HTTPS; browsers block plain HTTP audio on an HTTPS page.

## Layout

| Path | What |
|---|---|
| `public/player/index.php` | the page; `?stream=` chooses the stream |
| `public/player/config.php` | configuration: streams, sources, version |
| `public/player/assets/player.js` | playback, recovery and watchdog logic |
| `public/player/assets/app.js` | stream picker, play button, clock, Media Session, periodic re-check |
| `public/player/nowplaying.php` | now playing as JSON, cached for a few seconds |
| `public/player/north-probe.php` | short audio sample used for the on-air level check, cached and shared |
| `public/player/stream-check.php` | checks a source by its stream headers, cached |
| `public/player/hit.php` | receives the page's logging beacons (script ran, stream change, play) |
| `public/player/lib/common.php` | cache, stream check, logging |
| `deploy.sh` | deployment helper (dry run by default) |
| `deploy/robots/robots.txt` | robots.txt for the site hosting the player |
| `tools/make-images.py` | builds the banner images and the faded background |
| `images/` | the ship pictures the banner images are made from |

## Installation

1. Copy the contents of `public/player/` to a `player/` folder in the site's document root, for example `<site-docroot>/player/`.
2. Make sure the data folder can be created or written outside the document root. By default it is `<site-docroot>/../../<data-folder>`; set the environment variable `RCP_DATA_DIR` to use another location.
3. Edit `config.php` (see Configuration).
4. Serve the site over HTTPS.
5. Optionally install the robots.txt (see Deployment).

### Local test

    cd public && RCP_DATA_DIR=/tmp/rcp-data php -S 127.0.0.1:8099
    # open http://127.0.0.1:8099/player/

## Configuration

All settings are in `public/player/config.php`:

| Setting | Meaning |
|---|---|
| `RCP_RELEASE` | the version shown in the footer; the only place the version is set |
| `RCP_CANONICAL`, `RCP_HOST` | canonical player URL and host name (www and plain HTTP are redirected there) |
| `RCP_SOURCES` | audio sources: URL, metadata URL, expected `icy-name` and `icy-br`, label |
| `RCP_STREAMS` | the streams offered on the page, their names, banner and source |
| `RCP_DEFAULT_STREAM` | stream used when none is chosen |
| cache times | how long now-playing, probe and stream-check results are cached |
| `RCP_LOG_KEEP_MONTHS` | how many months of logs are kept (3) |
| `RCP_LISTEN_GAP` | quiet time after which a listening session ends (1800 s) |
| `RCP_VIEW_CONFIRM` | time allowed for the page script to confirm a page view (600 s) |

The deployment helper reads the server details from environment variables, so no host details need to be stored in the repository:

| Variable | Meaning |
|---|---|
| `REMOTE` | SSH target, `<user>@<host>` |
| `SSH_KEY` | path to the SSH private key |
| `SSH_PORT` | SSH port (default 22) |

## Logging

The player keeps monthly log files in the data folder outside the web root: `visits-YYYY-MM.log` for browsers and `bots-YYYY-MM.log` for automated clients. Files are append-only, and files older than `RCP_LOG_KEEP_MONTHS` months are removed when a new month starts. Each line is comma-space separated:

    date, user agent, IP, stream, view           page view by a browser whose scripts ran
    date, user agent, IP, stream, switch         stream changed on the page
    date, user agent, IP, stream, play, feed     audio really playing
    date, user agent, IP, stream, view, nojs     (bots log) page view whose scripts never ran

- The first four fields have been the same since the first version, so older log readers keep working. Lines written before version 2.0.1 have only those four.
- `feed` is what the listener actually hears: the chosen stream, or, for a stream that is silent at times, that stream live or its fallback.
- **Page views** from a browser are held briefly until the page's script confirms that it ran. The confirmed view is then written with the time of the page load. A view that is not confirmed within `RCP_VIEW_CONFIRM` seconds (for example a crawler or scanner using a browser name, or a browser with JavaScript off) is moved to the bots log as `view, nojs`. This is done by later requests, so the move can happen a little after the time limit.
- **HEAD requests** never run the page, so they are written to the bots log as `view`.
- **Declared bots**, link previewers and non-browser clients are written to the bots log straight away, so nothing is dropped but the visitor log is not swamped.
- **Plays**: a `play` line is written once per listening session, from a beacon when audio starts and from the once-a-minute now-playing poll while audio plays. A restored tab or a changed address is counted, and a change of feed shows up, but continuous listening adds nothing until it has been quiet for `RCP_LISTEN_GAP` seconds.
- A tab restored from the browser's cache confirms itself again and is logged as a view.
- No cookies are used. The logs contain IP addresses and user agents; the site operator is responsible for handling them in line with applicable privacy law and for saying so in a privacy notice.

## Deployment

`deploy.sh` copies the player to the server over SSH. It is a dry run unless `--go` is given, backs up every file it overwrites, and never deletes anything.

    REMOTE=<user>@<host> SSH_KEY=<path-to-key> ./deploy.sh          # dry run
    REMOTE=<user>@<host> SSH_KEY=<path-to-key> ./deploy.sh --go     # deploy into player/

Other steps, each a dry run without `--go`:

    ./deploy.sh --robots [--go]          # install the site's robots.txt
    ./deploy.sh --go-live [--go]         # point the site's front page at /player/
    ./deploy.sh --redirect-old [--go]    # 301 old player page addresses to /player/
    ./deploy.sh --rollback [STAMP] [--go]  # restore files from a backup

`deploy.sh` writes the commit hash to `player/VERSION`, and the footer shows the version and hash, for example `2.0.2beta (abc1234)`.

### robots.txt

`deploy/robots/robots.txt` allows the player page and asks crawlers not to fetch the player's background endpoints (now playing, level probe, stream check, logging beacon), the code folder and the test page.

## Version

The version is set only in `RCP_RELEASE` in `public/player/config.php`. Work happens on a `<version>beta` branch, and releases are tagged `v<version>`.

## Images

The three ship pictures (North, Main and the faded page background, and Flashback) are original AI-generated images, "Image created by Webby (Grok Bot)". They are not historic photographs.

## Licence

Copyright (C) 2017-2026 Rob White, BlueWave Projects and Services. The player code is free software, released under the GNU General Public License version 2; see `LICENSE`. The fonts are licensed under the SIL Open Font License 1.1 (see `public/player/assets/fonts/`).

## Author

Rob White, BlueWave Projects and Services.
