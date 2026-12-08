# ISPConfig-Extension „dbversions“: Datenbank-Version pro Datenbank wählen

> Teil der Sammlung [ispconfig-extensions](../README.md) · Version **1.1.1** · [Änderungen](../CHANGELOG.md)

**Kurz gesagt:** Beim Anlegen einer Datenbank wählt man im gewohnten ISPConfig-Formular die Version: den Datenbankserver des Systems oder eine von 58 Versionen von MySQL, MariaDB und PostgreSQL. Jede so gewählte Datenbank bekommt ihren eigenen Datenbankserver in einem Docker-Container, mit eigenen Server-Parametern, Backups und Adminer.

| | |
|---|---|
| **Braucht** | ISPConfig 3.3.2 oder neuer, Docker CE; `php-pgsql` im Panel, wenn Adminer für PostgreSQL genutzt wird |
| **Installieren auf** | jedem Server, Master zuerst |
| **Im Panel** | *Sites → Datenbanken*, Feld „Datenbank-Version“ (Kunden ab Limit > 0); *System → Datenbank-Versionen* für den Admin |
| **Getestet mit** | ISPConfig 3.3.2p1 und 3.3.3p2 auf Ubuntu 24.04 (nginx 1.24, PHP 8.3, MariaDB 10.11, Docker 29), Einzelserver. Was genau geprüft ist, steht unter „Getestet“ |

Wählbare Datenbank-Versionen pro Datenbank: Im normalen Formular **Sites → Datenbanken** gibt es statt „Typ“ das Feld **Datenbank-Version**. Dort steht weiter der System-Datenbankserver (MySQL/MariaDB, optional PostgreSQL) zur Wahl, dazu **jede Version mit offiziellem Docker-Image: MySQL 5.5 – 26.7, MariaDB 5.5 – 13.0 und PostgreSQL 9.2 – 18** (58 Versionen). Zusätzlich kann der Admin **exakte Versionen** wie PostgreSQL 16.8 oder MySQL 8.4.3 anlegen. Jede so angelegte Datenbank läuft als **eigener Datenbankserver in einem Container**. Deshalb lassen sich pro Datenbank Server-Parameter setzen (`--innodb-buffer-pool-size`, `--max-connections`, `--sql-mode` …), siehe „Verfügbare Direktiven“ unten.

Gebaut als ISPConfig-3.3-Extension (Extension-Framework, Datalog, Interface-Plugin, Limit-Registry, Remote-Actions, Cron).

## Funktionen

