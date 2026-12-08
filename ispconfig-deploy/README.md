# ISPConfig-Extension „deploy“: Websites über das Panel ausliefern

> Teil der Sammlung [ispconfig-extensions](../README.md) · Version **1.0.1** · [Änderungen](../CHANGELOG.md)

**Kurz gesagt:** Der Administrator spielt eine Website über das Panel ein, ohne SSH oder SFTP: Archiv hochladen, von einer URL oder aus Git holen oder aus der CI per API schicken. Jede Auslieferung ist ein Release, das sich mit einem Klick zurückrollen lässt.

| | |
|---|---|
| **Braucht** | ISPConfig 3.3.2 oder neuer; `rsync`, `setpriv` (util-linux), `git`, `openssh-client`, `mariadb-client`; PHP-CLI mit `zip`, `mbstring`, `curl`, `posix`, `mysqli` |
| **Installieren auf** | dem Server mit den Websites |
| **Im Panel** | *Webseiten → Deployment* und *System → Deployment*, nur für den Admin |
| **Getestet mit** | ISPConfig 3.3.2p1 und 3.3.3p2 auf Ubuntu 24.04 (nginx 1.24, PHP 8.3, MariaDB 10.11), Einzelserver. Was genau geprüft ist, steht unter „Getestet“ |

Websites direkt über das ISPConfig-Panel ausliefern, ohne SSH/SFTP: **ZIP oder tar.gz hochladen**, von einer **URL laden**, aus der **Server-Inbox** nehmen, aus **Git** holen oder aus der **CI per API** schicken. Jede Auslieferung wird zu einem **Release** mit **Rollback**, die Anwendung wird erkannt, Hooks (z. B. `composer install`, Migrationen, Wartungsmodus) laufen als Website-Benutzer, ein SQL-Dump aus dem Archiv kann in eine neue oder bestehende Datenbank importiert werden.

Nur für Administratoren. Gebaut als ISPConfig-3.3-Extension (Extension-Framework, `menu.d`, Master-Grants).

## Funktionen

- **Fünf Eingänge**, alle führen in dieselbe Release-Mechanik:
  - **Upload im Panel** per Drag & Drop, in Teilen (Standard 4 MB, höchstens `post_max_size` des Panels), mit SHA-256 pro Teil und **Fortsetzen** nach Abbruch (dieselbe Datei erneut wählen).
  - **Import per URL** (nur https). Der Server lädt selbst, folgt höchstens 5 Weiterleitungen und prüft jede; interne Ziele (10.x, 192.168.x, 127.x, 169.254.x …) sind gesperrt, solange es die Server-Einstellungen nicht erlauben.
  - **Server-Inbox** `/var/lib/ispconfig-deploy/spool/inbox/`: große Archive per `scp` ablegen und im Panel auswählen.
  - **Git** (https oder SSH mit Deploy-Key): Knopf „Jetzt deployen“, **Polling** des Branches oder **Webhook** (GitHub, GitLab, Gitea/Forgejo).
  - **Token-API** für CI-Pipelines, mit Skript `ispc-deploy` und Beispiel für GitHub Actions.
