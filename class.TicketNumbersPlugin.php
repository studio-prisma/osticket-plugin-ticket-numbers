<?php

declare(strict_types=1);

/**
 * Ticket Numbers for osTicket 1.18.x
 *
 * Bootstrap only reads settings and connects signals; the work happens in
 * TicketNumbersRunner. Kill switch without the admin panel: a file named
 * DISABLED in the plugin folder.
 */

require_once INCLUDE_DIR . 'class.plugin.php';
require_once INCLUDE_DIR . 'class.signal.php';

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/src/TicketNumbersFormat.php';
require_once __DIR__ . '/src/TicketNumbersStore.php';
require_once __DIR__ . '/src/TicketNumbersRunner.php';

class TicketNumbersPlugin extends Plugin
{
    public const VERSION = '0.1.0';

    var $config_class = 'TicketNumbersConfig';

    /** @var bool */
    private static $connected = false;

    /** One set of counters and codes. */
    function isMultiInstance()
    {
        return false;
    }

    public function bootstrap(): void
    {
        if (self::$connected || is_file(__DIR__ . '/DISABLED')) {
            return;
        }
        $config = $this->getConfig();
        if (!$config) {
            return;
        }
        $rules = array();
        $codes = array();
        foreach (array_keys(TicketNumbersConfig::DEFAULTS) as $kind) {
            $template = TicketNumbersFormat::clean($config->get($kind . '_format', TicketNumbersConfig::DEFAULTS[$kind]));
            $restart = $kind === 'ticket_task' ? 'never' : TicketNumbersFormat::choice($config->get($kind . '_restart'), TicketNumbersConfig::RESTART);
            $errors = array();
            $format = $template === '' ? null
                : TicketNumbersFormat::compile($template, TicketNumbersConfig::variables($kind), $restart, $errors);
            if (!$format) {
                continue; // empty, or changed by hand in the database: osTicket's own numbers
            }
            $rules[$kind] = array('format' => $format, 'restart' => $restart);
            foreach (array_diff($format->codes(), array_keys($codes)) as $variable) {
                $codes[$variable] = array();
                foreach (array_keys(TicketNumbersStore::options($variable)) as $key) {
                    $code = TicketNumbersFormat::clean($config->get(TicketNumbersConfig::codeKey($variable, $key)));
                    if (TicketNumbersFormat::isCode($code)) {
                        $codes[$variable][$key] = $code;
                    }
                }
            }
        }
        TicketNumbersRunner::configure($rules, $codes, (bool) $config->get('note', true));

        self::$connected = true;
        foreach (array('Ticket', 'Task') as $class) {
            Signal::connect('model.created', array('TicketNumbersRunner', 'onCreated'), $class);
            Signal::connect('model.updated', array('TicketNumbersRunner', 'onUpdated'), $class);
            Signal::connect('model.deleted', array('TicketNumbersRunner', 'onDeleted'), $class);
        }
        Signal::connect('ticket.created', array('TicketNumbersRunner', 'onTicketDone'));
        // Sent by the core patch in core-patch/. Without it, old numbers are not resolved.
        Signal::connect('ticket.number.missing', array('TicketNumbersRunner', 'onMissingTicket'));
        Signal::connect('task.number.missing', array('TicketNumbersRunner', 'onMissingTask'));
    }
}
