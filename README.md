# AWTRIX Manager (LoxBerry-Plugin)

Verwaltet mehrere Ulanzi-Pixeluhren mit **AWTRIX NG** oder **AWTRIX 3 / AWTRIX Light** – auch gemischt.

| Modell | Display | Firmware |
|---|---|---|
| Ulanzi TC001 | 32×8 | AWTRIX NG (`firmware-awtrix-ng.bin`) oder AWTRIX 3 / Light |
| Ulanzi TC002 | 52×16 | AWTRIX NG (ESP32-S3); pro App eigenes Format/Icon für das größere Display |

Intern arbeitet das Plugin mit der AWTRIX-NG-API; für AWTRIX-3-Uhren übersetzt `bin/firmware.py` Befehle, Felder
(`textColor`→`color`, `durationMs`→`duration` …), Einstellungen (`brightness`→`BRI` …) und Statuswerte.
Besonderheit AWTRIX 3: Das Löschen einer App entfernt alle Apps mit gleichem Namensanfang – das Plugin sendet betroffene Apps sofort neu.

## Funktionen
- **Mehrere Uhren**, je Uhr Firmware (NG / AWTRIX 3) und Steuerung (**MQTT** oder **HTTP**), automatische Suche am Broker
- **Apps aus MQTT-Daten**: Topic + optional JSON-Pfad → Format, Dezimalstellen, Faktor/Offset, Werte-Zuordnung, Icon, Farbe,
  Regeln, Fortschrittsbalken, Diagramm, Lebensdauer, Auswahl der Uhren; nach einem Neustart der Uhr automatisch neu gesendet
- **Icons**: LaMetric-Icons per ID oder Suche, eigene Uploads (GIF/JPG/PNG → GIF ohne Transparenz), Bibliothek,
  Übertragung auf die Uhren (NG `POST /api/v1/files`, AWTRIX 3 `POST /edit`); fehlende Icons werden vor dem Senden automatisch geladen
- **Übersicht** mit Live-Bild, Status und Schnellaktionen; **Einstellungen der Uhr** und eingebaute Apps
- **Loxone**: `api.php` (virtueller HTTP-Ausgang) und MQTT `awtrixng/cmd/<id|all>/<aktion>`; Status und Tasten als `awtrixng/<id>/...`

## Backup (Reiter „Backup“)
- **Einstellungen** (Uhren, Apps, Regeln, Plugin-Einstellungen) oder **Komplett** (zusätzlich Icon-Bibliothek und die
  Einstellungen jeder erreichbaren Uhr) als ZIP herunterladen; Wiederherstellen per Upload oder aus der Liste (alles / nur Einstellungen)
- tägliches automatisches Einstellungs-Backup auf dem LoxBerry (die letzten 14 bleiben)
- **Sicherungsziel** PC/NAS (LoxBerry-Netzwerkfreigabe) oder USB-Stick: Schreibtest, Art, Aufbewahrungsanzahl, tägliche Kopie;
  nicht eingehängte Freigaben werden erkannt (nie auf die SD-Karte schreiben)
- Uhr zurückgesetzt? Einstellungen → „Aus Backup laden“ bzw. „Gesicherten Stand komplett zurückspielen“
- Backups enthalten API-Schlüssel und ggf. HTTP-Passwörter – sicher aufbewahren

## Flashen (Reiter „Flashen“, Erstinstallation per USB)
- **TC001:** Firmware-Images des neuesten Releases werden auf dem LoxBerry bereitgestellt (Prüfsumme geprüft);
  Flashen direkt im Browser (Web Serial, esptool-js; nur über https/localhost – sonst Link zum offiziellen Flasher)
  oder Offline-Paket mit esptool-Skripten für Windows/Linux/macOS inkl. Sicherung der Original-Firmware.
- **TC002:** Links zum offiziellen TC002 USB-Installer und Schritt-für-Schritt-Anleitung.
- Anleitung als Dokument: [docs/Flash-Anleitung.md](docs/Flash-Anleitung.md)

## Plattformen
Reine Python-/PHP-/Bash-Lösung ohne kompilierte Teile – läuft auf jeder LoxBerry-Installation (Raspberry Pi armhf/arm64,
x86-VM, Docker). Voraussetzungen: Python ≥ 3.7, `python3-paho-mqtt` (1.x und 2.x), `python3-pil` (nur für PNG-Icons).
- Raspberry Pi: Befehlswarteschlange und Status liegen auf der RAM-Disk (`log/`), die SD-Karte wird nur beim Speichern beschrieben.
- Docker: ohne `pgrep`/`setsid`/`php-curl` lauffähig; startet der Dienst mangels Cron/Boot-Skript nicht, startet ihn die Weboberfläche.
  Die Uhr braucht die IP des Docker-Hosts und den freigegebenen MQTT-Port (die Seite „Uhren“ weist darauf hin).

## Updates
- **Firmware der Uhren:** Das Plugin prüft alle 12 h die GitHub-Releases (AWTRIX NG, AWTRIX 3), zeigt verfügbare Updates an,
  meldet sie an Loxone (`awtrixng/<id>/update`) und installiert sie auf Knopfdruck (NG: Download + `POST /update`, AWTRIX 3: `/api/doupdate`).
  Meldet eine Uhr eine neuere API-Generation als getestet, erscheint ein Hinweis, das Plugin zu aktualisieren.
- **Plugin selbst:** über den LoxBerry-Autoupdate-Mechanismus. Einmalig `.\build.ps1 -RepoUrl https://github.com/<owner>/<repo>`,
  danach `release.cfg` pushen und das ZIP als GitHub-Release `v<version>` hochladen.

## Build und Tests
```powershell
.\build.ps1
```
erzeugt `dist/loxberry-awtrixng-<version>.zip`. Tests: `python tests/test_awtrix.py bin`.
