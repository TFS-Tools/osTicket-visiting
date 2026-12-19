<?php

if (!defined('INCLUDE_DIR'))
    die('Access Denied');

require_once INCLUDE_DIR . 'class.plugin.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/class.VisitingPresence.php';

if (class_exists('VisitingPlugin'))
    return;

class VisitingPlugin extends Plugin {
    var $config_class = 'VisitingConfig';

    static $cached_config = null;
    static $injected = false;
    static $ob_started = false;
    static $header_cb = false;

    function isMultiInstance() {
        return false;
    }

    function bootstrap() {
        $config = $this->getConfig();
        if (!$config)
            return;

        $interval = self::clampInterval($config->get('poll_interval'));
        $enabled = $config->get('enabled');
        $showSelf = $config->get('show_self');
        $agentsOnly = $config->get('agents_only');
        self::$cached_config = array(
            'enabled' => ($enabled === null)
                ? true : self::isTruthy($enabled),
            'interval' => $interval,
            'ttl' => VisitingPresence::ttlSeconds($interval),
            'show_self' => ($showSelf === null)
                ? true : self::isTruthy($showSelf),
            'agents_only' => ($agentsOnly === null)
                ? true : self::isTruthy($agentsOnly),
        );

        // Answer our own ajax.php?__visiting= and /visiting/ URLs here so
        // we do not depend on core PATH_INFO, ajax.php edits, or the
        // site-specific get_path_info() patch that upgrades overwrite.
        self::dispatchIfVisitingRequest();

        if (!self::$cached_config['enabled'])
            return;

        Signal::connect('ajax.scp', array($this, 'onAjaxScp'));
        Signal::connect('ajax.client', array($this, 'onAjaxClient'));
        self::scheduleInject();
    }

    function enable() {
        VisitingPresence::ensureTable();
        parent::enable();
        return true;
    }

    function pre_uninstall(&$errors) {
        VisitingPresence::dropTable();
        return true;
    }

    function onAjaxScp($dispatcher) {
        require_once __DIR__ . '/ajax.visiting.php';
        $dispatcher->append(
            url('^/visiting/', patterns('VisitingAjaxAPI',
                url_get('^heartbeat$', 'heartbeat'),
                url('^leave$', 'leave')
            ))
        );
    }

    function onAjaxClient($dispatcher) {
        require_once __DIR__ . '/ajax.visiting.php';
        $dispatcher->append(
            url('^/visiting/', patterns('VisitingAjaxAPI',
                url_get('^heartbeat$', 'heartbeat'),
                url('^leave$', 'leave')
            ))
        );
    }

    /**
     * Plugin bootstrap runs inside osTicket::start(), before main.inc.php
     * assigns the global $ost. Public APIs plus an output buffer keep this
     * self-contained across upgrades.
     */
    static function scheduleInject() {
        self::tryInject();

        if (!self::$header_cb && function_exists('header_register_callback')) {
            self::$header_cb = true;
            @header_register_callback(function () {
                VisitingPlugin::tryInject();
            });
        }

        if (!self::$ob_started && !defined('AJAX_REQUEST') && !osTicket::is_cli()) {
            self::$ob_started = true;
            ob_start(array('VisitingPlugin', 'filterOutput'));
        }
    }

    static function tryInject() {
        global $ost;
        if ($ost instanceof osTicket)
            self::injectNow($ost);
    }

    static function injectNow($ost) {
        if (self::$injected || !$ost || !method_exists($ost, 'addExtraHeader'))
            return;

        if (self::shouldSkipPage())
            return;

        foreach (self::headerTags() as $header) {
            $ost->addExtraHeader($header[0], $header[1]);
        }
        self::$injected = true;
    }