- **Versionsauswahl** im Core-Formular (mit Suchfeld), gruppiert nach System / MySQL / MariaDB / PostgreSQL. Versionen ohne Hersteller-Support sind markiert („ohne Support seit 04/2026“).
- **Erweiterte Einstellungen** (aufklappbar): Datenbank-Quota, Zeichensatz, Entfernter Zugriff + IP-Liste, **SSL erzwingen**, **Zeitzone**, **Zeitplan für Datenbank-Updates**, **Arbeitsspeicher**, Hinweis zu Ressourcen und Neustart, **Datenbank-Einstellungen** (Textfeld) mit der Liste der **verfügbaren Direktiven** für die gewählte Version. Ein Klick auf eine Direktive fügt sie ein.
- **Benutzer wie gewohnt:** Datenbank-Benutzer und Nur-Lesen-Benutzer aus ISPConfig. Die Passwort-Hashes (MySQL sha2/native, PostgreSQL SCRAM) werden in den Container übernommen, Passwortänderungen wirken sofort.
- **Port:** der kleinste freie aus dem Port-Bereich des Servers. Ports, die die Extensions container und appinstaller dort vergeben haben, werden übersprungen (ab 1.1.1).
- **Status** im Formular: Zustand/Health, Host und Port, laufende Version (z. B. 8.4.11), Größe/Quota, RAM/CPU, letzter Fehler, Log.
- **Aktionen:** Neu starten, Jetzt aktualisieren (neueste Patch-Version laden, vorher Backup), Adminer öffnen.
- **Backups:** automatisch nach dem Backup-Intervall der Datenbank (nachts 1–5 Uhr, Anzahl wie bei der Website), „Jetzt sichern“, Wiederherstellen (der vorherige Stand wird vorher gesichert), In Website ablegen (`private/db-backups/`, per SFTP abholbar), Löschen.
- **Upgrade:** per Auswahl im Formular, vorher automatisches Backup, immer nur ein Schritt zur Zeit. MySQL nur bis zur nächsten Station 5.5 → 5.6 → 5.7 → 8.0 → 8.4 → 9.7 → 26.x (Innovation-Releases dazwischen erlaubt), MariaDB auf jede höhere Version, PostgreSQL innerhalb der Hauptversion (z. B. 16.8 → 16). Versionen, die ihr Datenverzeichnis nicht selbst aktualisieren (MySQL < 8.0.16, MariaDB < 10.4), bekommen danach automatisch `mysql_upgrade`; root wird vor dem Schritt auf 8.4 auf `caching_sha2_password` umgestellt.
- **Fremdzugriff:** Bei „Entfernter Zugriff“ wird der Port zusätzlich auf der öffentlichen IP gebunden. Benutzer werden nur für die eingetragenen IPs angelegt (MySQL-Host bzw. `pg_hba.conf`). Bei einer IP-Liste lässt eine eigene iptables-Kette nur diese Absender zum Container durch.
- **Quota:** Größe von Tabellen und Indizes (minütlich, alle 5 Min. neu berechnet). Bei Überschreitung gibt es nur noch Lesen/Löschen (MySQL/MariaDB wie der Core: `SELECT, DELETE, ALTER, DROP`), PostgreSQL wird schreibgeschützt. Die Größen erscheinen auch unter „Database Quota“ und in den Quota-Mails des Cores.
- **Schutz vor kaputten Einstellungen:** Neue Einstellungen werden vorab geprüft (MySQL `--validate-config`, MariaDB `--verbose --help`, PostgreSQL `postgres -C` gegen das Datenverzeichnis). Ungültige Werte werden nicht übernommen, die Datenbank läuft weiter, der Grund steht im Status. Startet ein Container nach einer Änderung trotzdem nicht (z. B. Speicher reicht nicht), wird er automatisch ohne die Einstellungen neu erstellt.
- **Selbstheilung:** Fehlende oder abweichende Container werden neu erstellt, gestoppte gestartet, verwaiste Container entfernt.
- **Limits** (Kunde/Reseller/Vorlage): „Max. Anzahl an Container-Datenbanken“ (Standard 0 = keine) und „Max. Arbeitsspeicher pro Container-Datenbank“. Bei 0 sieht der Kunde nur den System-Datenbankserver.
- **Admin:** System → **Datenbank-Versionen**: Server freischalten, angebotene Versionen (je Engine mit „alle / nur mit Support / keine“), eigene exakte Versionen, Image-Registry (gegen das Pull-Limit von Docker Hub), Port-Bereich, Bind-Adresse, Fremdzugriff/IP, Firewall-Regeln, RAM-Standard/-Maximum, CPU-Limit, Daten- und Backup-Verzeichnis. Beim Speichern lädt der Server fehlende Images der freigeschalteten Versionen; Fehler (z. B. Pull-Limit) stehen je Version in der Liste.

## Versionen

| Engine | Mitgelieferte Versionen | Standardmäßig angeboten (mit Hersteller-Support, Stand 12/2026) | Image |
|---|---|---|---|
| MySQL | 5.5, 5.6, 5.7, 8.0, 8.1, 8.2, 8.3, 8.4 LTS, 9.0 – 9.6, 9.7 LTS, 26.7 | 8.4 LTS, 9.7 LTS, 26.7 | `mysql:<version>` |
| MariaDB | 5.5, 10.0 – 10.11, 11.0 – 11.8, 12.0 – 12.3, 13.0 | 10.11 LTS, 11.4 LTS, 11.8 LTS, 12.3 LTS, 13.0 | `mariadb:<version>` |
| PostgreSQL | 9.2 – 9.6, 10 – 18 | 15 – 18 | `postgres:<version>-alpine` |

