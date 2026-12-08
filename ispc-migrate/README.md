# ispc-migrate – Apps per SSH auf den ISPConfig-Server umziehen

> Teil der Sammlung [ispconfig-extensions](../README.md) · Version **1.1.0** · [Änderungen](../CHANGELOG.md)

**Kurz gesagt:** Ein Kommandozeilen-Programm für den ISPConfig-Server. Es holt eine Installation von Shopware 6, Nextcloud oder einer beliebigen PHP-App per SSH von einem anderen Linux-Server, legt Website, Datenbank und Cronjobs in ISPConfig an und passt die App an die neue Umgebung an.

| | |
|---|---|
| **Braucht** | ISPConfig 3.3 mit eingeschalteter Remote-API und einem Remote-Benutzer; auf dem Quellserver SSH, `rsync`, `mysqldump` und `php` |
| **Installieren auf** | dem ISPConfig-Server, auf den umgezogen wird |
| **Bedienung** | auf der Konsole als root: `ispc-migrate check|migrate|ssl|remove` |
| **Getestet mit** | ISPConfig 3.3.3p2 auf Ubuntu 24.04 (nginx 1.24, PHP 8.3, MariaDB 10.11); siehe „ISPConfig 3.3.3“ unten |

Holt **Shopware 6**, **Nextcloud** oder beliebige PHP-Apps von einem anderen Linux-Server auf diesen ISPConfig-3.3-Server. Auf dem Quellserver braucht es **kein ISPConfig**, nur SSH, `rsync`, `mysqldump` und `php`.

Das Tool läuft auf dem ISPConfig-Server und erledigt alles in einem Befehl:

1. Quelle analysieren: App-Version, PHP-Version, DB-Zugang (aus `.env` bzw. `config.php`), Größen; prüfen, ob auf diesem Server genug Platz für Dateien und Datenbank frei ist (sonst Abbruch vor dem ersten Byte)
2. Über die offizielle ISPConfig-API anlegen: Website (passende PHP-Version, Docroot, PHP-Werte, nginx-Regeln), Datenbank und DB-Benutzer, Cronjobs; bei Bedarf eine Redis-Instanz (Extension [redisinst](../ispconfig-redisinst/README.md))
3. **Erster Abgleich**, die Quelle bleibt online: Dateien per `rsync`, Datenbank per `mysqldump | mysql`
4. **Finaler Abgleich**: Quelle in den Wartungsmodus, Restabgleich (`rsync --delete`), Datenbank neu. Achtung: Der Wartungsmodus von Shopware sperrt nur die Storefront. Admin, Store-API, ERP-Anbindungen und Cronjobs der Quelle laufen weiter. Für einen konsistenten Stand diese vorher auf der Quelle stoppen.
5. App anpassen: DB-Zugang, URL, Domains, Datenverzeichnis, Redis, Caches
6. Let's Encrypt, sobald die Domain auf diesen Server zeigt

## Installation

```bash
git clone https://github.com/syntehh/ispconfig-extensions.git
cd ispconfig-extensions/ispc-migrate
./install.sh      # als root
```

**Remote-API einschalten** (ab ISPConfig 3.3.3): Bei Neuinstallationen ist sie aus, und das Update auf 3.3.3 schaltet sie auf Servern ohne Remote-Benutzer ab. In `/usr/local/ispconfig/security/security_settings.ini` muss `remote_api_allowed=yes` stehen; sonst meldet das Tool „Die Remote-API ist in ISPConfig abgeschaltet“.

**Remote-Benutzer anlegen** (Panel → System → Remote-Benutzer), Rechte:

- Server functions
- Client functions
- Sites Domain functions
- Sites database functions
- Sites cron functions
- Monitor functions

Dann:

```bash
ispc-migrate setup                                   # API-Zugang testen und speichern
ssh-keygen -t ed25519 && ssh-copy-id root@altserver  # einmalig
```

## Nutzung

