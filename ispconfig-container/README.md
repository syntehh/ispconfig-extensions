# ISPConfig-Extension „container“: Docker-Container pro Website

> Teil der Sammlung [ispconfig-extensions](../README.md) · Version **1.2.1** · [Änderungen](../CHANGELOG.md)

**Kurz gesagt:** Kunden starten im Panel eigene Docker-Container für ihre Website: einzelne Container (z. B. Redis oder eine Node-App) oder mehrere zusammen aus einer Docker-Compose-Datei. Jeder Container läuft abgesichert als Benutzer der Website, Ports gibt es nur auf 127.0.0.1, und die Domain lässt sich mit einem Klick auf den Container leiten.

| | |
|---|---|
| **Braucht** | ISPConfig 3.3.2 oder neuer, Docker CE (für Deployments mit Compose-Plugin); Website-Weiterleitung nur mit nginx |
| **Installieren auf** | jedem Server, Master zuerst |
| **Im Panel** | Modul *Container* für Kunden (ab Limit > 0), Reseller und Admin |
| **Getestet mit** | ISPConfig 3.3.2p1 und 3.3.3p2 auf Ubuntu 24.04 (nginx 1.24, PHP 8.3, MariaDB 10.11, Docker 29), Einzelserver. Was genau geprüft ist, steht unter „Getestet“ |

Docker-Container pro Website, verwaltet im ISPConfig-Panel: einzelne Container (**Container Websites**) und Multi-Container-Anwendungen per Docker Compose (**Custom Deployments**). Gebaut als ISPConfig-3.3-Extension (Extension-Framework, Limit-Registry, Datalog, Remote-Actions).

## Funktionen

- **Container pro Website** anlegen, bearbeiten, löschen (Image, Befehl, Entrypoint, Ports, Umgebungsvariablen, Volumes, RAM-/CPU-Limit, Neustart-Richtlinie)
- **Aktionen** aus dem Panel: Starten, Stoppen, Neustart, *Image aktualisieren* (pull + neu erstellen, wenn sich das Image geändert hat), *Neu erstellen*
- **Status & Statistik** minütlich: Zustand, Health, CPU, RAM (mit Limit), Netzwerk, Disk-I/O, Prozesse, letzter Fehler
- **Logs** im Panel mit Auto-Refresh
- **Website auf Container leiten** (nginx): ein Klick schreibt einen markierten Block mit `location ^~ /` und `proxy_pass` auf den Container-Port in die nginx-Direktiven der Website; Let's-Encrypt-Prüfungen bleiben lokal, die Website behält ihr eigenes Access- und Error-Log (bis 1.1.2: Weiterleitungstyp „proxy“ ohne eigenes Log, siehe „Website-Weiterleitung“). Für Apache wird ein `ProxyPass`-Snippet angezeigt.
- **Weiterleitung folgt dem Container** (ab 1.2.0): Wird der Container gelöscht oder verliert er den Host-Port, nimmt das Panel die Weiterleitung der Website zurück. Ein Host-Port, auf den noch eine Website des Servers weiterleitet (Weiterleitungstyp „proxy“, `proxy_pass` in den nginx-Direktiven, Ziele der Extension [proxyhosts](../ispconfig-proxyhosts/README.md)), wird an keinen neuen Container vergeben.
- **Multi-Container-Setups**: alle Container einer Website hängen in einem eigenen Docker-Netz (`ispc-web<ID>`) und erreichen sich über ihren Namen (z. B. `redis`). Netze verschiedener Websites sind voneinander isoliert.
- **Private Registries** (ghcr.io, GitLab, eigene): Login nur für den Pull über eine temporäre Docker-Config, auf dem Server bleibt kein Login liegen
- **Limits** pro Kunde/Reseller/Kundenvorlage über die Core-Limit-Registry: Anzahl Container, max. RAM und CPU pro Container; Auslastung im Dashboard
- **Modul-Freischaltung automatisch**: Kunden mit `Max. Anzahl an Containern ≠ 0` sehen das Modul „Container“, bei 0 verschwindet es
- **Server-Einstellungen** (Admin): Docker-Binary, Bind-Adresse, Port-Bereich (Standard 20000–29999; Ports, die appinstaller und dbversions auf dem Server vergeben haben, werden übersprungen, ab 1.2.0), Prozesslimit, Loggröße, Image-Benutzer erlauben, `host.docker.internal`
- **Selbstheilung**: fehlende aktive Container werden neu erstellt (außer der Kunde hat sie gestoppt), verwaiste ISPConfig-Container werden entfernt
- **Website löschen/deaktivieren**: Container werden mit entfernt bzw. gestoppt und mit der Website wieder gestartet