- **Vorschau vor dem Deployen** (nur Inhaltsverzeichnis, nichts wird entpackt): Dateien, Größe, oberste Ordner-Ebene (GitHub-ZIPs: `projekt-main/` wird automatisch entfernt), erkannte Anwendung, PHP-Anforderung aus `composer.json` gegen die PHP-Version der Website, Warnungen (fehlendes `vendor/`, ungebaute Assets, `.git` im Archiv).
- **Erkennung und Profile:** Shopware 6, Laravel, Symfony, WordPress, TYPO3 (Composer), Nextcloud, Magento 2, Matomo, PHP allgemein, statisch. Ein Klick übernimmt das Profil: persistente Pfade und Hooks werden vorbelegt, bei installierter Extension *webpresets* wird das passende Direktiven-Schnipsel genannt.
- **Modi:** *Ersetzen* (web-Ordner = Inhalt, fehlende Dateien werden gelöscht) oder *Zusammenführen* (nur hinzufügen/überschreiben); optional in einen **Unterordner** (`web/blog`).
- **Persistente Pfade** pro Website (z. B. `wp-content/uploads`, `.env`, `public/media`): werden nie gelöscht oder überschrieben, fehlende Dateien kommen beim ersten Mal aus dem Release. `error/` und `stats/` von ISPConfig sind standardmäßig geschützt.
- **Hooks in vier Phasen** (Vorbereiten im Release, vor dem Sync, nach dem Sync, abschließend), freie Befehle, laufen als Website-Benutzer mit der **PHP-CLI der Website** (`{PHP}`), Zeitlimit, Log live im Panel.
- **Datenbank-Import:** SQL-Dump (`.sql`, `.sql.gz`) im Hauptverzeichnis des Archivs in eine bestehende Datenbank der Website oder in eine **neu angelegte** (über das Datalog wie im Core, Präfixe aus den Einstellungen). Die Zugangsdaten werden auf Wunsch in `wp-config.php`, `.env` (Laravel) oder `.env.local` (Symfony/Shopware) geschrieben, falls die Datei fehlt.
- **Releases und Rollback:** Releases außerhalb der Website, gleiche Dateien als Hardlinks (zehn Releases kosten kaum mehr als eines), Standard 3 behalten. Vor dem ersten Deployment wird der bisherige Stand gesichert. Rollback per Klick oder API, Release als ZIP herunterladen.
- **Verlauf:** jedes Release mit Quelle, Bezeichnung, Git-Commit, Dateien/Größe; jeder Job mit Auslöser (Panel-Benutzer, Token mit IP, Polling, Webhook) und vollständigem Log.
- **Übersicht** aller Websites (aktiver Stand, letzter Job, Git), **E-Mail bei Fehlschlag** an die Admin-Adresse von ISPConfig.
- **Sofortstart:** Der Runner wird jede Minute per Cron gestartet und fragt die Warteschlange 55 Sekunden lang jede Sekunde ab. Ein Job beginnt also innerhalb einer Sekunde, ohne `server.php` zu blockieren.

## Ablauf eines Deployments

| Phase | Was passiert | als |
|---|---|---|
| prüfen | Archiv erneut lesen und prüfen (Panel-Vorschau zählt nicht), Quota und Plattenplatz | Website-Benutzer |
| entpacken | in ein neues Release-Verzeichnis, nur normale Dateien und Ordner, 0644/0755 | Website-Benutzer |
| analysieren | Anwendung erkennen, Symlinks/Sonderdateien → Abbruch, SQL-Dump herausnehmen | Website-Benutzer |
| Hooks: vorbereiten | im Release, z. B. `composer install` | Website-Benutzer |
| Deduplizieren | gleiche Dateien wie im vorigen Release → Hardlink | Website-Benutzer |
| sichern | nur beim ersten Deployment: bisheriger Stand als Release „Ausgangsstand“ | Website-Benutzer |
| Hooks: vor dem Sync | im web-Ordner, z. B. Wartungsmodus an | Website-Benutzer |
| synchronisieren | `rsync -rl -c --delete` mit Ausnahmen (persistente Pfade, `/*.sql`, `/.git`) | Website-Benutzer |
| Datenbank | warten bis ISPConfig die neue DB angelegt hat, Import, Konfiguration schreiben | Website-Benutzer (Import mit temporärem DB-Benutzer) |
| Hooks: nach dem Sync | Migrationen, Caches | Website-Benutzer |
| Hooks: abschließend | immer, auch nach Fehlern, z. B. Wartungsmodus aus | Website-Benutzer |

`rsync` vergleicht den **Inhalt** (`-c`), nicht Größe und Zeitstempel: Zwei Builds haben oft gleich große Dateien mit gleichen Zeiten (ZIP speichert Zeiten in 2-Sekunden-Schritten, reproduzierbare Builds setzen feste Zeiten). Geänderte Dateien bekommen die aktuelle Zeit, damit OPcache sie neu lädt; unveränderte bleiben unberührt.

## Hooks

