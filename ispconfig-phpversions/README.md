# ISPConfig-Extension „phpversions“: genaue PHP-Version im Website-Formular

> Teil der Sammlung [ispconfig-extensions](../README.md) · Version **1.0.0** · [Änderungen](../CHANGELOG.md)

**Kurz gesagt:** ISPConfig zeigt bei der PHP-Auswahl einer Website nur den Namen des Eintrags, zum Beispiel „PHP 8.3“. Diese Extension ermittelt auf jedem Server die genaue Version und schreibt sie dahinter: „PHP 8.3 (8.3.36)“. Am gespeicherten Wert der Website ändert sich nichts.

| | |
|---|---|
| **Braucht** | ISPConfig 3.3 mit PHP-FPM oder FastCGI |
| **Installieren auf** | erst dem Master, dann jedem Webserver |
| **Im Panel** | Website-Formular (alle Benutzer); *System → PHP-Versionen (erkannt)* für den Admin |
| **Getestet mit** | ISPConfig 3.3.2p1 (PHP-FPM 8.1 bis 8.5 von ondrej/sury) und 3.3.3p2 auf Ubuntu 24.04 mit nginx, Einzelserver. Was genau geprüft ist, steht unter „Getestet“ |

So sieht die Auswahl „PHP-Version“ im Website-Formular mit der Extension aus:

```
PHP 8.1 (8.1.34)
PHP 8.2 (8.2.35)
PHP 8.3 (8.3.36)
PHP 8.4 (8.4.27)
PHP 8.5 (8.5.12)
System-PHP (nicht empfohlen)
```

Gebaut als ISPConfig-3.3-Extension (Extension-Framework, `file.list`, Template-Hook, `menu.d`, Server-Plugin, Cronjob).

## So funktioniert es

- **Erkennung auf jedem Server:** Für die Standard-PHP-Version und jeden Eintrag unter „Zusätzliche PHP Versionen“ sucht die Extension das Binary und ruft es mit `-n -v` auf (ohne Shell, 5 s Timeout).
  - PHP-FPM: `ExecStart` der systemd-Unit → Pfad im SysV-Init-Skript → Präfix des ini-Verzeichnisses (selbst kompiliert, z. B. `/opt/php-8.4/sbin/php-fpm`) → übliche Pfade (`/usr/sbin/php-fpm8.4`, Remi, cPanel EA).
  - Zusätzlich FastCGI-Binary (`php-cgi`) und CLI-Binary, falls eingetragen. Angezeigt wird die Version des Modus der Website (PHP-FPM bzw. FastCGI).
  - Die Version kommt vom FPM-Binary, nicht von `/usr/bin/php`. Weichen CLI und FPM ab, zählt FPM.
- **Wann erkannt wird:** sofort bei Installation, bei jeder Änderung unter „Zusätzliche PHP Versionen“ oder der Serverkonfiguration (Server-Plugin), auf Knopfdruck im Panel und alle **5 Minuten** per Cronjob. Ein `apt upgrade` von 8.4.26 auf 8.4.27 erscheint also spätestens nach 5 Minuten.
- **Speicherort:** `monitor_data` der Master-Datenbank (Typ `phpversions`, JSON). Dafür haben auch Slaves schon Rechte, die Extension braucht **keine eigene Tabelle und keine Master-Grants**.
- **Anzeige:** Ein Interface-Plugin hängt sich in den Template-Hook `field_server_php_id` des Website-Formulars (Webseite, Subdomain und Aliasdomain als Vhost). Es beschriftet die Optionen und sortiert sie. Dieselbe Bearbeitung greift auf die Liste, die ISPConfig beim Wechsel von Kunde, Server oder PHP-Modus per AJAX nachlädt.
- **Am gespeicherten Wert ändert sich nichts.** `server_php_id` bleibt, wie sie ist. Auch die Vorauswahl entspricht ISPConfig: Bei einer neuen Website ist weiterhin der Eintrag vorausgewählt, der ohne Umsortierung oben stünde (getestet: Auswahl in allen Schritten identisch mit und ohne Extension).
- Kunden und Reseller bekommen nur die Versionen der Einträge, die sie auch wählen dürfen (`client_id` 0, eigene, Kunden des Resellers).

## Panel

**System → PHP-Versionen (erkannt)**, direkt unter „Zusätzliche PHP Versionen“ (nur Admin):

