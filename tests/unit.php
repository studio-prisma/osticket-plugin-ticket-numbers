<?php

declare(strict_types=1);

/** Unit tests of the pure parts: php tests/unit.php. IDs (F1 ...) refer to docs/SPEC.md. */

require __DIR__ . '/../src/TicketNumbersFormat.php';

$failures = 0;
function check(string $name, bool $ok, $detail = ''): void
{
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . ($ok ? '' : ': ' . json_encode($detail)) . "\n";
    $failures += $ok ? 0 : 1;
}
function compile(string $template, string $restart = 'year', array $codes = TicketNumbersFormat::CODES)
{
    $errors = array();
    $format = TicketNumbersFormat::compile($template, $codes, $restart, $errors);
    return $format ?: $errors;
}

$F = 'TicketNumbersFormat';
$jan = new DateTimeImmutable('2027-01-05');
$all = array('DEPT' => 'SRV', 'TOPIC' => 'WEB', 'SLA' => 'PRO', 'SOURCE' => 'TEL');

// ---- F1 templates
foreach (array(
    array('{DEPT}-{YY}-{NNNN}', 'year', 123, 'SRV-27-0123'),
    array('{DEPT}-T{YY}-{NNNN}', 'year', 1, 'SRV-T27-0001'),
    array('{DEPT}-{YYYY}-{NNN}', 'year', 7, 'SRV-2027-007'),
    array('{YY}{MM}-{DEPT}-{NNN}', 'month', 7, '2701-SRV-007'),
    array('{DEPT}{YY}{NNNN}', 'year', 7, 'SRV270007'),
    array('{DEPT}-{SLA}-{YY}-{NNNN}', 'year', 7, 'SRV-PRO-27-0007'),
    array('{TOPIC}-{SOURCE}-{NNNN}', 'never', 7, 'WEB-TEL-0007'),
    array('TICKET-{N}', 'never', 7, 'TICKET-7'),
    array('{YY}-{NNNN}', 'year', 7, '27-0007'),
    array(' {dept}-{yy}-{nnnn} ', 'year', 7, 'SRV-27-0007'),
) as $c) {
    $f = compile($c[0], $c[1]);
    check("F1 $c[0] gives $c[3]", is_object($f) && $f->build($all, $jan, $c[2]) === $c[3], is_object($f) ? $f->build($all, $jan, $c[2]) : $f);
}

// ---- F2 refused templates
foreach (array(
    'no counter' => array('{DEPT}-{YY}', 'year'),
    'counter not at the end' => array('{DEPT}-{NNNN}-{YY}', 'year'),
    'two counters' => array('{NN}-{NN}', 'never'),
    'nine digits' => array('{DEPT}-{NNNNNNNNN}', 'never'),
    'unknown variable' => array('{PRIORITY}-{NNNN}', 'never'),
    'variable twice' => array('{DEPT}-{DEPT}-{NNNN}', 'never'),
    'year twice' => array('{YY}-{YYYY}-{NNNN}', 'year'),
    'digits as text' => array('A1-{NNNN}', 'never'),
    'slash' => array('{DEPT}/{NNNN}', 'never'),
    'space' => array('{DEPT} {NNNN}', 'never'),
    'percent' => array('{DEPT}%{NNNN}', 'never'),
    'underscore' => array('{DEPT}_{NNNN}', 'never'),
    'open bracket' => array('{DEPT-{NNNN}', 'never'),
    'umlaut' => array('Ü-{NNNN}', 'never'),
    'quote' => array("'-{NNNN}", 'never'),
    'starts with a hyphen' => array('-{NNNN}', 'never'),
    'two hyphens' => array('{DEPT}--{NNNN}', 'never'),
    'only digits, like osTicket' => array('{NNNNNN}', 'never'),
    'only digits with a date' => array('{YY}{NNNN}', 'year'),
    'yearly restart without a year' => array('{DEPT}-{NNNN}', 'year'),
    'monthly restart without a month' => array('{DEPT}-{YY}-{NNNN}', 'month'),
    'monthly restart without a year' => array('{DEPT}-{MM}-{NNNN}', 'month'),
    'empty' => array('', 'never'),
) as $name => $c) {
    check("F2 refused: $name", is_array(compile($c[0], $c[1])));
}
check('F2 tasks have no SLA', is_array(compile('{SLA}-{NNNN}', 'never', $F::TASK_CODES)));

// ---- F3 codes
foreach (array('SRV', 'ALR', 'IDEA', 'AB', 'ABCDEF') as $p) {
    check("F3 code $p valid", $F::isCode($p));
}
foreach (array('', 'A', 'ABCDEFG', 'S-V', 'S1V', "SRV\n", 'ÄBC', "S'V") as $p) {
    check('F3 code ' . json_encode($p) . ' refused', !$F::isCode($p));
}
check('F3 trimmed and upper case', $F::clean(' srv ') === 'SRV' && $F::clean(array('SRV')) === '' && $F::clean(null) === '');
$f = compile('{DEPT}-{SLA}-{YY}-{NNNN}');
check('F3 a missing code gives no number', $f->build(array('DEPT' => 'SRV'), $jan, 1) === null
    && $f->build(array('DEPT' => 'SRV', 'SLA' => ''), $jan, 1) === null);

