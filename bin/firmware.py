# -*- coding: utf-8 -*-
"""
Firmware abstraction: the plugin works internally with AWTRIX NG commands and payloads
(<prefix>/cmd/<cmd>, keys like textColor/durationMs). For clocks running AWTRIX 3
(also "AWTRIX Light", the first firmware generation for the Ulanzi TC001) they are
translated here into the AWTRIX 3 API (<prefix>/<topic>, HTTP POST /api/..., keys like color/duration).

AWTRIX 3 facts taken from the firmware source (Blueforcer/awtrix3):
  * custom app delete = empty payload; the device removes every app whose name STARTS WITH the name
  * stats keys: bat, lux, temp, hum, uptime, wifi_signal, app, version, ip_address, matrix, bri, uid
  * <prefix>/stats/currentApp, <prefix>/stats/buttonLeft|buttonSelect|buttonRight ("1"/"0"),
    <prefix>/stats/device "online"/"offline" (LWT, only without HA discovery)
"""
import json
import math
import urllib.parse

NG = "ng"
A3 = "awtrix3"
FIRMWARES = {NG: "AWTRIX NG", A3: "AWTRIX 3 / Light"}


def _num(v, default=None):
    try:
        return float(v)
    except (TypeError, ValueError):
        return default


def _hex(c):
    """colour for AWTRIX 3 text fragments: hex without '#'"""
    if isinstance(c, str):
        return c.lstrip("#")
    if isinstance(c, (list, tuple)) and len(c) == 3:
        return "%02X%02X%02X" % tuple(int(x) for x in c)
    if isinstance(c, int):
        return "%06X" % c
    return "FFFFFF"


DRAW_MAP = {"pixel": "dp", "line": "dl", "rect": "dr", "rectFill": "df", "circle": "dc",
            "circleFill": "dfc", "text": "dt", "bitmap": "db"}
SIMPLE_KEYS = {   # NG -> AWTRIX 3, same meaning
    "textOffsetX": "textOffset", "textBlinkMs": "blinkText", "textFadeMs": "fadeText",
    "textInFront": "topText", "backgroundColor": "background", "barChart": "bar", "lineChart": "line",
    "chartAutoscale": "autoscale", "progressColor": "progressC", "progressTrackColor": "progressBC",
}
NG_ONLY = {"iconGap", "iconOffsetX", "icons", "font", "palette", "paletteBlend", "paletteSpan",
           "paletteSpeed", "chartColor", "effectSpeed"}


def a3_payload(p):
    """AWTRIX NG app/notification payload -> AWTRIX 3 custom/notify payload."""
    if not isinstance(p, dict):
        return p
    out = {}
    for k, v in p.items():
        if k == "text" and isinstance(v, list):
            out["text"] = [{"t": f.get("text", ""), "c": _hex(f.get("color", "FFFFFF"))} for f in v if isinstance(f, dict)]
        elif k == "textColor":
            if v == "palette":
                out["rainbow"] = True
            elif v is not None:
                out["color"] = v
        elif k == "durationMs":
            n = _num(v, 0)
            if n > 0:
                out["duration"] = max(1, int(math.ceil(n / 1000.0)))
        elif k == "lifetimeMs":
            n = _num(v, 0)
            if n > 0:
                out["lifetime"] = max(1, int(math.ceil(n / 1000.0)))
        elif k == "lifetimeExpiry":
            out["lifetimeMode"] = 1 if v == "mark" else 0
        elif k == "iconMode":
            out["pushIcon"] = {"fixed": 0, "pushOnce": 1, "push": 2}.get(v, 0)
        elif k == "textAlign":
            out["center"] = v == "center"
        elif k == "textCase":
            out["textCase"] = {"inherit": 0, "upper": 1, "asTyped": 2}.get(v, 0)
        elif k == "scroll":
            mode = v if isinstance(v, str) else (v or {}).get("mode")
            if mode == "static":
                out["noScroll"] = True
            if isinstance(v, dict) and v.get("speed") is not None:
                out["scrollSpeed"] = v["speed"]
        elif k == "sound":
            if isinstance(v, list):
                v = v[0] if v else ""
            if isinstance(v, dict):
                if v.get("rtttl"):
                    out["rtttl"] = v["rtttl"]
                elif v.get("file") or v.get("track") is not None:
                    out["sound"] = str(v.get("file") or "%04d" % int(v["track"]))
                if v.get("loop"):
                    out["loopSound"] = True
            elif v:
                out["sound"] = str(v)
        elif k == "draw" and isinstance(v, list):
            cmds = []
            for d in v:
                if isinstance(d, list) and d and d[0] in DRAW_MAP:
                    cmds.append({DRAW_MAP[d[0]]: d[1:]})
                elif isinstance(d, dict):
                    cmds.append(d)
            out["draw"] = cmds
        elif k in SIMPLE_KEYS:
            out[SIMPLE_KEYS[k]] = v
        elif k in NG_ONLY or k == "name":
            continue
        else:
            out[k] = v          # identical keys (icon, progress, effect, overlay, repeat, hold, stack, wakeup ...)
    return out


