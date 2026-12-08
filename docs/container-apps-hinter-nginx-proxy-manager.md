# Container-Apps hinter dem Nginx Proxy Manager (Beispiel Odoo)

Viele betreiben vor dem ISPConfig-Server einen Nginx Proxy Manager (NPM), der die Zertifikate hält und die Anfragen weiterreicht. Diese Seite zeigt, wie der Eintrag im NPM aussehen muss, damit eine Container-App des [App-Installers](../ispconfig-appinstaller/README.md) dahinter richtig läuft, am Beispiel Odoo.

Stand 16.11.2026. Geprüft auf einem Testserver: Nginx Proxy Manager 2.17.0 vor ISPConfig 3.3.3p2, App-Installer 1.4.0, Odoo 20.0. Kette: Browser → NPM (TLS) → nginx der ISPConfig-Website → Odoo-Container.

## Eintrag im NPM (Proxy Host)

| Feld | Wert |
|---|---|
| Domain Names | dieselbe Domain wie die ISPConfig-Website |
| Scheme | `https` |
| Forward Hostname / IP | Adresse des ISPConfig-Servers, z. B. `192.168.1.31` |
| Forward Port | `443` |
| Websockets Support | an |
| Cache Assets | **aus** |
| Block Common Exploits | an (so getestet) |
| SSL | Zertifikat im NPM, Force SSL an, HTTP/2 an |
| Advanced | `proxy_read_timeout 1200s; proxy_send_timeout 1200s;` |

Keine Custom Location für `/websocket` und kein Ziel auf den Odoo-Port: Die Ports der App hängen auf dem ISPConfig-Server an 127.0.0.1, und den Websocket verteilt der nginx der Website.

## Auf dem ISPConfig-Server

1. Website: SSL einschalten. Ein Zertifikat der lokalen CA (Extension [localca](../ispconfig-localca/README.md)) genügt. Der NPM prüft das Zertifikat des Ziels nicht (im Test selbst signiert).
2. App-Seite im Panel: „Adresse aktualisieren“.
3. Einmal für alle Websites, falls noch nicht vorhanden: `/etc/nginx/conf.d/realip-npm.conf` mit

   ```nginx
   set_real_ip_from 192.168.1.30;    # Adresse des NPM
   real_ip_header X-Real-IP;
   ```

   und `nginx -t && systemctl reload nginx`.

## Warum

- **Scheme `https`:** Der Block des App-Installers setzt `X-Forwarded-Proto` auf das Protokoll, mit dem die Anfrage beim ISPConfig-Server ankommt. Leitet der NPM per `http` auf Port 80 weiter, hält Odoo seine Adresse für `http://…` (gemessen: `web.base.url = http://odoo20.test.local`). Login, Websocket, Upload und PDF gehen trotzdem, aber Links in E-Mails und alles, was Odoo aus der Adresse baut (OAuth, Zahlungsanbieter), zeigen auf `http://`. Mit `https` auf 443: `web.base.url = https://…`. Dasselbe gilt für die anderen Container-Apps.
- **Cache Assets aus:** Die Option speichert alles, was auf `.png`, `.jpg`, `.css`, `.js` usw. endet, 30 Minuten lang und ignoriert dabei `Set-Cookie` und `Cache-Control`. Gemessen: eine private Odoo-Datei unter `/web/content/<ID>/x.png`, einmal angemeldet abgerufen, bekam danach auch ein nicht angemeldeter Besucher (200 statt 404).
- **Timeout:** Der NPM bricht nach 90 s ab (`proxy_read_timeout 90s` in seiner `nginx.conf`); Odoo erlaubt hier 1200 s je Anfrage, etwa für die Installation großer Module. Die Zeile im Reiter Advanced hat der NPM angenommen; ein Abbruch nach 90 s ist nicht nachgestellt.
- **Real-IP:** Ohne die Datei sehen das Log der Website und Odoo für jeden Besucher die Adresse des NPM (gemessen). Odoo bremst Fehlversuche beim Login je Adresse; Fail2ban auf dem ISPConfig-Server bräuchte die echte Adresse ebenfalls. Mit der Datei kommt die Adresse des Besuchers an (gemessen).

## Geprüft über den NPM

Login, Websocket-Handshake (101), PDF-Bericht, Upload mit 5,8 MB, Umleitung von HTTP auf HTTPS am NPM, „Adresse aktualisieren“ im Panel nach dem Einschalten von SSL.

Nicht geprüft: Let's Encrypt im NPM (im Test ein selbst signiertes Zertifikat), HSTS, Access Lists, ein NPM älter als 2.17.

## Es erscheint eine andere Website (z. B. Grafana)

Die Anfrage kommt auf dem ISPConfig-Server an Port 443 an, aber die Odoo-Website hat dort keinen HTTPS-vHost. nginx antwortet dann mit der ersten Website, die auf 443 lauscht, samt deren Zertifikat. Auf dem Testserver nachgestellt: Website ohne SSL auf 443 abgerufen, es kam die Seite einer anderen Website.

Zwei Ursachen:

- **SSL der Website ist nicht aktiv.** Auch ein Haken bei SSL ohne gespeichertes Zertifikat ergibt keinen HTTPS-vHost (nachgestellt: `ssl = y`, vHost lauscht nur auf 80). Abhilfe: System → Lokale Zertifikate → Ausstellen.
- **Die Domain im NPM ist weder Domain noch Aliasdomain der Website.** Dann passt auch auf Port 80 kein vHost.

Prüfen auf dem ISPConfig-Server:

```bash
grep -l 'listen .*443' /etc/nginx/sites-enabled/*.vhost
grep -n 'listen\|server_name' /etc/nginx/sites-enabled/*<domain>*.vhost
curl -sk -o /dev/null -w '%{http_code}\n' --resolve <domain>:443:127.0.0.1 https://<domain>/web/health
```

Die Odoo-Website braucht `listen *:443 ssl` und die Domain in `server_name`; der letzte Befehl liefert dann 200.
