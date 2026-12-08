# ISPConfig-Extension „appinstaller“: Apps per Klick installieren

> Teil der Sammlung [ispconfig-extensions](../README.md) · Version **1.4.0** · [Änderungen](../CHANGELOG.md)

**Kurz gesagt:** Im Panel eine Website wählen, eine App wählen (z. B. WordPress, Nextcloud, Shopware 6 oder Odoo) und auf „Installieren“ klicken. Die Extension lädt die aktuelle Version vom Hersteller, legt Datenbank, Webserver- und PHP-Einstellungen an, richtet den Administrator ein und zeigt die Zugangsdaten im Panel.

| | |
|---|---|
| **Braucht** | ISPConfig 3.3.2 oder neuer mit nginx; `rsync`, `unzip`, `bzip2`; für Container-Apps Docker CE mit Compose-Plugin |
| **Installieren auf** | jedem Server, Master zuerst |
| **Im Panel** | *Webseiten → Apps* für Kunden, Reseller und Admin (Limits je Kunde); *System → App-Installer* für den Admin |
| **Getestet mit** | ISPConfig 3.3.2p1 und 3.3.3p2 auf Ubuntu 24.04 (nginx 1.24, PHP 8.3, MariaDB 10.11, Docker 29), Einzelserver. Was genau geprüft ist, steht unter „Getestet“ |

Unter **Webseiten → Apps → App installieren** wählt man zuerst die **Website**, dann die **App**, gibt Titel, Administrator und E-Mail an und klickt auf **Installieren**. Der Server lädt die aktuelle Version, legt Datenbank, Webserver-Konfiguration, PHP-Einstellungen und Cronjob an, richtet den Administrator ein und zeigt die Zugangsdaten im Panel (zusätzlich per E-Mail).

Zwei Arten von Apps:

- **Programme**: PHP-Anwendungen im Web-Ordner der Website (auch in einem Unterverzeichnis), ausgeführt vom PHP-FPM der Website.
- **Container-Apps** (Beta): Docker-Anwendungen, die Domain wird per nginx-Proxy auf die App geleitet. **Dienste** (z. B. OpenSearch) laufen ohne Weboberfläche nur auf 127.0.0.1, die Website bleibt unverändert.

Gebaut als ISPConfig-3.3-Extension (Extension-Framework, Datalog, `menu.d`, `plugin.d`, Limit-Registry, Remote-Actions, Cron).

## Katalog

