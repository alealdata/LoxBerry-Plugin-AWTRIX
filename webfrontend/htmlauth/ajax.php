<?php
// AJAX backend of the AWTRIX NG web UI (LoxBerry admin area, protected by LoxBerry login)
require_once "common.php";
header('Content-Type: application/json; charset=utf-8');

@set_time_limit(330);   // slow CLI calls on small Raspberry models (full backup reads every clock)

function out($a) {
    echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function aw_download_file($path, $name, $delete = false) {
    if ($delete) ignore_user_abort(true);   // delete the temp file even if the browser cancels the download
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . basename($name) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    if ($delete) @unlink($path);
    exit;
}

$a = isset($_REQUEST['a']) ? $_REQUEST['a'] : '';
$cfg = aw_config();
$state = aw_state();

switch ($a) {
case 'get':
    $st = aw_daemon('status');
    // self-healing: containers without cron/boot scripts -> start the daemon when the UI is opened
    // (at most once per minute; a manual stop in the log tab sets a marker that prevents this)
    $mark = LBPLOGDIR . '/autostart.ts';
    if ($st !== 'running' && !file_exists(LBPLOGDIR . '/stopped_by_user') && time() - (int)@filemtime($mark) > 60) {
        @touch($mark);
        aw_daemon('start');
        $st = aw_daemon('status');
    }
    out(array('ok' => true, 'cfg' => $cfg, 'state' => $state, 'daemon' => $st,
              'stale' => empty($state['ts']) || time() - $state['ts'] > 30));

case 'state':
    out(array('ok' => true, 'state' => $state, 'daemon' => aw_daemon('status')));

case 'save':
    // body: {"devices":[...]} and/or {"apps":[...]} and/or {"general":{...}}
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) out(array('ok' => false, 'error' => 'Ungültige Daten'));
    if (isset($in['devices']) && is_array($in['devices'])) {
        $devs = array(); $ids = array();
        foreach ($in['devices'] as $d) {
            $d = array_merge(array('id' => '', 'name' => '', 'model' => 'TC001', 'firmware' => 'ng', 'transport' => 'mqtt', 'prefix' => '',
                                   'ip' => '', 'user' => '', 'password' => '', 'enabled' => true), is_array($d) ? $d : array());
            $id = aw_slug(!empty($d['id']) ? $d['id'] : (isset($d['name']) ? $d['name'] : ''));
            if ($id === '' || $id === 'all' || isset($ids[$id])) out(array('ok' => false, 'error' => 'Doppelte oder leere Geräte-ID: ' . $id));
            $ids[$id] = 1;
            $devs[] = array('id' => $id, 'name' => trim((string)$d['name']) ?: $id,
                'model' => in_array($d['model'], array('TC001', 'TC002')) ? $d['model'] : 'TC001',
                'firmware' => $d['firmware'] === 'awtrix3' ? 'awtrix3' : 'ng',
                'transport' => $d['transport'] === 'http' ? 'http' : 'mqtt',
                'prefix' => trim((string)$d['prefix'], " /"), 'ip' => trim((string)$d['ip']),
                'user' => (string)$d['user'], 'password' => (string)$d['password'], 'enabled' => !empty($d['enabled']));
        }
        $cfg['devices'] = $devs;
    }
    if (isset($in['apps']) && is_array($in['apps'])) {
        $apps = array(); $ids = array();
        foreach ($in['apps'] as $p) {
            if (!is_array($p)) continue;
            $id = aw_slug(!empty($p['id']) ? $p['id'] : (isset($p['label']) ? $p['label'] : ''));
            if ($id === '' || isset($ids[$id])) out(array('ok' => false, 'error' => 'Doppelte oder leere App-ID: ' . $id));
            $ids[$id] = 1;
            $p['id'] = $id;
            if (!isset($p['extra']) || !is_array($p['extra'])) $p['extra'] = array();
            if (!isset($p['rules']) || !is_array($p['rules'])) $p['rules'] = array();
            if (!isset($p['devices']) || !is_array($p['devices'])) $p['devices'] = array();
            $apps[] = $p;
        }
        $cfg['apps'] = $apps;
    }
    if (isset($in['general']) && is_array($in['general'])) {
        $g = $in['general'];
        foreach (array('topic', 'loglevel', 'mqtt_host', 'mqtt_user', 'mqtt_pass', 'api_key') as $k)
            if (isset($g[$k])) $cfg[$k] = trim((string)$g[$k]);
        foreach (array('republish_s', 'poll_s', 'mqtt_port') as $k)
            if (isset($g[$k])) $cfg[$k] = max(0, intval($g[$k]));
        if (isset($g['discovery'])) $cfg['discovery'] = !empty($g['discovery']);
        if (isset($g['icon_autosync'])) $cfg['icon_autosync'] = !empty($g['icon_autosync']);
        if (isset($g['notify_defaults']) && is_array($g['notify_defaults'])) $cfg['notify_defaults'] = $g['notify_defaults'];
        $cfg['topic'] = aw_slug($cfg['topic']) ?: 'awtrixng';
    }
    if (empty($cfg['api_key'])) $cfg['api_key'] = bin2hex(random_bytes(12));
    if (!aw_save_config($cfg)) out(array('ok' => false, 'error' => 'Konfiguration konnte nicht gespeichert werden'));
    out(array('ok' => true, 'cfg' => $cfg));

case 'send':
    // direct AWTRIX NG command (cmd = topic part after <prefix>/cmd/)
    $dev = isset($_POST['dev']) ? $_POST['dev'] : 'all';
    $cmd = isset($_POST['cmd']) ? $_POST['cmd'] : '';
    if (!preg_match('#^[A-Za-z0-9_/.-]+$#', $cmd)) out(array('ok' => false, 'error' => 'Ungültiger Befehl'));
    out(aw_cli('send', array('dev' => $dev, 'cmd' => $cmd, 'payload' => isset($_POST['payload']) ? $_POST['payload'] : '')));

case 'devget':
    // read-only HTTP views of a clock by logical name; paths depend on the firmware
    $paths = array(
        'ng' => array('screen' => '/api/v1/display/screen', 'settings' => '/api/v1/settings', 'apps' => '/api/v1/apps', 'device' => '/api/v1/device'),
        'awtrix3' => array('screen' => '/api/screen', 'settings' => '/api/settings', 'apps' => '/api/apps', 'device' => '/api/stats'));
    $dev = aw_find_device($cfg, isset($_GET['dev']) ? $_GET['dev'] : '');
    if (!$dev) out(array('ok' => false, 'error' => 'Gerät unbekannt'));
    $fw = (isset($dev['firmware']) && $dev['firmware'] === 'awtrix3') ? 'awtrix3' : 'ng';
    $view = isset($_GET['view']) ? $_GET['view'] : '';
    if (!isset($paths[$fw][$view])) out(array('ok' => false, 'error' => 'Ansicht nicht erlaubt'));
    $r = aw_device_get($dev, aw_device_ip($dev, $state), $paths[$fw][$view]);
    // AWTRIX 3 screen: plain array of 256 colours (32x8)
    if ($r['ok'] && $view === 'screen' && $fw === 'awtrix3' && is_array($r['data']) && !isset($r['data']['pixels']))
        $r['data'] = array('width' => 32, 'height' => 8, 'pixels' => $r['data']);
    $r['firmware'] = $fw;
    out($r);

/* ---- icon library ---- */
case 'icons':
    out(aw_cli('icon-list'));

case 'icon_img':
    // serve an icon of the library (preview in the web UI)
    $name = isset($_GET['name']) ? $_GET['name'] : '';
    if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $name)) { http_response_code(404); exit; }
    foreach (array('gif' => 'image/gif', 'jpg' => 'image/jpeg') as $ext => $mime) {
        $f = LBPDATADIR . '/icons/' . $name . '.' . $ext;
        if (is_file($f)) {
            header('Content-Type: ' . $mime);
            header('Cache-Control: max-age=60');
            readfile($f);
            exit;
        }
    }
    http_response_code(404);
    exit;

