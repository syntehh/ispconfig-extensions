#!/bin/bash
# ISPConfig extension "appinstaller" - install / update / uninstall
#
#   ./install.sh install            fresh installation (run on EVERY server, master first)
#   ./install.sh update             update an existing installation (every server)
#   ./install.sh uninstall [--force]
#
# Works around three problems of the ISPConfig 3.3.2p1 extension framework
# (same workarounds as the container/webpresets/dbversions extensions):
#   1. the ISPConfig DB user has no DDL rights, but the framework runs the install SQL with it
#      -> CREATE/ALTER/DROP/INDEX are granted for the duration of the run and revoked afterwards
#   2. LOGLEVEL_INFO is undefined in the server context -> defined before the framework is loaded
#   3. master grants are never applied (operator precedence bug) -> applied here for all ispcsrv* users
set -euo pipefail

EXT=appinstaller
ISPC=/usr/local/ispconfig
EXTDIR=$ISPC/extensions/$EXT
SRC="$(cd "$(dirname "$0")" && pwd)/$EXT"
LOCK=$ISPC/server/temp/.ispconfig_lock
MODE="${1:-}"
FORCE="${2:-}"

msg()  { echo -e "\e[1m[appinstaller]\e[0m $*"; }
fail() { echo -e "\e[31m[appinstaller] FEHLER:\e[0m $*" >&2; exit 1; }

[ "$(id -u)" = "0" ] || fail "Bitte als root ausführen."
[ -f $ISPC/server/lib/config.inc.php ] || fail "ISPConfig nicht gefunden ($ISPC)."
[ -f $ISPC/server/lib/classes/extension_installer.inc.php ] || fail "ISPConfig ab Version 3.3.2 erforderlich (Extension-Framework fehlt)."
case "$MODE" in install|update|uninstall) ;; *) echo "Aufruf: $0 install|update|uninstall [--force]"; exit 1;; esac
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
$app->setCaller("appinstaller-install");
$app->uses("extension_installer,system");
$app->load("extension_installer_base");
'"$1"
}

whitelist_ids() {
	local custom=$ISPC/security/ids.whitelist.custom
	[ -f "$custom" ] || cp $ISPC/security/ids.whitelist "$custom"
	sed -i '/# appinstaller-begin/,/# appinstaller-end/d' "$custom"
	cat >> "$custom" <<'EOF'
# appinstaller-begin
any:/appinstaller/app_install.php:POST.site_title
any:/appinstaller/app_install.php:POST.admin_password
any:/appinstaller/app_install.php:POST.admin_user
any:/appinstaller/app_install.php:POST.install_path
admin:/appinstaller/server_edit.php:POST.disabled_apps
# appinstaller-end
EOF
	chown ispconfig:ispconfig "$custom" 2>/dev/null || true
}
unwhitelist_ids() {
	local custom=$ISPC/security/ids.whitelist.custom
	[ -f "$custom" ] && sed -i '/# appinstaller-begin/,/# appinstaller-end/d' "$custom" || true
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

auto_enable_server() {
	[ "$IS_MASTER" = "1" ] || return 0
	run_php '
$sid = (int)$conf["server_id"];
$docker = 0; exec("docker version --format \"{{.Server.Version}}\" 2>/dev/null", $o, $docker);
$docker_ok = ($docker === 0) ? "y" : "n";
$r = $app->dbmaster->queryOneRecord("SELECT server_id FROM appinstaller_server WHERE server_id = ?", $sid);
if(!$r) {
	$app->dbmaster->query("INSERT INTO appinstaller_server (server_id, enabled, allow_programs, allow_containers, docker_ok, updated) VALUES (?, ?, ?, ?, ?, ?)", $sid, "y", "y", $docker_ok, $docker_ok, time());
	echo "Server $sid freigeschaltet (Programme: ja, Container: ".($docker_ok == "y" ? "ja" : "nein – Docker läuft nicht").")\n";
} else {
	$app->dbmaster->query("UPDATE appinstaller_server SET docker_ok = ? WHERE server_id = ?", $docker_ok, $sid);
}
'
}

case "$MODE" in
install)
	[ -d "$EXTDIR" ] && fail "Bereits installiert – bitte './install.sh update' verwenden."
	command -v rsync >/dev/null || fail "rsync fehlt (apt install rsync)."
	hold_lock
	copy_files
	grant_ddl
	run_php '
if(!$app->extension_installer->install_extension("appinstaller", null, false)) {
	echo implode("\n", $app->extension_installer->getErrors()), "\n"; exit(1);
}
$app->extension_installer->scan_extensions();
echo "Extension installiert.\n";
'
	apply_master_grants
	revoke_ddl
	whitelist_ids
	auto_enable_server
	release_lock
	msg "Fertig. Aus ISPConfig ab- und wieder anmelden; dann unter Webseiten → Apps installieren."
	msg "Kunden: Limits → App-Installer (Programme Standard unbegrenzt, Container-Apps Standard 0)."
	;;
update)
	[ -d "$EXTDIR" ] || fail "Nicht installiert – bitte './install.sh install' verwenden."
	hold_lock
	copy_files
	grant_ddl
	run_php '
