# shellcheck shell=bash disable=SC2034
# Gemeinsame Funktionen von ispc-extensions-status.sh und ispc-extensions-update.sh.
# Wird von beiden Skripten eingelesen, nicht selbst gestartet.

# Reihenfolge beim Einspielen. proxyhosts zuerst: Dessen Update stellt Websites mit
# Proxy-Locations um, bevor ISPConfig 3.3.3 ihre vHosts das nächste Mal neu schreibt.
ORDER="proxyhosts webpresets localca sslimport deploy dbversions phpversions redisinst container appinstaller"

EXT_DIR="${ISPC_EXT_DIR:-/usr/local/ispconfig/extensions}"

# older | same | newer: Verhältnis von $1 zu $2
compare() {
	if [ "$1" = "$2" ]; then echo same; return; fi
	if [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | head -n 1)" = "$1" ]; then echo older; else echo newer; fi
}

# Ordner mit den Quellen: das Repository, in dessen Unterordner tools/ das Skript liegt,
# sonst der Ordner des Skripts (z. B. ein Ordner mit Paketen).
default_source_dir() {
	local here; here="$(cd "$(dirname "${BASH_SOURCE[1]}")" && pwd)"
	if [ "$(basename "$here")" = "tools" ] && [ -d "$here/../ispc-migrate" ]; then (cd "$here/.." && pwd); else echo "$here"; fi
}

installed_ext() { [ -r "$EXT_DIR/$1/version" ] && head -n 1 "$EXT_DIR/$1/version" | tr -d '[:space:]'; }

installed_migrate() {
	local bin; bin="${ISPC_MIGRATE_BIN:-$(command -v ispc-migrate 2>/dev/null)}"
	[ -n "$bin" ] && [ -r "$bin" ] || return 0
	sed -n "s/^const VERSION *= *'\([^']*\)'.*/\1/p" "$(readlink -f "$bin")" 2>/dev/null | head -n 1
}

# Version in einem Quellordner (Projektordner aus dem Repository oder entpacktes Paket)
version_in_dir() {
	local name="$1" dir="$2"
	if [ "$name" = "ispc-migrate" ]; then
		sed -n "s/^const VERSION *= *'\([^']*\)'.*/\1/p" "$dir/ispc-migrate" 2>/dev/null | head -n 1
	elif [ -r "$dir/$name/version" ]; then
		head -n 1 "$dir/$name/version" | tr -d '[:space:]'
	elif [ -r "$dir/version" ]; then
		# redisinst: die Extension liegt direkt im Projektordner
		head -n 1 "$dir/version" | tr -d '[:space:]'
	fi
}

# neuestes Paket im Ordner: gibt "<Version> <Datei>" aus
newest_package() {
	local prefix="$1" suffix="$2" f v
	for f in "$SOURCE_DIR"/"$prefix"*"$suffix"; do
		[ -f "$f" ] || continue
		v="${f##*/"$prefix"}"; v="${v%"$suffix"}"
		case "$v" in ''|*[!0-9A-Za-z.]*) continue ;; esac
		printf '%s %s\n' "$v" "$f"
	done | sort -V | tail -n 1
}

# Quelle eines Pakets in $SOURCE_DIR: gibt "<Version> <dir|pkg> <Pfad>" aus, sonst nichts.
# Ein Projektordner (Repository) hat Vorrang vor einer Paketdatei.
find_source() {
	local name="$1" dir found v
	if [ "$name" = "ispc-migrate" ]; then dir="$SOURCE_DIR/ispc-migrate"; else dir="$SOURCE_DIR/ispconfig-$name"; fi
	if [ -f "$dir/install.sh" ]; then
		v="$(version_in_dir "$name" "$dir")"
		if [ -n "$v" ]; then printf '%s dir %s\n' "$v" "$dir"; return; fi
	fi
	if [ "$name" = "ispc-migrate" ]; then found="$(newest_package "ispc-migrate-" ".zip")"; else found="$(newest_package "ispconfig-$name-" ".tar.gz")"; fi
	[ -n "$found" ] && printf '%s pkg %s\n' "${found%% *}" "${found#* }"
}
