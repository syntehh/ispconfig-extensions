#!/bin/bash
# ispc-migrate installieren: /opt/ispc-migrate + Befehl /usr/local/sbin/ispc-migrate
set -euo pipefail

[ "$(id -u)" -eq 0 ] || { echo "Bitte als root ausführen." >&2; exit 1; }
[ -d /usr/local/ispconfig/server ] || { echo "ISPConfig nicht gefunden – auf dem ISPConfig-Server installieren." >&2; exit 1; }

SRC="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
DST=/opt/ispc-migrate

missing=""
for bin in php rsync ssh mysql gzip sudo; do command -v "$bin" >/dev/null 2>&1 || missing="$missing $bin"; done
php -m 2>/dev/null | grep -qi '^curl$' || missing="$missing php-curl"
if [ -n "$missing" ]; then
	echo "Fehlt:$missing"
	echo "Installieren z. B. mit: apt install rsync openssh-client mariadb-client sudo php-cli php-curl"
	exit 1
fi

mkdir -p "$DST"
if [ "$SRC" != "$DST" ]; then
	rm -rf "$DST/lib" "$DST/adapters"
	cp -a "$SRC/." "$DST/"
fi
chown -R root:root "$DST"
chmod -R go-w "$DST"
chmod 755 "$DST/ispc-migrate"
ln -sf "$DST/ispc-migrate" /usr/local/sbin/ispc-migrate
mkdir -p /var/lib/ispc-migrate && chmod 700 /var/lib/ispc-migrate

echo "Installiert: ispc-migrate $(grep -o "VERSION = '[^']*'" "$DST/ispc-migrate" | cut -d"'" -f2)"
echo
echo "Nächste Schritte:"
echo "  1. Im Panel: System > Remote-Benutzer > neuen Benutzer anlegen (Rechte siehe README)"
echo "  2. ispc-migrate setup"
echo "  3. SSH-Key zum Quellserver:  ssh-keygen -t ed25519 && ssh-copy-id root@quellserver"
echo "  4. ispc-migrate check shopware --source=root@quellserver:/var/www/shop"