SETTINGS_MAP = {   # NG -> AWTRIX 3
    "brightness": "BRI", "autoBrightness": "ABRI", "autoTransition": "ATRANS", "textColor": "TCOL",
    "transitionDurationMs": "TSPEED", "uppercase": "UPPERCASE", "useCelsius": "CEL", "blockNavigation": "BLOCKN",
    "timeMode": "TMODE", "overlay": "OVERLAY",
}


def a3_settings(p):
    out = {}
    if not isinstance(p, dict):
        return out
    for k, v in p.items():
        if k in SETTINGS_MAP:
            out[SETTINGS_MAP[k]] = v
        elif k == "appDurationMs":
            out["ATIME"] = max(1, int(round(_num(v, 7000) / 1000.0)))
        elif k == "volume":
            out["VOL"] = int(round(max(0, min(100, _num(v, 60))) * 30 / 100.0))
        elif k.isupper():
            out[k] = v          # already an AWTRIX 3 key (e.g. settings restored from a backup)
    if "time24h" in p or "timeShowSeconds" in p:
        h24, sec = p.get("time24h", True), p.get("timeShowSeconds", False)
        out["TFORMAT"] = ("%H:%M:%S" if sec else "%H:%M") if h24 else ("%l:%M:%S" if sec else "%l:%M %p")
    return out


def a3_settings_to_ng(s):
    """AWTRIX 3 /api/settings -> NG names (for the settings form of the web UI)"""
    out = {}
    rev = {v: k for k, v in SETTINGS_MAP.items()}
    for k, v in (s or {}).items():
        if k in rev:
            out[rev[k]] = v
    if "ATIME" in s:
        out["appDurationMs"] = int(_num(s["ATIME"], 7)) * 1000
    if "VOL" in s:
        out["volume"] = int(round(_num(s["VOL"], 0) * 100 / 30.0))
    if "TFORMAT" in s:
        out["time24h"] = "%H" in str(s["TFORMAT"])
        out["timeShowSeconds"] = "%S" in str(s["TFORMAT"])
    return out


def _dump(p):
    if p is None:
        return ""
    if isinstance(p, (dict, list, bool, int, float)):
        return json.dumps(p, ensure_ascii=False)
    return str(p)


