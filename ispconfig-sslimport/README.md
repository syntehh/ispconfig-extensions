# ISPConfig-Extension „sslimport“: Zertifikate per Drag & Drop einspielen

> Teil der Sammlung [ispconfig-extensions](../README.md) · Version **1.1.1** · [Änderungen](../CHANGELOG.md)

**Kurz gesagt:** Ein gekauftes oder selbst erstelltes Zertifikat in ISPConfig einzutragen heißt sonst: Schlüssel, Zertifikat und Kette von Hand in drei Textfelder kopieren. Mit dieser Extension zieht man die Dateien (PEM, ZIP vom Anbieter, PFX/P12 und andere) in den SSL-Reiter der Website. Sie prüft den Inhalt, sortiert die Kette und füllt die Felder aus.

| | |
|---|---|
| **Braucht** | ISPConfig 3.3.2 oder neuer; PHP mit `openssl` und `zip`; das Kommando `openssl` für ältere PFX-Dateien |
| **Installieren auf** | dem Server mit dem Panel (Master); andere Server brauchen nichts |
| **Im Panel** | Reiter *SSL* einer Website und *Webseiten → SSL-Zertifikate*, für alle, die den SSL-Reiter sehen (Admin, Reseller, Kunden mit SSL-Limit) |
| **Getestet mit** | ISPConfig 3.3.2p1 und 3.3.3p2 auf Ubuntu 24.04 (nginx 1.24, PHP 8.3, MariaDB 10.11), Einzelserver. Was genau geprüft ist, steht unter „Getestet“ |

Eigene SSL-Zertifikate per **Drag & Drop** einspielen statt Schlüssel, Zertifikat und Bundle von Hand in die Textfelder zu kopieren: Im Reiter **SSL** einer Website gibt es oberhalb der Felder ein Import-Feld. Dateien hineinziehen (oder anklicken, oder PEM-Text mit Strg+V einfügen), die Extension erkennt Format und Inhalt, prüft alles, sortiert die Kette, füllt **SSL-Key**, **SSL-Zertifikat** und **SSL-Bundle** aus und stellt **SSL-Aktion** auf „Zertifikat speichern“. Gespeichert wird wie gewohnt mit „Speichern“.

Gebaut als ISPConfig-3.3-Extension (Extension-Framework, Interface-Plugin in `plugin.d`, `js.d`, `menu.d`, Schema-Migration).

## Funktionen

