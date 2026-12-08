#!/bin/bash
# ISPConfig extension "localca" - install / update / uninstall
#
#   ./install.sh install            fresh installation (run on EVERY server, master first)
#   ./install.sh update             update an existing installation (every server)
#   ./install.sh uninstall
#
# Works around three problems of the ISPConfig 3.3.2p1 extension framework
# (same workarounds as the container/webpresets/dbversions/appinstaller extensions):
#   1. the ISPConfig DB user has no DDL rights, but the framework runs the install SQL with it
#      -> CREATE/ALTER/DROP/INDEX are granted for the duration of the run and revoked afterwards
#   2. LOGLEVEL_INFO is undefined in the server context -> defined before the framework is loaded
#   3. master grants are never applied (operator precedence bug) -> applied here for all ispcsrv* users
set -euo pipefail

EXT=localca
ISPC=/usr/local/ispconfig
EXTDIR=$ISPC/extensions/$EXT
SRC="$(cd "$(dirname "$0")" && pwd)/$EXT"
LOCK=$ISPC/server/temp/.ispconfig_lock
MODE="${1:-}"

msg()  { echo -e "\e[1m[localca]\e[0m $*"; }
fail() { echo -e "\e[31m[localca] FEHLER:\e[0m $*" >&2; exit 1; }

[ "$(id -u)" = "0" ] || fail "Bitte als root ausführen."
[ -f $ISPC/server/lib/config.inc.php ] || fail "ISPConfig nicht gefunden ($ISPC)."
[ -f $ISPC/server/lib/classes/extension_installer.inc.php ] || fail "ISPConfig ab Version 3.3.2 erforderlich (Extension-Framework fehlt)."
case "$MODE" in install|update|uninstall) ;; *) echo "Aufruf: $0 install|update|uninstall"; exit 1;; esac
if [ "$MODE" != "uninstall" ]; then [ -d "$SRC" ] || fail "Quellverzeichnis $SRC fehlt."; fi

ISPC_VERSION=$(php -r "include '$ISPC/server/lib/config.inc.php'; echo ISPC_APP_VERSION;" 2>/dev/null || echo 0)
if php -r "exit(version_compare('$ISPC_VERSION', '3.3.2', '<') && strpos('$ISPC_VERSION','dev')===false ? 0 : 1);"; then
	fail "ISPConfig $ISPC_VERSION gefunden, benötigt wird 3.3.2 oder neuer."
fi

# --- MySQL root access (for the temporary DDL grants and the master grants)
MYSQL_ROOT=()
detect_mysql_root() {
	local u p h
	if [ -r $ISPC/server/lib/mysql_clientdb.conf ]; then
		u=$(php -r "include '$ISPC/server/lib/mysql_clientdb.conf'; echo \$clientdb_user;")
		p=$(php -r "include '$ISPC/server/lib/mysql_clientdb.conf'; echo \$clientdb_password;")
		h=$(php -r "include '$ISPC/server/lib/mysql_clientdb.conf'; echo \$clientdb_host;")
		if [ -n "$u" ]; then
			DEFAULTS=$(mktemp); chmod 600 "$DEFAULTS"
			printf '[client]\nuser="%s"\npassword="%s"\nhost="%s"\n' "$u" "${p//\"/\\\"}" "${h:-localhost}" > "$DEFAULTS"
			if mysql --defaults-extra-file="$DEFAULTS" -e "SELECT 1" >/dev/null 2>&1; then MYSQL_ROOT=(mysql --defaults-extra-file="$DEFAULTS"); return 0; fi
			rm -f "$DEFAULTS"
		fi
	fi
	if mysql -u root -e "SELECT 1" >/dev/null 2>&1; then MYSQL_ROOT=(mysql -u root); return 0; fi
	if [ -r /etc/mysql/debian.cnf ] && mysql --defaults-file=/etc/mysql/debian.cnf -e "SELECT 1" >/dev/null 2>&1; then MYSQL_ROOT=(mysql --defaults-file=/etc/mysql/debian.cnf); return 0; fi
	return 1
}

DB_USER=$(php -r "include '$ISPC/server/lib/config.inc.php'; echo \$conf['db_user'];")
DB_NAME=$(php -r "include '$ISPC/server/lib/config.inc.php'; echo \$conf['db_database'];")
MASTER_HOST=$(php -r "include '$ISPC/server/lib/config.inc.php'; echo \$conf['dbmaster_host'];")
DB_HOST=$(php -r "include '$ISPC/server/lib/config.inc.php'; echo \$conf['db_host'];")
IS_MASTER=0
if [ -z "$MASTER_HOST" ] || [ "$MASTER_HOST" = "$DB_HOST" ]; then IS_MASTER=1; fi