```bash
# nur prüfen
ispc-migrate check shopware --source=root@altserver:/var/www/shop

# alles in einem Rutsch (Quelle geht kurz in den Wartungsmodus)
ispc-migrate migrate shopware  --source=root@altserver:/var/www/shop  --domain=shop.example.de  --client=kunde1
ispc-migrate migrate nextcloud --source=root@altserver:/var/www/nextcloud --domain=cloud.example.de --client=kunde1

# große Datenmengen: erst kopieren (Quelle online), später Rest mit Wartungsmodus
ispc-migrate migrate nextcloud … --phase=initial
ispc-migrate migrate nextcloud … --phase=final

# nach DNS-Umstellung: Let's Encrypt + App auf https umstellen
ispc-migrate ssl shop.example.de

# Test-Instanz wieder komplett entfernen (Quelle bleibt unberührt)
ispc-migrate remove shop.example.de --yes
```

Wichtige Optionen (`ispc-migrate --help` für alle):

| Option | Bedeutung |
|---|---|
| `--client=NAME\|ID` | ISPConfig-Kunde (`0`/`admin` = Admin) |
| `--php=8.2` | PHP-Version (Standard: wie auf der Quelle; muss in ISPConfig eingerichtet sein) |
| `--redis=128` / `--no-redis` | Redis-Instanz (Standard: automatisch, wenn die Quelle Redis nutzt) |
| `--map-domain=alt=neu` | Shopware: weitere Shop-Domains umschreiben |
| `--skip-previews` | Nextcloud: Vorschaubilder nicht kopieren |
| `--no-preset` | nginx-Regeln des Tools verwenden, auch wenn die Extension webpresets installiert ist |
| `--source-online` | Quelle nach der Migration wieder online nehmen |
| `--source-sudo` | Quelle mit Nicht-root-SSH-User und `sudo` |
| `--ssh-port`, `--ssh-key` | SSH-Zugang |
| `--dry-run` | nur Plan anzeigen |

Jeder Lauf speichert seinen Stand in `/var/lib/ispc-migrate/<domain>.json` (0600, enthält das DB-Passwort). Ein abgebrochener Lauf kann mit denselben Optionen wiederholt werden; was schon existiert, wird übersprungen. Die Konfigurationsdateien der App (Shopware: `.env*`, `.env.local.php`; Nextcloud: `config/config.php`, `config/*.config.php`) kopiert rsync nie. Das Tool liest ihren Inhalt auf der Quelle und schreibt die Kopie daraus **vor** jedem Abgleich neu, mit neuer Datenbank, neuen Pfaden und neuem Redis (Nextcloud zusätzlich im Wartungsmodus). Die Kopie läuft so zu keinem Zeitpunkt mit Datenbank, Pfaden oder Redis der Quelle, auch nicht, wenn ein Lauf mittendrin abbricht.

**Eine abgeschlossene Migration ist die Live-Instanz.** Ein weiterer Abgleich würde ihre Datenbank überschreiben und seitdem hinzugekommene Dateien löschen. Das Tool verweigert das deshalb; nur für Testinstanzen mit `--force`.

## Was pro App passiert

**Shopware 6**

- Docroot `web/public`: über ISPConfigs „Web-Ordner“, mit der Extension webpresets über deren Schnipsel (siehe unten). Shopware liegt komplett in `web/`, ohne Symlinks.
- `.env`/`.env.local`: Inhalt von der Quelle; `DATABASE_URL`, `APP_URL` und ggf. `REDIS_URL` werden dort geändert, wo sie definiert sind. Env-Dateien, die die Quelle nicht hat, werden auf dem Ziel entfernt (vor allem ein veraltetes `.env.local.php`, das sonst alles überschreibt).
- Shop-Domains: alte Host-URL wird auf die neue umgeschrieben, Pfade wie `/en` bleiben. Gibt es http und https derselben Domain, behält jede ihr Schema (die Spalte ist eindeutig).
- Wartungsmodus über `sales-channel:maintenance:enable --all`. Vorher geschlossene Verkaufskanäle bleiben auf Quelle und Ziel geschlossen, nur die vorher offenen werden wieder geöffnet. Danach `cache:clear` und `theme:compile`.
- Umgebung nach Symfonys Reihenfolge: `.env.local.php` (kompiliert), sonst `.env`, `.env.local`, `.env.<APP_ENV>`, `.env.<APP_ENV>.local`. Alle `redis://`-Variablen zeigen danach auf die neue Instanz; zu OpenSearch und lokalen Diensten gibt es Warnungen.
- Cronjobs: `scheduled-task:run` und `messenger:consume` (inkl. `low_priority`, falls vorhanden).
- nginx: Rewrite auf `index.php`, Cache-Header für Assets, größere FastCGI-Puffer.
- PHP: `memory_limit` 512M, `zend.assertions=-1`. OPcache-Größen gelten pro PHP-FPM-Dienst und lassen sich nicht pro Website setzen.

