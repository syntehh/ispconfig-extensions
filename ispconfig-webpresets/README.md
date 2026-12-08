# ISPConfig-Extension „webpresets“: fertige nginx- und PHP-Konfigurationen

> Teil der Sammlung [ispconfig-extensions](../README.md) · Version **1.0.1** · [Änderungen](../CHANGELOG.md)

**Kurz gesagt:** Anwendungen wie Shopware, Nextcloud oder WordPress brauchen eigene nginx-Regeln. Diese Extension liefert geprüfte Vorlagen dafür als „Direktiven-Schnipsel“: Der Admin wählt im Website-Formular das passende Schnipsel, ISPConfig erzeugt daraus die Webserver-Konfiguration der Website. Ein Update der Extension bringt die Vorlagen auf den neuen Stand.

| | |
|---|---|
| **Braucht** | ISPConfig 3.3.2 oder neuer mit nginx |
| **Installieren auf** | dem Server mit dem Panel (Master); andere Server brauchen nichts |
| **Im Panel** | *System → Vorgefertigte Konfigurationen*; zugewiesen wird im Website-Formular, Reiter *Domain*, nur vom Admin |
| **Getestet mit** | ISPConfig 3.3.2p1 und 3.3.3p2 auf Ubuntu 24.04 (nginx 1.24, PHP 8.3, MariaDB 10.11), Einzelserver. Was genau geprüft ist, steht unter „Getestet“ |

Vorgefertigte nginx- und PHP-Konfigurationen für verbreitete Anwendungen: Die Extension legt unter **System → Direktiven-Schnipsel** einen gepflegten Katalog an und hält ihn bei Updates aktuell. Der Admin weist einer Website das passende Schnipsel zu, ISPConfig erzeugt daraus einen auf die Anwendung zugeschnittenen Vhost.

Gebaut als ISPConfig-3.3-Extension (Extension-Framework, Datalog, `menu.d`, `plugin.d`).

## Katalog

| nginx-Schnipsel | verknüpftes PHP-Schnipsel | Grundlage |
|---|---|---|
| Shopware 6.5 – 6.7 | Shopware 6 (PHP) | nginx-Konfiguration der Shopware-Doku |
| Nextcloud | Nextcloud (PHP) | „Nextcloud in the webroot of NGINX“, Admin-Handbuch |
| WordPress (Einzelseite / Multisite mit Subdomains) | WordPress (PHP) | WordPress Advanced Administration Handbook |
| WordPress Multisite (Unterverzeichnisse) | WordPress (PHP) | dto. |
| Laravel / Symfony (public/) | – | Laravel- und Symfony-Doku |
| TYPO3 12/13 (Composer, public/) | TYPO3 (PHP) | TYPO3-Doku, Systemvoraussetzungen |
| TYPO3 12/13 (Classic) | TYPO3 (PHP) | dto. |
| Magento 2.4 | Magento 2 (PHP) | `nginx.conf.sample` von Magento 2.4 |
| Matomo | Matomo (PHP) | offizielles `matomo-nginx` |

Die Inhalte liegen lesbar unter `webpresets/catalog/` (`<key>.conf` / `<key>.ini`, Index in `catalog.php`). Jedes Schnipsel beginnt mit einem Kommentar, der die Abweichungen von der offiziellen Vorlage nennt.

## So funktioniert es

- **nginx-Schnipsel** ersetzen die nginx-Direktiven der Website und laufen durch ISPConfigs Location-Merge: Eine gleichnamige Location ersetzt die von ISPConfig an ihrer Stelle, `{ ##delete##` entfernt sie, `##subroot public ##` hängt den Unterordner an den Document-Root, `{FASTCGIPASS}` setzt den PHP-FPM-Pool der Website ein. Die Let's-Encrypt-Location bleibt unangetastet.
- **PHP-Schnipsel** sind per „Erforderliche PHP-Schnipsel“ mit dem nginx-Schnipsel verknüpft. ISPConfig hängt sie an die eigenen PHP-Einstellungen der Website an. PHP-FPM verwendet bei doppelten Werten den **ersten**, deshalb haben Werte aus den PHP-Einstellungen der Website Vorrang. Das Schnipsel liefert also Standardwerte, die sich pro Website überschreiben lassen (getestet: `memory_limit = 1G` in der Website schlägt `256M` aus dem Schnipsel).
- Ist ein Schnipsel gewählt, ignoriert ISPConfig das Feld „nginx-Direktiven“ der Website. Eigene Ergänzungen gehen dann nur über eine Kopie des Schnipsels (siehe unten).

