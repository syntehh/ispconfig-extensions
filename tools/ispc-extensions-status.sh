#!/bin/bash
#
# ispc-extensions-status.sh
# Zeigt, welche Versionen der Extensions aus diesem Repository und von ispc-migrate
# auf diesem Server installiert sind, und vergleicht sie mit dem Stand im Repository.
#
# Aufruf als root auf dem ISPConfig-Server:
#   bash tools/ispc-extensions-status.sh            vergleicht mit dem Repository, in dem das Skript liegt
#   bash tools/ispc-extensions-status.sh [Ordner]   vergleicht mit einem anderen Checkout oder einem Ordner mit Paketen
#
# Das Skript liest nur und ändert nichts.
# Rückgabewert: 0 = alles aktuell, 1 = Update nötig oder etwas fehlt, 2 = Fehler
#
# Die installierte Version steht wie bei ISPConfig selbst in der Datei "version" im Ordner
# der Extension. "aktiv" heißt: dort liegt die Datei "active".

set -u
# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh" || exit 2

case "${1:-}" in
	-h|--help) sed -n '2,15p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
	-*) echo "Unbekannte Option: $1" >&2; exit 2 ;;
esac
SOURCE_DIR="${1:-$(default_source_dir)}"
ISPC_CONF="${ISPC_CONF:-/usr/local/ispconfig/interface/lib/config.inc.php}"

if [ ! -d "$EXT_DIR" ] || [ ! -r "$EXT_DIR" ]; then
	echo "Der Ordner $EXT_DIR ist nicht lesbar. Läuft das Skript als root auf dem ISPConfig-Server?" >&2
	exit 2
fi
[ -d "$SOURCE_DIR" ] || { echo "Ordner $SOURCE_DIR nicht gefunden." >&2; exit 2; }

rc=0
row() { printf '%-14s %-12s %-10s %-6s %s\n' "$1" "$2" "$3" "$4" "$5"; }

# Ergebnis aus installierter und verfügbarer Version; setzt rc
judge() {
	local inst="$1" avail="$2"
	if [ -z "$avail" ]; then echo "kein Vergleich (nicht im Ordner)"; return; fi
	case "$(compare "$inst" "$avail")" in
		same)  echo "aktuell" ;;
		older) echo "Update nötig" ;;
		newer) echo "installiert ist neuer" ;;
	esac
}

ispc_version=$(sed -n "s/^define('ISPC_APP_VERSION', *'\([^']*\)').*/\1/p" "$ISPC_CONF" 2>/dev/null | head -n 1)
echo "Server: $(hostname)   ISPConfig: ${ispc_version:-unbekannt}"
echo "Verglichen mit: $SOURCE_DIR"
echo
row "Paket" "installiert" "im Ordner" "aktiv" "Ergebnis"
row "-----" "-----------" "---------" "-----" "--------"

for name in $ORDER; do
	src="$(find_source "$name")"; avail="${src%% *}"
	inst="$(installed_ext "$name")"
	if [ ! -d "$EXT_DIR/$name" ]; then
		row "$name" "-" "${avail:--}" "-" "nicht installiert"; rc=1; continue
	fi
	[ -e "$EXT_DIR/$name/active" ] && active="ja" || active="nein"
	if [ -z "$inst" ]; then
		row "$name" "unbekannt" "${avail:--}" "$active" "Version nicht lesbar"; rc=1; continue
	fi
	result="$(judge "$inst" "$avail")"
	[ "$result" = "Update nötig" ] && rc=1
	if [ "$active" = "nein" ]; then result="$result, nicht aktiv"; fi
	row "$name" "$inst" "${avail:--}" "$active" "$result"
done

# ispc-migrate ist keine Extension, sondern ein Programm unter /opt/ispc-migrate
src="$(find_source ispc-migrate)"; avail="${src%% *}"
inst="$(installed_migrate)"
if [ -z "$inst" ]; then
	row "ispc-migrate" "-" "${avail:--}" "-" "nicht installiert"; rc=1
else
	result="$(judge "$inst" "$avail")"
	[ "$result" = "Update nötig" ] && rc=1
	row "ispc-migrate" "$inst" "${avail:--}" "-" "$result"
fi

# Extensions auf dem Server, die nicht aus diesem Repository stammen
for dir in "$EXT_DIR"/*/; do
	[ -d "$dir" ] || continue
	name=$(basename "$dir")
	case " $ORDER " in *" $name "*) continue ;; esac
	[ -e "$dir/active" ] && active="ja" || active="nein"
	row "$name" "$(installed_ext "$name" || true)" "-" "$active" "nicht aus diesem Repository"
done

echo
if [ "$rc" -eq 0 ]; then echo "Alles auf dem aktuellen Stand."; else echo "Mindestens ein Paket ist nicht aktuell oder fehlt."; fi
exit "$rc"
