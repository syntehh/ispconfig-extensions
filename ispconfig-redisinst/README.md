# redisinst – Redis-Instanzen pro Website für ISPConfig 3.3

> Teil der Sammlung [ispconfig-extensions](../README.md) · Version **1.0.2** · [Änderungen](../CHANGELOG.md)

**Kurz gesagt:** Kunden legen im Panel eine eigene Redis-Instanz für ihre Website an, etwa als Cache, für Sitzungen oder Warteschlangen. Jede Instanz ist ein eigener systemd-Dienst, läuft als Benutzer der Website und ist nur über einen Unix-Socket im Ordner der Website erreichbar.

| | |
|---|---|
| **Braucht** | ISPConfig 3.3.2 oder neuer; systemd 247 oder neuer; `redis-server` (oder `valkey-server`) und `sudo` |
| **Installieren auf** | jedem Server; bei mehreren Servern die Slaves zuerst, den Master zuletzt |
| **Im Panel** | *Sites → Datenbanken → Redis* für Kunden (Limit je Kunde), Reseller und Admin |
| **Getestet mit** | Entwickelt für ISPConfig 3.3.2p1. Unter 3.3.3p2 geprüft: Installation und Panel. Die erzeugte Redis-Konfiguration läuft in den Unit-Tests in einem echten Redis 7.0.15. Nicht geprüft unter 3.3.3p2: die systemd-Dienste, siehe „ISPConfig 3.3.3“ |

Eigene Redis-Instanzen pro Website, verwaltet im ISPConfig-Panel unter **Sites > Datenbanken > Redis**.

Gebaut auf dem offiziellen Extension-System von ISPConfig 3.3 (`/usr/local/ispconfig/extensions/`). Es wird **keine Core-Datei verändert**; ISPConfig-Updates überschreiben nichts.

## Funktionen

- Redis-Instanz pro Website: Arbeitsspeicher, Anzahl Datenbanken, Eviction-Policy, Persistenz (keine / RDB / AOF), Passwort (oder automatisch erzeugt), aktiv/inaktiv
- Jede Instanz ist ein eigener systemd-Dienst `ispconfig-redis-<id>.service`, läuft als **Website-Benutzer** (`webX:clientY`) und ist **nur per Unix-Socket** erreichbar (kein TCP-Port)
- Socket und Daten liegen in der Website: `<docroot>/private/redis/<id>/redis.sock`; persistente Daten zählen zur Quota der Website
- Sandbox: `ProtectSystem=strict`, nur das eigene Datenverzeichnis beschreibbar, `RestrictAddressFamilies=AF_UNIX`, `MemoryMax` als harte Grenze, keine Capabilities
- Kunden können ihre Limits nicht umgehen: `CONFIG`, `DEBUG`, `MODULE`, `REPLICAOF` usw. sind deaktiviert; die Konfiguration bekommt der Prozess per `LoadCredential=` nur lesend
- Status im Panel (läuft / gestoppt / Fehler mit Meldung, belegter RAM), alle 5 Minuten aktualisiert; abgestürzte Instanzen werden neu gestartet
- Kunden-, Reseller- und Template-Limits: **Anzahl Instanzen** und **RAM gesamt (MB)**, inkl. Balken im Dashboard
- Website löschen → Instanzen werden mitgelöscht; Website deaktivieren → Instanzen werden gestoppt; Website zu anderem Kunden verschieben → Instanz zieht mit
- Multiserver-fähig (Tabellen, Replikation, Grants nach den Regeln des Extension-Frameworks)

## Voraussetzungen

- ISPConfig **3.3.2** oder neuer
- systemd **247** oder neuer (Debian 11/12/13, Ubuntu 22.04/24.04)
- `redis-server` (oder `valkey-server`) und `sudo`

```bash
apt install redis-server
```

Der Standard-Dienst `redis-server` (Port 6379, z. B. von Rspamd genutzt) wird von diesem Modul nicht angefasst.

## Installation

Als root auf dem Server:

```bash
git clone https://github.com/syntehh/ispconfig-extensions.git
cd ispconfig-extensions/ispconfig-redisinst
./install.sh
```

Danach **im Panel einmal ab- und wieder anmelden**.

**Multiserver:** `./install.sh` auf jedem Server ausführen, **zuerst die Slaves, zuletzt den Master**. Ein später hinzugefügter Server braucht die Extension, bevor er den Datalog abarbeitet (sonst stoppt dort die Replikation an den neuen Spalten der Tabelle `client`).

