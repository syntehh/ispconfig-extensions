#!/bin/bash
# ISPConfig extension "sslimport" – install, update, uninstall
# Usage: ./install.sh install|update|uninstall      (as root, on the server with the ISPConfig panel)
set -euo pipefail

NAME=sslimport
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SRC="$HERE/$NAME"
ISPC=/usr/local/ispconfig
EXT_DIR="$ISPC/extensions/$NAME"
PHP="$(command -v php || true)"

say()  { printf '%s\n' "$*"; }
die()  { printf 'Error: %s\n' "$*" >&2; exit 1; }

# --- ISPConfig 3.3.2p1: the extension framework runs the install SQL with the ISPConfig DB user,
# which only has SELECT/INSERT/UPDATE/DELETE. Grant DDL rights for the duration of the run.
MYCNF=""
DDL_HOSTS=""
DB_USER=""
DB_NAME=""

prepare_mycnf() {
	if [ -z "$MYCNF" ]; then
		MYCNF="$(mktemp /root/.sslimport-my.XXXXXX)"
		chmod 600 "$MYCNF"
		"$PHP" -r '
			$f = "/usr/local/ispconfig/server/lib/mysql_clientdb.conf";
			$out = "[client]\n";
			if(is_file($f)) { include $f;
				$q = function($v) { return "\"".str_replace(array("\\", "\""), array("\\\\", "\\\""), $v)."\""; };
				if(!empty($clientdb_user)) $out .= "user=".$q($clientdb_user)."\n";
				if(isset($clientdb_password) && $clientdb_password !== "") $out .= "password=".$q($clientdb_password)."\n";
				if(!empty($clientdb_host)) $out .= "host=".$q($clientdb_host)."\n";
			}
			echo $out;' > "$MYCNF"
	fi
}

# MYCNF must be created by prepare_mycnf in the main shell (calls in $(...) run in a subshell)
mysql_root() {
	mysql --defaults-extra-file="$MYCNF" -N -B -e "$1" 2>/dev/null || mysql -N -B -e "$1"
}

grant_ddl() {
	DB_USER="$("$PHP" -r 'require "/usr/local/ispconfig/server/lib/config.inc.php"; echo $conf["db_user"];' 2>/dev/null)"
	DB_NAME="$("$PHP" -r 'require "/usr/local/ispconfig/server/lib/config.inc.php"; echo $conf["db_database"];' 2>/dev/null)"
	[ -n "$DB_USER" ] && [ -n "$DB_NAME" ] || die "cannot read the ISPConfig database settings"
	prepare_mycnf
	local hosts h grants
	hosts="$(mysql_root "SELECT Host FROM mysql.user WHERE User = '${DB_USER//\'/}'")" || die "cannot connect to MySQL as root (mysql_clientdb.conf)"
	for h in $hosts; do
		grants="$(mysql_root "SHOW GRANTS FOR '${DB_USER}'@'${h}'")"
		# already allowed (e.g. ALL PRIVILEGES): nothing to grant, nothing to revoke later
		if printf '%s' "$grants" | grep -qiE "ALL PRIVILEGES ON \`?(\*|${DB_NAME})\`?\.\*|GRANT .*CREATE.* ON \`?(\*|${DB_NAME})\`?\.\*"; then continue; fi
		mysql_root "GRANT CREATE, ALTER, DROP, INDEX ON \`${DB_NAME}\`.* TO '${DB_USER}'@'${h}'" || die "granting DDL rights failed"
		DDL_HOSTS="$DDL_HOSTS $h"
	done
}

cleanup() {
	local h
	for h in $DDL_HOSTS; do
		mysql_root "REVOKE CREATE, ALTER, DROP, INDEX ON \`${DB_NAME}\`.* FROM '${DB_USER}'@'${h}'" || printf 'Warning: could not revoke DDL rights from %s@%s\n' "$DB_USER" "$h" >&2
	done
	DDL_HOSTS=""
	if [ -n "$MYCNF" ]; then rm -f "$MYCNF"; fi
}
trap cleanup EXIT

