#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
AWTRIX NG Manager - LoxBerry plugin daemon and CLI.

Manages several AWTRIX NG clocks (Ulanzi TC001 32x8, Ulanzi TC002 52x16):
  * "Apps": values from any MQTT topic of the LoxBerry broker are formatted and pushed
    to the clocks as AWTRIX NG pushed apps (<prefix>/cmd/apps/pushed/<name> or HTTP
    PUT /api/v1/apps/pushed/<name>), re-pushed after a clock restart (NG does not keep them).
  * Commands from Loxone (MQTT topic <topic>/cmd/<device|all>/<action> or api.php queue):
    notifications, text apps, power, brightness, indicators, moodlight, sounds ...
  * Status of every clock (online, battery, light, temperature, humidity, current app,
    buttons) is republished to <topic>/<device>/... for the Miniserver.
Each clock is controlled either via MQTT (clock connected to the LoxBerry broker) or HTTP,
and runs either AWTRIX NG or AWTRIX 3 / Light (translated in firmware.py).
Icons (LaMetric IDs, own files) are kept in a library and uploaded to the clocks on demand (icons.py).

CLI (the last output line is always JSON):
  awtrix.py daemon
  awtrix.py send --dev <id|all> --cmd <ng command, e.g. notify> [--payload <json|text>]
  awtrix.py explore [--seconds 5]
  awtrix.py mqtt-info
  awtrix.py icon-list | icon-fetch --ids 2422,555 | icon-add --name x --file f | icon-delete --name x
  awtrix.py icon-search --q sun | icon-device --dev id | icon-sync --dev id|all [--name x]
  awtrix.py icon-device-delete --dev id --name file.gif
  awtrix.py fw-check | fw-update --dev id
  awtrix.py backup --type config|full | backups | backup-inspect --file f | restore --file f|--name n [--src target] [--type config]
  awtrix.py backup-targets | backup-target-test --file path | backup-target-now | backup-delete --name n | clock-snapshot --dev id
