#!/bin/bash
# ISPConfig-Extension "dbversions" – Installation, Update, Deinstallation
#
#   ./install.sh install      Neuinstallation (auf JEDEM Server, Master zuerst)
#   ./install.sh update       Update auf diese Version
#   ./install.sh uninstall    Entfernen (Container werden gestoppt, Daten bleiben)
#
# Umgeht drei Fehler in ISPConfig 3.3.2p1, die jede Extension mit SQL-Dateien betreffen:
#   1. Der ISPConfig-DB-Benutzer darf kein CREATE/ALTER/DROP – Rechte werden nur für die Dauer
#      der Installation vergeben und danach wieder entzogen.
#   2. LOGLEVEL_INFO ist im Server-Kontext nicht definiert (Fatal Error unter PHP 8).
#   3. Master-Grants für Slave-Server (ispcsrv*) werden nie sofort angewendet.

set -euo pipefail

NAME=dbversions
ISPC=/usr/local/ispconfig
SRC="$(cd "$(dirname "$0")" && pwd)/$NAME"
DST="$ISPC/extensions/$NAME"
ACTION="${1:-}"
FORCE="${2:-}"

die() { echo "Fehler: $*" >&2; exit 1; }
info() { echo "==> $*"; }

[ "$(id -u)" -eq 0 ] || die "bitte als root ausführen"
[ -d "$ISPC/server" ] || die "ISPConfig nicht gefunden ($ISPC)"
[ -f "$SRC/install/installer.php" ] || die "Extension-Dateien nicht gefunden ($SRC)"
case "$ACTION" in install|update|uninstall) ;; *) echo "Aufruf: $0 install|update|uninstall [--force]"; exit 1;; esac

PHP=$(command -v php) || die "php nicht gefunden"
VERSION=$(cat "$SRC/version")

# ISPConfig-Version prüfen (mind. 3.3.2)
ISPC_VERSION=$($PHP -r 'define("SCRIPT_PATH","/usr/local/ispconfig/server"); @include "/usr/local/ispconfig/server/lib/config.inc.php"; echo defined("ISPC_APP_VERSION") ? ISPC_APP_VERSION : "";' 2>/dev/null || true)
if [ -n "$ISPC_VERSION" ] && ! $PHP -r "exit(version_compare(preg_replace('/p\d+$/','','$ISPC_VERSION'), '3.3.2', '>=') ? 0 : 1);"; then
	die "ISPConfig $ISPC_VERSION ist zu alt, nötig ist 3.3.2 oder neuer"
fi

# Datenbank-Zugang der Server-Konfiguration
read -r DB_HOST DB_NAME DB_USER < <($PHP -r 'define("SCRIPT_PATH","/usr/local/ispconfig/server"); include "/usr/local/ispconfig/server/lib/config.inc.php"; echo $conf["db_host"]," ",$conf["db_database"]," ",$conf["db_user"],"\n";')

mysql_root() {
	# Root-Zugang: mysql_clientdb.conf von ISPConfig, sonst Root über den Socket
	local cnf rc
	cnf=$(mktemp); chmod 600 "$cnf"
	if [ -r "$ISPC/server/lib/mysql_clientdb.conf" ]; then
		$PHP -r '
			include "/usr/local/ispconfig/server/lib/mysql_clientdb.conf";
			$q = function($v) { return "\"".addcslashes((string)$v, "\\\"")."\""; };
			echo "[client]\nuser=".$q($clientdb_user)."\npassword=".$q($clientdb_password)."\nhost=".$q($clientdb_host ?: "localhost")."\n";
		' > "$cnf" 2>/dev/null || true
	fi
	if [ -s "$cnf" ] && mysql --defaults-extra-file="$cnf" -e "SELECT 1" >/dev/null 2>&1; then
		rc=0; mysql --defaults-extra-file="$cnf" "$@" || rc=$?
		rm -f "$cnf"; return $rc
	fi
	rm -f "$cnf"
	mysql "$@"
}

GRANTED=0
grant_ddl() {
	local hosts
	hosts=$(mysql_root -N -e "SELECT Host FROM mysql.user WHERE User = '$DB_USER'" 2>/dev/null || true)
	[ -n "$hosts" ] || { echo "   Hinweis: DB-Benutzer $DB_USER nicht gefunden, DDL-Rechte nicht vergeben"; return 0; }
	for h in $hosts; do
		mysql_root -e "GRANT CREATE, ALTER, DROP, INDEX ON \`$DB_NAME\`.* TO '$DB_USER'@'$h'" || die "konnte DDL-Rechte nicht vergeben"
	done
	GRANTED=1
}
revoke_ddl() {
	[ "$GRANTED" -eq 1 ] || return 0
	local hosts
	hosts=$(mysql_root -N -e "SELECT Host FROM mysql.user WHERE User = '$DB_USER'" 2>/dev/null || true)
	for h in $hosts; do
		mysql_root -e "REVOKE CREATE, ALTER, DROP, INDEX ON \`$DB_NAME\`.* FROM '$DB_USER'@'$h'" 2>/dev/null || true
	done
	GRANTED=0
}
trap revoke_ddl EXIT

apply_master_grants() {
	# Rechte aus master_grants.list an alle ispcsrv*-Benutzer (nur auf dem Master, nur wenn vorhanden)
	local users line table privs
	users=$(mysql_root -N -e "SELECT CONCAT(User,'@',Host) FROM mysql.user WHERE User LIKE 'ispcsrv%'" 2>/dev/null || true)
	[ -n "$users" ] || return 0
	while IFS= read -r line; do
		line="${line%%#*}"; line="$(echo "$line" | tr -d '[:space:]')"
		[ -n "$line" ] || continue
		table="${line%%:*}"; privs="${line#*:}"
		[[ "$table" =~ ^${NAME}_[a-z0-9_]+$ ]] || continue
		[[ "$privs" =~ ^(SELECT|INSERT|UPDATE|DELETE)(,(SELECT|INSERT|UPDATE|DELETE))*$ ]] || continue
		for u in $users; do
			mysql_root -e "GRANT $privs ON \`$DB_NAME\`.\`$table\` TO '${u%@*}'@'${u#*@}'" 2>/dev/null || true
		done
	done < "$DST/install/master_grants.list"
	info "Master-Grants für Slave-Server angewendet"
}

