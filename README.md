# ispconfig-extensions

Erweiterungen für [ISPConfig](https://www.ispconfig.org/) 3.3: Apps per Klick, Docker-Container, wählbare Datenbank-Versionen, Redis pro Website, Reverse-Proxy-Einträge, Deployments und Zertifikate, alles im ISPConfig-Panel.

*In English: a collection of extensions for the ISPConfig 3.3 hosting control panel (one-click apps, Docker containers per website, selectable database versions, Redis per website, reverse proxy hosts, deployments, certificate import, a local CA) plus a migration tool. The documentation is in German; the panel texts come in German and English.*

Jede Extension ist für sich installierbar und nutzt das Extension-Framework von ISPConfig 3.3.

> **Stand:** privates Projekt, kein Teil von ISPConfig und nicht von dessen Entwicklern geprüft. Getestet auf einem Einzelserver mit Ubuntu 24.04 und nginx. Mehrere Server (Multiserver) und Apache sind nicht getestet. Erst in einer Testumgebung ausprobieren, vorher sichern. Was je Extension geprüft ist und was nicht, steht in ihrer README unter „Getestet“ und „Bekannte Grenzen“.

## Was ist drin

| Ordner | Version | Was es macht | Braucht zusätzlich |
|---|---|---|---|
| [ispconfig-appinstaller](ispconfig-appinstaller/README.md) | 1.4.0 | Apps per Klick installieren: WordPress, Nextcloud, Joomla, Drupal, TYPO3, MediaWiki, Matomo, Shopware 6; als Container n8n, Gitea, Vaultwarden, Grafana, Mattermost, Odoo, RabbitMQ, OpenSearch | Docker CE für die Container-Apps |
| [ispconfig-container](ispconfig-container/README.md) | 1.2.1 | Docker-Container und Docker-Compose-Deployments pro Website, abgesichert und mit Limits je Kunde | Docker CE |
| [ispconfig-dbversions](ispconfig-dbversions/README.md) | 1.1.1 | Datenbank-Version pro Datenbank wählen (MySQL, MariaDB, PostgreSQL); jede solche Datenbank läuft in einem eigenen Container | Docker CE |
| [ispconfig-deploy](ispconfig-deploy/README.md) | 1.0.1 | Websites über das Panel ausliefern: Upload, URL, Git oder API; Releases mit Rollback | `rsync`, `git` |
| [ispconfig-localca](ispconfig-localca/README.md) | 1.0.1 | Eigene Zertifizierungsstelle: HTTPS für Websites, die nur im lokalen Netz erreichbar sind | – |
| [ispconfig-phpversions](ispconfig-phpversions/README.md) | 1.0.0 | Zeigt im Website-Formular die genaue PHP-Version hinter jedem Eintrag, z. B. „PHP 8.3 (8.3.36)“ | – |
| [ispconfig-proxyhosts](ispconfig-proxyhosts/README.md) | 1.0.1 | Reverse-Proxy-Einträge so einfach wie im Nginx Proxy Manager | – |
| [ispconfig-redisinst](ispconfig-redisinst/README.md) | 1.0.2 | Eigene Redis-Instanz pro Website, als systemd-Dienst mit Unix-Socket | `redis-server`, systemd 247+ |
| [ispconfig-sslimport](ispconfig-sslimport/README.md) | 1.1.1 | Eigene Zertifikate per Drag & Drop einspielen, Zertifikatsablage | – |
| [ispconfig-webpresets](ispconfig-webpresets/README.md) | 1.0.1 | Fertige nginx- und PHP-Konfigurationen für Shopware, Nextcloud, WordPress, TYPO3, Magento, Matomo, Laravel/Symfony | – |
| [ispc-migrate](ispc-migrate/README.md) | 1.1.0 | Kommandozeilen-Programm: Shopware 6, Nextcloud oder andere PHP-Apps per SSH auf den ISPConfig-Server umziehen | SSH-Zugang zum Quellserver |
| [tools](tools) | – | Skripte: installierte Versionen anzeigen, alles nacheinander aktualisieren, alle Tests starten | – |

Jede README beginnt mit einer Zusammenfassung in zwei, drei Sätzen und einer kleinen Tabelle: was die Extension braucht, auf welchen Servern sie installiert wird und wo man sie im Panel findet.

## Voraussetzungen

- **ISPConfig 3.3.2 oder neuer.** Erst diese Reihe hat das Extension-Framework. Geprüft ist mit 3.3.2p1 und 3.3.3p2.
- **nginx.** Die meisten Extensions schreiben nginx-Konfiguration. Mit Apache funktionieren einige nur eingeschränkt oder gar nicht; getestet ist Apache nirgends.
- **root-Zugang** zum Server, `git` und PHP auf der Kommandozeile.
- Für appinstaller (Container-Apps), container und dbversions: **Docker CE** mit Compose-Plugin.

## Schnellstart

Auf dem ISPConfig-Server als root:

```bash
git clone https://github.com/syntehh/ispconfig-extensions.git
cd ispconfig-extensions

# eine Extension installieren, hier die nginx-Vorlagen
cd ispconfig-webpresets
./install.sh install
```

Danach im Panel einmal **ab- und wieder anmelden**. ISPConfig lädt Menüs und Plugins nur bei der Anmeldung; vorher ist von der Extension nichts zu sehen.

Mehrere Pakete auf einmal:

```bash
bash tools/ispc-extensions-update.sh --only=webpresets,sslimport,localca    # nur diese
bash tools/ispc-extensions-update.sh --all                                  # alles, was noch fehlt
```

Bei mehreren Servern steht in der README jeder Extension, auf welchen Servern und in welcher Reihenfolge sie installiert wird.

## Aktualisieren und Stand prüfen

```bash
cd ispconfig-extensions
git pull
bash tools/ispc-extensions-status.sh     # zeigt installierte Version und Version im Repository
bash tools/ispc-extensions-update.sh     # zeigt den Plan, fragt nach, spielt ein
```

Das Update-Skript

- aktualisiert nur, was installiert und älter ist als im Repository,
- sichert vorher die ISPConfig-Datenbank nach `/root/ispc-update-<Datum>-<Uhrzeit>/`,
- hört beim ersten Fehler auf und lässt die übrigen Pakete unberührt,
- prüft nach jedem Paket, ob die neue Version wirklich installiert ist.

Mit `-n` zeigt es nur den Plan. Server ohne Zugang zu GitHub: Repository als ZIP herunterladen, auf den Server kopieren, entpacken; die Skripte brauchen kein `git`.

Eine einzelne Extension aktualisiert man in ihrem Ordner mit `./install.sh update`, entfernt wird sie mit `./install.sh uninstall`. Was beim Entfernen bleibt (zum Beispiel Daten der Kunden), steht in der jeweiligen README.

## Gut zu wissen

- **Die Extensions fehlen unter „System → Extension Installer → Installierte Erweiterungen“.** Diese Seite listet nur Extensions aus dem offiziellen Repository von ISPConfig. Selbst installierte erscheinen dort nie, auch wenn sie laufen. Den Stand zeigt `tools/ispc-extensions-status.sh`.
- **Warum ein eigenes `install.sh`?** `ispc extension install` installiert nur Pakete aus dem offiziellen Repository. Die Skripte rufen dieselben Funktionen des Frameworks auf und umgehen dabei drei Fehler von ISPConfig 3.3.2p1 (fehlende Datenbankrechte während der Installation, eine nicht definierte Konstante, Rechte für weitere Server). Einzelheiten stehen zum Beispiel in der [README von container](ispconfig-container/README.md#warum-ein-eigenes-installsh).
- **Funktionen für Kunden hängen an Limits.** Container, Container-Datenbanken und Container-Apps stehen bei neuen Kunden auf 0. Der Admin gibt sie unter *Kunden → Limits* frei; erst dann sieht der Kunde das Menü.
- **Änderungen brauchen bis zu einer Minute.** Wie alles in ISPConfig werden sie vom nächsten Lauf von `server.php` ausgeführt.

## Wie die Teile zusammenspielen

Keine Extension setzt eine andere voraus. Wo zwei installiert sind, arbeiten sie zusammen:

- **appinstaller und ispc-migrate nutzen webpresets.** Gibt es für die App ein Schnipsel (WordPress, Nextcloud, Shopware und andere), wird es der Website zugewiesen. Sonst schreiben beide ihre eigenen nginx-Regeln.
- **container, appinstaller und dbversions teilen sich die Host-Ports.** Jede überspringt Ports, die eine der anderen auf dem Server vergeben hat.
- **proxyhosts kennt die Container.** Kunden dürfen als Ziel eines Proxy-Hosts nur öffentliche Adressen, vom Admin freigegebene Netze und die Ports ihrer eigenen Container und Apps eintragen.
- **localca und sslimport** bringen Zertifikate in die Website; der appinstaller richtet eine App mit `https://` ein, wenn die Website beim Installieren schon ein Zertifikat hat.
- **ispc-migrate legt mit redisinst** eine Redis-Instanz an, wenn die umgezogene App Redis nutzt.

## Begriffe

| Begriff | Bedeutung |
|---|---|
| Panel | die Weboberfläche von ISPConfig |
| Master, Slave | Bei mehreren Servern läuft das Panel auf dem Master; die anderen Server (Slaves) führen aus, was der Master vorgibt. Auf einem Einzelserver ist beides derselbe Rechner |
| Datalog | die Warteschlange, über die das Panel Änderungen an die Server gibt. `server.php` arbeitet sie jede Minute ab |
| vHost | die Konfiguration des Webservers für eine Website |
| Website-Benutzer | der Linux-Benutzer einer Website (`web5`), Gruppe ist der Kunde (`client1`). Container, Redis und Installer laufen unter diesem Benutzer, nicht als root |
| Direktiven-Schnipsel | ein Textbaustein mit nginx-Regeln, den der Admin unter *System → Direktiven-Schnipsel* pflegt und einer Website zuweist |
| Limit | die Obergrenze je Kunde, zum Beispiel „Max. Anzahl an Containern“, zu setzen unter *Kunden → Limits* |
| Remote-API | die Programmierschnittstelle von ISPConfig. ispc-migrate legt darüber Websites und Datenbanken an |

## Tests

Jedes Projekt hat Unit-Tests, die ohne ISPConfig, ohne Docker und ohne root laufen:

```bash
bash tools/run-tests.sh
```

Das sind zusammen über 4000 Prüfungen. Sie decken die Logik ab, an der die Sicherheit hängt: Eingaben prüfen, Compose-Dateien härten, nginx-Blöcke erzeugen, Archive entpacken, Zertifikate und Namen prüfen. Die Tests für redisinst und webpresets laden ihr Ergebnis zusätzlich in ein echtes `redis-server` bzw. `nginx -t`, wenn die Programme installiert sind.

Was Docker, systemd oder ISPConfig selbst braucht (eine App installieren, einen Container starten, eine Migration), decken die Unit-Tests nicht ab. Das ist von Hand und mit Skripten gegen einen Testserver geprüft; jede README führt unter „Getestet“ auf, was gelaufen ist, und nennt, was nicht geprüft wurde.

## Sicherheit

- **Docker ist ein root-Dienst.** container, dbversions und die Container-Apps des appinstallers lassen Container nur gehärtet zu (Website-Benutzer, keine Capabilities, Ports nur auf 127.0.0.1, Speicher- und Prozesslimits, keine frei wählbaren Host-Pfade). Das verhindert die üblichen Ausbrüche, ersetzt aber keine virtuelle Maschine. Wer fremden, nicht vertrauenswürdigen Kunden Container gibt, sollte das wissen.
- **Zugangsdaten** der installierten Apps und Umgebungsvariablen von Containern stehen im Klartext in der ISPConfig-Datenbank, weil die Programme sie im Klartext brauchen. Die READMEs nennen die Stellen unter „Bekannte Grenzen“.

## Weitere Dokumente

- [CHANGELOG.md](CHANGELOG.md): was sich je Version geändert hat.
- [docs/container-apps-hinter-nginx-proxy-manager.md](docs/container-apps-hinter-nginx-proxy-manager.md): Odoo und andere Container-Apps hinter einem vorgeschalteten Nginx Proxy Manager betreiben.

## Lizenz und fremde Komponenten

Für den eigenen Code dieses Repositorys ist noch keine Lizenz festgelegt.

Mitgeliefert werden, jeweils unter ihrer eigenen Lizenz:

- [symfony/yaml](https://github.com/symfony/yaml) 7.4 (MIT) in `ispconfig-container/container/lib/container_yaml/`
- [Adminer](https://www.adminer.org/) 6.1.2 (Apache License 2.0 oder GPL 2) in `ispconfig-dbversions/dbversions/interface/lib/adminer/`

Die Apps, die der appinstaller einrichtet, und die Images der Container kommen bei der Installation von ihren Herstellern und stehen unter deren Lizenzen.
