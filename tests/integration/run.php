<?php

/**
 * Integration tests, inside an osTicket 1.18 container with the plugin
 * enabled and core-patch/ applied. Changes data: test stacks only.
 *
 *   php run.php prepare    writes the settings (own process: read at bootstrap)
 *   php run.php            runs the checks. IDs (T1 ...) refer to docs/SPEC.md.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
chdir('/var/www/html');
$_SERVER['SCRIPT_NAME'] = '/run.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
require 'main.inc.php';
require_once INCLUDE_DIR . 'class.ticket.php';
require_once INCLUDE_DIR . 'class.task.php';

const NS = 'studio-prisma.ticket-numbers';

function q(string $sql)
{
    $res = db_query($sql);
    if (!$res) {
        fwrite(STDERR, "query failed: $sql: " . db_error() . "\n");
        exit(2);
    }
    return $res;
}
function scalar(string $sql)
{
    $row = db_fetch_row(q($sql));
    return $row ? $row[0] : null;
}
function setConfig(string $ns, string $key, string $value): void
{
    q('INSERT INTO ' . CONFIG_TABLE . ' (namespace, `key`, value, updated) VALUES (' . db_input($ns) . ',' . db_input($key) . ','
        . db_input($value) . ', NOW()) ON DUPLICATE KEY UPDATE value=VALUES(value)');
}
function dept(string $name): int
{
    return (int) scalar('SELECT id FROM ' . DEPT_TABLE . ' WHERE name=' . db_input($name));
}

$support = dept('Support');
$sales = dept('Sales');
$maintenance = dept('Maintenance');

if (($argv[1] ?? '') === 'prepare') {
    $pid = (int) scalar('SELECT id FROM ' . PLUGIN_TABLE . " WHERE install_path='plugins/ticket-numbers'");
    $iid = (int) scalar('SELECT id FROM ' . PLUGIN_INSTANCE_TABLE . " WHERE plugin_id=$pid ORDER BY id LIMIT 1");
    $ns = "plugin.$pid.instance.$iid";
    setConfig($ns, 'ticket_format', '{DEPT}-{YY}-{NNNN}');
    setConfig($ns, 'ticket_restart', 'year');
    setConfig($ns, 'ticket_task_format', '{TICKET}-T{NNN}');
    setConfig($ns, 'task_format', '{DEPT}-T{YY}-{NNNN}');
    setConfig($ns, 'task_restart', 'year');
    setConfig($ns, 'note', '1');
    setConfig($ns, 'code_dept_' . $support, 'SRV');
    setConfig($ns, 'code_dept_' . $sales, 'IDEA');
    setConfig($ns, 'code_dept_' . $maintenance, '');
    // The seed uses reserved domains; waiting for their DNS answer costs 16 s per ticket.
    setConfig('core', 'verify_email_addrs', '0');
    echo "prepared $ns\n";
    exit(0);
}

$failures = 0;
function check(string $name, bool $ok, $detail = ''): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : ': ' . json_encode($detail)) . "\n";
    $failures += $ok ? 0 : 1;
}
function create(int $dept, array $more = array()): Ticket
{
    $errors = array();
    $t = Ticket::create($more + array('email' => 'alice@acme.example', 'name' => 'Test', 'subject' => 'Number test', 'message' => 'x',
        'deptId' => $dept, 'ip' => '127.0.0.1', 'source' => 'API'), $errors, 'api', false, false);
    if (!$t) {
        fwrite(STDERR, 'create failed: ' . json_encode($errors) . "\n");
        exit(2);
    }
    return $t;
}
function task(int $dept, int $ticket = 0): Task
{
    $t = Task::create(array('object_id' => $ticket, 'object_type' => $ticket ? 'T' : 'A', 'internal_formdata' => array('dept_id' => $dept),
        'default_formdata' => array('title' => 'Number test'), 'description' => 'x', 'staffId' => 1, 'poster' => 'Test'));
    if (!$t) {
        fwrite(STDERR, "task not created\n");
        exit(2);
    }
    return $t;
}
function stored($o): string
{
    return (string) ($o instanceof Task
        ? scalar('SELECT number FROM ' . TASK_TABLE . ' WHERE id=' . (int) $o->getId())
        : scalar('SELECT number FROM ' . TICKET_TABLE . ' WHERE ticket_id=' . (int) $o->getId()));
}
/** Change fields the way the agent panel does: fresh object, set, save. */
function change($o, array $fields): void
{
    $class = get_class($o);
    $o = $class::lookup($o->getId());
    foreach ($fields as $k => $v) {
        $o->$k = $v;
    }
    $o->save(true);
}
function notes($o): int
{
    return (int) scalar('SELECT COUNT(*) FROM ' . THREAD_ENTRY_TABLE . " WHERE title LIKE '%number changed' AND type='N' AND thread_id="
        . (int) $o->getThread()->getId());
}
function warnings(): int
{
    return (int) scalar('SELECT COUNT(*) FROM ' . SYSLOG_TABLE . " WHERE title='Ticket Numbers'");
}
/** Other settings for the following checks, as bootstrap() would hand them over. */
function rules(?string $ticket, string $restart = 'year', array $codes = array(), ?string $task = null, ?string $ticketTask = null): void
{
    $rules = $errors = array();
    foreach (array('ticket' => $ticket, 'task' => $task, 'ticket_task' => $ticketTask) as $kind => $template) {
        if ($template !== null) {
            $format = TicketNumbersFormat::compile($template, TicketNumbersConfig::variables($kind),
                $kind === 'ticket_task' ? 'never' : $restart, $errors);
            if (!$format) {
                fwrite(STDERR, json_encode($errors) . "\n");
                exit(2);
            }
            $rules[$kind] = array('format' => $format, 'restart' => $restart);
        }
    }
    TicketNumbersRunner::configure($rules, $codes, true);
}
$id = static function ($t) { return $t ? (int) $t->getId() : null; };
$find = static function (string $n, ?string $email = null) use ($id) { return $id(Ticket::lookupByNumber($n, $email)); };