- Tabelle je Server: Name, aktiv, erkannte Version, Quelle (FPM/CGI/CLI), Binary, Zeitpunkt der letzten Erkennung. Nicht erkannte Einträge sind rot markiert.
- **Jetzt neu erkennen:** Remote-Aktion an alle Webserver, Ergebnis nach spätestens einer Minute.
- **Darstellung im Website-Formular:**

| Einstellung | Standard | Alternativen |
|---|---|---|
| Reihenfolge | nach Version aufsteigend (8.1 … 8.5) | absteigend, ISPConfig-Reihenfolge (Sortierung der Einträge) |
| Position der Standard-PHP-Version | am Ende | am Anfang |
| Version auch bei der Standard-PHP-Version | nein | ja → „System-PHP (nicht empfohlen) (8.3.36)“ |

**Den Text „System-PHP (nicht empfohlen)“** setzt ISPConfig selbst: System → Serverkonfiguration → Reiter **Web** → „Beschreibung Standard PHP“. Soll die Standard-Version gar nicht wählbar sein, ist dort „Biete die standardmäßig installierte PHP-Version des Servers nicht zur Auswahl an“ die passende Option.

## Installation

Voraussetzungen: ISPConfig **3.3** mit Extension-Framework, PHP-FPM oder FastCGI.

```bash
git clone https://github.com/syntehh/ispconfig-extensions.git
cd ispconfig-extensions/ispconfig-phpversions
./install.sh install      # als root; erst auf dem Master, dann auf jedem Webserver
```

Danach im Panel einmal ab- und wieder anmelden (ISPConfig hält Menü und Plugin-Liste in der Sitzung).

- Update: `git pull` im Repository, dann `./install.sh update`.
- `./install.sh scan`: sofort neu erkennen und das Ergebnis auf der Konsole ausgeben (gut zur Kontrolle nach der Installation).
- `./install.sh disable` / `enable`: Anzeige und Erkennung aus- bzw. einschalten, ohne Einstellungen zu verlieren.
- `./install.sh uninstall`: entfernt alle Dateien, das Server-Plugin, den Cronjob-Eintrag, die erkannten Daten und die Einstellungen. Das Formular zeigt danach wieder die normale ISPConfig-Liste, auch in noch offenen Sitzungen.

Die Panel-Dateien werden nur kopiert, wo das Panel installiert ist. Auf Slaves landen nur Erkennung, Server-Plugin und Cronjob. Auf „Installierte Extensions“ im Panel erscheint die Extension nicht, weil die Seite nur Extensions aus dem offiziellen Repository auflistet.

## Getestet (End-to-End gegen ISPConfig 3.3.2p1)

- **Erkennung:** PHP-FPM 8.1.34, 8.2.35, 8.3.36, 8.4.27, 8.5.12 plus System-PHP (FPM, `php-cgi`, CLI). Inaktiver Eintrag mit nicht vorhandenem Binary wird als „nicht erkannt“ gemeldet, ohne Fehler.
- **Auslöser:** Cronjob (`sys_cron`, alle 5 Minuten), Änderung eines PHP-Eintrags per Datalog (Version wechselt sofort nach dem nächsten `server.php`-Lauf), Remote-Aktion „Jetzt neu erkennen“ (Status `ok`).
- **Website-Formular** (Playwright, als Admin und als Kunde): Beschriftung und Reihenfolge wie im Beispiel oben, angezeigter Wert in select2 korrekt, Nachladen bei Kunden- und PHP-Modus-Wechsel, Vorauswahl bei neuer und bestehender Website in 8 Schritten identisch mit dem Verhalten ohne Extension, Speichern durch den Kunden (8.4 → 8.2 landet als `server_php_id = 2` in der Datenbank, unverändertes Speichern erzeugt keinen Datalog-Eintrag).
- **Einstellungen:** absteigend + System-PHP oben + Version bei System-PHP, Rücksetzen. Speichern ohne CSRF-Token wird abgelehnt. Kunde erreicht die Admin-Seite nicht.
- **Datenumfang für Kunden:** Ein kundenspezifischer PHP-Eintrag eines anderen Kunden fehlt in den Daten des Formulars.
- **Fehlerlog:** keine Warnungen oder Notices aus Dateien der Extension (Panel mit `error_reporting = E_ALL`, Server-Cron und CLI).
- **Install / Update / Uninstall / Neuinstallation:** Dateien, Symlink, Cron-Eintrag, Daten und Einstellungen werden sauber angelegt bzw. entfernt.

