<?php

if (!defined('INCLUDE_DIR'))
    die('403');

if (class_exists('VisitingAjaxAPI'))
    return;

require_once INCLUDE_DIR . 'class.ajax.php';
require_once __DIR__ . '/class.VisitingPresence.php';
require_once __DIR__ . '/class.VisitingPlugin.php';

class VisitingAjaxAPI extends AjaxController {

    function heartbeat() {
        $actor = $this->requireActor();
        if (!$actor)
            return;

        $cfg = is_array(VisitingPlugin::$cached_config) ? VisitingPlugin::$cached_config : array();
        if (isset($cfg['enabled']) && empty($cfg['enabled']))
            return $this->fail(503, 'Disabled');
        $interval = isset($cfg['interval']) ? (int) $cfg['interval'] : 5;
        $showSelf = !empty($cfg['show_self']);
        $agentsOnly = !isset($cfg['agents_only']) || !empty($cfg['agents_only']);

        $result = VisitingPresence::heartbeat(
            $this->requestValue('page_key'),
            $this->requestValue('tab_id'),
            $interval,
            $showSelf,
            $this->requestValue('fence')
        );

        if (empty($result['ok'])) {
            $err = isset($result['error']) ? $result['error'] : 'error';
            if ($err === 'forbidden')
                return $this->fail(403, 'Forbidden');
            return $this->fail(400, 'Invalid request');
        }

        if (!empty($result['stale']))
            return $this->jsonOk($result);

        if ($agentsOnly && isset($actor['type']) && $actor['type'] !== 'staff') {
            $result['display'] = false;
            $result['viewers'] = array();
        }

        $this->jsonOk($result);
    }

    function leave() {
        if (function_exists('ignore_user_abort'))
            @ignore_user_abort(true);
        VisitingPresence::releaseSession();

        $result = VisitingPresence::leave(
            $this->requestValue('page_key'),
            $this->requestValue('tab_id'),
            $this->requestValue('fence')
        );
        if (empty($result['ok']))
            return $this->fail(400, 'Invalid request');

        $this->jsonOk($result);
    }

    private function requireActor() {
        $actor = VisitingPresence::resolveActor();
        if ($actor)
            return $actor;

        return $this->fail(401, sprintf('%s (%s)',
            __('Access Denied'), $_SERVER['REMOTE_ADDR'] ?? ''));
    }

    private function requestValue($name) {
        if (isset($_GET[$name]))
            return $_GET[$name];
        if (isset($_POST[$name]))
            return $_POST[$name];
        return '';
    }

    private function nocache() {
        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('Pragma: no-cache');
            header('Expires: 0');
        }
    }

    private function jsonOk($data) {
        $this->nocache();
        Http::response(200, $this->encode($data), 'application/json');
    }

    private function fail($code, $message) {
        $this->nocache();
        Http::response((int) $code, $this->encode(array(
            'ok' => false,
            'error' => $message,
        )), 'application/json');
    }
}
