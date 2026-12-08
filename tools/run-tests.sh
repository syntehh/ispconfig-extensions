#!/bin/bash
#
# run-tests.sh
# Startet die Unit-Tests aller Projekte dieses Repositorys nacheinander.
# Braucht nur php (CLI) und für "deploy" python3; kein ISPConfig, kein Docker, kein root.
#
#   bash tools/run-tests.sh
#
# Einige Test-Sets prüfen zusätzlich gegen echte Programme, wenn sie installiert sind
# (redis-server, nginx), und sagen es, wenn sie den Teil auslassen.
# Rückgabewert: 0 = alle bestanden, 1 = mindestens ein Test-Set ist gescheitert

set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
command -v php >/dev/null 2>&1 || { echo "php fehlt." >&2; exit 1; }

failed=0; total=0
run() { # <Projekt> <Befehl ...>
	local name="$1"; shift
	local out rc line n
	out="$(cd "$ROOT" && "$@" 2>&1)"; rc=$?
	line="$(printf '%s\n' "$out" | grep -E '^[0-9]+ passed, [0-9]+ failed' | tail -n 1)"
	[ -n "$line" ] || line="kein Ergebnis"
	n="${line%% passed*}"; case "$n" in ''|*[!0-9]*) n=0 ;; esac
	total=$((total + n))
	printf '%-14s %s\n' "$name" "$line"
	printf '%s\n' "$out" | grep -E '^(FAIL|skipped)' | sed 's/^/               /'
	if [ "$rc" -ne 0 ]; then failed=$((failed + 1)); fi
}

for dir in "$ROOT"/ispconfig-*/; do
	name="$(basename "$dir")"; name="${name#ispconfig-}"
	case "$name" in
		deploy)
			# die Test-Archive (Zip-Slip, Symlinks, Gerätedateien ...) werden frisch gebaut
			if command -v python3 >/dev/null 2>&1; then
				fx="$(mktemp -d)"
				python3 "$dir/deploy/tests/make_fixtures.py" "$fx" >/dev/null 2>&1
				run deploy php "ispconfig-deploy/deploy/tests/test_lib.php" "$fx"
				rm -rf "$fx"
			else
				printf '%-14s %s\n' deploy "ausgelassen: python3 fehlt"
			fi ;;
		redisinst) run redisinst php "ispconfig-redisinst/tests/run_tests.php" ;;
		*) if [ -f "$dir/$name/tests/run_tests.php" ]; then run "$name" php "ispconfig-$name/$name/tests/run_tests.php"; else printf '%-14s %s\n' "$name" "keine Tests"; fi ;;
	esac
done
run ispc-migrate php "ispc-migrate/tests/run_tests.php"

echo
echo "Zusammen $total Prüfungen bestanden."
if [ "$failed" -ne 0 ]; then echo "$failed Test-Set(s) gescheitert."; exit 1; fi
exit 0