Ein Befehl pro Zeile, ausgeführt mit `bash -o pipefail -c` als Website-Benutzer (ohne Zusatzgruppen, `no_new_privs`, keine Capabilities, `nice 10`, Zeitlimit pro Befehl; bei Überschreitung wird die ganze Prozessgruppe beendet).

- Platzhalter: `{PHP}` (PHP-CLI der Website-PHP-Version, nicht das System-`php`), `{COMPOSER}`, `{WEB}` (Zielordner), `{RELEASE}`.
- Umgebung: `DEPLOY_PHP`, `DEPLOY_COMPOSER`, `DEPLOY_WEB`, `DEPLOY_RELEASE`, `DEPLOY_JOB_ID`, `DEPLOY_SOURCE`, `DEPLOY_LABEL`, `DEPLOY_DOMAIN`, `DEPLOY_PHASE`, `DEPLOY_GIT_SHA`, `HOME`/`TMPDIR` = `tmp/` der Website, `COMPOSER_HOME`; Proxy-Variablen des Servers werden durchgereicht.
- Eine Zeile mit `-` am Anfang darf fehlschlagen (z. B. `-{PHP} artisan down` beim allerersten Deployment, wenn die Anwendung noch nicht da ist), `#` ist ein Kommentar.
- Schlägt ein Hook fehl, bricht das Deployment ab; „abschließend“ läuft trotzdem, wenn „vor dem Sync“ begonnen hatte. Fällt ein Hook *nach* dem Sync, enthält der web-Ordner bereits den neuen Stand; der Verlauf bietet dann den Rollback an.

Beispiel Laravel (Profil-Vorgabe):

```
Vorbereiten:   [ -d vendor ] || {COMPOSER} install --no-dev --optimize-autoloader --no-interaction
Vor dem Sync:  -{PHP} artisan down
Nach dem Sync: {PHP} artisan migrate --force
               [ -e public/storage ] || {PHP} artisan storage:link
               {PHP} artisan config:cache
Abschließend:  -{PHP} artisan up
```

## Datenbank-Import

- Angeboten werden `.sql`/`.sql.gz` im Hauptverzeichnis des Archivs. Solche Dateien werden **nie ausgeliefert**, auch ohne Import.
- Import nur in MySQL/MariaDB-Datenbanken des Systems (Typ `mysql`), die zur Website gehören.
- Der Runner legt einen temporären MySQL-Benutzer an, der nur die Zieldatenbank sieht, importiert als Website-Benutzer mit diesem Zugang und löscht ihn danach. `USE …`/`CREATE DATABASE …` und `DEFINER=…` werden aus dem Dump entfernt (typische Hürden beim Umzug).
- Neue Datenbank: Das Panel legt Benutzer und Datenbank über das Datalog an (wie die Formulare des Cores), zeigt das erzeugte Passwort **einmal** an und entfernt es nach dem Job aus den Job-Daten. Der Runner wartet, bis `server.php` die Datenbank angelegt hat.

## Git

- Repository als `https://…` (öffentlich oder mit Token in der URL) oder SSH (`git@github.com:firma/projekt.git`, `ssh://…`). `file://`, `ext::` und lokale Pfade sind gesperrt.
- **Deploy-Key:** „Schlüssel erzeugen“ legt einen ed25519-Schlüssel an; der private Teil bleibt root-eigen unter `/var/lib/ispconfig-deploy/sites/web<ID>/keys/`, für einen Job bekommt der Website-Benutzer eine Kopie, die danach gelöscht wird. Öffentlichen Schlüssel in GitHub/GitLab als Deploy-Key (nur Lesen) eintragen.
- `git clone --depth 1 --single-branch` als Website-Benutzer, ohne Submodule, `.git/` wird entfernt. Symlinks im Repository brechen das Deployment mit Hinweis ab (aus Sicherheitsgründen).
- **Polling:** alle N Minuten `git ls-remote`; ist der Commit neu, wird deployt. Ein fehlgeschlagener Commit wird gemerkt und nicht alle paar Minuten erneut versucht.
- **Webhook:** `…/deploy/webhook.php?site=<ID>`. GitHub/Gitea/Forgejo: HMAC-SHA256 mit dem Secret; GitLab: „Secret token“. Nur Pushes auf den eingestellten Branch lösen einen Pull aus; `ping` wird beantwortet.
- Projekte mit Frontend-Build (Shopware-Theme, `npm run build`) besser in der CI bauen und das fertige Artefakt per API schicken.