## Custom Deployments (Docker Compose)

Linke Navigation **Container → Custom Deployments → Deployment hinzufügen**. Die Seite eines Deployments hat die Reiter **Pod** (Einstellungen), **Container**, **Statistik**, **Backup**, **Log**, **Docker-Compose**.

**Pod:** Server, Kunde (Admin/Reseller, filtert die Domains), Domain (mit **+** zum Anlegen einer Website), Docker-Compose-Textfeld mit den Variablen `${PROXY_PORT}`, `${PORT}` … `${PORT5}`, `${DOMAIN}` (Klick fügt sie ein), Container SSL, automatische Updates (keine/täglich/wöchentlich, nachts 2–6 Uhr), Standard-Ressourcen pro Container, „Als Website-Benutzer ausführen“, Aktiv, private Registry (Server/Benutzer/Passwort).

- **Ports:** Das Panel vergibt für jede verwendete Variable einen Host-Port aus dem Server-Bereich und zeigt die Zuordnung an. Feste Host-Ports (`5672:5672`), öffentliche IPs (außer Bind-Adresse des Servers) und Ports ohne Host-Angabe werden abgewiesen; die Fehlermeldung nennt die passende Schreibweise (`"127.0.0.1:${PORT}:5672"`).
- **configs:** Top-Level-`configs` mit `content:` (Inhalt direkt in der Compose-Datei) werden unterstützt. Der Server schreibt den Inhalt in eine root-eigene Datei unter `/var/lib/ispconfig-container/deployments/<ID>/configs/` und bindet sie **read-only** am Ziel ein (Kurzform `- name` → `/name`, Langform `source`/`target`; `uid`/`gid`/`mode` werden ignoriert, die Datei ist 0644). Ändert sich der Inhalt, wird der Container neu erstellt. `file:`/`environment:`/`external:` sind gesperrt – Dateien stattdessen als Volume (`./datei.conf:/ziel:ro`) einbinden.
- **container_name** wird ignoriert (feste Namen kollidieren zwischen Kunden); die Container heißen `ispc-deploy<ID>-<service>-1` und sind im Website-Netz unter dem Service-Namen erreichbar.
- **Domain-Weiterleitung:** Wird `${PROXY_PORT}` verwendet, leitet das Panel die Domain (nginx) automatisch auf `http(s)://127.0.0.1:${PROXY_PORT}/` (Block in den nginx-Direktiven, siehe „Website-Weiterleitung“) – nur, wenn die Website keine andere Weiterleitung hat. Deaktivieren/Löschen nimmt die Weiterleitung zurück. Bei Apache wird ein Snippet angezeigt.
- **Daten:** Relative Pfade (`./html`) liegen unter `<docroot>/private/deployments/<ID>/`, benannte und anonyme Volumes unter `…/volumes/`. Dateien, die eingebunden werden (`./nginx.conf:/etc/nginx/nginx.conf:ro`), müssen vorher per SFTP hochgeladen werden, sonst meldet der Server die fehlenden Pfade.
- **Netzwerk:** Jedes Deployment hat sein eigenes Compose-Netz; zusätzlich hängen alle Services im Website-Netz `ispc-web<ID>` und erreichen dort auch die Einzelcontainer der Website über deren Namen.
- **Status:** Zustand je Service, Health, Ports, CPU/RAM/Netz/Disk, Verlauf der letzten zwei Stunden (minütlich), Logs aller Services mit Auto-Refresh, die effektiv ausgeführte Compose-Datei.
- **Aktionen:** Starten, Stoppen, Neustart (gesamt oder pro Service), Images aktualisieren (`pull` + `up`), Neu erstellen.
- **Backup:** Sofort-Backup als tar.gz nach `<docroot>/private/deployment-backups/<ID>/` (Container werden dafür kurz gestoppt, die letzten 5 bleiben), Wiederherstellen, Löschen. Die Wiederherstellung entpackt **als Website-Benutzer** in ein neues Verzeichnis und tauscht erst nach Erfolg – ein manipuliertes Archiv (Symlinks, `../`, absolute Pfade) kann nichts außerhalb anrichten, die alten Daten bleiben dann erhalten.
- **Limits:** „Max. Anzahl an Docker-Compose-Deployments“ (Kunde/Reseller/Vorlage, Standard 0); RAM/CPU-Limits pro Container gelten für jeden Service. Das Modul erscheint beim Kunden automatisch, sobald Container- oder Deployment-Limit ≠ 0.