// Leftovers of a former run: tickets, tasks, counters and old numbers of the test years 2093 to 2099.
q('DELETE FROM ' . TICKET_TABLE . " WHERE number REGEXP '-(20)?9[3-9]([0-9]{2})?-'");
q('DELETE FROM ' . TASK_TABLE . " WHERE number REGEXP '-T?9[3-9]-'");
q('DELETE FROM ' . CONFIG_TABLE . ' WHERE namespace=' . db_input(NS)
    . " AND (`key` REGEXP '^counter\\..*\\.209' OR `key` REGEXP '^old\\..*-T?(20)?9[3-9]([0-9]{2})?-')");

$y = date('y');
$year = date('Y');
$warnings = warnings();
$depts = array('DEPT' => array($support => 'SRV', $sales => 'IDEA'));
$legacy = (int) scalar('SELECT ticket_id FROM ' . TICKET_TABLE . " WHERE number NOT LIKE '%-%' LIMIT 1");
$legacyNumber = (string) scalar('SELECT number FROM ' . TICKET_TABLE . " WHERE ticket_id=$legacy");
if (!$legacy) {
    fwrite(STDERR, "needs a ticket with one of osTicket's own numbers\n");
    exit(2);
}

// ---- T1 creation, with the stored settings
$atEntry = null;
Signal::connect('threadentry.created', function ($entry) use (&$atEntry) {
    if ($atEntry === null && ($o = $entry->getThread()->getObject())) {
        $atEntry = $o->getNumber();
    }
});
$a = create($support);
$n = stored($a);
check('T1 new ticket: SRV-year-counter', preg_match("/^SRV-$y-\\d{4,}$/", $n) === 1, $n);
check('T1 object carries the stored number', $a->getNumber() === $n, $a->getNumber());
check('T1 number is final before the first message, so before any mail', $atEntry === $n, $atEntry);
$b = create($sales);
check('T1 four-letter code, shared counter', stored($b) === sprintf('IDEA-%s-%04d', $y, (int) substr($n, 7) + 1), stored($b));
$counter = scalar('SELECT value FROM ' . CONFIG_TABLE . ' WHERE namespace=' . db_input(NS) . " AND `key`='counter.ticket.$year'");
$m = create($maintenance);
check('T1 department without a code keeps the osTicket number', preg_match('/^\d+$/', stored($m)) === 1, stored($m));
check('T1 and uses up no counter', $counter === scalar('SELECT value FROM ' . CONFIG_TABLE . ' WHERE namespace=' . db_input(NS)
    . " AND `key`='counter.ticket.$year'"));