"""
import argparse
import io
import json
import logging
import logging.handlers
import os
import queue
import re
import signal
import socket
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

try:
    import fcntl
except ImportError:  # pragma: no cover - only on non-Linux test systems
    fcntl = None

try:
    import paho.mqtt.client as mqtt
except ImportError:  # pragma: no cover
    mqtt = None

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import firmware as FW  # noqa: E402
import icons as IC  # noqa: E402
import backup as BK  # noqa: E402

BINDIR = os.path.dirname(os.path.abspath(__file__))
FOLDER = os.path.basename(BINDIR)
LBHOME = os.environ.get("LBHOMEDIR") or os.path.abspath(os.path.join(BINDIR, "..", "..", ".."))
CONFIGDIR = os.path.join(LBHOME, "config", "plugins", FOLDER)
DATADIR = os.path.join(LBHOME, "data", "plugins", FOLDER)
LOGDIR = os.path.join(LBHOME, "log", "plugins", FOLDER)
CFG_FILE = os.path.join(CONFIGDIR, "awtrixng.json")
STATE_FILE = os.path.join(LOGDIR, "state.json")
QUEUE_DIR = os.path.join(LOGDIR, "queue")          # RAM disk on LoxBerry (commands from api.php)
RELEASES_FILE = os.path.join(DATADIR, "releases.json")
LOG_FILE = os.path.join(LOGDIR, "awtrixng.log")
HEARTBEAT = os.path.join(LOGDIR, "heartbeat")
GENERAL_JSON = os.path.join(LBHOME, "config", "system", "general.json")

LOG = logging.getLogger("awtrixng")

DEFAULTS = {
    "topic": "awtrixng", "republish_s": 300, "poll_s": 30, "api_key": "", "loglevel": "INFO",
    "discovery": True, "mqtt_host": "", "mqtt_port": 0, "mqtt_user": "", "mqtt_pass": "",
    "notify_defaults": {"durationMs": 8000}, "icon_autosync": True, "devices": [], "apps": [],
    "backup_target": "", "backup_target_kind": "config", "backup_target_keep": 30,
}
DEVICE_DEFAULTS = {
    "id": "", "name": "", "model": "TC001", "firmware": "ng", "transport": "mqtt", "prefix": "", "ip": "",
    "user": "", "password": "", "enabled": True,
}
APP_DEFAULTS = {
    "id": "", "enabled": True, "label": "", "topic": "", "jsonpath": "", "format": "{value}",
    "format_tc002": "", "decimals": -1, "factor": 1, "offset": 0, "map": "", "icon": "",
    "icon_tc002": "", "color": "", "rules": [], "durationMs": 0, "lifetime_s": 0,
    "progress_min": None, "progress_max": None, "chart": "none", "chart_interval_s": 60,
    "devices": [], "extra": {},
}
MODELS = {"TC001": {"width": 32, "height": 8}, "TC002": {"width": 52, "height": 16}}
STATUS_FIELDS = {   # device JSON key -> status topic
    "batteryPercent": "battery", "lightLevel": "lux", "temperature": "temperature",
    "humidity": "humidity", "currentApp": "app", "matrixPower": "power", "brightness": "brightness",
    "wifiRssi": "rssi", "version": "version", "ipAddress": "ip", "uptimeSeconds": "uptime",
}


# --------------------------------------------------------------------------
# helpers
# --------------------------------------------------------------------------
def read_json(path, default=None):
    try:
        with open(path, "r", encoding="utf-8") as f:
            return json.load(f)
    except (OSError, ValueError):
        return default


def write_json_atomic(path, data):
    tmp = "%s.%d.tmp" % (path, os.getpid())
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(data, f, ensure_ascii=False, indent=1)
    os.replace(tmp, path)


def slug(s):
    s = str(s or "").strip().lower()
    for a, b in (("ä", "ae"), ("ö", "oe"), ("ü", "ue"), ("ß", "ss")):
        s = s.replace(a, b)
    s = re.sub(r"[^a-z0-9_-]+", "_", s).strip("_")
    return s[:40]


def to_number(v):
    if isinstance(v, bool):
        return 1.0 if v else 0.0
    if isinstance(v, (int, float)):
        return float(v)
    try:
        return float(str(v).strip().replace(",", "."))
    except (TypeError, ValueError):
        return None


def to_bool(v):
    s = str(v).strip().lower()
    if s in ("on", "true", "ein", "an", "yes"):
        return True
    n = to_number(s)
    return bool(n) if n is not None else False


def wire(payload):
    """Python object -> MQTT/HTTP body string."""
    if payload is None:
        return ""
    if isinstance(payload, (dict, list, bool, int, float)):
        return json.dumps(payload, ensure_ascii=False)
    return str(payload)


def mqtt_topic_matches(flt, topic):
    f, t = str(flt).strip().split("/"), str(topic).split("/")
    for i, part in enumerate(f):
        if part == "#":
            return True
        if i >= len(t) or (part != "+" and part != t[i]):
            return False
    return len(f) == len(t)


def json_path(obj, path):
    for part in [p for p in re.split(r"[./]", str(path)) if p != ""]:
        if isinstance(obj, list):
            try:
                obj = obj[int(part)]
            except (ValueError, IndexError):
                return None
        elif isinstance(obj, dict):
            if part not in obj:
                return None
            obj = obj[part]
        else:
            return None
    return obj


def parse_map(s):
    """'0=Aus;1=Ein' -> {'0': 'Aus', '1': 'Ein'}"""
    out = {}
    for part in re.split(r"[;\n]", str(s or "")):
        if "=" in part:
            k, v = part.split("=", 1)
            out[k.strip()] = v.strip()
    return out


# --------------------------------------------------------------------------
# configuration
# --------------------------------------------------------------------------
def load_config():
    cfg = read_json(CFG_FILE, {}) or {}
    out = dict(DEFAULTS)
    out.update({k: v for k, v in cfg.items() if k in DEFAULTS or k.startswith("x_")})
    devs, seen = [], set()
    for d in cfg.get("devices") or []:
        if not isinstance(d, dict):
            continue
        dd = dict(DEVICE_DEFAULTS)
        dd.update(d)
        dd["id"] = slug(dd["id"] or dd["name"] or dd["prefix"])
        if not dd["id"] or dd["id"] in seen or dd["id"] == "all":
            continue
        seen.add(dd["id"])
        dd["name"] = dd["name"] or dd["id"]
        dd["model"] = dd["model"] if dd["model"] in MODELS else "TC001"
        dd["transport"] = "http" if dd["transport"] == "http" else "mqtt"
        dd["firmware"] = dd["firmware"] if dd["firmware"] in FW.FIRMWARES else FW.NG
        dd["prefix"] = str(dd["prefix"]).strip().strip("/")
        dd["ip"] = str(dd["ip"]).strip()
        devs.append(dd)
    out["devices"] = devs
    apps, seen = [], set()
    for a in cfg.get("apps") or []:
        if not isinstance(a, dict):
            continue
        aa = dict(APP_DEFAULTS)
        aa.update(a)
        aa["id"] = slug(aa["id"] or aa["label"])
        if not aa["id"] or aa["id"] in seen:
            continue
        seen.add(aa["id"])
        if not isinstance(aa["rules"], list):
            aa["rules"] = []
        if not isinstance(aa["extra"], dict):
            aa["extra"] = {}
        if not isinstance(aa["devices"], list):
            aa["devices"] = []
        apps.append(aa)
    out["apps"] = apps
    out["topic"] = str(out["topic"] or "awtrixng").strip().strip("/") or "awtrixng"
    return out


def mqtt_details(cfg=None):
    cfg = cfg or {}
    if cfg.get("mqtt_host"):
        return {"host": cfg["mqtt_host"], "port": int(cfg.get("mqtt_port") or 1883),
                "user": cfg.get("mqtt_user") or None, "password": cfg.get("mqtt_pass") or None}
    try:
        sys.path.insert(0, os.path.join(LBHOME, "libs", "pythonlib"))
        from loxberry import io as lbio  # type: ignore  # LoxBerry >= 4.0.1
        d = lbio.mqtt_connectiondetails()
        if d and d.get("brokerhost"):
            return {"host": d.get("brokerhost"), "port": int(d.get("brokerport") or 1883),
                    "user": d.get("brokeruser") or None, "password": d.get("brokerpass") or None}
    except Exception:  # noqa: BLE001
        pass
    g = read_json(GENERAL_JSON, {}) or {}
    m = g.get("Mqtt") or {}
    return {"host": m.get("Brokerhost") or "localhost", "port": int(m.get("Brokerport") or 1883),
            "user": m.get("Brokeruser") or None, "password": m.get("Brokerpass") or None}


def new_mqtt_client(client_id):
    if mqtt is None:
        raise RuntimeError("python3-paho-mqtt fehlt")
    try:
        return mqtt.Client(mqtt.CallbackAPIVersion.VERSION2, client_id=client_id)
    except AttributeError:          # paho-mqtt < 2.0
        return mqtt.Client(client_id=client_id)


# --------------------------------------------------------------------------
# AWTRIX NG command -> HTTP request (MQTT topics <prefix>/cmd/<cmd> map 1:1 to REST)
# --------------------------------------------------------------------------
def http_request_for(cmd, payload):
    """Returns (method, path, body or None)."""
    body = wire(payload)
    empty = body.strip() in ("", "{}")
    q = lambda s: urllib.parse.quote(s, safe="")  # noqa: E731
    simple = {
        "notify": ("POST", "/api/v1/notifications", body),
        "notify/dismiss": ("DELETE", "/api/v1/notifications/active", None),
        "apps/next": ("POST", "/api/v1/apps/next", None),
        "apps/previous": ("POST", "/api/v1/apps/previous", None),
        "apps/order": ("PUT", "/api/v1/apps/order", body),
        "settings": ("PATCH", "/api/v1/settings", body),
        "settings/reset": ("POST", "/api/v1/settings/reset", None),
        "display": ("PATCH", "/api/v1/display", body),
        "audio/play": ("POST", "/api/v1/audio/play", body),
        "audio/stop": ("POST", "/api/v1/audio/stop", body or "{}"),
        "device/reboot": ("POST", "/api/v1/device/reboot", None),
        "device/sleep": ("POST", "/api/v1/device/sleep", body),
    }
    if cmd in simple:
        return simple[cmd]
    if cmd == "apps/switch":
        b = body if body.lstrip().startswith("{") else json.dumps({"name": body.strip()})
        return "PUT", "/api/v1/apps/active", b
    if cmd == "display/moodlight":
        return ("DELETE", "/api/v1/display/moodlight", None) if empty else ("PUT", "/api/v1/display/moodlight", body)
    m = re.match(r"^notify/dismiss/(.+)$", cmd)
    if m:
        return "DELETE", "/api/v1/notifications/" + q(m.group(1)), None
    m = re.match(r"^apps/pushed/(.+)$", cmd)
    if m:
        return ("DELETE", "/api/v1/apps/" + q(m.group(1)), None) if empty else \
            ("PUT", "/api/v1/apps/pushed/" + q(m.group(1)), body)
    m = re.match(r"^apps/(.+)/enabled$", cmd)
    if m:
        return "PUT", "/api/v1/apps/%s/enabled" % q(m.group(1)), "true" if to_bool(body) else "false"
    m = re.match(r"^indicators/([123])$", cmd)
    if m:
        return ("DELETE", "/api/v1/indicators/" + m.group(1), None) if empty else \
            ("PUT", "/api/v1/indicators/" + m.group(1), body)
    raise ValueError("Unbekannter AWTRIX-Befehl: %s" % cmd)


def command_for(dev, cmd, payload):
    """NG command -> (mqtt topic below the prefix, mqtt body, http method, http path, http body)."""
    if dev.get("firmware") == FW.A3:
        topic, method, path, body = FW.a3_command(cmd, payload)
        return topic, body, method, path, body
    method, path, body = http_request_for(cmd, payload)
    return "cmd/" + cmd, wire(payload), method, path, body


def device_http(dev, method, path, body=None, timeout=5, ip=None, content_type="application/json"):
    """HTTP call to a clock. Returns (ok, status, text)."""
    host = ip or dev.get("ip")
    if not host:
        return False, 0, "keine IP-Adresse"
    url = "http://%s%s" % (host, path)
    data = body if isinstance(body, bytes) else (body.encode("utf-8") if body is not None else None)
    if data is None and method == "POST":
        data = b""
    req = urllib.request.Request(url, data=data, method=method)
    if data is not None:
        req.add_header("Content-Type", content_type)
    if dev.get("user"):
        import base64
        tok = base64.b64encode(("%s:%s" % (dev["user"], dev.get("password") or "")).encode()).decode()
        req.add_header("Authorization", "Basic " + tok)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            return True, r.status, r.read().decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return False, e.code, e.read().decode("utf-8", "replace")[:500]
    except Exception as e:  # noqa: BLE001
        return False, 0, str(e)


# --------------------------------------------------------------------------
# icons on the clocks (file manager of the firmware)
# --------------------------------------------------------------------------
def device_icon_list(dev, ip):
    """-> (list of {"name","size"} or None, error text)"""
    ok, status, text = device_http(dev, "GET", FW.PATHS[dev["firmware"]]["icons"], timeout=6, ip=ip)
    if not ok:
        return None, "%s %s" % (status, text[:200])
    try:
        d = json.loads(text)
    except ValueError:
        return None, "ungültige Antwort"
    files = d.get("files") if isinstance(d, dict) else d
    out = []
    for f in files or []:
        if isinstance(f, dict) and f.get("type", "file") == "file" and f.get("name"):
            out.append({"name": os.path.basename(str(f["name"])), "size": int(to_number(f.get("size")) or 0)})
    return out, ""


def device_icon_upload(dev, ip, path):
    fname = os.path.basename(path)
    with open(path, "rb") as f:
        data = f.read()
    ctype = "image/gif" if fname.endswith(".gif") else "image/jpeg"
    if dev["firmware"] == FW.A3:
        body, ct = IC.multipart("image", "ICONS/" + fname, data, ctype)
        return device_http(dev, "POST", "/edit", body, timeout=20, ip=ip, content_type=ct)
    body, ct = IC.multipart("file", fname, data, ctype)
    return device_http(dev, "POST", "/api/v1/files?dir=/ICONS", body, timeout=20, ip=ip, content_type=ct)


def device_icon_delete(dev, ip, fname):
    p = urllib.parse.quote("/ICONS/" + os.path.basename(fname), safe="/")
    if dev["firmware"] == FW.A3:
        return device_http(dev, "DELETE", "/edit?path=" + p, ip=ip)
    return device_http(dev, "DELETE", "/api/v1/files?path=" + p, ip=ip)


# --------------------------------------------------------------------------
# firmware releases and updates of the clocks
#   AWTRIX NG: GitHub releases of Blueforcer/awtrix-ng; the clock names its image in state "updateImage"
#              (firmware-awtrix-ng.bin = TC001/ESP32, firmware-awtrix-ng-s3.bin = TC002/ESP32-S3),
#              installed via HTTP POST /update (multipart field "firmware").
#   AWTRIX 3:  no longer developed; POST /api/doupdate lets the clock update itself.
# --------------------------------------------------------------------------
RELEASE_REPOS = {FW.NG: "Blueforcer/awtrix-ng", FW.A3: "Blueforcer/awtrix3"}
TESTED_MAJOR = {FW.NG: 1, FW.A3: 0}     # API generations this plugin version was written for


def parse_version(v):
    nums = re.findall(r"\d+", str(v or ""))
    return tuple(int(x) for x in nums[:3]) if nums else ()


def check_releases():
    out = {"checked": time.time(), "firmware": {}}
    for fw, repo in RELEASE_REPOS.items():
        try:
            req = urllib.request.Request("https://api.github.com/repos/%s/releases/latest" % repo,
                                         headers={"User-Agent": "LoxBerry-AWTRIX-Plugin", "Accept": "application/vnd.github+json"})
            with urllib.request.urlopen(req, timeout=20) as r:
                d = json.loads(r.read().decode("utf-8"))
            assets = [a for a in d.get("assets") or [] if str(a.get("name", "")).endswith((".bin", ".awup", ".zip"))
                      and not str(a.get("name", "")).startswith("licenses")]
            out["firmware"][fw] = {
                "version": d.get("tag_name") or d.get("name"), "published": d.get("published_at"), "url": d.get("html_url"),
                "assets": {a.get("name"): a.get("browser_download_url") for a in assets},
                # GitHub publishes "sha256:<hex>" per asset -> downloads are verified when present
                "digests": {a.get("name"): a.get("digest") for a in assets if a.get("digest")},
                "sizes": {a.get("name"): a.get("size") for a in assets}}
        except Exception as e:  # noqa: BLE001
            out["firmware"][fw] = {"error": str(e)[:200]}
    try:
        os.makedirs(DATADIR, exist_ok=True)
        write_json_atomic(RELEASES_FILE, out)
    except OSError:
        pass
    return out


def update_info(dev, st, releases):
    fw = dev.get("firmware", FW.NG)
    rel = ((releases or {}).get("firmware") or {}).get(fw) or {}
    cur, new = parse_version((st or {}).get("version")), parse_version(rel.get("version"))
    info = {"current": (st or {}).get("version"), "latest": rel.get("version"), "url": rel.get("url"),
            "available": bool(cur and new and new > cur)}
    if cur and cur[0] > TESTED_MAJOR.get(fw, 0):
        info["untested"] = True     # newer API generation than this plugin knows -> plugin update advisable
    return info


TC002_OTA = "awtrix-ng-tc002.awup"        # docs: "Other firmware files do not work on this clock."
ESP32_OTA = "firmware-awtrix-ng.bin"
OTA_MAX = {".bin": 4 * 1024 * 1024, ".awup": 8 * 1024 * 1024}   # clock limits: 1,769,472 B (ESP32) / 8 MiB (TC002)


def firmware_image(dev, st):
    """OTA file for a clock. The usb-*.bin images are for the first USB install only."""
    if dev.get("model") == "TC002":
        return TC002_OTA
    img = os.path.basename(str((st or {}).get("updateImage") or ""))
    if img.endswith(".bin") and not img.startswith("usb-"):
        return img
    return ESP32_OTA


def download_asset(url, digest=None, limit=64 * 1024 * 1024, timeout=180):
    """Download a release file; verifies the sha256 GitHub publishes for it."""
    req = urllib.request.Request(url, headers={"User-Agent": "LoxBerry-AWTRIX-Plugin"})
    with urllib.request.urlopen(req, timeout=timeout) as r:
        data = r.read(limit + 1)
    if len(data) > limit:
        raise ValueError("Datei größer als erwartet")
    if digest and str(digest).startswith("sha256:"):
        import hashlib
        if hashlib.sha256(data).hexdigest() != digest.split(":", 1)[1].lower():
            raise ValueError("Prüfsumme stimmt nicht (Download beschädigt)")
    return data


def valid_ota(image, data):
    ext = os.path.splitext(image)[1]
    if not (100 * 1024 < len(data) <= OTA_MAX.get(ext, 0)):
        return False
    return data[:1] == b"\xe9" if ext == ".bin" else True       # ESP32 app image magic byte


# --------------------------------------------------------------------------
# first installation over USB (from the PC)
#   TC001 (classic ESP32): usb-awtrix-ng.zip of the latest release holds merged images
#   usb-awtrix-ng-4mb/8mb/16mb.bin, written at offset 0x0 (browser flasher in the web UI or esptool).
#   TC002 (ESP32-S3): only the official "TC002 USB installer" app (usb-awtrix-ng-tc002.zip).
# --------------------------------------------------------------------------
FLASH_DIR = os.path.join(DATADIR, "flash")
USB_ZIP = "usb-awtrix-ng.zip"
TC002_USB_ZIP = "usb-awtrix-ng-tc002.zip"
USB_IMAGE_RE = re.compile(r"^usb-awtrix-ng-(\d+)mb\.bin$")


def flash_index():
    """Index of the prepared USB images ({"version", "assets", "dir"}) or None."""
    best = None
    for d in sorted(os.listdir(FLASH_DIR)) if os.path.isdir(FLASH_DIR) else []:
        idx = read_json(os.path.join(FLASH_DIR, d, "index.json"), None)
        if isinstance(idx, dict) and idx.get("assets"):
            idx["dir"] = os.path.join(FLASH_DIR, d)
            if best is None or parse_version(idx.get("version")) > parse_version(best.get("version")):
                best = idx
    return best


def flash_prepare(refresh=True):
    """Download the TC001 USB images of the latest AWTRIX NG release onto the LoxBerry (once per version)."""
    rel = check_releases() if refresh else (read_json(RELEASES_FILE, {}) or {})
    ng = (rel.get("firmware") or {}).get(FW.NG) or {}
    if ng.get("error"):
        raise ValueError("GitHub nicht erreichbar: %s" % ng["error"])
    url = (ng.get("assets") or {}).get(USB_ZIP)
    if not url:
        raise ValueError("Release %s enthält keine Datei %s" % (ng.get("version") or "?", USB_ZIP))
    version = str(ng.get("version"))
    target = os.path.join(FLASH_DIR, slug(version) or "latest")
    idx = read_json(os.path.join(target, "index.json"), None)
    if isinstance(idx, dict) and idx.get("assets") and all(os.path.isfile(os.path.join(target, a)) for a in idx["assets"]):
        idx["dir"] = target
        return idx
    data = download_asset(url, (ng.get("digests") or {}).get(USB_ZIP))
    import zipfile
    os.makedirs(target, exist_ok=True)
    assets = []
    with zipfile.ZipFile(io.BytesIO(data)) as z:
        for info in z.infolist():
            name = os.path.basename(info.filename)          # never trust paths inside the archive
            if not USB_IMAGE_RE.match(name) or info.file_size > 16 * 1024 * 1024 + 4096:
                continue
            blob = z.read(info)
            # merged image at 0x0: the ESP32 bootloader (magic 0xE9) sits at 0x1000
            if len(blob) < 0x10000 or (blob[:1] != b"\xe9" and blob[0x1000:0x1001] != b"\xe9"):
                raise ValueError("%s ist kein gültiges ESP32-Image" % name)
            with open(os.path.join(target, name + ".tmp"), "wb") as f:
                f.write(blob)
            os.replace(os.path.join(target, name + ".tmp"), os.path.join(target, name))
            assets.append(name)
    if not assets:
        raise ValueError("%s enthält keine USB-Images" % USB_ZIP)
    assets.sort(key=lambda n: int(USB_IMAGE_RE.match(n).group(1)))
    idx = {"version": version, "assets": assets, "prepared": int(time.time()),
           "tc002_zip": (ng.get("assets") or {}).get(TC002_USB_ZIP), "release_url": ng.get("url")}
    write_json_atomic(os.path.join(target, "index.json"), idx)
    for d in os.listdir(FLASH_DIR):                         # keep only the newest version (SD card space)
        p = os.path.join(FLASH_DIR, d)
        if p != target and os.path.isdir(p):
            import shutil
            shutil.rmtree(p, ignore_errors=True)
    LOG.info("USB-Firmware AWTRIX NG %s bereitgestellt (%s)", version, ", ".join(assets))
    idx["dir"] = target
    return idx


FLASH_BAT = r"""@echo off
rem AWTRIX NG {version} - Ulanzi TC001 per USB flashen (erstellt vom LoxBerry-Plugin AWTRIX Manager)
setlocal EnableDelayedExpansion
cd /d "%~dp0"
echo.
echo  AWTRIX NG {version} fuer Ulanzi TC001 (ESP32)
echo  ==========================================
echo.
set "ESPTOOL="
if exist esptool.exe set "ESPTOOL=esptool.exe"
if not defined ESPTOOL ( where esptool >nul 2>nul && set "ESPTOOL=esptool" )
if not defined ESPTOOL ( python -m esptool version >nul 2>nul && set "ESPTOOL=python -m esptool" )
if not defined ESPTOOL ( py -m esptool version >nul 2>nul && set "ESPTOOL=py -m esptool" )
if not defined ESPTOOL (
  echo esptool wurde nicht gefunden.
  echo Entweder esptool.exe in diesen Ordner legen ^(https://github.com/espressif/esptool/releases^)
  echo oder Python installieren und "pip install esptool" ausfuehren. Details: ANLEITUNG.txt
  pause
  exit /b 1
)
echo Uhr per USB-Datenkabel anschliessen. Den COM-Port findest du im Geraete-Manager unter Anschluesse (COM und LPT).
set /p PORT=COM-Port (z. B. COM5):
if "%PORT%"=="" exit /b 1
echo.
echo Flash-Groesse der Uhr wird gelesen ...
%ESPTOOL% --port %PORT% flash_id
echo.
set /p SIZE=Flash-Groesse laut Ausgabe oben in MB (4, 8 oder 16) [4]:
if "%SIZE%"=="" set SIZE=4
set "LEN="
if "%SIZE%"=="4" set "LEN=0x400000"
if "%SIZE%"=="8" set "LEN=0x800000"
if "%SIZE%"=="16" set "LEN=0x1000000"
if not defined LEN ( echo Ungueltige Groesse. & pause & exit /b 1 )
if not exist "usb-awtrix-ng-%SIZE%mb.bin" ( echo Kein Image fuer %SIZE% MB in diesem Paket. & pause & exit /b 1 )
echo.
set /p BACKUP=Original-Firmware vorher sichern? Empfohlen! (J/n):
if /i not "%BACKUP%"=="n" (
  echo Sichere nach tc001-original-%SIZE%mb.bin ...
  %ESPTOOL% --chip esp32 --port %PORT% --baud 921600 read_flash 0x0 %LEN% tc001-original-%SIZE%mb.bin
  if errorlevel 1 (
    echo Neuer Versuch mit 115200 Baud ^(dauert einige Minuten^) ...
    %ESPTOOL% --chip esp32 --port %PORT% --baud 115200 read_flash 0x0 %LEN% tc001-original-%SIZE%mb.bin
    if errorlevel 1 ( echo Sicherung fehlgeschlagen - Abbruch, es wurde nichts geschrieben. & pause & exit /b 1 )
  )
)
echo.
echo Schreibe AWTRIX NG {version} - Kabel NICHT abziehen ...
%ESPTOOL% --chip esp32 --port %PORT% --baud 460800 write_flash 0x0 usb-awtrix-ng-%SIZE%mb.bin
if errorlevel 1 ( echo FEHLER beim Schreiben - Vorgang einfach wiederholen. & pause & exit /b 1 )
echo.
echo Fertig! Die Uhr startet neu und oeffnet nach ca. 15 s den WLAN-Hotspot "awtrixng-xxxxxx".
echo Weiter mit Schritt "Nach dem Flashen" in ANLEITUNG.txt.
pause
"""

FLASH_SH = r"""#!/bin/sh
# AWTRIX NG {version} - Ulanzi TC001 per USB flashen (Linux / macOS), erstellt vom LoxBerry-Plugin AWTRIX Manager
cd "$(dirname "$0")" || exit 1
echo
echo " AWTRIX NG {version} fuer Ulanzi TC001 (ESP32)"
echo
if [ -x ./esptool ]; then ESPTOOL=./esptool
elif command -v esptool >/dev/null 2>&1; then ESPTOOL=esptool
elif command -v esptool.py >/dev/null 2>&1; then ESPTOOL=esptool.py
elif python3 -m esptool version >/dev/null 2>&1; then ESPTOOL="python3 -m esptool"
else
  echo "esptool nicht gefunden: 'pip3 install esptool' ausfuehren oder das esptool-Programm in diesen Ordner legen."
  echo "Details: ANLEITUNG.txt"
  exit 1
fi
echo "Moegliche Anschluesse:"
ls /dev/ttyUSB* /dev/ttyACM* /dev/cu.usbserial* /dev/cu.wchusbserial* /dev/cu.SLAB* 2>/dev/null
printf "Port (z. B. /dev/ttyUSB0 oder /dev/cu.usbserial-110): "; read PORT
[ -n "$PORT" ] || exit 1
$ESPTOOL --port "$PORT" flash_id
printf "Flash-Groesse laut Ausgabe in MB (4, 8 oder 16) [4]: "; read SIZE
[ -n "$SIZE" ] || SIZE=4
case "$SIZE" in 4) LEN=0x400000 ;; 8) LEN=0x800000 ;; 16) LEN=0x1000000 ;; *) echo "Ungueltige Groesse"; exit 1 ;; esac
[ -f "usb-awtrix-ng-${SIZE}mb.bin" ] || { echo "Kein Image fuer $SIZE MB in diesem Paket"; exit 1; }
printf "Original-Firmware vorher sichern? Empfohlen! (J/n): "; read BACKUP
if [ "$BACKUP" != "n" ] && [ "$BACKUP" != "N" ]; then
  $ESPTOOL --chip esp32 --port "$PORT" --baud 921600 read_flash 0x0 $LEN "tc001-original-${SIZE}mb.bin" || \
  $ESPTOOL --chip esp32 --port "$PORT" --baud 115200 read_flash 0x0 $LEN "tc001-original-${SIZE}mb.bin" || \
  { echo "Sicherung fehlgeschlagen - Abbruch, es wurde nichts geschrieben."; exit 1; }
