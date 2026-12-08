# ISPConfig-Extension „proxyhosts“: Reverse-Proxy-Einträge wie im Nginx Proxy Manager

> Teil der Sammlung [ispconfig-extensions](../README.md) · Version **1.0.1** · [Änderungen](../CHANGELOG.md)

**Kurz gesagt:** Eine Domain an einen anderen Dienst weiterreichen, zum Beispiel an einen Container oder ein Gerät im Netz: Domain eintragen, Ziel eintragen, speichern. Intern ist jeder Proxy-Host eine gewöhnliche ISPConfig-Website ohne PHP; deshalb funktionieren Let's Encrypt, Logs, Aliasdomains und Limits wie gewohnt.

| | |
|---|---|
| **Braucht** | ISPConfig 3.3.2 oder neuer mit nginx; PHP mit `openssl` |
| **Installieren auf** | jedem Webserver, Master (Panel) zuerst |
| **Im Panel** | *Webseiten → Proxy-Host* und der Reiter *Reverse Proxy* in Websites, für Kunden, Reseller und Admin |
| **Getestet mit** | ISPConfig 3.3.2p1 und 3.3.3p2 auf Ubuntu 24.04 (nginx 1.24, PHP 8.3, MariaDB 10.11), Einzelserver. Was genau geprüft ist, steht unter „Getestet“ |

Reverse-Proxy-Einträge in ISPConfig so einfach anlegen wie im Nginx Proxy Manager (NPM). Der ISPConfig-Server kann damit einen vorgeschalteten NPM ersetzen. Jeder Proxy-Host ist intern eine **normale ISPConfig-Website ohne PHP** – dadurch gibt es Let's Encrypt, eigene Zertifikate (auch per [sslimport](../ispconfig-sslimport/README.md)), Logs pro Host, Aliasdomains, Limits und Kundenzuordnung ohne Eigenbau. Dazu kommt ein Reiter **„Reverse Proxy“** in normalen Websites für einzelne Pfade (z. B. Shopware + `/api/` auf einen Container).

Gebaut als ISPConfig-3.3-Extension (Extension-Framework, Datalog, `menu.d`, `plugin.d`, `js.d`, Remote-Actions, Server-Plugin, Cron).

## Funktionen

**Webseiten → linke Navigation → Proxy-Host** (unter „Aliasdomain (Vhost)“, sonst am Ende der Gruppe „Websites“). Liste und Kurzformular im NPM-Stil, kein eigenes Top-Modul.