case 'dev_icon_img':
    // preview of an icon that is stored on the clock
    $dev = aw_find_device($cfg, isset($_GET['dev']) ? $_GET['dev'] : '');
    $f = $dev ? aw_device_icon_file($dev, aw_device_ip($dev, $state), isset($_GET['file']) ? $_GET['file'] : '') : null;
    if (!$f) { http_response_code(404); exit; }
    header('Content-Type: ' . $f[1]);
    header('Cache-Control: max-age=300');
    echo $f[0];
    exit;

case 'icon_import':
    // copy an icon from the clock into the plugin library
    $dev = aw_find_device($cfg, isset($_POST['dev']) ? $_POST['dev'] : '');
    $file = isset($_POST['file']) ? $_POST['file'] : '';
    if (!$dev) out(array('ok' => false, 'error' => 'Gerät unbekannt'));
    $f = aw_device_icon_file($dev, aw_device_ip($dev, $state), $file);
    if (!$f) out(array('ok' => false, 'error' => 'Datei konnte nicht von der Uhr geladen werden'));
    $tmp = tempnam(sys_get_temp_dir(), 'awicon');
    file_put_contents($tmp, $f[0]);
    $r = aw_cli('icon-add', array('name' => preg_replace('/\.[^.]+$/', '', $file), 'file' => $tmp));
    @unlink($tmp);
    out($r);