fi
echo "Schreibe AWTRIX NG {version} - Kabel NICHT abziehen ..."
$ESPTOOL --chip esp32 --port "$PORT" --baud 460800 write_flash 0x0 "usb-awtrix-ng-${SIZE}mb.bin" || \
  { echo "FEHLER beim Schreiben - Vorgang einfach wiederholen."; exit 1; }
echo "Fertig! Die Uhr startet neu und oeffnet nach ca. 15 s den WLAN-Hotspot awtrixng-xxxxxx."
"""

FLASH_README = """AWTRIX NG {version} - Ulanzi TC001 per USB flashen
=====================================================
Erstellt vom LoxBerry-Plugin "AWTRIX Manager" am {date}.
Enthaltene Images: {assets}

WICHTIG
- Nur fuer die Ulanzi TC001 (klassischer ESP32). Fuer die TC002 den offiziellen
  "TC002 USB-Installer" verwenden (siehe Plugin, Reiter "Flashen").
- Ein USB-DATENkabel verwenden - reine Ladekabel erzeugen keinen COM-Port.
- Das Flashen ersetzt die Ulanzi-Firmware, die WLAN-Daten und die Anmeldung der Ulanzi-App.
  Vorher sichern (das Skript fragt danach) - dann laesst sich die Original-Firmware zurueckspielen.
- Waehrend des Schreibens das Kabel nicht abziehen. Bricht es ab: einfach erneut starten.