## API und CI

Pro Website ein Token (Reiter **API**, wird nur einmal angezeigt, in der Datenbank nur als SHA-256). Die API nimmt nur Anfragen aus den **erlaubten Netzen** an (Standard: private Netze und localhost).

```bash
curl -kfsSLo ispc-deploy https://panel:8080/deploy/client/ispc-deploy && chmod +x ispc-deploy
ISPC_DEPLOY_URL=https://panel:8080/deploy/api.php \
ISPC_DEPLOY_TOKEN=ispd_… \
./ispc-deploy build.zip --label "v1.2.3"        # oder ein Verzeichnis, oder --git
```

Das Skript lädt in Teilen hoch (SHA-256 pro Teil und gesamt), startet das Deployment, gibt das Log live aus und endet mit 0 (erfolgreich) bzw. 2 (fehlgeschlagen). Optionen: `--mode replace|merge`, `--subdir`, `--strip auto|none|DIR`, `--no-hooks`, `--no-wait`, `-k` (selbst signiertes Panel-Zertifikat).

GitHub Actions:

```yaml
- name: Deploy
  env:
    ISPC_DEPLOY_URL: https://panel.example.com:8080/deploy/api.php
    ISPC_DEPLOY_TOKEN: ${{ secrets.ISPC_DEPLOY_TOKEN }}
  run: |
    curl -fsSLo ispc-deploy https://panel.example.com:8080/deploy/client/ispc-deploy && chmod +x ispc-deploy
    zip -qr build.zip . -x ".git/*" "node_modules/*"
    ./ispc-deploy build.zip --label "${GITHUB_REF_NAME}@${GITHUB_SHA::8}"
```

Aktionen der API (`api.php?action=…`, `Authorization: Bearer <token>`): `info`, `upload_start`, `upload_chunk`, `upload_finish`, `deploy`, `job` (mit `wait=1` Long-Polling bis 50 s), `releases`, `rollback`.

## Von außen erreichbar machen

Port 8080 (das ganze Panel) muss dafür **nicht** öffentlich werden. Stattdessen eine kleine ISPConfig-Website, z. B. `deploy.example.com`, mit Let's Encrypt und diesen nginx-Direktiven:

```nginx
location = /api.php     { proxy_pass https://127.0.0.1:8080/deploy/api.php;     proxy_set_header X-Forwarded-For $remote_addr; client_max_body_size 20m; limit_req zone=one burst=20; }
location = /webhook.php { proxy_pass https://127.0.0.1:8080/deploy/webhook.php; proxy_set_header X-Forwarded-For $remote_addr; }
location = /ispc-deploy { proxy_pass https://127.0.0.1:8080/deploy/client/ispc-deploy; }
location / { return 404; }
```