Nicht getestet: echtes Multiserver-Setup, Apache mit mod_php (dort gibt es keine Versionsauswahl), selbst kompilierte PHP-Versionen unter `/opt` (nur die Pfadableitung ist geprüft).

### ISPConfig 3.3.3

Gegen **ISPConfig 3.3.3p2** (nginx 1.24, PHP-FPM 8.3) ohne Code-Änderung geprüft: `install.sh install`, `install.sh scan` (Standard-PHP und ein zusätzlicher Eintrag, je FPM und CLI), Admin-Seite ohne PHP-Meldung, Website-Formular im Browser als Admin und als Kunde („PHP 8.3 (8.3.6)“, Standard-PHP am Ende, keine JavaScript-Fehler). Der Template-Hook `field_server_php_id` ist in 3.3.3p2 unverändert vorhanden.

## Unit-Tests

`php phpversions/tests/run_tests.php` (ohne ISPConfig und ohne PHP-FPM, 55 Prüfungen, etwa sechs Sekunden). Kleine Skripte in einem temporären Ordner stehen für die PHP-Binaries:

- **Ein Binary:** Version und SAPI aus der Ausgabe von `-n -v`, auch mit Zusätzen wie `8.1.2-1ubuntu2.22`. Aufruf ohne Shell und mit fester Umgebung, nur absolute Pfade ohne `..`, einmal je Lauf. Ein hängendes Binary wird nach fünf Sekunden beendet.
- **Suche nach PHP-FPM:** Dienstnamen von Debian/Ubuntu und Remi, selbst kompilierte Versionen oberhalb des ini-Ordners, SysV-Skript (das Binary, nicht PID-Datei, Konfiguration oder Socket).
- **Ganzer Server:** Standard-PHP und weitere Einträge; gemeldet werden nur aktive Einträge ohne erkannte Version.
- **Panel:** Aus den Daten der Server kommen nur saubere Versionsnummern durch, Einstellungen nur mit bekannten Werten. Kunden und Reseller sehen im Website-Formular nur die Einträge, die sie auch wählen können, und keine Pfade des Servers.

Gegengeprüft mit zwölf absichtlich eingebauten Fehlern. Elf lassen Prüfungen scheitern; der zwölfte (Kunden-IDs in der Abfrage nicht mehr in Zahlen gewandelt) ändert nichts, weil die IDs schon beim Einsammeln gewandelt werden.

## Bekannte Grenzen

- Angezeigt wird die Version des **installierten Binaries**. Nach einem Paket-Update läuft ein PHP-FPM-Dienst, der noch nicht neu gestartet wurde, kurz mit der alten Version. Debian/Ubuntu starten FPM beim Update selbst neu.
- Die Remote-API umgeht das Formular, dort gibt es keine Beschriftung (nur die IDs).

## Dateien

| Datei | Ziel | Zweck |
|---|---|---|
| `lib/phpversions_detect.inc.php` | `server/lib/classes/` | Erkennung, schreibt `monitor_data` |
| `server/100-phpversions.inc.php` | `server/lib/classes/cron.d/` | Cronjob alle 5 Minuten |
| `server/phpversions_plugin.inc.php` | `server/plugins-available/` + Symlink in `plugins-enabled/` | Erkennung bei Änderung von PHP-Einträgen und auf Anforderung |
| `interface/lib/phpversions.inc.php` | `interface/lib/classes/` | Daten und Einstellungen für das Panel |
| `interface/plugins/phpversions_interface_plugin.inc.php`, `phpversions_interface.js` | `interface/lib/plugins/` | Template-Hook im Website-Formular |
| `interface/admin/phpversions.php`, `templates/phpversions.htm`, `lang/*_phpversions.lng` | `interface/web/admin/…` | Admin-Seite (de/en) |
| `interface/admin/phpversions.menu.php` | `interface/web/admin/lib/menu.d/` | Menüpunkt |
| `install/installer.php`, `file.list`, `cli.php` | – | Installer-Klasse, Server-Dateiliste, Kommandozeile für `install.sh` |