### Was an den Vorlagen angepasst wurde (ISPConfig-spezifisch)

- **PHP nur für die Einstiegspunkte:** Shopware, Laravel/Symfony, Magento und Matomo entfernen die PHP-Location von ISPConfig (sie würde jede `.php`-Datei ausführen) und erlauben nur noch die Front-Controller, alle anderen `.php` liefern 404 bzw. 403.
- **Fehlerseiten:** PHP-Ausgaben werden nicht durch ISPConfig-Fehlerseiten ersetzt (`fastcgi_intercept_errors off`), Anwendungen zeigen ihre eigenen 404-Seiten. Bei Schnipseln mit Unterordner (`public/`, `pub/`) zeigen die Fehlerseiten-Locations auf den web-Ordner, sonst endet jeder Fehler in einer 500er-Schleife.
- **Nextcloud:**
  - ISPConfigs Regel „alles mit `/.` sperren“ ist ersetzt. Sie blockiert sonst `/index.php/.well-known/…` und das Synchronisieren von Punktdateien per WebDAV (`.gitignore` usw.).
  - `/` startet `index.php` statt der `index.html`, die in ISPConfigs `index`-Liste zuerst steht.
  - Die Fehlerseiten kommen direkt aus nginx, damit der `error/`-Ordner aus dem Web-Root entfernt werden kann (Integritätsprüfung).
  - Ohne `map` für „immutable“-Caching, weil `map` im http-Kontext stehen muss.
- **Matomo:** ISPConfig legt den web-Ordner mit `0710` an, nginx kann ihn nicht als Verzeichnis öffnen. `/` liefert deshalb `index.php` direkt statt über `try_files $uri/`.

## Nur der Admin weist zu

ISPConfig wendet nginx-Schnipsel nur an, wenn sie „Sichtbar für Kunden“ sind. Daher haben die vorgefertigten nginx-Schnipsel diese Markierung. Ohne weitere Maßnahme könnte jeder Kunde mit Schnipsel-Recht (Limit „Direktiven-Schnipsel“) und jeder Reseller sie im Website-Formular wählen. Kunden ohne dieses Recht können das Schnipsel ohnehin nicht ändern, das stellt ISPConfig selbst sicher.

Das Interface-Plugin der Extension sorgt für alle außer dem Admin für Folgendes:

- Ein vom Admin zugewiesenes vorgefertigtes Schnipsel bleibt erhalten und lässt sich nicht wechseln.
- Ein vorgefertigtes Schnipsel kann nicht selbst gewählt werden.
- Im Website-Formular erscheinen vorgefertigte Schnipsel nur für den Admin, in einer eigenen Gruppe „Vorgefertigte Konfigurationen“. Ein Kunde sieht nur das Schnipsel seiner Website, ohne Auswahl. Eigene Schnipsel, die der Admin für Kunden freigegeben hat, bleiben wählbar.

## Panel

- **System → Vorgefertigte Konfigurationen** (direkt unter „Direktiven-Schnipsel“): Name, Typ, Version, Status, Websites, die das Schnipsel nutzen (PHP-Schnipsel: über welches nginx-Schnipsel), Link zur Grundlage.
- **Status:** Aktuell, Aktualisierung verfügbar, Lokal geändert, Gelöscht, Deaktiviert.
- **Aktionen:** „Katalog jetzt abgleichen“, „Zurücksetzen“ (verwirft lokale Änderungen), „Wiederherstellen“ (legt ein gelöschtes Schnipsel neu an).
- **Zuweisen:** Website bearbeiten → Reiter **Domain** → **Direktiven-Schnipsel**.

