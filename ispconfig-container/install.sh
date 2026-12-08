#!/bin/bash
#
# Local installer for the ISPConfig extension "container".
#
# ISPConfig 3.3 installs extensions from repo.ispconfig.com. This extension is
# not in that repository, so this script copies it to
# /usr/local/ispconfig/extensions/container and then calls the same framework
# functions "ispc extension install/update" would call (SQL scopes, master
# grants, file.list, monitor data).
#
# Usage (as root, on EVERY server of the setup, master first):
#   ./install.sh install     first installation
#   ./install.sh update      after unpacking a newer version
#   ./install.sh uninstall   remove containers, tables and files
#
set -euo pipefail

ACTION="${1:-install}"
NAME="container"
SRC_DIR="$(cd "$(dirname "$0")" && pwd)/${NAME}"
ISPC_DIR="/usr/local/ispconfig"
EXT_DIR="${ISPC_DIR}/extensions/${NAME}"

die() { echo "ERROR: $*" >&2; exit 1; }

[ "$(id -u)" -eq 0 ] || die "run as root"
[ -f "${ISPC_DIR}/server/lib/config.inc.php" ] || die "ISPConfig server not found in ${ISPC_DIR}"
[ -f "${ISPC_DIR}/server/lib/classes/extension_installer.inc.php" ] || die "this ISPConfig has no extension framework (3.3.2 or newer required)"

VERSION=$(php -r 'include "/usr/local/ispconfig/server/lib/config.inc.php"; echo ISPC_APP_VERSION;' 2>/dev/null || true)
if [ -n "${VERSION}" ] && [ "${VERSION}" != "dev" ]; then
	php -r 'exit(version_compare(preg_replace("/p[0-9]+$/","",$argv[1]), "3.3.2", ">=") ? 0 : 1);' "${VERSION}" \
		|| die "ISPConfig ${VERSION} found, 3.3.2 or newer required (limit registry)"
fi

copy_files() {
	[ -d "${SRC_DIR}" ] || die "extension source ${SRC_DIR} not found"
	mkdir -p "${ISPC_DIR}/extensions"
	mkdir -p "${EXT_DIR}"
	# replace the package content, keep the framework owned files
	# (dbversion, active, license) so files removed in a new version disappear
	find "${EXT_DIR}" -mindepth 1 -maxdepth 1 ! -name dbversion ! -name active ! -name license -exec rm -rf {} +
	( cd "${SRC_DIR}" && tar cf - . ) | ( cd "${EXT_DIR}" && tar xf - )
	chown -R root:ispconfig "${EXT_DIR}"
	find "${EXT_DIR}" -type d -exec chmod 750 {} \;
	find "${EXT_DIR}" -type f -exec chmod 640 {} \;
}

# ISPConfig 3.3 creates its own DB user with SELECT, INSERT, UPDATE, DELETE
# only, but the extension framework runs the install SQL as that user. For the
# duration of the install the user gets CREATE/ALTER/DROP/INDEX on the
# ISPConfig database, using the MySQL root credentials ISPConfig keeps in
# mysql_clientdb.conf (or the root unix socket), and loses them afterwards.
DDL_GRANTED=""
db_root() {
	local cnf
	cnf=$(mktemp)
	chmod 600 "${cnf}"
	php -q > "${cnf}" <<'PHP'
<?php
$f = '/usr/local/ispconfig/server/lib/mysql_clientdb.conf';
if(is_readable($f)) include $f;
if(!empty($clientdb_user)) {
	// option file values in double quotes: escape backslash and double quote
	$q = function($v) { return '"'.str_replace(array('\\', '"'), array('\\\\', '\\"'), $v).'"'; };
	echo "[client]\nuser=".$q($clientdb_user)."\npassword=".$q($clientdb_password)."\n";
	if(!empty($clientdb_host)) echo "host=".$q($clientdb_host)."\n";
}
PHP
	if [ -s "${cnf}" ]; then
		mysql --defaults-extra-file="${cnf}" "$@"; local rc=$?
	else
		mysql "$@"; local rc=$?
	fi
	rm -f "${cnf}"
	return $rc
}

ispc_db_conf() {
	php -r 'include "/usr/local/ispconfig/server/lib/config.inc.php"; echo $conf["db_database"]."\n".$conf["db_user"]."\n";'
}

grant_ddl() {
	local db user hosts h
	db=$(ispc_db_conf | sed -n 1p)
	user=$(ispc_db_conf | sed -n 2p)
	hosts=$(db_root -N -B -e "SELECT Host FROM mysql.user WHERE User = '${user//\'/}'") || die "no MySQL root access (mysql_clientdb.conf or root socket) to grant the install privileges"
	[ -n "${hosts}" ] || die "MySQL user ${user} not found"
	for h in ${hosts}; do
		db_root -e "GRANT CREATE, ALTER, DROP, INDEX ON \`${db//\`/}\`.* TO '${user//\'/}'@'${h//\'/}'" || die "GRANT failed"
	done
	DDL_GRANTED="${hosts}"
	trap revoke_ddl EXIT
}

revoke_ddl() {
	local db user h
	[ -n "${DDL_GRANTED}" ] || return 0
	db=$(ispc_db_conf | sed -n 1p)
	user=$(ispc_db_conf | sed -n 2p)
	for h in ${DDL_GRANTED}; do
		db_root -e "REVOKE CREATE, ALTER, DROP, INDEX ON \`${db//\`/}\`.* FROM '${user//\'/}'@'${h//\'/}'" >/dev/null 2>&1 || echo "WARNING: could not revoke the install privileges of ${user}@${h}, please revoke CREATE, ALTER, DROP, INDEX manually"
	done
	DDL_GRANTED=""
}