### Update

`git pull` im Repository und wieder `./install.sh` ausführen. Fehlende Tabellen/Spalten legt der Installer selbst an.

### Deinstallation

```bash
/usr/local/ispconfig/extensions/redisinst/install.sh uninstall
```

Stoppt alle Instanzen und entfernt Units und Configs. Auf dem Master (bzw. Single-Server) werden auch Tabelle und Limit-Spalten entfernt; Slaves behalten sie absichtlich, damit ihre Replikation nicht an noch offenen Datalog-Einträgen hängen bleibt. Die Daten in `private/redis/` der Websites bleiben erhalten.

**Multiserver:** zuerst auf dem Master deinstallieren, warten bis die Jobqueue leer ist (Monitor > Jobqueue), dann auf den Slaves.

Über **System > Extensions** im Panel kann die Extension auch deaktiviert/aktiviert werden. Deaktiviert = laufende Instanzen laufen weiter, werden aber nicht mehr verwaltet.

## Nutzung

**Sites > Datenbanken > Redis > Neue Redis-Instanz anlegen**: Website wählen, RAM, Datenbanken, Policy, Persistenz. Nach spätestens einer Minute läuft die Instanz; auf der Bearbeiten-Seite stehen Socket-Pfad, Passwort und fertige Snippets:

PHP-Sessions (Website > Optionen > eigene php.ini-Einstellungen):

```ini
session.save_handler = redis
session.save_path = "unix:///var/www/clients/client1/web1/private/redis/1/redis.sock?auth=PASSWORT&database=0"
```

Shopware 6 / Symfony (`.env`):

```bash
REDIS_URL="redis://PASSWORT@/var/www/clients/client1/web1/private/redis/1/redis.sock"
```

## Diagnose

```bash
./install.sh status                                   # Überblick dieses Servers
systemctl status ispconfig-redis-<id>                 # einzelne Instanz
journalctl -u ispconfig-redis-<id> -n 50              # Log der Instanz
grep redisinst /var/log/ispconfig/ispconfig.log       # Server-Plugin
```

## Aufbau

```
redisinst/
├── install.sh                       Installation/Update/Deinstallation
├── bin/redisinst-ctl.php            ruft den ISPConfig-Extension-Installer auf (ohne Repo)
├── version, tables.php              Metadaten, Tabellen für den Datalog
├── install/                         installer.php, file.list, SQL, master_grants.list
├── lib/redisinst_manager.inc.php    systemd-Units, Redis-Config, Status (eine Stelle für alles)
├── server/plugins-available/        Server-Plugin (Datalog-Events)
├── server/lib/classes/cron.d/       Status-Job alle 5 Minuten
└── interface/web/
    ├── sites/                       Liste, Formular, Templates, Sprachen, Menü, Plugin
    └── client/lib/limits.d/         Kundenlimits
```

## Sicherheit

- Code, der als root läuft (Server-Plugin, Manager, Cronjob), wird als **root-eigene Kopie** unter `/usr/local/ispconfig/server/` installiert, nicht aus dem Extension-Verzeichnis geladen. `install.sh` setzt das Extension-Verzeichnis auf `root:ispconfig`, damit der Panel-Benutzer es nicht verändern kann.
- Root schreibt nie in Verzeichnisse der Website: das Datenverzeichnis wird per `sudo -u webX` angelegt und gelöscht, Symlinks werden erkannt und abgewiesen.
- Rechte im Panel: Kunden sehen und bearbeiten nur Instanzen ihrer eigenen Websites; Limits werden gegen den Besitzer der Website und dessen Reseller geprüft.

## Hinweise zu ISPConfig 3.3.2p1 (Core-Bugs, vom Modul umgangen)

1. **Fehlende Konstante:** Der Core-Extension-Installer verwendet `LOGLEVEL_INFO`, die nirgends definiert ist. Unter PHP 8 bricht dadurch jede Extension-Installation mit SQL-Dateien ab. Das Modul definiert die Konstante selbst, falls sie fehlt.
2. **Keine DDL-Rechte:** Das Framework führt `install_node.sql` und Migrationen als DB-User `ispconfig` aus. Der hat auf einer Standard-Installation aber nur `SELECT, INSERT, UPDATE, DELETE` (`install/lib/installer_base.lib.php`), entgegen der Doku in `docs/extensions/sql_files.md`. `CREATE TABLE` scheitert daher mit „command denied“. Das Modul legt Tabelle und Spalten deshalb selbst mit MySQL-root an (`install/schema.sql`), in dieser Reihenfolge:
   - Zugangsdaten aus `/usr/local/ispconfig/server/lib/mysql_clientdb.conf`
   - root per Unix-Socket (Standard bei MariaDB unter Debian/Ubuntu)
   - `/etc/mysql/debian.cnf`

