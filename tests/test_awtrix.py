import json, os, sys, tempfile, types
lb = tempfile.mkdtemp()
os.environ["LBHOMEDIR"] = lb
sys.path.insert(0, sys.argv[1])
import awtrix as A
# point paths to temp LB home
for d in (A.CONFIGDIR, A.DATADIR, A.LOGDIR, A.QUEUE_DIR):
    os.makedirs(d, exist_ok=True)

cfg = {"topic": "awtrixng", "icon_autosync": False, "devices": [
    {"name": "Küche", "model": "TC001", "transport": "mqtt", "prefix": "awtrix_k"},
    {"name": "Büro", "model": "TC002", "transport": "http", "ip": "1.2.3.4"}],
    "apps": [{"label": "Außen", "topic": "lox/temp", "format": "{value} °C", "format_tc002": "Außen {value} °C",
              "decimals": 1, "color": "#FFFFFF", "rules": [{"op": ">", "value": "30", "color": "#FF0000"},
                                                          {"op": "==", "value": "-99", "hide": True}],
              "progress_min": 0, "progress_max": 40, "chart": "line", "chart_interval_s": 0},
             {"label": "Fenster", "topic": "lox/json", "jsonpath": "a.0.state", "map": "0=Zu;1=Offen", "devices": ["kueche"]}]}
json.dump(cfg, open(A.CFG_FILE, "w", encoding="utf-8"), ensure_ascii=False)

c = A.load_config()
assert [d["id"] for d in c["devices"]] == ["kueche", "buero"], c["devices"]
assert [a["id"] for a in c["apps"]] == ["aussen", "fenster"]

# rendering
app = c["apps"][0]
v, n = A.extract_value(app, "31.26")
p = A.build_app_payload(app, v, n, "TC001", [20, 31.26])
assert p["text"] == "31.3 °C" and p["textColor"] == "#FF0000" and p["progress"] == 78 and p["lineChart"] == [20, 31], p
p2 = A.build_app_payload(app, v, n, "TC002")
assert p2["text"] == "Außen 31.3 °C", p2
assert A.build_app_payload(app, *A.extract_value(app, "-99"), "TC001") is None
a2 = c["apps"][1]
v, n = A.extract_value(a2, '{"a":[{"state":1}]}')
assert A.build_app_payload(a2, v, n, "TC001")["text"] == "Offen"
assert A.extract_value(a2, "kein json") == (None, None)
ab = dict(a2, jsonpath="on", map="true=Ein;false=Aus")
assert A.build_app_payload(ab, *A.extract_value(ab, '{"on": true}'), "TC001")["text"] == "Ein"

# http mapping
assert A.http_request_for("apps/pushed/x", "") == ("DELETE", "/api/v1/apps/x", None)
assert A.http_request_for("apps/pushed/x", {"text": "a"})[0:2] == ("PUT", "/api/v1/apps/pushed/x")
assert A.http_request_for("apps/switch", "Time")[2] == '{"name": "Time"}'
assert A.http_request_for("apps/Time/enabled", "false") == ("PUT", "/api/v1/apps/Time/enabled", "false")
assert A.http_request_for("indicators/2", "")[0] == "DELETE"
assert A.http_request_for("settings", {"brightness": 5})[0] == "PATCH"

# daemon with fake MQTT client
class FakeInfo:
    def wait_for_publish(self, *a): pass
class FakeClient:
    def __init__(self): self.pub = []; self.subs = []
    def publish(self, t, p="", qos=0, retain=False): self.pub.append((t, p, retain)); return FakeInfo()
    def subscribe(self, t, qos=0): self.subs.append(t)
    def unsubscribe(self, t): pass
