<?php

if (!defined('INCLUDE_DIR'))
    die('Access Denied');

if (class_exists('VisitingPresence'))
    return;

class VisitingPresence {

    static function table() {
        return TABLE_PREFIX . 'visiting_presence';
    }

    static function tabTable() {
        return TABLE_PREFIX . 'visiting_tab';
    }

    static function ttlSeconds($interval) {
        $interval = (int) $interval;
        if ($interval < 3)
            $interval = 5;
        $ttl = $interval * 3;
        return $ttl < 90 ? 90 : $ttl;
    }

    static $schemaReady = false;

    static function ensureTable() {
        if (self::$schemaReady)
            return true;
        // Cheap check first: avoid two CREATE TABLE statements per heartbeat.
        if (self::tablesExist()) {
            self::$schemaReady = true;
            return true;
        }
        $table = self::table();
        $sql = 'CREATE TABLE IF NOT EXISTS `' . $table . '` ('
            . '`id` int(10) unsigned NOT NULL AUTO_INCREMENT,'
            . '`page_key` varchar(32) NOT NULL,'
            . '`tab_id` varchar(64) NOT NULL,'
            . '`actor_key` varchar(64) NOT NULL,'
            . '`actor_type` enum(\'staff\',\'user\',\'remote\') NOT NULL,'
            . '`actor_id` int(10) unsigned NOT NULL DEFAULT 0,'
            . '`username` varchar(128) NOT NULL DEFAULT \'\','
            . '`display_name` varchar(128) NOT NULL DEFAULT \'\','
            . '`initial` varchar(8) NOT NULL DEFAULT \'\','
            . '`avatar_url` varchar(255) DEFAULT NULL,'
            . '`last_seen` datetime NOT NULL,'
            . 'PRIMARY KEY (`id`),'
            . 'UNIQUE KEY `page_tab` (`page_key`,`tab_id`),'
            . 'KEY `page_seen` (`page_key`,`last_seen`),'
            . 'KEY `last_seen` (`last_seen`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        db_query($sql);
        $ok = self::ensureTabTable();
        self::$schemaReady = (bool) $ok;
        return self::$schemaReady;
    }

    static function tablesExist() {
        $found = 0;
        foreach (array(self::table(), self::tabTable()) as $name) {
            $res = db_query('SHOW TABLES LIKE ' . db_input($name));
            if ($res && db_fetch_array($res))
                $found++;
        }
        return $found === 2;
    }

    static function ensureTabTable() {
        $sql = 'CREATE TABLE IF NOT EXISTS `' . self::tabTable() . '` ('
            . '`tab_id` varchar(64) NOT NULL,'
            . '`fence` int(10) unsigned NOT NULL DEFAULT 0,'
            . '`updated` datetime NOT NULL,'
            . 'PRIMARY KEY (`tab_id`),'
            . 'KEY `updated` (`updated`)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        return (bool) db_query($sql);
    }

    static function dropTable() {
        self::$schemaReady = false;
        db_query('DROP TABLE IF EXISTS `' . self::tabTable() . '`');
        return (bool) db_query('DROP TABLE IF EXISTS `' . self::table() . '`');
    }

    static function parsePageKey($raw) {
        $raw = trim((string) $raw);
        if (!preg_match('/^(ticket|task):(\d+)$/', $raw, $m))
            return null;
        return array(
            'key' => $m[1] . ':' . (int) $m[2],
            'type' => $m[1],
            'id' => (int) $m[2],
        );
    }