// ---- T2 transfer
$core = substr($n, 4);
change($a, array('dept_id' => $sales));
check('T2 transfer changes only the code', stored($a) === "IDEA-$core", stored($a));
check('T2 one internal note', notes($a) === 1, notes($a));
check('T2 department really changed', (int) scalar('SELECT dept_id FROM ' . TICKET_TABLE . ' WHERE ticket_id=' . (int) $a->getId()) === $sales);
change($a, array('isanswered' => 1));
check('T2 other changes leave the number alone', stored($a) === "IDEA-$core" && notes($a) === 1);
change($m, array('dept_id' => $support));
check('T2 a number in osTicket\'s format stays on transfer', preg_match('/^\d+$/', stored($m)) === 1, stored($m));
$b2 = create($support);
$b2n = stored($b2);
change($b2, array('dept_id' => $maintenance));
check('T2 department without a code keeps the number', stored($b2) === $b2n, stored($b2));
change($b2, array('dept_id' => $sales));
check('T2 and from there to one with a code', stored($b2) === 'IDEA-' . substr($b2n, 4), stored($b2));

// ---- T3 old numbers
$A = (int) $a->getId();
check('T3 current number', $find("IDEA-$core") === $A);
check('T3 old number', $find("SRV-$core") === $A);
check('T3 lower case', $find(strtolower("SRV-$core")) === $A);
check('T3 without the code', $find($core) === $A);
check('T3 getIdByNumber returns the ID', (int) Ticket::getIdByNumber("SRV-$core") === $A);
check('T3 osTicket number', $find($legacyNumber) === $legacy);
check('T3 code the ticket never had finds nothing', $find("ALR-$core") === null);
check('T3 unknown counter finds nothing', $find("SRV-$y-999999") === null);
foreach (array("SRV-$core' OR '1'='1", 'SRV-%', '%', '_', '', '-', str_repeat('9', 300), "\0", 'old.ticket.x') as $bad) {
    check('T3 finds nothing: ' . json_encode(substr($bad, 0, 25)), $find($bad) === null);
}
check('T3 old number with the owner\'s address', $find("SRV-$core", 'alice@acme.example') === $A);
check('T3 old number with a foreign address', $find("SRV-$core", 'carol@globex.example') === null);
check('T3 short number with a foreign address', $find($core, 'carol@globex.example') === null);

// ---- T4 there and back again
change($a, array('dept_id' => $support));
check('T4 back in the first department: first number', stored($a) === "SRV-$core", stored($a));
check('T4 both numbers find it', $find("SRV-$core") === $A && $find("IDEA-$core") === $A);
change($a, array('dept_id' => $sales));
check('T4 and once more', stored($a) === "IDEA-$core" && $find("SRV-$core") === $A);

// ---- T5 mail with the number in the subject and no references
function thread(string $subject, string $from)
{
    $info = array('subject' => $subject, 'email' => $from, 'mid' => '<' . uniqid() . '@example.com>',
        'in-reply-to' => '', 'references' => '', 'header' => '', 'to-email-id' => 0, 'thread-type' => 'M', 'emailId' => 0);
    $entry = ThreadEntry::lookupByEmailHeaders($info);
    return $entry ? (int) $entry->getThread()->getObjectId() : null;
}
check('T5 owner, old number', thread("Re: Number test [#SRV-$core]", 'alice@acme.example') === $A);
check('T5 owner, current number', thread("Re: Number test [#IDEA-$core]", 'alice@acme.example') === $A);
check('T5 stranger, old number', thread("Re: Number test [#SRV-$core]", 'carol@globex.example') === null);