## Updates und eigene Anpassungen

- `./install.sh update` gleicht den Katalog ab: neue Schnipsel werden angelegt, geänderte aktualisiert, betroffene Websites per Datalog neu geschrieben (wie die Core-Option „Bei Änderung Websites aktualisieren“).
- **Im Panel geänderte Schnipsel werden nie überschrieben.** Die Extension merkt sich den Hash des ausgelieferten Inhalts, meldet beim Update „wurde im Panel geändert, Version x nicht übernommen“ und bietet „Zurücksetzen“ an. Für dauerhafte Anpassungen besser das Schnipsel im Panel kopieren (eigener Name) und die Kopie zuweisen.
- **Im Panel gelöschte Schnipsel werden nicht neu angelegt**, bis „Wiederherstellen“ geklickt wird.
- Schnipsel, die aus dem Katalog entfallen: unbenutzte werden gelöscht, benutzte bleiben als normale Schnipsel stehen.

## Installation

Voraussetzungen: ISPConfig **3.3.2 oder neuer** mit nginx.

```bash
git clone https://github.com/syntehh/ispconfig-extensions.git
cd ispconfig-extensions/ispconfig-webpresets
./install.sh install      # als root; auf dem Master (dem Server mit dem Panel)
```

Slaves brauchen keine Installation: Die Schnipsel gehen über das Datalog an alle Server, wie im Panel angelegte Schnipsel. Danach aus ISPConfig ab- und wieder anmelden (Menü und Plugin-Cache).

- Update: `git pull` im Repository, dann `./install.sh update`.
- Deaktivieren über das Panel: Seite und Plugin verschwinden, die Schnipsel bleiben.
- Deinstallation: `./install.sh uninstall` entfernt unbenutzte Schnipsel, Tabelle und Dateien. Benutzte Schnipsel bleiben als normale Schnipsel erhalten, keine Website verliert ihre Konfiguration. Eine spätere Neuinstallation übernimmt sie wieder, statt sie doppelt anzulegen.

`install.sh` stammt von der Container-Extension und enthält dieselben Workarounds für ISPConfig 3.3.2p1: DDL-Rechte nur während der Installation, `LOGLEVEL_INFO`, Master-Grants.

## Hinweise je Anwendung

- **Shopware, Laravel/Symfony, TYPO3 Composer:** Projekt in den web-Ordner deployen, Document-Root ist `web/public`. **Magento:** Document-Root ist `web/pub`.
- **Nextcloud:**
  - Vor der Installation ISPConfigs Standarddateien aus `web/` entfernen (`standard_index.html`, `error/`, `robots.txt`, `favicon.ico`), sonst meldet die Integritätsprüfung sie.
  - Datenverzeichnis außerhalb des Web-Roots anlegen, z. B. `<website>/private/nextcloud-data`; es liegt im `open_basedir` der Website.
  - HSTS setzt das Schnipsel nicht, weil es nur mit HTTPS sinnvoll ist. Bei Bedarf eine Kopie mit `add_header Strict-Transport-Security …` verwenden.
- **Magento:** Magentos eigene Fehlerseite greift nur, wenn bei der Website „Eigene Fehlerseiten“ ausgeschaltet ist.
- **OPcache-Speicher** (`opcache.memory_consumption`, `interned_strings_buffer`) gilt für alle Pools einer PHP-Version und lässt sich nicht pro Website setzen. Er gehört in die `php.ini` des Servers und steht daher bewusst in keinem PHP-Schnipsel.

## Getestet (End-to-End gegen ISPConfig 3.3.2p1)