case 'icon_fetch':
    out(aw_cli('icon-fetch', array('ids' => isset($_POST['ids']) ? $_POST['ids'] : '', 'name' => isset($_POST['title']) ? $_POST['title'] : null)));

case 'icon_upload':
    $name = isset($_POST['name']) ? trim($_POST['name']) : '';
    if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $name)) out(array('ok' => false, 'error' => 'Name: nur A-Z a-z 0-9 _ - (max. 40)'));
    if (empty($_FILES['file']['tmp_name']) || !is_uploaded_file($_FILES['file']['tmp_name'])) out(array('ok' => false, 'error' => 'Keine Datei'));
    if ($_FILES['file']['size'] > 512 * 1024) out(array('ok' => false, 'error' => 'Datei zu groß (max. 512 KB)'));
    out(aw_cli('icon-add', array('name' => $name, 'file' => $_FILES['file']['tmp_name'])));

case 'icon_delete':
    out(aw_cli('icon-delete', array('name' => isset($_POST['name']) ? $_POST['name'] : '')));

case 'icon_search':
    out(aw_cli('icon-search', array('q' => isset($_GET['q']) ? $_GET['q'] : '')));

case 'icon_device':
    out(aw_cli('icon-device', array('dev' => isset($_GET['dev']) ? $_GET['dev'] : '')));

case 'icon_sync':
    out(aw_cli('icon-sync', array('dev' => isset($_POST['dev']) ? $_POST['dev'] : 'all', 'name' => isset($_POST['name']) ? $_POST['name'] : null)));

case 'icon_device_delete':
    out(aw_cli('icon-device-delete', array('dev' => isset($_POST['dev']) ? $_POST['dev'] : '', 'name' => isset($_POST['name']) ? $_POST['name'] : '')));

/* ---- backup / restore ---- */
case 'backup':                      // GET: download a new backup (type=config|full)
    $type = (isset($_GET['type']) && $_GET['type'] === 'full') ? 'full' : 'config';
    $r = aw_cli('backup', array('type' => $type));
    if (empty($r['ok']) || !is_file($r['path'])) {
        header('Content-Type: text/plain; charset=utf-8');
        http_response_code(500);
        echo 'Fehler: ' . (isset($r['error']) ? $r['error'] : 'Backup konnte nicht erstellt werden');
        exit;
    }
    aw_download_file($r['path'], $r['name'], true);

