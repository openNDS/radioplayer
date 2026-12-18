#!/bin/sh
# Deploy the v2 player to <site>/player/.
#
#   ./deploy.sh                  dry run (default): what would be written into
#                                <site document root>/player/
#   ./deploy.sh --go             deploy into player/ for real
#   ./deploy.sh --go --force     also overwrite files in player/ that are not
#                                from a previous deploy ("UNEXPECTED")
#
# Later, separate steps (not part of a normal deploy):
#   ./deploy.sh --go-live [--go]            make the site's front page point to
#                                           /player/ (swaps the site's index.php)
#   ./deploy.sh --redirect-old [--go]       301 old player bookmarks to /player/
#                                           (replaces entry-point PHP only)
#   ./deploy.sh --robots [--go]             install the site's robots.txt
#                                           (deploy/robots/robots.txt; only the site's
#                                           own document root is touched)
#   ./deploy.sh --rollback [STAMP] [--go]   restore files from a go-live, redirect-old
#                                           or robots backup (last go-live backup if
#                                           no stamp, or ~/$BACKUPS/STAMP)
#
# Run from the repo root on a machine with ssh access. The server has
# no rsync, so files go up as a tar stream over ssh. Nothing on the server is
# ever deleted. A normal deploy writes ONLY inside player/; every file it
# would overwrite is first copied to ~/$BACKUPS/<stamp>/.
# A normal deploy does not touch the old player files. --redirect-old later
# replaces only the old entry-point pages with a 301 to /player/; assets and
# the rest of the old player stay in place. player/VERSION gets the commit hash;
# the release name (2.0.0beta, 2.0.0, ...) is set only in public/player/config.php
# (RCP_RELEASE).
set -eu

REMOTE="${REMOTE:-}"
SSH_KEY="${SSH_KEY:-}"
SSH_PORT="${SSH_PORT:-22}"
SITE="${SITE:-public_html}"                       # site document root, relative to the remote home
DEST="$SITE/player"
DATA="${DATA:-radioplayer-data}"                   # visitor log and caches, in the remote home
BACKUPS="${BACKUPS:-radioplayer-backups}"
SITE_URL="https://onboard-wifi.net"
# RCP_SSH overrides the whole ssh command (used for local testing).
SSH="${RCP_SSH:-ssh -i $SSH_KEY -o IdentitiesOnly=yes -p $SSH_PORT}"

die() { echo "deploy.sh: $*" >&2; exit 1; }

cd "$(dirname "$0")"

MODE=dry; FORCE=0; ACTION=deploy; STAMP_ARG=
for a in "$@"; do
	case "$a" in
		--go) MODE=go ;;
		--force) FORCE=1 ;;
		--go-live) ACTION=golive ;;
		--redirect-old) ACTION=redirectold ;;
		--robots) ACTION=robots ;;
		--rollback) ACTION=rollback ;;
		[0-9]*-[0-9]*) [ "$ACTION" = rollback ] || die "a stamp only goes with --rollback"; STAMP_ARG=$a ;;
		*) die "unknown option: $a" ;;
	esac
done

if [ -z "$REMOTE" ]; then
	die "REMOTE is not set. Set REMOTE=<user>@<host> (and SSH_KEY=<path-to-ssh-private-key>); see README.md."
fi
if [ -z "${RCP_SSH:-}" ] && [ -z "$SSH_KEY" ]; then
	die "SSH_KEY is not set. Set SSH_KEY=<path-to-ssh-private-key> (and REMOTE=<user>@<host>); see README.md."
fi
[ -n "${RCP_SSH:-}" ] || [ -r "$SSH_KEY" ] || die "SSH key $SSH_KEY not found"
case "$DEST" in "$SITE"/player) ;; *) die "refusing: DEST must be $SITE/player" ;; esac

TMP=$(mktemp -d "${TMPDIR:-/tmp}/rcpdeploy.XXXXXX")
trap 'rm -rf "$TMP"' EXIT INT TERM

check_url() { # url expected-code
	command -v curl >/dev/null 2>&1 || return 0
	code=$(curl -s -o /dev/null -w '%{http_code}' "$1" || true)
	if [ "$code" = "$2" ]; then echo "   ok   $1 -> $code"; else echo "   FAIL $1 -> $code (expected $2)"; fi
}

