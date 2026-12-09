<?php
require_once "loxberry_web.php";
require_once "common.php";

$tab = isset($_GET['tab']) ? $_GET['tab'] : 'overview';
$tabs = array('overview' => 'Übersicht', 'devices' => 'Uhren', 'apps' => 'Apps', 'icons' => 'Icons', 'settings' => 'Einstellungen', 'backup' => 'Backup', 'flash' => 'Flashen',
              'loxone' => 'Loxone', 'log' => 'Log');
if (!isset($tabs[$tab])) $tab = 'overview';
$navbar = array();
$i = 1;
foreach ($tabs as $k => $label) {
    $navbar[$i] = array('Name' => $label, 'URL' => 'index.php?tab=' . $k);
    if ($k == $tab) $navbar[$i]['active'] = true;
    $i++;
}
LBWeb::lbheader("AWTRIX Manager", "", "help.html");
$cfg = aw_config();
if (empty($cfg['api_key'])) {
    $cfg['api_key'] = bin2hex(random_bytes(12));
    aw_save_config($cfg);
}
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$apiBase = $scheme . '://' . $_SERVER['HTTP_HOST'] . '/plugins/' . basename(LBPHTMLDIR) . '/api.php';
$pluginVersion = '?';
if (class_exists('LBSystem') && method_exists('LBSystem', 'plugindata')) {
    $pd = LBSystem::plugindata();
    if (is_array($pd) && !empty($pd['PLUGINDB_VERSION'])) $pluginVersion = $pd['PLUGINDB_VERSION'];
}
?>
<style>
.aw-card{border:1px solid #ccc;border-radius:6px;padding:12px 16px;margin:12px 0;background:#fafafa}
.aw-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(460px,1fr));gap:12px}
.aw-cards .aw-card{margin:0}
.aw-head{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px}
.aw-head h3{margin:0;font-size:17px}
.aw-badge{display:inline-block;padding:2px 8px;border-radius:10px;font-size:12px;background:#eceff1;color:#455a64}
.aw-badge.on{background:#e8f5e9;color:#2e7d32}.aw-badge.off{background:#ffebee;color:#c62828}
.aw-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:2px 12px;font-size:13px;margin:8px 0}
.aw-grid div{border-bottom:1px dotted #ddd;padding:2px 0}.aw-grid b{font-weight:normal;color:#777;margin-right:4px}
.aw-btn{display:inline-block;margin:2px;padding:5px 10px;border:1px solid #6dac20;border-radius:4px;background:#fff;color:#333;cursor:pointer;font-size:13px}
.aw-btn:hover{background:#6dac20;color:#fff}.aw-btn.red{border-color:#c62828}.aw-btn.red:hover{background:#c62828}
.aw-btn.pri{background:#6dac20;color:#fff}
.aw-in{padding:4px 6px;border:1px solid #bbb;border-radius:3px;font-size:13px;box-sizing:border-box}
.aw-tbl{border-collapse:collapse;width:100%;font-size:13px}
.aw-tbl th,.aw-tbl td{border-bottom:1px solid #ddd;padding:4px 6px;text-align:left;vertical-align:middle}
.aw-tbl th{background:#f0f0f0}
.aw-tbl input.aw-in,.aw-tbl select.aw-in{width:100%}
.aw-form{display:grid;grid-template-columns:200px 1fr;gap:6px 12px;align-items:center;font-size:13px}
.aw-form label{color:#555}.aw-form .aw-in{width:100%;max-width:520px}
.aw-muted{color:#777;font-size:12px}
.aw-msg{margin:8px 0;padding:8px;border-radius:4px;display:none}
.aw-msg.ok{display:block;background:#e8f5e9}.aw-msg.err{display:block;background:#ffebee}
canvas.aw-screen{background:#000;border-radius:4px;max-width:100%;image-rendering:pixelated;display:block;margin:6px 0}
code{background:#f3f3f3;padding:1px 4px;border-radius:3px;font-size:12px;word-break:break-all}
pre.aw-log{background:#1e1e1e;color:#ddd;padding:10px;border-radius:4px;max-height:600px;overflow:auto;font-size:12px;white-space:pre-wrap}
.aw-explore{max-height:320px;overflow:auto;border:1px solid #ddd;border-radius:4px;margin-top:6px}
.aw-explore div{padding:3px 6px;border-bottom:1px solid #eee;cursor:pointer;font-size:12px}
.aw-explore div:hover{background:#f1f8e9}
.aw-row{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:4px 0}
.aw-steps{counter-reset:st;margin:0;padding:0;list-style:none}
.aw-steps>li{counter-increment:st;position:relative;padding:4px 0 10px 42px;border-left:2px solid #dcedc8;margin-left:14px}
.aw-steps>li:last-child{border-left-color:transparent}
.aw-steps>li::before{content:counter(st);position:absolute;left:-15px;top:0;width:28px;height:28px;border-radius:50%;background:#6dac20;color:#fff;font-weight:bold;text-align:center;line-height:28px}
.aw-steps h4{margin:3px 0 6px;font-size:15px}
.aw-steps ul{margin:4px 0 6px 18px;padding:0}.aw-steps li li{margin:2px 0}
.aw-warn{background:#fff3e0;border-left:4px solid #ef6c00;padding:6px 10px;margin:6px 0;font-size:13px}
.aw-info{background:#e3f2fd;border-left:4px solid #1e88e5;padding:6px 10px;margin:6px 0;font-size:13px}
.aw-model{display:inline-block;padding:10px 18px;margin:4px 8px 4px 0;border:2px solid #ccc;border-radius:6px;cursor:pointer;background:#fff;font-size:14px}
.aw-model.sel{border-color:#6dac20;background:#f1f8e9;font-weight:bold}
pre.aw-cmd{background:#263238;color:#eceff1;padding:8px;border-radius:4px;font-size:12px;overflow:auto;white-space:pre-wrap;word-break:break-all}
.aw-upd{margin:6px 0;padding:6px 8px;border-radius:4px;background:#e3f2fd;font-size:13px}
.aw-upd.warn{background:#fff3e0;color:#e65100}
img.aw-ico{width:32px;height:32px;image-rendering:pixelated;background:#000;border-radius:3px;object-fit:contain;vertical-align:middle}
img.aw-ico.big{width:48px;height:48px}
.aw-pv{display:inline-flex;align-items:center;gap:10px;background:#000;border-radius:6px;padding:8px 14px;min-width:260px;height:48px;box-sizing:border-box}
.aw-pv img{width:32px;height:32px;image-rendering:pixelated}
.aw-pv i{color:#c62828;font-style:normal;font-weight:bold;width:32px;text-align:center}
.aw-pv span{font-family:'Courier New',monospace;font-weight:bold;font-size:20px;letter-spacing:1px;white-space:nowrap}
.aw-icogrid{display:grid;grid-template-columns:repeat(auto-fill,minmax(84px,1fr));gap:6px;margin-top:6px;max-height:420px;overflow:auto}
.aw-icogrid>div{border:1px solid #ddd;border-radius:4px;padding:4px;text-align:center;font-size:11px;cursor:pointer;background:#fff;position:relative}
.aw-icogrid>div:hover{border-color:#6dac20;background:#f1f8e9}
.aw-icogrid span{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.aw-icogrid .del{position:absolute;top:1px;right:3px;color:#c62828;font-weight:bold}
@media (max-width:600px){.aw-cards{grid-template-columns:1fr}.aw-form{grid-template-columns:1fr}}
</style>

<div id="aw-msg" class="aw-msg"></div>
<div id="aw-daemon" class="aw-muted"></div>
<div id="aw-root">Lade …</div>

<script>
const TAB = <?= json_encode($tab) ?>;
const API_BASE = <?= json_encode($apiBase) ?>;
const PLUGIN_VERSION = <?= json_encode($pluginVersion) ?>;
const MODELS = {TC001: {w: 32, h: 8, label: 'Ulanzi TC001 (32×8)'}, TC002: {w: 52, h: 16, label: 'Ulanzi TC002 (52×16)'}};
const FIRMWARES = {ng: 'AWTRIX NG', awtrix3: 'AWTRIX 3 / Light'};
let CFG = null, STATE = {}, previewTimers = {};

function esc(s) { return String(s === undefined || s === null ? '' : s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c])); }
function msg(text, ok) { const m = document.getElementById('aw-msg'); m.className = 'aw-msg ' + (ok ? 'ok' : 'err'); m.textContent = text; if (ok) setTimeout(() => { m.className = 'aw-msg'; }, 4000); }
async function api(a, params = {}, body = null) {
    const opt = {};
    let url = 'ajax.php?a=' + encodeURIComponent(a);
    if (body !== null) { opt.method = 'POST'; opt.headers = {'Content-Type': 'application/json'}; opt.body = JSON.stringify(body); }
    else if (params.__post) { delete params.__post; opt.method = 'POST'; opt.body = new URLSearchParams(params); }
    else { for (const k in params) url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); }
    try { const r = await fetch(url, opt); return await r.json(); } catch (e) { return {ok: false, error: String(e)}; }
}
async function send(dev, cmd, payload) {
    const r = await api('send', {__post: 1, dev: dev, cmd: cmd, payload: typeof payload === 'string' ? payload : (payload === undefined || payload === null ? '' : JSON.stringify(payload))});
    if (r.ok) msg('Gesendet: ' + cmd + (r.results ? ' (' + Object.entries(r.results).map(e => e[0] + ': ' + e[1]).join(', ') + ')' : ''), true);
    else msg('Fehler: ' + (r.error || JSON.stringify(r.results || r)), false);
    return r;
}
async function saveCfg(part) {
    const r = await api('save', {}, part);
    if (r.ok) { CFG = r.cfg; msg('Gespeichert – der Dienst übernimmt die Änderungen in wenigen Sekunden.', true); }
    else msg('Fehler: ' + r.error, false);
    return r.ok;
}
function devName(id) { const d = CFG.devices.find(x => x.id === id); return d ? d.name : id; }
function ago(ts) { if (!ts) return '–'; const s = Math.round(Date.now() / 1000 - ts); return s < 60 ? s + ' s' : s < 3600 ? Math.round(s / 60) + ' min' : Math.round(s / 3600) + ' h'; }
function slug(s) { return String(s || '').toLowerCase().replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss').replace(/[^a-z0-9_-]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 40); }

async function load() {
    const r = await api('get');
    if (!r.ok) { document.getElementById('aw-root').textContent = 'Fehler: ' + r.error; return; }
    CFG = r.cfg; STATE = r.state || {};
    const st = r.daemon === 'running' ? '<span class="aw-badge on">Dienst läuft</span>' : '<span class="aw-badge off">Dienst gestoppt</span>';
    const mq = STATE.mqtt ? '<span class="aw-badge on">MQTT verbunden (' + esc(STATE.broker || '') + ')</span>' : '<span class="aw-badge off">MQTT nicht verbunden</span>';
    document.getElementById('aw-daemon').innerHTML = st + ' ' + (r.daemon === 'running' ? mq : '') +
        (r.stale && r.daemon === 'running' ? ' <span class="aw-badge off">Status veraltet</span>' : '');
    ({overview: renderOverview, devices: renderDevices, apps: renderApps, icons: renderIcons, settings: renderSettings, backup: renderBackup, flash: renderFlash, loxone: renderLoxone, log: renderLog})[TAB]();
}

/* ------------------------------------------------------------------ Übersicht */
function renderOverview() {
    const root = document.getElementById('aw-root');
    if (!CFG.devices.length) { root.innerHTML = '<div class="aw-card">Noch keine Uhr eingerichtet. <a href="index.php?tab=devices">Jetzt unter „Uhren“ hinzufügen</a>.</div>'; return; }
    let h = '<div class="aw-row"><b>Alle Uhren:</b> <input class="aw-in" data-role="none" id="nall" placeholder="Benachrichtigung an alle" style="width:260px"> ' +
        '<button class="aw-btn" data-role="none" onclick="notifyDev(\'all\',\'nall\')">Senden</button>' +
        '<button class="aw-btn" data-role="none" onclick="send(\'all\',\'display\',{power:true})">Alle an</button>' +
        '<button class="aw-btn" data-role="none" onclick="send(\'all\',\'display\',{power:false})">Alle aus</button></div><div class="aw-cards">';
    for (const d of CFG.devices) {
        const s = (STATE.devices || {})[d.id] || {}, m = MODELS[d.model];
        const on = s.online ? '<span class="aw-badge on">online</span>' : '<span class="aw-badge off">offline</span>';
        const v = (k, unit = '') => s[k] === undefined || s[k] === null ? '–' : esc(s[k]) + unit;
        h += '<div class="aw-card"><div class="aw-head"><h3>' + esc(d.name) + '</h3>' + on + '<span class="aw-badge">' + esc(m.label) + '</span><span class="aw-badge">' + esc(FIRMWARES[d.firmware || 'ng']) + '</span><span class="aw-badge">' + (d.transport === 'mqtt' ? 'MQTT' : 'HTTP') + '</span>' + (d.enabled ? '' : '<span class="aw-badge off">deaktiviert</span>') + '</div>' +
            '<canvas class="aw-screen" id="cv_' + d.id + '" width="' + m.w * 8 + '" height="' + m.h * 8 + '"></canvas>' +
            '<div class="aw-row"><button class="aw-btn" data-role="none" onclick="preview(\'' + d.id + '\')">Bild holen</button>' +
            '<label class="aw-muted"><input type="checkbox" data-role="none" onchange="livePreview(\'' + d.id + '\',this.checked)"> Live</label>' +
            '<span class="aw-muted" id="pv_' + d.id + '"></span></div>' +
            '<div class="aw-grid"><div><b>App</b>' + v('currentApp') + '</div><div><b>Akku</b>' + v('batteryPercent', ' %') + '</div><div><b>Licht</b>' + v('lightLevel') + '</div>' +
            '<div><b>Temp.</b>' + v('temperature', ' °C') + '</div><div><b>Feuchte</b>' + v('humidity', ' %') + '</div><div><b>Helligkeit</b>' + v('brightness') + '</div>' +
            '<div><b>WLAN</b>' + v('wifiRssi', ' dBm') + '</div><div><b>Version</b>' + v('version') + '</div><div><b>IP</b>' + esc(d.ip || s.ip || '–') + '</div>' +
            '<div><b>Laufzeit</b>' + (s.uptimeSeconds ? Math.round(s.uptimeSeconds / 3600) + ' h' : '–') + '</div><div><b>Stand</b>vor ' + ago(s.ts) + '</div></div>' +
            (s.last_error ? '<div class="aw-muted" style="color:#c62828">Letzter Fehler: ' + esc(s.last_error) + '</div>' : '') +
            fwLine(d) +
            '<div class="aw-row"><button class="aw-btn" data-role="none" onclick="send(\'' + d.id + '\',\'display\',{power:true})">An</button>' +
            '<button class="aw-btn" data-role="none" onclick="send(\'' + d.id + '\',\'display\',{power:false})">Aus</button>' +
            '<button class="aw-btn" data-role="none" onclick="send(\'' + d.id + '\',\'apps/previous\')">◀</button>' +
            '<button class="aw-btn" data-role="none" onclick="send(\'' + d.id + '\',\'apps/next\')">▶</button>' +
            '<button class="aw-btn" data-role="none" onclick="send(\'' + d.id + '\',\'notify/dismiss\')">Meldung weg</button>' +
            '<button class="aw-btn red" data-role="none" onclick="if(confirm(\'Uhr neu starten?\'))send(\'' + d.id + '\',\'device/reboot\')">Neustart</button></div>' +
            '<div class="aw-row">Helligkeit <input type="range" data-role="none" min="0" max="255" value="' + (s.brightness || 120) + '" onchange="send(\'' + d.id + '\',\'settings\',{autoBrightness:false,brightness:+this.value})">' +
            '<button class="aw-btn" data-role="none" onclick="send(\'' + d.id + '\',\'settings\',{autoBrightness:true})">Auto</button></div>' +
            '<div class="aw-row"><input class="aw-in" data-role="none" id="n_' + d.id + '" placeholder="Benachrichtigung" style="flex:1">' +
            '<button class="aw-btn" data-role="none" onclick="notifyDev(\'' + d.id + '\',\'n_' + d.id + '\')">Senden</button></div></div>';
    }
    root.innerHTML = h + '</div>';
    for (const d of CFG.devices) if ((STATE.devices || {})[d.id] && STATE.devices[d.id].online) preview(d.id);
    setTimeout(async function refresh() { if (TAB !== 'overview') return; const r = await api('state'); if (r.ok) STATE = r.state; setTimeout(refresh, 10000); }, 10000);
}
function fwLine(d) {
    const u = (STATE.updates || {})[d.id] || {};
    let h = '';
    if (u.untested) h += '<div class="aw-upd warn">Firmware ' + esc(u.current) + ' ist neuer als die API-Generation, für die dieses Plugin geschrieben wurde – bitte auf ein Plugin-Update prüfen.</div>';
    if (u.available) h += '<div class="aw-upd" id="fw_' + d.id + '">Firmware-Update verfügbar: <b>' + esc(u.current) + ' → ' + esc(u.latest) + '</b> ' +
        (u.url ? '<a href="' + esc(u.url) + '" target="_blank">Änderungen</a> ' : '') +
        '<button class="aw-btn" data-role="none" onclick="fwUpdate(\'' + d.id + '\')">Installieren</button></div>';
    return h;
}
async function fwUpdate(id) {
    const d = CFG.devices.find(x => x.id === id), u = (STATE.updates || {})[id] || {};
    if (!confirm('Firmware von „' + d.name + '“ auf ' + u.latest + ' aktualisieren?\n\nDie Uhr startet dabei neu. Während der Übertragung nicht vom Strom trennen. ' +
        (d.firmware === 'awtrix3' ? 'AWTRIX 3 lädt das Update selbst herunter.' : 'Das Plugin lädt die Datei von GitHub und überträgt sie an die Uhr.'))) return;
    const r = await api('fw_update', {__post: 1, dev: id});
    if (!r.ok) { msg('Fehler: ' + r.error, false); return; }
    const el = document.getElementById('fw_' + id);
    const poll = async () => {
        const s = (await api('fw_status', {dev: id})).status || {};
        if (el) el.innerHTML = 'Firmware-Update: ' + esc(s.msg || '…');
        if (s.phase === 'done' || s.phase === 'error') { msg(s.msg, s.ok); return; }
        setTimeout(poll, 2000);
    };
    poll();
}
function notifyDev(dev, inputId) {
    const t = document.getElementById(inputId).value.trim();
    if (!t) return;
    send(dev, 'notify', {text: t, durationMs: (CFG.notify_defaults && CFG.notify_defaults.durationMs) || 8000});
}
async function preview(id) {
    const r = await api('devget', {dev: id, view: 'screen'});
    const info = document.getElementById('pv_' + id);
    if (!r.ok) { if (info) info.textContent = r.error; return false; }
    const s = r.data, cv = document.getElementById('cv_' + id);
    if (!cv || !s || !s.pixels) return false;
    const w = s.width || 32, hgt = s.height || 8, px = Math.max(2, Math.floor(Math.min(480 / w, 128 / hgt)));
    cv.width = w * px; cv.height = hgt * px;
    const ctx = cv.getContext('2d');
    ctx.fillStyle = '#000'; ctx.fillRect(0, 0, cv.width, cv.height);
    for (let i = 0; i < s.pixels.length; i++) {
        const c = s.pixels[i]; if (!c) continue;
        ctx.fillStyle = '#' + c.toString(16).padStart(6, '0');
        ctx.fillRect((i % w) * px + 0.5, Math.floor(i / w) * px + 0.5, px - 1, px - 1);
    }
    if (info) info.textContent = w + '×' + hgt + ', ' + new Date().toLocaleTimeString();
    return true;
}
function livePreview(id, on) {
    clearInterval(previewTimers[id]);
    if (on) previewTimers[id] = setInterval(() => preview(id), 1500);
}

/* ------------------------------------------------------------------ Uhren */
let DEVS = [];
function renderDevices() {
    DEVS = JSON.parse(JSON.stringify(CFG.devices));
    const root = document.getElementById('aw-root');
    root.innerHTML = '<div class="aw-card"><h3>Uhren</h3><div id="devtbl"></div>' +
        '<div class="aw-row"><button class="aw-btn" data-role="none" onclick="addDev()">+ Uhr hinzufügen</button>' +
        '<button class="aw-btn pri" data-role="none" onclick="saveDevs()">Speichern</button></div>' +
        '<p class="aw-muted"><b>ID</b> = Kennung für MQTT-Topics, api.php und Loxone (klein, ohne Leerzeichen). <b>MQTT-Präfix</b> = auf der Uhr unter System → MQTT eingetragener Präfix ' +
        '(leer = Geräte-UID, 12 Hex-Zeichen). <b>IP</b> wird für HTTP-Steuerung und die Bildvorschau gebraucht; bei MQTT wird sie automatisch aus dem Status übernommen. ' +
        'Benutzer/Passwort nur, wenn auf der Uhr die HTTP-Anmeldung aktiviert ist.</p></div>' +
        '<div class="aw-card"><h3>Gefundene Uhren (MQTT)</h3><div id="disc"></div></div>' +
        '<div class="aw-card"><h3>Uhr mit dem LoxBerry-MQTT-Broker verbinden</h3><div id="mqi">Lade …</div></div>';
    drawDevs(); drawDisc(); mqttInfo();
}
function drawDevs() {
    let h = '<table class="aw-tbl"><tr><th>Aktiv</th><th>Name</th><th>ID</th><th>Modell</th><th>Firmware</th><th>Steuerung</th><th>MQTT-Präfix</th><th>IP</th><th>Benutzer</th><th>Passwort</th><th></th></tr>';
    DEVS.forEach((d, i) => {
        const f = (k, ph = '', type = 'text') => '<input class="aw-in" data-role="none" type="' + type + '" value="' + esc(d[k]) + '" placeholder="' + ph + '" oninput="DEVS[' + i + '].' + k + '=this.value">';
        h += '<tr><td><input type="checkbox" data-role="none" ' + (d.enabled ? 'checked' : '') + ' onchange="DEVS[' + i + '].enabled=this.checked"></td>' +
            '<td>' + f('name', 'Küche') + '</td><td>' + f('id', 'kueche') + '</td>' +
            '<td><select class="aw-in" data-role="none" onchange="DEVS[' + i + '].model=this.value">' + Object.keys(MODELS).map(m => '<option value="' + m + '"' + (d.model === m ? ' selected' : '') + '>' + m + '</option>').join('') + '</select></td>' +
            '<td><select class="aw-in" data-role="none" onchange="DEVS[' + i + '].firmware=this.value;drawDevs()">' + Object.keys(FIRMWARES).map(f => '<option value="' + f + '"' + ((d.firmware || 'ng') === f ? ' selected' : '') + '>' + FIRMWARES[f] + '</option>').join('') + '</select>' +
            (d.firmware === 'awtrix3' && d.model === 'TC002' ? '<div class="aw-muted" style="color:#c62828">AWTRIX 3 gibt es nur für den TC001</div>' : '') + '</td>' +
            '<td><select class="aw-in" data-role="none" onchange="DEVS[' + i + '].transport=this.value"><option value="mqtt"' + (d.transport !== 'http' ? ' selected' : '') + '>MQTT</option><option value="http"' + (d.transport === 'http' ? ' selected' : '') + '>HTTP</option></select></td>' +
            '<td>' + f('prefix', 'awtrix_kueche') + '</td><td>' + f('ip', '192.168.1.50') + '</td><td>' + f('user') + '</td><td>' + f('password', '', 'password') + '</td>' +
            '<td><button class="aw-btn red" data-role="none" onclick="DEVS.splice(' + i + ',1);drawDevs()">✕</button></td></tr>';
    });
    document.getElementById('devtbl').innerHTML = h + '</table>' + (DEVS.length ? '' : '<p class="aw-muted">Keine Uhren.</p>');
}
function addDev(pre) {
    DEVS.push(Object.assign({id: '', name: '', model: 'TC001', firmware: 'ng', transport: 'mqtt', prefix: '', ip: '', user: '', password: '', enabled: true}, pre || {}));
    drawDevs();
}
function saveDevs() {
    DEVS.forEach(d => { if (!d.id) d.id = slug(d.name || d.prefix); });
    saveCfg({devices: DEVS});
}
function drawDisc() {
    const list = (STATE.discovered || []).filter(x => !CFG.devices.some(d => d.prefix === x.prefix));
    document.getElementById('disc').innerHTML = list.length ? '<table class="aw-tbl"><tr><th>Präfix</th><th>Host</th><th>IP</th><th>Firmware</th><th>Version</th><th>Modell (geschätzt)</th><th></th></tr>' +
        list.map((x, i) => '<tr><td>' + esc(x.prefix) + '</td><td>' + esc(x.hostname) + '</td><td>' + esc(x.ip) + '</td><td>' + esc(FIRMWARES[x.firmware || 'ng']) + '</td><td>' + esc(x.version) + '</td><td>' + esc(x.model) + '</td>' +
            '<td><button class="aw-btn" data-role="none" onclick="adoptDisc(' + i + ')">Übernehmen</button></td></tr>').join('') + '</table>'
        : '<p class="aw-muted">Keine neuen Uhren gefunden. Uhren erscheinen hier, sobald sie mit dem LoxBerry-Broker verbunden sind (Suche in den Einstellungen aktivierbar).</p>';
    window._disc = list;
}
function adoptDisc(i) {
    const x = window._disc[i];
    addDev({name: x.hostname || x.prefix, id: slug(x.hostname || x.prefix), prefix: x.prefix, ip: x.ip || '', model: x.model || 'TC001', firmware: x.firmware || 'ng'});
    msg('Uhr übernommen – bitte Namen prüfen und speichern.', true);
}
async function mqttInfo() {
    const r = await api('mqttinfo');
    const el = document.getElementById('mqi');
    if (!r.ok) { el.textContent = 'Fehler: ' + r.error; return; }
    el.innerHTML = '<p>Im Webinterface der Uhr eintragen und MQTT aktivieren – AWTRIX NG: <b>System → MQTT</b>, AWTRIX 3: <b>MQTT</b> (Broker, Port, Benutzer, Passwort, Prefix):</p><div class="aw-grid" style="grid-template-columns:repeat(auto-fill,minmax(220px,1fr))">' +
        '<div><b>Host</b><code>' + esc(r.host_for_clock) + '</code></div><div><b>Port</b><code>' + esc(r.port) + '</code></div>' +
        '<div><b>Benutzer</b><code>' + esc(r.user) + '</code></div><div><b>Passwort</b><code id="mqpw">••••••</code> <a href="#" onclick="document.getElementById(\'mqpw\').textContent=' + esc(JSON.stringify(r.password)) + ';return false">anzeigen</a></div>' +
        '<div><b>Präfix</b>z. B. <code>awtrix_kueche</code></div></div>' +
        '<p class="aw-muted">Der Präfix muss eindeutig sein und hier in der Spalte „MQTT-Präfix“ eingetragen werden. Uhren ohne MQTT können per „HTTP“ (IP-Adresse) gesteuert werden.</p>' +
        (r.docker_hint ? '<p style="color:#c62828">LoxBerry läuft offenbar in Docker (Container-Adresse ' + esc(r.lbip) + '). Die Uhr muss die <b>IP des Docker-Hosts</b> verwenden, ' +
            'und Port ' + esc(r.port) + ' muss freigegeben sein (<code>-p ' + esc(r.port) + ':' + esc(r.port) + '</code> oder <code>network_mode: host</code>). ' +
            'Für HTTP-Steuerung, Vorschau und Icons muss der Container die Uhren im LAN erreichen können.</p>' : '');
}

/* ------------------------------------------------------------------ Apps */
let APPS = [], EDIT = -1;
const APP_NEW = {id: '', enabled: true, label: '', topic: '', jsonpath: '', format: '{value}', format_tc002: '', decimals: -1, factor: 1, offset: 0, map: '',
    icon: '', icon_tc002: '', color: '#FFFFFF', rules: [], durationMs: 0, lifetime_s: 0, progress_min: '', progress_max: '', chart: 'none', chart_interval_s: 60, devices: [], extra: {}};
function renderApps() {
    APPS = JSON.parse(JSON.stringify(CFG.apps));
    document.getElementById('aw-root').innerHTML =
        '<div class="aw-card"><h3>Werte aus MQTT übernehmen</h3>' +
        '<div class="aw-row"><button class="aw-btn pri" data-role="none" onclick="loadValues()">MQTT-Werte laden</button>' +
        '<select class="aw-in" data-role="none" id="vsec" style="width:auto"><option value="3">3 s lauschen</option><option value="6" selected>6 s lauschen</option><option value="12">12 s lauschen</option></select>' +
        '<input class="aw-in" data-role="none" id="vfilter" placeholder="Filter, z. B. temp, wohnzimmer, pv" style="flex:1;min-width:180px" oninput="drawValues()">' +
        '<label class="aw-muted"><input type="checkbox" data-role="none" id="vnum" onchange="drawValues()" checked> nur Zahlen/Zustände</label></div>' +
        '<div id="vlist"></div><div id="quick"></div>' +
        '<p class="aw-muted">Zeigt alle Topics mit gespeichertem (retained) oder gerade gesendetem Wert. JSON-Werte werden in einzelne Felder aufgeteilt. ' +
        'Ein Klick auf einen Wert öffnet eine Kurzmaske mit Icon-Auswahl – daraus wird mit einem Klick eine App.</p></div>' +
        '<div class="aw-card"><h3>Apps (MQTT-Werte auf den Uhren)</h3><div id="applist"></div>' +
        '<div class="aw-row"><button class="aw-btn" data-role="none" onclick="editApp(-1)">+ Neue App</button></div>' +
        '<p class="aw-muted">Jede App liest ein MQTT-Topic des LoxBerry-Brokers (z. B. Werte, die der Miniserver über das MQTT-Gateway sendet, oder andere Plugins) ' +
        'und zeigt den formatierten Wert als eigene App im Wechsel der Uhr. Nach einem Neustart der Uhr werden die Apps automatisch erneut gesendet.</p></div><div id="appedit"></div>';
    drawApps();
}
function drawApps() {
    const st = STATE.apps || {};
    let h = '<table class="aw-tbl"><tr><th>Aktiv</th><th>ID</th><th>Bezeichnung</th><th>Topic</th><th>Letzter Wert</th><th>Anzeige</th><th>Uhren</th><th></th></tr>';
    APPS.forEach((a, i) => {
        const s = st[a.id] || {};
        h += '<tr><td>' + (a.enabled ? '✔' : '–') + '</td><td><code>' + esc(a.id) + '</code></td><td>' + esc(a.label) + '</td><td><code>' + esc(a.topic) + (a.jsonpath ? ' → ' + esc(a.jsonpath) : '') + '</code></td>' +
            '<td>' + esc(s.val === undefined ? '–' : s.val) + ' <span class="aw-muted">' + (s.ts ? 'vor ' + ago(s.ts) : '') + '</span></td><td>' + esc(s.text || '–') + '</td>' +
            '<td>' + (a.devices && a.devices.length ? a.devices.map(devName).map(esc).join(', ') : 'alle') + '</td>' +
            '<td><button class="aw-btn" data-role="none" onclick="editApp(' + i + ')">Bearbeiten</button><button class="aw-btn red" data-role="none" onclick="delApp(' + i + ')">✕</button></td></tr>';
    });
    document.getElementById('applist').innerHTML = h + '</table>' + (APPS.length ? '' : '<p class="aw-muted">Noch keine Apps.</p>');
}
function delApp(i) {
    if (!confirm('App „' + APPS[i].id + '“ löschen? Sie wird auch von den Uhren entfernt.')) return;
    APPS.splice(i, 1);
    saveCfg({apps: APPS}).then(drawApps);
    document.getElementById('appedit').innerHTML = '';
}
let A = null;
function editApp(i) {
    EDIT = i;
    A = JSON.parse(JSON.stringify(i >= 0 ? APPS[i] : APP_NEW));
    for (const k in APP_NEW) if (A[k] === undefined) A[k] = JSON.parse(JSON.stringify(APP_NEW[k]));
    const f = (k, ph = '', type = 'text', extra = '') => '<input class="aw-in" data-role="none" type="' + type + '" value="' + esc(A[k] === null ? '' : A[k]) + '" placeholder="' + esc(ph) + '" oninput="A.' + k + '=this.value" ' + extra + '>';
    let h = '<div class="aw-card"><h3>' + (i >= 0 ? 'App bearbeiten: ' + esc(A.id) : 'Neue App') + '</h3><div class="aw-form">' +
        '<label>Aktiv</label><div><input type="checkbox" data-role="none" ' + (A.enabled ? 'checked' : '') + ' onchange="A.enabled=this.checked"></div>' +
        '<label>Bezeichnung</label>' + f('label', 'Außentemperatur') +
        '<label>ID (App-Name auf der Uhr)</label>' + f('id', 'aussentemp', 'text', i >= 0 ? 'readonly title="Die ID kann nachträglich nicht geändert werden"' : '') +
        '<label>MQTT-Topic</label><div class="aw-row" style="margin:0">' + f('topic', 'loxone/aussentemperatur', 'text', 'id="ftopic" style="flex:1"') +
        '<button class="aw-btn" data-role="none" onclick="explore()">Topics suchen</button></div>' +
        '<label></label><div id="explore"></div>' +
        '<label>JSON-Pfad <span class="aw-muted">(optional)</span></label>' + f('jsonpath', 'z. B. temperature oder data.0.value', 'text', 'id="fjson"') +
        '<label>Text-Format</label>' + f('format', '{value} °C') +
        '<label>Text-Format TC002 <span class="aw-muted">(optional)</span></label>' + f('format_tc002', 'Außen {value} °C (größeres Display)') +
        '<label>Dezimalstellen</label>' + f('decimals', '-1 = unverändert', 'number') +
        '<label>Faktor / Offset</label><div class="aw-row" style="margin:0">' + f('factor', '1', 'number', 'step="any" style="width:100px"') + ' / ' + f('offset', '0', 'number', 'step="any" style="width:100px"') + '</div>' +
        '<label>Werte-Zuordnung <span class="aw-muted">(optional)</span></label>' + f('map', '0=Zu;1=Offen') +
        '<label>Icon</label>' + iconField('icon', 'Name aus der Bibliothek oder LaMetric-ID, z. B. 2422') +
        '<label>Icon TC002 <span class="aw-muted">(optional)</span></label>' + iconField('icon_tc002', 'größeres GIF bis 52×16') +
        '<label>Textfarbe</label><div class="aw-row" style="margin:0"><input type="color" data-role="none" value="' + esc(A.color || '#FFFFFF') + '" oninput="A.color=this.value"> <label class="aw-muted"><input type="checkbox" data-role="none" ' + (A.color ? '' : 'checked') + ' onchange="A.color=this.checked?\'\':\'#FFFFFF\'"> Standardfarbe der Uhr</label></div>' +
        '<label>Anzeigedauer (ms)</label>' + f('durationMs', '0 = Standard der Uhr', 'number') +
        '<label>Lebensdauer (s)</label>' + f('lifetime_s', '0 = unbegrenzt; App verschwindet, wenn so lange kein neuer Wert kommt', 'number') +
        '<label>Fortschrittsbalken</label><div class="aw-row" style="margin:0">von ' + f('progress_min', 'min', 'number', 'step="any" style="width:100px"') + ' bis ' + f('progress_max', 'max', 'number', 'step="any" style="width:100px"') + ' <span class="aw-muted">(leer = aus)</span></div>' +
        '<label>Diagramm</label><div class="aw-row" style="margin:0"><select class="aw-in" data-role="none" style="width:140px" onchange="A.chart=this.value">' +
        ['none', 'bar', 'line'].map(c => '<option value="' + c + '"' + (A.chart === c ? ' selected' : '') + '>' + ({none: 'kein', bar: 'Balken', line: 'Linie'})[c] + '</option>').join('') + '</select> ' +
        'neuer Punkt alle ' + f('chart_interval_s', '60', 'number', 'style="width:80px"') + ' s <span class="aw-muted">(letzte 16 Werte)</span></div>' +
        '<label>Uhren</label><div>' + CFG.devices.map(d => '<label style="margin-right:12px"><input type="checkbox" data-role="none" ' + (A.devices.includes(d.id) ? 'checked' : '') + ' onchange="toggleAppDev(\'' + d.id + '\',this.checked)"> ' + esc(d.name) + '</label>').join('') + ' <span class="aw-muted">(keine gewählt = alle)</span></div>' +
        '<label>Regeln</label><div id="rules"></div>' +
        '<label>Weitere AWTRIX-Felder (JSON)</label><textarea class="aw-in" data-role="none" id="fextra" rows="3" placeholder=\'{"effect":"Plasma","scroll":{"speed":80},"textAlign":"center"}\'>' + esc(Object.keys(A.extra || {}).length ? JSON.stringify(A.extra) : '') + '</textarea>' +
        '</div><p class="aw-muted">Platzhalter im Format: <code>{value}</code> formatierter Wert, <code>{raw}</code> Rohwert, <code>{label}</code>, <code>{time}</code>. ' +
        'Feldnamen unter „Weitere AWTRIX-Felder“ in der Schreibweise von AWTRIX NG angeben (z. B. <code>effect</code>, <code>overlay</code>, <code>scroll</code>, <code>textAlign</code>) – für AWTRIX-3-Uhren übersetzt das Plugin sie automatisch ' +
        '(NG-spezifische Felder wie <code>palette</code> oder <code>font</code> entfallen dort). Unbekannte Felder lehnt AWTRIX NG ab.</p>' +
        '<div class="aw-row"><button class="aw-btn pri" data-role="none" onclick="saveApp()">Speichern</button><button class="aw-btn" data-role="none" onclick="document.getElementById(\'appedit\').innerHTML=\'\'">Abbrechen</button></div></div>';
    document.getElementById('appedit').innerHTML = h;
    drawRules();
    loadIconLib().then(() => { iconPrev('icon'); iconPrev('icon_tc002'); });
    document.getElementById('appedit').scrollIntoView({behavior: 'smooth'});
}
function iconField(k, ph) {
    return '<div><div class="aw-row" style="margin:0"><input class="aw-in" data-role="none" id="fi_' + k + '" value="' + esc(A[k] || '') + '" placeholder="' + esc(ph) + '" style="flex:1" oninput="A.' + k + '=this.value;iconPrev(\'' + k + '\')">' +
        '<img id="ip_' + k + '" class="aw-ico" alt=""> <button class="aw-btn" data-role="none" onclick="pickIcon(\'' + k + '\')">Bibliothek</button></div><div id="pk_' + k + '"></div></div>';
}
function iconPrev(k) {
    const v = (A[k] || '').trim(), img = document.getElementById('ip_' + k);
    if (!img) return;
    const lib = (window._iconLib || []).some(i => i.name === v);
    img.style.display = v ? '' : 'none';
    img.src = !v ? '' : lib ? 'ajax.php?a=icon_img&name=' + encodeURIComponent(v) : /^\d+$/.test(v) ? 'https://developer.lametric.com/content/apps/icon_thumbs/' + v : '';
    img.title = lib ? 'aus der Bibliothek' : /^\d+$/.test(v) ? 'LaMetric ' + v + ' – wird automatisch geladen' : 'nicht in der Bibliothek';
}
async function loadIconLib() { const r = await api('icons'); window._iconLib = r.ok ? r.icons : []; return window._iconLib; }
async function pickIcon(k) {
    const box = document.getElementById('pk_' + k);
    if (box.innerHTML) { box.innerHTML = ''; return; }
    const lib = await loadIconLib();
    box.innerHTML = '<div class="aw-icogrid">' + (lib.length ? lib.map(i => '<div title="' + esc(i.name + (i.title ? ' – ' + i.title : '')) + '" onclick="A.' + k + '=\'' + esc(i.name) + '\';document.getElementById(\'fi_' + k + '\').value=\'' + esc(i.name) + '\';iconPrev(\'' + k + '\');document.getElementById(\'pk_' + k + '\').innerHTML=\'\'">' +
        '<img class="aw-ico" src="ajax.php?a=icon_img&name=' + encodeURIComponent(i.name) + '"><span>' + esc(i.name) + '</span></div>').join('') : '<span class="aw-muted">Die Bibliothek ist leer – Icons im Reiter „Icons“ hinzufügen.</span>') + '</div>';
}
function toggleAppDev(id, on) { A.devices = A.devices.filter(x => x !== id); if (on) A.devices.push(id); }
function drawRules() {
    let h = '<table class="aw-tbl"><tr><th>Bedingung</th><th>Wert</th><th>Farbe</th><th>Icon</th><th>Text</th><th>Ausblenden</th><th></th></tr>';
    A.rules.forEach((r, i) => {
        h += '<tr><td><select class="aw-in" data-role="none" onchange="A.rules[' + i + '].op=this.value">' + ['>', '>=', '<', '<=', '==', '!=', 'contains'].map(o => '<option' + (r.op === o ? ' selected' : '') + '>' + esc(o) + '</option>').join('') + '</select></td>' +
            '<td><input class="aw-in" data-role="none" value="' + esc(r.value) + '" oninput="A.rules[' + i + '].value=this.value"></td>' +
            '<td><input type="color" data-role="none" value="' + esc(r.color || '#FF0000') + '" oninput="A.rules[' + i + '].color=this.value"></td>' +
            '<td><input class="aw-in" data-role="none" value="' + esc(r.icon || '') + '" oninput="A.rules[' + i + '].icon=this.value"></td>' +
            '<td><input class="aw-in" data-role="none" value="' + esc(r.text || '') + '" placeholder="leer = Format" oninput="A.rules[' + i + '].text=this.value"></td>' +
            '<td><input type="checkbox" data-role="none" ' + (r.hide ? 'checked' : '') + ' onchange="A.rules[' + i + '].hide=this.checked"></td>' +
            '<td><button class="aw-btn red" data-role="none" onclick="A.rules.splice(' + i + ',1);drawRules()">✕</button></td></tr>';
    });
    document.getElementById('rules').innerHTML = h + '</table><button class="aw-btn" data-role="none" onclick="A.rules.push({op:\'>\',value:\'\',color:\'#FF0000\',icon:\'\',text:\'\',hide:false});drawRules()">+ Regel</button>' +
        ' <span class="aw-muted">Die erste zutreffende Regel gilt (z. B. Wert &gt; 30 → rot; == 0 → ausblenden).</span>';
}
function saveApp() {
    const ex = document.getElementById('fextra').value.trim();
    try { A.extra = ex ? JSON.parse(ex) : {}; } catch (e) { msg('„Weitere AWTRIX-Felder“ ist kein gültiges JSON', false); return; }
    if (!A.id) A.id = slug(A.label || A.topic.split('/').pop());
    if (!A.topic) { msg('Bitte ein MQTT-Topic angeben', false); return; }
    for (const k of ['decimals', 'factor', 'offset', 'durationMs', 'lifetime_s', 'chart_interval_s']) A[k] = A[k] === '' ? APP_NEW[k] : Number(A[k]);
    for (const k of ['progress_min', 'progress_max']) A[k] = A[k] === '' || A[k] === null ? null : Number(A[k]);
    if (EDIT >= 0) APPS[EDIT] = A; else APPS.push(A);
    saveCfg({apps: APPS}).then(ok => { if (ok) { APPS = JSON.parse(JSON.stringify(CFG.apps)); drawApps(); document.getElementById('appedit').innerHTML = ''; } });
}
async function explore() {
    const el = document.getElementById('explore');
    el.innerHTML = '<span class="aw-muted">Lausche 5 Sekunden am Broker …</span>';
    const r = await api('explore', {seconds: 5});
    if (!r.ok) { el.textContent = 'Fehler: ' + r.error; return; }
    VALS = flattenAll(r.topics);
    const filter = '<input class="aw-in" data-role="none" placeholder="Filter" oninput="filterExplore(this.value)" style="width:100%">';
    el.innerHTML = filter + '<div class="aw-explore" id="exl">' + VALS.map((v, i) => '<div onclick="pickTopic(' + i + ')"><code>' + esc(v.topic) + '</code>' +
        (v.path ? ' <b>→ ' + esc(v.path) + '</b>' : '') + ' ' + esc(String(v.value).slice(0, 80)) + '</div>').join('') + '</div>' +
        '<span class="aw-muted">' + VALS.length + ' Werte. Klick übernimmt Topic und JSON-Pfad.</span>';
}
function filterExplore(q) { q = q.toLowerCase(); document.querySelectorAll('#exl div').forEach(d => { d.style.display = d.textContent.toLowerCase().includes(q) ? '' : 'none'; }); }
function pickTopic(i) {
    const v = VALS[i];
    A.topic = v.topic; A.jsonpath = v.path;
    document.getElementById('ftopic').value = v.topic;
    document.getElementById('fjson').value = v.path;
}

/* ---- MQTT value browser + quick app ---- */
let VALS = [], Q = null;
// [{topic, value}] -> one row per plain value or per JSON leaf (path a.b.0)
function flattenAll(topics) {
    const rows = [];
    for (const t of topics) {
        const raw = String(t.value);
        let obj = null;
        if (/^\s*[\[{]/.test(raw)) { try { obj = JSON.parse(raw); } catch (e) { obj = null; } }
        if (obj && typeof obj === 'object') {
            const walk = (o, p, depth) => {
                if (rows.length > 6000) return;
                if (o !== null && typeof o === 'object' && depth < 5) {
                    const keys = Array.isArray(o) ? o.map((_, i) => i).slice(0, 20) : Object.keys(o).slice(0, 60);
                    for (const k of keys) walk(o[k], p === '' ? String(k) : p + '.' + k, depth + 1);
                } else rows.push({topic: t.topic, path: p, value: o === null ? 'null' : typeof o === 'object' ? JSON.stringify(o) : o});
            };
            walk(obj, '', 0);
        } else rows.push({topic: t.topic, path: '', value: raw});
    }
    return rows;
}
function isSimpleValue(v) {
    const s = String(v).trim();
    return s !== '' && (!isNaN(Number(s.replace(',', '.'))) || /^(true|false|on|off|ein|aus|open|closed|offen|zu)$/i.test(s) || s.length <= 24);
}
async function loadValues() {
    const el = document.getElementById('vlist'), sec = document.getElementById('vsec').value;
    el.innerHTML = '<span class="aw-muted">Lausche ' + sec + ' Sekunden am LoxBerry-Broker …</span>';
    const r = await api('explore', {seconds: sec});
    if (!r.ok) { el.innerHTML = '<span class="aw-muted">Fehler: ' + esc(r.error) + '</span>'; return; }
    VALS = flattenAll(r.topics.filter(t => !t.topic.startsWith(CFG.topic + '/')));
    drawValues();
}
function drawValues() {
    const el = document.getElementById('vlist');
    if (!el || !VALS.length) return;
    const q = document.getElementById('vfilter').value.trim().toLowerCase().split(/\s+/).filter(Boolean);
    const onlyNum = document.getElementById('vnum').checked;
    const used = new Set(APPS.map(a => a.topic + '|' + (a.jsonpath || '')));
    const rows = [];
    VALS.forEach((v, i) => {
        if (onlyNum && !isSimpleValue(v.value)) return;
        const hay = (v.topic + ' ' + v.path + ' ' + v.value).toLowerCase();
        if (q.every(w => hay.includes(w))) rows.push(i);
    });
    el.innerHTML = '<div class="aw-explore" style="max-height:380px"><table class="aw-tbl"><tr><th>Topic</th><th>JSON-Feld</th><th>Wert</th><th></th></tr>' +
        rows.slice(0, 400).map(i => {
            const v = VALS[i], u = used.has(v.topic + '|' + v.path);
            return '<tr><td><code>' + esc(v.topic) + '</code></td><td>' + (v.path ? '<code>' + esc(v.path) + '</code>' : '') + '</td><td><b>' + esc(String(v.value).slice(0, 60)) + '</b></td>' +
                '<td>' + (u ? '<span class="aw-muted">✔ App</span> ' : '') + '<button class="aw-btn" data-role="none" onclick="quickApp(' + i + ')">+ App</button></td></tr>';
        }).join('') + '</table></div><span class="aw-muted">' + rows.length + ' von ' + VALS.length + ' Werten' + (rows.length > 400 ? ' (erste 400 – Filter verwenden)' : '') + '</span>';
}
// guess unit, decimals and an English icon search term from topic/key name
const GUESS = [[/temp|temperatur/i, ' °C', 'temperature'], [/hum|feucht/i, ' %', 'humidity'], [/co2/i, ' ppm', 'co2'],
    [/lux|hellig|bright|illum/i, ' lx', 'sun'], [/batt|akku|soc\b/i, ' %', 'battery'], [/energ|kwh|zaehler|zähler|verbrauch/i, ' kWh', 'energy'],
    [/pv|solar/i, ' W', 'solar'], [/power|leistung|watt/i, ' W', 'power'], [/wind/i, ' km/h', 'wind'], [/rain|regen|niederschlag/i, ' mm', 'rain'],
    [/press|druck/i, ' hPa', 'pressure'], [/volt|spannung/i, ' V', 'lightning'], [/door|tür|tuer|tor\b|garage/i, '', 'door'], [/window|fenster/i, '', 'window'],
    [/water|wasser/i, ' l', 'water'], [/gas/i, ' m³', 'fire'], [/range|reichweite|car|auto|fahrzeug/i, ' km', 'car'], [/price|preis|cost|kosten/i, ' €', 'money'],
    [/light|licht|lamp/i, '', 'light'], [/heiz|heat/i, '', 'heating'], [/pool/i, ' °C', 'pool'], [/music|audio|volume/i, '', 'music']];
function quickApp(i) {
    const v = VALS[i], name = (v.path ? v.path.split('.').filter(x => isNaN(Number(x))).pop() : '') || v.topic.split('/').pop();
    const hay = v.topic + ' ' + v.path;
    const g = GUESS.find(x => x[0].test(hay)) || [null, '', ''];
    const s = String(v.value).trim(), num = Number(s.replace(',', '.'));
    const isNum = s !== '' && !isNaN(num);
    let map = '';
    if (/^(true|false)$/i.test(s)) map = 'true=Ein;false=Aus';
    else if (/^(on|off)$/i.test(s)) map = 'ON=Ein;OFF=Aus;on=Ein;off=Aus';
    else if (g[2] === 'door' || g[2] === 'window') map = '0=Zu;1=Offen';
    const label = name.replace(/[_-]+/g, ' ').replace(/^\w/, c => c.toUpperCase());
    Q = Object.assign(JSON.parse(JSON.stringify(APP_NEW)), {label: label, id: uniqueAppId(slug(label) || 'wert'), topic: v.topic, jsonpath: v.path,
        format: '{value}' + (isNum ? g[1] : ''), decimals: isNum && !Number.isInteger(num) ? 1 : -1, map: map, color: '', sample: v.value, term: g[2]});
    drawQuick();
    document.getElementById('quick').scrollIntoView({behavior: 'smooth', block: 'nearest'});
    quickIcons(g[2]);
}
function uniqueAppId(id) { let n = id, k = 2; while (APPS.some(a => a.id === n)) n = id + k++; return n; }
function drawQuick() {
    const f = (k, ph, w) => '<input class="aw-in" data-role="none" value="' + esc(Q[k] === null ? '' : Q[k]) + '" placeholder="' + esc(ph || '') + '" style="width:' + (w || '100%') + '" oninput="Q.' + k + '=this.value;quickPreview()">';
    document.getElementById('quick').innerHTML = '<div class="aw-card" style="background:#f6fbef;border-color:#6dac20"><h3>Neue App aus <code>' + esc(Q.topic) + (Q.jsonpath ? ' → ' + esc(Q.jsonpath) : '') + '</code></h3>' +
        '<div class="aw-row"><div id="qprev" class="aw-pv"></div><span class="aw-muted">Vorschau mit aktuellem Wert <b>' + esc(String(Q.sample).slice(0, 40)) + '</b></span></div>' +
        '<div class="aw-form">' +
        '<label>Bezeichnung</label>' + f('label', 'z. B. Außentemperatur') +
        '<label>Text-Format</label><div class="aw-row" style="margin:0">' + f('format', '{value} °C', '200px') + ' Dezimalstellen ' + f('decimals', '-1', '60px') +
        ' <span class="aw-muted">Werte-Zuordnung</span> ' + f('map', '0=Zu;1=Offen', '180px') + '</div>' +
        '<label>Textfarbe</label><div class="aw-row" style="margin:0"><input type="color" data-role="none" value="#FFFFFF" oninput="Q.color=this.value;quickPreview()"> ' +
        '<label class="aw-muted"><input type="checkbox" data-role="none" checked onchange="Q.color=this.checked?\'\':\'#FFFFFF\';quickPreview()"> Standardfarbe</label></div>' +
        '<label>Icon</label><div><div class="aw-row" style="margin:0"><input class="aw-in" data-role="none" id="qicon" value="' + esc(Q.icon) + '" placeholder="Name oder LaMetric-ID" style="width:160px" oninput="Q.icon=this.value;quickPreview()">' +
        ' Suche <input class="aw-in" data-role="none" id="qterm" value="' + esc(Q.term) + '" placeholder="englisch: sun, door …" style="width:180px" onkeydown="if(event.key===\'Enter\')quickIcons(this.value)">' +
        '<button class="aw-btn" data-role="none" onclick="quickIcons(document.getElementById(\'qterm\').value)">Suchen</button></div><div id="qicons"></div></div>' +
        '<label>Uhren</label><div>' + CFG.devices.map(d => '<label style="margin-right:12px"><input type="checkbox" data-role="none" onchange="Q.devices=Q.devices.filter(x=>x!==\'' + d.id + '\');if(this.checked)Q.devices.push(\'' + d.id + '\')"> ' + esc(d.name) + '</label>').join('') + ' <span class="aw-muted">(keine gewählt = alle)</span></div>' +
        '</div><div class="aw-row"><button class="aw-btn pri" data-role="none" onclick="quickSave(false)">App anlegen</button>' +
        '<button class="aw-btn" data-role="none" onclick="quickSave(true)">Anlegen und weiter bearbeiten</button>' +
        '<button class="aw-btn" data-role="none" onclick="document.getElementById(\'quick\').innerHTML=\'\'">Abbrechen</button></div></div>';
    quickPreview();
}
// same formatting rules as the daemon (map, decimals); enough for the preview
function previewText(app, raw) {
    const s = String(raw).trim(), map = {};
    String(app.map || '').split(/[;\n]/).forEach(p => { const k = p.indexOf('='); if (k > 0) map[p.slice(0, k).trim()] = p.slice(k + 1).trim(); });
    let val = s;
    const num = Number(s.replace(',', '.'));
    if (map[s] !== undefined) val = map[s];
    else if (s !== '' && !isNaN(num) && Number(app.decimals) >= 0) val = num.toFixed(Number(app.decimals));
    return String(app.format || '{value}').replace('{value}', val).replace('{raw}', s).replace('{label}', app.label || '').replace('{time}', new Date().toTimeString().slice(0, 5));
}
function quickPreview() {
    const el = document.getElementById('qprev');
    if (!el) return;
    const ic = String(Q.icon || '').trim(), lib = (window._iconLib || []).some(i => i.name === ic);
    const src = !ic ? '' : lib ? 'ajax.php?a=icon_img&name=' + encodeURIComponent(ic) : /^\d+$/.test(ic) ? 'https://developer.lametric.com/content/apps/icon_thumbs/' + ic : '';
    el.innerHTML = (src ? '<img src="' + esc(src) + '">' : ic ? '<i title="nicht in der Bibliothek">?</i>' : '') +
        '<span style="color:' + esc(Q.color || '#FFFFFF') + '">' + esc(previewText(Q, Q.sample)) + '</span>';
}
async function quickIcons(term) {
    const el = document.getElementById('qicons');
    if (!el) return;
    const lib = await loadIconLib();
    const pick = (name, extra) => '<div title="' + esc(name) + '" onclick="quickPick(\'' + esc(name) + '\',' + (extra ? 1 : 0) + ')">';
    let h = '<div class="aw-muted" style="margin-top:6px">Bibliothek</div><div class="aw-icogrid" style="max-height:150px">' +
        (lib.length ? lib.map(i => pick(i.name) + '<img class="aw-ico" src="ajax.php?a=icon_img&name=' + encodeURIComponent(i.name) + '"><span>' + esc(i.name) + '</span></div>').join('') : '<span class="aw-muted">leer</span>') + '</div>';
    el.innerHTML = h + '<div class="aw-muted" style="margin-top:6px">LaMetric' + (term ? ' – „' + esc(term) + '“' : '') + ': <span id="qlm">lade …</span></div>';
    if (!term) { document.getElementById('qlm').textContent = 'Suchbegriff eingeben'; return; }
    const r = await api('icon_search', {q: term});
    if (!document.getElementById('qlm')) return;
    if (!r.ok) { document.getElementById('qlm').textContent = 'Fehler: ' + r.error; return; }
    document.getElementById('qlm').textContent = r.icons.length + ' Treffer';
    el.insertAdjacentHTML('beforeend', '<div class="aw-icogrid" style="max-height:200px">' + r.icons.slice(0, 60).map(i => pick(String(i.id), true) +
        '<img class="aw-ico" loading="lazy" src="' + esc(i.thumb) + '"><span>' + i.id + (i.animated ? ' ▶' : '') + '</span><span class="aw-muted">' + esc(i.title) + '</span></div>').join('') + '</div>');
}
async function quickPick(name, fromLaMetric) {
    Q.icon = name;
    document.getElementById('qicon').value = name;
    quickPreview();
    if (fromLaMetric && !(window._iconLib || []).some(i => i.name === name)) {
        const r = await api('icon_fetch', {__post: 1, ids: name});      // store in the library right away
        if (r.ok) { await loadIconLib(); quickPreview(); }
    }
}
function quickSave(edit) {
    const a = JSON.parse(JSON.stringify(Q));
    delete a.sample; delete a.term;
    if (!a.label.trim()) { msg('Bitte eine Bezeichnung angeben', false); return; }
    a.id = uniqueAppId(slug(a.label) || a.id);
    a.decimals = a.decimals === '' ? -1 : Number(a.decimals);
    APPS.push(a);
    saveCfg({apps: APPS}).then(ok => {
        if (!ok) { APPS.pop(); return; }
        APPS = JSON.parse(JSON.stringify(CFG.apps));
        document.getElementById('quick').innerHTML = '';
        drawApps(); drawValues();
        msg('App „' + a.label + '“ angelegt – sie erscheint mit dem nächsten Wert auf der Uhr.', true);
        if (edit) editApp(APPS.findIndex(x => x.id === a.id));
    });
}

/* ------------------------------------------------------------------ Icons */
async function renderIcons() {
    document.getElementById('aw-root').innerHTML =
        '<div class="aw-card"><h3>LaMetric-Icons hinzufügen</h3>' +
        '<div class="aw-row">IDs: <input class="aw-in" data-role="none" id="lmids" placeholder="z. B. 2422, 1338, 6874" style="width:260px">' +
        '<button class="aw-btn pri" data-role="none" onclick="fetchIcons(document.getElementById(\'lmids\').value)">Laden</button>' +
        '<a href="https://developer.lametric.com/icons" target="_blank" class="aw-muted">LaMetric-Galerie öffnen</a></div>' +
        '<div class="aw-row">Suche: <input class="aw-in" data-role="none" id="lmq" placeholder="Name (englisch), z. B. sun, door, battery" style="width:260px" onkeydown="if(event.key===\'Enter\')searchIcons()">' +
        '<button class="aw-btn" data-role="none" onclick="searchIcons()">Suchen</button><span class="aw-muted" id="lminfo"></span></div><div id="lmres"></div>' +
        '<p class="aw-muted">Tipp: In Apps, Regeln und Benachrichtigungen (auch aus Loxone, <code>icon=2422</code>) kann direkt eine LaMetric-ID verwendet werden – ' +
        'fehlende Icons lädt das Plugin automatisch herunter und überträgt sie auf die Uhr (Einstellung „Icons automatisch übertragen“). ' +
        'Standbilder (PNG) werden in GIF ohne Transparenz umgewandelt, damit sie auf AWTRIX NG und AWTRIX 3 funktionieren.</p></div>' +
        '<div class="aw-card"><h3>Eigenes Icon hochladen</h3><div class="aw-row">Name <input class="aw-in" data-role="none" id="upname" placeholder="z. B. muell" style="width:160px">' +
        '<input type="file" data-role="none" id="upfile" accept=".gif,.jpg,.jpeg,.png"><button class="aw-btn pri" data-role="none" onclick="uploadIcon()">Hochladen</button></div>' +
        '<p class="aw-muted">GIF (auch animiert), JPG oder PNG. Empfohlen 8×8 Pixel; TC001-GIFs max. 32×8, TC002 max. 52×16.</p></div>' +
        '<div class="aw-card"><h3>Bibliothek</h3><div class="aw-row"><button class="aw-btn" data-role="none" onclick="syncIcons(\'all\')">Alle Icons auf alle Uhren übertragen</button><span class="aw-muted" id="libinfo"></span></div><div id="lib"></div></div>' +
        '<div class="aw-card"><h3>Icons auf der Uhr</h3><div class="aw-row"><select class="aw-in" data-role="none" id="idev" style="width:200px">' +
        CFG.devices.map(d => '<option value="' + esc(d.id) + '">' + esc(d.name) + '</option>').join('') + '</select>' +
        '<button class="aw-btn" data-role="none" onclick="devIcons()">Anzeigen</button><button class="aw-btn" data-role="none" onclick="syncIcons(document.getElementById(\'idev\').value)">Fehlende übertragen</button></div><div id="devicons"></div></div>';
    drawLib();
}
async function drawLib() {
    const lib = await loadIconLib(), r = await api('icons');
    document.getElementById('libinfo').textContent = lib.length + ' Icons' + (r.pil === false ? ' – Achtung: python3-pil fehlt, PNG-Icons können nicht umgewandelt werden' : '');
    document.getElementById('lib').innerHTML = lib.length ? '<div class="aw-icogrid">' + lib.map(i =>
        '<div title="' + esc((i.title || '') + ' ' + (i.width ? i.width + '×' + i.height : '')) + '"><span class="del" onclick="delIcon(\'' + esc(i.name) + '\')" title="löschen">✕</span>' +
        '<img class="aw-ico big" src="ajax.php?a=icon_img&name=' + encodeURIComponent(i.name) + '&t=' + (i.added || 0) + '"><span><b>' + esc(i.name) + '</b></span><span class="aw-muted">' + esc(i.title || i.source || '') + '</span></div>').join('') + '</div>'
        : '<p class="aw-muted">Noch keine Icons.</p>';
}
async function fetchIcons(ids, title) {
    if (!String(ids).trim()) return;
    msg('Lade Icons …', true);
    const r = await api('icon_fetch', {__post: 1, ids: ids, title: title || ''});
    msg(r.results ? Object.entries(r.results).map(e => e[0] + ': ' + e[1]).join(', ') : (r.error || 'Fehler'), r.ok);
    drawLib();
}
async function searchIcons() {
    const q = document.getElementById('lmq').value, info = document.getElementById('lminfo');
    info.textContent = 'Suche … (beim ersten Mal wird die LaMetric-Liste geladen)';
    const r = await api('icon_search', {q: q});
    if (!r.ok) { info.textContent = 'Fehler: ' + r.error; return; }
    info.textContent = r.icons.length + ' Treffer (von ' + r.total + ' Icons im LaMetric-Verzeichnis)';
    document.getElementById('lmres').innerHTML = '<div class="aw-icogrid">' + r.icons.map(i =>
        '<div title="Klick = zur Bibliothek hinzufügen" onclick="fetchIcons(\'' + i.id + '\',' + esc(JSON.stringify(i.title)) + ')"><img class="aw-ico big" loading="lazy" src="' + esc(i.thumb) + '">' +
        '<span><b>' + i.id + '</b>' + (i.animated ? ' ▶' : '') + '</span><span class="aw-muted">' + esc(i.title) + '</span></div>').join('') + '</div>';
}
async function uploadIcon() {
    const name = document.getElementById('upname').value.trim(), file = document.getElementById('upfile').files[0];
    if (!name || !file) { msg('Bitte Name und Datei angeben', false); return; }
    const fd = new FormData(); fd.append('name', name); fd.append('file', file);
    let r;
    try { r = await (await fetch('ajax.php?a=icon_upload', {method: 'POST', body: fd})).json(); } catch (e) { r = {ok: false, error: String(e)}; }
    msg(r.ok ? 'Icon „' + name + '“ gespeichert' : 'Fehler: ' + r.error, r.ok);
    drawLib();
}
async function delIcon(name) {
    if (!confirm('Icon „' + name + '“ aus der Bibliothek löschen? (Auf den Uhren bleibt es erhalten.)')) return;
    await api('icon_delete', {__post: 1, name: name});
    drawLib();
}
async function syncIcons(dev) {
    msg('Übertrage Icons …', true);
    const r = await api('icon_sync', {__post: 1, dev: dev});
    msg(r.results ? Object.entries(r.results).map(e => devName(e[0]) + ': ' + e[1]).join(' | ') : (r.error || 'Fehler'), r.ok);
    if (dev !== 'all') devIcons();
}
async function devIcons() {
    const dev = document.getElementById('idev').value, el = document.getElementById('devicons');
    if (!dev) return;
    el.innerHTML = '<span class="aw-muted">Lade …</span>';
    const r = await api('icon_device', {dev: dev});
    if (!r.ok) { el.innerHTML = '<span class="aw-muted">Fehler: ' + esc(r.error) + ' (die Uhr muss per HTTP erreichbar sein)</span>'; return; }
    const lib = (window._iconLib || []).map(i => i.name);
    el.innerHTML = '<p class="aw-muted">' + r.files.length + ' Dateien im Ordner /ICONS</p><div class="aw-icogrid">' + r.files.map(f => {
        const n = f.name.replace(/\.[^.]+$/, '');
        // preview straight from the clock; fallback: library copy, then LaMetric thumbnail for numeric names
        const fb = lib.includes(n) ? 'ajax.php?a=icon_img&name=' + encodeURIComponent(n) : /^\d+$/.test(n) ? 'https://developer.lametric.com/content/apps/icon_thumbs/' + n : '';
        return '<div><span class="del" onclick="delDevIcon(\'' + esc(dev) + '\',\'' + esc(f.name) + '\')" title="von der Uhr löschen">✕</span>' +
            '<img class="aw-ico big" src="ajax.php?a=dev_icon_img&dev=' + encodeURIComponent(dev) + '&file=' + encodeURIComponent(f.name) + '"' +
            ' data-fb="' + esc(fb) + '" onerror="if(this.dataset.fb){this.src=this.dataset.fb;this.dataset.fb=\'\';this.title=\'Vorschau aus Bibliothek/LaMetric\'}else{this.style.visibility=\'hidden\'}">' +
            '<span>' + esc(f.name) + '</span><span class="aw-muted">' + f.size + ' B</span>' +
            (lib.includes(n) ? '<span class="aw-muted">✔ in Bibliothek</span>' : '<button class="aw-btn" data-role="none" style="font-size:11px;padding:2px 6px" onclick="importIcon(\'' + esc(dev) + '\',\'' + esc(f.name) + '\')">In Bibliothek</button>') + '</div>';
    }).join('') + '</div>';
}
async function importIcon(dev, file) {
    const r = await api('icon_import', {__post: 1, dev: dev, file: file});
    msg(r.ok ? '„' + file + '“ in die Bibliothek übernommen' : 'Fehler: ' + r.error, r.ok);
    if (r.ok) { await drawLib(); devIcons(); }
}
async function delDevIcon(dev, name) {
    if (!confirm('„' + name + '“ von der Uhr löschen?')) return;
    const r = await api('icon_device_delete', {__post: 1, dev: dev, name: name});
    msg(r.ok ? 'Gelöscht' : 'Fehler: ' + r.error, r.ok);
    devIcons();
}

/* ------------------------------------------------------------------ Einstellungen */
function renderSettings() {
    const c = CFG;
    const f = (k, ph = '', type = 'text') => '<input class="aw-in" data-role="none" id="g_' + k + '" type="' + type + '" value="' + esc(c[k] === undefined ? '' : c[k]) + '" placeholder="' + esc(ph) + '">';
    let h = '<div class="aw-card"><h3>Plugin</h3><div class="aw-form">' +
        '<label>MQTT-Basis-Topic des Plugins</label>' + f('topic', 'awtrixng') +
        '<label>Apps erneut senden alle (s)</label>' + f('republish_s', '300 (0 = nur bei Änderung/Neustart)', 'number') +
        '<label>Statusabfrage HTTP-Uhren (s)</label>' + f('poll_s', '30', 'number') +
        '<label>Standard-Dauer Benachrichtigung (ms)</label><input class="aw-in" data-role="none" id="g_ndur" type="number" value="' + esc((c.notify_defaults || {}).durationMs || 8000) + '">' +
        '<label>Neue Uhren automatisch suchen</label><div><input type="checkbox" data-role="none" id="g_discovery" ' + (c.discovery ? 'checked' : '') + '></div>' +
        '<label>Icons automatisch übertragen</label><div><input type="checkbox" data-role="none" id="g_icon_autosync" ' + (c.icon_autosync !== false ? 'checked' : '') + '> <span class="aw-muted">fehlende Icons (Bibliothek oder LaMetric-ID) vor dem Senden auf die Uhr laden – Uhr muss per HTTP erreichbar sein</span></div>' +
        '<label>Log-Level</label><select class="aw-in" data-role="none" id="g_loglevel">' + ['DEBUG', 'INFO', 'WARNING', 'ERROR'].map(l => '<option' + (c.loglevel === l ? ' selected' : '') + '>' + l + '</option>').join('') + '</select>' +
        '<label>API-Schlüssel (api.php)</label><div class="aw-row" style="margin:0">' + f('api_key') + '<button class="aw-btn" data-role="none" onclick="document.getElementById(\'g_api_key\').value=Array.from(crypto.getRandomValues(new Uint8Array(12))).map(b=>b.toString(16).padStart(2,\'0\')).join(\'\')">Neu</button></div>' +
        '<label>Eigener MQTT-Broker <span class="aw-muted">(leer = LoxBerry)</span></label><div class="aw-row" style="margin:0">' + f('mqtt_host', 'Host') + f('mqtt_port', 'Port', 'number') + f('mqtt_user', 'Benutzer') + f('mqtt_pass', 'Passwort', 'password') + '</div>' +
        '</div><div class="aw-row"><button class="aw-btn pri" data-role="none" onclick="saveGeneral()">Speichern</button>' +
        '<button class="aw-btn" data-role="none" onclick="daemon(\'restart\')">Dienst neu starten</button></div></div>';
    h += updatesCard();
    h += '<div class="aw-card"><h3>Einstellungen der Uhr</h3><div class="aw-row">Uhr: <select class="aw-in" data-role="none" id="sdev" onchange="loadDevSettings()">' +
        '<option value="all">Alle Uhren</option>' + CFG.devices.map(d => '<option value="' + esc(d.id) + '">' + esc(d.name) + '</option>').join('') + '</select>' +
        '<button class="aw-btn" data-role="none" onclick="loadDevSettings()">Von Uhr laden</button>' +
        '<button class="aw-btn" data-role="none" onclick="loadSnapshot(false)">Aus Backup laden</button>' +
        '<button class="aw-btn" data-role="none" onclick="loadSnapshot(true)">Gesicherten Stand komplett zurückspielen</button>' +
        '<span class="aw-muted" id="sinfo"></span></div><div id="sform"></div></div>';
    document.getElementById('aw-root').innerHTML = h;
    drawDevSettings({});
}
function updatesCard() {
    const rel = STATE.releases || {}, fws = rel.firmware || {};
    const row = (fw) => {
        const r = fws[fw] || {};
        return '<tr><td>' + esc(FIRMWARES[fw]) + '</td><td>' + (r.error ? '<span class="aw-muted">nicht abrufbar: ' + esc(r.error) + '</span>' :
            '<b>' + esc(r.version || '–') + '</b>' + (r.published ? ' <span class="aw-muted">(' + esc(String(r.published).slice(0, 10)) + ')</span>' : '') +
            (r.url ? ' <a href="' + esc(r.url) + '" target="_blank">Release</a>' : '')) + '</td></tr>';
    };
    const devs = CFG.devices.map(d => {
        const u = (STATE.updates || {})[d.id] || {};
        return '<tr><td>' + esc(d.name) + '</td><td>' + esc(u.current || '–') + '</td><td>' + (u.available ? '<b>Update auf ' + esc(u.latest) + '</b> <button class="aw-btn" data-role="none" onclick="fwUpdate(\'' + d.id + '\')">Installieren</button>' :
            u.current && u.latest ? 'aktuell' : '–') + (u.untested ? ' <span style="color:#e65100">neuere API-Generation – Plugin-Update prüfen</span>' : '') + '<div id="fw_' + d.id + '" class="aw-muted"></div></td></tr>';
    }).join('');
    return '<div class="aw-card"><h3>Updates</h3>' +
        '<p>Plugin-Version: <b>' + esc(PLUGIN_VERSION) + '</b> <span class="aw-muted">– Plugin-Updates installierst du über LoxBerry → Plugin-Verwaltung (automatisch, sobald eine Update-Quelle hinterlegt ist).</span></p>' +
        '<table class="aw-tbl" style="max-width:700px"><tr><th>Firmware</th><th>Neueste Version auf GitHub</th></tr>' + row('ng') + row('awtrix3') + '</table>' +
        '<p class="aw-muted">Zuletzt geprüft: ' + (rel.checked ? new Date(rel.checked * 1000).toLocaleString() : 'noch nie') + ' – automatisch alle 12 Stunden. ' +
        '<button class="aw-btn" data-role="none" onclick="fwCheck()">Jetzt prüfen</button></p>' +
        (devs ? '<table class="aw-tbl"><tr><th>Uhr</th><th>Installiert</th><th>Status</th></tr>' + devs + '</table>' : '') +
        '<p class="aw-muted">Für Loxone: <code>' + esc(CFG.topic) + '/&lt;ID&gt;/update</code> = 1, wenn ein Firmware-Update verfügbar ist.</p></div>';
}
async function fwCheck() {
    msg('Prüfe GitHub …', true);
    const r = await api('fw_check');
    if (!r.ok) { msg('Fehler: ' + r.error, false); return; }
    STATE.releases = r.releases;
    msg('Versionen aktualisiert – der Dienst übernimmt sie in Kürze.', true);
    setTimeout(load, 3000);
}
function saveGeneral() {
    const g = id => document.getElementById('g_' + id);
    saveCfg({general: {topic: g('topic').value, republish_s: g('republish_s').value, poll_s: g('poll_s').value, discovery: g('discovery').checked, icon_autosync: g('icon_autosync').checked,
        loglevel: g('loglevel').value, api_key: g('api_key').value, mqtt_host: g('mqtt_host').value, mqtt_port: g('mqtt_port').value,
        mqtt_user: g('mqtt_user').value, mqtt_pass: g('mqtt_pass').value, notify_defaults: Object.assign({}, CFG.notify_defaults || {}, {durationMs: +g('ndur').value || 8000})}});
}
const SET_FIELDS = [
    ['brightness', 'Helligkeit (0–255)', 'number'], ['autoBrightness', 'Automatische Helligkeit', 'bool'],
    ['appDurationMs', 'Anzeigedauer je App (ms)', 'number'], ['autoTransition', 'Apps automatisch wechseln', 'bool'],
    ['transitionDurationMs', 'Übergangsdauer (ms)', 'number'], ['textColor', 'Standard-Textfarbe', 'color'],
    ['uppercase', 'Großbuchstaben', 'bool'], ['time24h', '24-Stunden-Format', 'bool'], ['timeShowSeconds', 'Sekunden anzeigen', 'bool'],
    ['useCelsius', 'Celsius', 'bool'], ['volume', 'Lautstärke (0–100)', 'number'], ['blockNavigation', 'Tasten-Navigation sperren', 'bool']];
const BUILTIN = ['Time', 'Date', 'Temperature', 'Humidity', 'Battery'];
function drawDevSettings(s) {
    let h = '<div class="aw-form">';
    for (const [k, label, t] of SET_FIELDS) {
        h += '<label><input type="checkbox" data-role="none" class="sset" data-k="' + k + '" title="mitsenden"> ' + esc(label) + '</label>';
        if (t === 'bool') h += '<div><input type="checkbox" data-role="none" id="s_' + k + '" ' + (s[k] ? 'checked' : '') + ' onchange="markSet(\'' + k + '\')"></div>';
        else if (t === 'color') h += '<div><input type="color" data-role="none" id="s_' + k + '" value="' + esc(s[k] || '#FFFFFF') + '" oninput="markSet(\'' + k + '\')"></div>';
        else h += '<input class="aw-in" data-role="none" type="number" id="s_' + k + '" value="' + esc(s[k] === undefined ? '' : s[k]) + '" oninput="markSet(\'' + k + '\')">';
    }
    h += '</div><p class="aw-muted">Nur angehakte Felder werden gesendet (Änderungen haken automatisch an).</p>' +
        '<div class="aw-row"><button class="aw-btn pri" data-role="none" onclick="sendDevSettings()">An Uhr senden</button></div>' +
        '<h4>Eingebaute Apps</h4><div class="aw-row">' + BUILTIN.map(b => '<span style="margin-right:10px">' + b + ' <button class="aw-btn" data-role="none" onclick="send(document.getElementById(\'sdev\').value,\'apps/' + b + '/enabled\',\'true\')">ein</button>' +
        '<button class="aw-btn" data-role="none" onclick="send(document.getElementById(\'sdev\').value,\'apps/' + b + '/enabled\',\'false\')">aus</button></span>').join('') + '</div>' +
        '<p class="aw-muted">Temperature, Humidity und Battery funktionieren nur, wenn die Uhr den passenden Sensor hat.</p>';
    document.getElementById('sform').innerHTML = h;
}
function markSet(k) { const c = document.querySelector('.sset[data-k="' + k + '"]'); if (c) c.checked = true; }
async function loadDevSettings() {
    const dev = document.getElementById('sdev').value, info = document.getElementById('sinfo');
    if (dev === 'all') { drawDevSettings({}); info.textContent = ''; return; }
    info.textContent = 'Lade …';
    const r = await api('devget', {dev: dev, view: 'settings'});
    if (!r.ok) { info.textContent = r.error; drawDevSettings({}); return; }
    drawDevSettings(r.firmware === 'awtrix3' ? a3ToNg(r.data || {}) : (r.data || {})); info.textContent = 'geladen';
}
// settings stored by the last full backup: fill the form, or send everything back (e.g. after a factory reset)
async function loadSnapshot(sendAll) {
    const dev = document.getElementById('sdev').value, info = document.getElementById('sinfo');
    if (dev === 'all') { msg('Bitte eine einzelne Uhr wählen', false); return; }
    const r = await api('clock_snapshot', {dev: dev});
    if (!r.ok) { info.textContent = r.error; return; }
    const when = new Date(r.taken * 1000).toLocaleString();
    if (!sendAll) {
        const s = r.settings_ng || {};
        drawDevSettings(s);
        Object.keys(s).forEach(markSet);      // only fields contained in the backup, never empty ones
        info.textContent = 'Stand vom ' + when + ' geladen – mit „An Uhr senden“ übertragen';
        return;
    }
    if (!confirm('Alle gesicherten Einstellungen vom ' + when + ' an „' + devName(dev) + '“ senden?')) return;
    send(dev, 'settings', r.settings);
}
// AWTRIX 3 settings (BRI, ATIME ...) -> the NG names used by the form; the daemon translates back when sending
function a3ToNg(s) {
    const m = {BRI: 'brightness', ABRI: 'autoBrightness', ATRANS: 'autoTransition', TCOL: 'textColor', TSPEED: 'transitionDurationMs',
        UPPERCASE: 'uppercase', CEL: 'useCelsius', BLOCKN: 'blockNavigation'}, o = {};
    for (const k in m) if (s[k] !== undefined) o[m[k]] = s[k];
    if (s.ATIME !== undefined) o.appDurationMs = s.ATIME * 1000;
    if (s.VOL !== undefined) o.volume = Math.round(s.VOL * 100 / 30);
    if (s.TFORMAT !== undefined) { o.time24h = String(s.TFORMAT).includes('%H'); o.timeShowSeconds = String(s.TFORMAT).includes('%S'); }
    if (typeof o.textColor === 'number') o.textColor = '#' + o.textColor.toString(16).padStart(6, '0');
    return o;
}
function sendDevSettings() {
    const body = {};
    document.querySelectorAll('.sset:checked').forEach(c => {
        const k = c.dataset.k, el = document.getElementById('s_' + k), t = SET_FIELDS.find(x => x[0] === k)[2];
        body[k] = t === 'bool' ? el.checked : t === 'number' ? Number(el.value) : el.value;
    });
    if (!Object.keys(body).length) { msg('Kein Feld angehakt', false); return; }
    send(document.getElementById('sdev').value, 'settings', body);
}
async function daemon(w) { const r = await api('daemon', {__post: 1, w: w}); msg('Dienst: ' + (r.result || r.error), r.ok); setTimeout(load, 1500); }

/* ------------------------------------------------------------------ Backup */
function fmtSize(b) { return b > 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB'; }
function fmtTs(ts) { return ts ? new Date(ts * 1000).toLocaleString() : '–'; }
function renderBackup() {
    document.getElementById('aw-root').innerHTML =
        '<div class="aw-card"><h3>Backup erstellen</h3><div class="aw-row">' +
        '<button class="aw-btn pri" data-role="none" onclick="location.href=\'ajax.php?a=backup&type=config\'">Einstellungen herunterladen</button>' +
        '<button class="aw-btn" data-role="none" onclick="msg(\'Komplett-Backup wird erstellt (liest die Einstellungen aller erreichbaren Uhren) …\',true);location.href=\'ajax.php?a=backup&type=full\'">Komplett-Backup herunterladen</button></div>' +
        '<p class="aw-muted"><b>Einstellungen</b>: Uhren, Apps, Regeln, Plugin-Einstellungen. <b>Komplett</b>: zusätzlich die Icon-Bibliothek und die Einstellungen jeder erreichbaren Uhr ' +
        '(damit lässt sich eine zurückgesetzte Uhr wieder einrichten: Einstellungen → „Aus Backup laden“). ' +
        'Beide enthalten den API-Schlüssel und ggf. HTTP-Passwörter der Uhren – Datei sicher aufbewahren. ' +
        'Ein Einstellungs-Backup wird außerdem täglich automatisch erstellt (die letzten 14 bleiben erhalten).</p></div>' +
        '<div class="aw-card"><h3>Wiederherstellen</h3><div class="aw-row"><input type="file" data-role="none" id="rfile" accept=".zip">' +
        '<select class="aw-in" data-role="none" id="rmode" style="width:auto"><option value="all">alles im Backup</option><option value="config">nur Einstellungen</option></select>' +
        '<button class="aw-btn pri" data-role="none" onclick="restoreUpload()">Wiederherstellen</button></div>' +
        '<p class="aw-muted">Die aktuellen Einstellungen werden ersetzt; der Dienst startet dabei neu und sendet die Apps erneut an die Uhren.</p></div>' +
        '<div class="aw-card"><h3>Gespeicherte Backups auf dem LoxBerry</h3><div id="blist">Lade …</div></div>' +
        '<div class="aw-card"><h3>Sicherungsziel (PC, NAS, USB-Stick)</h3><div id="btarget">Lade …</div></div>';
    loadBackups();
}
async function loadBackups() {
    const r = await api('backups');
    if (!r.ok) { document.getElementById('blist').textContent = 'Fehler: ' + r.error; return; }
    const row = (b, src) => '<tr><td>' + esc(b.name) + '</td><td>' + fmtTs(b.ts) + '</td><td>' + fmtSize(b.size) + '</td><td>' +
        '<button class="aw-btn" data-role="none" onclick="location.href=\'ajax.php?a=backup_stored&name=' + encodeURIComponent(b.name) + (src ? '&src=target' : '') + '\'">Download</button>' +
        '<button class="aw-btn" data-role="none" onclick="restoreStored(\'' + esc(b.name) + '\',\'' + src + '\')">Wiederherstellen</button>' +
        (src ? '' : '<button class="aw-btn red" data-role="none" onclick="delBackup(\'' + esc(b.name) + '\')">✕</button>') + '</td></tr>';
    const tbl = (list, src) => list.length ? '<table class="aw-tbl"><tr><th>Datei</th><th>Datum</th><th>Größe</th><th></th></tr>' + list.map(b => row(b, src)).join('') + '</table>'
        : '<p class="aw-muted">Keine Backups vorhanden.</p>';
    document.getElementById('blist').innerHTML = tbl(r.backups, '');
    const t = r.target || {}, st = t.status || {};
    document.getElementById('btarget').innerHTML =
        '<div class="aw-form"><label>Ordner</label><div class="aw-row" style="margin:0"><input class="aw-in" data-role="none" id="tpath" value="' + esc(t.path) + '" placeholder="z. B. …/system/storage/smb/192.168.1.10/Backup" style="flex:1">' +
        '<button class="aw-btn" data-role="none" onclick="findTargets()">Suchen</button></div><label></label><div id="tlist"></div>' +
        '<label>Art</label><select class="aw-in" data-role="none" id="tkind" style="width:auto"><option value="config"' + (t.kind !== 'full' ? ' selected' : '') + '>Einstellungen</option><option value="full"' + (t.kind === 'full' ? ' selected' : '') + '>Komplett</option></select>' +
        '<label>Aufbewahren</label><div><input class="aw-in" data-role="none" id="tkeep" type="number" min="1" max="365" value="' + esc(t.keep || 30) + '" style="width:80px"> Backups</div></div>' +
        '<div class="aw-row"><button class="aw-btn" data-role="none" onclick="targetTest()">Schreibtest</button><button class="aw-btn pri" data-role="none" onclick="targetSave()">Speichern</button>' +
        '<button class="aw-btn" data-role="none" onclick="targetSave(true)">Ausschalten</button>' + (t.path ? '<button class="aw-btn" data-role="none" onclick="targetNow()">Jetzt sichern</button>' : '') + '</div>' +
        (t.path ? '<p class="aw-muted">' + (t.error ? '<span style="color:#c62828">' + esc(t.error) + '</span>' : esc(t.info || '')) + '<br>Letzte erfolgreiche Sicherung: ' + fmtTs(st.last_ok) +
            (st.ok === false && st.error ? ' – <span style="color:#c62828">letzter Versuch fehlgeschlagen: ' + esc(st.error) + '</span>' : '') + '</p>' + tbl(t.files || [], 'target') : '') +
        '<p class="aw-muted">Netzwerkfreigaben (PC/NAS) bindest du in LoxBerry unter <b>Netzwerkfreigaben</b> ein, USB-Sticks erscheinen automatisch. ' +
        'Das Plugin sichert einmal täglich dorthin und löscht ältere Backups über der eingestellten Anzahl. Nicht eingehängte Freigaben werden erkannt – es wird nie auf die SD-Karte geschrieben.</p>';
}
async function findTargets() {
    const r = await api('backup_targets'), el = document.getElementById('tlist');
    if (!r.ok) { el.textContent = 'Fehler: ' + r.error; return; }
    el.innerHTML = r.targets.length ? r.targets.map(t => '<div class="aw-row" style="margin:2px 0"><button class="aw-btn" data-role="none" ' + (t.mounted && t.writable ? '' : 'disabled') +
        ' onclick="document.getElementById(\'tpath\').value=' + esc(JSON.stringify(t.path)) + '">Übernehmen</button> ' + esc(t.label) +
        ' <span class="aw-muted">' + esc(t.path) + (t.mounted ? '' : ' – nicht eingehängt') + (t.writable ? '' : ' – nicht beschreibbar') + '</span></div>').join('')
        : '<span class="aw-muted">Keine Freigaben oder Datenträger gefunden (Basis: ' + esc(r.storage_dir) + ').</span>';
}
async function targetTest() {
    const r = await api('backup_target_test', {__post: 1, path: document.getElementById('tpath').value});
    msg(r.ok ? 'Schreibtest erfolgreich: ' + r.info + (r.free ? ', frei: ' + fmtSize(r.free) : '') : 'Fehler: ' + r.error, r.ok);
}
async function targetSave(off) {
    const r = await api('backup_target_save', {__post: 1, path: off ? '' : document.getElementById('tpath').value,
        kind: document.getElementById('tkind').value, keep: document.getElementById('tkeep').value});
    msg(r.ok ? (r.path ? 'Sicherungsziel gespeichert: ' + r.path : 'Sicherungsziel ausgeschaltet') : 'Fehler: ' + r.error, r.ok);
    if (r.ok) { CFG = (await api('get')).cfg || CFG; loadBackups(); }
}
async function targetNow() {
    msg('Sichere …', true);
    const r = await api('backup_target_now', {__post: 1});
    msg(r.ok ? 'Gesichert: ' + r.file : 'Fehler: ' + r.error, r.ok);
    loadBackups();
}
async function delBackup(name) {
    if (!confirm('Backup „' + name + '“ löschen?')) return;
    const r = await api('backup_delete', {__post: 1, name: name});
    msg(r.ok ? 'Gelöscht' : 'Fehler: ' + r.error, r.ok);
    loadBackups();
}
function restoreDone(r) {
    msg(r.ok ? 'Wiederhergestellt: ' + r.restored + ' Dateien (' + (r.kind === 'full' ? 'Komplett' : 'Einstellungen') + '-Backup vom ' + String(r.created || '').replace('T', ' ') + ')' : 'Fehler: ' + r.error, r.ok);
    if (r.ok) setTimeout(load, 1500);
}
async function restoreStored(name, src) {
    const mode = document.getElementById('rmode').value;
    if (!confirm('„' + name + '“ wiederherstellen (' + (mode === 'config' ? 'nur Einstellungen' : 'alles') + ')? Die aktuellen Einstellungen werden ersetzt.')) return;
    msg('Stelle wieder her …', true);
    restoreDone(await api('restore', {__post: 1, name: name, src: src, mode: mode}));
}
async function restoreUpload() {
    const f = document.getElementById('rfile').files[0], mode = document.getElementById('rmode').value;
    if (!f) { msg('Bitte eine Backup-Datei auswählen', false); return; }
    if (!confirm('„' + f.name + '“ wiederherstellen (' + (mode === 'config' ? 'nur Einstellungen' : 'alles') + ')? Die aktuellen Einstellungen werden ersetzt.')) return;
    const fd = new FormData(); fd.append('file', f); fd.append('mode', mode);
    msg('Lade hoch und stelle wieder her …', true);
    let r;
    try { r = await (await fetch('ajax.php?a=restore', {method: 'POST', body: fd})).json(); } catch (e) { r = {ok: false, error: String(e)}; }
    restoreDone(r);
}

/* ------------------------------------------------------------------ Flashen (first install over USB) */
const ESPTOOL_JS = 'https://unpkg.com/esptool-js@0.6.0/bundle.js';
const NG_DOCS = 'https://blueforcer.github.io/awtrix-ng';
const OFFICIAL_FLASHER = NG_DOCS + '/esp32/getting-started/flashing/';
const TC002_INSTALLER = 'https://github.com/Blueforcer/awtrix-ng/raw/main/installer/tc002/AWTRIX-NG-TC002-Installer-';
let FLASH = {model: 'TC001', info: null};
function hostOs() { const u = navigator.userAgent; return /Windows/i.test(u) ? 'win' : /Mac/i.test(u) ? 'mac' : /Linux/i.test(u) ? 'linux' : ''; }
async function renderFlash() {
    const r = await api('flash_info');
    FLASH.info = r.ok ? r : {};
    drawFlash();
}
function flashModel(m) { FLASH.model = m; drawFlash(); }
function drawFlash() {
    const m = FLASH.model;
    document.getElementById('aw-root').innerHTML =
        '<div class="aw-card"><h3>AWTRIX NG per USB auf die Uhr bringen (Erstinstallation)</h3>' +
        '<p>Welche Uhr möchtest du flashen?</p>' +
        '<span class="aw-model' + (m === 'TC001' ? ' sel' : '') + '" onclick="flashModel(\'TC001\')">Ulanzi TC001<br><span class="aw-muted">32×8, ESP32</span></span>' +
        '<span class="aw-model' + (m === 'TC002' ? ' sel' : '') + '" onclick="flashModel(\'TC002\')">Ulanzi TC002<br><span class="aw-muted">52×16, ESP32-S3</span></span>' +
        '<div class="aw-info">Läuft auf der Uhr schon AWTRIX NG, brauchst du kein Kabel: Updates installierst du unter <a href="index.php?tab=settings">Einstellungen → Updates</a> ' +
        '(oder im Webinterface der Uhr unter System → Maintenance).</div></div>' +
        '<div class="aw-card">' + (m === 'TC001' ? guideTc001() : guideTc002()) + '</div>';
    if (m === 'TC001') flasherState();
}
function guideTc001() {
    const i = FLASH.info || {}, p = i.prepared;
    return '<h3>Schritt für Schritt: Ulanzi TC001</h3><ol class="aw-steps">' +
        '<li><h4>Vorbereiten</h4><ul>' +
        '<li>USB-<b>Daten</b>kabel (USB-C) – reine Ladekabel erzeugen keinen Anschluss am PC.</li>' +
        '<li>PC mit <b>Chrome, Edge oder Opera</b> (für das Flashen im Browser) oder esptool (Offline-Paket).</li>' +
        '<li>Name und Passwort deines <b>2,4-GHz-WLANs</b> bereithalten.</li></ul>' +
        '<div class="aw-warn">Das Flashen ersetzt die Ulanzi-Firmware und löscht WLAN-Daten und die Anmeldung der Ulanzi-App. ' +
        'Wer die Original-Firmware später zurück möchte, sichert sie vorher (Weg B macht das automatisch).</div></li>' +
        '<li><h4>Neueste Firmware auf den LoxBerry laden</h4>' +
        '<div class="aw-row"><button class="aw-btn pri" data-role="none" onclick="flashPrepare()">' + (p ? 'Auf neue Version prüfen' : 'Firmware laden') + '</button>' +
        '<span id="fprep">' + (p ? 'Bereit: <b>AWTRIX NG ' + esc(p.version) + '</b> (' + p.assets.map(esc).join(', ') + ')' :
            '<span class="aw-muted">Noch nicht geladen' + (i.latest ? ' – neueste Version: ' + esc(i.latest) : '') + '</span>') + '</span></div>' +
        '<p class="aw-muted">Der LoxBerry holt <code>usb-awtrix-ng.zip</code> aus dem offiziellen GitHub-Release, prüft die Prüfsumme und entpackt die Images für 4/8/16 MB Flash.</p></li>' +
        '<li><h4>Uhr anschließen</h4><ul><li>Uhr mit dem Datenkabel an den PC stecken (nicht an den LoxBerry).</li>' +
        '<li>Windows: Im Geräte-Manager erscheint unter „Anschlüsse (COM &amp; LPT)“ ein neuer COM-Port. Erscheint keiner: anderes Kabel probieren bzw. den Treiber für den USB-Seriell-Chip installieren (Eintrag mit gelbem Warnzeichen).</li>' +
        '<li>Andere Programme, die den Anschluss benutzen (Arduino, Handy-Tools …), schließen.</li></ul></li>' +
        '<li><h4>Flashen – Weg A: direkt hier im Browser</h4><div id="flasher"></div></li>' +
        '<li><h4>Flashen – Weg B: Offline-Paket mit esptool (mit Sicherung der Original-Firmware)</h4>' +
        '<div class="aw-row"><button class="aw-btn" data-role="none" onclick="msg(\'Paket wird erstellt …\',true);location.href=\'ajax.php?a=flash_package\'">Flash-Paket herunterladen (ZIP)</button></div><ul>' +
        '<li>ZIP am PC entpacken. esptool besorgen: entweder das Programm von <a href="https://github.com/espressif/esptool/releases" target="_blank">github.com/espressif/esptool/releases</a> in den Ordner legen oder mit Python <code>pip install esptool</code>.</li>' +
        '<li>Windows: <code>flash_windows.bat</code> doppelklicken – Linux/macOS: <code>sh flash_linux_mac.sh</code>.</li>' +
        '<li>Das Skript fragt nach dem Port, liest die Flash-Größe, sichert auf Wunsch die Original-Firmware (<code>tc001-original-4mb.bin</code>) und schreibt AWTRIX NG.</li></ul>' +
        '<details><summary class="aw-muted">Befehle zum Selbsteingeben</summary><pre class="aw-cmd">python -m esptool --port COM5 flash_id\n' +
        'python -m esptool --chip esp32 --port COM5 --baud 921600 read_flash 0x0 0x400000 tc001-original-4mb.bin\n' +
        'python -m esptool --chip esp32 --port COM5 --baud 460800 write_flash 0x0 usb-awtrix-ng-4mb.bin</pre>' +
        '<span class="aw-muted">Port anpassen (Linux <code>/dev/ttyUSB0</code>, macOS <code>/dev/cu.usbserial-…</code>). Nicht mit 921600 Baud schreiben – das bricht bei der TC001 ab. Für 8/16 MB Flash 0x800000/0x1000000 bzw. das passende Image.</span></details></li>' +
        afterFlashSteps('TC001') +
        '<li><h4>Wenn etwas schiefgeht</h4><ul>' +
        '<li><b>Abbruch beim Schreiben:</b> Die Uhr startet erst wieder, wenn ein Schreibvorgang vollständig klappt – einfach wiederholen.</li>' +
        '<li><b>„Unable to verify flash chip connection“:</b> bei esptool zusätzlich <code>--no-stub</code> angeben.</li>' +
        '<li><b>Original-Firmware zurück:</b> <code>python -m esptool --chip esp32 --port COM5 --baud 460800 write_flash 0x0 tc001-original-4mb.bin</code></li>' +
        '<li>Offizielle Anleitung: <a href="' + OFFICIAL_FLASHER + '" target="_blank">AWTRIX NG – Installation ESP32/TC001</a></li></ul></li></ol>';
}
function guideTc002() {
    const i = FLASH.info || {}, os = hostOs();
    const dl = (k, label) => '<a class="aw-btn' + ((os === 'win' && k === 'windows-x64.exe') || (os === 'mac' && k.startsWith('macos')) || (os === 'linux' && k === 'linux-x64.deb') ? ' pri' : '') +
        '" href="' + TC002_INSTALLER + k + '" target="_blank">' + label + '</a>';
    return '<h3>Schritt für Schritt: Ulanzi TC002</h3>' +
        '<div class="aw-info">Für die TC002 gibt es keinen Browser-Flasher und kein esptool-Verfahren. AWTRIX NG wird mit dem offiziellen <b>TC002 USB-Installer</b> installiert.</div><ol class="aw-steps">' +
        '<li><h4>Vorbereiten</h4><ul><li>USB-<b>Daten</b>kabel (USB-C).</li><li>PC mit Windows 10/11 (x64), macOS ab 13.5 oder Linux (x64/ARM64).</li>' +
        '<li>Name und Passwort deines <b>2,4-GHz-WLANs</b> bereithalten.</li></ul>' +
        '<div class="aw-warn">Die Installation entfernt die WLAN-Daten und die Cloud-Anmeldung der Ulanzi-App.</div></li>' +
        '<li><h4>Installer herunterladen</h4><div class="aw-row">' + dl('windows-x64.exe', 'Windows (.exe)') + dl('macos-arm64.dmg', 'macOS Apple Silicon') +
        dl('macos-x64.dmg', 'macOS Intel') + dl('linux-x64.deb', 'Linux x64 (.deb)') + dl('linux-arm64.deb', 'Linux ARM64 (.deb)') + '</div><ul>' +
        '<li>Windows: Die .exe läuft ohne Installation (benötigt WebView2 – in Windows 11 und aktuellem Windows 10 enthalten).</li>' +
        '<li>Linux: Das .deb-Paket richtet die nötige udev-Regel für den USB-Zugriff ein.</li></ul></li>' +
        '<li><h4>Firmware-Datei bereithalten (nur falls der Installer danach fragt)</h4>' +
        (i.tc002_zip ? '<a class="aw-btn" href="' + esc(i.tc002_zip) + '" target="_blank">usb-awtrix-ng-tc002.zip (' + esc(i.latest || '') + (i.tc002_zip_size ? ', ' + fmtSize(i.tc002_zip_size) : '') + ')</a>'
            : '<span class="aw-muted">Version noch nicht ermittelt – <a href="#" onclick="fwCheck().then(renderFlash);return false">jetzt auf GitHub prüfen</a></span>') + '</li>' +
        '<li><h4>Installieren</h4><ul><li>Installer öffnen und warten, bis „<i>Ready when you are.</i>“ erscheint.</li>' +
        '<li>TC002 mit dem Datenkabel anschließen und mit dem <b>Schiebeschalter</b> (seitlich neben USB-C) einschalten. War sie schon an: einmal aus- und wieder einschalten.</li>' +
        '<li>Optional unter „<i>Home Wi-Fi</i>“ dein 2,4-GHz-WLAN eintragen – dann verbindet sich die Uhr gleich danach selbst.</li>' +
        '<li>„<i>Install AWTRIX NG</i>“ drücken. Strom, Kabel und Installer nicht trennen und <b>nicht</b> Reset drücken.</li>' +
        '<li>Die Uhr startet neu, der Installer überträgt die WLAN-Daten. Mit „<i>Open your clock</i>“ öffnest du das Webinterface.</li></ul>' +
        '<div class="aw-info">Windows erkennt die Uhr nicht? Im Geräte-Manager die USB-Schnittstelle der TC002 prüfen – sie braucht einen kompatiblen WinUSB-Treiber. ' +
        'Unterbrochen? Im Installer „<i>Reconnect &amp; finish installation</i>“ mit derselben Uhr wählen.</div></li>' +
        afterFlashSteps('TC002') +
        '<li><h4>Zurück zur Ulanzi-Firmware / Probleme</h4><ul>' +
        '<li><b>Ulanzi-App einmalig starten:</b> Uhr ausschalten, den Drehknopf gedrückt halten und einschalten, bis die Ulanzi-App erscheint. Der nächste Start ohne Knopf startet wieder AWTRIX NG.</li>' +
        '<li><b>AWTRIX NG ganz entfernen:</b> Reset-Taste 5 Sekunden halten – die Uhr löscht ihre Daten und installiert die gespeicherte Ulanzi-Firmware (kann älter als die ausgelieferte sein).</li>' +
        '<li><b>Anzeige „USB RECOVERY“</b> (Update unterbrochen): aus- und einschalten; hilft das nicht, Reset 5 s halten oder mit dem Installer neu installieren.</li>' +
        '<li>Offizielle Anleitung: <a href="' + NG_DOCS + '/tc002/getting-started/tc002/" target="_blank">AWTRIX NG – TC002 installieren</a></li></ul></li></ol>';
}
function afterFlashSteps(model) {
    return '<li><h4>Uhr ins WLAN bringen</h4><ul>' +
        (model === 'TC002' ? '<li>Hast du im Installer kein WLAN eingetragen, öffnet die Uhr wie unten beschrieben ihren Einrichtungs-Hotspot.</li>' : '') +
        '<li>Die Uhr zeigt <b>AP MODE</b> und öffnet nach ca. 15 Sekunden das offene WLAN <b>awtrixng-xxxxxx</b> (ohne Passwort).</li>' +
        '<li>Mit Handy oder PC verbinden – die Einrichtungsseite öffnet sich meist selbst, sonst <b>http://192.168.4.1</b> aufrufen.</li>' +
        '<li>Heim-WLAN wählen, Passwort eintragen, „<i>Save</i>“ und danach „<i>Reboot now</i>“. Die Uhr zeigt anschließend ihre IP-Adresse.</li></ul></li>' +
        '<li><h4>Mit dem LoxBerry verbinden</h4><ul>' +
        '<li>Webinterface der Uhr öffnen (IP-Adresse eingeben) → <b>System → MQTT</b>: Broker-Adresse, Port, Benutzer und Passwort eintragen – die Werte stehen im Reiter <a href="index.php?tab=devices">Uhren</a> unten. Präfix z. B. <code>awtrix_kueche</code>.</li>' +
        '<li>Im Reiter <a href="index.php?tab=devices">Uhren</a> erscheint sie unter „Gefundene Uhren“ → <b>Übernehmen</b>, Modell <b>' + model + '</b> und Firmware <b>AWTRIX NG</b> prüfen, Speichern.</li>' +
        '<li>Fertig: Apps, Icons und Benachrichtigungen laufen ab jetzt über das Plugin. Updates kommen künftig über <a href="index.php?tab=settings">Einstellungen → Updates</a>.</li></ul></li>';
}
async function flashPrepare() {
    const el = document.getElementById('fprep');
    el.innerHTML = '<span class="aw-muted">Lade Firmware von GitHub (ca. 8 MB) …</span>';
    const r = await api('flash_prepare');
    if (!r.ok) { el.innerHTML = '<span style="color:#c62828">Fehler: ' + esc(r.error) + '</span>'; return; }
    FLASH.info = Object.assign(FLASH.info || {}, {prepared: r.prepared});
    drawFlash();
    msg('AWTRIX NG ' + r.prepared.version + ' liegt bereit', true);
}
/* own browser flasher for the TC001 (ESP32): esptool-js over Web Serial, images served by this plugin */
function flasherState() {
    const el = document.getElementById('flasher');
    if (!el) return;
    const p = (FLASH.info || {}).prepared;
    if (!('serial' in navigator) || !window.isSecureContext) {
        el.innerHTML = '<div class="aw-warn">' + (!window.isSecureContext ?
            'Der Browser erlaubt den USB-Zugriff nur auf sicheren Seiten (https:// oder localhost). Diese Seite ist über <b>' + esc(location.protocol + '//' + location.host) + '</b> geöffnet.' :
            'Dieser Browser kann nicht auf USB-Anschlüsse zugreifen (Web Serial). Bitte Chrome, Edge oder Opera am PC verwenden.') + '</div>' +
            '<div class="aw-row"><a class="aw-btn pri" href="' + OFFICIAL_FLASHER + '" target="_blank">Offiziellen AWTRIX-NG-Browser-Flasher öffnen</a></div>' +
            '<p class="aw-muted">Der offizielle Flasher (Chrome/Edge/Opera) erkennt Chip und Flash-Größe selbst und schreibt die neueste Version: dort „<i>Fresh install</i>“ wählen. ' +
            (!window.isSecureContext ? 'Alternativ den LoxBerry per <b>https://</b> öffnen, dann funktioniert der Flasher direkt hier. ' : '') + 'Oder Weg B verwenden.</p>';
        return;
    }
    el.innerHTML = (p ? '' : '<div class="aw-warn">Zuerst in Schritt 2 die Firmware laden.</div>') +
        '<div class="aw-row"><button class="aw-btn pri" data-role="none" id="fl_fresh" ' + (p ? '' : 'disabled') + ' onclick="webFlash(true)">Neu installieren</button>' +
        '<button class="aw-btn" data-role="none" id="fl_upd" ' + (p ? '' : 'disabled') + ' onclick="webFlash(false)">AWTRIX NG neu schreiben (Einstellungen behalten)</button></div>' +
        '<p class="aw-muted">„Neu installieren“ für eine Uhr mit Ulanzi-Firmware: löscht alles, die Uhr startet danach im Einrichtungsmodus. ' +
        'Der Browser fragt nach dem Anschluss – den der Uhr wählen (z. B. „USB Serial“ / COM-Port).</p>' +
        '<p id="fl_status"></p><progress id="fl_prog" max="100" value="0" style="width:100%;display:none"></progress><pre class="aw-cmd" id="fl_log" style="display:none;max-height:200px"></pre>';
}
// NVS (Wi-Fi + settings) inside the merged image: data partition type 0x01 / subtype 0x02 of the partition table at 0x8000
function nvsRange(img) {
    const v = new DataView(img.buffer, img.byteOffset, img.byteLength);
    for (let at = 0x8000; at + 32 <= img.length; at += 32) {
        if (v.getUint16(at, true) !== 0x50AA) break;
        if (img[at + 2] === 0x01 && img[at + 3] === 0x02) {
            const start = v.getUint32(at + 4, true), end = start + v.getUint32(at + 8, true);
            return (start % 0x1000 || end % 0x1000 || end >= img.length) ? null : {start, end};
        }
    }
    return null;
}
async function webFlash(fresh) {
    const status = document.getElementById('fl_status'), prog = document.getElementById('fl_prog'), logEl = document.getElementById('fl_log');
    const p = (FLASH.info || {}).prepared;
    if (!p) return;
    if (fresh && !confirm('AWTRIX NG ' + p.version + ' neu installieren?\n\nDabei werden die Ulanzi-Firmware, WLAN-Daten und alle Einstellungen der Uhr gelöscht.')) return;
    let port;
    try { port = await navigator.serial.requestPort(); } catch (e) { return; }          // picker closed
    const btns = [document.getElementById('fl_fresh'), document.getElementById('fl_upd')];
    btns.forEach(b => { b.disabled = true; });
    logEl.style.display = ''; logEl.textContent = '';
    const terminal = {clean() { logEl.textContent = ''; }, write(d) { logEl.textContent += d; logEl.scrollTop = logEl.scrollHeight; }, writeLine(d) { this.write(d + '\n'); }};
    let transport = null, writing = false;
    try {
        status.textContent = 'Lade Flash-Werkzeug …';
        const {ESPLoader, Transport} = await import(ESPTOOL_JS);
        transport = new Transport(port, false);
        let loader = null, lastErr = null;
        for (const baud of [460800, 115200]) {          // some USB bridges do not survive the baud switch
            try {
                status.textContent = 'Verbinde (' + baud + ' Baud) …';
                loader = new ESPLoader({transport, baudrate: baud, terminal});
                await loader.main();
                break;
            } catch (e) {
                lastErr = e; loader = null;
                try { await transport.disconnect(); } catch (_) { /* not open */ }
            }
        }
        if (!loader) throw lastErr || new Error('keine Verbindung');
        const chip = loader.chip.CHIP_NAME;
        if (chip !== 'ESP32') throw new Error('Chip ' + chip + ' erkannt – das ist keine TC001. Für die TC002 bitte den USB-Installer verwenden.');
        const size = await loader.detectFlashSize();
        const asset = 'usb-awtrix-ng-' + String(size).toLowerCase() + '.bin';
        if (!p.assets.includes(asset)) throw new Error('Kein Image für ' + size + ' Flash vorhanden.');
        status.textContent = chip + ', ' + size + ' Flash – lade ' + asset + ' vom LoxBerry …';
        const resp = await fetch('ajax.php?a=flash_file&name=' + encodeURIComponent(asset), {cache: 'no-store'});
        if (!resp.ok) throw new Error(asset + ': HTTP ' + resp.status);
        const img = new Uint8Array(await resp.arrayBuffer());
        const nvs = fresh ? null : nvsRange(img);
        const fileArray = nvs ? [{data: img.subarray(0, nvs.start), address: 0}, {data: img.subarray(nvs.end), address: nvs.end}] : [{data: img, address: 0}];
        const total = fileArray.reduce((s, f) => s + f.data.length, 0), done = fileArray.map(() => 0);
        status.textContent = 'Schreibe ' + asset + ' – Kabel nicht abziehen …';
        prog.style.display = ''; prog.value = 0;
        writing = true;
        await loader.writeFlash({fileArray, flashMode: 'keep', flashFreq: 'keep', flashSize: 'keep', eraseAll: !!fresh, compress: true,
            reportProgress: (i, written) => { done[i] = written; prog.value = done.reduce((a, b) => a + b, 0) / total * 100; }});
        await loader.after('hard_reset');
        status.innerHTML = '<b style="color:#2e7d32">Fertig!</b> ' + (nvs ? 'AWTRIX NG startet mit den bisherigen Einstellungen.' : 'Die Uhr startet neu und öffnet nach ca. 15 Sekunden den Hotspot „awtrixng-…“ – weiter mit dem nächsten Schritt.');
        msg('AWTRIX NG ' + p.version + ' geschrieben', true);
    } catch (e) {
        status.innerHTML = '<b style="color:#c62828">Fehler:</b> ' + esc(e.message || e) + ' – ' + (writing ? 'die Uhr startet erst wieder nach einem erfolgreichen Schreibvorgang: bitte wiederholen.' : 'es wurde nichts geschrieben, die Uhr ist unverändert.');
    } finally {
        prog.style.display = 'none';
        btns.forEach(b => { b.disabled = false; });
        if (transport) { try { await transport.disconnect(); } catch (_) { /* gone */ } }
    }
}

/* ------------------------------------------------------------------ Loxone */
function renderLoxone() {
    const T = esc(CFG.topic), K = esc(CFG.api_key), ex = CFG.devices.length ? esc(CFG.devices[0].id) : 'kueche';
    const ids = CFG.devices.map(d => '<code>' + esc(d.id) + '</code> (' + esc(d.name) + ')').join(', ') || 'noch keine';
    const url = (q) => '<code>' + esc(API_BASE) + '?key=' + K + '&amp;' + q + '</code>';
    document.getElementById('aw-root').innerHTML =
        '<div class="aw-card"><h3>Uhren-IDs</h3><p>' + ids + ' – statt einer ID kann überall <code>all</code> verwendet werden.</p></div>' +
        '<div class="aw-card"><h3>Variante A: Virtueller Ausgang per HTTP (am einfachsten)</h3>' +
        '<p>Virtueller Ausgang in Loxone Config mit Adresse <code>http://&lt;LoxBerry-IP&gt;</code>, darunter Befehle mit diesen URL-Teilen (ab <code>/plugins/…</code>):</p>' +
        '<table class="aw-tbl"><tr><th>Zweck</th><th>Befehl bei EIN / Analogwert</th></tr>' +
        '<tr><td>Benachrichtigung</td><td>' + url('dev=all&amp;notify=Es klingelt&amp;icon=bell&amp;color=FF0000&amp;sound=ding') + '</td></tr>' +
        '<tr><td>Wert als App (Text-Ausgang)</td><td>' + url('dev=' + ex + '&amp;text_temp=&lt;v.1&gt; °C&amp;icon=temp') + '</td></tr>' +
        '<tr><td>Anzeige an/aus</td><td>' + url('dev=' + ex + '&amp;power=&lt;v&gt;') + '</td></tr>' +
        '<tr><td>Helligkeit 0–255 / Auto</td><td>' + url('dev=' + ex + '&amp;brightness=&lt;v&gt;') + ' bzw. <code>brightness=auto</code></td></tr>' +
        '<tr><td>Nächste / vorige App</td><td>' + url('dev=' + ex + '&amp;next=1') + ' / <code>previous=1</code></td></tr>' +
        '<tr><td>Zu App wechseln</td><td>' + url('dev=' + ex + '&amp;switch=Time') + '</td></tr>' +
        '<tr><td>Indikator 1–3</td><td>' + url('dev=' + ex + '&amp;action=indicator/1&amp;value=FF0000') + ' (<code>value=0</code> = aus)</td></tr>' +
        '<tr><td>Moodlight</td><td>' + url('dev=' + ex + '&amp;moodlight=FF8800') + ' (leer/0 = aus)</td></tr>' +
        '<tr><td>Ton</td><td>' + url('dev=' + ex + '&amp;sound=ding') + '</td></tr>' +
        '<tr><td>Meldung schließen / Neustart</td><td>' + url('dev=' + ex + '&amp;dismiss=1') + ' / <code>reboot=1</code></td></tr></table>' +
        '<p class="aw-muted">Optionale Parameter für notify/text: <code>icon</code>, <code>color</code> (Hex ohne #), <code>duration</code> (Sekunden), bei notify zusätzlich <code>sound</code>, <code>hold=1</code>, <code>wakeup=1</code>. ' +
        '<code>icon</code> darf ein Name aus der Icon-Bibliothek oder direkt eine LaMetric-ID sein (wird bei Bedarf automatisch geladen und auf die Uhr übertragen). ' +
        'Eine leere Text-App (<code>text_temp=</code>) entfernt die App von der Uhr. Leerzeichen in Loxone als <code>%20</code> schreiben.</p></div>' +
        '<div class="aw-card"><h3>Variante B: über MQTT</h3>' +
        '<p>Befehle an das Topic <code>' + T + '/cmd/&lt;ID|all&gt;/&lt;Aktion&gt;</code> senden (z. B. über das LoxBerry-MQTT-Gateway: virtueller UDP-Ausgang mit <code>publish ' + T + '/cmd/' + ex + '/notify &lt;v&gt;</code>).</p>' +
        '<table class="aw-tbl"><tr><th>Aktion</th><th>Payload</th></tr>' +
        '<tr><td><code>notify</code></td><td>Text oder AWTRIX-NG-JSON (<code>{"text":"Hallo","icon":"bell","sound":"ding"}</code>)</td></tr>' +
        '<tr><td><code>text/&lt;app&gt;</code></td><td>Text oder JSON; leer = App entfernen</td></tr>' +
        '<tr><td><code>power</code></td><td>1 / 0</td></tr><tr><td><code>brightness</code></td><td>0–255 oder <code>auto</code></td></tr>' +
        '<tr><td><code>next</code>, <code>previous</code>, <code>dismiss</code>, <code>reboot</code></td><td>beliebig</td></tr>' +
        '<tr><td><code>switch</code></td><td>App-Name</td></tr><tr><td><code>indicator/1</code> … <code>/3</code></td><td>Farbe (Hex) oder 0</td></tr>' +
        '<tr><td><code>moodlight</code></td><td>Farbe oder 0</td></tr><tr><td><code>sound</code></td><td>Name (z. B. ding) oder JSON</td></tr>' +
        '<tr><td><code>volume</code></td><td>0–100</td></tr><tr><td><code>raw/&lt;ng-befehl&gt;</code></td><td>wird 1:1 an <code>&lt;präfix&gt;/cmd/&lt;ng-befehl&gt;</code> weitergegeben</td></tr></table></div>' +
        '<div class="aw-card"><h3>Status an den Miniserver</h3><p>Das Plugin veröffentlicht für jede Uhr (retained):</p>' +
        '<p><code>' + T + '/&lt;ID&gt;/online</code>, <code>/battery</code>, <code>/lux</code>, <code>/temperature</code>, <code>/humidity</code>, <code>/app</code>, <code>/power</code>, <code>/brightness</code>, <code>/rssi</code>, <code>/version</code>, <code>/ip</code>, <code>/update</code> (1 = Firmware-Update verfügbar)</p>' +
        '<p>Tasten (nicht retained, 1 = gedrückt, 0 = losgelassen): <code>' + T + '/&lt;ID&gt;/button/left</code>, <code>/select</code>, <code>/right</code> (nur bei Uhren mit MQTT).</p>' +
        '<p>Damit diese Werte im Miniserver ankommen, muss das MQTT-Gateway das Topic <code>' + T + '/#</code> abonnieren. ' +
        'Beim Gateway V1 passiert das automatisch; beim <b>Gateway V2</b> (Standard bei LoxBerry 4) bitte unter ' +
        '<a href="/admin/system/mqtt-gateway.cgi?form=subscriptions" target="_blank">MQTT-Gateway → Abonnements</a> <code>' + T + '/#</code> eintragen.</p></div>';
}

/* ------------------------------------------------------------------ Log */
async function renderLog() {
    document.getElementById('aw-root').innerHTML = '<div class="aw-row"><button class="aw-btn" data-role="none" onclick="renderLog()">Aktualisieren</button>' +
        '<button class="aw-btn" data-role="none" onclick="daemon(\'start\')">Dienst starten</button><button class="aw-btn" data-role="none" onclick="daemon(\'restart\')">Neu starten</button>' +
        '<button class="aw-btn red" data-role="none" onclick="daemon(\'stop\')">Stoppen</button></div><pre class="aw-log" id="logp">Lade …</pre>';
    const r = await api('log');
    const p = document.getElementById('logp');
    p.textContent = r.ok ? r.log : r.error;
    p.scrollTop = p.scrollHeight;
}

load();
</script>
<?php
LBWeb::lbfooter();
?>