- **Liste:** Status „Ziel erreichbar“ (minütlicher Monitor, aktualisiert sich alle 30 s), Domains, Ziel, Anzahl Locations, SSL mit Ablaufdatum (gelb unter 14 Tagen), Zugriff (Basic Auth / IP-Regeln / öffentlich), Kunde und Server (Admin/Reseller), Aktiv, Aktionen Öffnen/Bearbeiten/Löschen.
- **Details:** Domains als Chip-Eingabe – die erste ist die Website, weitere werden Aliasdomains; `www.domain` bzw. `*.domain` setzen die Subdomain-Einstellung der Website (www bzw. Wildcard). Ziel Schema/Host/Port (eingefügte URL wie `http://192.168.1.20:8080` wird zerlegt) mit **„Ziel testen“**. Schalter WebSockets (Upgrade-Header, Zeitlimit 1 h), Assets cachen (CSS/JS/Bilder/Schriften 60 min im nginx-Cache, Schlüssel pro Hostname), Exploits blockieren. Max. Upload (Standard 2000 MB wie NPM; ISPConfig/nginx stünde sonst auf 1 MB). Kunde und Server beim Anlegen (Admin, Reseller). Aktiv.
- **SSL:** Let's Encrypt oder eigenes Zertifikat, HTTPS erzwingen, HSTS (2 Jahre, optional includeSubDomains). Eigenes Zertifikat: Link in den SSL-Reiter der Website – mit installierter **sslimport**-Extension per Drag & Drop bzw. aus der Zertifikatsablage.
- **Locations:** Liste Pfad → Ziel (Schema/Host/Port, optional Zielpfad, WebSockets, Test pro Zeile). Ein Zielpfad ersetzt den Location-Pfad (`/secure/` → `https://127.0.0.1:18443/inner/`), ohne Zielpfad bleibt der Pfad erhalten.
- **Zugriff:** Basic Auth (Benutzer mit bcrypt-Hash, leeres Passwort = unverändert, Bereichsname, Authorization-Header wird standardmäßig nicht an das Ziel weitergegeben) und IP-Regeln (erlauben/verweigern, IPv4/IPv6/CIDR, der Reihe nach, „übrige Adressen“ erlauben/verweigern). Sind beide aktiv: „IP-Regel UND Anmeldung“ oder „IP-Regel ODER Anmeldung“ (`satisfy`). Gilt für `/` und alle Locations, **nicht** für den ACME-Pfad (Let's Encrypt funktioniert auch hinter IP-Sperre).
- **Erweitert (nur Admin):** freie nginx-Direktiven am Ende von `location /`, Vorschau der erzeugten Konfiguration, Link zur vollen Website-Ansicht.
- **Automatisch und ausgeblendet:** PHP/CGI/SSI/Perl/Ruby/Python aus, keine Quota (bei Kunden mit Webspace-Limit 10 MB je Proxy-Host), eigene Fehlerseiten aus, keine Statistik, `proxy_pass` mit `Host`, `X-Real-IP`, `X-Forwarded-For/-Proto/-Host/-Port`, HTTP/1.1. ACME-Ausnahme bleibt.
- **Website-Liste:** Badge „Proxy“ bei Proxy-Hosts, „+Proxy“ bei Websites mit Reverse-Proxy-Locations. Bearbeiten führt bei Proxy-Hosts ins Kurzformular; der Admin kommt über „Erweitert → Volle Website-Ansicht“ in das Core-Formular.
- **Reiter „Reverse Proxy“** im Website-Formular (neben „Weiterleitung“, nur bestehende Websites vom Typ vhost): Locations wie oben, eigener Speichern-Knopf. Funktioniert **auch neben einem Direktiven-Schnipsel** (z. B. Shopware aus webpresets), siehe Architektur.
- **Rechte wie im Core:** Admin alles; Reseller für sich und seine Kunden; Kunden für eigene Websites. Website-Limit (`limit_web_domain`) und Aliasdomain-Limit von Kunde und Reseller, SSL-/Let's-Encrypt-Recht, Domain-Modul, gesperrte Kunden, Client Protection. Sprachen Deutsch und Englisch.

## Entwurfsentscheidungen

1. **Nicht der Weiterleitungstyp `proxy`.** Sobald eine Website per Weiterleitungstyp „proxy“ auf eine externe URL zeigt, lässt das nginx-Template von ISPConfig 3.3.2p1 den ganzen Block mit `access_log`/`error_log`, den nginx-Direktiven und dem Verzeichnisschutz weg (`nginx_vhost.conf.master`, `<tmpl_if name='use_proxy' op='!=' value='y'>`, Zeile 107–375). Proxy-Hosts hätten dann **keine eigenen Logs** und keine Locations. Die Extension schreibt deshalb die **nginx-Direktiven der Website** (`location ^~ / { proxy_pass … }`) und entfernt über ISPConfigs Location-Merge (`{ ##delete##`) die Template-Locations, die sonst das Backend verdecken würden (`/favicon.ico`, `/robots.txt`, `/stats/`, `/awstats-icon`). `^~` sorgt dafür, dass ISPConfigs Regex-Locations (`\.php$`, `/\.`) nicht greifen – wie beim NPM gehen auch `.php`-Pfade und Punktdateien ans Backend. *Nebenbefund:* Die Container-Extension nutzt den Weiterleitungstyp „proxy“; deren Proxy-Websites haben derzeit keine eigenen Access-Logs.
2. **Reiter „Reverse Proxy“ über einen Ordner-Direktiven-Schnipsel.** Ist bei einer Website ein Direktiven-Schnipsel gewählt, ignoriert der Core das Feld „nginx-Direktiven“ vollständig. Die Locations kommen deshalb über die Core-Funktion **„Ordner-Direktiven-Schnipsel“** (`folder_directive_snippets`), die auch neben einem Schnipsel angehängt wird: eine Zeile `.proxyhosts:<ID>` verweist auf ein internes Schnipsel mit `include /etc/nginx/ispconfig-proxyhosts/sites/<domain_id>[.]conf;`. Seit 1.0.1 hat jede Website mit Locations ihr eigenes Schnipsel „proxyhosts: Reverse-Proxy-Locations (intern) #<domain_id>“ mit ausgeschriebener ID (siehe „ISPConfig 3.3.3“ unter „Getestet“); es entsteht beim ersten Speichern und verschwindet mit den Locations bzw. der Website. Die Datei schreibt das Server-Plugin als root aus geprüften Feldern; der Glob `[.]` macht das `include` tolerant, solange die Datei fehlt. Die internen Schnipsel sind im Website-Formular nicht wählbar und werden beim Speichern zurückgesetzt, falls doch eines gesetzt wird.
3. **Kein HTTP/2-Schalter.** ISPConfig setzt `http2` serverweit am `listen` (bzw. `http2 on;` ab nginx 1.25.1) für alle HTTPS-Websites; pro Host abschaltbar ist das nicht. HSTS setzt die Extension selbst per `add_header … always` (der Core hat dafür kein Feld).
4. **Zielsperre für Kunden und Reseller** (neu, Sicherheit): Ohne Einschränkung könnte jeder Kunde Router-Oberflächen, interne Dienste oder fremde Container auf `127.0.0.1` ins Internet stellen. Kunden und Reseller tragen Ziele als **IP-Adresse** ein und dürfen nur auf **öffentliche Adressen** proxyen, auf **eigene Container-Ports** (Host-Ports von Containern und Deployments der Extension „container“ sowie von Container-Apps der Extension „appinstaller“ auf eigenen Websites, jeweils nur innerhalb des Portbereichs der Extension; die Container-Seite der Zuordnung zählt nie) und auf eine **Freigabeliste des Admins** (Proxy-Host → Einstellungen, pro Server: Netze, Adressen mit Port/Portbereich, Hostnamen mit Port). **Hostnamen** sind für Kunden nur erlaubt, wenn sie wörtlich in der Freigabeliste stehen: nginx löst einen Namen bei jedem Reload neu auf, ein heute öffentlicher Name könnte morgen auf eine interne Adresse zeigen (DNS-Rebinding). Abgekürzte/oktale/hexadezimale IPv4-Schreibweisen (`127.1`, `0x7f000001`) werden generell abgewiesen. Der Admin ist nicht eingeschränkt; legt er einen Proxy-Host mit einem für den Kunden nicht erlaubten Ziel oder mit eigenen Direktiven an, ist er für den Kunden nur sichtbar (`admin_locked`, wie bei der Container-Extension).
5. **„Ziel testen“** läuft auf dem Panel-Server sofort im Panel (der Normalfall bei einem Server). Für andere Server geht es per Remote-Action an den Ziel-Server und das Formular fragt alle 2 s nach dem Ergebnis (≤ 1 Minute, nächster `server.php`-Lauf). Begrenzt auf 20 Tests pro Minute und Sitzung, für Kunden nur erlaubte Ziele.

## Installation

Voraussetzungen: ISPConfig **3.3.2 oder neuer** mit **nginx**, PHP mit `openssl`.

```bash
git clone https://github.com/syntehh/ispconfig-extensions.git
cd ispconfig-extensions/ispconfig-proxyhosts
./install.sh install      # als root; auf JEDEM Webserver, Master (Panel) zuerst
```

Danach:

1. Aus ISPConfig **ab- und wieder anmelden** (Menü, Plugin-Cache der Sitzung und das Panel-Skript in `js.d` werden erst dann geladen).
2. Admin: **Webseiten → Proxy-Host → Einstellungen** – interne Ziele freigeben, die Kunden/Reseller nutzen dürfen (z. B. `192.168.10.0/24`). Für eigene Proxy-Hosts des Admins nicht nötig.

Die Extension legt auf jedem Webserver an:

| Datei | Zweck |
|---|---|
| `/etc/nginx/conf.d/ispconfig-proxyhosts.conf` | `map $http_upgrade $proxyhosts_connection_upgrade` (WebSockets), `proxy_cache_path … keys_zone=proxyhosts_assets` (http-Kontext) |
| `/etc/nginx/ispconfig-proxyhosts/block-exploits.conf` | Regeln für „Exploits blockieren“ |
| `/etc/nginx/ispconfig-proxyhosts/htpasswd/<domain_id>` | Basic-Auth-Benutzer (root:www-data, 0640) |
| `/etc/nginx/ispconfig-proxyhosts/sites/<domain_id>.conf` | Locations einer normalen Website |
| `/var/cache/nginx/ispconfig-proxyhosts/` | Cache für „Assets cachen“ |

- Update: `git pull` im Repository, dann `./install.sh update` (auf jedem Server).
- Deinstallation: `./install.sh uninstall`. Gibt es noch Proxy-Hosts, Websites mit Locations oder Vhosts, die noch auf die nginx-Hilfsdateien verweisen, bricht das Skript ab und listet sie. Mit `--force` bleiben diese Websites als normale Websites mit ihren aktuellen nginx-Direktiven bestehen, die nginx-Hilfsdateien bleiben dafür liegen. Ohne verbleibende Einträge entfernt die Deinstallation Tabellen, Dateien, das interne Schnipsel und die nginx-Hilfsdateien. Nach `--force` und erneuter Installation kennt die Extension die alten Proxy-Hosts nicht mehr (die Websites laufen weiter); vor dem Löschen der nginx-Hilfsdateien prüft der Installer außerdem die Vhost-Dateien auf Verweise.
- Aktivieren/Deaktivieren auch über **System → Extensions**. Beim Deaktivieren bleiben die nginx-Hilfsdateien, damit bestehende Proxy-Hosts weiterlaufen.

### Warum ein eigenes `install.sh`?

`ispc extension install` installiert nur Pakete aus repo.ispconfig.com. Das Skript kopiert die Extension nach `/usr/local/ispconfig/extensions/proxyhosts` und ruft über `install/cli_helper.php` dieselben Framework-Funktionen auf (`install_extension`, `run_sql_migrations`, `register_master_grants`, `enable_files`, `scan_extensions`). Workarounds für ISPConfig 3.3.2p1 wie bei den anderen Extensions:

1. **Fehlende DB-Rechte:** Der ISPConfig-DB-Benutzer hat nur `SELECT, INSERT, UPDATE, DELETE`, das Framework führt die Install-SQL aber mit genau diesem Benutzer aus. Das Skript vergibt für die Dauer der Installation `CREATE, ALTER, DROP, INDEX` (MySQL-Root aus `mysql_clientdb.conf` bzw. Root-Socket) und entzieht sie danach wieder, auch bei Abbruch (`finally`).
2. **`LOGLEVEL_INFO` undefiniert** → wird vorher definiert.
3. **Master-Grants werden nie sofort angewendet** (`!include(...) || ...`) → das Skript vergibt die Rechte aus `master_grants.list` selbst an alle `ispcsrv*`-Benutzer.

Ein PHPIDS-Eintrag ist nicht nötig: Formulare und Einstellungen der Extension schicken ihre Daten als JSON-Body an `proxyhosts/ajax.php` (CSRF-Token im Header), PHPIDS prüft nur GET/POST-Felder. Getestet mit aktivem PHPIDS für Kunden und – mit niedriger Sperrschwelle – für den Admin.

## Bedienung

- **Proxy-Host anlegen:** Webseiten → Proxy-Host → Proxy-Host hinzufügen. Domains tippen (Enter, Leerzeichen oder Komma; mehrere auf einmal einfügen geht auch), Ziel eintragen, „Ziel testen“, bei Bedarf SSL/Locations/Zugriff, Speichern. Nach spätestens einer Minute (`server.php`) ist der Host aktiv, kurz danach zeigt die Liste den Status.
- **Bestehende Einträge aus dem Nginx Proxy Manager:** einzeln nachbauen. Einen Import gibt es nicht.
- **Locations in einer Website:** Website öffnen → Reiter **Reverse Proxy** → Pfad und Ziel → „Locations speichern“. Alles andere liefert die Website weiter selbst aus.
- **Eigene nginx-Direktiven einer bestehenden Website** gehören weiter in den Reiter „Optionen“ des Cores; bei Proxy-Hosts verwaltet die Extension dieses Feld und überschreibt Handänderungen beim Speichern (Admin-Ergänzungen über „Erweitert“).

## Architektur

```
Panel                                                         Server (Webserver des Proxy-Hosts)
 proxyhosts/host_list.php, host_edit.php ─ JS (js.d)
   └─ proxyhosts/ajax.php  save_host ─ proxyhosts_panel
        ├─ proxyhosts_host (datalog) ───────────────────────────> proxyhosts_plugin: htpasswd/<id>
        ├─ web_domain INSERT/UPDATE (datalog, nginx_directives) ─> nginx_plugin (Core): Vhost, LE, Logs
        └─ web_domain type alias (datalog) ─────────────────────> nginx_plugin (Core): server_name
   └─ ajax.php test ─ lokal: probe()  │ sonst: sys_remoteaction ─> proxyhosts_plugin::test_action → proxyhosts_test
 sites/web_vhost_domain_edit.php
   ├─ proxyhosts_ui_plugin: Reiter „Reverse Proxy“, Sync nach Core-Speichern, Löschen
   └─ ajax.php save_site
        ├─ proxyhosts_host mode=site (datalog) ─────────────────> proxyhosts_plugin: sites/<id>.conf, nginx -t,
        │                                                              bei Fehler alter Stand + Fehlermeldung
        └─ web_domain.folder_directive_snippets „.proxyhosts:<ID>“ > nginx_plugin: include …/<id>[.]conf
 Liste ◄── proxyhosts_status ◄── dbmaster ◄── cron 500-proxyhosts_monitor (minütlich: Ziel, Locations, Zertifikat)
```

| Datei | Zweck |
|---|---|
| `proxyhosts/lib/proxyhosts_conf.inc.php` | Validierung, Zielsperre, nginx-Erzeugung, Test (identisch in Panel und Server, reines PHP) |
| `proxyhosts/interface/module/lib/proxyhosts_panel.inc.php` | Rechte, Besitzer, Limits, Anlegen der Website wie das Core-Formular, Speichern, Liste |
| `proxyhosts/interface/module/ajax.php` | Endpunkt (JSON, Token im Header) |
| `proxyhosts/interface/module/{host_list,host_edit,settings}.php`, `templates/`, `css/`, `lib/lang/{de,en}_proxyhosts.lng` | Seiten der Extension (→ `interface/web/proxyhosts/`) |
| `proxyhosts/interface/js/proxyhosts.js` | Formularlogik, Liste, Reiter, Badge (→ `js/js.d/`) |
| `proxyhosts/interface/plugin/proxyhosts_ui_plugin.inc.php` | Interface-Plugin (→ `sites/lib/plugin.d/`) |
| `proxyhosts/interface/menu/proxyhosts.menu.php` | Menüpunkt (→ `sites/lib/menu.d/`) |
| `proxyhosts/interface/templates/proxyhosts_web_vhost_domain_proxy.htm` | Reiter „Reverse Proxy“ (→ `sites/templates/`) |
| `proxyhosts/server/proxyhosts_plugin.inc.php` | Server-Plugin (→ `server/plugins-enabled/`) |
| `proxyhosts/server/cron/500-proxyhosts_monitor.inc.php` | Monitor (→ `server/lib/classes/cron.d/`) |
| `proxyhosts/server/conf/*.conf` | nginx-Hilfsdateien |
| `proxyhosts/install/*` | Installer-Klasse, `file.list`, SQL, `master_grants.list`, CLI-Helfer |
| `proxyhosts/tests/run_tests.php` | Unit-Tests der Bibliothek |

**Tabellen:** `proxyhosts_host` (Node-Tabelle, per Datalog repliziert; Ziel, Schalter, Locations/Benutzer/Regeln als JSON, `admin_locked`), `proxyhosts_status`, `proxyhosts_test`, `proxyhosts_server` (Master). Slaves bekommen per `master_grants.list` Schreibrecht auf Status und Testergebnisse.

**Anlegen der Website:** wie `web_vhost_domain_edit` + `sites_web_vhost_domain_plugin` des Cores: Datensatz, Document-Root/System-Benutzer/-Gruppe aus der Server-Konfiguration, Besitzer (Client Protection beachtet), danach **ein** Datalog-Eintrag mit dem vollständigen Datensatz. Reihenfolge der Datalog-Einträge: Proxy-Host (htpasswd) → Website → Aliasdomains.

## Sicherheitsmodell

| Maßnahme | Umsetzung |
|---|---|
| Wer darf | Seiten und Endpunkt nur mit Modul „Webseiten“; jede Website per `getAuthSQL('r'/'u')`; Besitzer nur aus den eigenen Kundengruppen (`client_groups()`), Server nur aus den erlaubten; gesperrte Kunden können nichts ändern; Limits von Kunde und Reseller |
| CSRF | eigenes Token pro Sitzung im Header `X-Proxyhosts-Token`; Löschen über das Core-Löschskript mit dessen CSRF-Token |
| nginx-Konfiguration | nur aus validierten Feldern erzeugt: Hosts (Hostname/IPv4/IPv6), Ports, Pfade (`/[A-Za-z0-9._~%@:+,=/-]`, kein `..`/`//`), Bereichsname, Benutzernamen, bcrypt/apr1-Hashes, CIDR – kein `;`, `{`, `}`, Anführungszeichen, `$` oder Zeilenumbruch aus Kundendaten. Freie Direktiven nur vom Admin. Das Server-Plugin prüft vor dem Schreiben erneut mit derselben Bibliothek |
| Zielsperre | Kunden/Reseller: nur IP-Adressen (Hostnamen nur wörtlich aus der Freigabeliste, gegen DNS-Rebinding); öffentlich, eigene Container-Ports oder Freigabeliste; gesperrt u. a. privat, Loopback, Link-Local, CGNAT, ULA, Multicast, Dokumentations-/Benchmark-Netze, IPv4-mapped/-compatible, 6to4/NAT64 mit privater Adresse, Teredo |
| Dateien des Servers | `/etc/nginx/ispconfig-proxyhosts` root:www-data 0750, Dateien 0640, atomar über Temp-Datei + `rename`, Symlinks werden ersetzt; neue Location-Datei nur nach erfolgreichem `nginx -t`, sonst alter Stand und Fehler im Panel |
| Passwörter | nur bcrypt-Hash in Datenbank und Datalog; leeres Passwortfeld behält den Hash |
| Ausgabe | Werte im Browser nur per `.text()`/`.val()`, Konfiguration als JSON mit `JSON_HEX_*` |
| Installation | Erweiterungsdateien root-eigen, Panel-Kopien `ispconfig`; DDL-Rechte nur während des Laufs, danach wird per `SHOW GRANTS` geprüft und laut gewarnt, falls sie geblieben sind |

## Getestet (End-to-End gegen ISPConfig 3.3.2p1)

Testumgebung: ISPConfig 3.3.2p1 (Autoinstall), nginx 1.24, PHP 8.3, MariaDB 10.11, Ubuntu 24.04, Playwright/Chromium, Python-Backends (HTTP-Echo, HTTPS mit selbst signiertem Zertifikat, WebSocket-Echo, „LAN“-Adresse 10.99.0.10). Die Sandbox hat kein systemd als PID 1 und kein IPv6 – dafür ein `systemctl`-Shim auf die Init-Skripte und eine Template-Kopie ohne `listen [::]` (nur Testumgebung).

**Bibliothek:** 131 Unit-Tests (Domains inkl. Punycode/Wildcard/IP-Ablehnung, Chips → Website/www/*/Aliase, Hosts/Ports/Pfade mit Injektionsversuchen `;`/Zeilenumbruch/`{}`/`..`/`%`, reservierte Pfade, 22 Adressformen öffentlich/nicht öffentlich inkl. IPv4-mapped, NAT64, 6to4, Teredo, Freigabeliste mit Netzen/Portbereichen/Hostnamen, Hostnamen nur aus der Freigabeliste (DNS-Rebinding), abgekürzte IPv4-Formen, eigene Container-Ports, Admin-Direktiven überschreiben erzeugte Einzelwerte (`proxy_read_timeout`, `Host`-Header, HSTS), Validierung aller Felder, Benutzer/Hash-Behandlung inkl. untergeschobenem Hash, nginx-Erzeugung mit allen Optionen, ausgeglichene Klammern, Ordner-Schnipsel-Zeile).

**Panel im Browser (Admin, Reseller, zwei Kunden), gegen echtes nginx geprüft:**
- Proxy-Host mit drei Domains (Website + www + Alias): Website ohne PHP, `www` als Subdomain-Einstellung, Aliasdomain, Logs unter `/var/log/ispconfig/httpd/<domain>/`, Header `Host`/`X-Real-IP`/`X-Forwarded-*` am Backend.
- `/favicon.ico`, `/robots.txt`, `/stats/`, `/index.php`, `/.htaccess` gehen ans Backend; `/.well-known/acme-challenge/` bleibt lokal (auch hinter Basic Auth und IP-Sperre).
- Exploits blockieren: SQL-Injection, `.git/config`, Scanner-User-Agent → 403. Assets cachen: `MISS` → `HIT`. Upload 5 MB.
- WebSocket-Handshake (101) und Echo durch nginx, im Proxy-Host und als Location einer Website.
- Locations: `/api/` auf zweites Backend, `/secure/` auf HTTPS-Backend mit Zielpfad `/inner/`, `/lan/` auf LAN-Adresse; „Test“ pro Zeile.
- Basic Auth (bcrypt) 401/200, Authorization-Header nicht am Backend; IP-Regel + „übrige verweigern“ + „ODER“: aus 10.99.0.0/24 ohne Anmeldung, sonst mit.
- Eigenes Zertifikat über den Link in den Core-SSL-Reiter: HTTPS mit HTTP/2, Umleitung 301, HSTS, Zertifikatsablauf in der Liste.
- Admin-Direktiven (mit Anführungszeichen, `if`, Kommentaren) bei aktivem PHPIDS gespeichert und wirksam; Vorschau.
- Reiter „Reverse Proxy“ einer Website mit Direktiven-Schnipsel (Front-Controller): `/` und `/produkt/42` vom PHP-Front-Controller, `/api/` vom Backend, `/ws/` WebSocket; internes Schnipsel im Website-Formular nicht wählbar.
- Website-Liste: Badges „Proxy“/„+Proxy“, Bearbeiten öffnet das Kurzformular.
- Kunde: internes Ziel abgewiesen (Speichern und „Ziel testen“), nach Freigabe durch den Admin erlaubt; vom Admin mit internem Ziel/Direktiven angelegter Host nur lesbar; Freigabeliste mit ungültiger Zeile abgewiesen.
- Reseller legt für seinen Kunden an (Besitzerauswahl nur eigene Kunden); bereits vorhandene Domain als Alias abgewiesen.
- Manipulierte Anfragen eines Kunden: fremder Proxy-Host, fremde Website im Reiter, fremder Besitzer (ignoriert → eigener), freie Direktiven (ignoriert), Vorschau/Einstellungen (403), falsches Token (403), fremde ID im Formular.
- Website-Limit des Kunden greift; Löschen aus der Liste entfernt Website, Aliasdomains, Proxy-Datensatz, htpasswd und Status.
- Core-Formular: Kunde setzt Schnipsel auf einen Proxy-Host → zurückgesetzt; Admin ändert die nginx-Direktiven eines Proxy-Hosts von Hand → beim Speichern neu erzeugt.
- Monitor: erreichbar/Fehler/nicht erreichbar (Connection refused), Locations einzeln, Zertifikatsablauf; „Ziel testen“ lokal und per Remote-Action (Panel-Server-ID umgestellt).
- Deaktivieren: Vhost wird abgeschaltet, Anfragen landen beim Default-Server.
- Installation aus dem Paket, zweite Installation (läuft als Update), Update, Deinstallation ohne `--force` (abgebrochen mit Liste), mit `--force` (Websites laufen weiter, Panel ohne Extension fehlerfrei), Neuinstallation, Deinstallation nach `--force` + Neuinstallation (erkennt verbliebene Verweise), saubere Deinstallation (Tabellen, Schnipsel, nginx-Dateien weg, `nginx -t` ok); DDL-Rechte danach jedes Mal wieder entzogen.

**Unabhängige Sicherheitsprüfung** des Codes (Rechte, Injektion in die nginx-Konfiguration, SSRF, XSS, CSRF, Dateien als root, Installer): ein mittlerer Fund – DNS-Rebinding über Hostnamen als Kundenziel – und zwei kleinere (zu großzügiges Auslesen der Container-Ports, DDL-Rechte bei fehlgeschlagenem Entzug). Alle drei sind behoben (siehe Zielsperre und Installation), danach liefen Unit-Tests und die Browser-Tests erneut fehlerfrei.

### ISPConfig 3.3.3 (1.0.1)

**Behoben: Der Reiter „Reverse Proxy“ normaler Websites war auf ISPConfig 3.3.3 ohne Fehlermeldung wirkungslos.** Bis 1.0.0 gab es ein gemeinsames internes Schnipsel mit `<tmpl_var name='domain_id'>`. ISPConfig 3.3.3 schreibt nginx-Direktiven und Schnipsel als Text in den vhost und wertet Template-Tags nicht mehr aus. Im vhost stand dann wörtlich `include …/sites/<tmpl_var name='domain_id'>[.]conf;`, der Glob `[.]` passte auf keine Datei, `nginx -t` meldete nichts und die Locations fehlten: `/api/…` lieferte die 404-Seite der Website statt des Backends. Betroffen war jede Website mit Locations, sobald ihr vhost unter 3.3.3 neu geschrieben wurde, also spätestens beim „Tools → Resync → Websites“, das die Release Notes von 3.3.3 für nginx empfehlen. Proxy-Hosts (eigener Menüpunkt) waren nicht betroffen.

`./install.sh update` stellt bestehende Websites um: Jede bekommt ihr eigenes Schnipsel, die Zeile in den Ordner-Direktiven-Schnipseln wird ersetzt, die Webserver schreiben den vhost neu, das alte gemeinsame Schnipsel wird gelöscht. Das Verfahren funktioniert unverändert auch mit 3.3.2p1.

Gegen **ISPConfig 3.3.3p2** (nginx 1.24, PHP 8.3, MariaDB 10.11) geprüft:
- 135 Unit-Tests (4 neue zum Schnipsel).
- Fehler nachgestellt (Location gespeichert, 404), dann `install.sh update`: „1 website(s) switched to their own directive snippet, old shared snippet removed“, `/api/…` kommt vom Backend, die Website liefert den Rest weiter selbst aus.
- Location neu anlegen, alle Locations entfernen (Schnipsel und Zeile weg), Website löschen (Schnipsel und Datensatz weg).
- Proxy-Host mit Website + `www` + Aliasdomain auf dem neuen nginx-Template: `Host`/`X-Real-IP`/`X-Forwarded-*` am Backend, `/favicon.ico`, `/robots.txt`, `/stats/`, `/index.php` und `/.htaccess` gehen ans Backend, ACME-Pfad bleibt lokal, Location `/api/` auf zweites Backend, Assets `MISS` → `HIT`, „Exploits blockieren“ 403, eigenes Access-Log der Website.
- Kunde: internes Ziel abgewiesen. **Eigene Container-Ports** (behoben in 1.0.1): Bis 1.0.0 las das Panel `port_map` der Extension „container“ als JSON; tatsächlich steht dort `<Host-Port>:<Container-Port>/<Protokoll>` bzw. `PROXY_PORT=<Host-Port>` je Zeile. Es wurde kein einziger Host-Port erkannt, die dokumentierte Freigabe eigener Container-Ports griff nie. Stattdessen zählte `proxy_port`, also der vom Kunden frei gewählte Port *im* Container. Jetzt geprüft: Host-Port des eigenen Containers angenommen, ein anderer Port aus dem Bereich und der Container-seitige Port abgewiesen.

Auf 3.3.3p2 nicht erneut geprüft: SSL/HSTS, Basic Auth und IP-Regeln, WebSockets, Monitor, „Ziel testen“, Deinstallation.

Nicht getestet: echtes Multiserver-Setup (Remote-Action-Weg mit umgestellter Server-ID simuliert), echtes Let's Encrypt (keine öffentliche Domain in der Sandbox; die Extension setzt nur die Core-Felder), Apache (wird abgewiesen), andere Themes als „default“.

## Bekannte Grenzen

- Unter **System → Direktiven-Schnipsel** steht je Website mit Locations ein Eintrag „proxyhosts: Reverse-Proxy-Locations (intern) #<ID>“. Nicht ändern oder löschen; die Extension legt sie an und räumt sie ab.

- Nur nginx-Server. Auf Apache-Servern lehnen Formular und Reiter ab.
- Die erste Domain (die Website) ist nach dem Anlegen fest; zum Umbenennen neu anlegen oder als Admin über die volle Website-Ansicht.
- Wildcard (`*.domain`) wird als Auto-Subdomain umgesetzt; Let's Encrypt über ISPConfig deckt `*.domain` nicht ab (DNS-01 nötig) – das Formular weist darauf hin. Wildcards als Aliasdomain gibt es nicht.
- Hostnamen als Ziel (Admin, bzw. vom Admin freigegebene Namen) löst nginx beim Laden der Konfiguration auf; ändert sich die IP, greift sie erst beim nächsten Reload. Freigegebene Namen vertraut die Extension – nur Namen eintragen, deren DNS man selbst kontrolliert.
- Admin-Direktiven in „Erweitert“ ersetzen gleichnamige erzeugte Einzelwerte in `location /` (`proxy_read_timeout`, `proxy_send_timeout`, `proxy_http_version`, `proxy_set_header <Name>`, HSTS); andere doppelte Direktiven lehnt nginx ab – ISPConfig stellt dann den alten Vhost wieder her und meldet den Fehler.
- Änderungen greifen beim nächsten `server.php`-Lauf (≤ 1 Minute), wie alle ISPConfig-Änderungen. Der Monitor prüft höchstens 40 s pro Lauf; bei sehr vielen Hosts kommen die ältesten Prüfungen zuerst dran.
- Basic-Auth-Hashes und Admin-Direktiven stehen im `sys_datalog` (wie die Daten des Core-Verzeichnisschutzes).
- Die Remote-API umgeht Formular und Interface-Plugin; Proxy-Hosts gibt es dort nicht. Websites, die über die Remote-API gelöscht werden, räumt das Server-Plugin (`web_domain_delete`) auf; der Datensatz in `proxyhosts_host` verschwindet beim nächsten Öffnen der Proxy-Host-Liste.
- Kommentare in den Admin-Direktiven entfernt ISPConfigs Location-Merge aus dem Vhost (sie bleiben im Formular erhalten).
- Der Ordner-Direktiven-Schnipsel-Mechanismus kann im `web/`-Ordner der Website einen leeren Ordner `.proxyhosts` anlegen (Core-Verhalten).
- Phase 2 (nicht enthalten): „Aus NPM importieren“, NPM-Weiterleitungen und 404-Hosts, eigenes Limit „Max. Proxy-Hosts“. TCP/UDP-Streams bleiben draußen (NAT-Regel bzw. nginx `stream`).