case 'backup_stored':               // GET: download a stored backup (name, src=target for the PC/NAS folder)
    $r = aw_cli('backup-path', array('name' => isset($_GET['name']) ? $_GET['name'] : '',
                                     'src' => (isset($_GET['src']) && $_GET['src'] === 'target') ? 'target' : ''));
    if (empty($r['ok'])) {
        header('Content-Type: text/plain; charset=utf-8');
        http_response_code(404);
        echo 'Fehler: ' . (isset($r['error']) ? $r['error'] : 'nicht gefunden');
        exit;
    }
    aw_download_file($r['path'], basename($r['path']));

case 'backups':
    out(aw_cli('backups'));

case 'backup_delete':
    out(aw_cli('backup-delete', array('name' => isset($_POST['name']) ? $_POST['name'] : '')));

case 'backup_targets':
    out(aw_cli('backup-targets'));

case 'backup_target_test':
    out(aw_cli('backup-target-test', array('file' => isset($_POST['path']) ? trim($_POST['path']) : '')));

case 'backup_target_save':          // path "" = off; otherwise tested before it is stored
    $path = isset($_POST['path']) ? trim($_POST['path']) : '';
    if ($path !== '') {
        $t = aw_cli('backup-target-test', array('file' => $path));
        if (empty($t['ok'])) out($t);
        $path = $t['path'];
    }
    $cfg['backup_target'] = $path;
    $cfg['backup_target_kind'] = (isset($_POST['kind']) && $_POST['kind'] === 'full') ? 'full' : 'config';
    $cfg['backup_target_keep'] = max(1, min(365, intval(isset($_POST['keep']) ? $_POST['keep'] : 30)));
    if (!aw_save_config($cfg)) out(array('ok' => false, 'error' => 'Konfiguration konnte nicht gespeichert werden'));
    out(array('ok' => true, 'path' => $path));

case 'backup_target_now':
    out(aw_cli('backup-target-now'));

case 'restore':                     // upload (multipart) or stored backup name
    $mode = (isset($_POST['mode']) && $_POST['mode'] === 'config') ? 'config' : 'all';
    if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
        if ($_FILES['file']['size'] > 50 * 1024 * 1024) out(array('ok' => false, 'error' => 'Datei zu groß'));
        $tmp = LBPDATADIR . '/restore_upload_' . getmypid() . '.zip';
        move_uploaded_file($_FILES['file']['tmp_name'], $tmp);
        $insp = aw_cli('backup-inspect', array('file' => $tmp));
        if (empty($insp['ok'])) { @unlink($tmp); out($insp); }
        aw_daemon('stop');
        $r = aw_cli('restore', array('file' => $tmp, 'type' => $mode));
        @unlink($tmp);
    } elseif (!empty($_POST['name'])) {
        aw_daemon('stop');
        $r = aw_cli('restore', array('name' => $_POST['name'], 'type' => $mode,
                                     'src' => (isset($_POST['src']) && $_POST['src'] === 'target') ? 'target' : ''));
    } else {
        out(array('ok' => false, 'error' => 'Keine Datei ausgewählt'));
    }
    @unlink(LBPLOGDIR . '/stopped_by_user');
    aw_daemon('start');
    out($r);

case 'clock_snapshot':
    out(aw_cli('clock-snapshot', array('dev' => isset($_GET['dev']) ? $_GET['dev'] : '')));

/* ---- first installation over USB (flash from the PC) ---- */
case 'flash_info':
    out(aw_cli('flash-info'));

case 'flash_prepare':               // downloads the USB images of the latest release onto the LoxBerry
    out(aw_cli('flash-prepare'));

case 'flash_file':                  // image for the browser flasher (same origin: no CORS problem with GitHub)
    $name = isset($_GET['name']) ? $_GET['name'] : '';
    if (!preg_match('/^usb-awtrix-ng-\d{1,2}mb\.bin$/', $name)) { http_response_code(404); exit; }
    $best = null; $bestv = '';
    foreach ((array)glob(LBPDATADIR . '/flash/*/index.json') as $ix) {
        $j = json_decode((string)@file_get_contents($ix), true);
        if (is_array($j) && (!$best || version_compare(ltrim($j['version'], 'v'), ltrim($bestv, 'v'), '>'))) { $best = dirname($ix); $bestv = $j['version']; }
    }
    $f = $best ? $best . '/' . $name : '';
    if (!$f || !is_file($f)) { http_response_code(404); exit; }
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($f));
    header('Cache-Control: no-store');
    readfile($f);
    exit;

