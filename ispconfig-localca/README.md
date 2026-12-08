# ISPConfig-Extension „localca“: eigene Zertifizierungsstelle für lokale Websites

> Teil der Sammlung [ispconfig-extensions](../README.md) · Version **1.0.1** · [Änderungen](../CHANGELOG.md)

**Kurz gesagt:** Websites, die nur im lokalen Netz erreichbar sind, bekommen kein Let's-Encrypt-Zertifikat. Diese Extension richtet eine eigene Zertifizierungsstelle (CA) ein: Das CA-Zertifikat wird einmal auf den Geräten installiert, danach stellt ISPConfig für jede lokale Website ein gültiges HTTPS-Zertifikat aus und verlängert es selbst.

| | |
|---|---|
| **Braucht** | ISPConfig 3.3.2 oder neuer; PHP-CLI mit OpenSSL, `rsync`, `update-ca-certificates` (Debian/Ubuntu) oder `update-ca-trust` (RHEL) |
| **Installieren auf** | jedem Server, Master zuerst |
| **Im Panel** | *System → Lokale CA* und *System → Lokale Zertifikate*, nur für den Admin |
| **Getestet mit** | ISPConfig 3.3.2p1 und 3.3.3p2 auf Ubuntu 24.04 (nginx 1.24, PHP 8.3, MariaDB 10.11, OpenSSL 3.0), Einzelserver. Was genau geprüft ist, steht unter „Getestet“ |

Eigene Zertifizierungsstelle (CA) für Websites, die nur im lokalen Netz erreichbar sind und deshalb kein Let's-Encrypt-Zertifikat bekommen. Das CA-Zertifikat wird **einmal** auf den Clients installiert. Danach laufen alle lokalen Websites über HTTPS ohne Warnung, und Browser-Eigenheiten mit reinem HTTP fallen weg (HTTPS-First, HSTS, Secure-Cookies, Web-Crypto bei Vaultwarden, Mixed Content).

Gebaut als ISPConfig-3.3-Extension (Extension-Framework, Datalog, `menu.d`, Cron).

## Ablauf