    static function filterOutput($html) {
        if (!is_string($html) || $html === '')
            return $html;
        if (self::looksBinary($html) || !self::looksLikeHtml($html))
            return $html;
        if (strpos($html, 'name="osticket-visiting"') !== false)
            return $html;
        if (self::shouldSkipPage())
            return $html;
        if (defined('AJAX_REQUEST') && stripos($html, '</head>') === false)
            return $html;

        self::tryInject();

        if (strpos($html, 'name="osticket-visiting"') !== false)
            return $html;

        $chunk = self::assetHtml();
        if (stripos($html, '</head>') !== false)
            return preg_replace('/<\\/head>/i', $chunk . '</head>', $html, 1);

        if (!empty($_SERVER['HTTP_X_PJAX']) && strlen($html) > 50) {
            return $chunk
                . '<script type="text/javascript">if(window.OsticketVisiting&&OsticketVisiting.init)OsticketVisiting.init()</script>'
                . $html;
        }

        return $html;
    }

    static function serverHaystack() {
        return str_replace('\\', '/', implode(' ', array(
            $_SERVER['SCRIPT_NAME'] ?? '',
            $_SERVER['SCRIPT_FILENAME'] ?? '',
            $_SERVER['REQUEST_URI'] ?? '',
            $_SERVER['PHP_SELF'] ?? '',
        )));
    }

    static function isStaffPanel() {
        if (defined('OSTSTAFFINC'))
            return true;
        return stripos(self::serverHaystack(), '/scp/') !== false;
    }

    static function currentScript() {
        $hay = self::serverHaystack();
        if (preg_match('/(?:^|[\\/\\s])tickets\\.php(?:$|[\\/?#\\s])/i', $hay))
            return 'tickets.php';
        if (preg_match('/(?:^|[\\/\\s])tasks\\.php(?:$|[\\/?#\\s])/i', $hay))
            return 'tasks.php';
        return basename(str_replace('\\', '/',
            $_SERVER['SCRIPT_NAME'] ?? $_SERVER['SCRIPT_FILENAME'] ?? ''));
    }

    static function detectPageKey() {
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        if ($id <= 0 && !empty($_SERVER['QUERY_STRING'])
                && preg_match('/(?:^|&)id=(\d+)/', $_SERVER['QUERY_STRING'], $m))
            $id = (int) $m[1];
        if ($id <= 0 && !empty($_SERVER['REQUEST_URI'])
                && preg_match('/[?&]id=(\d+)/', $_SERVER['REQUEST_URI'], $m))
            $id = (int) $m[1];
        if ($id <= 0)
            return '';
        if (in_array(self::requestAction(), array('print', 'zip', 'export', 'pdf', 'download'), true))
            return '';
        $script = self::currentScript();
        if ($script === 'tickets.php')
            return 'ticket:' . $id;
        if ($script === 'tasks.php')
            return 'task:' . $id;
        return '';
    }

    static function requestAction() {
        $action = '';
        if (isset($_GET['a']))
            $action = (string) $_GET['a'];
        elseif (isset($_REQUEST['a']))
            $action = (string) $_REQUEST['a'];
        elseif (!empty($_SERVER['QUERY_STRING'])
                && preg_match('/(?:^|&)a=([^&]+)/', $_SERVER['QUERY_STRING'], $m))
            $action = rawurldecode($m[1]);
        return strtolower(trim($action));
    }

    static function looksBinary($raw) {
        if (!is_string($raw) || $raw === '')
            return false;
        if (strncmp($raw, '%PDF', 4) === 0 || strncmp($raw, 'PK', 2) === 0)
            return true;
        if (isset($raw[0]) && ($raw[0] === "\x1f" || $raw[0] === "\x00"))
            return true;
        $b0 = ord($raw[0]);
        if ($b0 === 0xFF || $b0 === 0x89)
            return true;
        if (strncmp($raw, 'GIF', 3) === 0 || strncmp($raw, 'RIFF', 4) === 0)
            return true;
        return false;
    }

    static function looksLikeHtml($raw) {
        $head = substr($raw, 0, 4096);
        if (stripos($head, '<html') !== false || stripos($head, '<!DOCTYPE') !== false
                || stripos($head, '</head>') !== false || stripos($head, '<body') !== false)
            return true;
        if (!empty($_SERVER['HTTP_X_PJAX']) && preg_match('/<[a-zA-Z]/', $head))
            return true;
        return false;
    }