### Was in der Compose-Datei erlaubt ist

| Erlaubt | Nicht erlaubt (Fehlermeldung beim Speichern) |
|---|---|
| `image`, `command`, `entrypoint`, `environment`, `ports` (mit Variablen), `expose`, `volumes` (relativ/benannt/anonym/tmpfs), `networks` (bridge, `internal`), `depends_on`, `links`, `volumes_from` (eigene Services), `healthcheck`, `restart`, `working_dir`, `hostname`, `labels`, `extra_hosts`, `configs` (nur `content:`), `container_name` (wird ignoriert), `dns`, `tmpfs`, `read_only`, `init`, `tty`, `stdin_open`, `shm_size`, `profiles`, `platform`, `pull_policy`, `mem_limit`, `cpus`, `deploy.resources.limits`, YAML-Anker/`x-`-Felder | `build`, `privileged`, `cap_add`, `devices`, `network_mode`, `pid`, `ipc`, `security_opt`, `sysctls`, `userns_mode`, `ulimits`, `group_add`, `runtime`, `env_file`, `extends`, `include`, `secrets`, `configs` mit `file:`/`environment:`, `post_start`/`pre_stop`, `use_api_socket`, absolute Host-Pfade (nur Admin), `~`/`..`, externe Netze/Volumes, Volume-Treiber-Optionen, mehrere Replicas, `user` (bei „Als Website-Benutzer ausführen“), `host-gateway` (nur mit Server-Freigabe) |

Variablen werden vom Panel/Server selbst ersetzt (nur die sechs ISPConfig-Variablen, `$$` = `$`, Compose-Syntax `${VAR:-default}` funktioniert); danach wird jedes `$` maskiert. Dadurch kann keine Variable eine Prüfung umgehen, und `docker compose` liest weder Host-Umgebung noch `.env`-Dateien des Kunden (eigenes, root-eigenes Projektverzeichnis `/var/lib/ispconfig-container/deployments/<ID>`, leere Env-Datei, saubere Prozessumgebung). Der Server erzwingt pro Service dieselbe Härtung wie bei Einzelcontainern.

YAML wird mit dem mitgelieferten `symfony/yaml` 7.4 (MIT) geparst – ohne PHP-Objekte/Tags, mit Grenze gegen „Billion Laughs“ über Anker.

## Website-Weiterleitung (ab 1.2.0)

Bis 1.1.2 bekam die Website den Weiterleitungstyp „proxy“. Damit lässt das nginx-Template von ISPConfig (3.3.2p1 und 3.3.3p2) den ganzen Block mit `access_log`, `error_log` und den nginx-Direktiven der Website weg: Eine weitergeleitete Website hatte kein eigenes Log, also keine Statistik, keine Traffic-Zählung und keine Grundlage für Fail2ban.

Seit 1.2.0 steht die Weiterleitung als markierter Block in den **nginx-Direktiven** der Website (Website → Optionen):

```nginx
# container:proxy begin c12 http://127.0.0.1:20001 snippet=0
location = /favicon.ico { ##delete##
}
…
location ^~ / {
    proxy_pass http://127.0.0.1:20001;
    proxy_http_version 1.1;
    …
}
# container:proxy end
```

- `c12` bzw. `d3` nennt den Container bzw. das Deployment, dem die Weiterleitung gehört. `##delete##` entfernt die Template-Locations, die sonst statt des Containers antworten würden (`/favicon.ico`, `/robots.txt`, `/stats/`, `/awstats-icon`).
- Andere nginx-Direktiven der Website bleiben stehen. Enthalten sie selbst eine `location /`, lehnt das Panel die Weiterleitung mit einem Hinweis ab (nginx würde den vhost sonst verwerfen).
- Ein gewähltes **Direktiven-Schnipsel** würde die nginx-Direktiven außer Kraft setzen. Es wird für die Dauer der Weiterleitung abgewählt (`snippet=<ID>` merkt es sich) und beim Aufheben wieder gesetzt.
- Der Block enthält keine Direktive, die ISPConfig 3.3.3 in Website-Direktiven sperrt. Der Admin kann die Direktiven der Website weiter im Panel bearbeiten; der Block sollte dabei unverändert bleiben.
- **Bestehende Websites** stellt `./install.sh update` auf dem Master um („Website forwarding: N website(s) switched …“): Weiterleitungstyp „proxy“ raus, Block rein, die Webserver schreiben den vhost neu. „Weiterleitung aufheben“, Löschen und Port-Änderungen verstehen weiterhin auch die alte Form.