**Installation:** Installation, Updates mit geänderten Schnipseln (betroffene Websites neu geschrieben), Deinstallation, Neuinstallation (Übernahme der zurückgebliebenen Schnipsel ohne Dubletten). Datalog-Einträge für alle Schnipsel-Änderungen, `nginx -t` und nginx-Neustart durch ISPConfig für alle 9 nginx-Schnipsel ohne Fehler oder Warnung, Let's-Encrypt-Pfad auf allen Websites erreichbar.

**Nextcloud 35.0.2, echt installiert:**
- Pretty URLs, CalDAV/CardDAV- und Well-known-Weiterleitungen, gesperrte Verzeichnisse.
- WebDAV PROPFIND, Upload von 200 MB, Punktdatei per WebDAV.
- `mjs` als `text/javascript`, Sicherheits-Header, HTTPS mit HTTP→HTTPS-Umleitung.
- `occ setupchecks` ohne Webserver-Befund: „.well-known URLs“, „JavaScript modules“, „Data directory protected“, „PHP output_buffering“ und „PHP memory limit“ grün, Integritätsprüfung sauber.
- Ausnahme: der HSTS-Hinweis.

**WordPress 6, echt installiert:** Permalinks, virtuelle `robots.txt`, eigene 404-Seite, PHP in `wp-content/uploads` gesperrt. Multisite mit Unterverzeichnissen: Seiten, Permalinks, `wp-admin`-Umleitung, Login.

**Shopware, Laravel/Symfony, TYPO3 (beide), Magento, Matomo:** mit nachgebauten Front-Controllern, 71 Prüfungen zu Routing, PATH_INFO, Query-Strings, Caching-Headern, gesperrten Dateien und Verzeichnissen, Fehlerseiten und Einstiegspunkten. Shopware ließ sich in der Testumgebung nicht echt installieren, weil Composer-Downloads von GitHub dort gesperrt waren.

**Panel:**
- Menüpunkt unter „Direktiven-Schnipsel“, Statusseite mit Nutzung.
- Lokal ändern → Abgleich überschreibt nicht → Zurücksetzen. Löschen → Abgleich legt nicht neu an → Wiederherstellen.
- CSRF-Token nur einmal gültig.
- Admin weist Schnipsel über das Website-Formular zu und entfernt es wieder.
- Kunde mit Schnipsel-Recht kann kein vorgefertigtes Schnipsel setzen oder ersetzen. Die Gegenprobe ohne Plugin zeigt, dass beides sonst möglich ist. Sein eigenes Schnipsel kann er weiter wählen.
- Dropdowns für Admin und Kunde.

**PHP:** Werte der Website haben Vorrang vor dem PHP-Schnipsel.

Nicht getestet: echtes Multiserver-Setup, Apache (die Schnipsel sind nginx-only), chrooted PHP-FPM (die PHP-Locations nutzen `$document_root`).

### ISPConfig 3.3.3 (1.0.1)

Gegen **ISPConfig 3.3.3p2** (nginx 1.24, PHP 8.3) geprüft: `install.sh install` und `update`; alle 9 nginx-Schnipsel nacheinander über die Remote-API einer Website zugewiesen: ISPConfig schreibt jeden vhost, `nginx -t` fehlerfrei, `{FASTCGIPASS}`, `##subroot … ##`, `##delete##` und `##merge##` werden weiter ersetzt (3.3.3 schreibt Schnipsel als Text und wertet nur noch diese Platzhalter aus, keine Template-Tags; die Schnipsel enthalten keine). WordPress über den App-Installer mit dem Schnipsel „WordPress (Einzelseite / Multisite mit Subdomains)“ echt installiert: Startseite, Permalinks, Login, PHP in `wp-content/uploads` gesperrt. `include /etc/nginx/fastcgi_params;` in den Schnipseln bleibt zulässig: Die neue Sperrliste von 3.3.3 (`include`, `error_log`, `access_log`, `*_temp_path`) gilt für die nginx-Direktiven einer Website, nicht für Direktiven-Schnipsel des Admins.

