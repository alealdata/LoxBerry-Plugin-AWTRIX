# Executed from test_awtrix.py (shares A, D, FakeClient, cfg ...): AWTRIX 3 and icons
import io as _io
FW = A.FW
IC = A.IC

# --- payload translation NG -> AWTRIX 3
p = FW.a3_payload({"text": "Hi", "textColor": "#FF0000", "durationMs": 7500, "lifetimeMs": 60000, "iconMode": "push",
                   "progress": 40, "progressColor": "#00FF00", "lineChart": [1, 2], "scroll": "static",
                   "textAlign": "center", "draw": [["pixel", 1, 2, "#FFF"]], "palette": "Lava", "icon": "2422"})
assert p == {"text": "Hi", "color": "#FF0000", "duration": 8, "lifetime": 60, "pushIcon": 2, "progress": 40,
             "progressC": "#00FF00", "line": [1, 2], "noScroll": True, "center": True,
             "draw": [{"dp": [1, 2, "#FFF"]}], "icon": "2422"}, p
assert FW.a3_payload({"text": [{"text": "a", "color": "#00FF00"}], "textColor": "palette"}) == {"text": [{"t": "a", "c": "00FF00"}], "rainbow": True}
assert FW.a3_settings({"brightness": 80, "appDurationMs": 10000, "volume": 100, "time24h": True}) == {"BRI": 80, "ATIME": 10, "VOL": 30, "TFORMAT": "%H:%M"}
assert FW.a3_settings_to_ng({"BRI": 10, "ATIME": 5, "TFORMAT": "%H:%M:%S"}) == {"brightness": 10, "appDurationMs": 5000, "time24h": True, "timeShowSeconds": True}

# --- commands
assert FW.a3_command("apps/pushed/temp", "") == ("custom/temp", "POST", "/api/custom?name=temp", "")
assert FW.a3_command("display", {"power": False}) == ("power", "POST", "/api/power", '{"power": false}')
assert FW.a3_command("indicators/2", "")[0:3] == ("indicator2", "POST", "/api/indicator2")
assert json.loads(FW.a3_command("indicators/1", {"color": "FF0000", "blinkMs": 500})[3]) == {"color": "FF0000", "blink": 500}
assert FW.a3_command("apps/switch", "Time")[3] == '{"name": "Time"}'
assert FW.a3_command("apps/Time/enabled", "false")[3] == '[{"name": "Time", "show": false}]'
assert FW.a3_command("audio/play", {"rtttl": "x:d=4:c"})[0:2] == ("rtttl", "POST")
assert FW.a3_command("device/sleep", {"durationMs": 120000})[3] == '{"sleep": 120}'
try:
    FW.a3_command("audio/stop", ""); raise SystemExit("audio/stop must fail")
except ValueError:
    pass
assert FW.looks_like_a3_stats({"uid": "awtrix_1", "wifi_signal": -60}) and not FW.looks_like_a3_stats({"uid": "x", "boardType": "awtrixng"})

# --- daemon with an AWTRIX 3 clock (MQTT)
cfg2 = {"topic": "awtrixng", "icon_autosync": False, "devices": [
    {"name": "Alt", "model": "TC001", "firmware": "awtrix3", "transport": "mqtt", "prefix": "awtrix_old"}],
    "apps": [{"id": "temp", "topic": "lox/t", "format": "{value}", "durationMs": 5000},
             {"id": "temp2", "topic": "lox/t2", "format": "{value}", "rules": [{"op": "==", "value": "0", "hide": True}]}]}