run_cli() {
	"$PHP" -q -d open_basedir= -d disable_functions= -d disable_classes= \
		"$EXT_DIR/install/${NAME}_cli.php" "$1"
}

preflight() {
	[ "$(id -u)" -eq 0 ] || die "please run as root"
	[ -n "$PHP" ] || die "php CLI not found"
	[ -f "$ISPC/server/lib/config.inc.php" ] || die "ISPConfig not found in $ISPC"
	[ -d "$ISPC/interface/web/sites" ] || die "this server has no ISPConfig panel – install the extension on the panel server only"
	[ -f "$ISPC/server/lib/classes/extension_installer.inc.php" ] || die "ISPConfig without extension framework – version 3.3.2 or newer required"
	local ver
	ver="$(grep -oP "define\('ISPC_APP_VERSION',\s*'\K[^']+" "$ISPC/server/lib/config.inc.php" || true)"
	if [ -n "$ver" ]; then
		local base="${ver%%p*}"
		if [ "$(printf '%s\n%s\n' "3.3.2" "$base" | sort -V | head -n1)" != "3.3.2" ]; then
			die "ISPConfig $ver found, 3.3.2 or newer required"
		fi
	fi
	local mods
	mods="$("$PHP" -m)"
	for mod in openssl zip; do
		printf '%s\n' "$mods" | grep -qix "$mod" || say "Warning: PHP extension '$mod' not found for the CLI – the panel needs it too (php-$mod)."
	done
	command -v openssl >/dev/null || say "Warning: openssl command not found – older PFX files (Windows/IIS) cannot be read without it."
}

copy_files() {
	[ -d "$SRC" ] || die "package directory $SRC missing"
	mkdir -p "$ISPC/extensions"
	# stage in a private root-owned directory, then move into place
	local stage
	stage="$(mktemp -d /root/.sslimport-stage.XXXXXX)"
	cp -a "$SRC" "$stage/$NAME"
	rm -rf "$stage/$NAME/tests"
	# keep the framework state files of an existing installation
	if [ -d "$EXT_DIR" ]; then
		for f in active dbversion license; do
			[ -f "$EXT_DIR/$f" ] && [ ! -L "$EXT_DIR/$f" ] && cp "$EXT_DIR/$f" "$stage/$NAME/$f"
		done
	fi
	# root runs this code (installer, CLI helper): the panel user must not be able to change it.
	# enable_files() gives the copies in the panel to the ispconfig user.
	chown -R root:root "$stage/$NAME"
	find "$stage/$NAME" -type d -exec chmod 755 {} +
	find "$stage/$NAME" -type f -exec chmod 644 {} +
	rm -rf "$EXT_DIR"
	mv "$stage/$NAME" "$EXT_DIR"
	rmdir "$stage"
}

do_install() {
	preflight
	if [ -f "$EXT_DIR/install/installer.php" ]; then
		say "Extension already installed – running update."
		do_update
		return
	fi
	copy_files
	grant_ddl
	run_cli install || die "installation failed (see above)"
	say "Installed $NAME $(cat "$EXT_DIR/version")."
	say "Log out of ISPConfig and log in again (plugin cache), then open Sites → Website → SSL."
}

do_update() {
	preflight
	[ -f "$EXT_DIR/install/installer.php" ] || die "not installed – use: $0 install"
	# remove the files of the installed version with its own file list, then place the new ones
	run_cli disable || true
	copy_files
	grant_ddl
	run_cli update || die "update failed (see above)"
	say "Updated to $NAME $(cat "$EXT_DIR/version")."
	say "Log out of ISPConfig and log in again if the import field does not appear."
}

do_uninstall() {
	[ "$(id -u)" -eq 0 ] || die "please run as root"
	[ -f "$EXT_DIR/install/installer.php" ] || die "not installed"
	PHP="$(command -v php)"
	grant_ddl
	run_cli uninstall || die "uninstall failed (see above)"
	say "Uninstalled $NAME. The certificate store was removed; certificates in websites are not touched."
}

case "${1:-}" in
	install)   do_install ;;
	update)    do_update ;;
	uninstall) do_uninstall ;;
	*) say "Usage: $0 install|update|uninstall"; exit 1 ;;
esac
