#!/bin/bash
# ISPConfig extension "deploy" - install / update / uninstall
#
#   ./install.sh install            on every web server, master first
#   ./install.sh update
#   ./install.sh uninstall [--purge]   --purge also removes the releases in /var/lib/ispconfig-deploy
#
# "ispc extension install" only installs packages from repo.ispconfig.com. This
# script copies the extension to /usr/local/ispconfig/extensions/deploy and calls
# the same framework functions (load_install_sql, run_sql_migrations,
# register_master_grants, enable_files through the installer class). It works
# around three problems of ISPConfig 3.3.2p1 that hit every extension with SQL:
#   1. the ISPConfig database user has no DDL rights -> granted for the duration
#      of the installation only (MySQL root from mysql_clientdb.conf or socket)
#   2. LOGLEVEL_INFO is not defined in the server config -> defined before
#   3. master grants are never applied right away (operator precedence of
#      "!include(...) || ...") -> applied here for all ispcsrv* users
set -euo pipefail

NAME=deploy
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ISPC=/usr/local/ispconfig
EXT="$ISPC/extensions/$NAME"
ACTION="${1:-}"
PURGE=0
[ "${2:-}" = "--purge" ] && PURGE=1

die() { echo "FEHLER: $*" >&2; exit 1; }
info() { echo "==> $*"; }

[ "$(id -u)" = "0" ] || die "bitte als root ausführen"
[ -f "$ISPC/server/lib/config.inc.php" ] || die "ISPConfig nicht gefunden ($ISPC)"
case "$ACTION" in install|update|uninstall) ;; *) echo "Aufruf: $0 install|update|uninstall [--purge]"; exit 1 ;; esac

VER=$(grep -oP "ISPC_APP_VERSION',\s*'\K[^']+" "$ISPC/server/lib/config.inc.php" || echo 0)
php -r 'exit(version_compare(preg_replace("/p\d+$/", "", $argv[1]), "3.3.2", ">=") ? 0 : 1);' "$VER" || die "ISPConfig $VER: mindestens 3.3.2 nötig"

MASTER_LOCAL=$(php -r 'require "/usr/local/ispconfig/server/lib/config.inc.php"; echo (empty($conf["dbmaster_host"]) || ($conf["dbmaster_host"] == $conf["db_host"] && $conf["dbmaster_database"] == $conf["db_database"])) ? 1 : 0;' 2>/dev/null || echo 1)