| App | Art | Version | Installation |
|---|---|---|---|
| WordPress | Programm | aktuell (de_DE- oder en_US-Paket) | `wp_install()` mit eigener `wp-config.php`, Permalinks `/%postname%/`, Dateieditor aus |
| Nextcloud | Programm | aktuell | `occ maintenance:install`, Datenverzeichnis `private/nextcloud-data`, Trusted Domains, Cron-Hintergrundjobs, APCu, Sprache/Region |
| Joomla! | Programm | aktuell (6.x ab PHP 8.3, sonst 5.x) | offizieller CLI-Installer, SEF-URLs, `installation/` entfernt |
| Drupal | Programm | aktuelle stabile Version | `install_drupal()` mit Standard-Profil (wie Drush), Sprache de/en, `trusted_host_patterns` |
| TYPO3 | Programm | aktuelle LTS (Classic-Modus) | Quellpaket in `private/typo3_src-<Version>`, Symlinks im Web-Ordner, `typo3 setup` mit Startseite |
| MediaWiki | Programm | aktuelle LTS | `maintenance/run.php install`, kurze URLs im Hauptverzeichnis |
| Matomo | Programm | aktuell | Web-Installer wird lokal automatisch durchlaufen, Archivierung per Cron statt Browser |
| Shopware 6 | Programm | aktuell (Produktionstemplate) | `composer create-project shopware/production`, `system:install --basic-setup`, eigener Admin statt `admin/shopware`, Performance-Einstellungen (siehe unten), Queue per Cronjob statt Admin-Worker |
| n8n | Container | stable | Besitzer-Account per REST-API |
| Gitea | Container | 1.x rootless | SQLite, SSH aus, Registrierung aus, Administrator per CLI + API |
| Vaultwarden | Container | latest | Admin-Token als Argon2-Hash, Registrierung nur per Einladung |
| Grafana | Container | latest | Administrator per Umgebung, Registrierung aus, keine Telemetrie |
| Mattermost | Container | Team Edition + PostgreSQL 17 | erster Benutzer per API = System-Admin |
| Odoo | Container | 20.0, 19.0 oder 18.0 (Community) + PostgreSQL 17 | Datenbank, Sprache, Administrator und Firmenname vor dem ersten Start, siehe [Odoo](#odoo-ab-140) |
| RabbitMQ | Container | 4.x mit Management | Management-UI über die Domain, AMQP nur auf 127.0.0.1 |
| OpenSearch | Dienst | 3.x | Single-Node ohne Security-Plugin, nur 127.0.0.1 |

Downloads nur per HTTPS vom Hersteller; Prüfsummen werden geprüft, wo der Hersteller sie maschinenlesbar anbietet (WordPress SHA-1, Nextcloud SHA-256, TYPO3 SHA-256, Drupal MD5, Composer SHA-256). Joomla, MediaWiki und Matomo veröffentlichen nur GPG-Signaturen bzw. nichts; dort steht im Protokoll „keine Prüfsumme vom Hersteller, nur HTTPS“.

## Ablauf

1. **Website wählen** (Kunde: eigene Websites, Reseller: die seiner Kunden, Admin: alle mit Kundennamen). Bereits installierte Apps der Website werden angezeigt.
2. **App wählen**: Kacheln nach Kategorien, mit Art (Programm/Container/Dienst), Version und Beta-Kennzeichen. Nicht verfügbare Apps sind ausgegraut mit Grund (Server nicht freigeschaltet, kein Docker …).
3. **Einstellungen**: Verzeichnis (bei Apps, die das unterstützen), Titel, Administrator, E-Mail (vorbelegt mit der Kunden-E-Mail), Passwort (leer = wird erzeugt) und Sprache. Darunter steht, was passieren wird. Lizenz akzeptieren, bei Programmen dem Ersetzen vorhandener Dateien zustimmen, bei Container-Apps der Umleitung der Domain. „Installieren“ fragt noch einmal nach.
4. Die Detailseite zeigt Fortschrittsbalken, aktuellen Schritt und das Protokoll live. Danach: Adresse, Administrations-Link, Version, Zugangsdaten (verdeckt, „anzeigen“), Datenbankdaten, Hinweise. Die Zugangsdaten lassen sich nach dem ersten Login aus dem Panel löschen.

Was das Panel beim Klick auf „Installieren“ anlegt (über das Datalog, daher auch im Multiserver-Betrieb korrekt):

- **Datenbank und Datenbank-Benutzer** (MySQL/MariaDB, Präfix aus der ISPConfig-Konfiguration, utf8mb4, ohne Fernzugriff).
- **Webserver-Konfiguration** (nur nginx): Gibt es die vorgefertigte Konfiguration aus der Extension [webpresets](../ispconfig-webpresets/README.md) (Name wie „WordPress (Einzelseite / Multisite mit Subdomains)“, „Nextcloud“, „Shopware 6.5 – 6.7“, „TYPO3 12/13 (Classic)“, „Matomo“), wird dieses Direktiven-Schnipsel zugewiesen, inklusive seines PHP-Schnipsels. Sonst ergänzt die Extension die nginx-Direktiven der Website um einen markierten Block (`# appinstaller:begin <ID>` … `end`). Hat die Website bereits ein anderes Schnipsel, bleibt es und ein Hinweis erscheint.
- **PHP**: PHP-FPM wird eingeschaltet, falls die Website keins hat; Standardwerte (memory_limit, Upload …) als markierter Block in „Eigene php.ini-Einstellungen“. Werte, die dort schon stehen, haben Vorrang (PHP-FPM nimmt den ersten).
- **Cronjob** (Nextcloud `cron.php` alle 5 Minuten, Matomo `core:archive` stündlich, Shopware `bin/ispconfig-worker` jede Minute) als Website-Benutzer, wenn das Cron-Limit des Kunden es erlaubt; sonst nutzt die App ihre eingebaute Hintergrundverarbeitung.
- **Container-Apps**: Port aus dem Port-Bereich des Servers; die Website wird über einen markierten Block in ihren nginx-Direktiven (`location ^~ /` mit `proxy_pass http://127.0.0.1:<Port>`) an die App geleitet, mit Proxy-Direktiven für WebSockets, Forwarded-Header, lange Timeouts und große Uploads. Let's-Encrypt-Prüfungen bleiben lokal, die Website behält ihr eigenes Access- und Error-Log. Ein gewähltes Direktiven-Schnipsel wird für die Dauer abgewählt und beim Entfernen der App wieder gesetzt. Bis 1.2.0 setzte die Extension stattdessen den Weiterleitungstyp „proxy“; damit lässt das nginx-Template von ISPConfig `access_log` und `error_log` der Website weg (kein eigenes Log, kein Fail2ban auf dem Log der Website). `./install.sh update` stellt bestehende Container-Apps auf dem Master um.

Die eigentliche Installation macht der Server in einem eigenen Hintergrundprozess (dauert je nach App 10 Sekunden bis 15 Minuten), damit `server.php` nicht blockiert.

## Shopware: Performance-Einstellungen

Bei jeder Shopware-Installation setzt der App-Installer die Empfehlungen aus der Shopware-Doku („Performance tweaks“), die auch FroshTools unter „Performance“ prüft:

| Prüfung | Umsetzung |
|---|---|
| Admin-Worker | `shopware.admin_worker.enable_admin_worker: false`. Die Queue verarbeitet stattdessen der Cronjob der Website (siehe unten) |
| Sending mails over queue | `framework.mailer.message_bus: messenger.default_bus` |
| MailVariables updates | `shopware.mail.update_mail_variables_on_send: false` |
| Product Stream Indexing | `shopware.product_stream.indexing: false` |
| Disable Symfony Secrets | `framework.secrets.enabled: false` |
| BusinessEventHandler logging | `monolog.handlers.business_event_handler_buffer.level: error` |
| App URL external check | `APP_URL_CHECK_DISABLED=1` in `.env.local` |
| `zend.detect_unicode`, `opcache.enable_file_override`, `realpath_cache_ttl` | `0` / `1` / `3600` in den PHP-Einstellungen der Website. Wird auch neben dem vorgefertigten Schnipsel der webpresets-Extension geschrieben, die Werte haben dann Vorrang |
| `opcache.interned_strings_buffer` | gehört zum PHP-FPM-Master und lässt sich nicht pro Website setzen. Der Server schreibt `32` nach `/etc/php/<Version>/fpm/conf.d/99-ispconfig-appinstaller.ini` (nur wenn der aktuelle Wert unter 20 liegt; ein höherer Wert wird nie verkleinert), prüft mit `php-fpm -t` und lädt PHP-FPM neu. Das gilt für alle Websites dieser PHP-Version und bleibt beim Entfernen der App bestehen |

Die Shopware-Einstellungen stehen in `config/packages/zz-ispconfig-appinstaller.yaml` im Shop und lassen sich dort anpassen.

**Cronjob statt Admin-Worker:** Das Panel legt für die Website einen Cronjob an, der jede Minute `bin/ispconfig-worker` startet (als Website-Benutzer). Das Skript schreibt die Installation:

```sh
bin/console scheduled-task:run --no-wait --quiet
bin/console messenger:consume webhook async low_priority --time-limit=50 --memory-limit=512M --quiet
```

Damit laufen die geplanten Aufgaben und die Message-Queue (Indexierung, E-Mails, Webhooks), solange niemand im Admin eingeloggt ist. Vor dem Ende der Installation (`install.lock` fehlt) tut das Skript nichts. Die Transporte werden aus der installierten Shopware-Version gelesen (`webhook` gibt es erst ab 6.7). Lässt das Cron-Limit des Kunden keinen Cronjob zu, bleiben Admin-Worker und direkter Mailversand an, und die Detailseite weist darauf hin.

Nicht automatisch (brauchen zusätzliche Dienste): Increment- und Queue-Speicher in Redis/RabbitMQ, Elasticsearch/OpenSearch.

## Adresse aktualisieren (HTTP/HTTPS, Domain)

Die Adresse einer App wird bei der Installation festgelegt (`http://` oder `https://`, je nachdem ob die Website SSL hat). Bekommt die Website später ein Zertifikat, verliert es oder ändert sich ihre Domain, zeigt die Detailseite der App einen Hinweis („Die Website ist jetzt unter … erreichbar, die App ist noch auf … eingestellt“) mit dem Knopf **Adresse aktualisieren**. Der Knopf steht außerdem immer unter „Aktionen“. Der Server übernimmt dann die aktuelle Adresse der Website in die App:

| App | Was geändert wird |
|---|---|
| Container-Apps | Compose-Datei neu (z. B. Grafana `GF_SERVER_ROOT_URL` und Secure-Cookie, n8n `WEBHOOK_URL`/`N8N_PROTOCOL`, Vaultwarden `DOMAIN`, Gitea `ROOT_URL`, Mattermost `SiteURL`), Container neu erstellt; gestoppte Apps bleiben gestoppt. Odoo hat keine Adresse in seiner Konfiguration: Es übernimmt die neue beim nächsten Login des Administrators (`web.base.url`) |
| WordPress | `siteurl`/`home`, Links in Beiträgen und Seiten |
| Nextcloud | `overwrite.cli.url`, `overwriteprotocol`, neue Domain als vertrauenswürdige Domain |
| Shopware 6 | `APP_URL` in `.env.local`, Domains der Verkaufskanäle (auch Sprachpfade wie `/en`), `cache:clear` |
| TYPO3 | `base` der Site-Konfiguration, Cache leeren |
| MediaWiki | `$wgServer` |
| Drupal, Matomo | bei neuer Domain die erlaubten Hosts (`trusted_host_patterns` bzw. `trusted_hosts`); HTTP/HTTPS erkennen beide selbst |
| Joomla | nichts nötig (speichert keine Adresse) |

Schlägt etwas fehl, bleibt die App im bisherigen Zustand (sie läuft unter der alten Adresse weiter) und die Detailseite zeigt die Meldung.

Nutzt die App HTTPS, leitet die Website HTTP aber noch nicht um, bietet die Detailseite **HTTP → HTTPS-Umleitung einschalten** an (setzt „HTTP auf HTTPS umleiten“ der Website; Admin oder Kunde/Reseller mit SSL-Recht). Der Hinweis erscheint erst, wenn die App selbst auf HTTPS steht, weil die Umleitung vorher bei Programmen wie WordPress eine Weiterleitungsschleife erzeugen würde.

Reihenfolge nach einem neuen Zertifikat: **Adresse aktualisieren**, dann **Umleitung einschalten**.

## Entfernen

Detailseite → **App entfernen**. Ohne Häkchen wird die App nur aus dem App-Installer genommen; Dateien und Datenbank bleiben. Immer zurückgesetzt werden Weiterleitung, nginx-Block, PHP-Block, Schnipsel-Zuweisung und Cronjob, soweit sie noch von der Extension stammen.

- Programme: „Dateien der App löschen“ (Inhalt des Installationsverzeichnisses als Website-Benutzer; ISPConfigs `error/`, `stats/` und Apps in anderen Unterverzeichnissen bleiben) und „Datenbank und Daten löschen“ (Datenbank, Benutzer, bei Nextcloud das Datenverzeichnis).
- Container-Apps: „Daten der App löschen“ (`private/apps/<ID>` bzw. das Docker-Volume).

Wird die Website gelöscht, stoppt der Server zuerst die Container, die Apps verschwinden mit. Wird sie deaktiviert, werden ihre Container gestoppt und beim Aktivieren wieder gestartet.

## Container-Apps

- Laufen als **Website-Benutzer** (`user: UID:GID`), `cap_drop: ALL`, `no-new-privileges`, Arbeitsspeicher = Swap-Limit, CPU-Limit (Standard 2), `pids_limit`, Log-Rotation (3 × 10 MB). Ports nur auf `127.0.0.1`, ein eigenes Docker-Netz pro App.
- Daten in der Website unter `private/apps/<ID>/` (gehören dem Website-Benutzer, zählen zur Quota, sind im Website-Backup). Ausnahme OpenSearch: Das Image läuft nur als eigener Benutzer (UID 1000), die Daten liegen im Docker-Volume `ispc-app<ID>-data`.
- Die Compose-Datei erzeugt die Extension selbst (keine Kundeneingaben im YAML): `/var/lib/ispconfig-appinstaller/apps/<ID>/docker-compose.yml`, root, 0600. Geheimnisse (Schlüssel, Datenbankpasswörter) entstehen einmal und liegen in `state.json` daneben.
- **Aktionen**: Starten, Stoppen, Neu starten, Aktualisieren (Images neu laden, Container neu erstellen; Daten bleiben).
- **Monitor** (minütlich): Zustand je Container, RAM/CPU, die letzten 60 Log-Zeilen im Panel. Fehlende oder abgestürzte Container werden neu gestartet (höchstens alle 5 Minuten), im Panel gestoppte bleiben gestoppt. Container gelöschter Apps werden entfernt. Apps, die gerade installiert, aktualisiert oder entfernt werden oder deren Installation fehlgeschlagen ist, fasst der Monitor nicht an (ab 1.4.0, siehe unten).
- Nach dem Start prüft die Installation, ob die App antwortet und ob die Container nach der Einrichtung stabil laufen (kein Neustart-Kreislauf); sonst „Fehlgeschlagen“ mit den Container-Logs.

## Odoo (ab 1.4.0)

Community Edition aus dem offiziellen Image `odoo:<Version>` mit eigener PostgreSQL 17 (`postgres:17-alpine`). Speicherlimit 2048 MB für Odoo und 512 MB für die Datenbank. Ein Odoo-Image belegt entpackt 3 bis 3,6 GB auf der Platte.

- **Version:** 20.0 (Vorgabe), 19.0 oder 18.0, Auswahl bei der Installation. Die Hauptversion bleibt für die Installation fest, weil Odoo eine Datenbank nicht selbst auf die nächste Hauptversion hebt (dafür gibt es OpenUpgrade der OCA). „Aktualisieren“ holt neue Stände derselben Version. Module aktualisiert das nicht; bei Bedarf in Odoo unter Apps.
- **Einrichtung vor dem Start:** Datenbank `odoo` (wie Odoo sie selbst anlegt: `template0`, Sortierung `C`, `pg_trgm`), Basismodule, Sprache (de_DE oder en_US, ohne Demodaten), Administrator (Login ist die E-Mail-Adresse, Passwort aus dem Formular oder erzeugt), Firmenname und `web.base.url`. Das erledigen Einmal-Container, bevor der Server startet: Die Website zeigt da schon auf den Port, und eine frische Odoo-Datenbank nimmt `admin`/`admin` an. Scheitert die Einrichtung des Administrators, wird die Datenbank wieder gelöscht. Am Ende meldet sich die Installation mit den neuen Zugangsdaten an; erst dann gilt sie als gelungen.
- **Datenbankrolle ohne CREATEDB:** Ein Odoo-Server, dem eine Datenbank genannt wird, die es nicht gibt, legt sie selbst an und initialisiert sie, wieder mit `admin`/`admin`. Odoo verbindet sich deshalb als Rolle `odoo`, der die Datenbank gehört, die aber keine Datenbank anlegen darf; fehlt die Datenbank, schreibt Odoo das nur ins Log. Angelegt wird sie vom Installer als PostgreSQL-Superuser über den lokalen Socket im Datenbank-Container. Dessen Passwort kennt der Odoo-Container nicht.
- **Datenbank-Manager aus** (`list_db = False`), Master-Passwort zufällig. Anlegen, Löschen, Sichern und Wiederherstellen über `/web/database/manager` gibt es nicht.
- **Konfiguration:** Das Startskript schreibt `odoo.conf` bei jedem Start aus der Umgebung des Containers. Kein Passwort steht auf einer Kommandozeile; das Entrypoint-Skript des Images übergibt das Datenbankpasswort sonst als `--db_password`, und Kommandozeilen sieht jeder Benutzer des Servers mit `ps`. Eigene Einträge in `odoo.conf` sind damit nicht vorgesehen.
- **Worker:** zwei für HTTP, einer für Cron, `proxy_mode`, Zeitlimits 600 s CPU und 1200 s Laufzeit je Anfrage (die Vorgabe von 120 s reicht für die Installation großer Module nicht). Mit Workern läuft der Websocket (Benachrichtigungen, Chat) auf einem zweiten Port. Die App belegt deshalb zwei Ports, und die Website bekommt zusätzlich `location ^~ /websocket`.
- **PDF-Berichte:** `report.url` zeigt auf `http://127.0.0.1:8069`. wkhtmltopdf holt Stylesheets damit im Container und nicht über die öffentliche Adresse; das funktioniert auch mit lokaler CA und mit Domains, die nur intern auflösen.
- **Eigene Module:** in `private/apps/<ID>/addons` der Website ablegen, App neu starten, in Odoo die App-Liste aktualisieren.
- **Daten:** `private/apps/<ID>/postgres` (Datenbank), `data` (Filestore, Sitzungen) und `addons`.
- **Sicherung:** Das Website-Backup kopiert die Dateien einer laufenden PostgreSQL; das ist kein verlässlicher Stand. Konsistent: `docker exec ispc-app<ID>-db pg_dump -U postgres -Fc odoo > odoo.dump`, dazu der Ordner `private/apps/<ID>/data/filestore/odoo`.
- **Nach der Installation:** unter Einstellungen → Unternehmen das Land setzen, bevor die Buchhaltung installiert wird (es bestimmt den Kontenrahmen), und einen Postausgangsserver eintragen.

## Sicherheit

| Maßnahme | Umsetzung |
|---|---|
| Keine Shell | alle Befehle per `proc_open()` mit Argument-Array |
| Website-Benutzer | Entpacken, Installer, Composer, `occ`, Löschen usw. laufen per `runuser` als Website-Benutzer mit leerer Umgebung (`env -i`), umask 022; root fasst Dateien in Websites nur zum Verschieben an |
| Passwörter nicht in der Prozessliste | Installer mit Passwörtern (occ, Joomla, MediaWiki, TYPO3, Shopware) bekommen ihre Argumente über stdin und einen kleinen PHP-Wrapper; Gitea-Passwort über die API, nicht per CLI |
| Protokoll | Passwörter und Geheimnisse werden im Protokoll durch `********` ersetzt |
| Downloads | nur HTTPS (auch bei Weiterleitungen), Prüfsumme wo verfügbar, Cache root-only |
| Vorhandene Dateien | werden nicht gelöscht, sondern nach `private/appinstaller-backup/<ID>-<Datum>/` verschoben |
| Fehlgeschlagene Installation | entfernt die eigenen Dateien und leert die eigene Datenbank; „Erneut versuchen“ startet sauber |
| nginx-Konfiguration | sensible Dateien/Ordner gesperrt (Konfiguration, `vendor`, Logs, Uploads ohne PHP …), PHP nur für die Einstiegspunkte, wo die App das vorsieht (Nextcloud, Drupal, Matomo, Shopware) |
| Zugriff | Kunden sehen und ändern nur Apps ihrer eigenen Websites, Reseller die ihrer Kunden; CSRF-Token für alle Aktionen |
| Container | siehe oben; Docker bleibt ein root-Daemon, die Härtung ersetzt keine VM-Isolation |

## Limits und Freischaltung

- **Kunden/Reseller/Vorlagen** (Limit-Registry, Abschnitt „App-Installer“): „Max. Anzahl an installierten Apps“ (Standard −1 = unbegrenzt) und „Max. Anzahl an Container-Apps (Docker)“ (Standard 0). Die Menügruppe „Apps“ erscheint, sobald eines davon ≠ 0 ist. Datenbank- und Cron-Limits des Kunden gelten zusätzlich.
- **System → App-Installer** (Admin): pro Webserver aktiv ja/nein, Programme, Container-Apps (nur wenn Docker gefunden wurde), Port-Bereich (Standard 25000–25999; darf sich mit den Bereichen von container und dbversions überschneiden, belegte Ports werden übersprungen), gleichzeitige Installationen (Standard 2), Zugangsdaten per E-Mail und Absender, angebotene Apps (einzeln abwählbar). Der Server meldet Docker-, Compose- und PHP-Versionen alle paar Minuten.

## Installation

Voraussetzungen: ISPConfig **3.3.2 oder neuer** mit nginx (Apache: Programme funktionieren mit ihrer `.htaccess`, Container-Weiterleitung von Hand), `rsync`, `unzip`, `bzip2`. Für Container-Apps Docker CE mit Compose-Plugin auf dem Webserver. PHP-Erweiterungen je App (die Installation sagt, welche fehlen).

```bash
git clone https://github.com/syntehh/ispconfig-extensions.git
cd ispconfig-extensions/ispconfig-appinstaller
./install.sh install      # als root; auf JEDEM Server, Master zuerst
```

Danach aus ISPConfig ab- und wieder anmelden (Menü und Plugin-Cache). Bei einer Neuinstallation wird der Master automatisch freigeschaltet (Programme ja, Container-Apps, wenn Docker läuft). Weitere Server unter **System → App-Installer** freischalten, für Container-Apps beim Kunden das Limit „Container-Apps“ setzen.

- Update: `git pull` im Repository, dann `./install.sh update` (auf jedem Server).
- Deinstallation: `./install.sh uninstall`. Gibt es noch Container von Container-Apps, bricht das Skript ab; mit `--force` werden sie gestoppt und entfernt (Daten bleiben). Installierte Programme bleiben in den Websites, die Einträge im App-Installer sind danach weg.

`install.sh` enthält dieselben Workarounds für ISPConfig 3.3.2p1 wie die anderen Extensions: DDL-Rechte nur während der Installation, `LOGLEVEL_INFO`, Master-Grants für die Slave-Benutzer. Zusätzlich trägt es die Formularfelder (Titel, Passwort …) in `security/ids.whitelist.custom` ein und hält `server.php`/`cron.php` während des Kopierens an.

## Architektur

```
Panel                                                           Server (Webserver der Website)
 appinstaller/app_install.php ─ web_database(_user), web_domain, cron ─ Datalog ─> Core-Plugins (DB, nginx, Cron)
                              └ appinstaller_instance ───────────── Datalog ─> appinstaller_plugin ─ Job ─> worker.php
 appinstaller/app_show.php <─ app_status.php <─ appinstaller_status <── dbmaster ── worker / Monitor
 appinstaller/app_action.php ─ sys_remoteaction (retry/start/stop/restart/update) ─> appinstaller_plugin ─ Job ─> worker.php
 System → App-Installer ─ appinstaller_server (Master-Tabelle) <── Monitor meldet Docker/PHP
                                                                cron.d/500-appinstaller_monitor: Jobs, Container, Waisen
```

| Datei | Zweck |
|---|---|
| `lib/appinstaller_catalog.inc.php` | Katalog (Texte, Felder, nginx-/PHP-Vorgaben, Validierung) für Panel und Server |
| `interface/web/*.php`, `templates/`, `lib/lang/` | Seiten „App installieren“, „Installierte Apps“, Details, Status (JSON), Aktionen, Server-Einstellungen |
| `interface/web/lib/appinstaller_panel.inc.php` | Rechte, Limits, Konflikte, Ports, Datenbank, Webserver-Konfiguration, Cron |
| `interface/menu/`, `interface/plugin/`, `interface/limits/` | Menü „Apps“ im Modul Webseiten, Menüpunkt im System-Modul, Löschen mit der Website, Limits |
| `server/appinstaller_plugin.inc.php` | Datalog-Events, Website gelöscht/deaktiviert, Remote-Actions → Jobs |
| `server/lib/worker.php`, `appinstaller_jobs.inc.php` | Warteschlange, Lock pro App, Slots für parallele Installationen |
| `server/lib/appinstaller_core.inc.php` | Befehle als Website-Benutzer, Downloads, Entpacken, Zielordner, Datenbank, Status/Protokoll, E-Mail |
| `server/lib/appinstaller_program.inc.php`, `appinstaller_container.inc.php` | Ablauf für Programme bzw. Container (Compose-Erzeugung, Härtung, Aktionen, Monitor) |
| `server/lib/apps/<app>.inc.php` | ein Rezept pro App |
| `server/cron/500-appinstaller_monitor.inc.php` | minütlicher Monitor |

## Getestet (End-to-End gegen ISPConfig 3.3.2p1)

Testsystem: Ubuntu 24.04.5 LTS, ISPConfig 3.3.2p1 Single-Server, nginx, PHP 8.3-FPM, MariaDB 10.11, Docker 29 mit Compose-Plugin. Alle Installationen über das Panel als Kunde (nicht als Admin), danach Login bzw. API-Zugriff mit den angezeigten Zugangsdaten geprüft:

| App | Ergebnis |
|---|---|
| WordPress (Hauptverzeichnis und `/blog`) | Login wp-admin, Permalinks |
| Nextcloud | Login, WebDAV, Hintergrund-Cron, keine Warnungen zu `.htaccess`/Datenverzeichnis |
| Joomla, Drupal, TYPO3, MediaWiki (auch `/wiki`), Matomo (auch Unterverzeichnis) | Login Backend |
| Shopware 6.7 | Admin-API-Token mit dem angelegten Benutzer, Storefront; FroshTools „Performance“: alle oben genannten Prüfungen grün (übrig: Redis/RabbitMQ/Elasticsearch), Cronjob verarbeitet geplante Aufgaben und Queue |
| n8n, Gitea, Vaultwarden (Admin-Token), Grafana, Mattermost, RabbitMQ (Web + AMQP-Port), OpenSearch | Login bzw. API über die Weiterleitung der Website |

Außerdem geprüft:

- **Adresse aktualisieren** nach nachträglichem Zertifikat (lokale CA) für Grafana, n8n, Vaultwarden, Shopware, Nextcloud, Joomla, Matomo, MediaWiki, Drupal: Hinweis erscheint, Aktion stellt um, danach Login bzw. Seitenaufruf über HTTPS erfolgreich (Shopware-Storefront 200 statt 400, Container-Umgebung geprüft). WordPress und TYPO3 zusätzlich in Gegenrichtung (Zertifikat entfernt → HTTP). Domain der Nextcloud-Website umbenannt: neue Domain in `trusted_domains`, `overwrite.cli.url` neu. Klick im Browser: Seite lädt nach Abschluss selbst neu, keine JavaScript-Fehler. Umleitungs-Knopf: HTTP 301 auf HTTPS.
- Sicherheits-Scan aller installierten Apps: keine Konfigurationsdateien, `vendor/`, Logs, Quelltexte (`.php` als Text) oder Uploads mit PHP erreichbar; keine Zugangsdaten in neuen `sys_datalog`-Einträgen.
- Webpresets-Schnipsel wird zugewiesen, wenn vorhanden; sonst eigener nginx-Block, beim Entfernen zurückgesetzt.
- Erneut versuchen nach Fehler, Stoppen (bleibt über den Monitor hinweg gestoppt), Starten, Neu starten, Aktualisieren; Selbstheilung nach `docker rm` (≈ 1 Minute).
- Website deaktivieren/aktivieren stoppt/startet Container; Website löschen entfernt Container und Apps.
- Limits (Container-Limit erreicht → abgewiesen; Limit 0 → kein Menü, Seite gesperrt).
- Entfernen aller Apps mit allen Häkchen: keine Datenbanken, Cronjobs, nginx-/PHP-Blöcke, Weiterleitungen, Container oder Volumes bleiben.
- `install.sh uninstall` (Abbruch bei laufenden Containern), `uninstall --force` (Container gestoppt, Weiterleitungen zurückgesetzt, Zustand archiviert), Neuinstallation und erneuter Rauchtest (Nextcloud, Joomla, Matomo, n8n, Vaultwarden parallel).
- Panel-Seiten ohne JavaScript-Fehler.

Hinweise aus dem Test: Docker Hub begrenzt anonyme Pulls (HTTP 429) – bei vielen Container-Apps auf dem Server `docker login` ausführen; die Extension versucht es dreimal. Bei Nextcloud stellt die Extension die ISPConfig-Fehlerseiten der Website ab (`errordocs`), weil Nextcloud eigene Fehlerseiten braucht.

### ISPConfig 3.3.3 (ab 1.3.0)

Gegen **ISPConfig 3.3.3p2** (nginx 1.24, PHP 8.3, MariaDB 10.11, Docker 29, Ubuntu 24.04) erneut geprüft, als Kunde über das Panel:

- `install.sh install`, alle Seiten der Extension ohne PHP-Meldung (Panel mit `error_reporting = E_ALL`).
- WordPress (mit dem Schnipsel der Extension *webpresets*): Installation, Startseite, Permalinks, Login-Seite, PHP in `wp-content/uploads` gesperrt.
- Vaultwarden (Container-App): Image, Container, Weiterleitung der Domain, Antwort über nginx.
- Entfernen beider Apps mit allen Häkchen: Datenbank, Schnipsel-Zuweisung, PHP-Block, Weiterleitung und Container sind weg.
- Alle zwölf eigenen nginx-Blöcke (ohne *webpresets*): von der Remote-API angenommen, ISPConfig schreibt den vhost, `nginx -t` fehlerfrei.

Hintergrund der Änderung in 1.3.0: ISPConfig 3.3.3 lehnt `include`, `error_log`, `access_log` (außer `off`) und die `*_temp_path`-Direktiven in den nginx-Direktiven einer Website ab (`security/nginx_directives.blacklist`). Die eigenen Blöcke für Nextcloud, Drupal, Matomo und Shopware enthielten `include /etc/nginx/fastcgi_params;`. Die Installation lief trotzdem (der Block geht über das Datalog), aber der Admin konnte die Direktiven einer solchen Website danach im Panel nicht mehr ändern. Die FastCGI-Parameter stehen jetzt ausgeschrieben im Block. Außerdem ruft der Server `curl_close()` nur noch vor PHP 8 auf (seit PHP 8.5 deprecated), und `install.sh` entfernt beim Beenden nur noch die eigene Sperrdatei `.ispconfig_lock` (vorher auch die eines gerade laufenden `server.php`, z. B. bei `./install.sh install` auf einem installierten System).

Ebenfalls neu in 1.3.0 und gegen 3.3.3p2 geprüft (Weiterleitung der Container-Apps als nginx-Direktiven): Vaultwarden mit dem vorigen Stand installiert (Weiterleitungstyp „proxy“, vhost ohne `access_log`), dann `install.sh update`: „Weiterleitung auf nginx-Direktiven umgestellt“, App weiter erreichbar, vhost mit `access_log`, Anfragen im Log der Website, ACME-Pfad lokal, andere nginx-Direktiven der Website bleiben. App entfernen: Block weg. Neuinstallation auf einer Website mit Direktiven-Schnipsel: Schnipsel abgewählt, App erreichbar, eigenes Log; nach dem Entfernen ist das Schnipsel wieder gesetzt. Website mit eigener `location /`: Installation mit Hinweis abgelehnt.

Auf 3.3.3p2 nicht erneut geprüft: die übrigen Apps des Katalogs, „Adresse aktualisieren“, Limits, Deinstallation.

### Unit-Tests

`php appinstaller/tests/run_tests.php` (ohne ISPConfig und ohne Docker, 492 Prüfungen):

- **Katalog:** Jeder Eintrag ist vollständig, Ports sind lückenlos, Versionen und zusätzliche Weiterleitungs-Orte sind gültig.
- **Formular:** Titel, Benutzer, E-Mail, Sprache, Version und Passwortregeln samt Ablehnungen; erzeugte Passwörter bestehen die eigenen Regeln.
- **nginx:** Kein Block eines Programms und kein Weiterleitungs-Block enthält, was ISPConfig 3.3.3 in den Direktiven einer Website sperrt. Der Block aller Apps ohne zweiten Port ist derselbe; Odoo bekommt `/websocket` vor `/`.
- **Block-Marker:** setzen und entfernen, auch mit Windows-Zeilenenden; die App 7 fasst den Block der App 70 nicht an.
- **Compose-Dateien aller Container-Apps:** keine Capabilities, keine neuen Privilegien, Speicher-, Prozess- und CPU-Limit, Ports nur auf 127.0.0.1, Volumes nur im Datenordner der App, jedes `$` für Compose maskiert, kein Geheimnis auf einer Kommandozeile, Speicher und Images stimmen mit dem Katalog überein. Welche Dienste den Benutzer ihres Images behalten, steht als Liste im Test (derzeit nur OpenSearch).
- **Odoo:** Image-Tag nur aus den erlaubten Versionen, die Version der ersten Installation gewinnt, Startskript mit `list_db = False` und ohne `dbfilter`, der Odoo-Container kennt das Superuser-Passwort der Datenbank nicht.

Gegengeprüft mit sieben absichtlich eingebauten Fehlern (zum Beispiel `include` wieder im nginx-Block, Port auf allen Schnittstellen, Passwort auf der Kommandozeile): Jeder lässt mindestens eine Prüfung scheitern.

### Odoo und Monitor (1.4.0)

Gegen **ISPConfig 3.3.3p2** (nginx 1.24, PHP 8.3, MariaDB 10.11, Docker 29, Compose 5.7, Ubuntu 24.04), Images `odoo:20.0`, `19.0` und `18.0` vom 12.11.2026, alles als Kunde über das Panel:

- **Je Version einmal vollständig:** Installation (rund eine Minute bei vorhandenen Images), danach über die Website: Login mit den neuen Zugangsdaten, `admin`/`admin` abgelehnt, Datenbank-Manager aus, `db.drop` per RPC abgelehnt, Websocket-Handshake über `/websocket` (101), PDF-Bericht, Firmenname, Sprache, `web.base.url`, ACME-Pfad lokal, Anfragen im Log der Website. Container: Website-UID, `cap_drop ALL`, `no-new-privileges`, Speicherlimits, Ports nur auf 127.0.0.1. Kein Geheimnis auf einer Kommandozeile. Rolle `odoo` ohne Superuser und ohne CREATEDB, keine Demodaten.
- **Benutzung:** Kontakt angelegt, Modul `contacts` installiert, Datei mit 5,8 MB hochgeladen; nach Stoppen, Starten, Neu starten und Aktualisieren aus dem Panel alles noch da. Eigenes Modul in `addons` abgelegt, nach Neustart gefunden und installiert (19.0).
- **Hinter HTTPS** (Anfrage mit `X-Forwarded-Proto: https` direkt an den Container): Odoo übernimmt `https://` als Adresse. Über eine Website mit Zertifikat ist das nicht gelaufen.
- **Abbruch während der Datenbank-Initialisierung** (Einmal-Container beendet): „Fehlgeschlagen“, keine Container; „Erneut versuchen“ erkennt die unfertige Datenbank, legt sie neu an und läuft durch (19.0).
- **Abbruch während der Einrichtung des Administrators:** „Fehlgeschlagen“, die Datenbank ist wieder gelöscht; „Erneut versuchen“ läuft durch (20.0).
- **Datenbank bei laufender App gelöscht:** Odoo legt keine neue an („permission denied to create database … skipping auto-creation“), `admin`/`admin` geht nicht (19.0).
- **Monitor:** Vor 1.4.0 startete er nach einer fehlgeschlagenen Installation die Container wieder; bei Odoo stand damit eine frisch initialisierte Instanz mit `admin`/`admin` unter der Domain (mit dem ersten Entwurf des Rezepts so nachgestellt). Jetzt bleiben die Container nach dem Fehlschlag aus, auch nach dem nächsten Monitor-Lauf. Von Hand gestoppter Container einer installierten App: weiter neu gestartet. Website deaktiviert und wieder aktiviert: Container aus und wieder an.
- **Andere Apps:** Der Weiterleitungs-Block aller übrigen Container-Apps ist Zeichen für Zeichen derselbe wie in 1.3.0 (Vergleich per Skript). Vaultwarden installiert und entfernt. Formulare von WordPress und Vaultwarden ohne Versionsfeld.
- Entfernen mit Daten: Container, Netz, Datenordner und Block in den nginx-Direktiven weg, `nginx -t` in Ordnung.

Nicht geprüft: „Adresse aktualisieren“ für Odoo über eine Website mit Zertifikat, E-Mail-Versand aus Odoo, Modul-Updates nach einem Image-Update, der Wechsel der Hauptversion (nicht vorgesehen), große Datenbanken, Apache, Multiserver. Der zweite und dritte Versuch beim Laden der Images in „Aktualisieren“ (neu in 1.4.0, wie bisher schon bei der Installation) lief nur beim Installieren an, als Docker Hub mit 429 antwortete.

## Bekannte Grenzen

- Kunden, die über die **Remote-API** (`client_add`) ohne die Felder `limit_appinstaller` und `limit_appinstaller_container` angelegt werden, bekommen dort 0 (keine Apps), nicht den Standard −1 des Kundenformulars.

- Ein neuer Block in den nginx-Direktiven bzw. PHP-Einstellungen entfernt Blöcke von Apps, die es nicht mehr gibt (z. B. nach einer Neuinstallation der Extension), damit doppelte Direktiven `nginx -t` nicht scheitern lassen.

- Datenbanken legt der App-Installer auf dem Webserver der Website an; Webserver ohne Datenbankdienst werden abgewiesen (getrennte DB-Server: nicht unterstützt).
- Updates der Programme erledigt die App selbst (WordPress-Autoupdates, Nextcloud-Updater, Composer bei Shopware …). Container-Apps: Button „Aktualisieren“.
- Joomla wird englisch installiert (Sprachpakete im Backend nachladbar). Matomo hat keinen CLI-Installer; der Web-Installer wird lokal durchlaufen, deshalb muss die Website über ihre eigene IP bzw. 127.0.0.1 erreichbar sein.
- Apps lassen sich nicht ineinander verschachteln (z. B. WordPress im Hauptverzeichnis und MediaWiki unter `/wiki`); mehrere Apps in getrennten Unterverzeichnissen gehen. Container-Apps brauchen eine Website für sich.
- Apache: keine Webserver-Konfiguration (Programme bringen ihre `.htaccess` mit), Container-Weiterleitung von Hand. nginx-Vorgaben und Weiterleitung sind nur unter nginx getestet.
- Zugangsdaten stehen im Klartext in der Tabelle `appinstaller_instance` der Master-Datenbank (nicht im Datalog), bis sie im Panel mit „Zugangsdaten löschen“ entfernt werden. Bei Container-Apps liegen Geheimnisse zusätzlich in `state.json` (root, 0600).
- Port-Bereich: Ports, die die Extensions container und dbversions auf dem Server vergeben haben, überspringt die Vergabe (ab 1.3.0); zusätzlich prüft der Server vor dem Start, ob der Port frei ist. Ports anderer Programme kennt das Panel nicht.
- Odoo: Das Sitzungs-Cookie trägt kein `Secure`-Flag (Odoo setzt es nicht, auch nicht hinter HTTPS). Für die Website „HTTP auf HTTPS umleiten“ einschalten.
- Odoo: Weitere Domains als Aliasdomain der Website anlegen. Als Ziel eines eigenen Proxy-Hosts (Extension proxyhosts) gibt die Zielsperre Kunden nur den ersten Port der App frei, nicht den Websocket-Port.
- Odoo: Nur die Community Edition. Die Hauptversion lässt sich nach der Installation nicht ändern.
- Matomo, Joomla und MediaWiki ohne Prüfsumme (siehe oben). Shopware lädt über Composer von GitHub; der Server braucht dafür Zugriff auf github.com und repo.packagist.org.
- Remote-API-Funktionen für den App-Installer gibt es nicht.
- Nicht getestet: echtes Multiserver-Setup, Apache, mehrere PHP-Versionen (die Auswahl des PHP-CLI folgt der PHP-Version der Website), HTTPS-Websites (Let's Encrypt im Testsystem nicht möglich).