Beides lohnt sich als Bugreport an ISPConfig.

## ISPConfig 3.3.3

Ohne Code-Änderung gegen **ISPConfig 3.3.3p2** geprüft: `install.sh install`, alle Dateien der `file.list` vorhanden, Formular „Redis-Instanz“ als Kunde (Datensatz mit Socket-Pfad und Status „pending“ angelegt, über die Liste wieder gelöscht), keine PHP-Meldung der Extension im Panel-Log. **Nicht geprüft** ist die Server-Seite (systemd-Unit je Instanz, Start, Status): Die Testumgebung hatte kein systemd, `install.sh status` meldete dort „systemd 247 oder neuer wird benötigt“.

## Unit-Tests

`php tests/run_tests.php` (ohne ISPConfig und ohne systemd, 217 Prüfungen) für `lib/redisinst_manager.inc.php`:

- **Datensatz aus dem Panel:** Grenzen für Arbeitsspeicher und Anzahl Datenbanken, feste Listen für Policy und Persistenz, Passwort nur aus Buchstaben und Ziffern. Kein Wert kann eine zweite Zeile in die Konfiguration bringen.
- **Namen und Pfade** entstehen nur aus der Nummer der Instanz. Eine Website wird abgelehnt, wenn sie kein vhost ist, `private/` fehlt oder ein Symlink ist, Benutzer oder Gruppe nicht zu ISPConfig gehören oder der Pfad für einen Unix-Socket zu lang ist.
- **Redis-Konfiguration:** kein TCP-Port, Socket nur für den Besitzer, `CONFIG`, `DEBUG`, `MODULE`, `REPLICAOF`, `SLAVEOF`, `SYNC` und `PSYNC` abgeschaltet, Dateien nur im Datenordner, je Persistenz-Modus die richtigen Zeilen.
- **systemd-Unit:** Website-Benutzer, Konfiguration nur als Credential, keine Capabilities, `NoNewPrivileges`, `ProtectSystem=strict`, ein einziger schreibbarer Pfad, Speichergrenzen über `maxmemory`. Das Passwort steht nicht in der Unit, die Domain kann keine Zeile hinzufügen.
- **Echter Redis-Server**, wenn `redis-server` und `redis-cli` installiert sind (sonst meldet der Lauf, dass der Teil ausgelassen wurde): Start mit der erzeugten Konfiguration in allen drei Persistenz-Modi, kein Zugriff ohne Passwort, Lesen und Schreiben mit Passwort, die abgeschalteten Befehle werden abgelehnt, Speichergrenze, Policy und Anzahl Datenbanken gelten. Gelaufen mit Redis 7.0.15.

Gegengeprüft mit zwölf absichtlich eingebauten Fehlern; jeder lässt Prüfungen scheitern.

Weiter nicht geprüft: die Unit unter einem echten systemd (Start als Website-Benutzer, `LoadCredential`, Speichergrenzen), siehe Abschnitt „ISPConfig 3.3.3“.

Aufgefallen, nicht geändert: Die Prüfung auf dem Server nimmt ein Passwort mit einem Zeilenumbruch am Ende an (Prüfmuster mit `$`, wie in der Container-Extension 1.2.0); das Formular hat dasselbe Muster. Die Folge ist eine Leerzeile in der Konfiguration, eine zweite Direktive lässt sich so nicht einschleusen. Ein Eingabefeld im Browser sendet keinen Zeilenumbruch, dafür braucht es einen von Hand gebauten Aufruf.

## Bekannte Grenzen

- Keine SOAP/REST-API-Funktionen (die Rechteliste der Remote-User lässt sich ohne Core-Änderung nicht erweitern)
- Kein TCP-Zugriff, nur Unix-Socket (für Anwendungen auf demselben Server ausreichend)
- Passwortwechsel und Änderungen an RAM/Policy/Persistenz starten die Instanz neu (bei Persistenz „keine“ ist der Cache danach leer)