1. esptool bereitstellen (einmalig)
   Variante A (ohne Python): Das passende Paket fuer dein System von
     https://github.com/espressif/esptool/releases
   herunterladen (z. B. esptool-...-windows-amd64.zip) und die Datei esptool.exe
   bzw. esptool in DIESEN Ordner kopieren.
   Variante B (mit Python 3): pip install esptool

2. Uhr anschliessen
   Uhr mit dem USB-Datenkabel an den PC anschliessen. Windows: Im Geraete-Manager unter
   "Anschluesse (COM & LPT)" erscheint ein neuer COM-Port. Erscheint keiner: Kabel tauschen
   bzw. den Treiber des USB-Seriell-Chips installieren (Eintrag mit gelbem Warnzeichen).

3. Flashen
   Windows:      flash_windows.bat doppelklicken
   Linux/macOS:  im Terminal  sh flash_linux_mac.sh
   Das Skript liest die Flash-Groesse, sichert auf Wunsch die Original-Firmware
   (tc001-original-4mb.bin) und schreibt danach AWTRIX NG.

   Manuell (Port anpassen):
     python -m esptool --chip esp32 --port COM5 --baud 921600 read_flash 0x0 0x400000 tc001-original-4mb.bin
     python -m esptool --chip esp32 --port COM5 --baud 460800 write_flash 0x0 usb-awtrix-ng-4mb.bin
   Nicht mit 921600 Baud SCHREIBEN - das bricht bei der TC001 ab.

4. Nach dem Flashen
   - Die Uhr zeigt "AP MODE" und oeffnet den offenen WLAN-Hotspot "awtrixng-xxxxxx".
   - Mit Handy/PC verbinden; die Einrichtungsseite oeffnet sich meist selbst,
     sonst http://192.168.4.1 aufrufen.
   - Heim-WLAN (nur 2,4 GHz) und Passwort eintragen, "Save", danach "Reboot now".
   - Die Uhr zeigt ihre IP-Adresse. Im Webinterface unter System -> MQTT den
     LoxBerry-Broker eintragen (Daten siehe Plugin, Reiter "Uhren") - das Plugin
     findet die Uhr dann automatisch.

Original-Firmware zurueckspielen
   python -m esptool --chip esp32 --port COM5 --baud 460800 write_flash 0x0 tc001-original-4mb.bin

