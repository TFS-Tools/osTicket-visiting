<?php

if (function_exists('ignore_user_abort'))
    @ignore_user_abort(true);

if (!function_exists('staffLoginPage')) {
function staffLoginPage($msg='Unauthorized') {
    header('HTTP/1.1 403 Forbidden');
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo '{"ok":false,"error":"Must login"}';
    exit;
}

function clientLoginPage($msg='Unauthorized') {
    staffLoginPage($msg);
}
}

// Last-resort endpoint inside this plugin. Preferred path is
// ajax.php?__visiting=leave, intercepted in VisitingPlugin::bootstrap().
define('AJAX_REQUEST', 1);

$root = __DIR__;
$found = false;
for ($i = 0; $i < 6; $i++) {
    $root = dirname($root);
    if (is_readable($root . '/main.inc.php')) {
        $found = true;
        break;
    }
}

if (!$found) {
    header('HTTP/1.1 500 Internal Server Error');
    header('Content-Type: application/json; charset=UTF-8');
    echo '{"ok":false,"error":"osTicket bootstrap not found"}';
    exit;
}

require_once $root . '/main.inc.php';

if (!defined('INCLUDE_DIR'))
    staffLoginPage('Server configuration error');

$thisstaff = class_exists('StaffAuthenticationBackend')
    ? StaffAuthenticationBackend::getUser() : null;
$thisclient = class_exists('UserAuthenticationBackend')
    ? UserAuthenticationBackend::getUser() : null;

require_once __DIR__ . '/ajax.visiting.php';
if (class_exists('VisitingPresence'))
    VisitingPresence::releaseSession();
$api = new VisitingAjaxAPI();
$api->leave();