# ── go-live and rollback: only the site's index.php changes ────
if [ "$ACTION" = golive ]; then
	[ -f deploy/golive/index.php ] || die "deploy/golive/index.php missing"
	$SSH "$REMOTE" "cd \"\$HOME\" && [ -f '$DEST/index.php' ] && echo HAVE-PLAYER; cat '$SITE/index.php' 2>/dev/null" > "$TMP/remote.out"
	grep -qx 'HAVE-PLAYER' "$TMP/remote.out" || die "player/ is not deployed yet; run ./deploy.sh --go first"
	sed '1d' "$TMP/remote.out" > "$TMP/index.remote"
	echo "== $SITE/index.php (current -> go-live):"
	diff -u "$TMP/index.remote" deploy/golive/index.php | sed -e '1s|.*|--- index.php (server)|' -e '2s|.*|+++ index.php (go-live)|' || true
	if [ "$MODE" = dry ]; then echo; echo "Dry run: nothing changed. Run './deploy.sh --go-live --go' to go live."; exit 0; fi
	STAMP=$(date +%Y%m%d-%H%M%S)-golive
	B="$BACKUPS/$STAMP"
	$SSH "$REMOTE" "
		set -e; cd \"\$HOME\"; umask 077
		mkdir -p '$B'; chmod 700 '$BACKUPS'
		cp -p '$SITE/index.php' '$B/index.php'
		echo '$STAMP' > '$BACKUPS/golive-last.txt'
		umask 022
		cat > '$SITE/index.php.rcp-new'
		chmod 644 '$SITE/index.php.rcp-new'
		mv -f '$SITE/index.php.rcp-new' '$SITE/index.php'
		echo \"Live. Old index.php saved in ~/$B\"
	" < deploy/golive/index.php
	check_url "$SITE_URL/" 302
	check_url "$SITE_URL/player/" 200
	echo "Rollback: ./deploy.sh --rollback $STAMP --go"
	exit 0
fi

