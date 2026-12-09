# AWTRIX NG auf Ulanzi TC001 / TC002 flashen – Schritt für Schritt

Die gleiche Anleitung steht interaktiv im Plugin (Reiter **Flashen**). Sie gilt für die **Erstinstallation per USB**.
Läuft auf der Uhr schon AWTRIX NG, kommen Updates ohne Kabel: Plugin → Einstellungen → Updates
(oder im Webinterface der Uhr unter System → Maintenance).

> Das Flashen ersetzt die Ulanzi-Firmware und löscht WLAN-Daten und die Anmeldung der Ulanzi-App.

---

## Ulanzi TC001 (32×8, ESP32)

1. **Vorbereiten**
   - USB-**Daten**kabel (USB-C) – reine Ladekabel erzeugen keinen Anschluss am PC.
   - PC mit Chrome, Edge oder Opera (Weg A) oder esptool (Weg B).
   - Name und Passwort des **2,4-GHz-WLANs** bereithalten.
2. **Firmware auf den LoxBerry laden** – Plugin → Flashen → „Firmware laden“.
   Der LoxBerry holt `usb-awtrix-ng.zip` aus dem neuesten GitHub-Release, prüft die Prüfsumme und entpackt
   die Images `usb-awtrix-ng-4mb/8mb/16mb.bin`.
3. **Uhr anschließen** – mit dem Datenkabel an den **PC** (nicht an den LoxBerry). Windows: im Geräte-Manager
   erscheint unter „Anschlüsse (COM & LPT)“ ein neuer COM-Port; sonst Kabel tauschen bzw. Treiber des
   USB-Seriell-Chips installieren. Andere Programme, die den Port nutzen, schließen.
4. **Weg A – im Browser:** „Neu installieren“ drücken und den Anschluss der Uhr wählen. Das Plugin erkennt Chip
   und Flash-Größe und schreibt das passende Image an Adresse 0x0.
   Der Browser erlaubt USB-Zugriff nur über **https://** (oder localhost). Ist der LoxBerry per http geöffnet,
   zeigt das Plugin stattdessen den [offiziellen Browser-Flasher](https://blueforcer.github.io/awtrix-ng/esp32/getting-started/flashing/)
   an (dort „Fresh install“).
5. **Weg B – Offline-Paket mit esptool** (sichert vorher die Original-Firmware):
   - Plugin → Flashen → „Flash-Paket herunterladen“, ZIP am PC entpacken.
   - esptool: Programm von <https://github.com/espressif/esptool/releases> in den Ordner legen oder `pip install esptool`.
   - Windows `flash_windows.bat`, Linux/macOS `sh flash_linux_mac.sh` – das Skript fragt Port und Flash-Größe,
     sichert auf Wunsch `tc001-original-4mb.bin` und schreibt AWTRIX NG.
   - Von Hand:
     ```
     python -m esptool --port COM5 flash_id
     python -m esptool --chip esp32 --port COM5 --baud 921600 read_flash 0x0 0x400000 tc001-original-4mb.bin
     python -m esptool --chip esp32 --port COM5 --baud 460800 write_flash 0x0 usb-awtrix-ng-4mb.bin
     ```
     Nicht mit 921600 Baud **schreiben** – das bricht bei der TC001 ab.
6. **Ins WLAN bringen** – die Uhr zeigt „AP MODE“ und öffnet nach ca. 15 s das offene WLAN `awtrixng-xxxxxx`.
   Verbinden, Einrichtungsseite (sonst <http://192.168.4.1>) → WLAN + Passwort → Save → Reboot now.
7. **Mit dem LoxBerry verbinden** – Webinterface der Uhr → System → MQTT: Broker-Daten aus Plugin → Uhren
   eintragen (Präfix z. B. `awtrix_kueche`). Plugin → Uhren → „Gefundene Uhren“ → Übernehmen (Modell TC001,
   Firmware AWTRIX NG) → Speichern.
8. **Wenn etwas schiefgeht**
   - Abbruch beim Schreiben: die Uhr startet erst nach einem vollständigen Schreibvorgang wieder – wiederholen.
   - „Unable to verify flash chip connection“: esptool zusätzlich mit `--no-stub`.
   - Original zurück: `python -m esptool --chip esp32 --port COM5 --baud 460800 write_flash 0x0 tc001-original-4mb.bin`

---

## Ulanzi TC002 (52×16, ESP32-S3)

Für die TC002 gibt es keinen Browser-Flasher und kein esptool-Verfahren – nur den offiziellen **TC002 USB-Installer**.

1. **Vorbereiten** – USB-Datenkabel, PC mit Windows 10/11 x64, macOS ab 13.5 oder Linux x64/ARM64, 2,4-GHz-WLAN-Daten.
2. **Installer herunterladen** (Links auch im Plugin):
   [Windows](https://github.com/Blueforcer/awtrix-ng/raw/main/installer/tc002/AWTRIX-NG-TC002-Installer-windows-x64.exe) ·
   [macOS Apple Silicon](https://github.com/Blueforcer/awtrix-ng/raw/main/installer/tc002/AWTRIX-NG-TC002-Installer-macos-arm64.dmg) ·
   [macOS Intel](https://github.com/Blueforcer/awtrix-ng/raw/main/installer/tc002/AWTRIX-NG-TC002-Installer-macos-x64.dmg) ·
   [Linux x64](https://github.com/Blueforcer/awtrix-ng/raw/main/installer/tc002/AWTRIX-NG-TC002-Installer-linux-x64.deb) ·
   [Linux ARM64](https://github.com/Blueforcer/awtrix-ng/raw/main/installer/tc002/AWTRIX-NG-TC002-Installer-linux-arm64.deb)
   - Windows: läuft ohne Installation (WebView2 nötig, in Windows 11 enthalten). Wird die Uhr nicht erkannt:
     im Geräte-Manager prüfen – die USB-Schnittstelle braucht einen kompatiblen WinUSB-Treiber.
   - Linux: das .deb richtet die udev-Regel ein.
3. **Firmware-Datei** `usb-awtrix-ng-tc002.zip` nur bereithalten, falls der Installer danach fragt (Link im Plugin).
4. **Installieren** – Installer öffnen („Ready when you are.“), TC002 anschließen und mit dem Schiebeschalter
   neben USB-C einschalten (war sie an: aus und wieder ein), optional „Home Wi-Fi“ eintragen,
   „Install AWTRIX NG“ drücken. Strom, Kabel und Installer nicht trennen, nicht Reset drücken.
   Danach „Open your clock“. Unterbrochen? „Reconnect & finish installation“.
5. **Ins WLAN bringen / mit dem LoxBerry verbinden** – wie TC001 Schritt 6 und 7 (Modell TC002).
6. **Zurück / Probleme**
   - Ulanzi-App einmalig: ausschalten, Drehknopf gedrückt halten, einschalten, bis die Ulanzi-App erscheint.
   - AWTRIX NG entfernen: Reset-Taste 5 s halten – die gespeicherte Ulanzi-Firmware wird wiederhergestellt.
   - „USB RECOVERY“: aus/ein; sonst Reset 5 s oder neu installieren.

Quelle: offizielle Dokumentation <https://blueforcer.github.io/awtrix-ng> (Stand AWTRIX NG 1.2.3, November 2026).