- **Formate:** PEM (`.crt`, `.pem`, `.cer`, `.key`, `.ca-bundle` …), auch alles in einer Datei und in beliebiger Reihenfolge; **ZIP** vom Anbieter (Sectigo, GoGetSSL, PSW …); **PFX/P12** mit Passwort, auch ältere Windows-/IIS-Exporte (RC2/3DES, über den Legacy-Modus von OpenSSL); **PKCS#7** (`.p7b`, PEM oder DER); **DER** (binär oder Base64 ohne Kopfzeile); verschlüsselte Schlüssel (PKCS#8 und `Proc-Type: 4,ENCRYPTED`); CSR. Windows-Zeilenenden und BOM werden bereinigt.
- **Zuordnung:** Unter mehreren Zertifikaten wird das genommen, zu dem der private Schlüssel passt; bei einer Verlängerung mit demselben Schlüssel das neueste. Fremde Zertifikate werden genannt und ignoriert.
- **CSR aus ISPConfig:** Wurde der CSR vorher im Panel erstellt („Zertifikat erstellen“), reicht es, das signierte Zertifikat (plus Bundle) hineinzuziehen. Der Schlüssel im Formular wird verwendet, der CSR bleibt stehen, wenn er zum Zertifikat gehört.
- **Kette:** Zwischenzertifikate werden von der Website zur Root sortiert, Root-Zertifikate kommen nicht ins Bundle (Clients haben sie), unbeteiligte Zertifikate fallen weg. Fehlt ein Zwischenzertifikat, lädt die Extension es über die Adresse im Zertifikat (**AIA**, „CA Issuers“) beim Aussteller nach.
- **Prüfungen:** Schlüssel passt zum Zertifikat; Gültigkeit (abgelaufen = Fehler, bald ablaufend = Hinweis); Kette vollständig und gegen die Root-CAs des Servers vertrauenswürdig; **Domain, www, Aliasdomains, Subdomains** der Website (dieselbe Liste, die ISPConfig bei Let's Encrypt anfragt, bei Auto-Subdomain `*` zusätzlich `*.domain`) vom Zertifikat abgedeckt; Server-Zweck (EKU), schwache Schlüssel/Signaturen, selbst signiert, `acme.invalid`.
- **Anzeige:** Name, Aussteller, Laufzeit mit Resttagen, Schlüsseltyp, Seriennummer, SHA-256, Liste der Prüfungen, Kette und Domain-Abdeckung. Die Dateien erscheinen als Chips mit erkanntem Inhalt und lassen sich einzeln entfernen; Entfernen aller Dateien stellt die Felder wieder her.
- **SSL und Let's Encrypt:** Ist SSL bei der Website aus, bietet das Feld „SSL für diese Website aktivieren“ an (vorausgewählt). Ist Let's Encrypt an, „Let's Encrypt deaktivieren“ (vorausgewählt), sonst bliebe das LE-Zertifikat aktiv. Beides wird mit dem Zertifikat in **einem** Datalog-Eintrag gespeichert.
- **Prüfung beim Speichern:** Auch wenn Werte von Hand eingefügt werden, weist das Formular bei „Zertifikat speichern“ ab: Schlüssel passt nicht, Schlüssel verschlüsselt (würde ISPConfig auf dem Server sonst stillschweigend verwerfen), Fremdes im Zertifikats- oder Bundle-Feld, ungültige Zertifikate, abgelaufenes Zertifikat, `acme.invalid`.
- **Rechte wie im Core:** Admin, Reseller und Kunden, die den SSL-Reiter sehen (Limit „SSL“), für ihre eigenen Websites. Sprachen Deutsch und Englisch.

## Zertifikatsablage und Auswahl (ab 1.1.0)

Ein Zertifikat muss nicht für jede Website neu hochgeladen oder kopiert werden.

- **Webseiten → Websites → SSL-Zertifikate:** Zertifikate einmal ablegen (gleiches Import-Feld, alle Formate) und unter einem Namen speichern; Admin und Reseller wählen den Besitzer (Kunde). Pro Zertifikat: Namen, Aussteller, Laufzeit mit Resttagen, Schlüssel und die zugewiesenen Websites.
  - **Website zuweisen:** Auswahl der eigenen Websites (abgedeckte zuerst), optional „SSL aktivieren“ / „Let's Encrypt deaktivieren“. Das Zertifikat wird per Datalog in die Website geschrieben.
  - **Erneuern:** neues Zertifikat (mit Schlüssel) hineinziehen → „Ersetzen und N Website(s) aktualisieren“. Alle zugewiesenen Websites bekommen das neue Zertifikat; fallen Namen weg, steht das vorher da. Typisch für Wildcard-Zertifikate.
  - **Umbenennen, Löschen** (Websites behalten ihr Zertifikat, werden aber nicht mehr mit erneuert), Verknüpfung einzelner Websites lösen.
- **Im SSL-Reiter** steht über dem Import-Feld eine Auswahl „Gespeichertes Zertifikat auswählen“ mit zwei Gruppen:
  - **Zertifikatsablage:** füllt die Felder; „Mit dem Ablage-Zertifikat verknüpfen“ (vorausgewählt) sorgt dafür, dass Erneuerungen in der Ablage hier automatisch übernommen werden.
  - **Zertifikat einer anderen Website:** einmalige Übernahme von einer eigenen Website, z. B. ein bereits eingespieltes Wildcard. Zertifikate, die auch in der Ablage liegen, erscheinen nur dort.
  - Einträge, die die Domain nicht abdecken, sind markiert; abgelaufene sind gesperrt. Danach dieselbe Prüfung und Anzeige wie beim Hochladen.
- **Beim Hochladen im SSL-Reiter** kann das Zertifikat mit „Zusätzlich in der Zertifikatsablage speichern“ gleich abgelegt und verknüpft werden (Besitzer = Besitzer der Website).
- Eine verknüpfte Website zeigt im SSL-Reiter einen Hinweis mit „Verknüpfung lösen“. Die Verknüpfung endet von selbst, sobald die Website ein anderes Zertifikat bekommt (von Hand, per Import oder Let's Encrypt) oder gelöscht wird; maßgeblich ist der Fingerabdruck des zuletzt geschriebenen Zertifikats.

## So funktioniert es

- Das Interface-Plugin ersetzt beim Laden des Website-Formulars die Vorlage des SSL-Reiters durch eine Hülle, die das Import-Feld enthält und danach die **originale Core-Vorlage** einbindet (auch eine Theme-Anpassung des Reiters bleibt wirksam). Am Core wird nichts geändert.
- Das Plugin hört auf die allgemeinen Formular-Ereignisse und prüft selbst, ob es das Website-Formular ist. Damit erscheint das Feld auch, wenn die Website aus dem Dashboard oder der Suche geöffnet wird (dort ist ein anderes Modul aktiv).
- Die Dateien gehen per AJAX an `sslimport/ajax.php` im Panel, werden dort mit PHP/OpenSSL ausgewertet und **nicht gespeichert**. Die Antwort füllt nur die Felder im Browser; gespeichert wird über das normale Core-Formular mit dessen CSRF-Schutz und Datalog.
- Ein verschlüsselter Schlüssel oder eine PFX-Datei wird mit dem eingegebenen Passwort entschlüsselt und **ohne Passwort** in das Schlüssel-Feld geschrieben, weil nginx und ISPConfig den Schlüssel so brauchen. Das Passwort wird nicht gespeichert und nicht mit dem Formular übertragen.

## Sicherheitsmodell

| Maßnahme | Umsetzung |
|---|---|
| Wer darf | Endpunkt nur für angemeldete Benutzer mit Modul „Webseiten“, Website per `getAuthSQL('u')` (Schreibrecht), Kunden nur mit Limit „SSL“ |
| CSRF | eigenes Token pro Sitzung im Header `X-SSLImport-Token` (die Einmal-Tokens des Cores passen nicht zu wiederholten Prüfungen); der Endpunkt ändert nichts, gespeichert wird über das Core-Formular |
| Uploads | höchstens 20 Dateien, 1 MB pro Datei bzw. ZIP-Eintrag, 4 MB insgesamt, 200 Zertifikate, 20 Schlüssel; ZIP: höchstens 50 Einträge, tatsächliche Bytes werden gezählt (falsche Größenangaben helfen nicht), keine verschachtelten ZIPs, Dateinamen auf den Basisnamen gekürzt; eine Prüfung pro Sitzung gleichzeitig |
| Rechenaufwand | PFX und verschlüsselte Schlüssel mit mehr als 2 Mio. Schlüsselableitungs-Durchläufen (Wert steht in der Datei, Standard 2048) werden vor dem Entschlüsseln abgewiesen; OpenSSL-CLI mit 15 s Zeitlimit |
| AIA-Download | nur http/https auf Port 80/443, keine Zugangsdaten in der URL, alle aufgelösten Adressen müssen öffentlich sein (privat, Loopback, Link-Local, CGNAT, ULA, Multicast, IPv4-mapped/-compatible, 6to4 mit privater Adresse, Teredo, NAT64 gesperrt), Adressen des Panels und aller ISPConfig-Server immer gesperrt, Adresse per `CURLOPT_RESOLVE` festgenagelt, Weiterleitungen einzeln neu geprüft und mitgezählt, 100 KB, höchstens 4 Abrufe und 15 s pro Prüfung, kein Proxy |
| Prozesse | OpenSSL-CLI (nur für ältere PFX) per `proc_open()` mit Argument-Array, Passwort über stdin, leere Umgebung; temporäre Dateien 0600 im Temp-Verzeichnis des Panels, sofort gelöscht, beim Abbruch der Anfrage per Shutdown-Funktion; ZIP-Archive werden gelöscht, bevor ihr Inhalt ausgewertet wird |
| SSL-/LE-Schalter | nur für Admin, Reseller und Kunden, deren Domain-Reiter beschreibbar ist (gleiche Regel wie im Core-Formular); bei geschütztem Datensatz wird nur das Zertifikat gespeichert |
| Ausgabe | alle Texte aus Dateien und Zertifikaten werden im Browser nur als Text eingesetzt (`textContent`), die Konfiguration im Template ist HTML-maskiert |
| Zertifikatsablage | Datensätze mit den üblichen ISPConfig-Rechten (`sys_userid`/`sys_groupid`, `getAuthSQL`): Kunden sehen nur eigene, Reseller die ihrer Kunden, Admin alle. Zuweisen nur an Websites mit Schreibrecht, Erneuern/Umbenennen nur mit Schreib-, Löschen nur mit Löschrecht am Eintrag; eine Website eines anderen Kunden ist als Quelle gesperrt. Verknüpfen beim Speichern nur, wenn das gespeicherte Zertifikat wirklich das der Ablage ist (Fingerabdruck) |
| PHPIDS | Passwort- und PEM-Felder des Endpunkts sowie die SSL-Felder des Website-Formulars stehen in einem markierten Block in `ids.whitelist.custom`; legt die Extension die Datei an, entfernt die Deinstallation sie wieder, solange sie nur die Standardliste enthält |
| Installation | Dateien unter `/usr/local/ispconfig/extensions/sslimport` gehören root (root führt Installer und CLI-Helfer aus), nur die Kopien im Panel gehören `ispconfig` |

## Einstellungen

Optional, Datei `/usr/local/ispconfig/interface/lib/sslimport.conf.php` (bleibt bei Updates erhalten):

```php
<?php
return array(
	'aia_enabled' => true,        // fehlende Zwischenzertifikate beim Aussteller nachladen
	'aia_allow_private' => false, // AIA auch von privaten Adressen (interne CA im LAN)
	'aia_ports' => array(80, 443),
	'max_files' => 20,
	'max_file_bytes' => 1048576,
	'expire_warn_days' => 14,     // ab wann „läuft bald ab“ angezeigt wird
);
```

Der Vertrauenstest nutzt die Root-CAs des Servers (`/etc/ssl/certs/ca-certificates.crt`). Eine interne Root-CA dort eintragen (`/usr/local/share/ca-certificates/` + `update-ca-certificates`), dann gilt ihre Kette als vertrauenswürdig.

## Installation

Voraussetzungen: ISPConfig **3.3.2 oder neuer**, PHP mit `openssl` und `zip` (Standard), `openssl`-Kommando für ältere PFX-Dateien.

```bash
git clone https://github.com/syntehh/ispconfig-extensions.git
cd ispconfig-extensions/ispconfig-sslimport
./install.sh install      # als root; auf dem Server mit dem Panel (Master)
```

Slaves brauchen nichts: Zertifikate gehen wie bisher über das Datalog an den Webserver der Website. Danach aus ISPConfig **ab- und wieder anmelden** (Plugin-Cache der Sitzung).

- Update: `git pull` im Repository, dann `./install.sh update`. Von 1.0.0 auf 1.1.0 legt die Migration `upd_0001` die Tabellen der Zertifikatsablage an.
- Deinstallation: `./install.sh uninstall` – entfernt Panel-Dateien, den IDS-Block und die **Zertifikatsablage** (Tabellen). Eingespielte Zertifikate der Websites bleiben unverändert; der SSL-Reiter sieht danach wieder aus wie im Core.
- Aktivieren/Deaktivieren auch über **System → Extensions**.

`install.sh` ruft dieselben Framework-Funktionen auf wie `ispc extension install` (`install_extension`, `run_sql_migrations`, `enable_files`, `scan_extensions`), braucht aber kein Paket aus repo.ispconfig.com. Workarounds für ISPConfig 3.3.2p1 wie bei den anderen Extensions: `LOGLEVEL_INFO` wird vorher definiert; der ISPConfig-DB-Benutzer bekommt für die Dauer der Installation `CREATE, ALTER, DROP, INDEX` (MySQL-Root aus `mysql_clientdb.conf` bzw. Socket) und verliert sie danach wieder, auch bei Abbruch. Die Tabellen liegen nur in der Master-Datenbank und werden nur vom Panel gelesen, Master-Grants für Slaves sind nicht nötig.

## Bedienung

1. **Webseiten → Webseite → Website öffnen → Reiter SSL.**
2. Dateien in das Feld „Zertifikat importieren“ ziehen. Typisch:
   - ZIP des Anbieters + privater Schlüssel (`.key`), oder
   - eine PFX/P12-Datei, Passwort eingeben und „Prüfen“ (oder Enter), oder
   - nur das signierte Zertifikat (+ `.ca-bundle`), wenn der CSR vorher in ISPConfig erstellt wurde.
3. Ergebnis ansehen: grün = in Ordnung, gelb = Hinweis (z. B. Aliasdomain nicht abgedeckt), rot = Fehler (Felder werden dann nicht ausgefüllt).
4. „Speichern“. ISPConfig schreibt die Dateien beim nächsten `server.php`-Lauf (≤ 1 Minute) und lädt nginx neu.

## Architektur

```
Panel                                                         Server (Webserver der Website)
 sites/web_vhost_domain_edit.php
   ├─ sslimport_ui_plugin: on_after_formdef → Vorlage des SSL-Reiters = Hülle + Core-Vorlage
   │                       on_after_onShowEnd → Konfiguration (Token, Status SSL/LE, Texte)
   ├─ Browser: js/js.d/sslimport.js ── POST Dateien ──> sslimport/ajax.php (prüft, speichert nichts)
   │                                <── JSON: Schlüssel, Zertifikat, Bundle, Prüfungen
   └─ Speichern (Core-Formular)
        sslimport_ui_plugin: on_before_update → Prüfung der Felder
                             on_after_update  → ssl = y / ssl_letsencrypt = n (optional),
                                                Verknüpfung mit der Ablage setzen/lösen, Ablage-Eintrag anlegen
 sslimport/store.php (Webseiten → SSL-Zertifikate) ── ajax.php store_* ──> sslimport_cert / sslimport_assign
   Zuweisen / Erneuern ─ datalogUpdate(web_domain: ssl_cert, ssl_key, ssl_bundle, ssl_action=save)
        Core: sys_datalog ───────────────────────────────────────────> nginx_plugin (Core): schreibt
                                                                         <domain>.key/.crt, lädt nginx
```

| Datei | Zweck |
|---|---|
| `sslimport/lib/sslimport_cert.inc.php` | Auswertung: Formate, Schlüssel-Zuordnung, Kette, AIA, Prüfungen, Feldprüfung beim Speichern (reines PHP, ohne ISPConfig) |
| `sslimport/interface/module/ajax.php` | Endpunkt für Import-Feld, Auswahl und Ablage |
| `sslimport/interface/module/store.php`, `templates/store.htm` | Seite „SSL-Zertifikate“ |
| `sslimport/interface/module/lib/sslimport_store.inc.php` | Ablage: Rechte, Besitzer, Anlegen, Erneuern mit Weitergabe, Zuweisen, Verknüpfung, Auswahlliste |
| `sslimport/interface/menu/sslimport.menu.php` | Menüpunkt (→ `sites/lib/menu.d/`) |
| `sslimport/install/install_master.sql`, `incremental/upd_0001_master.sql`, `uninstall_master.sql` | Tabellen `sslimport_cert`, `sslimport_assign` |
| `sslimport/interface/module/lib/sslimport_panel.inc.php` | Rechte, Domains der Website, Token, Texte, Einstellungen |
| `sslimport/interface/module/lib/lang/{de,en}_sslimport.lng` | Texte |
| `sslimport/interface/module/css/sslimport.css` | Darstellung |
| `sslimport/interface/js/sslimport.js` | Drop-Zone, Einfügen, Anzeige, Felder füllen (→ `js/js.d/`) |
| `sslimport/interface/plugin/sslimport_ui_plugin.inc.php` | Interface-Plugin (→ `sites/lib/plugin.d/`) |
| `sslimport/interface/templates/sslimport_web_vhost_domain_ssl.htm` | Hülle um die Core-Vorlage des SSL-Reiters |
| `sslimport/install/*` | Installer-Klasse, `file.list`, CLI-Helfer für `install.sh` |
| `sslimport/tests/run_tests.php` | Unit-Tests mit erzeugter Test-PKI |

## Getestet (End-to-End gegen ISPConfig 3.3.2p1)

**Bibliothek:** 136 Unit-Tests mit einer erzeugten Test-PKI (Root, Zwischen-CAs in zwei Ebenen, RSA und ECDSA): getrennte PEM-Dateien, alles in einer Datei, falsche Reihenfolge mit Root, zwei Zwischenzertifikate gemischt, DER (Zertifikat, Schlüssel, Zwischenzertifikat), Base64 ohne Kopfzeile, CRLF + BOM, traditioneller RSA-Schlüssel, PFX modern/Legacy (RC2)/ohne Passwort/falsches Passwort/abgeschnitten, verschlüsselter PKCS#8-Schlüssel (PEM und DER) und `Proc-Type`-Schlüssel, P7B (PEM und DER), Anbieter-ZIP mit `__MACOSX` und fremden Dateien, verschachteltes ZIP, ZIP mit 3-MB-Eintrag, kaputtes ZIP, Schlüssel aus dem Formular, CSR aus dem Formular (passend/alt), falscher Schlüssel, fehlender Schlüssel, verlängertes Zertifikat mit gleichem Schlüssel, fremdes Zertifikat, nur CA-Zertifikate, abgelaufen, bald ablaufend, selbst signiert, nur Client-Auth, RSA 1024, `acme.invalid`, Domain-Abdeckung (Wildcard-Regeln nach RFC 6125), AIA (nachgeladen, Unsinn als Antwort, abgeschaltet), SSRF-Sperren für 23 Adressformen, fremde Ports und eigene Server-Adressen, PFX/Schlüssel mit 2,5 Mio. Durchläufen, gesperrte PFX neben vollständigem PEM-Paar, Vorrang des Paars für die Website-Domain, Obergrenze der Zertifikate, keine Temp-Dateien nach der Prüfung, Feldprüfung beim Speichern.

**Zertifikatsablage (1.1.0), 50 Prüfungen im Browser:**
- Menüpunkt, Wildcard-Zertifikat als Kunde in die Ablage gelegt (Besitzer = Kunde), einer Website ohne SSL zugewiesen → SSL an, nginx liefert das Wildcard aus.
- SSL-Reiter: Ablage-Eintrag und Zertifikat einer anderen Website angeboten (keine doppelten, keine fremden Kunden), Auswahl füllt die Felder, Verknüpfung gesetzt, Hinweis im Reiter.
- Erneuern in der Ablage: beide verknüpften Websites per Datalog aktualisiert, nginx liefert auf beiden das neue Zertifikat.
- Eigenes Zertifikat auf einer verknüpften Website löst die Verknüpfung; „in Ablage speichern“ beim Hochladen legt an und verknüpft; Übernahme von einer anderen Website mit Hinweis „gilt nicht für diese Domain“.
- Zweiter Kunde: sieht nichts vom ersten; Zuweisen, Ziele, Quelle (Ablage/Website), Löschen, Ersetzen und Verknüpfung lösen fremder Einträge werden abgewiesen.
- Admin sieht alle Einträge mit Besitzer; Löschen entfernt Eintrag und Verknüpfungen, die Websites behalten ihre Zertifikate.
- Update 1.0.0 → 1.1.0 (Migration, DDL-Rechte danach wieder entzogen), Deinstallation (Tabellen weg) und Neuinstallation (Schema-Version 1).

**Panel im Browser (Playwright, ohne JS-Fehler und ohne PHP-Warnungen der Extension), 65 Prüfungen (Import, nach 1.1.0 erneut bestanden):**
- Kunde: Anbieter-ZIP + Schlüssel per echtem Drag & Drop → Felder gefüllt, „SSL aktivieren“ angeboten; Speichern → `server.php` schreibt die Dateien, nginx liefert Zertifikat + Zwischenzertifikat aus, `openssl s_client` verifiziert die Kette.
- Kunde: Legacy-PFX → Passwortabfrage, falsches Passwort markiert, richtiges übernommen; Website mit Let's Encrypt: LE wird mit dem Zertifikat in einem Datalog-Eintrag abgeschaltet, nginx liefert das eigene Zertifikat.
- Admin: CSR in ISPConfig erstellt, extern signiert, nur Zertifikat + Bundle hineingezogen → Schlüssel aus dem Formular, CSR bleibt, Auslieferung verifiziert.
- Fehlerfälle: falscher Schlüssel (Felder bleiben unverändert, Optionen gesperrt), Korrektur durch Entfernen/Ergänzen, Entfernen aller Dateien stellt die Felder wieder her, eingefügter PEM-Text (Strg+V).
- Prüfung beim Speichern: von Hand eingefügter falscher bzw. verschlüsselter Schlüssel wird abgewiesen, kein Datalog-Eintrag.
- Endpunkt: falsches Token 403, fremde/unbekannte Website 403, GET 405, Kunde ohne SSL-Limit 403; Formular aus dem Dashboard geöffnet zeigt das Feld ebenfalls.
- AIA aus dem Panel heraus (mit `aia_allow_private` und Port-Freigabe), Sperre privater Adressen ohne diese Einstellung (kein Request erreicht den Server), vertrauenswürdige Kette nach Aufnahme der Test-Root in den System-Store, englische Oberfläche.
- Geschützter Datensatz: Kunde sieht keinen SSL-Schalter, ein gefälschtes Formularfeld wird ignoriert, das Zertifikat wird trotzdem gespeichert.
- Installation, Update, Deinstallation (Core-Reiter funktioniert danach unverändert, Speichern ohne Fehler, angelegte `ids.whitelist.custom` wieder entfernt), Neuinstallation; mit aktivem PHPIDS für Kunden.

**Unabhängige Sicherheitsprüfung** des Codes (Rechte, CSRF, XSS, SSRF, DoS, Temp-Dateien, Installer): keine kritischen Funde. Behoben wurden vor der Auslieferung: Installer-Dateien gehörten dem Panel-Benutzer, obwohl root sie ausführt; ein Kunde mit schreibgeschütztem Domain-Reiter hätte über das Import-Feld SSL/LE umschalten können; AIA durfte beliebige Ports und die eigenen Server-Adressen erreichen; fehlende Grenzen für Schlüsselableitungs-Durchläufe, CLI-Laufzeit und Zertifikatsanzahl; ZIP mit Klartext-Schlüssel konnte bei Abbruch im Temp-Verzeichnis bleiben; weitere IPv6-Sonderbereiche; `TRUSTED CERTIFICATE` wurde beim Speichern angenommen. Danach liefen alle Tests erneut fehlerfrei.

Nicht getestet: echtes Multiserver-Setup, Apache-Webserver (die Extension ändert nur das Panel; das Schreiben der Dateien macht der Core-Plugin wie bisher), andere Themes als „default“.

### ISPConfig 3.3.3 (1.1.1)

Gegen **ISPConfig 3.3.3p2** (nginx 1.24, PHP 8.3, MariaDB 10.11) geprüft: `install.sh install`, 136 Unit-Tests, Seite „SSL-Zertifikate“ ohne PHP-Meldung; als Kunde im SSL-Reiter einer Website Zertifikat, Schlüssel, Zwischenzertifikat und Root hochgeladen (Schlüssel passt, Kette sortiert, Root nicht im Bundle, beide Namen abgedeckt), mit „SSL für diese Website aktivieren“ über das Core-Formular gespeichert (3.3.3 prüft dort Zertifikat, Schlüssel und Bundle jetzt selbst und nimmt die Werte an), nginx liefert Zertifikat und Zwischenzertifikat aus, OpenSSL verifiziert die Kette. Code-Änderung in 1.1.1: `curl_close()` beim AIA-Abruf nur noch vor PHP 8 (seit PHP 8.5 deprecated). Nicht erneut geprüft: Zertifikatsablage, PFX/P7B/ZIP im Panel, AIA-Abruf, Deinstallation.

## Bekannte Grenzen

- Nur der SSL-Reiter von Websites (inkl. Vhost-Subdomains/-Aliasdomains); Mailserver-, Panel- und FTP-Zertifikate des Servers nicht.
- Nach der Installation ist ein erneutes Anmelden nötig (ISPConfig cacht Plugins pro Sitzung).
- Private Schlüssel stehen wie bisher im Klartext in der ISPConfig-Datenbank und im `sys_datalog` – so arbeitet der Core.
- Kein Ablauf-Monitoring per Mail; Resttage stehen beim Import und in der Zertifikatsablage.
- Die Zertifikatsablage speichert private Schlüssel im Klartext in der Master-Datenbank (wie die Websites selbst).
- Eine Website kann nur einem Ablage-Eintrag folgen; Erneuerungen greifen beim nächsten `server.php`-Lauf.
- Die Remote-API umgeht das Interface-Plugin (keine Feldprüfung bei API-Zugriffen).
- Ein abgelaufenes Zertifikat lässt sich nicht speichern, auch nicht vom Admin.