json.dump(cfg2, open(A.CFG_FILE, "w", encoding="utf-8"), ensure_ascii=False)
D2 = A.Daemon(); D2.start_workers = False
D2.client = FakeClient(); D2.connected = True; D2.broker = {"host": "x", "port": 1}
D2.resubscribe()
assert "awtrix_old/stats/#" in D2.subs and "+/stats" in D2.subs
D2.dispatch("lox/t", "21", False)
t, pl, _ = D2.client.pub[-1]
assert t == "awtrix_old/custom/temp" and json.loads(pl) == {"text": "21", "duration": 5}, D2.client.pub[-1]
D2.dispatch("lox/t2", "5", False)
D2.client.pub.clear()
# temp2 shown, now app "temp" hidden? -> use rule on temp2 is irrelevant; delete "temp" via config reload
D2.delete_app(D2.cfg["devices"][0], "temp")
assert D2.client.pub[0][:2] == ("awtrix_old/custom/temp", "")
assert D2.client.pub[1][0] == "awtrix_old/custom/temp2", "prefix victim must be re-pushed: %r" % D2.client.pub
# stats / buttons / availability
D2.dispatch("awtrix_old/stats", json.dumps({"bat": 55, "lux": 12, "uptime": 99, "ip_address": "10.0.0.5", "uid": "awtrix_old", "wifi_signal": -50}), False)
assert D2.devstate["alt"]["batteryPercent"] == 55 and D2.devstate["alt"]["ip"] == "10.0.0.5"
assert ("awtrixng/alt/battery", "55", True) in D2.client.pub
D2.dispatch("awtrix_old/stats/buttonSelect", "1", False)
assert D2.client.pub[-1] == ("awtrixng/alt/button/select", "1", False)
D2.dispatch("awtrix_old/stats/device", "offline", False)
assert D2.devstate["alt"]["online"] is False
D2.dispatch("awtrixng/cmd/alt/power", "1", False)
assert D2.client.pub[-1][:2] == ("awtrix_old/power", '{"power": true}')
D2.dispatch("awtrixng/cmd/alt/notify", '{"text":"x","durationMs":3000}', False)
assert json.loads(D2.client.pub[-1][1]) == {"text": "x", "duration": 3}
# discovery of an AWTRIX 3 clock
D2.dispatch("awtrix_new/stats", json.dumps({"uid": "awtrix_new", "wifi_signal": -40, "ip_address": "10.0.0.9", "version": "0.98"}), False)
assert D2.discovered["awtrix_new"]["firmware"] == "awtrix3"

# --- icons: normalisation (needs Pillow if available)
lib = IC.Library(A.DATADIR)
if IC.Image is not None:
    im = IC.Image.new("RGBA", (8, 8), (255, 0, 0, 0)); im.putpixel((1, 1), (0, 255, 0, 255))
    buf = _io.BytesIO(); im.save(buf, "PNG")
    blob, ext, size = IC.normalize(buf.getvalue(), "image/png")
    assert ext == ".gif" and size == (8, 8) and blob[:3] == b"GIF"
    g = IC.Image.open(_io.BytesIO(blob)).convert("RGB")
    assert g.getpixel((0, 0)) == (0, 0, 0) and g.getpixel((1, 1)) == (0, 255, 0), "transparent -> black"
    assert "transparency" not in IC.Image.open(_io.BytesIO(blob)).info
    lib.store("mypng", buf.getvalue(), "image/png", {"source": "upload"})
    assert lib.file("mypng").endswith("mypng.gif")
else:
    print("(Pillow fehlt - Konvertierung nicht getestet)")
gif = b"GIF89a\x08\x00\x08\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff!\xf9\x04\x00\x00\x00\x00\x00,\x00\x00\x00\x00\x08\x00\x08\x00\x00\x02\x07\x84\x8f\xa9\xcb\xed\x0f\x00;"
lib.store("1234", gif, "image/gif", {"source": "lametric"})
assert lib.file("1234").endswith("1234.gif") and any(i["name"] == "1234" for i in lib.list())
body, ct = IC.multipart("image", "ICONS/1234.gif", gif, "image/gif")
assert b'name="image"; filename="ICONS/1234.gif"' in body and ct.startswith("multipart/form-data; boundary=")

# --- daemon icon autosync: upload before sending (HTTP mocked)
calls = []
def fake_http(dev, method, path, body=None, timeout=5, ip=None, content_type="application/json"):
    calls.append((method, path, content_type.split(";")[0]))
    if path.startswith("/list"):
        return True, 200, json.dumps([{"type": "file", "name": "999.gif", "size": "10"}])
    return True, 200, "OK"