check_requirements() {
  local missing=()
  for b in rsync setpriv timeout nice git ssh-keygen mysql sed gzip; do command -v "$b" >/dev/null 2>&1 || missing+=("$b"); done
  for m in zip mbstring curl posix mysqli; do php -m 2>/dev/null | grep -qix "$m" || missing+=("php-$m"); done
  if [ ${#missing[@]} -gt 0 ]; then
    die "fehlt: ${missing[*]} (Debian/Ubuntu: apt install rsync util-linux git openssh-client mariadb-client php-zip php-mbstring php-curl php-mysql)"
  fi
  setpriv --help 2>&1 | grep -- '--inh-caps' >/dev/null || die "setpriv ist zu alt (util-linux >= 2.31 nötig)"
  if [ "$(cat /proc/sys/fs/protected_symlinks 2>/dev/null)" != "1" ] || [ "$(cat /proc/sys/fs/protected_hardlinks 2>/dev/null)" != "1" ]; then
    echo "WARNUNG: fs.protected_symlinks/fs.protected_hardlinks sind nicht 1 (Debian/Ubuntu-Standard mit systemd ist 1)."
    echo "         Empfohlen: printf 'fs.protected_symlinks=1\\nfs.protected_hardlinks=1\\n' > /etc/sysctl.d/90-protected-links.conf && sysctl --system"
  fi
  rsync --help 2>&1 | grep -- '--mkpath' >/dev/null || echo "Hinweis: rsync ohne --mkpath (älter als 3.2.3); persistente Pfade in Unterordnern werden dann erst nach dem Anlegen befüllt."
}

# --- DDL rights for the ISPConfig database user (workaround 1) ---
MYSQL_ROOT=()
mysql_root_init() {
  local cfg="$ISPC/server/lib/mysql_clientdb.conf"
  if [ -r "$cfg" ]; then
    local u p h
    u=$(php -r 'include $argv[1]; echo $clientdb_user;' "$cfg")
    p=$(php -r 'include $argv[1]; echo $clientdb_password;' "$cfg")
    h=$(php -r 'include $argv[1]; echo $clientdb_host;' "$cfg")
    if [ -n "$u" ]; then
      ROOTCNF=$(mktemp); chmod 600 "$ROOTCNF"
      printf '[client]\nuser="%s"\npassword="%s"\nhost="%s"\n' "$u" "${p//\"/\\\"}" "${h:-localhost}" > "$ROOTCNF"
      MYSQL_ROOT=(mysql --defaults-extra-file="$ROOTCNF")
      "${MYSQL_ROOT[@]}" -e 'SELECT 1' >/dev/null 2>&1 && return 0
      rm -f "$ROOTCNF"
    fi
  fi
  MYSQL_ROOT=(mysql)  # root over the unix socket
  "${MYSQL_ROOT[@]}" -e 'SELECT 1' >/dev/null 2>&1 || die "kein MySQL-Root-Zugang (mysql_clientdb.conf oder Socket)"
}
DBUSER=""; DBHOST=""; DBNAME=""
db_grant() {
  [ "$MASTER_LOCAL" = "1" ] || return 0
  mysql_root_init
  DBUSER=$(php -r 'require "/usr/local/ispconfig/server/lib/config.inc.php"; echo $conf["db_user"];')
  DBNAME=$(php -r 'require "/usr/local/ispconfig/server/lib/config.inc.php"; echo $conf["db_database"];')
  DBHOST=$(php -r 'require "/usr/local/ispconfig/server/lib/config.inc.php"; echo $conf["db_host"] === "127.0.0.1" ? "127.0.0.1" : "localhost";')
  "${MYSQL_ROOT[@]}" -e "GRANT CREATE, ALTER, DROP, INDEX ON \`$DBNAME\`.* TO '$DBUSER'@'$DBHOST'"
  trap db_revoke EXIT
}
db_revoke() {
  [ -n "$DBUSER" ] || return 0
  "${MYSQL_ROOT[@]}" -e "REVOKE CREATE, ALTER, DROP, INDEX ON \`$DBNAME\`.* FROM '$DBUSER'@'$DBHOST'" 2>/dev/null || true
  [ -n "${ROOTCNF:-}" ] && rm -f "$ROOTCNF"
  DBUSER=""
}

# --- master grants for slave servers (workaround 3) ---
apply_master_grants() {
  [ "$MASTER_LOCAL" = "1" ] || return 0
  local mode="$1" users
  users=$("${MYSQL_ROOT[@]}" -N -e "SELECT CONCAT(\"'\",User,\"'@'\",Host,\"'\") FROM mysql.user WHERE User LIKE 'ispcsrv%'" 2>/dev/null || true)
  [ -n "$users" ] || return 0
  while IFS= read -r line; do
    line="${line%%#*}"; [ -n "${line// }" ] || continue
    local table="${line%%:*}" privs="${line#*:}"
    for u in $users; do
      if [ "$mode" = "grant" ]; then "${MYSQL_ROOT[@]}" -e "GRANT $privs ON \`$DBNAME\`.\`$table\` TO $u" || true
      else "${MYSQL_ROOT[@]}" -e "REVOKE $privs ON \`$DBNAME\`.\`$table\` FROM $u" 2>/dev/null || true; fi
    done
  done < "$EXT/install/master_grants.list"
  info "Master-Rechte für $(echo "$users" | wc -w) Slave-Benutzer: $mode"
}

run_php() { php "$HERE/install-cli.php" "$@"; }

case "$ACTION" in
  install|update)
    check_requirements
    [ -d "$HERE/$NAME" ] || die "Paketverzeichnis $HERE/$NAME fehlt"
    if [ "$ACTION" = "install" ] && [ -f "$EXT/dbversion" ]; then
      echo "Die Extension ist bereits installiert, führe ein Update aus."; ACTION=update
    fi
    if [ "$ACTION" = "update" ] && [ ! -f "$EXT/dbversion" ]; then
      echo "Keine Installation gefunden (dbversion fehlt), führe eine Installation aus."; ACTION=install
    fi
    info "Kopiere Dateien nach $EXT"
    mkdir -p "$ISPC/extensions"
    rsync -a --delete --exclude active --exclude dbversion "$HERE/$NAME/" "$EXT/"
    chown -R root:root "$EXT"; chmod 750 "$EXT"
    db_grant
    run_php "$ACTION"
    apply_master_grants grant
    db_revoke
    info "Fertig. Panel neu laden: Sites → Deployment, System → Deployment."
    [ -f /etc/cron.d/ispconfig-deploy ] || echo "WARNUNG: /etc/cron.d/ispconfig-deploy fehlt, der Runner startet nicht."
    ;;
  uninstall)
    [ -f "$EXT/install/installer.php" ] || die "nicht installiert"
    db_grant
    apply_master_grants revoke
    run_php uninstall
    db_revoke
    rm -rf --one-file-system "$EXT"
    if [ "$PURGE" = "1" ]; then rm -rf --one-file-system /var/lib/ispconfig-deploy; info "Releases unter /var/lib/ispconfig-deploy entfernt."
    else echo "Releases liegen weiter unter /var/lib/ispconfig-deploy/sites (löschen mit: $0 uninstall --purge oder rm -rf)."; fi
    info "Deinstalliert. Der Inhalt der web-Ordner bleibt unverändert."
    ;;
esac