case 'flash_package':               // GET: ZIP for the PC (images + esptool scripts + guide)
    $r = aw_cli('flash-package');
    if (empty($r['ok']) || !is_file($r['path'])) {
        header('Content-Type: text/plain; charset=utf-8');
        http_response_code(500);
        echo 'Fehler: ' . (isset($r['error']) ? $r['error'] : 'Paket konnte nicht erstellt werden');
        exit;
    }
    aw_download_file($r['path'], $r['name'], true);

/* ---- firmware updates of the clocks ---- */
case 'fw_check':
    out(aw_cli('fw-check'));

case 'fw_update':
    // runs in the background (download + upload can take minutes); progress via fw_status
    $dev = aw_find_device($cfg, isset($_POST['dev']) ? $_POST['dev'] : '');
    if (!$dev) out(array('ok' => false, 'error' => 'Gerät unbekannt'));
    @file_put_contents(LBPLOGDIR . '/fwupdate_' . $dev['id'] . '.json', json_encode(array('phase' => 'start', 'msg' => 'Starte …', 'ts' => time())));
    exec('LBHOMEDIR=' . escapeshellarg(LBHOMEDIR) . ' nohup python3 ' . escapeshellarg(AW_PY) . ' fw-update ' .
         escapeshellarg('--dev=' . $dev['id']) . ' > /dev/null 2>&1 &');
    out(array('ok' => true));

case 'fw_status':
    $id = aw_slug(isset($_GET['dev']) ? $_GET['dev'] : '');
    $s = json_decode((string)@file_get_contents(LBPLOGDIR . '/fwupdate_' . $id . '.json'), true);
    out(array('ok' => true, 'status' => is_array($s) ? $s : null));

case 'daemon':
    $w = isset($_POST['w']) ? $_POST['w'] : 'status';
    if (!in_array($w, array('start', 'stop', 'restart', 'status'))) $w = 'status';
    if ($w === 'stop') @touch(LBPLOGDIR . '/stopped_by_user');
    elseif ($w !== 'status') @unlink(LBPLOGDIR . '/stopped_by_user');
    out(array('ok' => true, 'result' => aw_daemon($w)));

case 'log':
    $lines = @file(AW_LOG, FILE_IGNORE_NEW_LINES);
    out(array('ok' => true, 'log' => $lines ? implode("\n", array_slice($lines, -400)) : '(leer)'));

case 'explore':
    $sec = max(1, min(15, intval(isset($_GET['seconds']) ? $_GET['seconds'] : 5)));
    $flt = isset($_GET['filter']) && $_GET['filter'] !== '' ? $_GET['filter'] : '#';
    out(aw_cli('explore', array('seconds' => $sec, 'filter' => $flt)));

case 'mqttinfo':
    $r = aw_cli('mqtt-info');
    $r['lbip'] = $_SERVER['SERVER_ADDR'];
    // the address the browser used is usually the one the clock can reach as well (Docker: host IP, not the container IP)
    $browserHost = preg_replace('/:\d+$/', '', isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '');
    $browserHost = trim($browserHost, '[]');
    if (in_array($r['host'], array('localhost', '127.0.0.1', '::1'))) {
        $r['host_for_clock'] = filter_var($browserHost, FILTER_VALIDATE_IP) ? $browserHost : $_SERVER['SERVER_ADDR'];
    } else {
        $r['host_for_clock'] = $r['host'];
    }
    // Docker bridge networks (172.16.0.0/12): container address is not reachable from the clock
    $r['docker_hint'] = (bool)preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $_SERVER['SERVER_ADDR']);
    out($r);

default:
    out(array('ok' => false, 'error' => 'Unbekannte Aktion'));
}