A.device_http = fake_http
D2.cfg["icon_autosync"] = True
dev = D2.cfg["devices"][0]; dev["ip"] = "10.0.0.5"
D2.client.pub.clear()
D2.send(dev, "notify", {"text": "a", "icon": "1234"})
assert not D2.client.pub, "must wait for the icon upload"
job = D2.workers["alt"].get_nowait(); assert job[0] == "ensure_send"
D2.ensure_icon(dev, "1234"); D2.send_now(dev, job[2], job[3])
assert ("GET", "/list?dir=/ICONS", "application/json") in calls and ("POST", "/edit", "multipart/form-data") in calls, calls
assert D2.client.pub[-1][0] == "awtrix_old/notify"
calls.clear(); D2.send(dev, "notify", {"text": "b", "icon": "1234"})
assert D2.workers["alt"].empty() and not calls, "icon is known now"
D2.send(dev, "notify", {"text": "c", "icon": "999"}); assert D2.workers["alt"].empty(), "icon already on clock"
# NG upload endpoint
ngdev = dict(dev, firmware="ng")
A.device_icon_upload(ngdev, "1.1.1.1", lib.file("1234"))
assert calls[-1] == ("POST", "/api/v1/files?dir=/ICONS", "multipart/form-data")
print("AWTRIX 3 + Icons OK")


# --- LaMetric gallery list: the API meta lies (page_count=1), paging must go on until 404
import urllib.error as _ue
class _Resp:
    def __init__(self, d): self.d = json.dumps(d).encode()
    def read(self): return self.d
    def __enter__(self): return self
    def __exit__(self, *a): return False
_calls = []
def _fake_open(req, timeout=0):
    import re as _re
    page = int(_re.search(r"page=(\d+)", req.full_url).group(1))
    _calls.append(page)
    if page >= 3:
        raise _ue.HTTPError(req.full_url, 404, "Icons not found", {}, None)
    data = [{"id": page * 10 + k, "title": "Sun %d" % (page * 10 + k), "type": "movie" if k == 1 else "picture"} for k in range(1, 4)]
    return _Resp({"meta": {"total_icon_count": 2000, "page_count": 1}, "data": data})
items = IC.fetch_lametric_list(page_size=3, opener=_fake_open)
assert _calls == [0, 1, 2, 3], _calls
assert [e[0] for e in items] == [1, 2, 3, 11, 12, 13, 21, 22, 23] and items[0] == [1, "Sun 1", True], items
# repeated page -> stop instead of looping
_calls.clear()
items = IC.fetch_lametric_list(page_size=3, opener=lambda req, timeout=0: (_calls.append(1), _Resp({"data": [{"id": 5, "title": "x"}]}))[1])
assert items == [[5, "x", False]] and len(_calls) == 2
# old cache format (plain list from v<=0.6.0) counts as missing; failure falls back to an outdated cache
lib2 = IC.Library(A.DATADIR)
with open(lib2.lametric_cache, "w", encoding="utf-8") as f:
    json.dump([{"id": 1, "title": "old"}], f)
assert lib2._read_cache() == (None, None)
_orig = IC.fetch_lametric_list
IC.fetch_lametric_list = lambda: [[7, "Sonne gelb", False], [8, "Mond", True]]
res, total = lib2.lametric_search("sonne")
assert total == 2 and res[0]["id"] == 7 and res[0]["thumb"].endswith("7_icon_thumb.png"), res
assert lib2.lametric_search("gelb sonne")[0][0]["id"] == 7          # all words, any order
assert lib2.lametric_search("99999")[0][0]["id"] == 99999            # unknown ID offered directly
os.utime(lib2.lametric_cache, (0, 0))                                # cache outdated ...
def _boom(): raise OSError("offline")
IC.fetch_lametric_list = _boom
assert lib2.lametric_search("mond")[0][0]["animated"] is True        # ... but used when LaMetric is offline
os.remove(lib2.lametric_cache)
try:
    lib2.lametric_search("x"); raise SystemExit("must fail without cache")
except IC.IconError:
    pass
IC.fetch_lametric_list = _orig
print("lametric list OK")