GRANTED=0
grant_ddl() {
	detect_mysql_root || fail "Kein MySQL-root-Zugang (mysql_clientdb.conf, root-Socket, debian.cnf) – Tabellen können nicht angelegt werden."
	mapfile -t HOSTS < <("${MYSQL_ROOT[@]}" -N -e "SELECT Host FROM mysql.user WHERE User='$DB_USER'")
	for h in "${HOSTS[@]}"; do
		"${MYSQL_ROOT[@]}" -e "GRANT CREATE, ALTER, DROP, INDEX ON \`$DB_NAME\`.* TO '$DB_USER'@'$h'"
	done
	GRANTED=1
}
revoke_ddl() {
	if [ "$GRANTED" = "1" ]; then
		for h in "${HOSTS[@]}"; do
			"${MYSQL_ROOT[@]}" -e "REVOKE CREATE, ALTER, DROP, INDEX ON \`$DB_NAME\`.* FROM '$DB_USER'@'$h'" || true
		done
		GRANTED=0
	fi
}
apply_master_grants() {
	[ "$IS_MASTER" = "1" ] || return 0
	[ -f "$EXTDIR/install/master_grants.list" ] || return 0
	mapfile -t SRV < <("${MYSQL_ROOT[@]}" -N -e "SELECT CONCAT(\"'\",User,\"'@'\",Host,\"'\") FROM mysql.user WHERE User LIKE 'ispcsrv%'")
	[ "${#SRV[@]}" -gt 0 ] || return 0
	while IFS= read -r line; do
		line="${line%%#*}"; line="$(echo "$line" | tr -d ' ')"; [ -n "$line" ] || continue
		t="${line%%:*}"; p="${line#*:}"
		[[ "$t" =~ ^${EXT}_[a-z_]+$ ]] || continue
		[[ "$p" =~ ^(SELECT|INSERT|UPDATE|DELETE)(,(SELECT|INSERT|UPDATE|DELETE))*$ ]] || continue
		for u in "${SRV[@]}"; do
			"${MYSQL_ROOT[@]}" -e "GRANT $p ON \`$DB_NAME\`.\`$t\` TO $u" && msg "Rechte $p auf $t für $u"
		done
	done < "$EXTDIR/install/master_grants.list"
}

# --- keep server.php / cron.php away while files are replaced
hold_lock() {
	local pid=""
	for _ in $(seq 1 60); do
		pid=""
		if [ -f "$LOCK" ]; then
			pid=$(cat "$LOCK" 2>/dev/null || true)
			if [ -n "$pid" ] && [ "$pid" != "$$" ] && [ -d "/proc/$pid" ]; then sleep 2; continue; fi
		fi
		pid=""
		break
	done
	[ -z "$pid" ] || echo "WARNUNG: server.php/cron.php (PID $pid) läuft nach 2 Minuten noch, die Dateien werden trotzdem ersetzt." >&2
	echo $$ > "$LOCK"
}
# only remove the lock this script holds: the EXIT trap also runs when the script stops before
# hold_lock, and then the file is the lock of a running server.php or cron.php
release_lock() {
	if [ -f "$LOCK" ] && [ "$(cat "$LOCK" 2>/dev/null || true)" = "$$" ]; then rm -f "$LOCK"; fi
}

cleanup() { revoke_ddl; release_lock; [ -n "${DEFAULTS:-}" ] && rm -f "$DEFAULTS"; }
trap cleanup EXIT

# --- PHP runner with the ISPConfig server environment
run_php() {
	php -d error_reporting=E_ALL\&~E_NOTICE\&~E_DEPRECATED -r '
define("SCRIPT_PATH", "/usr/local/ispconfig/server");
$_SERVER["SCRIPT_FILENAME"] = SCRIPT_PATH."/server.php";
chdir(SCRIPT_PATH);
require SCRIPT_PATH."/lib/config.inc.php";
if(!defined("LOGLEVEL_INFO")) define("LOGLEVEL_INFO", 1);
require SCRIPT_PATH."/lib/app.inc.php";
$app->setCaller("localca-install");
$app->uses("extension_installer,system");
$app->load("extension_installer_base");
'"$1"
}

