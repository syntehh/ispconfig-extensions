#!/bin/bash
#
# ispc-extensions-update.sh
# Installiert bzw. aktualisiert die Extensions aus diesem Repository und ispc-migrate
# nacheinander. Aktualisiert wird, was installiert und älter ist als im Repository.
# Was noch nicht installiert ist, bleibt weg, solange es nicht verlangt wird.
#
# Aufruf als root auf dem ISPConfig-Server:
#   bash tools/ispc-extensions-update.sh              zeigt den Plan und fragt nach
#   bash tools/ispc-extensions-update.sh -n           zeigt nur den Plan
#   bash tools/ispc-extensions-update.sh -y           ohne Rückfrage
#   bash tools/ispc-extensions-update.sh --only=container,appinstaller
#                                                     nur diese Pakete, fehlende werden installiert
#   bash tools/ispc-extensions-update.sh --all        auch alles installieren, was noch fehlt
#   bash tools/ispc-extensions-update.sh [Ordner]     Quellen aus einem anderen Ordner
#
# Quelle ist das Repository, in dem das Skript liegt (Ordner ispconfig-<name>/ und
# ispc-migrate/). Ein Ordner mit Paketen (ispconfig-<name>-<Version>.tar.gz,
# ispc-migrate-<Version>.zip) geht genauso; dann zählt je Paket die neueste Version.
#
# Ablauf:
#   1. Plan: je Paket installierte Version, Version im Ordner und was geschieht.
#   2. Sicherung der ISPConfig-Datenbank (abschaltbar mit --no-backup).
#   3. Je Paket "./install.sh update" (oder "install", wenn es noch fehlt), danach
#      Kontrolle der installierten Version.
#   Beim ersten Fehler hört das Skript auf; die übrigen Pakete bleiben unberührt.
#
# Protokolle und Sicherung: /root/ispc-update-<Datum>-<Uhrzeit>/
# Rückgabewert: 0 = erledigt oder nichts zu tun, 1 = Fehler

set -u
# shellcheck source=lib.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh" || exit 1

DRY=0; YES=0; BACKUP=1; ALL=0; ONLY=""; SOURCE_DIR=""
for arg in "$@"; do
	case "$arg" in
		-n|--dry-run) DRY=1 ;;
		-y|--yes) YES=1 ;;
		--no-backup) BACKUP=0 ;;
		--all) ALL=1 ;;
		--only=*) ONLY="${arg#--only=}" ;;
		-h|--help) sed -n '2,30p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
		-*) echo "Unbekannte Option: $arg" >&2; exit 1 ;;
		*) SOURCE_DIR="$arg" ;;
	esac
done
[ -n "$SOURCE_DIR" ] || SOURCE_DIR="$(default_source_dir)"

fail() { echo "FEHLER: $*" >&2; exit 1; }
[ "$(id -u)" -eq 0 ] || fail "Bitte als root ausführen."
[ -d /usr/local/ispconfig/server ] || fail "ISPConfig nicht gefunden. Das Skript läuft auf dem ISPConfig-Server."
[ -d "$SOURCE_DIR" ] || fail "Ordner $SOURCE_DIR nicht gefunden."
if [ -n "$ONLY" ]; then
	for name in ${ONLY//,/ }; do
		case " $ORDER ispc-migrate " in *" $name "*) ;; *) fail "Unbekanntes Paket in --only: $name (bekannt: $ORDER ispc-migrate)" ;; esac
	done
fi