**Nextcloud**

- ISPConfigs eigene Fehlerseiten bleiben aus: Nextcloud liegt direkt in `web/`, ein `web/error/` würde die Integritätsprüfung scheitern lassen.
- Datenverzeichnis nach `private/ncdata` (außerhalb des Docroots, innerhalb von open_basedir).
- `config.php` und zusätzliche `config/*.config.php` werden aus dem Inhalt der Quelle neu geschrieben (auf diesem Server wird keine PHP-Datei der Quelle ausgeführt): Datenbank, `datadirectory`, `trusted_domains`, `overwrite.cli.url`, APCu (falls installiert), Redis.
- Speicher-ID des Datenverzeichnisses (`oc_storages`, auch die md5-Variante langer Pfade) wird auf den neuen Pfad umgestellt. Klappt das nicht, bricht das Tool ab und lässt den Wartungsmodus an, statt Dateien verwaisen zu lassen.
- nginx-Regeln nach dem Nextcloud-Handbuch (PATH_INFO, `.well-known` für CalDAV/CardDAV/Webfinger, gesperrte Pfade, `.mjs` als `text/javascript`, HSTS); die PHP-Locations und die Regel „alles mit `/.` sperren“ des ISPConfig-Templates werden dafür ersetzt (die Regel blockiert sonst `/index.php/.well-known/webfinger`).
- Die Regeln kommen ohne `include` aus (FastCGI-Parameter ausgeschrieben, `.mjs` in einer eigenen Location): ISPConfig 3.3.3 lehnt `include`, `error_log`, `access_log` (außer `off`) und die `*_temp_path`-Direktiven in den nginx-Direktiven einer Website ab. Bis 1.0.6 scheiterte die Nextcloud-Migration dort mit `nginx_directive_blocked_error include`.
- `occ`: Wartungsmodus aus, `background:cron`, `db:add-missing-indices`; Cronjob für `cron.php`.
- Unterstützt MySQL/MariaDB und SQLite.

**generic**: Dateien und optional eine Datenbank (`--db-name/--db-user/--db-pass`), keine App-Anpassung.

## Zusammenspiel mit der Extension webpresets (ab 1.1.0)

Ist auf dem Server die Extension [webpresets](../ispconfig-webpresets/README.md) aktiv und der Webserver nginx, weist das Tool der neuen Website deren Schnipsel zu (Shopware: „Shopware 6.5 – 6.7“, Nextcloud: „Nextcloud“), statt eigene Regeln in die nginx-Direktiven der Website zu schreiben. Die nginx-Konfiguration der App wird damit an einer Stelle gepflegt; eine neue Version des Schnipsels erreicht auch migrierte Websites, und im Panel ist unter „Optionen“ zu sehen, woher die Regeln kommen.

- Das Schnipsel muss aktiv und für Kunden sichtbar sein, sonst nimmt das Tool seine eigenen Regeln. Dasselbe gilt für `generic`, für Apache und mit `--no-preset`.
- Shopware: Das Schnipsel setzt den Docroot selbst (`##subroot public##`). Der „Web-Ordner“ der Website bleibt deshalb leer; mit beidem zusammen wäre der Docroot `web/public/public`.
- Die Remote-API speichert das Schnipsel einer Website nicht (im Panel erledigt das ein Formular-Plugin). Das Tool setzt es deshalb über ISPConfigs eigene Datalog-Funktion, wie eine Änderung im Panel. Klappt das nicht, meldet es das und schreibt seine eigenen Regeln.
- Unterschied zu den eingebauten Regeln: Das Nextcloud-Schnipsel setzt kein HSTS. Wer es braucht, trägt es in den nginx-Direktiven der Website nach.
- Welches Schnipsel gewählt wurde, steht in `ispc-migrate status <domain>` unter `webpreset`.

## Sicherheit

- Keine Passwörter in Prozesslisten: DB-Passwörter gehen per Umgebung bzw. stdin an `mysql`/`mysqldump`, Konfigurationswerte per stdin an PHP.
- `rsync` übernimmt keine Gerätedateien, Sockets oder setuid-Bits von der Quelle und schreibt nur in echte Verzeichnisse der Website (keine Symlinks).
- Dateien in der Website werden als Website-Benutzer gelesen und geschrieben, nie als root.

