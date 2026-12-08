#!/bin/bash
# ISPConfig extension "proxyhosts" - install / update / uninstall
#
#   ./install.sh install            on every server (master with the panel first)
#   ./install.sh update             after unpacking a new version (every server)
#   ./install.sh uninstall [--force]
#
# Copies the extension to /usr/local/ispconfig/extensions/proxyhosts and calls the functions of
# the ISPConfig 3.3 extension framework (install_extension, run_sql_migrations,
# register_master_grants, enable_files) through install/cli_helper.php. See README.md, section
# "Warum ein eigenes install.sh?".

set -euo pipefail

NAME=proxyhosts
SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$NAME"
ISPC=/usr/local/ispconfig
DEST=$ISPC/extensions/$NAME
ACTION="${1:-}"
shift || true

die() { echo "Error: $*" >&2; exit 1; }

[ "$(id -u)" = "0" ] || die "please run as root"
[ -d "$ISPC/server" ] || die "ISPConfig not found in $ISPC"
[ -f "$ISPC/server/lib/classes/extension_installer.inc.php" ] || die "ISPConfig 3.3.2 or newer with the extension framework is required"
[ -d "$SRC" ] || die "extension directory $SRC missing (run the script from the unpacked package)"
command -v php >/dev/null || die "php CLI missing"

copy_files() {
	mkdir -p "$ISPC/extensions"
	mkdir -p "$DEST"
	# keep framework state files (dbversion, active) on update
	if command -v rsync >/dev/null; then
		rsync -a --delete --exclude dbversion --exclude active --exclude license "$SRC/" "$DEST/"
	else
		find "$DEST" -mindepth 1 -maxdepth 1 ! -name dbversion ! -name active ! -name license -exec rm -rf {} +
		cp -a "$SRC/." "$DEST/"
	fi
	chown -R root:root "$DEST"
	find "$DEST" -type d -exec chmod 755 {} +
	find "$DEST" -type f -exec chmod 644 {} +
	# the extension directory of ISPConfig is group ispconfig; the server and the CLI run as root
	chgrp ispconfig "$ISPC/extensions" 2>/dev/null || true
}

php_helper() {
	cd "$ISPC/server/cli"
	PHPRC=""
	if [ -f "$ISPC/server/lib/php.ini" ]; then export PHPRC="$ISPC/server/lib"; fi
	php -q -d disable_classes= -d disable_functions= -d open_basedir= "$DEST/install/cli_helper.php" "$@"
}

case "$ACTION" in
	install)
		if [ -f "$DEST/active" ]; then
			echo "The extension is already installed - running update instead."
			copy_files
			php_helper update
		else
			copy_files
			php_helper install
		fi
		echo
		echo "Done. Log out of ISPConfig and in again (menu, plugin cache and panel script)."
		echo "Websites -> Proxy-Host; admin: Proxy-Host -> Einstellungen for internal targets of clients."
		;;
	update)
		[ -d "$DEST" ] || die "the extension is not installed, use: $0 install"
		copy_files
		php_helper update
		echo
		echo "Done. Log out of ISPConfig and in again."
		;;
	uninstall)
		[ -d "$DEST" ] || die "the extension is not installed"
		php_helper uninstall "$@"
		;;
	usage)
		[ -d "$DEST" ] || die "the extension is not installed"
		php_helper usage
		;;
	*)
		echo "usage: $0 install|update|uninstall [--force]"
		exit 1
		;;
esac
