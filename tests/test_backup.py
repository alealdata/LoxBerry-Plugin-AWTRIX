# Executed from test_awtrix.py (shares A ...): backup / restore
import re
import zipfile as _zf
import tempfile as _tf
BK = A.BK
assert BK.CONFIGDIR == A.CONFIGDIR and BK.DATADIR == A.DATADIR, "same paths as the daemon"

cfgb = {"topic": "awtrixng", "api_key": "geheim", "devices": [
    {"id": "kueche", "name": "Küche", "model": "TC001", "firmware": "awtrix3", "transport": "http", "ip": "1.2.3.4"},
    {"id": "tot", "name": "Tot", "model": "TC002", "firmware": "ng", "transport": "http", "ip": "1.2.3.5"}],
    "apps": [{"id": "a1", "topic": "x"}]}
json.dump(cfgb, open(A.CFG_FILE, "w", encoding="utf-8"), ensure_ascii=False)
open(os.path.join(A.CONFIGDIR, "mqtt_subscriptions.cfg"), "w").write("awtrixng/#\n")
os.makedirs(os.path.join(A.DATADIR, "icons"), exist_ok=True)
open(os.path.join(A.DATADIR, "icons", "2422.gif"), "wb").write(b"GIF89a-test")
open(os.path.join(A.DATADIR, "icons", "evil.php"), "wb").write(b"<?php")       # never part of a backup

# --- snapshot of the clock settings via HTTP (one clock reachable, one dead)
def snap_http(dev, method, path, body=None, timeout=5, ip=None, content_type="application/json"):
    if dev["id"] == "tot":
        return False, 0, "timed out"
    assert path == "/api/settings", path              # AWTRIX 3 path
    return True, 200, json.dumps({"BRI": 77, "ATIME": 9, "TFORMAT": "%H:%M"})
A.device_http = snap_http
name, data = BK.create("full", A.clock_settings_snapshot)
assert re.fullmatch(BK.TARGET_NAME_RE, name), name
z = _zf.ZipFile(_io2.BytesIO(data))
names = set(z.namelist())
assert {"manifest.json", "config/awtrixng.json", "config/mqtt_subscriptions.cfg", "data/icons/2422.gif", "data/clock_settings/kueche.json"} <= names, names
assert "data/icons/evil.php" not in names and "data/clock_settings/tot.json" not in names
m = json.loads(z.read("manifest.json"))
n_icons = len([f for f in os.listdir(os.path.join(A.DATADIR, "icons")) if f.endswith((".gif", ".jpg"))])
assert m["kind"] == "full" and m["icons"] == n_icons and m["clock_settings"] == ["kueche"] and len(m["clocks"]) == 2, m
name_c, data_c = BK.create("config")
assert not any(n.startswith("data/") for n in _zf.ZipFile(_io2.BytesIO(data_c)).namelist())

# --- restore: change everything, then restore
bpath = os.path.join(_tf.mkdtemp(), name)
open(bpath, "wb").write(data)
json.dump({"devices": [], "apps": []}, open(A.CFG_FILE, "w"))
os.remove(os.path.join(A.DATADIR, "icons", "2422.gif"))
r = BK.restore(bpath, "config")
assert json.load(open(A.CFG_FILE, encoding="utf-8"))["api_key"] == "geheim"
assert not os.path.exists(os.path.join(A.DATADIR, "icons", "2422.gif")), "config restore leaves data alone"
r = BK.restore(bpath, "all")
assert os.path.exists(os.path.join(A.DATADIR, "icons", "2422.gif"))

# --- clock snapshot -> NG names for the form; raw AWTRIX 3 keys pass through when sent back
res = A.cli_backup(types.SimpleNamespace(action="clock-snapshot", dev="kueche", type="", src="", name="", file=""))
assert res["ok"] and res["settings_ng"]["brightness"] == 77 and res["settings_ng"]["appDurationMs"] == 9000, res
assert A.FW.a3_command("settings", {"BRI": 77, "ATIME": 9})[3] == '{"BRI": 77, "ATIME": 9}'
assert A.cli_backup(types.SimpleNamespace(action="clock-snapshot", dev="tot", type="", src="", name="", file=""))["ok"] is False

# --- invalid backups are refused
def mkzip(entries):
    p = os.path.join(_tf.mkdtemp(), "x.zip")
    with _zf.ZipFile(p, "w") as zz:
        for k, v in entries.items():
            zz.writestr(k, v)
    return p
good_manifest = json.dumps({"plugin": "loxberry-awtrixng", "format": 1})
for bad, why in ((mkzip({"manifest.json": good_manifest}), "fehlt"),
                 (mkzip({"manifest.json": json.dumps({"plugin": "loxberry-stellantis"}), "config/awtrixng.json": "{}"}), "gehört nicht"),
                 (mkzip({"manifest.json": good_manifest, "config/awtrixng.json": "{}", "../etc/passwd": "x"}), "Ungültiger Pfad"),
                 (mkzip({"manifest.json": json.dumps({"plugin": "loxberry-awtrixng", "format": 99}), "config/awtrixng.json": "{}"}), "neueren"),
                 (mkzip({"manifest.json": good_manifest, "config/awtrixng.json": '{"devices": "x"}'}), "keine gültige")):
    try:
        BK.inspect(bad)
        raise SystemExit("must fail: " + why)
    except BK.BackupError as e:
        assert why in str(e), (why, e)
open(os.path.join(A.DATADIR, "nozip.zip"), "w").write("kein zip")
try:
    BK.inspect(os.path.join(A.DATADIR, "nozip.zip")); raise SystemExit("must fail")
except BK.BackupError:
    pass

# --- daily auto backup keeps 14
os.makedirs(BK.BACKUP_DIR, exist_ok=True)
for i in range(20):
    open(os.path.join(BK.BACKUP_DIR, "auto_config_200001%02d.zip" % (i + 1)), "wb").write(b"x")
p = BK.auto_backup()
autos = sorted(f for f in os.listdir(BK.BACKUP_DIR) if f.startswith("auto_config_"))
assert p and len(autos) == 14 and autos[-1] == os.path.basename(p), autos
assert BK.auto_backup() is None, "only once a day"
assert any(b["name"] == os.path.basename(p) for b in BK.list_backups())
for bad in ("../x.zip", "download_x.zip", "a/b.zip"):
    try:
        BK.backup_path(bad); raise SystemExit("must fail " + bad)
    except BK.BackupError:
        pass

# --- backup target (a plain local folder in the test)
tdir = _tf.mkdtemp()
t = BK.test_target(tdir)
assert t["path"] == os.path.normpath(tdir)
try:
    BK.validate_target(BK.DATADIR); raise SystemExit("plugin folder must be refused")
except BK.BackupError:
    pass
try:
    BK.validate_target("relativ/pfad"); raise SystemExit("relative path must be refused")
except BK.BackupError:
    pass
tcfg = {"backup_target": tdir, "backup_target_keep": 2, "backup_target_kind": "config"}
for i in range(3):
    BK.copy_to_target(tcfg)
    _t.sleep(1.05)                        # names carry the second
files = [f["name"] for f in BK.target_info(tcfg)["files"]]
assert len(files) == 2, files
assert BK.auto_target(tcfg) is not None and BK.auto_target(tcfg) is None, "daily copy only once"
assert BK.target_backup_path(tcfg, files[0]).startswith(tdir)
A.device_http = _old_http
print("Backup OK")
