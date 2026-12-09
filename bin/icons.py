# -*- coding: utf-8 -*-
"""
Icon library of the plugin: LaMetric icons (by numeric ID) and own uploads are kept in
<data>/icons/<name>.gif|.jpg and uploaded to the clocks on demand.

  * LaMetric: https://developer.lametric.com/content/apps/icon_thumbs/<id> delivers a GIF
    (animated icons) or PNG (still icons). AWTRIX NG refuses PNG and AWTRIX 3 only renders
    8-bit GIFs without transparency -> everything is converted to a GIF on a black background
    (needs python3-pil; without Pillow, GIF and JPEG files are stored unchanged).
  * Upload: AWTRIX NG  POST /api/v1/files?dir=/ICONS  (multipart field "file")
            AWTRIX 3   POST /edit                    (multipart field "image", filename "ICONS/<file>")
"""
import io
import json
import os
import re
import time
import urllib.error
import urllib.request
import uuid

LAMETRIC_ICON_URL = "https://developer.lametric.com/content/apps/icon_thumbs/%s"
LAMETRIC_THUMB_URL = "https://developer.lametric.com/content/apps/icon_thumbs/%s_icon_thumb.%s"
LAMETRIC_API = "https://developer.lametric.com/api/v2/icons?page=%d&page_size=%d"
LAMETRIC_CACHE_VERSION = 2
LAMETRIC_MAX_PAGES = 100
UA = "Mozilla/5.0 (compatible; LoxBerry-AWTRIX-Plugin)"
NAME_RE = re.compile(r"^[A-Za-z0-9_-]{1,40}$")

try:
    from PIL import Image, ImageSequence  # type: ignore
except ImportError:  # pragma: no cover
    Image = None


class IconError(Exception):
    pass


class Library:
    def __init__(self, datadir):
        self.dir = os.path.join(datadir, "icons")
        self.index_file = os.path.join(self.dir, "index.json")
        self.lametric_cache = os.path.join(datadir, "lametric_index.json")

    # ---- index --------------------------------------------------------------
    def index(self):
        try:
            with open(self.index_file, "r", encoding="utf-8") as f:
                d = json.load(f)
            return d if isinstance(d, dict) else {}
        except (OSError, ValueError):
            return {}

    def _save_index(self, idx):
        os.makedirs(self.dir, exist_ok=True)
        tmp = self.index_file + ".tmp"
        with open(tmp, "w", encoding="utf-8") as f:
            json.dump(idx, f, ensure_ascii=False, indent=1)
        os.replace(tmp, self.index_file)

    def file(self, name):
        """local path of an icon or None"""
        name = str(name)
        if not NAME_RE.match(name):
            return None
        for ext in (".gif", ".jpg"):
            p = os.path.join(self.dir, name + ext)
            if os.path.isfile(p):
                return p
        return None

    def list(self):
        idx = self.index()
        out = []
        for f in sorted(os.listdir(self.dir)) if os.path.isdir(self.dir) else []:
            name, ext = os.path.splitext(f)
            if ext not in (".gif", ".jpg"):
                continue
            e = dict(idx.get(name) or {})
            e.update({"name": name, "file": f, "size": os.path.getsize(os.path.join(self.dir, f))})
            out.append(e)
        return out

    def delete(self, name):
        p = self.file(name)
        if p:
            os.remove(p)
        idx = self.index()
        idx.pop(str(name), None)
        self._save_index(idx)
        return bool(p)

    # ---- add ------------------------------------------------------------------
    def store(self, name, data, ctype="", meta=None):
        if not NAME_RE.match(str(name)):
            raise IconError("Ungültiger Icon-Name '%s' (erlaubt: A-Z a-z 0-9 _ -)" % name)
        blob, ext, size = normalize(data, ctype)
        os.makedirs(self.dir, exist_ok=True)
        for old in (".gif", ".jpg"):
            p = os.path.join(self.dir, name + old)
            if os.path.exists(p):
                os.remove(p)
        path = os.path.join(self.dir, name + ext)
        with open(path, "wb") as f:
            f.write(blob)
        idx = self.index()
        e = dict(meta or {})
        e.update({"added": int(time.time()), "width": size[0], "height": size[1]})
        idx[name] = e
        self._save_index(idx)
        return path

    def fetch_lametric(self, icon_id, title=""):
        icon_id = str(icon_id).strip()
        if not icon_id.isdigit():
            raise IconError("LaMetric-ID muss eine Zahl sein: %s" % icon_id)
        req = urllib.request.Request(LAMETRIC_ICON_URL % icon_id, headers={"User-Agent": UA})
        try:
            with urllib.request.urlopen(req, timeout=15) as r:
                data, ctype = r.read(), r.headers.get("Content-Type", "")
        except Exception as e:  # noqa: BLE001
            raise IconError("LaMetric-Icon %s nicht ladbar: %s" % (icon_id, e))
        if not data or "html" in ctype:
            raise IconError("LaMetric-Icon %s existiert nicht" % icon_id)
        return self.store(icon_id, data, ctype, {"source": "lametric", "lametric_id": int(icon_id),
                                                  "title": title, "animated": "gif" in ctype})

    def ensure(self, name):
        """local file for an icon name; numeric names are downloaded from LaMetric if missing"""
        p = self.file(name)
        if p or not str(name).isdigit():
            return p
        return self.fetch_lametric(name)

    # ---- LaMetric gallery search -------------------------------------------------
    def lametric_search(self, query, limit=150):
        idx = self._lametric_index()
        q = str(query or "").strip().lower()
        words = q.split()
        res = []
        for i, title, anim in idx:
            t = title.lower()
            if not q or q == str(i) or all(w in t for w in words):
                res.append(_entry(i, title, anim))
                if len(res) >= limit:
                    break
        if q.isdigit() and not any(str(e["id"]) == q for e in res):
            # unknown to the gallery list (new or private icon): offer the ID directly
            res.insert(0, {"id": int(q), "title": "LaMetric-ID %s" % q, "animated": False,
                           "thumb": LAMETRIC_ICON_URL % q})
        return res, len(idx)

    def _read_cache(self):
        """-> (items, age_s) or (None, None); caches of older plugin versions count as missing"""
        try:
            with open(self.lametric_cache, "r", encoding="utf-8") as f:
                d = json.load(f)
            if isinstance(d, dict) and d.get("v") == LAMETRIC_CACHE_VERSION and d.get("items"):
                return d["items"], time.time() - os.path.getmtime(self.lametric_cache)
        except (OSError, ValueError):
            pass
        return None, None

    def _lametric_index(self):
        cached, age = self._read_cache()
        if cached is not None and age < 7 * 86400:
            return cached
        try:
            items = fetch_lametric_list()
        except Exception as e:  # noqa: BLE001
            if cached:                       # outdated list is better than none
                return cached
            raise IconError("LaMetric-Iconliste nicht ladbar: %s" % e)
        if cached and len(items) < len(cached) // 2:
            return cached                    # implausibly short answer -> keep the old list
        os.makedirs(os.path.dirname(self.lametric_cache), exist_ok=True)
        tmp = self.lametric_cache + ".tmp"
        with open(tmp, "w", encoding="utf-8") as f:
            json.dump({"v": LAMETRIC_CACHE_VERSION, "time": int(time.time()), "items": items}, f,
                      ensure_ascii=False, separators=(",", ":"))
        os.replace(tmp, self.lametric_cache)
        return items