## Sicherheitsmodell (Standard)

| Maßnahme | Umsetzung |
|---|---|
| Benutzer | Container läuft mit UID/GID des Website-Benutzers (`--user webN:clientN`) |
| Capabilities | `--cap-drop ALL`, `--security-opt no-new-privileges` |
| Ressourcen | `--memory` = `--memory-swap` (kein Swap), `--cpus`, `--pids-limit` |
| Netzwerk | Ports nur auf `127.0.0.1` (konfigurierbar), Host-Ports aus festem Bereich, eigenes Netz pro Website |
| Dateien | Bind-Mounts nur unter `<docroot>/private/containers/<name>/`, keine `..`, Symlinks im Pfad werden abgewiesen, `realpath`-Prüfung; Daten zählen zur Quota und sind im Website-Backup |
| Geheimnisse | Umgebungsvariablen per temporärer `--env-file` (0600), nicht in der Prozessliste |
| Logs | `json-file` mit Rotation (Größe einstellbar, 3 Dateien) |
| Docker-Aufrufe | `proc_open()` mit Argument-Array, keine Shell |

Admin-Optionen (absolute Host-Pfade, Image-Benutzer ohne Server-Freigabe) setzen am Datensatz `admin_locked`; solche Container können Kunden starten/stoppen, aber nicht bearbeiten oder löschen. Der Server wertet diese Optionen nur bei `admin_locked = y` aus.

**Grenze:** Docker läuft als root-Daemon. Die Härtung oben verhindert die üblichen Ausbrüche, ersetzt aber keine VM-Isolation. Für fremde, nicht vertrauenswürdige Kunden auf demselben Host zusätzlich `userns-remap` im Docker-Daemon erwägen (dann die Volume-Rechte prüfen).

## Installation

Voraussetzungen: ISPConfig **3.3.2 oder neuer**, Docker CE auf den Webservern, die Container ausführen sollen.

```bash
git clone https://github.com/syntehh/ispconfig-extensions.git
cd ispconfig-extensions/ispconfig-container
./install.sh install      # als root; auf JEDEM Server, Master zuerst
```

Danach:

1. Aus ISPConfig ab- und wieder anmelden (Modulliste und Plugin-Cache).
2. **Container → Einstellungen → Server-Einstellungen**: Server mit Docker freischalten. Bei einer Neuinstallation (ab 1.1.1) passiert das automatisch für den Master, wenn Docker dort läuft; Slaves und bestehende Installationen hier freischalten. **Ohne diese Freigabe bleibt das Website-Dropdown leer** – das Formular zeigt dann einen Hinweis.
3. **Kunden → Bearbeiten → Limits → Container**: Anzahl > 0 setzen (Standard 0) – damit erscheint das Modul beim Kunden.

Update: `git pull` im Repository, dann `./install.sh update` (auf jedem Server). Von 1.0.0 auf 1.1.0 legt die Schema-Migration `upd_0001` die Deployment-Tabellen und das neue Limit an.
Deinstallation: `./install.sh uninstall` – entfernt Container, Docker-Netze, Tabellen und Dateien; die Daten unter `private/containers/` in den Websites bleiben erhalten, die Limit-Spalten in `client` ebenfalls.

### Warum ein eigenes `install.sh`?

`ispc extension install` installiert nur Pakete aus repo.ispconfig.com. Das Skript kopiert die Extension nach `/usr/local/ispconfig/extensions/container` und ruft dieselben Framework-Funktionen auf (`install_extension`, `run_sql_migrations`, `register_master_grants`, `enable_files`). Dabei umgeht es drei Fehler in ISPConfig 3.3.2p1, die bei jeder Extension mit SQL-Dateien auftreten:

1. **Fehlende DB-Rechte:** Der ISPConfig-DB-Benutzer hat nur `SELECT, INSERT, UPDATE, DELETE`, das Framework führt die Install-SQL aber mit genau diesem Benutzer aus (`CREATE command denied`). Das Skript vergibt für die Dauer der Installation `CREATE, ALTER, DROP, INDEX` (mit den MySQL-Root-Daten aus `mysql_clientdb.conf` bzw. dem Root-Socket) und entzieht sie danach wieder.
2. **`LOGLEVEL_INFO` undefiniert:** `extension_installer` loggt mit einer Konstante, die die Server-Config nicht definiert → Fatal Error unter PHP 8. Das Skript definiert sie vorher.
3. **Master-Grants werden nie sofort angewendet:** `!include(...) || ...` scheitert an der Operator-Rangfolge. Das Skript vergibt die Rechte aus `master_grants.list` selbst an alle `ispcsrv*`-Benutzer (Multiserver).

Zusätzlich trägt die Extension ihre Formularfelder (Compose-Datei, Befehl, Umgebung, Volumes) in `/usr/local/ispconfig/security/ids.whitelist.custom` ein (markierter Block), weil ISPConfigs Intrusion-Detection (PHPIDS) Shell-Text sonst als Angriff blockt. Existiert die Datei nicht, wird sie als Kopie der Standard-`ids.whitelist` angelegt (die `.custom`-Datei ersetzt die Standardliste). Bei der Deinstallation wird der Block wieder entfernt. Hinweis: Nach einem ISPConfig-Update, das die Standard-Whitelist ändert, `./install.sh update` erneut ausführen, damit die Kopie aktuell bleibt.

## Bedienung

- **Container anlegen:** Container → Neuen Container anlegen. Ports nur als Container-Port eintragen (`6379`), der Host-Port wird vergeben und unter „Erreichbar unter“ angezeigt (z. B. `127.0.0.1:20000`). PHP-Anwendungen der Website verbinden sich dorthin.
- **Volumes:** `data:/data` legt `/private/containers/<name>/data` in der Website an.
- **Website auf den Container leiten:** „Website-Port“ auf den HTTP-Port des Containers setzen (z. B. `8080`), speichern, dann „Weiterleitung einrichten“.
- **Images, die als root starten müssen** (manche Datenbanken): entweder Admin legt den Container an und entfernt „Als Website-Benutzer ausführen“, oder in den Server-Einstellungen „Kunden dürfen den Image-Benutzer verwenden“ aktivieren.

Beispiele (Redis und nginx im Test verifiziert, OpenSearch/RabbitMQ sind Richtwerte):

| Dienst | Image | Ports | Volumes | Hinweis |
|---|---|---|---|---|
| Redis | `redis:7-alpine` | `6379` | `data:/data` | Befehl `redis-server --appendonly yes` |
| OpenSearch | `opensearchproject/opensearch:2` | `9200` | `data:/usr/share/opensearch/data` | Env `discovery.type=single-node`, `DISABLE_SECURITY_PLUGIN=true`, `OPENSEARCH_JAVA_OPTS=-Xms512m -Xmx512m`; RAM ≥ 1024 MB; Host braucht `vm.max_map_count=262144` |
| RabbitMQ | `rabbitmq:3-management-alpine` | `5672`, `15672` | `data:/var/lib/rabbitmq` | |
| Statische Seite / Node-App | `nginxinc/nginx-unprivileged:alpine` | `8080` | `html:/usr/share/nginx/html:ro` | Website-Port 8080 → Weiterleitung |

## Architektur

```
Panel (interface/web/container)                Server (alle Webserver)
 container_edit.php ──tform──> container_instance ──sys_datalog──> extension_module
                                (node-Tabelle)                       └─ container_plugin: apply/remove
 container_action.php ──────> sys_remoteaction ───────────────────> container_plugin::action()
 Status/Logs <────────────── container_status <──── dbmaster ─────── cron 500-container_monitor (minütlich)
 Server-Einst./Registries ─> container_server / container_registry (master-Tabellen, per dbmaster gelesen)

 container_deployment_edit.php ─> container_deployment ─sys_datalog─> container_plugin → container_deploy
                                                                        └─ docker compose -p ispc-deploy<ID> up -d
 container_deployment_action.php ─> sys_remoteaction (container_deploy) ─> container_plugin::deploy_action()
 Reiter Container/Statistik/Backup/Log <─ container_deployment_status <─ cron 500-container_monitor
```