require_once "/usr/local/ispconfig/extensions/appinstaller/install/installer.php";
$inst = new appinstaller_installer();
$inst->update("appinstaller");
if(!$app->extension_installer->run_sql_migrations("appinstaller")) { echo implode("\n", $app->extension_installer->getErrors()), "\n"; exit(1); }
$app->extension_installer->register_master_grants("appinstaller");
$inst->enable("appinstaller");
$app->extension_installer->scan_extensions();
echo "Extension aktualisiert.\n";
'
	if [ "$IS_MASTER" = "1" ] && [ -f "$ISPC/interface/web/appinstaller/lib/appinstaller_panel.inc.php" ]; then
		# 1.3.0: container apps forwarded with the redirect type "proxy" get the forwarding as nginx
		# directives instead, so their website keeps its own access and error log
		run_php '
require_once "/usr/local/ispconfig/interface/web/appinstaller/lib/appinstaller_panel.inc.php";
foreach(appinstaller_panel::migrate_legacy_proxies() as $m) echo $m, "\n";
' || true
	fi
	apply_master_grants
	revoke_ddl
	whitelist_ids
	auto_enable_server
	release_lock
	msg "Fertig. Aus ISPConfig ab- und wieder anmelden (Menü und Plugin-Cache)."
	;;
uninstall)
	[ -d "$EXTDIR" ] || fail "Nicht installiert."
	N=$(docker ps -a --filter label=ispconfig.appinstaller --format '{{.Names}}' 2>/dev/null | wc -l || echo 0)
	if [ "$N" -gt 0 ] && [ "$FORCE" != "--force" ]; then
		fail "Es gibt noch $N Container von Container-Apps. Erst im Panel entfernen oder mit '--force' stoppen (Daten bleiben erhalten)."
	fi
	hold_lock
	if [ "$N" -gt 0 ]; then
		for p in $(docker ps -a --filter label=ispconfig.appinstaller --format '{{.Label "com.docker.compose.project"}}' | sort -u); do
			[ -f /var/lib/ispconfig-appinstaller/apps/${p#ispc-app}/docker-compose.yml ] && \
				docker compose -p "$p" -f /var/lib/ispconfig-appinstaller/apps/${p#ispc-app}/docker-compose.yml down --remove-orphans >/dev/null 2>&1 || \
				docker ps -aq --filter label=com.docker.compose.project=$p | xargs -r docker rm -f >/dev/null
			msg "Container-App $p gestoppt."
		done
	fi
	if [ "$IS_MASTER" = "1" ]; then
		# websites of removed container apps must not keep forwarding to a port nobody listens on
		run_php '
$rows = $app->db->queryAllRecords("SELECT * FROM appinstaller_instance WHERE kind = ?", "container");
foreach((array)$rows as $r) {
	$ch = json_decode((string)$r["web_changes"], true);
	if(empty($ch["proxy"])) continue;
	$w = $app->db->queryOneRecord("SELECT domain_id, redirect_type, redirect_path, nginx_directives, directive_snippets_id FROM web_domain WHERE domain_id = ?", $r["parent_domain_id"]);
	if($w && !empty($ch["proxy_block"])) {
		// forwarding as a block in the nginx directives (1.3.0 and newer)
		$new = trim(preg_replace("/\\R?# appinstaller:begin ".intval($r["id"])."\\R.*?# appinstaller:end ".intval($r["id"])."[^\\S\\r\\n]*/s", "", (string)$w["nginx_directives"]));
		if($new === trim((string)$w["nginx_directives"])) continue;
		$upd = array("nginx_directives" => $new);
		if(!empty($ch["snippet_prev"]) && intval($w["directive_snippets_id"]) == 0) $upd["directive_snippets_id"] = intval($ch["snippet_prev"]);
		$app->db->datalogUpdate("web_domain", $upd, "domain_id", $w["domain_id"]);
		echo "Weiterleitung der Website ".$w["domain_id"]." zurückgesetzt\n";
		continue;
	}
	if(!$w || $w["redirect_type"] != "proxy" || $w["redirect_path"] != "http://127.0.0.1:".intval($ch["proxy"])."/") continue;
	$prev = isset($ch["redirect_prev"]) ? $ch["redirect_prev"] : array();
	$app->db->datalogUpdate("web_domain", array("redirect_type" => (string)@$prev["redirect_type"], "redirect_path" => (string)@$prev["redirect_path"], "proxy_directives" => (string)@$prev["proxy_directives"]), "domain_id", $w["domain_id"]);
	echo "Weiterleitung der Website ".$w["domain_id"]." zurückgesetzt\n";
}
' || true
	fi
	grant_ddl
	run_php '
$app->extension_installer->uninstall_extension("appinstaller");
$app->extension_installer->scan_extensions();
echo "Extension entfernt.\n";
'
	revoke_ddl
	unwhitelist_ids
	# per-app state (compose files, secrets) and logs belong to the removed app records
	TS=$(date +%Y%m%d-%H%M%S)
	for d in apps logs jobs; do
		[ -d /var/lib/ispconfig-appinstaller/$d ] && mv /var/lib/ispconfig-appinstaller/$d /var/lib/ispconfig-appinstaller/$d.uninstalled-$TS
	done
	release_lock
	msg "Fertig. Installierte Programme bleiben in den Websites, Daten der Container-Apps unter private/apps/ ebenfalls."
	msg "Compose-Dateien und Protokolle: /var/lib/ispconfig-appinstaller/*.uninstalled-$TS"
	;;
esac