D = A.Daemon(); D.start_workers = False
D.client = FakeClient(); D.connected = True; D.broker = {"host": "x", "port": 1}
D.resubscribe()
assert "lox/temp" in D.subs and "awtrix_k/state/device" in D.subs and "awtrixng/cmd/#" in D.subs
D.dispatch("lox/temp", "22.04", False)
pushed = [x for x in D.client.pub if x[0] == "awtrix_k/cmd/apps/pushed/aussen"]
assert pushed and json.loads(pushed[0][1])["text"] == "22.0 °C", D.client.pub
job = D.workers["buero"].get_nowait()
assert job[0] == "http" and job[1]["id"] == "buero" and job[2:4] == ("PUT", "/api/v1/apps/pushed/aussen") and json.loads(job[4])["text"] == "Außen 22.0 °C", job
# identical value -> no resend
D.dispatch("lox/json", "{\"a\":[{\"state\":0}]}", False); n0 = len(D.client.pub); D.dispatch("lox/json", "{\"a\":[{\"state\":0}]}", False); assert len(D.client.pub) == n0
# plugin command
D.dispatch("awtrixng/cmd/kueche/notify", "Hallo", False)
t, pl, _ = D.client.pub[-1]
assert t == "awtrix_k/cmd/notify" and json.loads(pl) == {"text": "Hallo", "durationMs": 8000}, D.client.pub[-1]
D.dispatch("awtrixng/cmd/all/power", "0", False)
assert D.client.pub[-1][0] == "awtrix_k/cmd/display" and json.loads(D.client.pub[-1][1]) == {"power": False}
D.dispatch("awtrixng/cmd/kueche/brightness", "80.0", False)
assert json.loads(D.client.pub[-1][1]) == {"autoBrightness": False, "brightness": 80}
D.dispatch("awtrixng/cmd/kueche/text/Wetter", "", False)
assert D.client.pub[-1][:2] == ("awtrix_k/cmd/apps/pushed/wetter", "")
D.dispatch("awtrixng/cmd/kueche/indicator/1", "FF0000", False)
assert json.loads(D.client.pub[-1][1]) == {"color": "FF0000"}
# retained command must be ignored
n0 = len(D.client.pub); D.dispatch("awtrixng/cmd/kueche/reboot", "1", True); assert len(D.client.pub) == n0
# device state -> status topics + reboot repush
D.dispatch("awtrix_k/state/device", json.dumps({"uid": "a", "boardType": "awtrixng", "uptimeSeconds": 500, "batteryPercent": 80, "ipAddress": "9.9.9.9"}), True)
assert ("awtrixng/kueche/battery", "80", True) in D.client.pub
D.client.pub.clear()
D.dispatch("awtrix_k/state/device", json.dumps({"uid": "a", "uptimeSeconds": 3}), True)
assert any(x[0] == "awtrix_k/cmd/apps/pushed/aussen" for x in D.client.pub), "repush after reboot"
D.dispatch("awtrix_k/state/buttons/left", "1", False)
assert D.client.pub[-1] == ("awtrixng/kueche/button/left", "1", False)
# discovery
D.dispatch("awtrix_x/state/device", json.dumps({"uid": "b", "boardType": "awtrixng", "soc": "esp32-s3", "ipAddress": "5.5.5.5"}), True)
assert D.discovered["awtrix_x"]["model"] == "TC002"
# queue (api.php)
json.dump({"dev": "kueche", "action": "next", "payload": ""}, open(os.path.join(A.QUEUE_DIR, "1.json"), "w"))
D.process_queue()
assert D.client.pub[-1][0] == "awtrix_k/cmd/apps/next"
# config change: remove app 'aussen' -> deleted on clocks
cfg["apps"] = cfg["apps"][1:]
json.dump(cfg, open(A.CFG_FILE, "w", encoding="utf-8"), ensure_ascii=False)
D.cfg_mtime = 0
D.client.pub.clear()
D.reload_config()
assert ("awtrix_k/cmd/apps/pushed/aussen", "", False) in D.client.pub, D.client.pub
D.state_dirty = True; D.write_state()
assert json.load(open(A.STATE_FILE))["devices"]["kueche"]["batteryPercent"] == 80
exec(open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "test_a3_icons.py"), encoding="utf-8-sig").read())
exec(open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "test_stability.py"), encoding="utf-8-sig").read())
exec(open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "test_backup.py"), encoding="utf-8-sig").read())
exec(open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "test_flash.py"), encoding="utf-8-sig").read())
print("ALL OK")