In den Server-Einstellungen bleibt `127.0.0.1` als vertrauenswürdiger Proxy eingetragen; die API sieht dann die echte Absender-IP und prüft sie gegen die erlaubten Netze (für GitHub-Runner z. B. deren IP-Bereiche oder einen selbst gehosteten Runner). Webhooks prüfen ihr Secret und brauchen keine IP-Freigabe. Nach außen sind nur 80 und 443 nötig (80 für Let's Encrypt). `limit_req` braucht eine `limit_req_zone` im http-Kontext; ohne sie die Option weglassen.

## Sicherheitsmodell

| Maßnahme | Umsetzung |
|---|---|
| Wer darf | nur Administratoren (Panel), pro Website ein API-Token (nur als Hash gespeichert), Webhooks mit HMAC-Secret |
| CSRF | Seiten-Token pro Sitzung im Header jeder Anfrage (die Einmal-Tokens des Cores passen nicht zu vielen Upload-Teilen) |
| Archiv | Namen normalisiert; absolute Pfade, `..`, NUL, Steuerzeichen, Symlinks, Hardlinks, Gerätedateien, doppelte Einträge → abgewiesen. Grenzen für Einträge, Größe entpackt, Kompressionsverhältnis. Beim Entpacken werden die echten Bytes gezählt (falsche Größenangaben → Abbruch), Dateien nur mit `fopen('x')` in ein frisches Verzeichnis |
| Rechte | Entpacken, Sync, Hooks, Import und Export laufen als **Website-Benutzer** (`setpriv --reuid --regid --clear-groups --no-new-privs --inh-caps=-all`, `timeout`, `nice`). root orchestriert nur und fasst Dateien im Bereich des Benutzers nicht an (Rechte werden gesetzt, solange Dateien noch in root-eigenen Verzeichnissen liegen) |
| Symlinks | nie aus Archiven oder Repositories übernommen: nginx ist Mitglied aller `clientN`-Gruppen und würde einen Link auf `.env` einer anderen Website ausliefern |
| Veröffentlichung | `.sql`/`.sql.gz` im Hauptverzeichnis und `.git/` werden nie in den web-Ordner kopiert |
| Datenbank | Import mit temporärem MySQL-Benutzer nur für die Ziel-DB; Passwort neuer Benutzer nur einmal sichtbar |
| URL-Import | nur https, jede Weiterleitung neu geprüft, Ziel-IP festgenagelt (`CURLOPT_RESOLVE`), interne Ziele gesperrt |
| Prozesse | `proc_open()` mit Argument-Array, keine Shell (außer den Hooks, die der Admin selbst einträgt). Vor jedem Befehl werden alle geerbten Dateideskriptoren über 2 geschlossen: Der Runner hält Verbindungen zur ISPConfig-Datenbank (beim Import auch als MySQL-root), die ein Prozess des Website-Benutzers sonst übernehmen könnte. Während der Import als Website-Benutzer läuft, ist keine root-Verbindung offen |
| Kernel | `fs.protected_symlinks=1` und `fs.protected_hardlinks=1` (Standard bei Debian/Ubuntu mit systemd); `install.sh` warnt, wenn nicht gesetzt |
| Quota | Releases gehören dem Website-Benutzer und zählen zur Quota; vor dem Entpacken wird die freie Quota geprüft und als harte Grenze verwendet |

## Installation

Voraussetzungen: ISPConfig **3.3.2 oder neuer**, `rsync`, `util-linux` (`setpriv`), `git`, `openssh-client`, `mariadb-client`, PHP-CLI mit `zip`, `mbstring`, `curl`, `posix`, `mysqli`. Das Skript prüft das.

```bash
git clone https://github.com/syntehh/ispconfig-extensions.git
cd ispconfig-extensions/ispconfig-deploy
./install.sh install      # als root; auf dem Server mit den Websites
```

Danach das Panel neu laden: **Webseiten → Deployment → Websites deployen** und **System → System → Deployment** (Server-Einstellungen).

- Update: `git pull` im Repository, dann `./install.sh update`.
- Deinstallation: `./install.sh uninstall` entfernt Tabellen, Panel-Dateien, Cronjob und Spool; der Inhalt der web-Ordner bleibt unverändert, die Releases unter `/var/lib/ispconfig-deploy/sites` bleiben (mit `--purge` werden sie gelöscht). Nach einer Neuinstallation räumt der Runner Releases ohne Datenbank-Eintrag nach einer Stunde auf.

### Warum ein eigenes `install.sh`?

`ispc extension install` installiert nur Pakete aus repo.ispconfig.com. Das Skript kopiert die Extension nach `/usr/local/ispconfig/extensions/deploy` und ruft dieselben Framework-Funktionen auf (`load_install_sql`, `run_sql_migrations`, `register_master_grants`, `enable_files` über die Installer-Klasse). Es umgeht drei Fehler in ISPConfig 3.3.2p1:

1. **Fehlende DB-Rechte:** Der ISPConfig-DB-Benutzer hat nur `SELECT, INSERT, UPDATE, DELETE`, das Framework führt die Install-SQL aber mit genau diesem Benutzer aus. Das Skript vergibt für die Dauer der Installation `CREATE, ALTER, DROP, INDEX` (MySQL-Root aus `mysql_clientdb.conf` bzw. Socket) und entzieht sie danach wieder, auch bei Abbruch.
2. **`LOGLEVEL_INFO` undefiniert** in der Server-Config → wird vorher definiert.
3. **Master-Grants werden nie sofort angewendet** (`!include(...) || ...`, Operator-Rangfolge) → das Skript vergibt die Rechte aus `master_grants.list` selbst an alle `ispcsrv*`-Benutzer.

Eine IDS-Whitelist ist nicht nötig: Die Seiten sind nur für Administratoren (für die PHPIDS standardmäßig aus ist), schicken ihre Daten als JSON (das PHPIDS nicht prüft), und API/Webhook laufen wie die Remote-API ohne IDS.

## Bedienung

1. **Webseiten → Deployment → Websites deployen**, Website öffnen.
2. Reiter **Deployen**: Quelle wählen (Upload, URL, Inbox, Git), Vorschau prüfen, ggf. „Profil übernehmen“, Modus/Zielordner/Bezeichnung, bei SQL-Dump Datenbank wählen, **Deployen**. Das Log läuft live mit.
3. Reiter **Einstellungen**: Profil, persistente Pfade, Hooks, Standard-Modus, Zielordner, Anzahl Releases.
4. Reiter **Git**: Repository, Branch, Polling, Deploy-Key, Webhook-URL und Secret.
5. Reiter **API**: Token erzeugen/widerrufen, Beispiele mit eingesetzter URL.
6. Reiter **Verlauf**: Releases (Zurückrollen, ZIP, Log) und Jobs.

Document-Root: Bei Anwendungen mit `public/` (Laravel, Symfony, Shopware) bzw. `pub/` (Magento) wird der Inhalt wie gewohnt nach `web/` gelegt; den Document-Root setzt das passende Direktiven-Schnipsel (`##subroot public##`, z. B. aus der Extension *webpresets*).

## Architektur

```
Panel (interface/web/deploy, nur Admin)              Server (root, /usr/local/ispconfig/extensions/deploy/server)
 site.php + js/deploy.js ── ajax.php ──┐
 api.php (Token) ──────────────────────┼─> deploy_upload / deploy_job ──> deploy_runner.php (Cron jede Minute, 55 s Polling)
 webhook.php (HMAC) ───────────────────┘   (Master-DB)                       ├─ deploy_exec: setpriv → Website-Benutzer
 Spool /var/lib/ispconfig-deploy/spool (uploads, inbox, exports)              ├─ deploy_helper.php (scan, extract, tree, dedupe, zip, config)
                                                                              ├─ rsync, git, mysql als Website-Benutzer
 Releases /var/lib/ispconfig-deploy/sites/web<ID>/releases/<name>/tree <─────┘
```

| Datei | Zweck |
|---|---|
| `deploy/lib/deploy_archive.inc.php` | ZIP/tar.gz lesen, prüfen, entpacken (eigener tar-Parser, ZipArchive), Baum prüfen, Deduplizieren |
| `deploy/lib/deploy_detect.inc.php` | Profile, Erkennung, Prüfung von `require.php` |
| `deploy/lib/deploy_common.inc.php` | Einstellungen, Pfadlisten, Netze/CIDR, Tokens |
| `deploy/server/deploy_runner.php`, `server/lib/deploy_runner.inc.php` | Runner: Jobs, Phasen, Hooks, Sync, DB-Import, Git, URL-Import, Export, Polling, Aufräumen, Mail |
| `deploy/server/lib/deploy_exec.inc.php` | Befehle als Website-Benutzer (setpriv, timeout, nice) |
| `deploy/server/deploy_helper.php` | Hilfsprozess als Website-Benutzer (nach `/usr/local/lib/ispconfig-deploy` installiert) |
| `deploy/interface/deploy/*` | Panel: Übersicht, Website-Seite, AJAX, API, Webhook, Download, Server-Einstellungen, Sprachdateien de/en |
| `deploy/interface/menu/*` | Menüeinträge (`menu.d`) in Webseiten und System |
| `deploy/client/ispc-deploy` | CLI für CI-Pipelines |
| `deploy/install/*` | Installer-Klasse, `file.list`, SQL, `master_grants.list` |
| `deploy/tests/` | Unit-Tests der Bibliotheken mit Test-Archiven |

## Getestet (End-to-End gegen ISPConfig 3.3.2p1)

**Bibliotheken:** 102 Unit-Tests mit erzeugten Test-Archiven: GitHub-ZIP mit Ordner-Ebene, macOS-Systemdateien, Zip-Slip (`../`, `..\`), absolute Pfade, Symlink/Hardlink/Gerätedatei in ZIP und tar, doppelte Einträge, Datei-und-Ordner-Konflikt, CP437-Dateinamen ohne UTF-8-Flag (Umlaute), Zip-Bombe (Verhältnis, Größe, Quota-Grenze), ZIP mit gefälschter Größenangabe, abgeschnittenes tar.gz, pax- und GNU-Langnamen, Deduplizieren, Erkennung aller zehn Profile und Warnungen, `composer.json`-PHP-Constraints, CIDR (IPv4, IPv6, IPv4-mapped), X-Forwarded-For nur von vertrauenswürdigen Proxys.

**Panel im Browser (Playwright, ohne JS-Fehler):**
- Laravel-artiges Projekt als GitHub-ZIP hochgeladen: Vorschau erkennt Laravel und die Ordner-Ebene, „Profil übernehmen“, Deploy mit allen vier Hook-Phasen als `web1`. Zweite Version: gelöschte Datei verschwindet, neue kommt dazu, persistente `storage/`-Inhalte und der `public/storage`-Symlink bleiben, Migrations-Log zeigt zwei Läufe, gleiche Dateien werden verlinkt. Rollback auf v1 (ohne Migrationen), Release als ZIP heruntergeladen.
- WordPress per URL (`wordpress.org/latest.zip`) nach `web/blog`, danach ein Archiv WordPress + SQL-Dump aus der Inbox an die Wurzel: neue Datenbank über das Datalog angelegt, Passwort einmal angezeigt und danach aus den Job-Daten entfernt, Dump mit `USE`, `CREATE DATABASE` und `DEFINER`-View importiert (Umlaute korrekt, keine fremde DB angelegt, temporärer Benutzer gelöscht), `wp-config.php` geschrieben (0600), WordPress verbindet sich und zeigt die Installation, SQL-Datei nicht im web-Ordner, Inbox-Datei gelöscht.
- Git: `file://` abgewiesen, öffentliches Repository per https deployt (`.git` nicht im web-Ordner, Commit gespeichert), Deploy-Key erzeugt (privat root/0600), Polling deployt einen neuen Commit, Webhook: falsche Signatur 403, `ping`, anderer Branch ignoriert, GitHub-Push und GitLab-Token lösen Jobs aus.
- Upload in 1-MB-Teilen abgebrochen und mit derselben Datei fortgesetzt (gleiche Upload-ID, SHA-256 stimmt).
- Wartender Job abgebrochen, Übersicht, Server-Einstellungen (Speichern, Prüfung ungültiger Netze), Oberfläche auf Englisch.

**API, Runner, Sicherheit (CLI):**
- `ispc-deploy` mit Verzeichnis und ZIP, Long-Polling des Logs; ungültiges Token 401; erlaubte Netze 403; X-Forwarded-For wird nur vom eingetragenen Proxy ausgewertet.
- Website als Reverse Proxy vor der API (wie unter „Von außen erreichbar machen“): echte Absender-IP wird geprüft, gefälschtes X-Forwarded-For von außen wirkungslos, Skript-Download über den Proxy.
- Bösartige Archive über die API (Symlink, Zip-Slip, Hardlink, Zip-Bombe): Job fehlgeschlagen mit Grund, nichts geschrieben, keine Reste im Release-Verzeichnis.
- Hooks als `web1`: Schreiben nach `/root`, Lesen von `/etc/shadow` und der ISPConfig-Konfiguration scheitern.
- Hook schlägt nach dem Sync fehl: Job fehlgeschlagen, „abschließend“ läuft, Hinweis auf Rollback, E-Mail an die Admin-Adresse. Hook mit Kindprozessen überschreitet das Zeitlimit: Prozessgruppe beendet.
- Modus Zusammenführen (nichts gelöscht), Rollback eines solchen Releases abgewiesen.
- Token einer Website kann Jobs, Releases und Uploads einer anderen Website weder lesen noch verwenden.
- Quota-Vorabprüfung (mit nachgebildeter `quota`-Ausgabe, der Test-Kernel hat keine Quota-Unterstützung), Platte voll beim Entpacken (kleines Loop-Dateisystem): sauberer Abbruch, Release entfernt.
- Website in ISPConfig gelöscht: Releases, Jobs und Einstellungen werden aufgeräumt; nach Deinstallation und Neuinstallation werden verwaiste Releases entfernt.
- Installation, Update, Deinstallation (web-Ordner unverändert), Neuinstallation; DDL-Rechte des ISPConfig-DB-Benutzers sind danach wieder entzogen. Nach einem Update beendet sich ein laufender Runner und startet mit dem neuen Code.

**Unabhängige Sicherheitsprüfung** des Codes (root-Pfade, Entpacken, Auth, SSRF): Ein kritischer Fund wurde vor der ersten Auslieferung behoben. Prozesse des Website-Benutzers erbten die offenen Datenbank-Verbindungen des Runners; jetzt werden alle Deskriptoren über 2 vor jedem Befehl geschlossen (geprüft: ein Hook sieht nur stdin/stdout/stderr). Außerdem: Konfigurationsdateien mit Zugangsdaten 0600 statt 0640, `..` in Branch-Namen abgewiesen, Warnung bei fehlendem `fs.protected_symlinks`. Danach lief die komplette Testreihe erneut ohne Fehler.

Nicht getestet: echtes Multiserver-Setup, echte Dateisystem-Quota, Git über SSH mit Deploy-Key gegen GitHub/GitLab (Schlüsselerzeugung und Clone per https getestet), Apache.

### ISPConfig 3.3.3 (1.0.1)

Gegen **ISPConfig 3.3.3p2** (nginx 1.24, PHP 8.3, MariaDB 10.11) geprüft: `install.sh install`, Panel-Seiten ohne PHP-Meldung, API-Token im Panel erzeugt, `ispc-deploy` aus dem Panel geladen und ein ZIP deployt (Release angelegt, Website liefert den neuen Stand), Archiv aus der Server-Inbox mit SQL-Dump in eine **neu angelegte** Datenbank (Datenbank und Benutzer über das Datalog, Import, Umlaute korrekt, SQL-Datei nicht im web-Ordner, temporärer MySQL-Benutzer wieder gelöscht). Code-Änderung in 1.0.1: `curl_close()` wird nur noch vor PHP 8 aufgerufen (seit PHP 8.5 deprecated). Nicht erneut geprüft: Git, Webhooks, Hooks, Rollback, URL-Import, Deinstallation.

## Bekannte Grenzen

- Nur Websites vom Typ `vhost` (keine Vhost-Subdomains/-Aliasdomains als eigenes Ziel; dafür den Zielordner nutzen).
- Ein Server: Upload und Runner laufen auf demselben Server (Multiserver: Tabellen und Grants sind vorbereitet, der Dateitransport vom Panel zum Webserver fehlt).
- Datenbank-Import nur in System-MySQL/MariaDB (nicht in Container-Datenbanken der Extension *dbversions*, nicht PostgreSQL).
- Ersetzen ist nicht atomar: Während `rsync` läuft (meist Sekunden), ist der Stand gemischt; dafür gibt es die Wartungsmodus-Hooks.
- Ein Rollback setzt keine Datenbank-Migrationen zurück.
- Releases im Modus „Zusammenführen“ enthalten nur die geänderten Dateien und können nicht zurückgespielt werden.
- Symlinks in Archiven und Repositories werden abgewiesen (Absicht, siehe Sicherheitsmodell).
