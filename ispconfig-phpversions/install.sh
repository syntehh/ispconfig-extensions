#!/bin/bash
# ISPConfig-Extension "phpversions" – genaue PHP-Version im Website-Formular
#   ./install.sh install     Extension installieren (auf jedem Server, Master zuerst)
#   ./install.sh update      neue Version einspielen
#   ./install.sh uninstall   Extension vollständig entfernen
#   ./install.sh enable | disable
#   ./install.sh scan        Versionen sofort neu erkennen und anzeigen
set -euo pipefail

NAME=phpversions
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SRC="$HERE/$NAME"
ISPC=/usr/local/ispconfig
EXT="$ISPC/extensions"
DST="$EXT/$NAME"

die() { echo "Fehler: $*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || die "bitte als root ausführen"
[ -f "$ISPC/server/lib/classes/extension_installer.inc.php" ] || die "ISPConfig 3.3 mit Extension-Framework nicht gefunden ($ISPC)"
command -v php >/dev/null || die "php (CLI) nicht gefunden"

copy_files() {
	mkdir -p "$EXT"
	chmod 750 "$EXT"
	local keep_active=0
	[ -f "$DST/active" ] && keep_active=1
	rm -rf "$DST.new"
	cp -a "$SRC" "$DST.new"
	if [ -d "$DST" ]; then rm -rf "$DST.old"; mv "$DST" "$DST.old"; fi
	mv "$DST.new" "$DST"
	rm -rf "$DST.old"
	[ "$keep_active" -eq 1 ] && touch "$DST/active"
	chown -R root:root "$DST"
	find "$DST" -type d -exec chmod 750 {} +
	find "$DST" -type f -exec chmod 640 {} +
}

run_cli() { php -q "$DST/install/cli.php" "$@"; }

reload_hint() {
	if [ -d "$ISPC/interface/web/admin" ]; then
		echo "Im Panel einmal ab- und wieder anmelden (Menü- und Plugin-Cache der Sitzung)."
	fi
}

case "${1:-}" in
	install)
		[ -d "$SRC" ] || die "Quellverzeichnis $SRC fehlt"
		[ -d "$DST" ] && die "$NAME ist bereits installiert – ./install.sh update verwenden"
		copy_files
		run_cli install
		echo "$NAME $(cat "$DST/version" 2>/dev/null) installiert."
		reload_hint
		;;
	update)
		[ -d "$SRC" ] || die "Quellverzeichnis $SRC fehlt"
		[ -d "$DST" ] || die "$NAME ist nicht installiert – ./install.sh install verwenden"
		copy_files
		run_cli update
		echo "$NAME auf $(cat "$DST/version" 2>/dev/null) aktualisiert."
		reload_hint
		;;
	uninstall)
		[ -d "$DST" ] || die "$NAME ist nicht installiert"
		run_cli uninstall
		echo "$NAME entfernt."
		reload_hint
		;;
	enable|disable|scan)
		[ -d "$DST" ] || die "$NAME ist nicht installiert"
		run_cli "$1"
		;;
	*)
		sed -n '2,8p' "$0" | sed 's/^# \{0,1\}//'
		exit 2
		;;
esac