# ── redirect-old: replace bookmarked entry points with a 301 to /player/ ──
if [ "$ACTION" = redirectold ]; then
	SRC=deploy/redirect-old/to-player.php
	LIST=deploy/redirect-old/files.txt
	[ -f "$SRC" ] || die "$SRC missing"
	[ -f "$LIST" ] || die "$LIST missing"
	: > "$TMP/files"
	while IFS= read -r f || [ -n "$f" ]; do
		[ -z "$f" ] && continue
		case "$f" in \#*) continue ;; esac
		case "$f" in */*|*..*) die "bad path in $LIST: $f" ;; esac
		printf '%s\n' "$f" >> "$TMP/files"
	done < "$LIST"
	[ -s "$TMP/files" ] || die "$LIST is empty"

	$SSH "$REMOTE" "
		cd \"\$HOME\" || exit 1
		[ -d '$SITE' ] || { echo 'NO-SITE'; exit 0; }
		while IFS= read -r f; do
			if [ -f '$SITE/'\"\$f\" ]; then
				sz=\$(wc -c < '$SITE/'\"\$f\" | tr -d ' ')
				echo \"HAVE \$sz \$f\"
			else
				echo \"MISSING 0 \$f\"
			fi
		done
	" < "$TMP/files" > "$TMP/remote.list"
	grep -qx 'NO-SITE' "$TMP/remote.list" && die "remote $SITE not found"
	echo "== Entry points to replace with a 301 to $SITE_URL/player/ (stream kept):"
	while IFS= read -r line; do
		set -- $line
		kind=$1; sz=$2; shift 2
		name=$*
		if [ "$kind" = HAVE ]; then
			echo "   $name ($sz bytes)"
		else
			echo "   $name (MISSING on server; will be created)"
		fi
	done < "$TMP/remote.list"
	if [ "$MODE" = dry ]; then echo; echo "Dry run: nothing changed. Run './deploy.sh --redirect-old --go' to install the redirects."; exit 0; fi
	STAMP=$(date +%Y%m%d-%H%M%S)-redirect-old
	B="$BACKUPS/$STAMP"
	mkdir "$TMP/stage"
	while IFS= read -r f; do
		cp "$SRC" "$TMP/stage/$f"
		chmod 644 "$TMP/stage/$f"
	done < "$TMP/files"
	( cd "$TMP/stage" && tar -cf "$TMP/new.tar" . )
	mkdir "$TMP/upload"
	cp "$TMP/new.tar" "$TMP/files" "$TMP/upload/"
	( cd "$TMP/upload" && tar -cf - . ) | $SSH "$REMOTE" "
		set -e
		cd \"\$HOME\"
		umask 077
		mkdir -p '$B/upload'
		chmod 700 '$BACKUPS'
		tar -xf - -C '$B/upload'
		U='$B/upload'
		while IFS= read -r f; do
			if [ -f '$SITE/'\"\$f\" ]; then
				cp -p '$SITE/'\"\$f\" '$B/'\"\$f\"
			fi
		done < \"\$U/files\"
		cp \"\$U/files\" '$B/files.txt'
		echo '$STAMP' > '$BACKUPS/redirect-old-last.txt'
		umask 022
		mkdir -p '$B/new'
		tar -xf \"\$U/new.tar\" -C '$B/new'
		while IFS= read -r f; do
			cp '$B/new/'\"\$f\" '$SITE/'\"\$f\".rcp-new
			chmod 644 '$SITE/'\"\$f\".rcp-new
			mv -f '$SITE/'\"\$f\".rcp-new '$SITE/'\"\$f\"
		done < \"\$U/files\"
		rm -f \"\$U/new.tar\"
		echo \"Live. Old entry points saved in ~/$B\"
	"
	check_url "$SITE_URL/radiocarolineplayer.php" 301
	check_url "$SITE_URL/radiocarolineplayer.php?stream=main" 301
	check_url "$SITE_URL/radiocarolineplayer.php?stream=flashback" 301
	check_url "$SITE_URL/" 302
	check_url "$SITE_URL/player/" 200
	echo "Rollback: ./deploy.sh --rollback $STAMP --go"
	exit 0
fi


# ── robots: the site's own robots.txt (its document root is $SITE) ──
if [ "$ACTION" = robots ]; then
	SRC=deploy/robots/robots.txt
	[ -f "$SRC" ] || die "$SRC missing"
	$SSH "$REMOTE" "
		cd \"\$HOME\" || exit 1
		[ -d '$SITE' ] || { echo 'NO-SITE'; exit 0; }
		if [ -f '$SITE/robots.txt' ]; then echo 'HAVE'; cat '$SITE/robots.txt'; else echo 'ABSENT'; fi
	" > "$TMP/remote.out"
	grep -qx 'NO-SITE' "$TMP/remote.out" && die "remote $SITE not found"
	echo "== $SITE/robots.txt (this site only; other sites on the server are not touched):"
	if [ "$(head -n 1 "$TMP/remote.out")" = HAVE ]; then
		sed '1d' "$TMP/remote.out" > "$TMP/robots.remote"
		if cmp -s "$TMP/robots.remote" "$SRC"; then echo "   already up to date; nothing to do."; exit 0; fi
		diff -u "$TMP/robots.remote" "$SRC" | sed -e '1s|.*|--- robots.txt (server)|' -e '2s|.*|+++ robots.txt (new)|' || true
	else
		echo "   (none on the server; it will be created)"
		sed 's/^/   + /' "$SRC"
	fi
	if [ "$MODE" = dry ]; then echo; echo "Dry run: nothing changed. Run './deploy.sh --robots --go' to install it."; exit 0; fi
	STAMP=$(date +%Y%m%d-%H%M%S)-robots
	B="$BACKUPS/$STAMP"
	$SSH "$REMOTE" "
		set -e; cd \"\$HOME\"; umask 077
		mkdir -p '$B'; chmod 700 '$BACKUPS'
		echo robots.txt > '$B/files.txt'
		if [ -f '$SITE/robots.txt' ]; then cp -p '$SITE/robots.txt' '$B/robots.txt'; else : > '$B/robots.txt.absent'; fi
		echo '$STAMP' > '$BACKUPS/robots-last.txt'
		umask 022
		cat > '$SITE/robots.txt.rcp-new'
		chmod 644 '$SITE/robots.txt.rcp-new'
		mv -f '$SITE/robots.txt.rcp-new' '$SITE/robots.txt'
		echo \"Live. Backup in ~/$B\"
	" < "$SRC"
	check_url "$SITE_URL/robots.txt" 200
	echo "Rollback: ./deploy.sh --rollback $STAMP --go"
	exit 0
fi

if [ "$ACTION" = rollback ]; then
	STAMP="$STAMP_ARG"
	if [ -z "$STAMP" ]; then
		STAMP=$($SSH "$REMOTE" "cat \"\$HOME/$BACKUPS/golive-last.txt\" 2>/dev/null" || true)
		[ -n "$STAMP" ] || die "no go-live backup recorded; give a stamp"
	fi
	$SSH "$REMOTE" "
		set -e; cd \"\$HOME\"
		B='$BACKUPS/$STAMP'
		[ -d \"\$B\" ] || { echo 'NO-STAMP'; exit 0; }
		if [ -f \"\$B/files.txt\" ]; then
			echo '@@FILES'
			cat \"\$B/files.txt\"
		elif [ -f \"\$B/index.php\" ]; then
			echo '@@FILES'
			echo index.php
		else
			echo 'NO-FILES'
		fi
	" > "$TMP/rb.out"
	grep -qx 'NO-STAMP' "$TMP/rb.out" && die "no ~/$BACKUPS/$STAMP on the server"
	grep -qx 'NO-FILES' "$TMP/rb.out" && die "no restorable files in ~/$BACKUPS/$STAMP (need files.txt or index.php)"
	awk '/^@@FILES$/{s=1;next} s' "$TMP/rb.out" > "$TMP/rb.files"
	[ -s "$TMP/rb.files" ] || die "empty restore list in ~/$BACKUPS/$STAMP"
	echo "== Would restore from ~/$BACKUPS/$STAMP:"
	sed 's/^/   /' "$TMP/rb.files"
	if [ "$MODE" = dry ]; then echo "Dry run: nothing changed. Add --go to restore."; exit 0; fi
	$SSH "$REMOTE" "
		set -e; cd \"\$HOME\"
		B='$BACKUPS/$STAMP'
		if [ -f \"\$B/files.txt\" ]; then
			LIST=\"\$B/files.txt\"
		else
			LIST=\$B/.rb-index
			echo index.php > \"\$LIST\"
		fi
		while IFS= read -r f; do
			if [ -f \"\$B/\$f.absent\" ]; then
				# The file did not exist before: move it into the backup (never deleted).
				if [ -f '$SITE/'\"\$f\" ]; then
					mv -f '$SITE/'\"\$f\" \"\$B/\$f.before-rollback-\$(date +%Y%m%d-%H%M%S)\"
					echo \"Removed \$f (moved into ~/$BACKUPS/$STAMP)\"
				fi
				continue
			fi
			[ -f \"\$B/\$f\" ] || { echo \"missing \$B/\$f\" >&2; exit 1; }
			if [ -f '$SITE/'\"\$f\" ]; then
				cp -p '$SITE/'\"\$f\" \"\$B/\$f.before-rollback-\$(date +%Y%m%d-%H%M%S)\"
			fi
			cp -p \"\$B/\$f\" '$SITE/'\"\$f\".rcp-new
			chmod 644 '$SITE/'\"\$f\".rcp-new
			mv -f '$SITE/'\"\$f\".rcp-new '$SITE/'\"\$f\"
			echo \"Restored \$f from ~/$BACKUPS/$STAMP\"
		done < \"\$LIST\"
	"
	check_url "$SITE_URL/" 302
	exit 0
fi

# ── normal deploy: player/ only ───────────────────────────────────────
[ -d public/player ] || die "public/player not found"
# The commit hash goes in player/VERSION; the page shows "<release> (<hash>)".
VERSION=$(git rev-parse --short=7 HEAD 2>/dev/null) || die "not a git checkout"
if [ -n "$(git status --porcelain -- public/player 2>/dev/null)" ]; then
	VERSION="$VERSION-dirty"
	echo "Warning: uncommitted changes in public/player; version will read $VERSION"
fi
RELEASE=$(sed -n "s/^const RCP_RELEASE = '\([^']*\)';.*/\1/p" public/player/config.php)
[ -n "$RELEASE" ] || die "RCP_RELEASE not found in public/player/config.php"
TAG=$(git describe --tags --exact-match HEAD 2>/dev/null || true)
if [ -n "$TAG" ] && [ "$TAG" != "v$RELEASE" ] && [ "$TAG" != "$RELEASE" ]; then
	echo "Warning: HEAD is tagged $TAG but RCP_RELEASE is $RELEASE"