run_framework() {
	local tmp
	tmp=$(mktemp --suffix=.php)
	cat > "$tmp" <<'PHPEOF'
<?php
define('SCRIPT_PATH', '/usr/local/ispconfig/server');
chdir('/usr/local/ispconfig/server');
require SCRIPT_PATH.'/lib/config.inc.php';
if(!defined('LOGLEVEL_INFO')) define('LOGLEVEL_INFO', 1);
require SCRIPT_PATH.'/lib/app.inc.php';
$app->setCaller('server');
require_once SCRIPT_PATH.'/lib/classes/extension_installer_base.inc.php';
$app->uses('extension_installer');
$ei = $app->extension_installer;
$name = 'dbversions';
$action = $argv[1];
$ok = true;
if($action == 'install') {
	$ok = $ei->install_extension($name, null, false);
} elseif($action == 'update') {
	require_once $ei->getExtensionBasedir().'/'.$name.'/install/installer.php';
	$inst = new dbversions_installer();
	$inst->update($name);
	$ok = $ei->run_sql_migrations($name) && $ei->register_master_grants($name);
	if($ok) $inst->enable($name);
} elseif($action == 'disable_hooks') {
	require_once $ei->getExtensionBasedir().'/'.$name.'/install/installer.php';
	$inst = new dbversions_installer();
	$inst->disable($name);
} elseif($action == 'uninstall') {
	$ok = $ei->uninstall_extension($name);
}
$ei->scan_extensions();
foreach($ei->getErrors() as $e) fwrite(STDERR, "   ".$e."\n");
exit($ok ? 0 : 1);
PHPEOF
	$PHP -q -d open_basedir= -d disable_functions= "$tmp" "$1"
	local rc=$?
	rm -f "$tmp"
	return $rc
}

copy_files() {
	mkdir -p "$ISPC/extensions"
	mkdir -p "$DST"
	# Laufzeitdateien des Frameworks (active, dbversion) bleiben erhalten
	rsync -a --delete --exclude /active --exclude /dbversion --exclude /.fresh_install "$SRC/" "$DST/"
	chown -R root:root "$DST"
	chmod -R go-w "$DST"
	chmod 750 "$DST"
}

check_docker() {
	if command -v docker >/dev/null 2>&1 && docker version --format '{{.Server.Version}}' >/dev/null 2>&1; then
		info "Docker $(docker version --format '{{.Server.Version}}') gefunden"
	else
		echo "   Hinweis: Docker läuft auf diesem Server nicht. Container-Datenbanken sind hier erst nach der Installation von Docker CE möglich."
	fi
}

case "$ACTION" in
install)
	[ ! -f "$DST/active" ] || die "bereits installiert – für ein Update ./install.sh update verwenden"
	info "Installiere $NAME $VERSION"
	check_docker
	copy_files
	grant_ddl
	run_framework install || die "Installation fehlgeschlagen (Details: /var/log/ispconfig/ispconfig.log)"
	apply_master_grants
	revoke_ddl
	info "Fertig. Aus ISPConfig ab- und wieder anmelden, dann unter System → Datenbank-Versionen den Server prüfen."
	;;
update)
	[ -d "$DST" ] || die "nicht installiert – ./install.sh install verwenden"
	info "Aktualisiere $NAME auf $VERSION"
	copy_files
	grant_ddl
	run_framework update || die "Update fehlgeschlagen (Details: /var/log/ispconfig/ispconfig.log)"
	apply_master_grants
	revoke_ddl
	info "Fertig. Aus ISPConfig ab- und wieder anmelden."
	;;
uninstall)
	[ -d "$DST" ] || die "nicht installiert"
	COUNT=$(mysql_root -N -e "SELECT COUNT(*) FROM \`$DB_NAME\`.dbversions_database" 2>/dev/null || echo 0)
	if [ "$COUNT" -gt 0 ] && [ "$FORCE" != "--force" ]; then
		die "es gibt noch $COUNT Container-Datenbank(en). Erst im Panel löschen oder mit --force deinstallieren (Container werden gestoppt, die Daten bleiben unter /var/lib/ispconfig-dbversions)."
	fi
	info "Entferne $NAME"
	KEEP_TABLES=0
	if [ "$COUNT" -gt 0 ]; then
		# Mit --force bleiben die Tabellen stehen: eine spätere Neuinstallation übernimmt die Datenbanken wieder
		KEEP_TABLES=1
		rm -f "$DST"/install/uninstall_node.sql "$DST"/install/uninstall_master.sql
	fi
	grant_ddl
	run_framework uninstall || die "Deinstallation fehlgeschlagen"
	revoke_ddl
	rm -f "$ISPC"/interface/temp/dbversions_database_edit_*.htm "$ISPC"/interface/temp/dbv_adminer_*.json
	if [ "$KEEP_TABLES" -eq 1 ]; then
		info "Fertig. Container gestoppt; Tabellen, Daten (/var/lib/ispconfig-dbversions) und Backups (/var/backup/dbversions) bleiben erhalten. ./install.sh install startet die Datenbanken wieder."
	else
		info "Fertig. Backups bleiben unter /var/backup/dbversions erhalten."
	fi
	;;
esac