- Die Tags sind rollend: `mysql:8.4` ist immer die neueste 8.4.x. Patch-Updates kommen über „Jetzt aktualisieren“ oder den Update-Zeitplan (nachts 2–6 Uhr).
- **Exakte Versionen** (System → Datenbank-Versionen → Eigene Versionen): z. B. PostgreSQL 16.8, MySQL 8.4.3, MariaDB 10.11.9. Image ist immer das offizielle Tag (`postgres:16.8-alpine`, `mysql:8.4.3` …). Direktiven, Funktionen und Upgrade-Wege richten sich nach der genauen Versionsnummer.
- Versionen ohne Hersteller-Support sind in Auswahl und Admin-Liste markiert („ohne Support seit 10/2023“) und standardmäßig nicht freigeschaltet. Das Formular zeigt dazu eine Warnung. Sie bekommen keine Sicherheitsupdates mehr – nur für Altanwendungen.
- **Nicht dabei:** MySQL 5.1 und älter, PostgreSQL 9.1 und älter – dafür gibt es keine offiziellen Images (MySQL 5.1) bzw. sie laufen nicht ohne root (PostgreSQL 9.1).

Unterschiede alter Versionen, die die Extension automatisch berücksichtigt:

| Version | Besonderheit |
|---|---|
| MySQL 5.5 | nur TLS 1.0 (yaSSL) → wird ohne TLS betrieben, „SSL erzwingen“ nicht möglich; eigener Socket-Pfad |
| PostgreSQL 9.2, 9.3 | 1024-Bit-DH, aktuelle Clients lehnen TLS ab → „SSL erzwingen“ nicht möglich |
| PostgreSQL 9.2 – 9.6 | nur md5-Passwörter: die Extension legt beim Speichern eines Datenbank-Benutzers den md5-Hash an (Passwort einmal neu setzen); Image kennt keine fremden UIDs → eigene `passwd`/`group` schreibgeschützt eingebunden |
| MySQL < 5.7, MariaDB < 10.2 | kein `ALTER USER` → Benutzer per `GRANT … IDENTIFIED BY PASSWORD` |
| MySQL ≥ 9.0 | kein `mysql_native_password` → Benutzer brauchen den sha2-Hash (Passwort einmal neu setzen, falls sehr alt) |
| MariaDB ≤ 10.3 | Programme heißen `mysql`/`mysqldump`, Umgebungsvariablen `MYSQL_*` |
| MySQL/MariaDB vor 8.0 | Standard-Zeichensatz der Extension `utf8mb4` statt `latin1` |

## Verfügbare Direktiven

Format: eine Direktive pro Zeile, `--name=wert` (Anführungszeichen erlaubt, `#` = Kommentar). Es gilt nur die Liste der gewählten Version – welche Direktive es in welcher Version gibt, wurde für alle 58 Images aus `mysqld --verbose --help` bzw. `pg_settings` ermittelt und im Katalog hinterlegt, unbekannte oder für die Version nicht vorhandene Direktiven werden beim Speichern mit Zeilennummer abgewiesen. Puffer (`innodb-buffer-pool-size`, `query-cache-size`, `shared-buffers`) müssen in 90 % des Arbeitsspeichers passen.

- **MySQL/MariaDB:** `character-set-filesystem`, `character-set-server`, `collation-server`, `event-scheduler`, `ft-min-word-len`, `ft-max-word-len`, `group-concat-max-len`, `innodb-buffer-pool-size`, `innodb-lock-wait-timeout`, `innodb-strict-mode`, `innodb-log-file-size` (nicht MySQL 9.x), `interactive-timeout`, `join-buffer-size`, `key-buffer-size`, `local-infile`, `max-allowed-packet`, `max-connections`, `max-heap-table-size`, `myisam-sort-buffer-size`, `optimizer-search-depth`, `optimizer-switch`, `performance-schema`, `read-buffer-size`, `skip-name-resolve`, `sort-buffer-size`, `sql-mode`, `table-definition-cache`, `table-open-cache`, `table-open-cache-instances`, `thread-cache-size`, `thread-stack`, `tmp-table-size`, `wait-timeout`
  - nach Version: `innodb-buffer-pool-instances` (MySQL, MariaDB bis 10.5), `innodb-log-file-size` (MySQL bis 9.2, MariaDB), `innodb-redo-log-capacity` (MySQL ab 8.0.30), `max-execution-time` (MySQL ab 5.7.8), `skip-restrict-fk-on-non-standard-key` (MySQL ab 8.4), `query-cache-limit`/`-size`/`-type` (MySQL bis 5.7, MariaDB), `myisam-repair-threads` (MySQL bis 5.6, MariaDB), `table-open-cache-instances` (MySQL ab 5.6, MariaDB ab 10.2), `join-buffer-space-limit` (MariaDB), `max-statement-time` (MariaDB ab 10.1), `optimizer-use-condition-selectivity` (MariaDB ab 10.0)