// ---- T6 counter
$at = static function (string $time) { TicketNumbersRunner::$now = $time === '' ? null : new DateTimeImmutable($time); };
q('DELETE FROM ' . CONFIG_TABLE . ' WHERE namespace=' . db_input(NS) . " AND `key` LIKE 'counter.ticket.209%'");
$at('2098-12-31 23:59:59');
$s1 = create($support);
$at('2099-01-01 00:00:00');
$s2 = create($support);
check('T6 the new year starts at 1', stored($s1) === 'SRV-98-0001' && stored($s2) === 'SRV-99-0001', array(stored($s1), stored($s2)));
change($s1, array('dept_id' => $sales));
check('T6 a transfer in the new year keeps the old one', stored($s1) === 'IDEA-98-0001', stored($s1));
q('UPDATE ' . CONFIG_TABLE . ' SET value=9998 WHERE namespace=' . db_input(NS) . " AND `key`='counter.ticket.2099'");
$s3 = create($support);
$s4 = create($support);
check('T6 9999 is followed by 10000', stored($s3) === 'SRV-99-9999' && stored($s4) === 'SRV-99-10000', array(stored($s3), stored($s4)));
change($s4, array('dept_id' => $sales));
check('T6 five digits survive a transfer', stored($s4) === 'IDEA-99-10000' && $find('SRV-99-10000') === $id($s4));
q('DELETE FROM ' . CONFIG_TABLE . ' WHERE namespace=' . db_input(NS) . " AND `key`='counter.ticket.2099'");
$s5 = create($support);
check('T6 a lost counter continues behind the highest number', stored($s5) === 'SRV-99-10001', stored($s5));
$last = $s5;
$s5n = stored($s5);
$last->delete();
$s6 = create($support);
check('T6 the number of a deleted ticket is not given out again', stored($s6) === 'SRV-99-10002', stored($s6));

// ---- T7 deleted ticket
$S4 = $id($s4);
Ticket::lookup($S4)->delete();
check('T7 old number of a deleted ticket finds nothing', $find('SRV-99-10000') === null && $find('IDEA-99-10000') === null);
check('T7 and leaves no entry behind', (int) scalar('SELECT COUNT(*) FROM ' . CONFIG_TABLE . ' WHERE namespace=' . db_input(NS)
    . " AND `key` LIKE 'old.ticket.%' AND value='$S4'") === 0);

// ---- T8 changed settings
rules('{DEPT}-{YYYY}-{NNN}', 'year', $depts);
$at('2099-02-01');
$t = create($support);
check('T8 new format, same counter', preg_match('/^SRV-2099-\d{3,}$/', stored($t)) === 1, stored($t));
change($s6, array('dept_id' => $sales));
check('T8 a number of the former format stays', stored($s6) === 'SRV-99-10002', stored($s6));
check('T8 old numbers of the former format still resolve', $find("SRV-$core") === $A && $find('SRV-98-0001') === $id($s1));
rules('{DEPT}-{YY}-{NNNN}', 'never', $depts);
q('DELETE FROM ' . CONFIG_TABLE . ' WHERE namespace=' . db_input(NS) . " AND `key`='counter.ticket.all'");
$t = create($support);
check('T8 other restart setting: continues behind the highest number', stored($t) === 'SRV-99-10003', stored($t));
rules('{DEPT}-{YY}-{NNNN}', 'year', array('DEPT' => array($support => 'SUP', $sales => 'IDEA')));
$t2 = create($support);
check('T8 changed code: new tickets get it', strpos(stored($t2), 'SUP-99-') === 0, stored($t2));
check('T8 changed code: existing tickets keep theirs', stored($t) === 'SRV-99-10003');
rules(null);
check('T8 empty format: old numbers still resolve', $find("SRV-$core") === $A);
$t = create($support);
check('T8 empty format: osTicket numbers', preg_match('/^\d+$/', stored($t)) === 1, stored($t));
rules('{DEPT}-{YY}{MM}-{NNN}', 'month', $depts);
$at('2099-03-31 23:59:59');
$t = create($support);
$at('2099-04-01');
$t2 = create($support);
check('T8 monthly restart', stored($t) === 'SRV-9903-001' && stored($t2) === 'SRV-9904-001', array(stored($t), stored($t2)));