whitelist_ids() {
	local custom=$ISPC/security/ids.whitelist.custom
	[ -f "$custom" ] || cp $ISPC/security/ids.whitelist "$custom"
	sed -i '/# localca-begin/,/# localca-end/d' "$custom"
	cat >> "$custom" <<'EOT'
# localca-begin
admin:/localca/ca.php:POST.ca_name
admin:/localca/ca.php:POST.constraints
# localca-end
EOT
	chown ispconfig:ispconfig "$custom" 2>/dev/null || true
}
unwhitelist_ids() {
	local custom=$ISPC/security/ids.whitelist.custom
	[ -f "$custom" ] && sed -i '/# localca-begin/,/# localca-end/d' "$custom" || true
}

copy_files() {
	mkdir -p "$EXTDIR"
	# keep framework state files (active, dbversion, license)
	rsync -a --delete --exclude=/active --exclude=/dbversion --exclude=/license "$SRC/" "$EXTDIR/"
	chown -R root:root "$EXTDIR"
	chmod 750 "$EXTDIR"
	find "$EXTDIR" -type d -exec chmod 750 {} +
	find "$EXTDIR" -type f -exec chmod 640 {} +
}

checks() {
	php -r 'exit(function_exists("openssl_csr_sign") ? 0 : 1);' || fail "PHP-Erweiterung openssl fehlt (CLI)."
	command -v rsync >/dev/null || fail "rsync fehlt (apt install rsync)."
	if ! command -v update-ca-certificates >/dev/null && ! command -v update-ca-trust >/dev/null; then
		msg "Hinweis: weder update-ca-certificates noch update-ca-trust gefunden – die CA wird auf diesem Server nicht in den Vertrauensspeicher eingetragen."
	fi
}

case "$MODE" in
install)
	[ -d "$EXTDIR" ] && fail "Bereits installiert – bitte './install.sh update' verwenden."
	checks
	hold_lock
	copy_files
	grant_ddl
	run_php '
if(!$app->extension_installer->install_extension("localca", null, false)) {
	echo implode("\n", $app->extension_installer->getErrors()), "\n"; exit(1);
}
$app->extension_installer->scan_extensions();
echo "Extension installiert.\n";
'
	apply_master_grants
	revoke_ddl
	whitelist_ids
	release_lock
	if [ "$IS_MASTER" = "1" ]; then
		msg "Fertig. Aus ISPConfig ab- und wieder anmelden; dann System → Lokale CA → CA erstellen."
	else
		msg "Fertig. Dieser Server übernimmt die CA automatisch in seinen Vertrauensspeicher."
	fi
	;;
update)
	[ -d "$EXTDIR" ] || fail "Nicht installiert – bitte './install.sh install' verwenden."
	checks
	hold_lock
	copy_files
	grant_ddl
	run_php '
require_once "/usr/local/ispconfig/extensions/localca/install/installer.php";
$inst = new localca_installer();
$inst->update("localca");
if(!$app->extension_installer->run_sql_migrations("localca")) { echo implode("\n", $app->extension_installer->getErrors()), "\n"; exit(1); }
$app->extension_installer->register_master_grants("localca");
$inst->enable("localca");
$app->extension_installer->scan_extensions();
echo "Extension aktualisiert.\n";
'
	apply_master_grants
	revoke_ddl
	whitelist_ids
	release_lock
	msg "Fertig. Aus ISPConfig ab- und wieder anmelden (Menü)."
	;;
uninstall)
	[ -d "$EXTDIR" ] || fail "Nicht installiert."
	hold_lock
	grant_ddl
	run_php '
$app->extension_installer->uninstall_extension("localca");
$app->extension_installer->scan_extensions();
echo "Extension entfernt.\n";
'
	revoke_ddl
	unwhitelist_ids
	TS=$(date +%Y%m%d-%H%M%S)
	if [ -d /var/lib/ispconfig-localca ]; then
		mv /var/lib/ispconfig-localca /var/lib/ispconfig-localca.uninstalled-$TS
		chmod 700 /var/lib/ispconfig-localca.uninstalled-$TS
		msg "CA-Schlüssel archiviert: /var/lib/ispconfig-localca.uninstalled-$TS (root, 0700)."
	fi
	release_lock
	msg "Fertig. Ausgestellte Zertifikate bleiben in den Websites, bis sie ablaufen oder ersetzt werden."
	;;
esac
