#!/bin/bash
#
# redisinst - Redis instances per website for ISPConfig 3.3
#
#   ./install.sh            install, or update when already installed
#   ./install.sh uninstall  stop all instances, remove the extension (website data is kept)
#   ./install.sh status     show state and all instances on this server
#
# Multiserver:
#   install:   on every server, the slaves FIRST, the master (panel server) last.
#              A server added later must get it before it processes the datalog.
#   uninstall: on the master FIRST, wait until the job queue is empty
#              (Monitor > Jobqueue), then on the slaves.
#
set -euo pipefail

NAME=redisinst
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ISPC=/usr/local/ispconfig
TARGET="$ISPC/extensions/$NAME"
ACTION="${1:-install}"

die() { echo "ERROR: $*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || die "please run as root"
[ -f "$ISPC/server/lib/config.inc.php" ] || die "ISPConfig not found in $ISPC"

run_ctl() {
	local php
	php="$(command -v php)" || die "php cli not found"
	if [ -f "$ISPC/server/lib/php.ini" ]; then export PHPRC="$ISPC/server/lib"; fi
	"$php" -q -d disable_classes= -d disable_functions= -d open_basedir= "$1" "$2"
}

case "$ACTION" in
	install|update)
		if ! command -v redis-server >/dev/null 2>&1 && ! command -v valkey-server >/dev/null 2>&1; then
			echo "Hinweis: redis-server ist nicht installiert."
			echo "         Installieren mit:  apt install redis-server"
			echo "         (der Standard-Dienst redis-server auf Port 6379 wird von diesem Modul nicht verwendet)"
			die "redis-server fehlt"
		fi
		command -v sudo >/dev/null 2>&1 || die "sudo fehlt (apt install sudo)"

		# dbversion is written by the framework once the install SQL ran successfully,
		# so an aborted first install is simply installed again
		MODE=install
		if [ -f "$TARGET/dbversion" ]; then MODE=update; fi

		mkdir -p "$TARGET"
		# keep the files the framework owns (dbversion, active, license)
		if [ "$SRC" = "$(cd "$TARGET" && pwd)" ]; then
			: # started from the extension directory itself, nothing to copy
		elif command -v rsync >/dev/null 2>&1; then
			rsync -a --delete \
				--exclude dbversion --exclude active --exclude license \
				--exclude '.git' "$SRC/" "$TARGET/"
		else
			find "$TARGET" -mindepth 1 -maxdepth 1 ! -name dbversion ! -name active ! -name license -exec rm -rf {} +
			cp -a "$SRC/." "$TARGET/"
			rm -rf "$TARGET/.git"
		fi
		# left over from 1.0.0 when the new zip was unpacked over the old one:
		# the core would run it as the restricted ISPConfig DB user and fail
		rm -f "$TARGET/install/install_node.sql" "$TARGET/install/uninstall_node.sql"

		# root owned, readable by the panel group: code in here runs as root
		# (installer.php), so the panel user must not be able to change it
		chown -R root:ispconfig "$TARGET"
		chmod -R u=rwX,g=rX,o= "$TARGET"
		chmod 750 "$TARGET/install.sh"

		echo "==> $MODE $NAME $(cat "$TARGET/version")"
		run_ctl "$TARGET/bin/redisinst-ctl.php" "$MODE"

		cat <<EOF

Fertig. Nächste Schritte:
  1. Im Panel einmal ab- und wieder anmelden (Menü und Plugins werden beim Login geladen).
  2. Sites > Datenbanken > Redis > "Neue Redis-Instanz anlegen".
  3. Kundenlimits: Kunden > Kunde bearbeiten > Limits > Abschnitt "Redis".
  Status dieses Servers:  $0 status
EOF
		;;
	uninstall)
		[ -d "$TARGET" ] || die "$NAME is not installed"
		run_ctl "$TARGET/bin/redisinst-ctl.php" uninstall
		;;
	status)
		[ -d "$TARGET" ] || die "$NAME is not installed"
		run_ctl "$TARGET/bin/redisinst-ctl.php" status
		;;
	*)
		die "usage: $0 [install|update|uninstall|status]"
		;;
esac