- **PostgreSQL:** `max-connections`, `shared-buffers`, `effective-cache-size`, `work-mem`, `maintenance-work-mem`, `temp-buffers`, `wal-buffers`, `min-wal-size`, `max-wal-size` (ab 9.5), `checkpoint-timeout`, `checkpoint-completion-target`, `random-page-cost`, `seq-page-cost`, `effective-io-concurrency`, `default-statistics-target`, `statement-timeout`, `lock-timeout` (ab 9.3), `idle-in-transaction-session-timeout` (ab 9.6), `idle-session-timeout` (ab 14), `log-min-duration-statement`, `max-parallel-workers-per-gather` (ab 9.6), `max-parallel-workers` (ab 10), `max-worker-processes` (ab 9.4), `max-locks-per-transaction`, `jit` (ab 11), `synchronous-commit`, `track-io-timing`, `autovacuum`, `autovacuum-max-workers`, `autovacuum-naptime`, `autovacuum-vacuum-scale-factor`, `autovacuum-analyze-scale-factor`, `default-text-search-config`, `shared-preload-libraries` (`pg_stat_statements`, `auto_explain`), `default-transaction-isolation`

Immer gesetzt (nicht änderbar): Port, Datenverzeichnis, TLS-Zertifikat, `skip-name-resolve`, kein Binlog (MySQL), Zugriffsregeln (`pg_hba.conf`).

## Sicherheitsmodell