# The framework should apply master_grants.list to the slave users (ispcsrv*)
# right away, but in 3.3.2p1 its include of mysql_clientdb.conf never succeeds
# (operator precedence in "!include(...) || ..."), so the grants would only be
# applied by the next ISPConfig update / setrights.php. Apply them here.
# On a slave there are no ispcsrv users in its local MySQL, nothing happens.
master_grants() {
	# $1 = GRANT|REVOKE
	local mode="$1" db users u host line table privs
	db=$(ispc_db_conf | sed -n 1p)
	users=$(db_root -N -B -e "SELECT CONCAT(User, '@', Host) FROM mysql.user WHERE User LIKE 'ispcsrv%'" 2>/dev/null) || return 0
	[ -n "${users}" ] || return 0
	while IFS= read -r line; do
		line="${line%%#*}"; line="$(echo "${line}" | tr -d '[:space:]')"
		[ -n "${line}" ] || continue
		table="${line%%:*}"; privs="${line#*:}"
		[[ "${table}" =~ ^${NAME}_[a-z0-9_]+$ ]] || continue
		[[ "${privs}" =~ ^[A-Za-z,]+$ ]] || continue
		for u in ${users}; do
			host="${u#*@}"; u="${u%%@*}"
			if [ "${mode}" = "GRANT" ]; then
				db_root -e "GRANT ${privs} ON \`${db}\`.\`${table}\` TO '${u}'@'${host}'" || echo "WARNING: GRANT on ${table} for ${u}@${host} failed"
			else
				db_root -e "REVOKE ${privs} ON \`${db}\`.\`${table}\` FROM '${u}'@'${host}'" >/dev/null 2>&1 || true
			fi
		done
	done < "${EXT_DIR}/install/master_grants.list"
}

run_php() {
	# $1 = install|update|uninstall
	php -d error_reporting=E_ALL -d display_errors=1 -q -- "$1" <<'PHP'
<?php
$action = $argv[1];
define('SCRIPT_PATH', '/usr/local/ispconfig/server');
chdir(SCRIPT_PATH);
require SCRIPT_PATH.'/lib/config.inc.php';
// ISPConfig 3.3.2p1: extension_installer logs with LOGLEVEL_INFO, which the
// server config does not define (fatal error on PHP 8 as soon as an
// extension ships SQL files).
if(!defined('LOGLEVEL_INFO')) define('LOGLEVEL_INFO', LOGLEVEL_WARN);
require SCRIPT_PATH.'/lib/app.inc.php';
$app->setCaller('server');
set_time_limit(0);
$conf['log_priority'] = LOGLEVEL_WARN;

$app->uses('extension_installer');
$app->load('extension_installer_base');
$ei = $app->extension_installer;
$name = 'container';
$ok = true;

if($action == 'install') {
	// the directory exists, so install_extension() skips the download;
	// dependencies are not resolved from the repository
	$ok = $ei->install_extension($name, null, false);
} elseif($action == 'update') {
	require_once $ei->getExtensionBasedir().'/'.$name.'/install/installer.php';
	$cls = $name.'_installer';
	$inst = new $cls();
	$inst->update($name);
	$ok = $ei->run_sql_migrations($name) && $ei->register_master_grants($name);
	if($ok) $inst->enable($name);
	// 1.2.0: websites forwarded with the redirect type "proxy" get the forwarding as nginx
	// directives instead, so they keep their own access and error log (master only, datalog)
	if($ok && $app->running_on_masterserver()) {
		$base = $ei->getExtensionBasedir().'/'.$name;
		foreach(array('lib/container_spec.inc.php', 'lib/container_compose.inc.php', 'interface/module/lib/container_panel.inc.php') as $f) require_once $base.'/'.$f;
		$n = container_panel::migrate_legacy_proxies();
		if($n > 0) echo "Website forwarding: ".$n." website(s) switched from the redirect type proxy to nginx directives (own log).\n";
	}
} elseif($action == 'uninstall') {
	$ok = $ei->uninstall_extension($name);
}
$ei->scan_extensions();

$errors = $ei->getErrors();
if(!empty($errors) || !$ok) {
	echo "Extension installer reported errors:\n";
	foreach($errors as $e) echo "  - ".$e."\n";
	echo "See /var/log/ispconfig/ispconfig.log\n";
	exit(1);
}
echo "OK\n";
PHP
}

case "${ACTION}" in
	install)
		[ -e "${EXT_DIR}/active" ] && die "already installed, use: $0 update"
		command -v docker >/dev/null 2>&1 || echo "WARNING: docker CLI not found. Containers can only run on servers with Docker installed."
		copy_files
		grant_ddl
		run_php install
		revoke_ddl
		master_grants GRANT
		echo
		echo "Installed. Next steps:"
		echo "  1. Log out of ISPConfig and log in again (module list and plugin cache)."
		echo "  2. Container > Server settings: enable the servers that run Docker."
		echo "  3. Client limits: Clients > Edit > Limits > Container (default: 0 containers)."
		echo "  4. System > CP Users: enable the module 'container' for the users that should see it."
		;;
	update)
		[ -d "${EXT_DIR}" ] || die "not installed, use: $0 install"
		copy_files
		grant_ddl
		run_php update
		revoke_ddl
		master_grants GRANT
		echo "Updated."
		;;
	uninstall)
		[ -d "${EXT_DIR}" ] || die "not installed"
		master_grants REVOKE
		grant_ddl
		run_php uninstall
		revoke_ddl
		echo "Uninstalled. Container data in the websites (private/containers/) was kept."
		;;
	*)
		die "usage: $0 install|update|uninstall"
		;;
esac