// ---- F4 counter and length
$f = compile('{DEPT}-{YY}-{NNNN}');
check('F4 counter grows past its digits', $f->build($all, $jan, 12345) === 'SRV-27-12345');
check('F4 length counts the longest codes and a spare digit', $f->maxLength(array('DEPT' => 6)) === 15);
check('F4 too long is noticed', compile('{DEPT}-{SLA}-{YYYY}-{NNNN}')->maxLength(array('DEPT' => 6, 'SLA' => 3)) === 21);

// ---- F5 recode
check('F5 only the code changes', $f->recode('SRV-27-0123', array('DEPT' => 'IDEA')) === 'IDEA-27-0123');
check('F5 year and digits stay, whatever today is', $f->recode('SRV-19-7', array('DEPT' => 'ALR')) === 'ALR-19-7');
check('F5 missing code changes nothing', $f->recode('SRV-27-0123', array()) === null);
check('F5 two codes next to each other', compile('{DEPT}{SLA}-{NNNN}', 'never')->recode('SRVPRO-0001', array('DEPT' => 'AB', 'SLA' => 'CD')) === 'ABCD-0001');
foreach (array('007178', '', 'SRV', 'SRV-27', 'SRV-270-123', 'SRV-27-0123-1', 'S1-27-0123', 'srv-27-0123', "SRV-27-0123' OR 1=1",
        'SRV-27-%', "SRV-27-0123\n", 'SRV-T27-0123') as $n) {
    check('F5 not ours: ' . json_encode($n), $f->recode($n, $all) === null && $f->counter($n) === null);
}

// ---- F6 lookup without the code
check('F6 short form', $f->isShort('27-0123') && $f->isShort('27-12345'));
check('F6 not a short form', !$f->isShort('0123') && !$f->isShort('SRV-27-0123') && !$f->isShort('007178') && !$f->isShort('27-%'));
check('F6 code in the middle has no short form', !compile('{YY}-{DEPT}-{NNNN}')->isShort('27-SRV-0123'));
check('F6 no date, no short form', !compile('{DEPT}-{NNNN}', 'never')->isShort('0123'));

// ---- F7 same number under any code
check('F7 pattern', $f->anyCode($jan, 7) === '%-27-0007' && $f->anyCode($jan, null) === '%-27-%');
check('F7 counter of a number', $f->counter('IDEA-27-0123') === 123);

// ---- F10 tasks on a ticket
$f = compile('{TICKET}-T{NNN}', 'never', $F::TICKET_TASK_CODES);
check('F10 number of the ticket plus counter', $f->build(array('TICKET' => 'SRV-27-0123'), $jan, 1) === 'SRV-27-0123-T001'
    && $f->build(array('TICKET' => '007178'), $jan, 1000) === '007178-T1000');
check('F10 no ticket number, no task number', $f->build(array('TICKET' => ''), $jan, 1) === null && $f->build(array('TICKET' => "1' x"), $jan, 1) === null);
check('F10 split', $f->splitTicket('SRV-27-0123-T001') === array('SRV-27-0123', '-T001') && $f->splitTicket('SRV-T27-0045') === null
    && $f->splitTicket('SRV-27-0123') === null);
check('F10 pattern stays on the ticket', $f->anyCode($jan, null, 'SRV-27-0123') === 'SRV-27-0123-T%');
foreach (array('{NNN}', 'T-{TICKET}-{N}', '{TICKET}{N}', '{TICKET}-{YY}-{N}', '{TICKET}-{DEPT}-{N}', '{TICKET}-{TICKET}-{N}', '{TICKET}-T') as $t) {
    check("F10 refused: $t", is_array(compile($t, 'never', $F::TICKET_TASK_CODES)));
}
check('F10 {TICKET} only there', is_array(compile('{TICKET}-{N}', 'never')) && is_array(compile('{TICKET}-{N}', 'never', $F::TASK_CODES)));

// ---- F8 periods
$dec = new DateTimeImmutable('2026-12-31 23:59:59');
check('F8 year, month, never', $F::period('year', $dec) === '2026' && $F::period('month', $dec) === '2026-12' && $F::period('never', $dec) === 'all');
check('F8 next second is the next year', $F::period('year', $dec->modify('+1 second')) === '2027');

// ---- F9 choice fields
$r = array('year', 'month', 'never');
check('F9 JSON, array, key', $F::choice('{"month":"Every month"}', $r) === 'month' && $F::choice(array('never' => 'x'), $r) === 'never'
    && $F::choice('month', $r) === 'month');
check('F9 missing or broken gives the default', $F::choice(null, $r) === 'year' && $F::choice('', $r) === 'year'
    && $F::choice('{', $r) === 'year' && $F::choice('week', $r) === 'year');

echo $failures ? "$failures failed\n" : "all passed\n";
exit($failures ? 1 : 0);
