# Executed from test_awtrix.py (shares A, _Resp ...): USB first install (flash) support
import hashlib as _hl
import zipfile as _zf2

img4 = bytearray(b"\xff" * 0x20000); img4[0x1000] = 0xE9           # merged image: bootloader at 0x1000
img8 = bytearray(b"\xff" * 0x20000); img8[0x1000] = 0xE9
zbuf = _io2.BytesIO()
with _zf2.ZipFile(zbuf, "w") as zz:
    zz.writestr("usb/usb-awtrix-ng-4mb.bin", bytes(img4))        # sub folder inside the archive is fine
    zz.writestr("usb-awtrix-ng-8mb.bin", bytes(img8))
    zz.writestr("../usb-awtrix-ng-16mb.bin.evil", b"x")           # never extracted
    zz.writestr("readme.txt", b"hi")
usb_zip = zbuf.getvalue()
digest = "sha256:" + _hl.sha256(usb_zip).hexdigest()
downloads = []
def flash_urlopen(req, timeout=0):
    url = req.full_url if hasattr(req, "full_url") else req
    if "api.github.com" in url:
        assets = [{"name": "usb-awtrix-ng.zip", "browser_download_url": "https://dl/usb.zip", "digest": DIG[0], "size": len(usb_zip)},
                  {"name": "usb-awtrix-ng-tc002.zip", "browser_download_url": "https://dl/tc002.zip", "size": 4000000},
                  {"name": "awtrix-ng-tc002.awup", "browser_download_url": "https://dl/x.awup"},
                  {"name": "licenses-awtrix-ng.zip", "browser_download_url": "https://dl/lic.zip"}]
        return _Resp(json.dumps({"tag_name": VER[0], "html_url": "https://rel", "assets": assets}).encode())
    downloads.append(url)
    assert url == "https://dl/usb.zip", url
    return _Resp(usb_zip)
DIG, VER = [digest], ["v1.2.3"]
A.urllib.request.urlopen = flash_urlopen

idx = A.flash_prepare()
assert idx["version"] == "v1.2.3" and idx["assets"] == ["usb-awtrix-ng-4mb.bin", "usb-awtrix-ng-8mb.bin"], idx
assert idx["tc002_zip"] == "https://dl/tc002.zip"
assert open(os.path.join(idx["dir"], "usb-awtrix-ng-4mb.bin"), "rb").read() == bytes(img4)
assert not any(f.endswith(".evil") for f in os.listdir(idx["dir"])) and not os.path.exists(os.path.join(A.DATADIR, "usb-awtrix-ng-16mb.bin.evil"))
rel = json.load(open(A.RELEASES_FILE, encoding="utf-8"))["firmware"]["ng"]
assert "licenses-awtrix-ng.zip" not in rel["assets"] and rel["digests"]["usb-awtrix-ng.zip"] == digest
A.flash_prepare()
assert len(downloads) == 1, "same version is not downloaded again"
assert A.flash_index()["version"] == "v1.2.3"

info = A.cli_flash(types.SimpleNamespace(action="flash-info"))
assert info["prepared"]["version"] == "v1.2.3" and info["tc002_zip_size"] == 4000000 and "dir" not in info["prepared"]

# --- offline package for the PC
path, name, _ = A.flash_package()
assert name == "awtrix-ng-v1_2_3-tc001-usb.zip" or name.startswith("awtrix-ng-v1"), name
pz = _zf2.ZipFile(path)
names = set(pz.namelist())
assert {"usb-awtrix-ng-4mb.bin", "usb-awtrix-ng-8mb.bin", "flash_windows.bat", "flash_linux_mac.sh", "ANLEITUNG.txt"} == names, names
bat = pz.read("flash_windows.bat")
assert b"\r\n" in bat and b"\n" not in bat.replace(b"\r\n", b""), "bat needs CRLF only"
bat.decode("ascii")                                                   # plain ASCII for cmd.exe
assert b"v1.2.3" in bat and b"--baud 460800 write_flash 0x0" in bat and b"read_flash 0x0 %LEN%" in bat
sh = pz.read("flash_linux_mac.sh").decode()
assert "${SIZE}" in sh and "v1.2.3" in sh and "\r" not in sh, "shell braces survive, no CRLF"
assert (pz.getinfo("flash_linux_mac.sh").external_attr >> 16) & 0o111, "executable"
readme = pz.read("ANLEITUNG.txt").decode("utf-8")
assert "192.168.4.1" in readme and "usb-awtrix-ng-4mb.bin, usb-awtrix-ng-8mb.bin" in readme
pz.close()

# --- new release replaces the old one; broken download is refused
VER[0] = "v1.3.0"
img4[0x1000] = 0x00                                                   # no bootloader -> not an ESP32 image
zbuf = _io2.BytesIO()
with _zf2.ZipFile(zbuf, "w") as zz:
    zz.writestr("usb-awtrix-ng-4mb.bin", bytes(img4))
usb_zip = zbuf.getvalue()
DIG[0] = "sha256:" + _hl.sha256(usb_zip).hexdigest()
try:
    A.flash_prepare(); raise SystemExit("invalid image must fail")
except ValueError as e:
    assert "kein gültiges ESP32-Image" in str(e), e
DIG[0] = "sha256:" + "0" * 64
try:
    A.flash_prepare(); raise SystemExit("wrong checksum must fail")
except ValueError as e:
    assert "Prüfsumme" in str(e), e
img4[0x1000] = 0xE9
zbuf = _io2.BytesIO()
with _zf2.ZipFile(zbuf, "w") as zz:
    zz.writestr("usb-awtrix-ng-4mb.bin", bytes(img4))
usb_zip = zbuf.getvalue()
DIG[0] = "sha256:" + _hl.sha256(usb_zip).hexdigest()
idx2 = A.flash_prepare()
assert idx2["version"] == "v1.3.0" and A.flash_index()["version"] == "v1.3.0"
assert [d for d in os.listdir(A.FLASH_DIR) if os.path.isdir(os.path.join(A.FLASH_DIR, d))] == [os.path.basename(idx2["dir"])], "old version removed"
A.urllib.request.urlopen = _old_open
print("Flashen OK")