# ---------------------------------------------------------------- Plan
NAMES=(); KINDS=(); PATHS=(); VERSIONS=(); ACTIONS=()
todo=0
echo "Quelle: $SOURCE_DIR"
echo
printf '%-14s %-12s %-10s %s\n' "Paket" "installiert" "im Ordner" "Aktion"
printf '%-14s %-12s %-10s %s\n' "-----" "-----------" "---------" "------"
for name in $ORDER ispc-migrate; do
	if [ -n "$ONLY" ]; then case ",$ONLY," in *",$name,"*) ;; *) continue ;; esac; fi
	if [ "$name" = "ispc-migrate" ]; then inst="$(installed_migrate)"; else inst="$(installed_ext "$name")"; fi
	found="$(find_source "$name")"
	version="${found%% *}"; rest="${found#* }"; kind="${rest%% *}"; path="${rest#* }"
	if [ -z "$found" ]; then
		action="skip"; text="nicht im Ordner"; version="-"
	elif [ -z "$inst" ]; then
		if [ "$ALL" -eq 1 ] || [ -n "$ONLY" ]; then action="install"; text="installieren"
		else action="skip"; text="nicht installiert (einspielen mit --only=$name oder --all)"; fi
	else
		case "$(compare "$inst" "$version")" in
			older) action="update"; text="aktualisieren" ;;
			same)  action="skip"; text="aktuell, nichts zu tun" ;;
			newer) action="skip"; text="installiert ist neuer, nichts zu tun" ;;
		esac
	fi
	printf '%-14s %-12s %-10s %s\n' "$name" "${inst:--}" "$version" "$text"
	if [ "$action" != "skip" ]; then
		NAMES+=("$name"); KINDS+=("$kind"); PATHS+=("$path"); VERSIONS+=("$version"); ACTIONS+=("$action"); todo=$((todo + 1))
	fi
done
echo

if [ "$todo" -eq 0 ]; then echo "Nichts zu tun."; exit 0; fi
if [ "$todo" -eq 1 ]; then WORD="Paket"; else WORD="Pakete"; fi
if [ "$DRY" -eq 1 ]; then echo "Nur der Plan ($todo $WORD), nichts geändert."; exit 0; fi
if [ "$YES" -ne 1 ]; then
	printf '%s %s einspielen? [j/N] ' "$todo" "$WORD"
	read -r answer
	case "$answer" in j|J|ja|Ja|y|Y) ;; *) echo "Abgebrochen, nichts geändert."; exit 0 ;; esac
fi

LOG_DIR="/root/ispc-update-$(date +%Y%m%d-%H%M%S)"
if ! mkdir -p "$LOG_DIR" || ! chmod 700 "$LOG_DIR"; then fail "Kann $LOG_DIR nicht anlegen."; fi
WORK="$(mktemp -d)" || fail "Kann kein Arbeitsverzeichnis anlegen."
trap 'rm -rf "$WORK"' EXIT

# ---------------------------------------------------------------- Sicherung der Datenbank
if [ "$BACKUP" -eq 1 ]; then
	echo "Sichere die ISPConfig-Datenbank ..."
	CNF="$WORK/my.cnf"; ( umask 077; : > "$CNF" )
	# shellcheck disable=SC2016  # PHP-Code, die Variablen gehören PHP
	php -r 'define("SCRIPT_PATH", "/usr/local/ispconfig/server"); include SCRIPT_PATH."/lib/config.inc.php";
		$p = str_replace(array("\\", "\""), array("\\\\", "\\\""), $conf["db_password"]);
		echo "[client]\nhost=", $conf["db_host"], "\nport=", (empty($conf["db_port"]) ? 3306 : $conf["db_port"]), "\nuser=", $conf["db_user"], "\npassword=\"", $p, "\"\n";
		fwrite(STDERR, $conf["db_database"]);' > "$CNF" 2> "$WORK/dbname" || fail "Kann die Datenbank-Einstellungen von ISPConfig nicht lesen."
	DB_NAME="$(cat "$WORK/dbname")"
	[ -n "$DB_NAME" ] || fail "Kann den Namen der ISPConfig-Datenbank nicht lesen."
	DUMP="$(command -v mariadb-dump || command -v mysqldump)" || fail "mysqldump fehlt (Sicherung abschalten mit --no-backup)."
	set -o pipefail
	"$DUMP" --defaults-extra-file="$CNF" --single-transaction --no-tablespaces "$DB_NAME" 2> "$LOG_DIR/backup.log" | gzip > "$LOG_DIR/$DB_NAME.sql.gz" \
		|| fail "Die Sicherung ist fehlgeschlagen (siehe $LOG_DIR/backup.log). Nichts geändert."
	set +o pipefail
	rm -f "$CNF"
	[ "$(gzip -dc "$LOG_DIR/$DB_NAME.sql.gz" | head -c 200000 | grep -c 'CREATE TABLE')" -gt 0 ] || fail "Die Sicherung ist leer (siehe $LOG_DIR/backup.log). Nichts geändert."
	echo "  $LOG_DIR/$DB_NAME.sql.gz ($(du -h "$LOG_DIR/$DB_NAME.sql.gz" | cut -f1))"
	echo
