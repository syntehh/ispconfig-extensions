# tools

Skripte für das ganze Repository. Die ersten beiden laufen als root auf dem ISPConfig-Server, das dritte überall, wo PHP installiert ist.

| Skript | Zweck |
|---|---|
| `ispc-extensions-status.sh` | Zeigt je Paket die installierte Version, die Version im Repository und ob die Extension aktiv ist. Liest nur. |
| `ispc-extensions-update.sh` | Spielt nacheinander ein, was installiert und älter ist als im Repository. Sichert vorher die ISPConfig-Datenbank, hört beim ersten Fehler auf. `-n` zeigt nur den Plan, `--only=a,b` beschränkt auf einzelne Pakete und installiert sie, wenn sie fehlen, `--all` installiert alles Fehlende. |
| `run-tests.sh` | Startet die Unit-Tests aller Projekte und zählt zusammen. Braucht kein ISPConfig, kein Docker und kein root. |
| `lib.sh` | gemeinsame Funktionen der ersten beiden Skripte, wird nicht selbst gestartet |

```bash
bash tools/ispc-extensions-status.sh
bash tools/ispc-extensions-update.sh -n
bash tools/run-tests.sh
```

Beide Server-Skripte nehmen als Quelle das Repository, in dem sie liegen. Ein anderer Ordner lässt sich als Argument angeben; das kann auch ein Ordner mit Paketen sein (`ispconfig-<name>-<Version>.tar.gz`, `ispc-migrate-<Version>.zip`).

Reihenfolge beim Einspielen: proxyhosts, webpresets, localca, sslimport, deploy, dbversions, phpversions, redisinst, container, appinstaller, zuletzt ispc-migrate. proxyhosts steht vorn, weil dessen Update Websites mit Proxy-Locations umstellt, bevor ISPConfig 3.3.3 ihre vHosts das nächste Mal neu schreibt.