    static function shouldSkipPage() {
        $script = basename(str_replace('\\', '/',
            $_SERVER['SCRIPT_NAME'] ?? $_SERVER['SCRIPT_FILENAME'] ?? ''));
        if (in_array($script, array(
            'login.php', 'logout.php', 'ajax.php', 'autocron.php',
            'pwreset.php', 'logo.php', 'heartbeat.php', 'leave.php',
            'file.php', 'export.php', 'captcha.php', 'image.php',
            'upgrade.php',
        ), true))
            return true;

        $hay = self::serverHaystack();
        if (preg_match('/(^|\\/)(login|logout|ajax|autocron|pwreset|logo|heartbeat|leave|file|export|captcha|image|upgrade)\\.php/i', $hay))
            return true;

        if (in_array(self::requestAction(), array(
            'print', 'zip', 'export', 'pdf', 'download',
        ), true))
            return true;

        return false;
    }

    static function headerTags() {
        $inline = self::inlineJs();
        $tags = array(
            array('<meta name="osticket-visiting" content="1" />', false),
        );
        $css = @file_get_contents(__DIR__ . '/assets/visiting.css');
        if ($css)
            $tags[] = array('<style type="text/css">' . $css . '</style>', false);
        $tags[] = array(
            '<script type="text/javascript">' . $inline . '</script>',
            'if(window.OsticketVisiting&&OsticketVisiting.init)OsticketVisiting.init()'
        );
        return $tags;
    }

    static function assetHtml() {
        $html = '';
        foreach (self::headerTags() as $header)
            $html .= $header[0];
        return $html;
    }

    static function inlineJs() {
        $cfg = self::$cached_config ?: array();
        $interval = (int) ($cfg['interval'] ?? 5);
        $ttl = (int) ($cfg['ttl'] ?? VisitingPresence::ttlSeconds($interval));
        $flags = 0;
        if (defined('JSON_HEX_TAG'))
            $flags |= JSON_HEX_TAG;
        if (defined('JSON_HEX_AMP'))
            $flags |= JSON_HEX_AMP;
        if (defined('JSON_HEX_APOS'))
            $flags |= JSON_HEX_APOS;
        if (defined('JSON_HEX_QUOT'))
            $flags |= JSON_HEX_QUOT;
        if (defined('JSON_UNESCAPED_SLASHES'))
            $flags |= JSON_UNESCAPED_SLASHES;
        $boot = 'window.OsticketVisiting=window.OsticketVisiting||{};'
            . 'OsticketVisiting.config=' . json_encode(array(
                'interval' => $interval,
                'ttlSeconds' => $ttl,
                'pageKey' => self::detectPageKey(),
                'showSelf' => !empty($cfg['show_self']),
                'agentsOnly' => !empty($cfg['agents_only']),
                'isStaff' => (bool) VisitingPresence::currentStaff()
                    || self::isStaffPanel(),
                'csrfToken' => self::csrfToken(),
                'heartbeatUrls' => self::endpointUrls('heartbeat'),
                'leaveUrls' => self::endpointUrls('leave'),
                'heartbeatUrl' => self::queryEndpointUrl('heartbeat'),
                'leaveUrl' => self::queryEndpointUrl('leave'),
                'heartbeatFallbackUrl' => self::fallbackUrl('heartbeat.php'),
                'leaveFallbackUrl' => self::fallbackUrl('leave.php'),
            ), $flags) . ';';
        $js = @file_get_contents(__DIR__ . '/assets/visiting.js') ?: '';
        return $boot . "\n" . $js;
    }

    static function webRoot() {
        return defined('ROOT_PATH') ? rtrim(ROOT_PATH, '/') : '';
    }

    static function ajaxScriptUrl() {
        $root = self::webRoot();
        if (self::isStaffPanel())
            return $root . '/scp/ajax.php';
        return $root . '/ajax.php';
    }

    /**
     * Query-string URL. Survives IIS/nginx setups where PATH_INFO is empty
     * and survives osTicket upgrades that restore stock get_path_info().
     */
    static function queryEndpointUrl($name) {
        return self::ajaxScriptUrl() . '?__visiting=' . rawurlencode($name);
    }

    static function pathEndpointUrl($name) {
        return self::ajaxScriptUrl() . '/visiting/' . $name;
    }

