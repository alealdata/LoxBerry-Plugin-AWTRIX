#!/bin/bash
# Backup config + data before the old version gets removed (on the data partition, /tmp may be a RAM disk)
PFOLDER=$3
LBHOME=${5:-$LBHOMEDIR}
SAVE="$LBHOME/data/plugins/.${PFOLDER}_upgrade"
echo "<INFO> Sichere Konfiguration"
LBHOMEDIR="$LBHOME" bash "$LBHOME/bin/plugins/$PFOLDER/awtrix.sh" stop 2>/dev/null
rm -rf "$SAVE"
mkdir -p "$SAVE/config" "$SAVE/data"
cp -a "$LBHOME/config/plugins/$PFOLDER/." "$SAVE/config/" 2>/dev/null
cp -a "$LBHOME/data/plugins/$PFOLDER/." "$SAVE/data/" 2>/dev/null
# downloaded USB firmware is fetched again when needed
rm -rf "$SAVE/data/flash" "$SAVE/data/backups"/download_* 2>/dev/null
echo "<OK> Sicherung abgeschlossen"
exit 0
