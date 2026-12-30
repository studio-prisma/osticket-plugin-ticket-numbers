<?php

/**
 * Gives existing tickets and tasks numbers in the current format. Old numbers
 * keep working (needs core-patch/). Oldest first, counted in the year (or
 * month) each one was created in.
 *
 *   php renumber.php            dry run: shows the result, changes nothing
 *   php renumber.php --apply    writes, all or nothing
 *
 * Run it in the osTicket root, right after setting up the codes: tickets
 * created before the run already use up numbers.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$args = array_slice($argv, 1);
if ($args && $args !== array('--apply')) {
    fwrite(STDERR, "usage: php renumber.php [--apply]\n");
    exit(2);
}
$apply = (bool) $args;
$root = dirname(__DIR__, 4);
if (!is_file($root . '/main.inc.php')) {
    $root = getcwd();
}
chdir($root);
$_SERVER += array('SCRIPT_NAME' => '/renumber.php', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost');
require 'main.inc.php';
require_once INCLUDE_DIR . 'class.ticket.php';
require_once INCLUDE_DIR . 'class.task.php';

function stop(string $why): void
{
    fwrite(STDERR, "$why Nothing was changed.\n");
    exit(1);
}

if (!class_exists('TicketNumbersRunner')) {
    stop('The plugin is not enabled.');
}
$probe = file_get_contents(INCLUDE_DIR . 'class.ticket.php') . file_get_contents(INCLUDE_DIR . 'class.task.php');
if (strpos($probe, 'ticket.number.missing') === false || strpos($probe, 'task.number.missing') === false) {
    stop('The core patch is missing: old numbers would stop working.');
}
foreach (array(TICKET_TABLE, TASK_TABLE, CONFIG_TABLE) as $table) {
    $row = db_fetch_row(db_query('SELECT engine FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='
        . db_input(trim($table, '`'))));
    if (strcasecmp((string) ($row[0] ?? ''), 'InnoDB') !== 0) {
        stop("$table is not InnoDB, so there is no way back halfway through.");
    }
}

$done = array('Tickets' => array(), 'Tasks' => array());
$kept = $done;
db_query('START TRANSACTION');
try {
    foreach (array('Tickets' => array('Ticket', TICKET_TABLE, 'ticket_id'), 'Tasks' => array('Task', TASK_TABLE, 'id')) as $name => $model) {
        list($class, $table, $column) = $model;
        $ids = array();
        $res = db_query("SELECT $column FROM $table ORDER BY created, $column");
        while ($res && ($row = db_fetch_row($res))) {
            $ids[] = (int) $row[0];
        }
        foreach ($ids as $id) {
            $object = $class::lookup($id);
            $old = $object->getNumber();
            $new = TicketNumbersRunner::renumber($object);
            if ($new !== null) {
                $done[$name][] = str_pad($old, 20) . ' -> ' . $new;
            } else {
                $dept = $object->getDept();
                $kept[$name][] = str_pad($old, 20) . ' ' . ($dept ? $dept->getName() : '');
            }
        }
    }
} catch (Throwable $e) {
    db_query('ROLLBACK');
    stop('Stopped: ' . $e->getMessage() . '.');
}
if (!db_query($apply ? 'COMMIT' : 'ROLLBACK')) {
    stop('The database refused to commit.');
}
foreach ($done as $name => $lines) {
    echo "\n$name: ", count($lines), $apply ? ' renumbered' : ' would be renumbered', "\n  ", implode("\n  ", $lines), "\n";
    if ($kept[$name]) {
        echo "$name: ", count($kept[$name]), " stay (right format already, no format, or no code)\n  ", implode("\n  ", $kept[$name]), "\n";
    }
}
echo $apply ? "\nDone.\n" : "\nDry run, nothing was changed. To write: --apply\n";