// ---- T9 number set by hand
rules('{DEPT}-{YY}-{NNNN}', 'year', $depts);
$at('2097-01-01');
q('DELETE FROM ' . CONFIG_TABLE . ' WHERE namespace=' . db_input(NS) . " AND `key` LIKE 'counter.ticket.2097'");
q('UPDATE ' . TICKET_TABLE . " SET number='IDEA-97-0001' WHERE ticket_id=" . $id($s2));
$t = create($support);
check('T9 a number in use is skipped, under any code', stored($t) === 'SRV-97-0002', stored($t));
q('UPDATE ' . TICKET_TABLE . " SET number='IDEA-97-0002' WHERE ticket_id=" . $id($s2));
$w = warnings();
change($t, array('dept_id' => $sales));
check('T9 a transfer never creates a duplicate', stored($t) === 'SRV-97-0002' && warnings() === $w + 1, stored($t));
$warnings++;

// ---- T10 topic, SLA, source
$sla = (int) scalar('SELECT id FROM ' . SLA_TABLE . ' ORDER BY id LIMIT 1');
$gold = (int) scalar('SELECT id FROM ' . SLA_TABLE . " WHERE name='Gold test'");
if (!$gold) {
    q('INSERT INTO ' . SLA_TABLE . " SET name='Gold test', flags=3, grace_period=4, schedule_id=0, created=NOW(), updated=NOW()");
    $gold = (int) db_insert_id();
}
$topics = array_keys(TicketNumbersStore::options('TOPIC'));
$codes = $depts + array('SLA' => array($sla => 'STD', $gold => 'GLD'), 'TOPIC' => array($topics[0] => 'WEB', $topics[1] => 'NET'),
    'SOURCE' => array('api' => 'API', 'phone' => 'TEL'));
$at('2096-01-01');
q('DELETE FROM ' . TICKET_TABLE . " WHERE number LIKE '%-96-%'");
q('DELETE FROM ' . CONFIG_TABLE . ' WHERE namespace=' . db_input(NS) . " AND `key`='counter.ticket.2096'");
rules('{SLA}-{YY}-{NNNN}', 'year', $codes);
$atEntry = null;
$t = create($support);
check('T10 SLA is known at creation, before osTicket sets it', stored($t) === 'STD-96-0001' && $atEntry === 'STD-96-0001', array(stored($t), $atEntry));
$t2 = create($support, array('slaId' => $gold));
check('T10 SLA given by the caller wins, without a note', stored($t2) === 'GLD-96-0002' && notes($t2) === 0, array(stored($t2), notes($t2)));
check('T10 object carries it, so the first mail does too', $t2->getNumber() === 'GLD-96-0002', $t2->getNumber());
Ticket::lookup($t->getId())->setSLAId($gold);
check('T10 later SLA change: new code and a note', stored($t) === 'GLD-96-0001' && notes($t) === 1, array(stored($t), notes($t)));
check('T10 old SLA number resolves', $find('STD-96-0001') === $id($t));
rules('{TOPIC}-{SOURCE}-{YY}-{NNNN}', 'year', $codes);
$t = create($support, array('topicId' => $topics[0]));
check('T10 topic and source', preg_match('/^WEB-API-96-\d{4}$/', stored($t)) === 1, stored($t));
$t3n = stored($t);
change($t, array('topic_id' => $topics[1], 'source' => 'Phone'));
check('T10 two codes change in one step, one note', stored($t) === 'NET-TEL-' . substr($t3n, 8) && notes($t) === 1, stored($t));
change($t, array('source' => 'Email'));
check('T10 value without a code keeps the number', strpos(stored($t), 'NET-TEL-') === 0, stored($t));
change($t, array('dept_id' => $sales));
check('T10 a department that is not in the format changes nothing', strpos(stored($t), 'NET-TEL-') === 0 && notes($t) === 1);