1. **System → Lokale CA → CA erstellen**: Name, Gültigkeit (Standard 10 Jahre) und **erlaubte Domains**. Vorgeschlagen werden die Domains der vorhandenen Websites (z. B. `firma.test`, `lan`). Der Master-Server erstellt die CA innerhalb einer Minute.
2. **CA-Zertifikat herunterladen** (`.crt`, für Windows/Android auch `.cer`) und auf den Clients installieren. Die Anleitung steht auf der Seite: Windows einzeln oder per PowerShell bzw. Gruppenrichtlinie, Firefox, macOS, Linux, iOS, Android. Vorher den Fingerabdruck vergleichen; Windows zeigt SHA-1, die Seite zeigt SHA-1 und SHA-256.
3. **System → Lokale Zertifikate**: Liste aller Websites mit SSL-Status (kein SSL, lokale CA mit Ablaufdatum, Let's Encrypt, eigenes Zertifikat, wird ausgestellt, Fehler) und den Namen, die ins Zertifikat kommen.
   - **Ausstellen** bzw. **Für alle Websites ohne SSL ausstellen**, wahlweise mit „HTTP auf HTTPS umleiten“.
   - **Neu ausstellen**, **Entfernen** (schaltet SSL der Website ab), Weiterleitung **ein/aus**.
   - Websites mit Let's Encrypt oder eigenem Zertifikat lassen sich nach Rückfrage auf die lokale CA umstellen.
4. Der Master-Server signiert das Zertifikat innerhalb einer Minute und übergibt es ISPConfig wie ein **manuell eingetragenes Zertifikat** (Reiter SSL der Website: `ssl_cert`, `ssl_key`, Aktion „Speichern“) über das Datalog. ISPConfig schreibt die Dateien nach `…/ssl/` und erzeugt den HTTPS-vHost, auf jedem Webserver und auch im Multiserver-Betrieb.

Im Zertifikat stehen die Domain der Website, `www.` bzw. `*.` (Auto-Subdomain der Website) sowie alle aktiven **Alias-Domains und Subdomains** mit deren Auto-Subdomain. Namen außerhalb der erlaubten Domains werden weggelassen und in der Liste rot angezeigt.

## Automatik

Der Cronjob `450-localca` läuft jede Minute:

- **Neue Websites** (Einstellung, Standard aus): Websites, die nach dem Einschalten angelegt werden und kein SSL haben, bekommen automatisch ein Zertifikat, wenn ihre Domain erlaubt ist. Das gilt auch für Websites, die über die Remote-API angelegt werden. Wahlweise wird dabei auch die HTTPS-Weiterleitung eingeschaltet.
- **Verlängerung**: 30 Tage vor Ablauf (einstellbar) wird ein neues Zertifikat ausgestellt. Gültigkeit Standard 397 Tage, höchstens 825; Apple-Geräte lehnen längere ab, auch von eigenen CAs.
- **Domains geändert** (Alias- oder Subdomain hinzugefügt bzw. entfernt, Auto-Subdomain geändert): Das Zertifikat wird mit den neuen Namen neu ausgestellt.
- **Übernommen**: Schaltet jemand für die Website Let's Encrypt ein, trägt ein eigenes Zertifikat ein oder schaltet SSL ab, erkennt die Extension das am Fingerabdruck und lässt die Website ab da in Ruhe.
- **Website gelöscht**: Der Eintrag verschwindet.
- **Vertrauensspeicher der Server** (Einstellung, Standard an): Die aktive CA wird auf **jedem** ISPConfig-Server in den System-Vertrauensspeicher eingetragen (`/usr/local/share/ca-certificates` + `update-ca-certificates`, bzw. `update-ca-trust` auf RHEL). So können PHP/curl der Apps (Shopware, Nextcloud, WordPress-Loopback, Matomo) ihre eigene HTTPS-Adresse aufrufen.

## Sicherheit

| Maßnahme | Umsetzung |
|---|---|
| CA-Schlüssel | RSA 3072, nur auf dem Master-Server in `/var/lib/ispconfig-localca/ca-<ID>.key` (root, 0600, Verzeichnis 0700), **nie in der Datenbank**. Das Panel (Benutzer ispconfig) kommt nicht an ihn heran, es legt nur Aufträge in eine Tabelle |
| Name Constraints | Die CA trägt `nameConstraints = critical, permitted;DNS:<erlaubte Domains>` und schließt alle IP-Adressen aus. Selbst mit gestohlenem CA-Schlüssel lassen sich keine Zertifikate für fremde Domains (Bank, Google …) oder IP-Adressen ausstellen, die ein Client akzeptiert. Getestet mit OpenSSL (permitted/excluded subtree violation) und Chromium |
| CA-Profil | `CA:TRUE, pathlen:0`, nur `keyCertSign, cRLSign`, EKU `serverAuth` |
| Website-Zertifikate | RSA 2048, SHA-256, `CA:FALSE`, `serverAuth`, SAN, zufällige Seriennummer, nie länger gültig als die CA |
| Schlüssel der Websites | Gehen wie bei manuell eingetragenen Zertifikaten über `web_domain.ssl_key` und das Datalog an den Webserver (ISPConfig-Standard) |
| Zugriff | Alle Seiten nur für Administratoren, alle Aktionen mit CSRF-Token; „Neue CA“ nur mit Bestätigung |
| Neue CA | Die alte CA wird deaktiviert, alle Zertifikate werden mit der neuen ausgestellt, der alte Schlüssel wird gelöscht. Die alte CA danach von den Clients entfernen |
| Sperrung | Es gibt keine Sperrlisten (CRL/OCSP). Gelangt der Schlüssel einer Website in falsche Hände: neu ausstellen. Beim CA-Schlüssel: neue CA erstellen und die alte auf den Clients entfernen |

## Installation

Voraussetzungen: ISPConfig **3.3.2 oder neuer**, PHP-CLI mit OpenSSL, `rsync`, `update-ca-certificates` (Debian/Ubuntu) oder `update-ca-trust` (RHEL).

```bash
git clone https://github.com/syntehh/ispconfig-extensions.git
cd ispconfig-extensions/ispconfig-localca
./install.sh install      # als root; auf JEDEM Server, Master zuerst
```

Danach aus ISPConfig ab- und wieder anmelden. Die Menüpunkte **Lokale CA** und **Lokale Zertifikate** stehen im Modul **System**.

- Update: `git pull` im Repository, dann `./install.sh update` (auf jedem Server).
- Deinstallation: `./install.sh uninstall` (auf jedem Server). Die CA verschwindet aus den Vertrauensspeichern der Server, die Tabellen werden gelöscht, der CA-Schlüssel wird nach `/var/lib/ispconfig-localca.uninstalled-<Datum>` verschoben. Ausgestellte Zertifikate bleiben in den Websites, bis sie ablaufen oder ersetzt werden.

`install.sh` enthält dieselben Workarounds für ISPConfig 3.3.2p1 wie die anderen Extensions: DDL-Rechte nur während der Installation, `LOGLEVEL_INFO`, Master-Grants für die Slave-Benutzer (`localca_ca`, `localca_setting`: SELECT). Zusätzlich trägt es die Formularfelder der CA-Seite in `security/ids.whitelist.custom` ein und hält `server.php`/`cron.php` während des Kopierens an.

## Bestehende Apps auf HTTPS umstellen

Der [App-Installer](../ispconfig-appinstaller/README.md) nimmt automatisch `https://`, wenn die Website beim Installieren schon SSL hat. Deshalb **zuerst das Zertifikat ausstellen, dann die App installieren**.

Bereits installierte Apps kennen noch ihre `http://`-Adresse:

- **Shopware**: In `.env.local` `APP_URL=https://…` setzen. In der Administration unter Verkaufskanäle → Storefront → Domains die URL auf `https://` ändern. Danach `bin/console cache:clear` als Website-Benutzer.
- **WordPress**: Einstellungen → Allgemein, beide Adressen auf `https://` ändern.
- **Nextcloud**: `occ config:system:set overwrite.cli.url --value=https://…` und `occ config:system:set overwriteprotocol --value=https`.

„HTTP auf HTTPS umleiten“ erst einschalten, wenn die App auf HTTPS umgestellt ist. Und umgekehrt: Wird das Zertifikat einer Website **entfernt**, auf der eine App mit `https://` läuft, ist die App nicht mehr erreichbar, bis wieder ein Zertifikat da ist.

## Architektur

```
Panel (admin)                                    Master-Server (root, cron.d/450-localca, jede Minute)
 localca/ca.php    ─ localca_setting.ca_request ──> CA erstellen: ca-<ID>.key (0600) + localca_ca (nur Zertifikat)
 localca/certs.php ─ localca_cert (requested) ────> signieren → web_domain ssl_cert/ssl_key/ssl_action=save ─ Datalog ─> Webserver (nginx/apache-Plugin)
                   ─ Entfernen / Weiterleitung ─── web_domain (Datalog, direkt aus dem Panel)
                                                   Verlängern, Domains geändert, übernommen, gelöscht
Alle Server: aktive CA aus localca_ca → System-Vertrauensspeicher
```

| Datei | Zweck |
|---|---|
| `lib/localca_lib.inc.php` | Einstellungen, Name Constraints, Namen einer Website, Fingerabdrücke (Panel und Server) |
| `interface/web/ca.php`, `templates/ca.htm` | CA erstellen/ersetzen, Details, Download, Client-Anleitung, Einstellungen |
| `interface/web/certs.php`, `templates/certs.htm` | Liste der Websites, Ausstellen/Neu ausstellen/Entfernen/Weiterleitung |
| `interface/web/download.php` | CA-Zertifikat als PEM (`.crt`) oder DER (`.cer`) |
| `interface/web/lib/localca_panel.inc.php` | Status, Aufträge, Datalog-Änderungen des Panels |
| `server/lib/localca_server.inc.php` | CA, Signieren, Automatik, Vertrauensspeicher |
| `server/cron/450-localca.inc.php` | Cronjob (jede Minute) |

Tabellen (nur Master-Datenbank): `localca_ca` (Zertifikat, Fingerabdrücke, Constraints, kein Schlüssel), `localca_cert` (ein Eintrag pro Website), `localca_setting`.

## Getestet (End-to-End gegen ISPConfig 3.3.2p1)

- CA erstellen über das Panel. Erweiterungen geprüft (`CA:TRUE pathlen:0`, Name Constraints `permitted DNS` + `excluded IP` v4/v6). CA landet im Vertrauensspeicher (`/etc/ssl/certs/ispconfig-localca-1.pem`).
- Mit dem CA-Schlüssel von Hand signierte Zertifikate für `www.google.com` bzw. eine IP-Adresse werden von OpenSSL abgelehnt (permitted/excluded subtree violation).
- Zertifikat für eine Website ausstellen: nginx-vHost mit `listen 443 ssl`, `curl` und OpenSSL verifizieren ohne Fehler. **Chromium** mit importierter CA lädt die Seite, ohne CA kommt `ERR_CERT_AUTHORITY_INVALID`. HTTP→HTTPS-Weiterleitung 301.
- Neue Website über die Remote-API mit Automatik an: Zertifikat nach etwa einer Minute. Website außerhalb der erlaubten Domains: bleibt ohne SSL, Hinweis in der Liste.
- Alias-Domain hinzugefügt: Neuausstellung mit `alias2.test`/`www.alias2.test`, nginx liefert das neue Zertifikat.
- Ablauf simuliert: verlängert. Eigenes Zertifikat eingetragen: als „übernommen“ erkannt; danach nach Rückfrage wieder auf die lokale CA umgestellt.
- Entfernen: SSL aus, kein 443-vHost mehr, Weiterleitung zurückgesetzt. Weiterleitung ein/aus.
- Website im Panel bearbeitet und gespeichert (Reiter Domain und SSL): Zertifikat bleibt.
- Website gelöscht: Eintrag weg.
- Neue CA mit Bestätigung: alle Zertifikate neu ausgestellt, Vertrauensspeicher gewechselt, alter Schlüssel gelöscht.
- Kunden kommen weder an die Seiten noch an den Download.
- Klicks im echten Browser (Rückfragen, Aktionen), keine JavaScript-Fehler. Download PEM/DER mit korrektem Fingerabdruck.
- App-Installer: WordPress auf einer Website mit lokalem Zertifikat wird mit `https://`-Adresse installiert, Login über HTTPS funktioniert.
- `install.sh uninstall` (Vertrauensspeicher bereinigt, Tabellen weg, Schlüssel archiviert, Zertifikate bleiben aktiv) und Neuinstallation.

Nicht getestet: echtes Multiserver-Setup, Apache, Windows-/macOS-/iOS-Clients (nur OpenSSL und Chromium unter Linux).

### ISPConfig 3.3.3 (1.0.1)

Gegen **ISPConfig 3.3.3p2** (nginx 1.24, PHP 8.3, OpenSSL 3.0, MariaDB 10.11) geprüft: `install.sh install` und `update`, CA über das Panel erstellt (`CA:TRUE, pathlen:0`, Name Constraints `permitted DNS`), CA im Vertrauensspeicher des Servers, Zertifikat für eine Website ausgestellt (nginx-vHost mit `listen 443 ssl`, SAN mit Domain und `www.`, OpenSSL verifiziert die Kette mit „Verify return code: 0“), HTTP→HTTPS-Weiterleitung 301. Nicht erneut geprüft: Verlängerung, Automatik für neue Websites, neue CA, Deinstallation.

Behoben in 1.0.1: `install.sh` entfernte beim Beenden die Sperrdatei `.ispconfig_lock` auch dann, wenn das Skript sie nie gesetzt hatte (z. B. `./install.sh install` auf einem installierten System). Lief in dem Moment `server.php`, konnte der nächste Cron-Lauf eine zweite Instanz daneben starten. Das Skript entfernt jetzt nur noch seine eigene Sperre.

## Unit-Tests

`php localca/tests/run_tests.php` (ohne ISPConfig und ohne OpenSSL-Aufrufe, 53 Prüfungen): DNS-Namen prüfen, erlaubte Domains der CA einlesen, Namen gegen die erlaubten Domains prüfen (`evilfirma.test` passt nicht zu `firma.test`), Namen einer Website sammeln (Domain, `www`, Aliasdomains, Subdomains, Auto-Subdomain `*`), Namensvergleich und Fingerabdruck. Gegengeprüft mit einer Suffix-Prüfung ohne Punkt.

Das Ausstellen der Zertifikate decken die Tests nicht ab; es ist auf dem Testserver geprüft (Abschnitt „Getestet“).

## Bekannte Grenzen

- Die Zertifikate gelten nur auf Geräten, auf denen die CA installiert ist. Für öffentlich erreichbare Websites weiter Let's Encrypt verwenden (in ISPConfig einschalten; die Extension erkennt das und hält sich heraus).
- Docker-Container (Container-Apps) vertrauen der CA nicht automatisch. Nur relevant, wenn ein Container selbst eine lokale HTTPS-Adresse aufruft.
- Nextcloud bringt ein eigenes CA-Bundle mit. Ruft Nextcloud andere lokale HTTPS-Dienste auf, die CA mit `occ security:certificates:import` zusätzlich importieren.
- Erlaubte Domains ändern heißt: neue CA erstellen und auf allen Clients neu installieren.
- Wildcard-Zertifikate nur über die Auto-Subdomain `*` der Website.
