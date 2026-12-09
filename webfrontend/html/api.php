<?php
// Public HTTP interface for Loxone virtual outputs (no LoxBerry login, protected by the API key).
//   /plugins/awtrixng/api.php?key=KEY&dev=all&action=notify&value=Hallo Welt
//   /plugins/awtrixng/api.php?key=KEY&dev=kueche&action=text/temp&value=<v.1> °C
//   /plugins/awtrixng/api.php?key=KEY&dev=kueche&action=power&value=<v>
// Short forms: &notify=Text, &text_<app>=Text, &power=1, &brightness=80
// Optional for notify: icon, color, duration (seconds), sound, hold=1
require_once "loxberry_system.php";
header('Content-Type: application/json; charset=utf-8');

$cfg = json_decode((string)@file_get_contents(LBPCONFIGDIR . '/awtrixng.json'), true);
$key = isset($_REQUEST['key']) ? (string)$_REQUEST['key'] : '';
if (!is_array($cfg) || empty($cfg['api_key']) || !hash_equals((string)$cfg['api_key'], $key)) {
    http_response_code(403);
    echo json_encode(array('ok' => false, 'error' => 'Ungültiger Schlüssel'));
    exit;
}

$dev = isset($_REQUEST['dev']) ? (string)$_REQUEST['dev'] : 'all';
$action = isset($_REQUEST['action']) ? (string)$_REQUEST['action'] : '';
$value = isset($_REQUEST['value']) ? (string)$_REQUEST['value'] : '';
if ($action === '') {
    foreach (array('notify', 'power', 'brightness', 'switch', 'sound', 'moodlight', 'volume') as $k) {
        if (isset($_REQUEST[$k])) { $action = $k; $value = (string)$_REQUEST[$k]; break; }
    }
    foreach ($_REQUEST as $k => $v) {
        if ($action === '' && strpos($k, 'text_') === 0) { $action = 'text/' . substr($k, 5); $value = (string)$v; }
    }
    foreach (array('next', 'previous', 'dismiss', 'reboot') as $k) if ($action === '' && isset($_REQUEST[$k])) $action = $k;
}
if (!preg_match('#^[A-Za-z0-9_/-]{1,80}$#', $action) || !preg_match('#^[A-Za-z0-9_*-]{1,40}$#', $dev)) {
    http_response_code(400);
    echo json_encode(array('ok' => false, 'error' => 'action/dev fehlt oder ungültig'));
    exit;
}

// notifications/text with extras -> JSON payload
$payload = $value;
if ($action === 'notify' || strpos($action, 'text/') === 0) {
    $extra = array();
    if (!empty($_REQUEST['icon'])) $extra['icon'] = (string)$_REQUEST['icon'];
    if (!empty($_REQUEST['color'])) $extra['textColor'] = (string)$_REQUEST['color'];
    if (!empty($_REQUEST['duration'])) $extra['durationMs'] = intval(floatval($_REQUEST['duration']) * 1000);
    if ($action === 'notify') {
        if (!empty($_REQUEST['sound'])) $extra['sound'] = (string)$_REQUEST['sound'];
        if (!empty($_REQUEST['hold'])) $extra['hold'] = true;
        if (!empty($_REQUEST['wakeup'])) $extra['wakeup'] = true;
    }
    if ($extra && $value !== '') $payload = json_encode(array_merge(array('text' => $value), $extra), JSON_UNESCAPED_UNICODE);
}

// queue on the RAM disk (no SD card writes per Loxone command); refuse when the daemon does not consume it
$dir = LBPLOGDIR . '/queue';
if (!is_dir($dir)) @mkdir($dir, 0775, true);
$pending = glob($dir . '/*.json');
if ($pending !== false && count($pending) > 300) {
    http_response_code(503);
    echo json_encode(array('ok' => false, 'error' => 'Dienst verarbeitet keine Befehle (läuft er?)'));
    exit;
}
$name = sprintf('%s/%.6f_%d.json', $dir, microtime(true), mt_rand(1000, 9999));
$ok = file_put_contents($name . '.tmp', json_encode(array('dev' => $dev, 'action' => $action, 'payload' => $payload),
                                                   JSON_UNESCAPED_UNICODE)) !== false && rename($name . '.tmp', $name);
echo json_encode(array('ok' => $ok, 'dev' => $dev, 'action' => $action));