// ---- T11 tasks
$thisstaff = Staff::lookup(1);
rules('{DEPT}-{YY}-{NNNN}', 'year', $depts, '{DEPT}-T{YY}-{NNNN}');
$at('2095-01-01');
q('DELETE FROM ' . TASK_TABLE . " WHERE number LIKE '%-T95-%'");
q('DELETE FROM ' . CONFIG_TABLE . ' WHERE namespace=' . db_input(NS) . " AND (`key` LIKE 'counter.%.2095' OR `key` LIKE 'old.task.%-T95-%')");
$k = task($support);
check('T11 new task', stored($k) === 'SRV-T95-0001' && $k->getNumber() === 'SRV-T95-0001', stored($k));
$t = create($support);
check('T11 tickets have a counter of their own', stored($t) === 'SRV-95-0001', stored($t));
change($k, array('dept_id' => $sales));
check('T11 transfer', stored($k) === 'IDEA-T95-0001' && notes($k) === 1, array(stored($k), notes($k)));
$K = (int) $k->getId();
check('T11 old, current and short number', (int) Task::lookupIdByNumber('SRV-T95-0001') === $K
    && (int) Task::lookupIdByNumber('IDEA-T95-0001') === $K && (int) Task::lookupIdByNumber('95-0001') === $K);
check('T11 a task number finds no ticket and the other way round', $find('SRV-T95-0001') === null && Task::lookupIdByNumber('SRV-95-0001') === null);
$k2 = task($maintenance);
check('T11 department without a code', preg_match('/^\d+$/', stored($k2)) === 1, stored($k2));
Task::lookup($K)->delete();
check('T11 deleted', Task::lookupIdByNumber('SRV-T95-0001') === null);

// ---- T14 tasks on a ticket
rules('{DEPT}-{YY}-{NNNN}', 'year', $depts, '{DEPT}-T{YY}-{NNNN}', '{TICKET}-T{NNN}');
$at('2093-01-01');
$byNo = static function (string $n) { return (int) Task::lookupIdByNumber($n); };
$t = create($support);
$T = $id($t);
$k1 = task($sales, $T);
$k2 = task($support, $T);
$free = task($support);
check('T14 number of the ticket, counted per ticket', stored($t) === 'SRV-93-0001' && stored($k1) === 'SRV-93-0001-T001' && stored($k2) === 'SRV-93-0001-T002',
    array(stored($t), stored($k1), stored($k2)));
check('T14 a task without a ticket has the other format', stored($free) === 'SRV-T93-0001', stored($free));
change($k1, array('dept_id' => $maintenance));
check('T14 transfer of the task alone changes nothing', stored($k1) === 'SRV-93-0001-T001', stored($k1));
change($t, array('dept_id' => $sales));
check('T14 transfer of the ticket: all its tasks follow', stored($k1) === 'IDEA-93-0001-T001' && stored($k2) === 'IDEA-93-0001-T002', array(stored($k1), stored($k2)));
check('T14 other tasks do not', stored($free) === 'SRV-T93-0001');
check('T14 note on the ticket only', notes($t) === 1 && notes($k1) === 0);
$K1 = $id($k1);
check('T14 old, current, short and lower case number', $byNo('SRV-93-0001-T001') === $K1 && $byNo('IDEA-93-0001-T001') === $K1
    && $byNo('93-0001-T001') === $K1 && $byNo('srv-93-0001-t001') === $K1);
check('T14 unknown ones find nothing', $byNo('SRV-93-0001-T009') === 0 && $byNo('ALR-93-0001-T001') === 0 && $byNo("SRV-93-0001-T001' OR 1=1") === 0
    && $find('SRV-93-0001-T001') === null);
$k3 = task($support, $T);
check('T14 the next task continues the counter', stored($k3) === 'IDEA-93-0001-T003', stored($k3));
change($t, array('dept_id' => $support));
check('T14 there and back', stored($k1) === 'SRV-93-0001-T001' && stored($k3) === 'SRV-93-0001-T003' && $byNo('IDEA-93-0001-T001') === $K1);
check('T14 old number of a task created in between', $byNo('IDEA-93-0001-T003') === $id($k3));

