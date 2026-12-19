<?php

if (!defined('INCLUDE_DIR'))
    die('Access Denied');

require_once INCLUDE_DIR . 'class.plugin.php';

if (class_exists('VisitingConfig'))
    return;

class VisitingConfig extends PluginConfig {

    static function translate($plugin = 'osticket-visiting') {
        if (!method_exists('Plugin', 'translate')) {
            return array(
                function ($x) { return $x; },
                function ($x, $y, $n) { return $n != 1 ? $y : $x; },
            );
        }
        return Plugin::translate($plugin);
    }

    function getOptions() {
        list($__, $_N) = self::translate();

        return array(
            'enabled' => new BooleanField(array(
                'label' => $__('Enable Visiting Presence'),
                'default' => true,
                'configuration' => array(
                    'desc' => $__('Show stacked avatar bubbles for other agents and users who have this ticket or task open.'),
                ),
            )),
            'poll_interval' => new TextboxField(array(
                'label' => $__('Heartbeat Interval (seconds)'),
                'default' => 5,
                'hint' => $__('How often to refresh who is viewing this item. Allowed range: 3–30 seconds.'),
                'configuration' => array(
                    'size' => 5,
                    'length' => 2,
                    'validator' => 'number',
                ),
            )),
            'show_self' => new BooleanField(array(
                'label' => $__('Show Your Own Bubble'),
                'default' => true,
                'configuration' => array(
                    'desc' => $__('Include your own avatar in the stack so you can confirm presence even when you are the only person on the ticket.'),
                ),
            )),
            'agents_only' => new BooleanField(array(
                'label' => $__('Show Bubbles to Agents Only'),
                'default' => true,
                'configuration' => array(
                    'desc' => $__('Hide the bubble stack from end users. Agents still see who is on the ticket, including users who have it open.'),
                ),
            )),
        );
    }

    function pre_save(&$config, &$errors) {
        list($__, $_N) = self::translate();

        $interval = isset($config['poll_interval']) ? (int) $config['poll_interval'] : 5;
        if ($interval < 3 || $interval > 30) {
            $errors['err'] = $__('Heartbeat interval must be between 3 and 30 seconds.');
            return false;
        }
        $config['poll_interval'] = $interval;

        return true;
    }
}