## Datenbank-Details

- Dateien werden bei jedem weiteren Lauf nur abgeglichen (rsync überträgt nur Änderungen). Die Datenbank wird dagegen immer komplett neu übertragen; bei `--phase=all` nur einmal, im finalen Abgleich. Der Fortschritt lässt sich an der Tabellenanzahl der Ziel-Datenbank ablesen (Befehl steht in der Ausgabe).
- `mysqldump --no-autocommit`: ein COMMIT pro Tabelle statt pro INSERT, deutlich schnellerer Import.
- Dump mit `--single-transaction`, also ohne Sperren auf der Quelle. Übertragung komprimiert über SSH.
- `DEFINER=…` wird entfernt. Der Import läuft als DB-Benutzer der Website, nicht als root: Ein Dump kann keine anderen Datenbanken verändern, und Views/Trigger gehören dem richtigen Benutzer.
- MySQL-8-Quellen: `utf8mb4_0900_*` wird auf `utf8mb4_unicode_ci` umgeschrieben (MariaDB kennt sie nicht), keine GTID-Statements.
- Bricht `mysqldump` auf der Quelle ab, schlägt die Übertragung fehl (pipefail auf beiden Seiten), statt einen halben Dump zu importieren.
- Ist auf dem Ziel das Binärlog aktiv (`log_bin`), können Trigger ohne SUPER-Recht scheitern; dann `log_bin_trust_function_creators=1` setzen.

## ISPConfig 3.3.3 (ab 1.0.7)

Gegen **ISPConfig 3.3.3p2** (nginx 1.24, PHP 8.3, MariaDB 10.11) geprüft, Quelle per SSH auf demselben Testrechner: `check` und `migrate generic` mit Datenbank (Website und Datenbank über die API angelegt, Dateien und Dump übertragen, View mit dem neuen Benutzer als Definer, Website liefert aus), `migrate shopware --phase=initial` und `migrate nextcloud --phase=initial` mit Attrappen statt echter Installationen (Website mit Web-Ordner `public` bzw. den Nextcloud-Regeln, PATH_INFO, `.well-known`-Weiterleitungen, gesperrte Pfade, `.mjs` als `text/javascript`), `ssl` (Aufruf der API; Let's Encrypt selbst war dort nicht möglich), `remove`. Mit 1.1.0 dazu: beide Apps mit den Schnipseln von webpresets 1.0.1 (Schnipsel zugewiesen, vhost gültig, Shopware-Docroot `web/public`, Website behält ihr Log), `--no-preset`, und der Fall, dass sich das Schnipsel nicht zuweisen lässt (eingebaute Regeln und Web-Ordner greifen). Nicht geprüft: echte Shopware- und Nextcloud-Installationen samt App-Anpassung, Redis, `--source-sudo`.

## Unit-Tests

`php tests/run_tests.php` (ohne ISPConfig, 41 Prüfungen): Die nginx-Regeln der Adapter enthalten nichts, was ISPConfig 3.3.3 sperrt (`include`, `error_log`, `access_log` außer `off`, `*_temp_path`, `load_module`). Dazu die PHP-Einstellungen, der Web-Ordner und die Snippet-Namen je App, das Zerlegen einer Datenbank-URL und das Quoting für Shell-Befehle. Gegengeprüft mit einer wieder eingebauten `include`-Zeile.

Den Ablauf einer Migration (SSH, rsync, Dump, Remote-API) decken die Tests nicht ab; er ist auf dem Testserver geprüft (Abschnitt „ISPConfig 3.3.3“).

## Grenzen

- Ziel ist immer der Server, auf dem das Tool läuft (ISPConfig-Master mit Webserver).
- `remove` lässt die Quelle unverändert; war sie im Wartungsmodus, bleibt sie es.
- PostgreSQL wird nicht unterstützt.
- Externe Speicher in Nextcloud mit absoluten Pfaden müssen ggf. von Hand angepasst werden.
- Shopware: Redis wird angelegt und in `.env.local` eingetragen; die Cache-Konfiguration (`config/packages/*.yaml`) stellt das Tool nicht selbst um (Hinweis am Ende).