def a3_command(cmd, payload):
    """NG command -> (mqtt sub-topic, http method, http path, body) for AWTRIX 3.
    Raises ValueError for commands AWTRIX 3 does not support."""
    q = lambda s: urllib.parse.quote(s, safe="")  # noqa: E731
    body = _dump(payload)
    empty = body.strip() in ("", "{}")

    def same(topic, data):
        d = _dump(data)
        return topic, "POST", "/api/" + topic, d

    if cmd == "notify":
        return same("notify", a3_payload(payload) if isinstance(payload, dict) else payload)
    if cmd.startswith("notify/dismiss"):
        return "notify/dismiss", "POST", "/api/notify/dismiss", ""
    if cmd.startswith("apps/pushed/"):
        name = cmd[len("apps/pushed/"):]
        data = "" if empty else _dump(a3_payload(payload) if isinstance(payload, dict) else payload)
        return "custom/" + name, "POST", "/api/custom?name=" + q(name), data
    if cmd == "apps/switch":
        name = payload.get("name") if isinstance(payload, dict) else str(payload or "").strip()
        if body.lstrip().startswith("{") and not isinstance(payload, dict):
            name = json.loads(body).get("name")
        return same("switch", {"name": name})
    if cmd == "apps/next":
        return "nextapp", "POST", "/api/nextapp", ""
    if cmd == "apps/previous":
        return "previousapp", "POST", "/api/previousapp", ""
    if cmd.startswith("apps/") and cmd.endswith("/enabled"):
        name = cmd[5:-8]
        show = str(body).strip().lower() in ("true", "1", "on")
        return same("apps", [{"name": name, "show": show}])
    if cmd == "settings":
        return same("settings", a3_settings(payload if isinstance(payload, dict) else json.loads(body or "{}")))
    if cmd == "display":
        p = payload if isinstance(payload, dict) else json.loads(body or "{}")
        if "power" in p:
            return same("power", {"power": bool(p["power"])})
        if "overlay" in p:
            return same("settings", {"OVERLAY": p["overlay"] or "clear"})
        raise ValueError("display: nur power/overlay werden von AWTRIX 3 unterstützt")
    if cmd == "display/moodlight":
        return same("moodlight", "" if empty else payload)
    if cmd.startswith("indicators/"):
        n = cmd.split("/", 1)[1]
        if empty:
            data = {"color": "0"}
        else:
            p = payload if isinstance(payload, dict) else {"color": payload}
            data = {"color": p.get("color", "0")}
            if p.get("blinkMs"):
                data["blink"] = p["blinkMs"]
            if p.get("fadeMs"):
                data["fade"] = p["fadeMs"]
        return same("indicator" + n, data)
    if cmd == "audio/play":
        s = payload[0] if isinstance(payload, list) and payload else payload
        if isinstance(s, dict) and s.get("rtttl"):
            return "rtttl", "POST", "/api/rtttl", s["rtttl"]
        if isinstance(s, dict):
            s = s.get("file") or ("%04d" % int(s["track"]) if s.get("track") is not None else "")
        return same("sound", {"sound": str(s or "")})
    if cmd == "device/reboot":
        return "reboot", "POST", "/api/reboot", ""
    if cmd == "device/sleep":
        p = payload if isinstance(payload, dict) else json.loads(body or "{}")
        return same("sleep", {"sleep": max(1, int(_num(p.get("durationMs"), 60000) / 1000))})
    raise ValueError("Befehl %s wird von AWTRIX 3 nicht unterstützt" % cmd)


A3_STATS = {   # AWTRIX 3 stats key -> NG device-state key
    "bat": "batteryPercent", "lux": "lightLevel", "temp": "temperature", "hum": "humidity",
    "app": "currentApp", "matrix": "matrixPower", "bri": "brightness", "wifi_signal": "wifiRssi",
    "version": "version", "ip_address": "ipAddress", "uptime": "uptimeSeconds", "uid": "uid",
}


def a3_stats_to_ng(s):
    if not isinstance(s, dict):
        return {}
    out = {ng: s[k] for k, ng in A3_STATS.items() if k in s}
    if isinstance(out.get("ipAddress"), (list, int)):
        out["ipAddress"] = str(out["ipAddress"])
    return out


def looks_like_a3_stats(s):
    return isinstance(s, dict) and "uid" in s and ("wifi_signal" in s or "matrix" in s) and "boardType" not in s


# HTTP paths of read-only views (web UI) and the icon file manager
PATHS = {
    NG: {"screen": "/api/v1/display/screen", "settings": "/api/v1/settings", "apps": "/api/v1/apps",
         "device": "/api/v1/device", "icons": "/api/v1/files?dir=/ICONS"},
    A3: {"screen": "/api/screen", "settings": "/api/settings", "apps": "/api/apps",
         "device": "/api/stats", "icons": "/list?dir=/ICONS"},
}