fi

# ---------------------------------------------------------------- einspielen
done_n=0
for i in "${!NAMES[@]}"; do
	name="${NAMES[$i]}"; kind="${KINDS[$i]}"; path="${PATHS[$i]}"; version="${VERSIONS[$i]}"; action="${ACTIONS[$i]}"
	log="$LOG_DIR/$name.log"; : > "$log"
	printf '[%s/%s] %s %s ... ' "$((i + 1))" "$todo" "$name" "$version"
	stop() { echo "FEHLER"; echo "  $*"; [ -s "$log" ] && { echo "  Ende des Protokolls $log:"; tail -n 15 "$log" | sed 's/^/    /'; }
		echo; echo "Abgebrochen. Eingespielt: $done_n von $todo. Die übrigen Pakete sind unberührt."; exit 1; }
	if [ "$kind" = "dir" ]; then
		src="$path"
	else
		# Paket entpacken und prüfen, ob darin die Version aus dem Dateinamen steckt
		dir="$WORK/$name"; mkdir -p "$dir"
		if [ "$name" = "ispc-migrate" ]; then
			if command -v unzip >/dev/null 2>&1; then unzip -q "$path" -d "$dir" >> "$log" 2>&1
			else python3 -c 'import sys, zipfile; zipfile.ZipFile(sys.argv[1]).extractall(sys.argv[2])' "$path" "$dir" >> "$log" 2>&1; fi || stop "Entpacken fehlgeschlagen."
			src="$dir/ispc-migrate"
		else
			tar xzf "$path" -C "$dir" >> "$log" 2>&1 || stop "Entpacken fehlgeschlagen."
			src="$dir/ispconfig-$name"
		fi
		[ -f "$src/install.sh" ] || stop "install.sh fehlt im Paket."
		inner="$(version_in_dir "$name" "$src")"
		[ "$inner" = "$version" ] || stop "Das Paket enthält Version ${inner:-?}, der Dateiname sagt $version."
	fi
	if [ "$name" = "ispc-migrate" ]; then
		( cd "$src" && bash ./install.sh ) >> "$log" 2>&1 || stop "install.sh meldet einen Fehler."
		now="$(installed_migrate)"
	else
		( cd "$src" && bash ./install.sh "$action" ) >> "$log" 2>&1 || stop "install.sh $action meldet einen Fehler."
		now="$(installed_ext "$name")"
	fi
	[ "$now" = "$version" ] || stop "Nach dem Lauf ist Version ${now:-keine} installiert, erwartet war $version."
	echo "ok"
	# was die Installer zu umgestellten Websites melden
	[ "$name" = "ispc-migrate" ] || grep -i -E 'website|umgestellt|switched' "$log" | tail -n 4 | sed 's/^/      /'
	done_n=$((done_n + 1))
done

echo
echo "Fertig: $done_n $WORD eingespielt. Protokolle: $LOG_DIR"
echo "Im Panel einmal ab- und wieder anmelden (ISPConfig lädt Menüs und Plugins bei der Anmeldung)."
echo "ISPConfig schreibt geänderte vHosts innerhalb einer Minute neu. Danach prüfen:"
echo "  nginx -t"
echo "  je eine Website mit Reverse-Proxy-Location und mit Container-Weiterleitung aufrufen"
exit 0