Behoben in 1.0.1: Auf einem frisch installierten ISPConfig 3.3.3 fehlte der Menüpunkt **System → Vorgefertigte Konfigurationen**. 3.3.3 liefert den Ordner `interface/web/admin/lib/menu.d` nicht mehr mit, und die Aktion `c` der `file.list` legt ihn nicht an; die Datei wurde ohne Meldung ausgelassen. Die `file.list` legt den Ordner jetzt selbst an.

Auf 3.3.3p2 nicht erneut geprüft: Verhalten der einzelnen Schnipsel mit echten Anwendungen außer WordPress, Sperre für Kunden im Website-Formular, Katalog-Abgleich mit geänderten Schnipseln, Deinstallation.

## Unit-Tests

`php webpresets/tests/run_tests.php` (ohne ISPConfig, 782 Prüfungen) für den Katalog und alle Schnipsel:

- **Katalog:** Jeder Eintrag hat seine Datei und jede Datei ihren Eintrag; verknüpfte PHP-Schnipsel gibt es. Ein kaputter Katalog (falsche Schlüssel, unbekannter Typ, fehlende Datei) wird übergangen, nicht geladen. Der Hash, an dem die Extension Änderungen im Panel erkennt, hängt am Text und an den verknüpften Schnipseln, nicht an Zeilenenden.
- **nginx-Schnipsel:** Blöcke geschlossen, jede Direktive mit Semikolon, genau ein PHP-Handler über `{FASTCGIPASS}` (kein fest eingetragener Socket), höchstens ein `##subroot`, `##delete##` nur auf einer sonst leeren Location. `include` nur für Dateien von nginx selbst, `root` und `alias` nur innerhalb der Website, keine Direktiven der Server-Ebene, kein anderes Backend.
- **PHP-Schnipsel:** nur Zeilen `name = wert`, nur Limits und Cache-Einstellungen, keine Sektion.
- **Echtes nginx**, wenn installiert (sonst meldet der Lauf, dass der Teil ausgelassen wurde): Jeder Schnipsel wird in einen Server-Block gesetzt und mit `nginx -t` geprüft. Gelaufen mit nginx 1.24.

Gegengeprüft mit 13 absichtlich eingebauten Fehlern in Schnipseln, Katalog und Code; jeder lässt Prüfungen scheitern.

Den Abgleich mit ISPConfig (`sync`: anlegen, übernehmen, aktualisieren, zurücksetzen) decken die Tests nicht ab; er ist auf dem Testserver geprüft (Abschnitt „Getestet“).

## Bekannte Grenzen

- Ein Schnipsel pro Website. Varianten für Sonderfälle werden als eigene Katalogeinträge ergänzt (z. B. „Shopware … + Plugin X“).
- Nach einer Panel-Deaktivierung der Extension können Kunden mit Schnipsel-Recht die (dann normalen) Schnipsel wählen, weil das Plugin fehlt.
- Die Remote-API umgeht das Interface-Plugin. Wer per Remote-Benutzer Website-Funktionen hat, kann Schnipsel setzen; Remote-Benutzer legt nur der Admin an.
- ISPConfig schreibt beim Anwenden eines PHP-Schnipsels harmlose Warnungen ins Server-Log (`Undefined array key 1` für eine Leerzeile, `unserialize()` bei Backslashes im Datalog). Beides kommt aus dem Core und tritt mit jedem Schnipsel auf.

## Dateien

| Datei | Zweck |
|---|---|
| `webpresets/catalog/` | Katalog (`catalog.php` + Schnipsel-Dateien) |
| `webpresets/lib/webpresets_catalog.inc.php` | Abgleich, Status, Entfernen (Installer und Panel) |
| `webpresets/install/` | Installer-Klasse, `file.list`, SQL (Zuordnungstabelle `webpresets_snippet`) |
| `webpresets/interface/module/` | Seite „Vorgefertigte Konfigurationen“, Sprachdateien de/en, Interface-Plugin |
| `webpresets/interface/menu/webpresets.menu.php` | Menüpunkt im System-Modul (`admin/lib/menu.d`) |
