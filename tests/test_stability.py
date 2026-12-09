# Executed from test_awtrix.py (shares A, D, D2, FakeClient ...): stability + firmware updates
import threading as _th
import io as _io2

# --- versions / update info
assert A.parse_version("v1.0.14") == (1, 0, 14) and A.parse_version("0.98") == (0, 98) and A.parse_version("") == ()
rel = {"firmware": {"ng": {"version": "v1.2.0", "url": "u", "assets": {"firmware-awtrix-ng.bin": "x"}}, "awtrix3": {"version": "0.98"}}}
ng_dev = {"id": "a", "firmware": "ng", "model": "TC001"}
assert A.update_info(ng_dev, {"version": "1.0.12"}, rel)["available"] is True
assert A.update_info(ng_dev, {"version": "1.2.0"}, rel)["available"] is False
assert A.update_info(ng_dev, {"version": "2.0.0"}, rel).get("untested") is True
assert A.update_info({"id": "b", "firmware": "awtrix3"}, {"version": "0.98"}, rel)["available"] is False
assert A.update_info(ng_dev, {}, rel)["available"] is False          # unknown version -> no false alarm
assert A.firmware_image({"model": "TC002"}, {}) == "awtrix-ng-tc002.awup"
assert A.firmware_image({"model": "TC002"}, {"updateImage": "firmware-awtrix-ng-s3-quad.bin"}) == "awtrix-ng-tc002.awup", "TC002 only takes .awup"
assert A.firmware_image({"model": "TC001"}, {"updateImage": "usb-awtrix-ng-4mb.bin"}) == "firmware-awtrix-ng.bin", "usb images are no OTA files"
assert A.firmware_image({"model": "TC001"}, {"updateImage": "firmware-awtrix-ng.bin"}) == "firmware-awtrix-ng.bin"

# --- bounded per-device queue (clock offline for a long time)
D3 = A.Daemon(); D3.start_workers = False
dv = {"id": "x", "name": "X"}
for i in range(250):
    D3.enqueue(dv, ("http", dv, "PUT", "/p", str(i)))
q = D3.workers["x"]
assert q.qsize() == 100 and q.get_nowait()[4] == "150", "oldest jobs dropped"
D3.stop_worker("x"); assert "x" not in D3.workers

# --- worker thread: a dead clock must not block another clock
import time as _t
slow_calls = []
def slow_http(dev, method, path, body=None, timeout=5, ip=None, content_type="application/json"):
    if dev["id"] == "dead":
        _t.sleep(1.0)
        return False, 0, "timed out"
    slow_calls.append(dev["id"])
    return True, 200, "{}"
_old_http = A.device_http
A.device_http = slow_http
D4 = A.Daemon(); D4.broker = {"host": "x", "port": 1}
dead = {"id": "dead", "name": "Dead", "firmware": "ng", "ip": "1.1.1.1"}
ok = {"id": "ok", "name": "Ok", "firmware": "ng", "ip": "1.1.1.2"}
for i in range(3):
    D4.enqueue(dead, ("http", dead, "PUT", "/x", "{}"))
D4.enqueue(ok, ("http", ok, "PUT", "/x", "{}"))
_t.sleep(0.4)
assert slow_calls == ["ok"], "healthy clock served while the dead one times out: %r" % slow_calls
D4.stopping = True
A.device_http = _old_http

# --- broken config file must not wipe the clocks
D5 = A.Daemon(); D5.start_workers = False
D5.client = FakeClient(); D5.connected = True; D5.broker = {"host": "x", "port": 1}
before = D5.cfg
open(A.CFG_FILE, "w", encoding="utf-8").write('{"devices": [ kaputt')
D5.cfg_mtime = 0
D5.reload_config()
assert D5.cfg is before and not any(p[1] == "" for p in D5.client.pub), "old config kept, nothing deleted"
json.dump(cfg2, open(A.CFG_FILE, "w", encoding="utf-8"), ensure_ascii=False)

# --- write_state while other threads mutate the state
D5.state_dirty = True
stop = []
def mutate():
    n = 0
    while not stop:
        D5.devstate["alt%d" % (n % 50)] = {"v": n}
        D5.devstate.pop("alt%d" % ((n + 25) % 50), None)
        n += 1
th = _th.Thread(target=mutate); th.start()
for _ in range(200):
    D5.state_dirty = True
    D5.write_state()
stop.append(1); th.join()
json.load(open(A.STATE_FILE, encoding="utf-8"))

# --- main loop survives an exception in one cycle
D6 = A.Daemon(); D6.start_workers = False
D6.client = FakeClient(); D6.connected = True; D6.broker = {"host": "x", "port": 1}
calls = {"n": 0}
def boom():
    calls["n"] += 1
    if calls["n"] == 1:
        raise RuntimeError("simulierter Fehler")
    D6.stopping = True
D6.process_queue = boom
D6.mqtt_start = lambda: None
D6.mqtt_stop = lambda: None
A.signal.signal = lambda *a: None      # run() registers signal handlers - not needed here
assert D6.run() == 0 and calls["n"] == 2

# --- firmware update (NG): download from GitHub release, upload via POST /update
class _Resp:
    def __init__(self, data): self.data = data; self.headers = {}
    def read(self, n=-1): return self.data
    def __enter__(self): return self
    def __exit__(self, *a): return False
fake_bin = b"AWUP" + b"\x00" * (300 * 1024)
def fake_urlopen(req, timeout=0):
    url = req.full_url if hasattr(req, "full_url") else req
    if "api.github.com" in url:
        return _Resp(json.dumps({"tag_name": "v1.2.0", "html_url": "h", "assets": [
            {"name": "firmware-awtrix-ng.bin", "browser_download_url": "https://dl/ng.bin"},
            {"name": "awtrix-ng-tc002.awup", "browser_download_url": "https://dl/tc002.awup"}]}).encode())
    assert url == "https://dl/tc002.awup", url
    return _Resp(fake_bin)
_old_open = A.urllib.request.urlopen
A.urllib.request.urlopen = fake_urlopen
up = []
def fw_http(dev, method, path, body=None, timeout=5, ip=None, content_type="application/json"):
    up.append((method, path, content_type.split(";")[0], len(body or b"")))
    return False, 0, "Connection reset by peer"          # clock reboots before answering
A.device_http = fw_http
cfg_fw = {"topic": "awtrixng", "devices": [{"id": "big", "name": "Groß", "model": "TC002", "firmware": "ng", "transport": "http", "ip": "9.9.9.9"}], "apps": []}
json.dump(cfg_fw, open(A.CFG_FILE, "w", encoding="utf-8"))
if os.path.exists(A.RELEASES_FILE):
    os.remove(A.RELEASES_FILE)
args = types.SimpleNamespace(action="fw-update", dev="big")
res = A.cli_firmware(args)
assert res["ok"] is True, res
assert up and up[-1][:3] == ("POST", "/update", "multipart/form-data") and up[-1][3] > 300 * 1024, up
st = json.load(open(A.fw_status_file("big"), encoding="utf-8"))
assert st["phase"] == "done" and st["ok"] is True, st
# invalid image is refused before anything is sent to the clock
fake_bin = b"<html>" + b"x" * (9 * 1024 * 1024)      # larger than the 8 MiB TC002 limit
up.clear()
assert A.cli_firmware(args)["ok"] is False and not up
A.urllib.request.urlopen = _old_open
print("Stabilität + Updates OK")