| Datei | Zweck |
|---|---|
| `container/install/*` | Installer-Klasse, `file.list`, SQL (node/master), `master_grants.list` |
| `container/tables.php` | Tabellen für Datalog-Events (`container_instance`, `container_deployment`) |
| `container/install/incremental/upd_0001_*.sql` | Migration 1.0.0 → 1.1.0 |
| `container/lib/container_compose.inc.php` | Compose-Parser, Variablen, Whitelist, Härtung (Panel + Server) |
| `container/lib/container_yaml/` | gebündeltes `symfony/yaml` 7.4 (MIT) mit eigenem Mini-Autoloader |
| `container/server/container_deploy.inc.php` | Compose-Treiber (up/down/pull, Status, Logs, Backup/Restore) |
| `container/interface/module/js/deployment.js` | Status-Reiter der Deployments (Polling, Diagramme, Aktionen) |
| `container/lib/container_spec.inc.php` | Parser/Validierung, identisch im Panel und auf dem Server |
| `container/server/container_docker.inc.php` | Docker-Treiber (Spec-Hash, Lock, Pull, Volumes, Status) |
| `container/server/container_plugin.inc.php` | Datalog-Events, Website-Events, Remote-Actions |
| `container/server/cron/500-container_monitor.inc.php` | Status, Statistik, Logs, Selbstheilung, Waisen |
| `container/interface/module/*` | Panel-Modul (Formulare, Listen, Templates, Sprachdateien de/en, Interface-Plugin) |
| `container/interface/limits/container.php` | Limits für die Core-Limit-Registry |

Änderungen werden idempotent angewendet: Jeder Container trägt das Label `ispconfig.spec` (Hash der Run-Parameter). Ein Speichern ohne Änderung lässt den Container laufen, jede Änderung erstellt ihn neu – Volumes bleiben erhalten. `server.php` und `cron.php` serialisieren Docker-Änderungen über einen Datei-Lock.

## Getestet (End-to-End gegen ISPConfig 3.3.2p1)

**1.2.1 (Prüfmuster):** Gegen **ISPConfig 3.3.3p2** geprüft: Update von 1.2.0 mit `install.sh update`; als Kunde über das Panel einen Container und ein Deployment angelegt (laufen als Website-Benutzer, Port nur auf 127.0.0.1) und wieder entfernt; ein Deployment mit Zeilenumbruch am Ende des Service-Namens oder des Images wird abgelehnt; ein vorher angelegter Container und seine Weiterleitung blieben unverändert. Im Formular für einzelne Container kürzt das Panel Name und Image vor der Prüfung, dort kam der Zeilenumbruch auch vor 1.2.1 nicht an.

**1.2.0 (Weiterleitung, ISPConfig 3.3.3):** Gegen **ISPConfig 3.3.3p2** (nginx 1.24, PHP 8.3, MariaDB 10.11, Docker 29) als Kunde über das Panel: `install.sh install` und `update`; automatische Modul-Freischaltung beim Speichern der Kundenlimits; Container anlegen (Redis, nginx-unprivileged), Härtung per `docker inspect` (UID/GID der Website, `cap_drop ALL`, `no-new-privileges`, Speicher = Swap, eigenes Netz); „Weiterleitung einrichten“ (Website antwortet aus dem Container, ACME-Pfad bleibt lokal); Deployment mit zwei Services und `${PROXY_PORT}` (Domain automatisch umgestellt); Löschen von Deployment und Containern. Neu in 1.2.0 geprüft: Vorher blieb nach dem Löschen eines Containers die Weiterleitung der Website auf dessen Host-Port stehen, und der nächste Container, auch der eines anderen Kunden, bekam genau diesen Port und war damit unter der fremden Domain erreichbar. Jetzt wird die Weiterleitung beim Löschen zurückgenommen (Datalog-Eintrag geprüft), und ein neuer Container überspringt einen Port, auf den noch eine Website zeigt (20001 übersprungen, 20002 vergeben). Ebenfalls neu in 1.2.0 und gegen 3.3.3p2 geprüft (Website-Weiterleitung als nginx-Direktiven): Zwei Altfälle mit dem vorigen Stand angelegt (Einzelcontainer mit „Weiterleitung einrichten“, Deployment mit `${PROXY_PORT}`), dann `install.sh update`: beide Websites umgestellt, Seite kommt weiter aus dem Container, der vhost hat wieder `access_log`, die Anfragen stehen im Log der Website, `/favicon.ico` geht an den Container, ACME-Pfad bleibt lokal. Weiterleitung aufheben und neu einrichten; Website mit eigener `location /` wird mit Hinweis abgelehnt; Website mit Direktiven-Schnipsel: Schnipsel abgewählt und beim Aufheben wiederhergestellt, übrige Direktiven bleiben; Statusanzeige bei Container und Deployment; Löschen von Container und Deployment entfernt den Block. Nicht erneut geprüft: private Registry, Backup/Restore, Limits, Deinstallation, Container SSL (`https://`-Ziel).