| Maßnahme | Umsetzung |
|---|---|
| Ein Server pro Datenbank | Container `ispc-db<ID>`, eine Datenbank, nur deren Benutzer |
| Benutzer im Container | eigene UID pro Datenbank (`200000 + ID`, einstellbar), nicht root, nicht die UID der Website |
| Rechte | `--cap-drop ALL`, `--security-opt no-new-privileges`, Read-only-Dateisystem, `--pids-limit` |
| Ressourcen | RAM-Limit = Swap-Limit (kein Swap), optional CPU-Limit |
| Netz | gemeinsames Docker-Netz `ispc-dbv` **ohne Verbindung der Container untereinander** (`enable_icc=false`); Port nur auf `127.0.0.1`, bei Fremdzugriff zusätzlich auf der öffentlichen IP |
| Zugang | Benutzer nur für das Docker-Gateway (lokale Verbindungen) und die eingetragenen Remote-IPs; Root nur über den Socket im Container |
| Dateien | `/var/lib/ispconfig-dbversions/db<ID>` (Verzeichnis 0700 root, Daten 0700 Datenbank-UID); Root-Passwort und TLS-Schlüssel nur für den Datenbankprozess lesbar, nicht in der Prozessliste |
| TLS | selbst signiertes Zertifikat pro Datenbank (RSA-Schlüssel im PKCS#1-Format); „SSL erzwingen“ = `REQUIRE SSL` je Benutzer (alle MySQL-/MariaDB-Versionen, ohne Neustart) bzw. `hostssl` in `pg_hba.conf` |
| Docker-Aufrufe | `proc_open()` mit Argument-Array, keine Shell |
| Adminer | eigene Sitzung, Zugangsticket aus dem Panel (8 h), nur die freigegebene Datenbank, nur deren Benutzer, Passwort nötig; keine Versionsabfrage bei adminer.org |

**Grenze:** Docker läuft als root-Daemon. Die Härtung verhindert die üblichen Ausbrüche, ersetzt aber keine VM-Isolation.

## Installation

Voraussetzungen: ISPConfig **3.3.2 oder neuer**, Docker CE auf den Datenbankservern, `php-pgsql` im Panel, wenn Adminer für PostgreSQL genutzt werden soll.

```bash
git clone https://github.com/syntehh/ispconfig-extensions.git
cd ispconfig-extensions/ispconfig-dbversions
./install.sh install      # als root; auf JEDEM Server, Master zuerst
```

Danach:

1. Aus ISPConfig ab- und wieder anmelden (Plugin-Cache, Menü).
2. **System → Datenbank-Versionen**: Server prüfen. Bei einer Neuinstallation wird der Server automatisch freigeschaltet, wenn Docker läuft (Standardversionen: alle, die noch Hersteller-Support haben). Images werden im Hintergrund geladen; die erste Datenbank einer Version kann sonst 1–2 Minuten dauern.
3. **Kunden → Bearbeiten → Limits → Container-Datenbanken**: Anzahl > 0 setzen (Standard 0). Kunden brauchen außerdem einen Datenbankserver unter „Datenbankserver“ und ein Datenbank-Limit ≠ 0.

- Update: `git pull` im Repository, dann `./install.sh update` (auf jedem Server). Von 1.0.0 auf 1.1.0: Bestehende Datenbanken laufen ohne Neustart weiter; nur MySQL-/MariaDB-Datenbanken mit „SSL erzwingen“ starten einmal neu (die Pflicht hängt jetzt am Benutzer). Neue Versionen sind nach dem Update nicht automatisch freigeschaltet – unter System → Datenbank-Versionen auswählen.
- **Docker-Hub-Pull-Limit:** Anonyme Pulls sind begrenzt. Wer viele Versionen anbietet, führt auf dem Server einmal `docker login` aus oder trägt unter System → Datenbank-Versionen eine Registry ein (z. B. `mirror.gcr.io/library`, Googles Spiegel von Docker Hub). Die Extension lädt nur fehlende Images und bricht beim Limit sauber ab.
- Deinstallation: `./install.sh uninstall`. Gibt es noch Container-Datenbanken, bricht das Skript ab. Mit `--force` werden die Container gestoppt; Tabellen, Daten und Backups bleiben erhalten, eine spätere Neuinstallation startet die Datenbanken wieder.

`install.sh` stammt von der Container-Extension und enthält dieselben Workarounds für ISPConfig 3.3.2p1 (DDL-Rechte nur während der Installation, `LOGLEVEL_INFO`, Master-Grants). Zusätzlich trägt die Extension das Feld „Datenbank-Einstellungen“ in `security/ids.whitelist.custom` ein, sonst wertet PHPIDS `--sql-mode=…` als Angriff.

## Bedienung

- **Neue Datenbank:** Sites → Datenbanken → Neue Datenbank, Version wählen, Benutzer zuweisen (Pflicht bei Container-Datenbanken), speichern. Nach spätestens einer Minute läuft der Server, Host und Port stehen im Status (z. B. `127.0.0.1:33000`).
- **Anwendung verbinden:** Host `127.0.0.1`, Port aus dem Status, Benutzer/Passwort wie in ISPConfig. Bei „SSL erzwingen“ TLS aktivieren und die Zertifikatsprüfung abschalten (selbst signiert).
- **Bestehende System-Datenbank umziehen:** nicht per Klick. Neue Datenbank mit der gewünschten Version anlegen, Dump einspielen (z. B. über Adminer → Import).
- **Benutzer ohne passenden Hash:** Für PostgreSQL ≥ 10 und MySQL ≥ 9.0 muss das Passwort eines Benutzers, der vor ISPConfig 3.3 angelegt wurde, einmal neu gesetzt werden; für PostgreSQL 9.x das Passwort jedes Benutzers einmal nach der Installation von 1.1.0 (md5-Hash). Das Formular sagt das beim Speichern.

## Architektur

```
Panel                                                     Server
 sites/database_edit.php ─ Interface-Plugin dbversions_ui_plugin
   ├─ web_database (type = "mariadb-11.8" …) ─ Datalog ─> dbversions_plugin: database_* → apply()
   └─ dbversions_database (Einstellungen)    ─ Datalog ─> dbversions_plugin: dbversions_database_* → apply()
 web_database_user (Passwort)                ─ Datalog ─> dbversions_plugin: database_user_* → sync()
 dbversions/database_action.php ─ sys_remoteaction ─────> Warteschlange → Cron 500-dbversions_monitor
 Status/Backups <── dbversions_status / dbversions_backup <── Monitor (minütlich, über dbmaster)
 System → Datenbank-Versionen ─ dbversions_server (Master-Tabelle)
```

Der Core verwaltet nur Datenbanken mit `type = mysql` bzw. `postgresql` (auch beim Core-Backup). Container-Datenbanken haben einen eigenen Typ und werden komplett von der Extension verwaltet, ohne Core-Patch.

| Datei | Zweck |
|---|---|
| `dbversions/lib/dbversions_catalog.inc.php` | Versionen, Direktiven, Prüfung der Einstellungen (Panel + Server) |
| `dbversions/interface/lib/plugin.d/dbversions_ui_plugin.inc.php` | Formular: Vorlage, Prüfungen, Limits, Speichern |
| `dbversions/interface/templates/*.htm`, `js/dbversions.js` | Versionsauswahl, erweiterte Einstellungen, Status, Backups |
| `dbversions/interface/database_status.php`, `database_action.php` | Status (JSON), Aktionen (CSRF, Remote-Actions) |
| `dbversions/interface/adminer_open.php`, `adminer.php`, `lib/adminer/` | Adminer 6.1.2 (Apache 2.0/GPL 2) mit Ticket |
| `dbversions/interface/server_list.php`, `server_edit.php` | Admin-Einstellungen |
| `dbversions/server/lib/dbversions_driver.inc.php` | Docker-Treiber: Spezifikation, Benutzer, Backup, Firewall |
| `dbversions/server/dbversions_plugin.inc.php` | Datalog-Events, Remote-Actions |
| `dbversions/server/cron/500-dbversions_monitor.inc.php` | Monitor, Warteschlange, Selbstheilung, Quota, Backups/Updates nachts |

Änderungen sind idempotent: Jeder Container trägt einen Hash seiner Startparameter. Speichern ohne Änderung startet nichts neu, eine Änderung erstellt den Container neu (Daten bleiben). Server-Einstellungen (Bind-IP, Fremdzugriffs-IP, CPU-Limit) übernimmt der Monitor beim nächsten Lauf.

## Getestet (End-to-End gegen ISPConfig 3.3.2p1)

- **Alle 58 eingebauten Versionen** (MySQL 5.5 – 26.7, MariaDB 5.5 – 13.0, PostgreSQL 9.2 – 18) nacheinander als Kunde über das Panel angelegt und aus PHP (mysqli/PDO) verbunden: Lese-/Schreib-Benutzer schreibt UTF-8-Text (`äöü€`), Nur-Lesen-Benutzer liest ihn, Schreiben wird ihm verweigert. Fremde Datenbank auf demselben Server: abgewiesen. Danach über die Remote-API gelöscht, Container und Daten entfernt.
- **Eigene Versionen:** `pgsql 16.8`, `mysql 8.4.3`, `mariadb 10.11.9` angelegt, gezogen und wie oben geprüft. Doppelte oder unbekannte Versionen (PostgreSQL 9.1, MySQL 7.0) weist die Seite ab. Upgrade einer festen Version auf die laufende Reihe (16.8 → 16).
- **Upgrade-Ketten mit Daten:** MySQL 5.5 → 5.6 → 5.7 → 8.0 → 8.4 → 9.7 → 26.7 (Backup vor jedem Schritt, `mysql_upgrade` bis 8.0.15, Benutzer am Ende auf `caching_sha2_password`; Sprünge wie 5.5 → 5.7 werden nicht angeboten). MariaDB 5.5 → 10.0 → 10.3 → 10.11 → 12.3.
- **Update 1.0.0 → 1.1.0** mit laufenden Datenbanken: Migration läuft, Container werden nicht neu erstellt (außer bei geänderten Startparametern).
- Härtung per `docker inspect`: UID, Capabilities, read-only, Speicher = Swap, Ports nur 127.0.0.1.
- **Einstellungen:** gültige Werte wirken (`max_connections`, Pufferpool, `sql_mode`, PostgreSQL `shared_buffers`/`work_mem`/`pg_stat_statements`/Zeitzone). Ungültige Direktiven, Versionen ohne die Direktive und zu große Puffer weist das Formular ab. Werte mit gültiger Syntax, die der Server ablehnt (Kollation, Zeichensatz, `min_wal_size`), stoppen die Datenbank nicht (Vorabprüfung bei MySQL, MariaDB, PostgreSQL 18). Abstürzende Konfiguration ohne Vorabprüfung führt zum automatischen Rückfall (MariaDB, PostgreSQL 17).
- **SSL erzwingen** (MySQL 5.6, 5.7, 8.4, MariaDB 10.0, PostgreSQL 9.4, 10, 17): ohne TLS abgewiesen, mit TLS verbunden (TLS 1.2 bei den alten, TLS 1.3 bei den neuen Versionen). Bei MySQL 5.5 und PostgreSQL 9.2/9.3 blendet das Formular die Option aus, ein manipulierter POST wird abgewiesen.
- **Formular je Version:** Direktivenliste passt sich an (z. B. `query-cache-size` bei MySQL 5.7, `innodb-redo-log-capacity` bei 8.4, `jit` bei PostgreSQL 17), Warnung bei Versionen ohne Support, keine JavaScript-Fehler.
- **Fremdzugriff:** Port auf öffentlicher IP, Benutzer je Remote-IP, iptables-Kette mit RETURN/DROP; Datenbanken ohne Fremdzugriff sind über die öffentliche IP nicht erreichbar.
- **Backups** über die Status-Buttons im Browser: Jetzt sichern, Wiederherstellen (inkl. Sicherung vorher), In Website ablegen (gehört dem Website-Benutzer), Löschen. Backup und Restore für PostgreSQL 18 und MySQL 9.7: Eigentümer und Leserechte bleiben erhalten. Zeitplan-Logik geprüft.
- **Upgrades:** MySQL 8.0 → 8.4 und MariaDB 10.11 → 11.8 über das Formular, jeweils mit Backup vorher; die Daten bleiben erhalten. Ein Sprung 8.0 → 9.7 wird nicht angenommen.
- **Jetzt aktualisieren:** „bereits aktuell“ und echtes Update (Backup, neues Image, Daten bleiben).
- **Weitere Fälle:** Passwortänderung wirkt in allen Containern (MariaDB, MySQL 9.7 sha2, PostgreSQL SCRAM). Quota bei MySQL und PostgreSQL: wird gesperrt und nach dem Aufräumen wieder frei. Deaktivieren und Aktivieren. Selbstheilung nach `docker rm`, verwaiste Container werden entfernt. Löschen entfernt Container, Daten und Statuszeilen.
- **Limits:** Bei Limit 0 werden keine Container-Versionen angeboten, auch ein manipulierter POST wird abgewiesen. Die Limit-Felder erscheinen im Kundenformular.
- **Remote-API:** Container-Typen werden abgewiesen, System-Datenbanken funktionieren weiter.
- **Adminer:** Login für MariaDB und PostgreSQL (Nur-Lesen-Benutzer), Manipulation von Server-Parameter oder Datenbank-ID abgewiesen.
- Installation, Update, `uninstall` (Abbruch bei vorhandenen Datenbanken), `uninstall --force` und Neuinstallation: Alle Datenbanken laufen danach wieder mit ihren Daten.

Nicht getestet: echtes Multiserver-Setup, die nächtlichen Läufe in Echtzeit (Logik und Funktionen einzeln getestet), Firewall-Sperre mit einem echten fremden Host, IPv6.

### ISPConfig 3.3.3 (ab 1.1.1)

Gegen **ISPConfig 3.3.3p2** (nginx 1.24, PHP 8.3, MariaDB 10.11, Docker 29) geprüft, als Kunde über das Core-Formular: Versionsauswahl wird angeboten und angenommen (3.3.3 lässt bei Auswahlfeldern nur noch Werte aus der Optionsliste zu), MariaDB 11.8 angelegt, Container gehärtet (eigene UID, read-only, `cap_drop ALL`), Verbindung mit dem Datenbank-Benutzer aus ISPConfig, UTF-8-Text geschrieben und gelesen, Status im Monitor, Löschen über die Datenbankliste entfernt Container und Daten.

Behoben in 1.1.1: Auf einem frisch installierten ISPConfig 3.3.3 fehlte der Menüpunkt **System → Datenbank-Versionen**. 3.3.3 liefert den Ordner `interface/web/admin/lib/menu.d` nicht mehr mit, und die Aktion `c` der `file.list` legt ihn nicht an; die Datei wurde stillschweigend ausgelassen (`chown: cannot access …dbversions.menu.php`). Die `file.list` legt den Ordner jetzt selbst an.

Auf 3.3.3p2 nicht erneut geprüft: MySQL- und PostgreSQL-Versionen, Upgrades, Backups, Fremdzugriff, Quota, Adminer.

## Unit-Tests

`php dbversions/tests/run_tests.php` (ohne ISPConfig und ohne Docker, rund 1850 Prüfungen; die Zahl sinkt um eins, sobald eine Version ihr Support-Ende erreicht und aus der Standardauswahl fällt) für den Versionskatalog und die Server-Parameter:

- **Versionen:** Jede Version hat ein offizielles Image mit der Version als Tag. Eigene Versionen des Administrators: ungültige, zu lange und schon vorhandene werden übergangen. Upgrade-Ziele: nur dieselbe Engine, nur aufwärts, MySQL nicht über die nächste Langzeitversion hinweg, PostgreSQL nur innerhalb der Hauptversion.
- **Server-Parameter** (`parse_settings`, die einzige Stelle zwischen dem Text des Kunden und der Kommandozeile des Datenbankservers): Das Beispiel jedes Parameters wird für jede Engine angenommen. 57 Optionen, die nie auf die Kommandozeile dürfen (`plugin-load`, `init-file`, `secure-file-priv`, `datadir`, `bind-address`, `archive-command`, `config-file` usw.), werden bei allen drei Engines abgelehnt. Jeder Parameter lehnt Werte außerhalb seiner Form ab; ein Wert kann keine zweite Option mitbringen. Doppelte Parameter, Parameter einer anderen Engine oder Version, mehr als 100 Zeilen und Puffer über 90 % des RAM-Limits sind Fehler. Ein Fehler in einer Zeile heißt: kein Parameter wird übernommen. Fehlermeldungen tragen kein Markup aus der Eingabe.
- **Eigenschaften je Version** für den Server-Treiber (Passwortverfahren, Programmnamen, Datenordner von PostgreSQL 18).

Gegengeprüft mit zwölf absichtlich eingebauten Fehlern; jeder lässt Prüfungen scheitern.

Aufgefallen, nicht geändert:

- `--sql-mode=""` wird wie jeder leere Wert abgelehnt. Ein leerer SQL-Modus lässt sich also nicht setzen; ohne Strict-Mode geht `--sql-mode=NO_ENGINE_SUBSTITUTION`.
- Die Prüfung eigener Versionen (`valid_version`) nimmt einen Zeilenumbruch am Ende an (dasselbe Muster wie in der Container-Extension 1.2.0). Das Formular entfernt ihn vor der Prüfung, deshalb ist nichts geändert.

## Bekannte Grenzen

- Die Datenbankliste des Cores zeigt die Version nicht an (kein Hook in der Liste). Sie steht im Formular.
- Container-Datenbanken lassen sich nicht über die Remote-API anlegen oder ändern.
- Eine bestehende Datenbank kann nicht zwischen System und Container wechseln, PostgreSQL-Hauptversionen nicht wechseln. Der Name ist fest.
- PostgreSQL-Quota ist weich: Die Datenbank wird mit `default_transaction_read_only` schreibgeschützt. Zum Aufräumen in der Sitzung `SET default_transaction_read_only = off;` ausführen.
- Core-Website-Backups enthalten Container-Datenbanken nicht. Dafür gibt es die eigenen Backups unter `/var/backup/dbversions/db<ID>/`. Sie bleiben beim Löschen einer Datenbank auf der Platte, ihre Einträge im Panel verschwinden.
- Jede Container-Datenbank ist ein eigener Server: MySQL braucht ca. 400 MB RAM, MariaDB ca. 100 MB, PostgreSQL ca. 50 MB ohne Last.
- Adminer läuft im Panel und verbindet sich über `127.0.0.1`. Liegt die Datenbank auf einem anderen Server, nutzt Adminer die Fremdzugriffs-IP; dort muss die IP des Panels erlaubt sein.
- Änderungen greifen beim nächsten `server.php`-Lauf (≤ 1 Minute), Aktionen über den minütlichen Monitor.
- **Alte Versionen ohne Sicherheitsupdates** (Support-Ende überschritten, siehe Tabelle oben) sind standardmäßig nicht freigeschaltet. Wer sie freigibt, bietet Software mit bekannten Lücken an; das Formular warnt den Kunden. Fremdzugriff sollte man für diese Versionen nicht erlauben.
- MySQL 5.5 und PostgreSQL 9.2/9.3 können kein brauchbares TLS (nur TLS 1.0 bzw. keine Zertifikatsdateien). „SSL erzwingen“ ist dort ausgeblendet und wird abgewiesen.
- PostgreSQL vor Version 10 kennt nur `md5`-Passwörter. Den Hash erzeugt das Panel beim Speichern des Benutzers. Für Benutzer, die vor 1.1.0 oder über die Remote-API angelegt wurden, einmal das Passwort im Panel neu setzen.
- Docker Hub begrenzt anonyme Image-Downloads je IP. Beim Freischalten vieler Versionen zieht der Monitor nur fehlende Images und meldet das Limit in den Server-Einstellungen; alternativ einen Spiegel eintragen (z. B. `mirror.gcr.io/library`).