Spaetere Updates brauchen kein Kabel: Plugin -> Einstellungen -> Updates (oder in der Uhr
unter System -> Maintenance).
"""


def flash_package():
    """ZIP for the PC: USB images + esptool scripts (Windows/Linux/macOS) + step-by-step guide."""
    idx = flash_prepare()
    import zipfile
    buf = io.BytesIO()
    fmt = {"version": idx["version"], "date": time.strftime("%d.%m.%Y"), "assets": ", ".join(idx["assets"])}

    def fill(t):        # plain replace: the shell script contains ${...}, str.format would break on it
        for k, v in fmt.items():
            t = t.replace("{%s}" % k, str(v))
        return t
    with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as z:
        for a in idx["assets"]:
            z.write(os.path.join(idx["dir"], a), a)
        # cmd.exe needs CRLF and plain ASCII
        z.writestr("flash_windows.bat", fill(FLASH_BAT).replace("\r\n", "\n").replace("\n", "\r\n").encode("ascii", "replace"))
        info = zipfile.ZipInfo("flash_linux_mac.sh", date_time=time.localtime()[:6])
        info.external_attr = 0o100755 << 16
        info.compress_type = zipfile.ZIP_DEFLATED
        z.writestr(info, fill(FLASH_SH))
        z.writestr("ANLEITUNG.txt", fill(FLASH_README).replace("\n", "\r\n").encode("utf-8"))
    name = "awtrix-ng-%s-tc001-usb.zip" % slug(idx["version"])
    path = os.path.join(FLASH_DIR, "download_" + name)
    with open(path, "wb") as f:
        f.write(buf.getvalue())
    return path, name, idx


def clock_settings_snapshot(raw_dev):
    """Settings of a clock for the backup (None if the clock is not reachable via HTTP)."""
    devs = [d for d in load_config()["devices"] if d["id"] == raw_dev.get("id")]
    if not devs:
        return None
    dev = devs[0]
    ip = cli_device_ip(dev)
    if not ip:
        return None
    ok, status, text = device_http(dev, "GET", FW.PATHS[dev["firmware"]]["settings"], timeout=4, ip=ip)
    if not ok:
        return None
    s = json.loads(text)
    if not isinstance(s, dict):
        return None
    return {"id": dev["id"], "name": dev["name"], "firmware": dev["firmware"], "taken": int(time.time()), "settings": s}


def icon_is_reference(icon):
    """only plain names/IDs can be uploaded; base64/data/http icons are sent as they are"""
    icon = str(icon or "")
    return bool(icon) and len(icon) <= 40 and bool(IC.NAME_RE.match(icon))


def ensure_icon_on_device(lib, dev, ip, icon, names):
    """Upload `icon` from the library (LaMetric IDs are downloaded first) if it is not in `names`.
    Returns a log message or ''. `names` (set of icon names on the clock) is updated."""
    if icon in names:
        return ""
    names.add(icon)             # also on failure: do not retry for every message
    try:
        path = lib.ensure(icon)
    except IC.IconError as e:
        return "Icon %s: %s" % (icon, e)
    if not path:
        return "Icon %s ist weder in der Bibliothek noch eine LaMetric-ID" % icon
    ok, status, text = device_icon_upload(dev, ip, path)
    if not ok:
        return "Icon %s konnte nicht auf %s übertragen werden: %s %s" % (icon, dev["name"], status, text[:150])
    LOG.info("Icon %s auf %s übertragen", icon, dev["name"])
    return ""


# --------------------------------------------------------------------------
# app rendering
# --------------------------------------------------------------------------
def extract_value(app, raw):
    val = raw
    if app.get("jsonpath"):
        try:
            obj = json.loads(raw)
        except ValueError:
            return None, None
        val = json_path(obj, app["jsonpath"])
        if val is None:
            return None, None
    if isinstance(val, (dict, list)):
        val = json.dumps(val, ensure_ascii=False)
    num = to_number(val)
    if num is not None:
        num = num * float(to_number(app.get("factor")) or 1) + float(to_number(app.get("offset")) or 0)
    return val, num


def format_value(app, val, num):
    m = parse_map(app.get("map"))
    if m:
        key = ("true" if val else "false") if isinstance(val, bool) else str(val).strip()
        if key in m:
            return m[key]
        if num is not None:
            for k, v in m.items():
                if to_number(k) is not None and to_number(k) == num:
                    return v
    dec = int(to_number(app.get("decimals")) if to_number(app.get("decimals")) is not None else -1)
    if num is not None:
        if dec >= 0:
            return ("%." + str(dec) + "f") % num
        if to_number(app.get("factor")) not in (None, 1.0) or to_number(app.get("offset")) not in (None, 0.0):
            return "%.6g" % num
    if isinstance(val, bool):
        return "1" if val else "0"
    return str(val).strip()


def rule_matches(rule, val, num):
    op = rule.get("op") or ">"
    rv = rule.get("value", "")
    rn = to_number(rv)
    if op in ("<", ">", "<=", ">="):
        if num is None or rn is None:
            return False
        return {"<": num < rn, ">": num > rn, "<=": num <= rn, ">=": num >= rn}[op]
    if op in ("==", "!="):
        eq = (num == rn) if (num is not None and rn is not None) else str(val).strip() == str(rv).strip()
        return eq if op == "==" else not eq
    if op == "contains":
        return str(rv).lower() in str(val).lower()
    return False


def build_app_payload(app, val, num, model, hist=None):
    """AWTRIX NG pushed-app payload, or None if a rule hides the app."""
    big = model == "TC002"
    fmt = app.get("format_tc002") if big and app.get("format_tc002") else (app.get("format") or "{value}")
    icon = app.get("icon_tc002") if big and app.get("icon_tc002") else app.get("icon")
    color = app.get("color")
    for r in app.get("rules") or []:
        if isinstance(r, dict) and rule_matches(r, val, num):
            if r.get("hide"):
                return None
            color = r.get("color") or color
            icon = r.get("icon") or icon
            if r.get("text"):
                fmt = r["text"]
            break
    text = (fmt.replace("{value}", format_value(app, val, num)).replace("{raw}", str(val))
            .replace("{label}", app.get("label") or "").replace("{time}", time.strftime("%H:%M")))
    p = {"text": text}
    if icon:
        p["icon"] = str(icon)
    if color:
        p["textColor"] = color
    dur = to_number(app.get("durationMs"))
    if dur and dur > 0:
        p["durationMs"] = int(dur)
    life = to_number(app.get("lifetime_s"))
    if life and life > 0:
        p["lifetimeMs"] = int(life * 1000)
    pmin, pmax = to_number(app.get("progress_min")), to_number(app.get("progress_max"))
    if num is not None and pmin is not None and pmax is not None and pmax != pmin:
        p["progress"] = int(max(0, min(100, round((num - pmin) * 100.0 / (pmax - pmin)))))
    if app.get("chart") in ("bar", "line") and hist:
        p["barChart" if app["chart"] == "bar" else "lineChart"] = [int(round(x)) for x in hist[-16:]]
    for k, v in (app.get("extra") or {}).items():
        p[k] = v
    return p


# --------------------------------------------------------------------------
# daemon
# --------------------------------------------------------------------------
class Daemon:
    def __init__(self):
        self.lock = threading.RLock()
        self.cfg = load_config()
        self.cfg_mtime = self._mtime()
        self.client = None
        self.connected = False
        self.subs = set()
        self.devstate = {}      # device id -> status dict
        self.appstate = {}      # app id -> {"raw","val","num","ts","hist","hist_ts"}
        self.shown = {}         # (app id, device id) -> {"payload", "ts"}
        self.discovered = {}    # prefix -> info
        self.pub_cache = {}     # status topic -> last payload
        # one HTTP worker per clock: an unreachable clock (timeouts) never delays the others
        self.workers = {}       # device id -> bounded queue
        self.start_workers = True
        self.drop_logged = {}
        self.releases = read_json(RELEASES_FILE, {}) or {}
        self.release_thread = None
        self.backup_check_at = time.time() + 120     # daily settings backup, checked hourly
        self.backup_thread = None
        self.stopping = False
        self.state_dirty = True
        self.last_poll = 0
        self.lib = IC.Library(DATADIR)
        self.icon_cache = {}    # device id -> {"ts", "names": set | None}

    @staticmethod
    def _mtime():
        try:
            return os.path.getmtime(CFG_FILE)
        except OSError:
            return 0

    # ---- devices ---------------------------------------------------------
    def devices(self, enabled=True):
        return [d for d in self.cfg["devices"] if d["enabled"] or not enabled]

    def find_devices(self, ref):
        ref = str(ref or "").strip()
        if ref.lower() in ("all", "alle", "*", ""):
            return self.devices()
        s = slug(ref)
        return [d for d in self.devices() if d["id"] == s or slug(d["name"]) == s or d["prefix"] == ref]

    def dstate(self, dev_id):
        return self.devstate.setdefault(dev_id, {"online": False, "ts": 0})

    def app_targets(self, app):
        devs = self.devices()
        if app.get("devices"):
            devs = [d for d in devs if d["id"] in app["devices"]]
        return devs

    # ---- sending ----------------------------------------------------------
    def send(self, dev, cmd, payload=None):
        icon = payload.get("icon") if isinstance(payload, dict) else None
        if icon and self.cfg.get("icon_autosync", True) and not self.icon_known(dev, str(icon)):
            self.enqueue(dev, ("ensure_send", dev, cmd, payload))   # upload the icon first (HTTP), then send
            return
        self.send_now(dev, cmd, payload)

    def send_now(self, dev, cmd, payload=None):
        try:
            topic, body, method, path, hbody = command_for(dev, cmd, payload)
        except (ValueError, TypeError) as e:
            LOG.warning("%s: %s", dev["name"], e)
            return
        if dev["transport"] == "mqtt":
            if not dev["prefix"]:
                LOG.warning("%s: kein MQTT-Präfix eingetragen", dev["name"])
                return
            if not (self.client and self.connected):
                LOG.warning("%s: MQTT nicht verbunden - %s verworfen", dev["name"], cmd)
                return
            if len(body) > 8000:
                LOG.warning("%s: %s zu groß (%d Bytes, AWTRIX-Limit 8192)", dev["name"], cmd, len(body))
            self.client.publish("%s/%s" % (dev["prefix"], topic), body, qos=0, retain=False)
            LOG.debug("MQTT -> %s/%s %s", dev["prefix"], topic, body[:200])
        else:
            self.enqueue(dev, ("http", dev, method, path, hbody))

    def delete_app(self, dev, name):
        self.send(dev, "apps/pushed/" + name, "")
        if dev["firmware"] == FW.A3:
            # AWTRIX 3 removes every app whose name STARTS WITH <name> -> push the others again
            for (aid, did), v in list(self.shown.items()):
                if did == dev["id"] and aid != name and aid.startswith(name):
                    self.send(dev, "apps/pushed/" + aid, v["payload"])

    # ---- icons ------------------------------------------------------------------
    def icon_known(self, dev, icon):
        if not icon_is_reference(icon):
            return True
        c = self.icon_cache.get(dev["id"])
        if not c or time.time() - c["ts"] > 3600:
            return False
        return c["names"] is None or icon in c["names"]

    def ensure_icon(self, dev, icon):
        c = self.icon_cache.get(dev["id"])
        ip = self.device_ip(dev)
        if not c or time.time() - c["ts"] > 3600:
            files, err = device_icon_list(dev, ip) if ip else (None, "keine IP-Adresse bekannt")
            if files is None:
                LOG.info("%s: Icon-Liste nicht abrufbar (%s) - Icons werden nicht übertragen", dev["name"], err)
                c = {"ts": time.time() - 3600 + 60, "names": None}     # retry in 1 minute
            else:
                c = {"ts": time.time(), "names": {os.path.splitext(f["name"])[0] for f in files}}
            self.icon_cache[dev["id"]] = c
        if c["names"] is None:
            return
        err = ensure_icon_on_device(self.lib, dev, ip, icon, c["names"])
        if err:
            LOG.warning("%s", err)

    def enqueue(self, dev, job):
        q = self.workers.get(dev["id"])
        if q is None:
            q = self.workers[dev["id"]] = queue.Queue(maxsize=100)
            if self.start_workers:
                threading.Thread(target=self.http_worker, args=(q,), daemon=True, name="dev-" + dev["id"]).start()
        try:
            q.put_nowait(job)
        except queue.Full:
            # clock offline for a long time: drop the oldest job instead of growing without limit
            try:
                q.get_nowait()
            except queue.Empty:
                pass
            q.put_nowait(job)
            if time.time() - self.drop_logged.get(dev["id"], 0) > 600:
                self.drop_logged[dev["id"]] = time.time()
                LOG.warning("%s: Warteschlange voll (Uhr nicht erreichbar?) - ältere Befehle verworfen", dev["name"])

    def stop_worker(self, dev_id):
        q = self.workers.pop(dev_id, None)
        if q is not None:
            try:
                q.put_nowait(None)
            except queue.Full:
                pass

    def http_worker(self, q):
        while not self.stopping:
            try:
                job = q.get(timeout=1)
            except queue.Empty:
                continue
            if job is None:
                return
            try:
                if job[0] == "ensure_send":
                    _, dev, cmd, payload = job
                    self.ensure_icon(dev, str(payload.get("icon")))
                    with self.lock:
                        self.send_now(dev, cmd, payload)
                elif job[0] == "http":
                    _, dev, method, path, body = job
                    ok, status, text = device_http(dev, method, path, body, ip=self.device_ip(dev))
                    if not ok:
                        LOG.warning("%s: HTTP %s %s -> %s %s", dev["name"], method, path, status, text[:200])
                        if status == 0:
                            with self.lock:
                                self.set_online(dev, False)
                    else:
                        LOG.debug("HTTP %s %s %s -> %s", dev["name"], method, path, status)
                elif job[0] == "poll":
                    dev = job[1]
                    ok, status, text = device_http(dev, "GET", FW.PATHS[dev["firmware"]]["device"], timeout=4,
                                                   ip=self.device_ip(dev))
                    with self.lock:
                        if ok:
                            try:
                                data = json.loads(text)
                                if dev["firmware"] == FW.A3:
                                    data = FW.a3_stats_to_ng(data)
                                self.on_device_state(dev, data)
                            except ValueError:
                                pass
                        else:
                            self.set_online(dev, False)
            except Exception as e:  # noqa: BLE001
                LOG.exception("Fehler im HTTP-Worker: %s", e)

    def device_ip(self, dev):
        return dev.get("ip") or self.dstate(dev["id"]).get("ip") or ""

    # ---- status for Loxone --------------------------------------------------
    def publish_status(self, dev, key, value, retain=True, force=False):
        if not (self.client and self.connected):
            return
        topic = "%s/%s/%s" % (self.cfg["topic"], dev["id"], key)
        if isinstance(value, bool):
            value = 1 if value else 0
        payload = wire(value)
        if not force and retain and self.pub_cache.get(topic) == payload:
            return
        self.pub_cache[topic] = payload
        self.client.publish(topic, payload, qos=0, retain=retain)

    def set_online(self, dev, online):
        st = self.dstate(dev["id"])
        was = st.get("online")
        st["online"] = bool(online)
        if online and not was:
            LOG.info("%s ist online", dev["name"])
            self.repush_device(dev)
        elif was and not online:
            LOG.warning("%s ist offline", dev["name"])
        self.publish_status(dev, "online", bool(online))
        self.state_dirty = True

    def on_device_state(self, dev, data):
        if not isinstance(data, dict):
            return
        st = self.dstate(dev["id"])
        up = to_number(data.get("uptimeSeconds"))
        rebooted = up is not None and st.get("uptimeSeconds") is not None and up + 5 < st["uptimeSeconds"]
        for k in list(STATUS_FIELDS) + ["lowBattery", "freeHeapBytes", "uid", "soc", "hostname", "updateImage"]:
            if k in data:
                st[k] = data[k]
        if data.get("ipAddress"):
            st["ip"] = data["ipAddress"]
        st["ts"] = time.time()
        self.set_online(dev, True)
        if rebooted:
            LOG.info("%s wurde neu gestartet - Apps werden erneut gesendet", dev["name"])
            self.repush_device(dev)
        for k, topic in STATUS_FIELDS.items():
            if k in data and k != "uptimeSeconds":
                self.publish_status(dev, topic, data[k])
        self.state_dirty = True

    # ---- MQTT ---------------------------------------------------------------
    def mqtt_start(self):
        d = mqtt_details(self.cfg)
        self.broker = d
        cid = "awtrixng-%s-%d" % (socket.gethostname(), os.getpid())
        c = new_mqtt_client(cid)
        if d.get("user"):
            c.username_pw_set(d["user"], d.get("password") or "")
        c.will_set(self.cfg["topic"] + "/plugin/online", "0", qos=0, retain=True)
        c.on_connect = self.on_connect
        c.on_disconnect = self.on_disconnect
        c.on_message = self.on_message
        c.reconnect_delay_set(1, 60)
        LOG.info("Verbinde mit MQTT-Broker %s:%s", d["host"], d["port"])
        c.connect_async(d["host"], int(d["port"]), 60)
        c.loop_start()
        self.client = c

    def mqtt_stop(self):
        if self.client:
            try:
                if self.connected:
                    self.client.publish(self.cfg["topic"] + "/plugin/online", "0", retain=True).wait_for_publish(2)
                self.client.loop_stop()
                self.client.disconnect()
            except Exception:  # noqa: BLE001
                pass
        self.client, self.connected = None, False

    def on_connect(self, client, userdata, flags, rc, *args):
        if rc != 0:
            LOG.error("MQTT-Verbindung abgelehnt: %s", rc)
            return
        LOG.info("MQTT verbunden")
        with self.lock:
            self.connected = True
            self.subs = set()
            self.pub_cache = {}
            client.publish(self.cfg["topic"] + "/plugin/online", "1", retain=True)
            self.resubscribe()
            for dev in self.devices():
                self.repush_device(dev)
            self.state_dirty = True

    def on_disconnect(self, client, userdata, *args):
        if self.connected:
            LOG.warning("MQTT-Verbindung getrennt")
        self.connected = False
        self.state_dirty = True

    def wanted_subs(self):
        w = {self.cfg["topic"] + "/cmd/#"}
        for a in self.cfg["apps"]:
            if a["enabled"] and a["topic"]:
                w.add(a["topic"])
        for d in self.devices():
            if d["transport"] == "mqtt" and d["prefix"]:
                p = d["prefix"]
                if d["firmware"] == FW.A3:
                    w.add(p + "/stats/#")       # stats, stats/currentApp, stats/button*, stats/device
                else:
                    w.update({p + "/availability", p + "/state/device", p + "/state/apps/active",
                              p + "/state/buttons/+", p + "/event/error", p + "/state/capabilities"})
        if self.cfg.get("discovery"):
            w.update({"+/state/prefix", "+/+/state/prefix", "+/state/device", "+/+/state/device",
                      "+/stats", "+/+/stats"})
        return w

    def resubscribe(self):
        if not (self.client and self.connected):
            return
        want = self.wanted_subs()
        for t in sorted(want - self.subs):
            self.client.subscribe(t, qos=0)
        for t in sorted(self.subs - want):
            self.client.unsubscribe(t)
        self.subs = want

    def on_message(self, client, userdata, msg):
        try:
            topic = msg.topic
            payload = msg.payload.decode("utf-8", "replace")
            with self.lock:
                self.dispatch(topic, payload, bool(getattr(msg, "retain", False)))
        except Exception as e:  # noqa: BLE001
            LOG.exception("Fehler bei Nachricht %s: %s", msg.topic, e)

    def dispatch(self, topic, payload, retained):
        base = self.cfg["topic"] + "/cmd/"
        if topic.startswith(base):
            if not retained:
                self.plugin_command(topic[len(base):], payload)
            return
        if topic.startswith(self.cfg["topic"] + "/"):
            return      # our own status topics
        for dev in self.devices():
            if dev["transport"] == "mqtt" and dev["prefix"] and topic.startswith(dev["prefix"] + "/"):
                self.device_message(dev, topic[len(dev["prefix"]) + 1:], payload)
        if self.cfg.get("discovery"):
            self.discovery_message(topic, payload)
        for app in self.cfg["apps"]:
            if app["enabled"] and app["topic"] and mqtt_topic_matches(app["topic"], topic):
                self.on_app_data(app, payload)

    def device_message_a3(self, dev, sub, payload):
        if sub == "stats":
            try:
                self.on_device_state(dev, FW.a3_stats_to_ng(json.loads(payload)))
            except ValueError:
                pass
        elif sub == "stats/currentApp":
            self.dstate(dev["id"])["currentApp"] = payload
            self.publish_status(dev, "app", payload)
            self.state_dirty = True
        elif sub in ("stats/buttonLeft", "stats/buttonSelect", "stats/buttonRight"):
            self.publish_status(dev, "button/" + sub[len("stats/button"):].lower(), payload.strip() or "0", retain=False)
        elif sub == "stats/device":
            self.set_online(dev, payload.strip().lower() == "online")

    def device_message(self, dev, sub, payload):
        if dev["firmware"] == FW.A3:
            return self.device_message_a3(dev, sub, payload)
        if sub == "availability":
            self.set_online(dev, payload.strip().lower() == "online")
        elif sub == "state/device":
            try:
                self.on_device_state(dev, json.loads(payload))
            except ValueError:
                pass
        elif sub == "state/apps/active":
            self.dstate(dev["id"])["currentApp"] = payload
            self.publish_status(dev, "app", payload)
            self.state_dirty = True
        elif sub.startswith("state/buttons/"):
            btn = sub.rsplit("/", 1)[-1]
            self.publish_status(dev, "button/" + btn, payload.strip() or "0", retain=False)
            if payload.strip() == "1":
                LOG.debug("%s: Taste %s", dev["name"], btn)
        elif sub == "state/capabilities":
            try:
                disp = (json.loads(payload) or {}).get("display") or {}
                if disp.get("width"):
                    st = self.dstate(dev["id"])
                    st["display"] = "%sx%s" % (disp.get("width"), disp.get("height"))
                    exp = MODELS[dev["model"]]
                    if int(disp.get("width")) != exp["width"]:
                        LOG.warning("%s: Display %s passt nicht zum Modell %s", dev["name"], st["display"], dev["model"])
            except (ValueError, AttributeError, TypeError):
                pass
        elif sub == "event/error":
            self.dstate(dev["id"])["last_error"] = payload[:300]
            LOG.warning("%s meldet Fehler: %s", dev["name"], payload[:300])
            self.state_dirty = True

    def discovery_message(self, topic, payload):
        if topic.endswith("/state/prefix"):
            prefix = topic[:-len("/state/prefix")]
            self.discovered.setdefault(prefix, {"prefix": prefix})["seen"] = time.time()
            self.state_dirty = True
        elif topic.endswith("/state/device"):
            prefix = topic[:-len("/state/device")]
            try:
                d = json.loads(payload)
            except ValueError:
                return
            if not isinstance(d, dict) or d.get("boardType") not in ("awtrixng", None) or "uid" not in d:
                return
            e = self.discovered.setdefault(prefix, {"prefix": prefix})
            e.update({"uid": d.get("uid"), "ip": d.get("ipAddress"), "version": d.get("version"),
                      "soc": d.get("soc"), "hostname": d.get("hostname"), "seen": time.time(), "firmware": FW.NG})
            e["model"] = "TC002" if "s3" in str(d.get("soc") or "").lower() else "TC001"
            self.state_dirty = True
        elif topic.endswith("/stats"):
            prefix = topic[:-len("/stats")]
            try:
                d = json.loads(payload)
            except ValueError:
                return
            if not FW.looks_like_a3_stats(d):
                return
            ng = FW.a3_stats_to_ng(d)
            self.discovered.setdefault(prefix, {"prefix": prefix}).update({
                "uid": ng.get("uid"), "ip": ng.get("ipAddress"), "version": ng.get("version"),
                "hostname": ng.get("uid"), "seen": time.time(), "firmware": FW.A3, "model": "TC001"})
            self.state_dirty = True

    # ---- apps ---------------------------------------------------------------
    def on_app_data(self, app, raw):
        val, num = extract_value(app, raw)
        if val is None:
            LOG.debug("App %s: kein Wert in %r", app["id"], raw[:100])
            return
        st = self.appstate.setdefault(app["id"], {"hist": [], "hist_ts": 0})
        st.update({"raw": raw[:500], "val": val, "num": num, "ts": time.time()})
        if app.get("chart") in ("bar", "line") and num is not None:
            iv = to_number(app.get("chart_interval_s")) or 0
            if time.time() - st["hist_ts"] >= iv:
                st["hist"] = (st["hist"] + [num])[-16:]
                st["hist_ts"] = time.time()
        self.push_app(app)
        self.state_dirty = True

    def push_app(self, app, devs=None, force=False):
        st = self.appstate.get(app["id"])
        if not st or "val" not in st:
            return
        life = to_number(app.get("lifetime_s")) or 0
        if life > 0 and time.time() - st["ts"] > life:
            return      # the value is outdated - the clock removes the app itself
        for dev in devs if devs is not None else self.app_targets(app):
            key = (app["id"], dev["id"])
            payload = build_app_payload(app, st["val"], st["num"], dev["model"], st.get("hist"))
            prev = self.shown.get(key)
            if payload is None:
                if prev:
                    self.shown.pop(key, None)
                    self.delete_app(dev, app["id"])
                continue
            if not force and prev and prev["payload"] == payload:
                continue
            self.send(dev, "apps/pushed/" + app["id"], payload)
            self.shown[key] = {"payload": payload, "ts": time.time()}
            st["text"] = payload.get("text")

    def repush_device(self, dev):
        for k in [k for k in self.shown if k[1] == dev["id"]]:
            self.shown.pop(k, None)
        for app in self.cfg["apps"]:
            if app["enabled"] and dev in self.app_targets(app):
                self.push_app(app, [dev], force=True)

    def remove_stale(self, old_cfg):
        """Delete apps on clocks that are no longer configured for them."""
        valid = set()
        for app in self.cfg["apps"]:
            if app["enabled"]:
                for d in self.app_targets(app):
                    valid.add((app["id"], d["id"]))
        old_devs = {d["id"]: d for d in old_cfg["devices"]}
        for key in list(self.shown):
            if key not in valid:
                self.shown.pop(key, None)
                dev = old_devs.get(key[1])
                if dev:
                    self.delete_app(dev, key[0])

    # ---- commands from Loxone ---------------------------------------------
    def plugin_command(self, path, payload):
        parts = path.split("/", 1)
        if len(parts) < 2:
            LOG.warning("Ungültiger Befehl: %s", path)
            return
        devs = self.find_devices(parts[0])
        if not devs:
            LOG.warning("Befehl %s: Gerät '%s' unbekannt", path, parts[0])
            return
        action = parts[1]
        p = payload.strip()
        LOG.info("Befehl %s -> %s: %s", action, ",".join(d["id"] for d in devs), p[:120])
        for dev in devs:
            try:
                cmd, body = self.translate(action, p)
            except ValueError as e:
                LOG.warning("%s", e)
                return
            self.send(dev, cmd, body)

    def translate(self, action, p):
        def obj_or(text_key):
            if p.startswith("{") or p.startswith("["):
                try:
                    return json.loads(p)
                except ValueError:
                    pass
            return {text_key: p}

        if action == "notify":
            body = obj_or("text")
            if isinstance(body, dict):
                for k, v in (self.cfg.get("notify_defaults") or {}).items():
                    body.setdefault(k, v)
            return "notify", body
        if action.startswith("text/"):
            name = slug(action[5:])
            return "apps/pushed/" + name, (obj_or("text") if p else "")
        if action == "power":
            return "display", {"power": to_bool(p)}
        if action == "brightness":
            if p.lower() == "auto":
                return "settings", {"autoBrightness": True}
            n = int(max(0, min(255, to_number(p) or 0)))
            return "settings", {"autoBrightness": False, "brightness": n}
        if action in ("next", "previous", "prev"):
            return "apps/" + ("next" if action == "next" else "previous"), None
        if action == "switch":
            return "apps/switch", p
        if action == "dismiss":
            return "notify/dismiss", None
        if action == "reboot":
            return "device/reboot", None
        if action.startswith("indicator/"):
            n = action.split("/", 1)[1]
            if n not in ("1", "2", "3"):
                raise ValueError("Indikator %s ungültig (1-3)" % n)
            if p in ("", "0", "off", "aus"):
                return "indicators/" + n, ""
            return "indicators/" + n, obj_or("color")
        if action == "moodlight":
            if p in ("", "0", "off", "aus"):
                return "display/moodlight", ""
            return "display/moodlight", obj_or("color")
        if action == "sound":
            return "audio/play", (json.loads(p) if p[:1] in "{[" else p)
        if action == "volume":
            return "settings", {"volume": int(max(0, min(100, to_number(p) or 0)))}
        if action.startswith("raw/"):
            body = p
            if p[:1] in "{[":
                try:
                    body = json.loads(p)
                except ValueError:
                    pass
            return action[4:], body
        raise ValueError("Unbekannte Aktion: %s" % action)

    def process_queue(self):
        try:
            files = sorted(f for f in os.listdir(QUEUE_DIR) if f.endswith(".json"))
        except OSError:
            return
        for f in files[:50]:
            path = os.path.join(QUEUE_DIR, f)
            job = read_json(path, None)
            try:
                os.remove(path)
            except OSError:
                pass
            if isinstance(job, dict) and job.get("action"):
                with self.lock:
                    self.plugin_command("%s/%s" % (job.get("dev") or "all", job["action"]), wire(job.get("payload")))

    # ---- housekeeping ----------------------------------------------------------
    def reload_config(self):
        m = self._mtime()
        if m == self.cfg_mtime:
            return
        self.cfg_mtime = m
        if os.path.exists(CFG_FILE) and read_json(CFG_FILE, None) is None:
            # broken/half-written file: keep running with the old config instead of wiping all apps
            LOG.error("Konfiguration %s ist kein gültiges JSON - bisherige Einstellungen bleiben aktiv", CFG_FILE)
            return
        with self.lock:
            old = self.cfg
            self.cfg = load_config()
            set_loglevel(self.cfg.get("loglevel"))
            LOG.info("Konfiguration neu geladen (%d Uhren, %d Apps)", len(self.cfg["devices"]), len(self.cfg["apps"]))
            if mqtt_details(old) != mqtt_details(self.cfg) or old["topic"] != self.cfg["topic"]:
                self.mqtt_stop()
                self.mqtt_start()
            self.remove_stale(old)
            self.resubscribe()
            # changed apps/devices: send everything again
            self.shown = {}
            for app in self.cfg["apps"]:
                if app["enabled"]:
                    self.push_app(app, force=True)
            ids = {d["id"] for d in self.cfg["devices"]}
            for k in list(self.devstate):
                if k not in ids:
                    self.devstate.pop(k)
            for k in list(self.workers):
                if k not in ids:
                    self.stop_worker(k)
            app_ids = {a["id"] for a in self.cfg["apps"]}
            for k in list(self.appstate):
                if k not in app_ids:
                    self.appstate.pop(k)
            self.state_dirty = True

    def periodic(self):
        now = time.time()
        rep = to_number(self.cfg.get("republish_s")) or 0
        with self.lock:
            if rep >= 30:
                for app in self.cfg["apps"]:
                    if not app["enabled"]:
                        continue
                    due = [d for d in self.app_targets(app)
                           if now - (self.shown.get((app["id"], d["id"])) or {}).get("ts", 0) >= rep]
                    if due:
                        self.push_app(app, due, force=True)
            poll = max(5, to_number(self.cfg.get("poll_s")) or 30)
            if now - self.last_poll >= poll:
                self.last_poll = now
                for dev in self.devices():
                    if dev["transport"] == "http":
                        q = self.workers.get(dev["id"])
                        if q is None or q.qsize() < 5:      # no poll pile-up behind a dead clock
                            self.enqueue(dev, ("poll", dev))
                    else:
                        st = self.dstate(dev["id"])
                        # no status for a while and no LWT -> mark offline
                        if st.get("online") and st.get("ts") and now - st["ts"] > max(120, poll * 3):
                            self.set_online(dev, False)
                for k in [k for k, v in self.discovered.items() if now - v.get("seen", 0) > 3600]:
                    self.discovered.pop(k)
            # firmware releases: check twice a day in the background (GitHub API, no token needed)
            if now - (self.releases.get("checked") or 0) > 12 * 3600 and not (self.release_thread and self.release_thread.is_alive()):
                self.releases["checked"] = now          # also on failure: no retry storm
                self.release_thread = threading.Thread(target=self._check_releases, daemon=True)
                self.release_thread.start()
            for dev in self.devices():
                upd = update_info(dev, self.dstate(dev["id"]), self.releases)
                if upd.get("latest"):
                    self.publish_status(dev, "update", bool(upd.get("available")))
            # own thread: a hanging network share (backup target) must not block the clocks
            if now >= self.backup_check_at and not (self.backup_thread and self.backup_thread.is_alive()):
                self.backup_check_at = now + 3600
                self.backup_thread = threading.Thread(target=self._auto_backup, name="backup", daemon=True)
                self.backup_thread.start()

    def _auto_backup(self):
        try:
            BK.auto_all(read_json(CFG_FILE, {}) or {}, clock_settings_snapshot)
        except Exception as e:  # noqa: BLE001
            LOG.warning("Automatisches Backup: %s", e)

    def _check_releases(self):
        rel = check_releases()
        with self.lock:
            self.releases = rel
            self.state_dirty = True
        for fw, r in (rel.get("firmware") or {}).items():
            if r.get("error"):
                LOG.info("Firmware-Prüfung %s fehlgeschlagen: %s", FW.FIRMWARES.get(fw, fw), r["error"])
            else:
                LOG.info("Aktuelle Firmware %s: %s", FW.FIRMWARES.get(fw, fw), r.get("version"))

    def write_state(self):
        if not self.state_dirty:
            return
        self.state_dirty = False
        with self.lock:
            # serialise while holding the lock: MQTT/worker threads change these dicts concurrently
            apps = {}
            for k, v in self.appstate.items():
                apps[k] = {"val": v.get("val"), "num": v.get("num"), "ts": v.get("ts"),
                           "text": v.get("text"), "hist": v.get("hist")}
            updates = {d["id"]: update_info(d, self.dstate(d["id"]), self.releases) for d in self.cfg["devices"]}
            st = {"ts": time.time(), "mqtt": self.connected, "broker": "%s:%s" % (self.broker["host"], self.broker["port"]),
                  "devices": self.devstate, "apps": apps, "updates": updates,
                  "releases": self.releases, "queues": {k: q.qsize() for k, q in self.workers.items()},
                  "discovered": list(self.discovered.values())}
            text = json.dumps(st, ensure_ascii=False, default=str)
        try:
            tmp = "%s.%d.tmp" % (STATE_FILE, os.getpid())
            with open(tmp, "w", encoding="utf-8") as f:
                f.write(text)
            os.replace(tmp, STATE_FILE)
        except OSError as e:
            LOG.warning("state.json nicht schreibbar: %s", e)

    def run(self):
        os.makedirs(QUEUE_DIR, exist_ok=True)
        lockf = open(os.path.join(DATADIR, "daemon.lock"), "w")
        if fcntl:
            try:
                fcntl.flock(lockf, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except OSError:
                LOG.error("Daemon läuft bereits")
                return 1
        with open(os.path.join(DATADIR, "daemon.pid"), "w") as f:
            f.write(str(os.getpid()))

        def stop(*_):
            self.stopping = True
        signal.signal(signal.SIGTERM, stop)
        signal.signal(signal.SIGINT, stop)

        LOG.info("AWTRIX NG Manager startet (%d Uhren, %d Apps)", len(self.cfg["devices"]), len(self.cfg["apps"]))
        self.mqtt_start()
        last_hb = last_cfg = 0
        errors = 0
        while not self.stopping:
            now = time.time()
            try:
                self.process_queue()
                if now - last_cfg >= 2:
                    last_cfg = now
                    self.reload_config()
                    self.periodic()
                    self.write_state()
                errors = 0
            except Exception as e:  # noqa: BLE001 - never let one bad cycle kill the daemon
                errors += 1
                LOG.exception("Fehler in der Hauptschleife: %s", e)
                if errors > 50:
                    LOG.error("Zu viele Fehler in Folge - Daemon beendet sich (Watchdog startet neu)")
                    break
                time.sleep(1)
            if now - last_hb >= 10 and errors == 0:
                last_hb = now
                try:
                    with open(HEARTBEAT, "w") as f:
                        f.write(str(int(now)))
                except OSError:
                    pass
            time.sleep(0.3)
        LOG.info("AWTRIX NG Manager wird beendet")
        self.mqtt_stop()
        return 0


# --------------------------------------------------------------------------
# CLI
# --------------------------------------------------------------------------
def set_loglevel(level):
    LOG.setLevel(getattr(logging, str(level or "INFO").upper(), logging.INFO))


def setup_logging(to_file):
    os.makedirs(LOGDIR, exist_ok=True)
    fmt = logging.Formatter("%(asctime)s %(levelname)s %(message)s", "%Y-%m-%d %H:%M:%S")
    h = logging.handlers.RotatingFileHandler(LOG_FILE, maxBytes=512 * 1024, backupCount=1, encoding="utf-8") \
        if to_file else logging.StreamHandler(sys.stderr)
    h.setFormatter(fmt)
    LOG.addHandler(h)
    set_loglevel(load_config().get("loglevel"))


def cli_send(args):
    cfg = load_config()
    d = Daemon.__new__(Daemon)
    d.cfg = cfg
    devs = Daemon.find_devices(d, args.dev)
    if not devs:
        return {"ok": False, "error": "Gerät '%s' unbekannt" % args.dev}
    payload = args.payload
    if payload and payload.strip()[:1] in "{[":
        try:
            payload = json.loads(payload)
        except ValueError:
            return {"ok": False, "error": "Payload ist kein gültiges JSON"}
    results, warnings = {}, []
    # icon referenced in the payload -> make sure it is on the clocks (like the daemon does)
    icon = payload.get("icon") if isinstance(payload, dict) else None
    if icon and cfg.get("icon_autosync", True) and icon_is_reference(icon):
        lib = IC.Library(DATADIR)
        for x in devs:
            ip = cli_device_ip(x)
            files, err = device_icon_list(x, ip) if ip else (None, "keine IP")
            if files is not None:
                w = ensure_icon_on_device(lib, x, ip, str(icon), {os.path.splitext(f["name"])[0] for f in files})
                if w:
                    warnings.append(w)
    msgs = []
    for x in devs:
        try:
            msgs.append((x, command_for(x, args.cmd, payload)))
        except (ValueError, TypeError) as e:
            results[x["id"]] = "nicht unterstützt: %s" % e
    mq = [(x, m) for x, m in msgs if x["transport"] == "mqtt"]
    if mq:
        bd = mqtt_details(cfg)
        try:
            c = new_mqtt_client("awtrixng-cli-%d" % os.getpid())
            if bd.get("user"):
                c.username_pw_set(bd["user"], bd.get("password") or "")
            c.connect(bd["host"], int(bd["port"]), 30)
            c.loop_start()
            for x, (topic, body, method, path, hbody) in mq:
                if not x["prefix"]:
                    results[x["id"]] = "kein MQTT-Präfix"
                    continue
                info = c.publish("%s/%s" % (x["prefix"], topic), body, qos=0)
                info.wait_for_publish(3)
                results[x["id"]] = "gesendet (MQTT)"
            c.loop_stop()
            c.disconnect()
        except Exception as e:  # noqa: BLE001
            for x, _ in mq:
                results.setdefault(x["id"], "MQTT-Fehler: %s" % e)
    for x, (topic, body, method, path, hbody) in msgs:
        if x["transport"] != "http":
            continue
        ok, status, text = device_http(x, method, path, hbody, ip=cli_device_ip(x))
        results[x["id"]] = ("OK" if ok else "Fehler %s: %s" % (status, text[:200]))
    ok = all(str(v).startswith(("OK", "gesendet")) for v in results.values())
    return {"ok": ok, "results": results, "warnings": warnings}


def cli_device_ip(dev):
    if dev.get("ip"):
        return dev["ip"]
    state = read_json(STATE_FILE, {}) or {}
    return ((state.get("devices") or {}).get(dev["id"]) or {}).get("ip") or ""


def cli_devices(ref):
    d = Daemon.__new__(Daemon)
    d.cfg = load_config()
    return Daemon.find_devices(d, ref)


def cli_icons(args):
    lib = IC.Library(DATADIR)
    a = args.action
    if a == "icon-list":
        return {"ok": True, "icons": lib.list(), "pil": IC.Image is not None}
    if a == "icon-fetch":
        res, ok = {}, True
        for i in [x.strip() for x in re.split(r"[,;\s]+", args.ids) if x.strip()][:50]:
            try:
                lib.fetch_lametric(i, args.name if args.name else "")
                res[i] = "OK"
            except IC.IconError as e:
                res[i], ok = str(e), False
        return {"ok": ok, "results": res}
    if a == "icon-add":
        with open(args.file, "rb") as f:
            data = f.read()
        lib.store(args.name, data, "", {"source": "upload"})
        return {"ok": True}
    if a == "icon-delete":
        return {"ok": lib.delete(args.name)}
    if a == "icon-search":
        try:
            res, total = lib.lametric_search(args.q)
        except IC.IconError as e:
            return {"ok": False, "error": str(e)}
        return {"ok": True, "icons": res, "total": total}
    devs = cli_devices(args.dev)
    if not devs:
        return {"ok": False, "error": "Gerät '%s' unbekannt" % args.dev}
    if a == "icon-device":
        x = devs[0]
        files, err = device_icon_list(x, cli_device_ip(x))
        return {"ok": files is not None, "files": files or [], "error": err}
    if a == "icon-device-delete":
        x = devs[0]
        ok, status, text = device_icon_delete(x, cli_device_ip(x), args.name)
        return {"ok": ok, "error": "" if ok else "%s %s" % (status, text[:200])}
    if a == "icon-sync":
        names = [args.name] if args.name else [i["name"] for i in lib.list()]
        res = {}
        for x in devs:
            ip = cli_device_ip(x)
            files, err = device_icon_list(x, ip) if ip else (None, "keine IP-Adresse bekannt")
            if files is None:
                res[x["id"]] = "Icon-Liste nicht abrufbar: %s" % err
                continue
            have = {os.path.splitext(f["name"])[0] for f in files}
            before, errs = len(have), []
            for n in names:
                w = ensure_icon_on_device(lib, x, ip, n, have)
                if w:
                    errs.append(w)
            res[x["id"]] = "%d übertragen%s" % (len(have) - before - len(errs), ("; " + "; ".join(errs)) if errs else "")
        return {"ok": True, "results": res}
    return {"ok": False, "error": "unbekannte Aktion %s" % a}


def cli_explore(args):
    cfg = load_config()
    bd = mqtt_details(cfg)
    seen = {}
    c = new_mqtt_client("awtrixng-explore-%d" % os.getpid())
    if bd.get("user"):
        c.username_pw_set(bd["user"], bd.get("password") or "")

    def on_msg(cl, ud, msg):
        if len(seen) < 3000 or msg.topic in seen:
            seen[msg.topic] = msg.payload.decode("utf-8", "replace")[:2000]   # long enough for JSON payloads
    c.on_message = on_msg
    c.connect(bd["host"], int(bd["port"]), 30)
    c.subscribe(args.filter or "#", qos=0)
    c.loop_start()
    time.sleep(max(1, min(20, args.seconds)))
    c.loop_stop()
    c.disconnect()
    return {"ok": True, "topics": [{"topic": k, "value": seen[k]} for k in sorted(seen)]}


def cli_backup(args):
    a = args.action
    cfg = read_json(CFG_FILE, {}) or {}
    kind = "full" if args.type == "full" else "config"
    if a == "backup":                       # new backup as download file
        name, data = BK.create(kind, clock_settings_snapshot)
        os.makedirs(BK.BACKUP_DIR, exist_ok=True)
        BK.cleanup_downloads()
        path = os.path.join(BK.BACKUP_DIR, "download_" + name)
        with open(path, "wb") as fh:
            fh.write(data)
        return {"ok": True, "path": path, "name": name}
    if a == "backups":
        return {"ok": True, "backups": BK.list_backups(), "target": BK.target_info(cfg)}
    if a == "backup-path":
        return {"ok": True, "path": BK.target_backup_path(cfg, args.name) if args.src == "target" else BK.backup_path(args.name)}
    if a == "backup-delete":
        BK.delete_backup(args.name)
        return {"ok": True}
    if a == "backup-targets":
        return {"ok": True, "targets": BK.list_storages(), "storage_dir": BK.STORAGE_DIR}
    if a == "backup-target-test":
        return dict(BK.test_target(args.file), ok=True)
    if a == "backup-target-now":
        return {"ok": True, "file": BK.target_now(cfg, args.type or None, clock_settings_snapshot), "path": cfg.get("backup_target")}
    if a == "backup-inspect":
        m = BK.inspect(args.file)
        m.pop("entries", None)
        return dict(m, ok=True)
    if a == "restore":
        if args.src == "target":
            path = BK.target_backup_path(cfg, args.name)
        else:
            path = args.file if args.file and os.path.isabs(args.file) else BK.backup_path(args.name)
        res = BK.restore(path, "config" if args.type == "config" else "all")
        return {"ok": True, "restored": len(res["restored"]), "kind": res["manifest"].get("kind"),
                "created": res["manifest"].get("created")}
    if a == "clock-snapshot":
        s = BK.clock_snapshot(slug(args.dev))
        if not s:
            return {"ok": False, "error": "Kein gesicherter Stand dieser Uhr vorhanden (erst ein Komplett-Backup erstellen)"}
        out = dict(s)
        out["settings_ng"] = FW.a3_settings_to_ng(s["settings"]) if s.get("firmware") == FW.A3 else s["settings"]
        return dict(out, ok=True)
    return {"ok": False, "error": "unbekannte Aktion %s" % a}


def cli_flash(args):
    if args.action == "flash-info":
        rel = read_json(RELEASES_FILE, {}) or {}
        ng = (rel.get("firmware") or {}).get(FW.NG) or {}
        idx = flash_index()
        if idx:
            idx.pop("dir", None)
        return {"ok": True, "prepared": idx, "latest": ng.get("version"), "release_url": ng.get("url"),
                "tc002_zip": (ng.get("assets") or {}).get(TC002_USB_ZIP),
                "tc002_zip_size": (ng.get("sizes") or {}).get(TC002_USB_ZIP), "checked": rel.get("checked")}
    try:
        if args.action == "flash-prepare":
            idx = flash_prepare()
            idx.pop("dir", None)
            return {"ok": True, "prepared": idx}
        if args.action == "flash-package":
            path, name, idx = flash_package()
            return {"ok": True, "path": path, "name": name, "version": idx["version"]}
    except Exception as e:  # noqa: BLE001
        return {"ok": False, "error": str(e)}
    return {"ok": False, "error": "unbekannte Aktion %s" % args.action}


def fw_status_file(dev_id):
    return os.path.join(LOGDIR, "fwupdate_%s.json" % slug(dev_id))


def cli_firmware(args):
    if args.action == "fw-check":
        return {"ok": True, "releases": check_releases()}
    devs = cli_devices(args.dev)
    if not devs or args.dev in ("all", ""):
        return {"ok": False, "error": "Bitte genau eine Uhr angeben"}
    dev = devs[0]
    status = fw_status_file(dev["id"])

    def st(phase, text, ok=None):
        write_json_atomic(status, {"phase": phase, "msg": text, "ok": ok, "ts": time.time()})
        LOG.info("Firmware-Update %s: %s", dev["name"], text)

    ip = cli_device_ip(dev)
    if not ip:
        st("error", "Keine IP-Adresse der Uhr bekannt", False)
        return {"ok": False, "error": "Keine IP-Adresse der Uhr bekannt"}
    if dev["firmware"] == FW.A3:
        ok, code, text = device_http(dev, "POST", "/api/doupdate", "", timeout=15, ip=ip)
        st("done" if ok else "error", "Uhr lädt das Update selbst herunter und startet neu" if ok else
           "Uhr lehnt das Update ab: %s %s" % (code, text[:150]), ok)
        return {"ok": ok}
    state = ((read_json(STATE_FILE, {}) or {}).get("devices") or {}).get(dev["id"]) or {}
    rel = read_json(RELEASES_FILE, {}) or {}
    if not ((rel.get("firmware") or {}).get(FW.NG) or {}).get("assets"):
        rel = check_releases()
    ng = (rel.get("firmware") or {}).get(FW.NG) or {}
    image = firmware_image(dev, state)
    url = (ng.get("assets") or {}).get(image)
    if not url:
        st("error", "Release %s enthält keine Datei %s" % (ng.get("version") or "?", image), False)
        return {"ok": False, "error": "Firmware-Datei %s nicht gefunden" % image}
    st("download", "Lade %s %s …" % (image, ng.get("version")))
    try:
        data = download_asset(url, (ng.get("digests") or {}).get(image), limit=OTA_MAX.get(os.path.splitext(image)[1], 0) or 1)
    except Exception as e:  # noqa: BLE001
        st("error", "Download fehlgeschlagen: %s" % e, False)
        return {"ok": False, "error": str(e)}
    if not valid_ota(image, data):
        st("error", "Heruntergeladene Datei ist kein gültiges Update für diese Uhr (%d Bytes)" % len(data), False)
        return {"ok": False, "error": "ungültige Firmware-Datei"}
    st("upload", "Übertrage %d KB an die Uhr – nicht vom Strom trennen …" % (len(data) // 1024))
    body, ct = IC.multipart("firmware", image, data, "application/octet-stream")
    ok, code, text = device_http(dev, "POST", "/update", body, timeout=300, ip=ip, content_type=ct)
    if ok:
        st("done", "Update auf %s übertragen – die Uhr startet neu" % ng.get("version"), True)
    elif code == 0 and re.search(r"reset|closed|aborted|Remote end|timed out", text, re.I):
        # the clock often reboots before it answers
        st("done", "Übertragen, Uhr startet neu (Antwort abgebrochen) – Version in der Übersicht prüfen", True)
        ok = True
    else:
        st("error", "Uhr meldet Fehler: %s %s" % (code, text[:200]), False)
    return {"ok": ok}


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("action")
    ap.add_argument("--dev", default="all")
    ap.add_argument("--cmd", default="")
    ap.add_argument("--payload", default="")
    ap.add_argument("--seconds", type=int, default=5)
    ap.add_argument("--filter", default="#")
    ap.add_argument("--ids", default="")
    ap.add_argument("--name", default="")
    ap.add_argument("--file", default="")
    ap.add_argument("--q", default="")
    ap.add_argument("--type", default="")           # backup: config | full ; restore: all | config
    ap.add_argument("--src", default="")            # "" = local backups, "target" = backup target (PC/NAS/USB)
    args = ap.parse_args()
    if args.action == "daemon":
        setup_logging(True)
        return Daemon().run()
    setup_logging(True)
    try:
        if args.action == "send":
            res = cli_send(args)
        elif args.action.startswith("icon-"):
            res = cli_icons(args)
        elif args.action.startswith("fw-"):
            res = cli_firmware(args)
        elif args.action.startswith("flash-"):
            res = cli_flash(args)
        elif args.action.startswith(("backup", "restore", "clock-snapshot")):
            try:
                res = cli_backup(args)
            except BK.BackupError as e:
                res = {"ok": False, "error": str(e)}
        elif args.action == "explore":
            res = cli_explore(args)
        elif args.action == "mqtt-info":
            d = mqtt_details(load_config())
            res = {"ok": True, "host": d["host"], "port": d["port"], "user": d.get("user") or "",
                   "password": d.get("password") or ""}
        else:
            res = {"ok": False, "error": "unbekannte Aktion %s" % args.action}
    except Exception as e:  # noqa: BLE001
        LOG.exception("CLI %s", args.action)
        res = {"ok": False, "error": str(e)}
    print(json.dumps(res, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    sys.exit(main() or 0)