**1.1.2 (configs/container_name):** 62 Compose-Unit-Tests (neu: `configs` mit `content`, Kurz-/Langform, Interpolation im Inhalt, gesperrt `file:`/`environment:`/`external:`/unbekannte Config/`..`-Ziel/ungültiger Name, `secrets` weiterhin gesperrt, Port-Hinweis). RabbitMQ (`rabbitmq:latest`, Management-Plugin per `configs`) als Kunde über das Panel deployt: läuft als Website-Benutzer mit `cap_drop ALL`, Config read-only (Schreibversuch scheitert), Management-UI über die Domain (`${PROXY_PORT}`), AMQP auf `${PORT}`; Inhaltsänderung → neue Datei, Container neu erstellt, alte Datei entfernt; Löschen entfernt Container, Arbeitsverzeichnis samt Configs und Weiterleitung, Daten bleiben.

**1.1.0 (Deployments):** Upgrade 1.0.0 → 1.1.0 mit Migration und frische Installation (Schema-Version 1); Compose-Parser mit 47 Unit-Tests (u. a. privileged, cap_add, network_mode host, absolute Pfade, docker.sock, `../`, `~`, env_file, build, secrets/include, Volume-Treiber, externe Netze, devices, pid, container_name, host-gateway, Variablen-Schmuggel per `${X:-/etc}`, unbekannte Variablen, PHP-Tags, YAML-Bombe, Replicas, post_start, use_api_socket); erzeugte Datei von `docker compose config` akzeptiert; Deployment mit 3–4 Services als Kunde über das Panel angelegt und bearbeitet (Port-Vergabe neben Einzelcontainern, YAML-Anker, `$$`-Maskierung, `${DOMAIN}`); Härtung je Service per `docker inspect`; Domain-Weiterleitung automatisch gesetzt/entfernt; Services ↔ Einzelcontainer über das Website-Netz; Stop/Start/Service-Neustart/Pull/Logs; Backup, Restore, manipuliertes Archiv (nichts entkommt, Daten bleiben), Backup löschen; Monitor: Statistik/Verlauf, Selbstheilung nach `docker rm`, verwaiste Projekte entfernt; Deaktivieren/Reaktivieren; Löschen (Container, Netze, Arbeitsverzeichnis, Statuszeile, Weiterleitung); Admin-Deployment mit absolutem Pfad → für Kunden gesperrt; Website löschen räumt Deployments ab; Kunden-/Server-Filter; Fehlermeldungen auf Deutsch; Status-Reiter im Browser ohne JS-Fehler.

**1.0.0 (Einzelcontainer):**

Installation/Update/Deinstallation/Neuinstallation; Admin- und Kunden-Login; Server freischalten; Container anlegen (Redis, nginx, Alpine, Image aus privater Registry mit Login); Härtung per `docker inspect` geprüft; Daten bleiben bei Neu erstellen/Selbstheilung erhalten; Stop bleibt nach Monitor-Lauf gestoppt; Start/Neustart/Pull/Logs; Speichern ohne Änderung = kein Neustart, RAM-Änderung = neu erstellt; Validierung (Image, Befehl, Env, Volumes, Ports, RAM/CPU-Limits, Anzahl-Limit, Image-Benutzer, absolute Pfade, fremde Host-Ports); `admin_locked` gegen Kunden-Bearbeitung/-Löschung; Weiterleitung der Website auf den Container inkl. ACME-Ausnahme; Container-zu-Container per Name; Website deaktivieren/aktivieren; Website löschen entfernt Container und Netz; Limit-Panel und Dashboard-Balken; automatische Modul-Freischaltung; Master-Grants für Slave-Benutzer.

Nicht getestet: echtes Multiserver-Setup (nur Grants simuliert), Apache-Webserver, Podman.

## Unit-Tests (ab 1.2.1)

`php container/tests/run_tests.php` (ohne ISPConfig und ohne Docker, 303 Prüfungen):