$u = create($support);
$ku = task($support, $id($u));
change($k2, array('object_id' => $id($u)));
check('T14 moved to another ticket: next number there, with a note', stored($k2) === stored($u) . '-T002' && notes($k2) === 1, stored($k2));
check('T14 its old number still finds it', $byNo('SRV-93-0001-T002') === $id($k2));
change($t, array('dept_id' => $sales));
check('T14 it no longer follows the first ticket', stored($k2) === stored($u) . '-T002' && stored($k1) === 'IDEA-93-0001-T001');
change($k2, array('object_id' => 0, 'object_type' => 'A'));
check('T14 taken off the ticket: number of its own', stored($k2) === 'SRV-T93-0002', stored($k2));
change($free, array('object_id' => $T, 'object_type' => 'T'));
check('T14 put on a ticket', stored($free) === 'IDEA-93-0001-T004' && $byNo('SRV-T93-0001') === $id($free), stored($free));

q('UPDATE ' . TASK_TABLE . " SET number='4711' WHERE id=$K1");
change($t, array('dept_id' => $support));
check('T14 osTicket number on a task stays', stored($k1) === '4711' && stored($k3) === 'SRV-93-0001-T003', stored($k1));
$l = task($support, $legacy);
check('T14 ticket with an osTicket number', stored($l) === $legacyNumber . '-T001' || preg_match('/^' . $legacyNumber . '-T\d{3}$/', stored($l)) === 1, stored($l));
Task::lookup($id($k3))->delete();
$k5 = task($support, $T);
check('T14 number of a deleted task is not given out again', stored($k5) === 'SRV-93-0001-T005', stored($k5));
Ticket::lookup($id($u))->delete();
check('T14 deleted ticket: its counter is gone', (int) scalar('SELECT COUNT(*) FROM ' . CONFIG_TABLE . ' WHERE namespace=' . db_input(NS)
    . " AND `key`='counter.task.ticket-" . $id($u) . "'") === 0);
rules('{DEPT}-{YY}-{NNNN}', 'year', $depts, '{DEPT}-T{YY}-{NNNN}');
$k6 = task($support, $T);
check('T14 format for tasks on a ticket empty: the other one', stored($k6) === 'SRV-T93-0003', stored($k6));

// ---- T15 renumbering existing ones
rules(null, 'year', $depts); // osTicket's own numbers
$legacyOf = static function ($object, string $number, string $created) use ($id) {
    $isTask = $object instanceof Task;
    q('UPDATE ' . ($isTask ? TASK_TABLE : TICKET_TABLE) . ' SET number=' . db_input($number) . ', created=' . db_input($created)
        . ' WHERE ' . ($isTask ? 'id' : 'ticket_id') . '=' . $id($object));
    $object->ht['number'] = $number;
    $object->ht['created'] = $created;
};
$at('2095-02-02');
$t = create($support);
$legacyOf($t, '990001', '2094-05-05 10:00:00');
$k = task($sales, $id($t));
$legacyOf($k, '990002', '2094-05-06 10:00:00');
$free = task($sales);
$legacyOf($free, '990003', '2094-05-07 10:00:00');
rules('{DEPT}-{YY}-{NNNN}', 'year', $depts, '{DEPT}-T{YY}-{NNNN}', '{TICKET}-T{NNN}');
$n = notes($t);
$new = TicketNumbersRunner::renumber($t);
check('T15 year of creation, not today', $new !== null && preg_match('/^SRV-94-\d{4,}$/', $new) === 1 && stored($t) === $new, $new);
check('T15 no note', notes($t) === $n);
check('T15 task on the ticket', TicketNumbersRunner::renumber($k) === $new . '-T001' && stored($k) === $new . '-T001', stored($k));
check('T15 task without a ticket', preg_match('/^IDEA-T94-\d{4,}$/', (string) TicketNumbersRunner::renumber($free)) === 1, stored($free));
check('T15 old numbers find them', $find('990001') === $id($t) && $byNo('990002') === $id($k) && $byNo('990003') === $id($free));
check('T15 a second run changes nothing', TicketNumbersRunner::renumber($t) === null && TicketNumbersRunner::renumber($k) === null && stored($t) === $new);
check('T15 today is today again', strpos(stored(create($support)), 'SRV-95-') === 0);
$m = create($maintenance);
$legacyOf($m, '990004', '2094-05-05 10:00:00');
check('T15 no code: number stays', TicketNumbersRunner::renumber($m) === null && stored($m) === '990004');