    static function parseTabId($raw) {
        $raw = trim((string) $raw);
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $raw))
            return '';
        return $raw;
    }

    static function parseFence($raw) {
        if (!is_numeric($raw))
            return 0;
        $n = (int) $raw;
        if ($n < 0)
            return 0;
        if ($n > 2000000000)
            return 2000000000;
        return $n;
    }

    static function tabFence($tabId) {
        $res = db_query('SELECT `fence` FROM `' . self::tabTable() . '` WHERE `tab_id`='
            . db_input($tabId));
        if (!$res)
            return 0;
        $row = db_fetch_array($res);
        return $row ? (int) $row['fence'] : 0;
    }

    static function setTabFence($tabId, $fence) {
        $fence = (int) $fence;
        if ($fence < 0)
            $fence = 0;
        db_query('INSERT INTO `' . self::tabTable() . '` SET '
            . '`tab_id`=' . db_input($tabId) . ','
            . '`fence`=' . $fence . ','
            . '`updated`=NOW()'
            . ' ON DUPLICATE KEY UPDATE '
            . '`fence`=GREATEST(`fence`,' . $fence . '),'
            . '`updated`=NOW()');
    }

    static function currentStaff() {
        global $thisstaff;

        $staff = $thisstaff;
        if (!$staff && class_exists('StaffAuthenticationBackend'))
            $staff = StaffAuthenticationBackend::getUser();
        if (!$staff || !method_exists($staff, 'getId') || !$staff->getId())
            return null;
        if (method_exists($staff, 'isValid') && !$staff->isValid())
            return null;
        return $staff;
    }

    static function currentClient() {
        global $thisclient;

        $client = $thisclient;
        if (!$client && class_exists('UserAuthenticationBackend'))
            $client = UserAuthenticationBackend::getUser();
        if (!$client || !method_exists($client, 'getId') || !$client->getId())
            return null;
        if (method_exists($client, 'isValid') && !$client->isValid())
            return null;
        return $client;
    }

    static function remoteUsername() {
        $raw = '';
        if (!empty($_SERVER['REMOTE_USER']))
            $raw = $_SERVER['REMOTE_USER'];
        elseif (!empty($_SERVER['REDIRECT_REMOTE_USER']))
            $raw = $_SERVER['REDIRECT_REMOTE_USER'];
        if ($raw === '')
            return '';
        if (strpos($raw, '@') !== false)
            list($raw) = explode('@', $raw, 2);
        elseif (strpos($raw, '\\') !== false) {
            $parts = explode('\\', $raw, 2);
            $raw = isset($parts[1]) ? $parts[1] : $parts[0];
        }
        return trim(strtolower($raw));
    }

    static function firstNameFrom($person) {
        if ($person && method_exists($person, 'getFirstName')) {
            $n = trim((string) $person->getFirstName());
            if ($n !== '')
                return $n;
        }
        if ($person && method_exists($person, 'getName')) {
            $name = $person->getName();
            if (is_object($name) && method_exists($name, 'getFirst')) {
                $n = trim((string) $name->getFirst());
                if ($n !== '')
                    return $n;
            }
            $n = trim((string) $name);
            if ($n !== '') {
                $parts = preg_split('/\s+/', $n);
                return $parts[0];
            }
        }
        return '';
    }

    static function displayNameFrom($person, $fallback) {
        if ($person && method_exists($person, 'getName')) {
            $name = $person->getName();
            if (is_object($name) && method_exists($name, 'getFull')) {
                $n = trim((string) $name->getFull());
                if ($n !== '')
                    return $n;
            }
            $n = trim((string) $name);
            if ($n !== '')
                return $n;
        }
        return $fallback;
    }

    static function usernameFrom($person, $fallback) {
        if ($person && method_exists($person, 'getUserName')) {
            $n = trim((string) $person->getUserName());
            if ($n !== '')
                return $n;
        }
        return $fallback;
    }

    static function initialFrom($first, $fallback) {
        $s = $first !== '' ? $first : $fallback;
        if ($s === '')
            return '?';
        if (function_exists('mb_substr') && function_exists('mb_strtoupper'))
            return mb_strtoupper(mb_substr($s, 0, 1, 'UTF-8'), 'UTF-8');
        return strtoupper(substr($s, 0, 1));
    }

    static function avatarUrl($person) {
        if (!$person || !method_exists($person, 'getAvatar'))
            return '';
        try {
            $avatar = $person->getAvatar(48);
            if (!$avatar || !method_exists($avatar, 'getUrl'))
                return '';
            $url = $avatar->getUrl(48);
            if (!is_string($url) || $url === '')
                return '';
            $trim = trim($url);
            if (stripos($trim, 'javascript:') !== false || stripos($trim, 'data:') !== false)
                return '';
            if (strlen($trim) > 255)
                $trim = substr($trim, 0, 255);
            return $trim;
        } catch (Throwable $t) {
            return '';
        }
    }

    static function resolveActor() {
        $remote = self::remoteUsername();
        $staff = self::currentStaff();
        if ($staff) {
            $username = self::usernameFrom($staff, $remote);
            $first = self::firstNameFrom($staff);
            $display = self::displayNameFrom($staff, $username !== '' ? $username : $remote);
            return array(
                'type' => 'staff',
                'id' => (int) $staff->getId(),
                'key' => 'staff:' . (int) $staff->getId(),
                'username' => $username,
                'display_name' => $display,
                'initial' => self::initialFrom($first, $display),
                'avatar_url' => self::avatarUrl($staff),
                'object' => $staff,
            );
        }

        $client = self::currentClient();
        if ($client) {
            $username = self::usernameFrom($client, $remote);
            $first = self::firstNameFrom($client);
            $display = self::displayNameFrom($client, $username !== '' ? $username : $remote);
            return array(
                'type' => 'user',
                'id' => (int) $client->getId(),
                'key' => 'user:' . (int) $client->getId(),
                'username' => $username,
                'display_name' => $display,
                'initial' => self::initialFrom($first, $display),
                'avatar_url' => self::avatarUrl($client),
                'object' => $client,
            );
        }

        return null;
    }

    static function canAccess($page, $actor) {
        if (!$page || !$actor)
            return false;

        if ($page['type'] === 'ticket') {
            if (!class_exists('Ticket'))
                return false;
            $ticket = Ticket::lookup($page['id']);
            if (!$ticket)
                return false;
            if ($actor['type'] === 'staff' && !empty($actor['object']))
                return (bool) $ticket->checkStaffPerm($actor['object']);
            if ($actor['type'] === 'user' && !empty($actor['object']))
                return (bool) $ticket->checkUserAccess($actor['object']);
            return false;
        }

        if ($page['type'] === 'task') {
            if ($actor['type'] !== 'staff' || empty($actor['object']))
                return false;
            if (!class_exists('Task'))
                return false;
            $task = Task::lookup($page['id']);
            return $task && $task->checkStaffPerm($actor['object']);
        }

        return false;
    }

    static function releaseSession() {
        if (function_exists('session_write_close') && session_status() === PHP_SESSION_ACTIVE)
            @session_write_close();
    }

    static function expire($ttl) {
        $ttl = (int) $ttl;
        if ($ttl < 15)
            $ttl = 90;
        db_query('DELETE FROM `' . self::table() . '` WHERE `last_seen` < DATE_SUB(NOW(), INTERVAL '
            . $ttl . ' SECOND)');
        $tabTtl = $ttl < 300 ? 300 : $ttl;
        db_query('DELETE FROM `' . self::tabTable() . '` WHERE `updated` < DATE_SUB(NOW(), INTERVAL '
            . (int) $tabTtl . ' SECOND)');
    }

    static function viewerFromActor($actor) {
        return array(
            'key' => $actor['key'],
            'type' => $actor['type'],
            'name' => $actor['display_name'],
            'initial' => $actor['initial'],
            'avatar' => $actor['avatar_url'],
            'self' => true,
        );
    }

    static function heartbeat($pageKey, $tabId, $interval, $showSelf=false, $fence=0) {
        self::ensureTable();
        $page = self::parsePageKey($pageKey);
        $tabId = self::parseTabId($tabId);
        $fence = self::parseFence($fence);
        $actor = self::resolveActor();
        if (!$page || $tabId === '' || !$actor)
            return array('ok' => false, 'error' => 'invalid');
        if (!self::canAccess($page, $actor))
            return array('ok' => false, 'error' => 'forbidden');

        self::releaseSession();

        if ($fence < self::tabFence($tabId)) {
            return array(
                'ok' => true,
                'stale' => true,
                'display' => false,
                'self' => self::viewerFromActor($actor),
                'viewers' => array(),
            );
        }
        self::setTabFence($tabId, $fence);

        $ttl = self::ttlSeconds($interval);
        self::expire($ttl);

        $table = self::table();
        db_query('DELETE FROM `' . $table . '` WHERE `tab_id`=' . db_input($tabId)
            . ' AND `actor_key`=' . db_input($actor['key'])
            . ' AND `page_key`!=' . db_input($page['key']));

        $sql = 'INSERT INTO `' . $table . '` SET '
            . '`page_key`=' . db_input($page['key']) . ','
            . '`tab_id`=' . db_input($tabId) . ','
            . '`actor_key`=' . db_input($actor['key']) . ','
            . '`actor_type`=' . db_input($actor['type']) . ','
            . '`actor_id`=' . db_input($actor['id']) . ','
            . '`username`=' . db_input($actor['username']) . ','
            . '`display_name`=' . db_input($actor['display_name']) . ','
            . '`initial`=' . db_input($actor['initial']) . ','
            . '`avatar_url`=' . db_input($actor['avatar_url']) . ','
            . '`last_seen`=NOW()'
            . ' ON DUPLICATE KEY UPDATE '
            . '`actor_key`=' . db_input($actor['key']) . ','
            . '`actor_type`=' . db_input($actor['type']) . ','
            . '`actor_id`=' . db_input($actor['id']) . ','
            . '`username`=' . db_input($actor['username']) . ','
            . '`display_name`=' . db_input($actor['display_name']) . ','
            . '`initial`=' . db_input($actor['initial']) . ','
            . '`avatar_url`=' . db_input($actor['avatar_url']) . ','
            . '`last_seen`=NOW()';
        db_query($sql);

        if (function_exists('connection_aborted') && connection_aborted()) {
            db_query('DELETE FROM `' . $table . '` WHERE `tab_id`=' . db_input($tabId)
                . ' AND `page_key`=' . db_input($page['key']));
            return array(
                'ok' => true,
                'display' => false,
                'self' => self::viewerFromActor($actor),
                'viewers' => array(),
            );
        }

        $viewers = self::listOthers($page['key'], $actor['key'], $ttl);
        if ($showSelf)
            array_unshift($viewers, self::viewerFromActor($actor));

        return array(
            'ok' => true,
            'display' => true,
            'self' => self::viewerFromActor($actor),
            'viewers' => $viewers,
        );
    }

    static function leave($pageKey, $tabId, $fence=0) {
        if (function_exists('ignore_user_abort'))
            @ignore_user_abort(true);
        self::releaseSession();
        self::ensureTable();
        $tabId = self::parseTabId($tabId);
        if ($tabId === '')
            return array('ok' => false, 'error' => 'invalid');

        $fence = self::parseFence($fence);
        if ($fence < 1)
            $fence = self::tabFence($tabId) + 1;
        self::setTabFence($tabId, $fence);

        // Delete by the unguessable per-tab id so unload beacons still work
        // when the session cookie or Windows-auth handshake does not.
        $table = self::table();
        $sql = 'DELETE FROM `' . $table . '` WHERE `tab_id`=' . db_input($tabId);
        $page = self::parsePageKey($pageKey);
        if ($page)
            $sql .= ' AND `page_key`=' . db_input($page['key']);
        db_query($sql);

        return array('ok' => true);
    }

    static function listOthers($pageKey, $selfKey, $ttl) {
        $out = array();
        $seen = array();
        $res = db_query('SELECT `actor_key`,`actor_type`,`username`,`display_name`,`initial`,`avatar_url`'
            . ' FROM `' . self::table() . '`'
            . ' WHERE `page_key`=' . db_input($pageKey)
            . ' AND `actor_key`!=' . db_input($selfKey)
            . ' AND `last_seen` >= DATE_SUB(NOW(), INTERVAL ' . (int) $ttl . ' SECOND)'
            . ' ORDER BY `last_seen` DESC LIMIT 40');
        if (!$res)
            return $out;

        while ($row = db_fetch_array($res)) {
            $key = $row['actor_key'];
            if (isset($seen[$key]))
                continue;
            $seen[$key] = true;
            $out[] = array(
                'key' => $key,
                'type' => $row['actor_type'],
                'name' => $row['display_name'],
                'initial' => $row['initial'],
                'avatar' => $row['avatar_url'],
            );
            if (count($out) >= 30)
                break;
        }
        return $out;
    }
}