    static function endpointUrl($name) {
        return self::queryEndpointUrl($name);
    }

    static function endpointUrls($name) {
        $file = ($name === 'leave') ? 'leave.php' : 'heartbeat.php';
        return array_values(array_unique(array(
            self::queryEndpointUrl($name),
            self::pathEndpointUrl($name),
            self::fallbackUrl($file),
        )));
    }

    /**
     * Public URL of a file inside this plugin directory. Uses ROOT_DIR so a
     * renamed plugin folder still works after an upgrade; never writes into
     * core scp/ or include/staff/.
     */
    static function fallbackUrl($file) {
        $root = self::webRoot();
        $plug = str_replace('\\', '/', __DIR__);
        $file = ltrim(str_replace('\\', '/', $file), '/');

        if (defined('ROOT_DIR')) {
            $ost = rtrim(str_replace('\\', '/', ROOT_DIR), '/');
            if ($ost !== '' && stripos($plug, $ost) === 0)
                return $root . substr($plug, strlen($ost)) . '/' . $file;
        }

        if (defined('INCLUDE_DIR')) {
            $inc = rtrim(str_replace('\\', '/', INCLUDE_DIR), '/');
            if ($inc !== '' && stripos($plug, $inc) === 0)
                return $root . '/include' . substr($plug, strlen($inc)) . '/' . $file;
        }

        return $root . '/include/plugins/osticket-visiting/' . $file;
    }

    /**
     * Service heartbeat/leave from this plugin before osTicket's ajax
     * dispatcher (and staff CSRF) run. Leave can then be a sendBeacon POST
     * to ajax.php without a core CSRF exemption.
     */
    static function dispatchIfVisitingRequest() {
        $action = self::visitingAction();
        if ($action === '')
            return;

        require_once __DIR__ . '/ajax.visiting.php';
        if (class_exists('VisitingPresence'))
            VisitingPresence::releaseSession();

        $api = new VisitingAjaxAPI();
        if ($action === 'leave') {
            if (function_exists('ignore_user_abort'))
                @ignore_user_abort(true);
            $api->leave();
        } else {
            $api->heartbeat();
        }
        exit;
    }

    static function visitingAction() {
        $q = isset($_GET['__visiting']) ? strtolower(trim((string) $_GET['__visiting'])) : '';
        $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? '');
        $base = strtolower(basename($script));
        $hay = str_replace('\\', '/', implode("\n", array(
            $script,
            $_SERVER['PATH_INFO'] ?? '',
            $_SERVER['ORIG_PATH_INFO'] ?? '',
            $_SERVER['REQUEST_URI'] ?? '',
            $_SERVER['QUERY_STRING'] ?? '',
        )));

        $onStandalone = ($base === 'heartbeat.php' || $base === 'leave.php');
        $onAjax = defined('AJAX_REQUEST')
            || $base === 'ajax.php'
            || (bool) preg_match('#(?:^|/)ajax\\.php(?:/|$)#i', $script);

        if (!$onStandalone && !$onAjax)
            return '';

        if ($q === 'heartbeat' || $q === 'leave')
            return $q;

        if (preg_match('#ajax\\.php/visiting/(heartbeat|leave)(?:[/\\n?#&]|$)#i', $hay, $m))
            return strtolower($m[1]);

        if (preg_match('#(?:^|[&\\n?])__visiting=(heartbeat|leave)(?:&|\\n|$)#i', $hay, $m))
            return strtolower($m[1]);

        if ($base === 'heartbeat.php')
            return 'heartbeat';
        if ($base === 'leave.php')
            return 'leave';

        return '';
    }

    static function csrfToken() {
        global $ost;
        if ($ost instanceof osTicket && method_exists($ost, 'getCSRFToken'))
            return (string) $ost->getCSRFToken();
        return '';
    }

    static function isTruthy($value) {
        return $value === true || $value === 1 || $value === '1'
            || $value === 'on' || $value === 'true';
    }

    static function clampInterval($value) {
        $n = (int) $value;
        if ($n < 3)
            $n = 5;
        if ($n > 30)
            $n = 30;
        return $n;
    }
}