- **Eingaben einzelner Container** (`container_spec`): Namen, Images, Registry-Hosts, Ports, Umgebungsvariablen, Volumes, Befehl. Absolute Host-Pfade nur für den Administrator, kein `..`, Wunsch-Ports nur im Bereich des Servers.
- **Compose-Dateien** (`container_compose`): Eine gültige Datei bekommt Website-Benutzer, `cap_drop ALL`, `no-new-privileges`, Speicher-, Prozess- und Log-Limit; Ports nur auf der Adresse des Servers und nur auf Ports, die das Panel vergeben hat; alle Volumes im Datenordner des Deployments. 30 gesperrte Optionen (`privileged`, `cap_add`, `devices`, `pid`, `network_mode`, `security_opt` usw.) und 41 weitere Fälle werden abgelehnt, darunter `build`, feste Host-Ports, `/var/run/docker.sock`, Variablen aus der Umgebung des Servers, Configs aus Host-Dateien und Anker, die sich zu einer riesigen Datei vervielfachen. Optionen, die der Builder nicht kennt, lehnt er grundsätzlich ab.
- **`docker run` einzelner Container:** dieselben Schranken, kein Start mit einer System-UID, Image-Benutzer nur für den Administrator oder wenn der Server es erlaubt.
- **Weiterleitungs-Block:** setzen, wiederfinden und entfernen, auch zwischen eigenen Direktiven und mit Windows-Zeilenenden; nichts darin, was ISPConfig 3.3.3 sperrt.

Gegengeprüft mit sieben absichtlich eingebauten Fehlern. Sechs lassen Prüfungen scheitern. Der siebte (`privileged` aus der Sperrliste genommen) ändert nichts, weil unbekannte Optionen ohnehin abgelehnt werden.

**Gefunden und in 1.2.1 behoben:** 21 Prüfmuster endeten auf `$`, das in PHP auch vor einem abschließenden Zeilenumbruch passt. In Compose-Dateien kamen dadurch Dienst-, Volume-, Netz- und Config-Namen, Images, Pfade, Ports und die Restart-Regel mit einem Zeilenumbruch am Ende durch die Prüfung; Volume-Ziele durften außerdem Steuerzeichen enthalten. Ein Ausbruch war damit nicht möglich (kein Befehl läuft über eine Shell, `..` blieb gesperrt); die Folge wäre ein Ordner mit Zeilenumbruch im Namen oder eine unklare Fehlermeldung von Docker gewesen. Die Muster tragen jetzt den Schalter `D`.

## Bekannte Grenzen

- Websites, deren Weiterleitung vor 1.2.0 auf einen inzwischen gelöschten Container zeigte, behalten sie (502 Bad Gateway). Der Port bleibt gesperrt, bis die Weiterleitung in der Website entfernt ist.
- Kunden, die über die **Remote-API** (`client_add`) ohne die Limit-Felder der Extension angelegt werden, bekommen dort 0, auch für „Max. CPU pro Container“ und „Max. RAM pro Container“ (im Kundenformular 100 % bzw. 1024 MB). Mit 0 lässt sich kein Container speichern.

- Deployments: Daten unter `private/deployments/<ID>/` bleiben beim Löschen erhalten (wie bei Einzelcontainern) und müssen bei Bedarf per SFTP entfernt werden. Sofort-Backups halten die Container kurz an. Wiederhergestellte Dateien gehören dem Website-Benutzer.
- Automatische Updates laufen nur nachts (2–6 Uhr Serverzeit); der erste Lauf setzt den Startzeitpunkt.
- Compose-Features, die Host-Zugriff bedeuten (`build`, `secrets`, `configs` aus Dateien/Umgebung, `env_file`, …), sind bewusst gesperrt.

- Aktionen und Änderungen greifen beim nächsten `server.php`-Lauf (≤ 1 Minute), wie alle ISPConfig-Änderungen.
- Umgebungsvariablen und Registry-Passwörter liegen im Klartext in der ISPConfig-Datenbank (Docker braucht sie im Klartext); Umgebungsvariablen stehen auch im `sys_datalog`.
- Der Name eines Containers ist nach dem Anlegen fest (er bestimmt das Datenverzeichnis), die Website ebenfalls.
- Remote-API-Funktionen für Container gibt es nicht; Kunden-/Website-Änderungen über die Remote-API lösen die Panel-Plugins (Modul-Freischaltung, Löschen) nicht aus – das Löschen fängt der Server-Plugin per `web_domain_delete` trotzdem ab.
- Kurz während `./install.sh update` sind die Server-Hooks deaktiviert; Container-Änderungen in diesen Sekunden werden erst beim nächsten Speichern angewendet.