def _entry(icon_id, title, anim):
    return {"id": icon_id, "title": title, "animated": anim,
            "thumb": LAMETRIC_THUMB_URL % (icon_id, "gif" if anim else "png")}


def fetch_lametric_list(page_size=5000, opener=None):
    """Complete LaMetric gallery as [[id, title, animated], ...].

    The API's meta block is not reliable (it reports total_icon_count=2000 and page_count=1
    although there are > 70000 icons), so we page until an empty page or HTTP 404."""
    opener = opener or urllib.request.urlopen
    seen, items = set(), []
    for page in range(LAMETRIC_MAX_PAGES):
        req = urllib.request.Request(LAMETRIC_API % (page, page_size), headers={"User-Agent": UA})
        try:
            with opener(req, timeout=60) as r:
                d = json.loads(r.read().decode("utf-8"))
        except urllib.error.HTTPError as e:
            if e.code == 404 and page > 0:   # "Icons not found" = past the last page
                break
            raise
        data = d.get("data") or []
        new = 0
        for it in data:
            i = it.get("id")
            if not isinstance(i, int) or i in seen:
                continue
            seen.add(i)
            new += 1
            items.append([i, str(it.get("title") or ""), it.get("type") == "movie"])
        if not data or not new:              # end reached / API repeats itself
            break
    if not items:
        raise IconError("LaMetric hat keine Icons geliefert")
    items.sort(key=lambda e: e[0])
    return items


def normalize(data, ctype=""):
    """-> (bytes, extension, (w, h)). GIF without transparency on black where possible."""
    is_gif = data[:3] == b"GIF"
    is_jpg = data[:2] == b"\xff\xd8"
    if Image is None:
        if is_gif:
            return data, ".gif", _gif_size(data)
        if is_jpg:
            return data, ".jpg", (0, 0)
        raise IconError("PNG/andere Formate brauchen das Paket python3-pil")
    try:
        im = Image.open(io.BytesIO(data))
    except Exception as e:  # noqa: BLE001
        raise IconError("Kein gültiges Bild: %s" % e)
    frames, durations = [], []
    for fr in ImageSequence.Iterator(im):
        rgba = fr.convert("RGBA")
        bg = Image.new("RGBA", rgba.size, (0, 0, 0, 255))
        bg.alpha_composite(rgba)
        frames.append(bg.convert("RGB"))
        durations.append(int(fr.info.get("duration") or 100))
        if len(frames) >= 64:
            break
    w, h = frames[0].size
    if h > 16 or w > 64:      # far too big for a pixel clock -> scale to 8 px height
        nw = max(1, int(round(w * 8.0 / h)))
        frames = [f.resize((nw, 8), getattr(Image, "Resampling", Image).NEAREST) for f in frames]
        w, h = nw, 8
    if is_jpg and len(frames) == 1 and w <= 8 and h <= 8:
        return data, ".jpg", (w, h)
    # Pillow >= 9.1 has the enums, older versions (Debian Buster/Bullseye) only the module constants
    adaptive = getattr(Image, "Palette", Image).ADAPTIVE
    pal = [f.convert("P", palette=adaptive, colors=255) for f in frames]
    out = io.BytesIO()
    if len(pal) > 1:
        pal[0].save(out, "GIF", save_all=True, append_images=pal[1:], duration=durations, loop=0, disposal=1)
    else:
        pal[0].save(out, "GIF")
    return out.getvalue(), ".gif", (w, h)


def _gif_size(data):
    try:
        return data[6] | data[7] << 8, data[8] | data[9] << 8
    except IndexError:
        return 0, 0


def multipart(field, filename, data, ctype):
    boundary = "----awtrix" + uuid.uuid4().hex
    head = ('--%s\r\nContent-Disposition: form-data; name="%s"; filename="%s"\r\nContent-Type: %s\r\n\r\n'
            % (boundary, field, filename, ctype)).encode("utf-8")
    body = head + data + ("\r\n--%s--\r\n" % boundary).encode("utf-8")
    return body, "multipart/form-data; boundary=" + boundary
