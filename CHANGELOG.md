# Änderungen

Neueste zuerst. Ältere Stände einer Extension stehen in ihrer README unter „Getestet“.

## 08.12.2026: ein gemeinsames Repository

- Alle Projekte liegen in einem Repository, je Projekt ein Ordner.
- READMEs: jede beginnt mit einer Zusammenfassung und einer Tabelle (Voraussetzungen, wo installieren, wo im Panel). Installation aus dem Repository statt aus Paketen.
- `tools/`: `ispc-extensions-status.sh` (installierte Versionen), `ispc-extensions-update.sh` (alles nacheinander einspielen, mit `--only` und `--all`), `run-tests.sh` (alle Unit-Tests).

## 26.11.2026: Unit-Tests überall, container 1.2.1

- **container 1.2.1:** 21 Prüfmuster nahmen einen Zeilenumbruch am Ende eines Werts an. In Compose-Dateien kamen so Namen, Images, Pfade und Ports mit Zeilenumbruch durch die Prüfung; Volume-Ziele durften Steuerzeichen enthalten. Ein Ausbruch war damit nicht möglich, die Folge war ein Ordner mit Zeilenumbruch im Namen oder eine unklare Fehlermeldung von Docker. Behoben.
- **Unit-Tests** für appinstaller, container, dbversions, localca, phpversions, redisinst, webpresets und ispc-migrate. deploy, proxyhosts und sslimport hatten schon welche.

## 16.11.2026: appinstaller 1.4.0

- **Odoo** als Container-App (Community Edition 20.0, 19.0 oder 18.0 mit eigener PostgreSQL 17).
- **Fehler im Monitor behoben:** Er startete auch Container von Apps, deren Installation fehlgeschlagen war oder noch lief. Eine halb eingerichtete App war damit unter der Domain erreichbar.
- „Aktualisieren“ versucht das Laden der Images dreimal (Docker Hub antwortet bei vielen Abrufen mit 429).

## 10.11.2026: Prüfung aller Projekte gegen ISPConfig 3.3.3p2

ISPConfig 3.3.3 sperrt in den nginx-Direktiven einer Website unter anderem `include`, `error_log` und `access_log` und liefert einen Ordner für Menü-Dateien nicht mehr mit. Daraus und aus der Prüfung selbst ergaben sich:

- **proxyhosts 1.0.1:** Der Reiter „Reverse Proxy“ normaler Websites war unter 3.3.3 ohne Fehlermeldung wirkungslos. Behoben; das Update stellt bestehende Websites um. Die Zielsperre erkennt die Ports eigener Container, auch die des App-Installers.
- **ispc-migrate 1.1.0:** Die Nextcloud-Migration brach unter 3.3.3 ab (`include` in den nginx-Regeln). Die Regeln kommen jetzt ohne `include` aus. Klare Meldung bei abgeschalteter Remote-API. Nutzt die Schnipsel von webpresets, wenn die Extension installiert ist.
- **container 1.2.0:** Nach dem Löschen eines Containers blieb die Weiterleitung der Website auf dessen Port stehen; der nächste Container auf diesem Port, auch der eines anderen Kunden, war unter der fremden Domain erreichbar. Die Weiterleitung folgt jetzt dem Container. Sie steht außerdem als Block in den nginx-Direktiven statt als Weiterleitungstyp „proxy“; weitergeleitete Websites behalten damit ihr eigenes Log. Die Port-Vergabe überspringt Ports von appinstaller und dbversions.
- **appinstaller 1.3.0:** nginx-Blöcke ohne `include`. Container-Apps: Weiterleitung als nginx-Direktiven. `install.sh` löscht keine fremde Sperrdatei mehr. Die Port-Vergabe überspringt Ports von container und dbversions.
- **dbversions 1.1.1, webpresets 1.0.1:** Der Menüpunkt unter „System“ fehlte auf einem frisch installierten ISPConfig 3.3.3.
- **localca 1.0.1:** `install.sh` löscht keine fremde Sperrdatei mehr.
- **deploy 1.0.1, sslimport 1.1.1:** `curl_close()` nur noch vor PHP 8.
- **phpversions 1.0.0, redisinst 1.0.2:** unverändert, unter 3.3.3p2 geprüft (redisinst ohne die systemd-Seite).
