<?php
// Shared helpers for the AWTRIX NG plugin web frontend
require_once "loxberry_system.php";

define('AW_CFG', LBPCONFIGDIR . '/awtrixng.json');
define('AW_STATE', LBPLOGDIR . '/state.json');
define('AW_PY', LBPBINDIR . '/awtrix.py');
define('AW_SH', LBPBINDIR . '/awtrix.sh');
define('AW_LOG', LBPLOGDIR . '/awtrixng.log');

function aw_config() {
    for ($i = 0; $i < 10; $i++) {
        $raw = @file_get_contents(AW_CFG);
        $cfg = json_decode((string)$raw, true);
        if (is_array($cfg)) return $cfg;
        if ($raw === false && !file_exists(AW_CFG)) break;
        usleep(150000);
    }
    return array('topic' => 'awtrixng', 'republish_s' => 300, 'poll_s' => 30, 'api_key' => '',
                 'loglevel' => 'INFO', 'discovery' => true, 'devices' => array(), 'apps' => array());
}

function aw_save_config($cfg) {
    if (!is_array($cfg) || !isset($cfg['devices']) || !isset($cfg['apps'])) return false;
    $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) return false;
    $tmp = AW_CFG . '.' . getmypid() . '.tmp';
    if (file_put_contents($tmp, $json, LOCK_EX) === false) return false;
    return rename($tmp, AW_CFG);
}

function aw_state() {
    $s = json_decode((string)@file_get_contents(AW_STATE), true);
    return is_array($s) ? $s : array();
}

function aw_cli($action, $args = array()) {
    $cmd = 'LBHOMEDIR=' . escapeshellarg(LBHOMEDIR) . ' python3 ' . escapeshellarg(AW_PY) . ' ' . escapeshellarg($action);
    foreach ($args as $k => $v) {
        if ($v === null) continue;
        $cmd .= ' ' . escapeshellarg('--' . $k . '=' . (string)$v);   // "=" form: values may start with "-"
    }
    $out = shell_exec($cmd . ' 2>&1');
    $lines = array_filter(explode("\n", trim((string)$out)));
    $res = json_decode((string)end($lines), true);
    return is_array($res) ? $res : array('ok' => false, 'error' => 'Ungültige Antwort: ' . substr((string)$out, 0, 500));
}

function aw_daemon($what) {
    return trim((string)shell_exec('LBHOMEDIR=' . escapeshellarg(LBHOMEDIR) . ' bash ' . escapeshellarg(AW_SH) . ' ' . escapeshellarg($what) . ' 2>&1'));
}

function aw_slug($s) {
    $s = strtolower(trim((string)$s));
    $s = strtr($s, array('ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss'));
    $s = trim(preg_replace('/[^a-z0-9_-]+/', '_', $s), '_');
    return substr($s, 0, 40);
}

// command for the daemon (fast path for Loxone: no Python start)
function aw_queue($dev, $action, $payload) {
    $dir = LBPLOGDIR . '/queue';      // RAM disk on LoxBerry: no SD card writes per command
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $name = sprintf('%s/%.6f_%d.json', $dir, microtime(true), mt_rand(1000, 9999));
    $tmp = $name . '.tmp';
    $ok = file_put_contents($tmp, json_encode(array('dev' => $dev, 'action' => $action, 'payload' => $payload),
                                             JSON_UNESCAPED_UNICODE)) !== false;
    return $ok && rename($tmp, $name);
}

function aw_find_device($cfg, $id) {
    foreach ($cfg['devices'] as $d) if ($d['id'] === $id) return $d;
    return null;
}

// HTTP GET -> array(body|false, http code, error). Uses php-curl when installed, otherwise PHP streams
// (php-curl is not guaranteed on every LoxBerry/Docker image).
function aw_http_get($url, $dev, $timeout) {
    $user = !empty($dev['user']) ? $dev['user'] . ':' . (isset($dev['password']) ? $dev['password'] : '') : '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 3));
        if ($user !== '') curl_setopt($ch, CURLOPT_USERPWD, $user);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return array($body, (int)$code, $err);
    }
    $hdr = $user !== '' ? "Authorization: Basic " . base64_encode($user) . "\r\n" : '';
    $ctx = stream_context_create(array('http' => array('timeout' => $timeout, 'ignore_errors' => true, 'header' => $hdr)));
    $body = @file_get_contents($url, false, $ctx);
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', $http_response_header[0] . ' ', $m)) $code = (int)$m[1];
    $e = error_get_last();
    return array($body, $code, $body === false && $e ? $e['message'] : '');
}

// HTTP GET to a clock (preview, settings, app list ...)
function aw_device_get($dev, $ip, $path, $timeout = 4) {
    if (!$ip) return array('ok' => false, 'error' => 'Keine IP-Adresse bekannt');
    list($body, $code, $err) = aw_http_get('http://' . $ip . $path, $dev, $timeout);
    if ($body === false || $code == 0) return array('ok' => false, 'error' => 'Uhr nicht erreichbar: ' . $err);
    $j = json_decode($body, true);
    if ($code >= 400) return array('ok' => false, 'error' => 'HTTP ' . $code . ': ' . substr($body, 0, 300));
    return array('ok' => true, 'data' => $j === null ? $body : $j);
}

// raw file from the clock's /ICONS folder (GIF/JPEG) -> array(bytes, mime) or null
function aw_device_icon_file($dev, $ip, $file) {
    if (!$ip || !preg_match('/^[A-Za-z0-9_-]{1,64}\.(gif|jpg|jpeg)$/i', $file)) return null;
    list($body, $code) = aw_http_get('http://' . $ip . '/ICONS/' . rawurlencode($file), $dev, 5);
    if ($body === false || $code != 200 || strlen($body) < 6) return null;
    // only real images (some firmwares answer unknown paths with their HTML page)
    if (substr($body, 0, 3) === 'GIF') return array($body, 'image/gif');
    if (substr($body, 0, 2) === "\xFF\xD8") return array($body, 'image/jpeg');
    return null;
}

function aw_device_ip($dev, $state) {
    if (!empty($dev['ip'])) return $dev['ip'];
    return isset($state['devices'][$dev['id']]['ip']) ? $state['devices'][$dev['id']]['ip'] : '';
}

function h($s) {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}