// ---- T12 failure: creation goes on
rules('{DEPT}-{YY}-{NNNN}', 'year', array('DEPT' => array($support => 'SRV')));
q('INSERT INTO ' . CONFIG_TABLE . ' (namespace, `key`, value, updated) VALUES (' . db_input(NS) . ", 'counter.ticket.2094', '9223372036854775806', NOW())"
    . " ON DUPLICATE KEY UPDATE value='9223372036854775806'");
$at('2094-01-01');
$w = warnings();
$t = create($support);
check('T12 broken counter: ticket is created, number of osTicket, warning', preg_match('/^\d+$/', stored($t)) === 1 && warnings() === $w + 1, stored($t));
$warnings++;
q('DELETE FROM ' . CONFIG_TABLE . ' WHERE namespace=' . db_input(NS) . " AND `key`='counter.ticket.2094'");
$at('');
check('T12 no other warnings', warnings() === $warnings, warnings() - $warnings);

// ---- T13 settings
$config = (new ReflectionClass('TicketNumbersConfig'))->newInstanceWithoutConstructor();
$save = static function (array $form) use ($config, $support) {
    $errors = array();
    $form += array('ticket_format' => '{DEPT}-{YY}-{NNNN}', 'ticket_restart' => 'year', 'task_format' => '{DEPT}-T{YY}-{NNNN}',
        'task_restart' => 'year', "code_dept_$support" => 'SRV');
    return array($config->pre_save($form, $errors), $errors, $form);
};
$r = $save(array("code_dept_$support" => ' srv ', 'ticket_format' => '{dept}-{yy}-{nnnn}'));
check('T13 stored in upper case', $r[0] === true && $r[2]["code_dept_$support"] === 'SRV' && $r[2]['ticket_format'] === '{DEPT}-{YY}-{NNNN}', $r[1]);
$r = $save(array("code_dept_$support" => 'S1'));
check('T13 bad code', $r[0] === false && isset($r[1]["code_dept_$support"], $r[1]['err']));
$r = $save(array('ticket_format' => '{DEPT}-{NNNN}'));
check('T13 bad format', $r[0] === false && isset($r[1]['ticket_format']));
$r = $save(array('ticket_format' => '{DEPT}-{YY}-{NNNN}', 'task_format' => '{dept}-{yy}-{nnnn}'));
check('T13 same format for both', $r[0] === false && isset($r[1]['task_format']));
$r = $save(array("code_dept_$support" => 'ABCDEF', 'ticket_format' => 'TICKET-{DEPT}-{YY}-{NNNN}'));
check('T13 too long with the longest code', $r[0] === false && isset($r[1]['ticket_format']), $r[1]);
$r = $save(array("code_dept_$support" => 'ABCDEF', 'ticket_task_format' => '{TICKET}-T{NNN}'));
check('T13 task number too long with the longest ticket number', $r[0] === false && isset($r[1]['ticket_task_format']) && !isset($r[1]['ticket_format']), $r[1]);
$r = $save(array('ticket_task_format' => '{TICKET}-T{NNN}'));
check('T13 defaults are valid', $r[0] === true, $r[1]);
$r = $save(array('ticket_format' => '', 'task_format' => '', 'ticket_task_format' => ''));
check('T13 both empty is fine', $r[0] === true, $r[1]);
$r = $save(array('ticket_restart' => '{"month":"Every month"}'));
check('T13 restart is checked against the format', $r[0] === false && isset($r[1]['ticket_format']));

echo $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