fi

cp -R public/player "$TMP/stage"
rm -f "$TMP/stage/VERSION"
printf '%s\n' "$VERSION" > "$TMP/stage/VERSION"
chmod -R u=rwX,go=rX "$TMP/stage"
( cd "$TMP/stage" && find . -type f | sed 's|^\./||' | LC_ALL=C sort ) > "$TMP/manifest"
grep -q '\.\.' "$TMP/manifest" && die "odd path in manifest"
( cd "$TMP/stage" && tar -cf "$TMP/player.tar" -T "$TMP/manifest" )

echo "Checking $REMOTE:$DEST ..."
$SSH "$REMOTE" "
	cd \"\$HOME\" || exit 1
	[ -d '$SITE' ] || { echo 'NO-SITE'; exit 0; }
	echo '@@EXISTING'
	if [ -d '$DEST' ]; then
		while IFS= read -r f; do [ -e \"$DEST/\$f\" ] && printf '%s\n' \"\$f\"; done
	fi
	echo '@@LAST'; cat '$BACKUPS/last-manifest.txt' 2>/dev/null
	echo '@@END'
" < "$TMP/manifest" > "$TMP/remote.out"

grep -qx 'NO-SITE' "$TMP/remote.out" && die "remote $SITE not found"
grep -qx '@@END' "$TMP/remote.out" || die "unexpected reply from the server"
awk '/^@@EXISTING$/{s=1;next} /^@@LAST$/{exit} s' "$TMP/remote.out" > "$TMP/existing"
awk '/^@@LAST$/{s=1;next} /^@@END$/{exit} s' "$TMP/remote.out" > "$TMP/last"

: > "$TMP/unexpected"
while IFS= read -r f; do
	grep -qxF "$f" "$TMP/last" && continue
	[ "$f" = VERSION ] && continue
	printf '%s\n' "$f" >> "$TMP/unexpected"
done < "$TMP/existing"

total=$(wc -l < "$TMP/manifest" | tr -d ' ')
nexist=$(wc -l < "$TMP/existing" | tr -d ' ')
echo
echo "== Version: $RELEASE ($VERSION)"
echo "== Files to write into $DEST/: $total ($((total - nexist)) new, $nexist overwritten)"
if [ "$nexist" -gt 0 ]; then
	echo "== Would overwrite (backed up first):"; sed 's/^/   /' "$TMP/existing"
fi
if [ -s "$TMP/unexpected" ]; then
	echo "== UNEXPECTED: these exist in player/ but are not from a previous deploy:"; sed 's/^/   /' "$TMP/unexpected"
fi
echo "== New files:"
grep -vxF -f "$TMP/existing" "$TMP/manifest" | sed 's/^/   /' || true
echo

if [ "$MODE" = dry ]; then
	echo "Dry run: nothing was changed. Run './deploy.sh --go' to deploy into player/."
	exit 0
fi
if [ -s "$TMP/unexpected" ] && [ "$FORCE" -ne 1 ]; then
	die "refusing to overwrite the UNEXPECTED files above; check them, then use --go --force"
fi

STAMP=$(date +%Y%m%d-%H%M%S)
B="$BACKUPS/$STAMP"
echo "Deploying into $DEST (backup: ~/$B) ..."
mkdir "$TMP/upload"
cp "$TMP/player.tar" "$TMP/manifest" "$TMP/existing" "$TMP/upload/"
( cd "$TMP/upload" && tar -cf - . ) | $SSH "$REMOTE" "
	set -e
	cd \"\$HOME\"
	umask 077
	mkdir -p '$B/files' '$B/upload' '$DATA'
	chmod 700 '$BACKUPS' '$DATA'
	tar -xf - -C '$B/upload'
	U='$B/upload'
	umask 022
	mkdir -p '$DEST'
	if [ -s \"\$U/existing\" ]; then
		( cd '$DEST' && tar -cf - -T \"\$HOME/\$U/existing\" ) | tar -xf - -C '$B/files'
	fi
	tar -xf \"\$U/player.tar\" -C '$DEST'
	cp \"\$U/manifest\" '$BACKUPS/last-manifest.txt'
	rm -f \"\$U/player.tar\"
	echo \"Done. Backup in ~/$B\"
"

check_url "$SITE_URL/player/" 200
check_url "$SITE_URL/player/stream-check.php?source=north" 200
check_url "$SITE_URL/player/nowplaying.php?stream=main" 200
check_url "$SITE_URL/player/config.php" 403
check_url "$SITE_URL/player/lib/common.php" 404
