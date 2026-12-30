<?php

declare(strict_types=1);

/**
 * Signal handlers. A failure never stops a ticket or task from being created
 * or changed: it is logged and the number stays as it was.
 *
 * Numbers are written with SQL plus $object->ht, not with $object->save():
 * the model signals fire inside save(), a nested save would run it twice.
 */
final class TicketNumbersRunner
{
    /** Column behind each code */
    private const COLUMNS = array('DEPT' => 'dept_id', 'TOPIC' => 'topic_id', 'SLA' => 'sla_id', 'SOURCE' => 'source');

    /** @var array<string, array{format:TicketNumbersFormat, restart:string}> ticket, task, ticket_task */
    private static $rules = array();
    /** @var array<string, array<int|string, string>> variable => key => code */
    private static $codes = array();
    private static $note = true;
    /** @var array<int, bool> tickets inside Ticket::create() */
    private static $fresh = array();
    /** @var DateTimeInterface|null fixed time for tests */
    public static $now = null;

    /**
     * @param array<string, array{format:TicketNumbersFormat, restart:string}> $rules
     * @param array<string, array<int|string, string>> $codes
     */
    public static function configure(array $rules, array $codes, bool $note): void
    {
        self::$rules = $rules;
        self::$codes = $codes;
        self::$note = $note;
    }

    /** Fires right after the insert, before any mail goes out. */
    public static function onCreated($object, &$data = null): void
    {
        if (self::kind($object) === 'ticket') {
            self::$fresh[(int) $object->getId()] = true;
        }
        self::assign($object);
    }

    /** End of Ticket::create(). From here on a new number is worth a note. */
    public static function onTicketDone($ticket, &$data = null): void
    {
        unset(self::$fresh[(int) $ticket->getId()]);
    }

    /** A changed department, topic, SLA or source changes its code, if the template has it. */
    public static function onUpdated($object, &$data = null): void
    {
        $kind = self::kind($object);
        if (!is_array($data) || !is_array($data['dirty'] ?? null)) {
            return;
        }
        if ($kind === 'task' && isset(self::$rules['ticket_task']) && array_key_exists('object_id', $data['dirty'])) {
            self::relink($object);
            return;
        }
        $rule = self::rule($object);
        if (!$rule) {
            return;
        }
        $format = $rule['format'];
        $relevant = array_intersect_key(self::COLUMNS, array_flip($format->codes()));
        if (!array_intersect_key(array_flip($relevant), $data['dirty'])) {
            return;
        }
        $id = (int) $object->getId();
        $fresh = $kind === 'ticket' && isset(self::$fresh[$id]);
        try {
            $old = (string) $object->getNumber();
            if ($fresh && $format->counter($old) === null) {
                // A code was missing at the insert and may be there now.
                self::assign($object);
                return;
            }
            $new = $format->recode($old, self::codesOf($object));
            if ($new === null || $new === $old) {
                return;
            }
            // Only possible if someone set numbers by hand.
            if (TicketNumbersStore::taken($kind, $new) && TicketNumbersStore::current($kind, $new) !== $old) {
                throw new RuntimeException("$new is in use");
            }
            TicketNumbersStore::rename($kind, $id, $old, $new);
            $object->ht['number'] = $new;
            if (!$fresh) {
                self::note($object, $old, $new);
            }
            if ($kind === 'ticket') {
                self::renameTasks($id, $new);
            }
        } catch (Throwable $e) {
            self::log(ucfirst($kind) . " $id keeps its number: " . $e->getMessage());
        }
    }

    /**
     * A task was moved to another ticket, or taken off or put on one: it gets
     * a new number there. Numbers in another format stay.
     */
    private static function relink($task): void
    {
        $id = (int) $task->getId();
        try {
            $old = (string) $task->getNumber();
            $ours = false;
            foreach (array('ticket_task', 'task') as $name) {
                $ours = $ours || (isset(self::$rules[$name]) && self::$rules[$name]['format']->counter($old) !== null);
            }
            $new = $ours ? self::allocate($task) : null;
            if ($new === null) {
                return;
            }
            TicketNumbersStore::rename('task', $id, $old, $new);
            $task->ht['number'] = $new;
            self::note($task, $old, $new);
        } catch (Throwable $e) {
            self::log("Task $id keeps its number: " . $e->getMessage());
        }
    }

    /**
     * The number of a ticket changed: its tasks follow. No note on each task,
     * the one on the ticket says it. A task is left alone if its number does
     * not come from a number of this ticket.
     */
    private static function renameTasks(int $ticketId, string $ticketNumber): void
    {
        $format = self::$rules['ticket_task']['format'] ?? null;
        foreach ($format ? TicketNumbersStore::tasksOf($ticketId) : array() as $id => $old) {
            try {
                $split = $format->splitTicket($old);
                if (!$split || $split[0] === $ticketNumber || TicketNumbersStore::current('ticket', $split[0]) !== $ticketNumber) {
                    continue;
                }
                $new = $ticketNumber . $split[1];
                if (strlen($new) > TicketNumbersFormat::LENGTH_MAX) {
                    throw new RuntimeException("$new is too long");
                }
                if (TicketNumbersStore::taken('task', $new) && TicketNumbersStore::current('task', $new) !== $old) {
                    throw new RuntimeException("$new is in use");
                }
                TicketNumbersStore::rename('task', $id, $old, $new);
            } catch (Throwable $e) {
                self::log("Task $id keeps its number: " . $e->getMessage());
            }
        }
    }

    /**
     * Gives an existing ticket or task a number in today's format, counted in
     * the period it was created in. Used by tools/renumber.php only.
     *
     * @return string|null the new number; null if it has one already, or a code is missing
     */
    public static function renumber($object): ?string
    {
        $rule = self::rule($object);
        $old = (string) $object->getNumber();
        if (!$rule || $rule['format']->counter($old) !== null) {
            return null;
        }
        $now = self::$now;
        self::$now = (new DateTimeImmutable('@' . Misc::db2gmtime($object->getCreateDate())))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()));
        try {
            $new = self::allocate($object);
        } finally {
            self::$now = $now;
        }
        if ($new === null) {
            return null;
        }
        $id = (int) $object->getId();
        TicketNumbersStore::rename(self::kind($object), $id, $old, $new);
        $object->ht['number'] = $new;
        if (self::kind($object) === 'ticket') {
            self::renameTasks($id, $new);
        }
        return $new;
    }

    private static function note($object, string $old, string $new): void
    {
        if (!self::$note || !($thread = $object->getThread())) {
            return;
        }
        $errors = array();
        $thread->addNote(array(
            'title'   => $object instanceof Task ? 'Task number changed' : 'Ticket number changed',
            'note'    => new TextThreadEntryBody($old . ' → ' . $new),
            'staffId' => 0,
            'poster'  => 'SYSTEM',
        ), $errors);
    }

    public static function onDeleted($object, &$data = null): void
    {
        try {
            TicketNumbersStore::forget(self::kind($object), (int) $object->getId());
        } catch (Throwable $e) {
            self::log('Old numbers not removed: ' . $e->getMessage());
        }
    }

    public static function onMissingTicket($object, &$data = null): void
    {
        self::resolve('ticket', $data);
    }

    public static function onMissingTask($object, &$data = null): void
    {
        self::resolve('task', $data);
    }

    /**
     * A lookup by number found nothing: old number, or a number without its
     * leading code. Whether the asker may see the result is still checked by
     * the core, with the current number.
     *
     * @param mixed $data
     */
    private static function resolve(string $kind, &$data): void
    {
        if (!is_array($data) || !is_scalar($data['number'] ?? null)) {
            return;
        }
        $number = ltrim(TicketNumbersFormat::clean($data['number']), '#');
        if (!preg_match('/^[A-Z0-9-]{1,' . TicketNumbersFormat::LENGTH_MAX . '}$/D', $number)) {
            return;
        }
        try {
            $current = self::find($kind, $number);
            if ($current !== null) {
                $data['current'] = $current;
            }
        } catch (Throwable $e) {
            self::log('Lookup failed: ' . $e->getMessage());
        }
    }

    private static function find(string $kind, string $number): ?string
    {
        $current = TicketNumbersStore::current($kind, $number);
        if ($current !== null) {
            return $current;
        }
        $format = self::$rules[$kind]['format'] ?? null;
        if ($format && $format->isShort($number)) {
            $hits = array_values(array_filter(TicketNumbersStore::like($kind, '%' . $number, 20),
                static function ($hit) use ($format) { return $format->counter($hit) !== null; }));
            if (count($hits) === 1) {
                return $hits[0];
            }
        }
        // 27-0123-T1: a task on a ticket, with a short or old number of the ticket
        $split = $kind === 'task' && isset(self::$rules['ticket_task']) ? self::$rules['ticket_task']['format']->splitTicket($number) : null;
        $ticket = $split ? self::find('ticket', $split[0]) : null;
        return $ticket !== null && TicketNumbersStore::like('task', $ticket . $split[1], 1) ? $ticket . $split[1] : null;
    }

    private static function assign($object): void
    {
        $kind = self::kind($object);
        try {
            $number = self::allocate($object);
            if ($number !== null) {
                TicketNumbersStore::setNumber($kind, (int) $object->getId(), $number);
                $object->ht['number'] = $number;
            }
        } catch (Throwable $e) {
            self::log('New ' . $kind . ' ' . (int) $object->getId() . ' keeps its number: ' . $e->getMessage());
        }
    }

    /** A free number, or null if there is no format or a code is missing. Then no counter is used up. */
    private static function allocate($object): ?string
    {
        $rule = self::rule($object);
        if (!$rule) {
            return null;
        }
        $kind = self::kind($object);
        $format = $rule['format'];
        $codes = self::codesOf($object);
        $now = self::$now ?: new DateTimeImmutable();
        if ($format->build($codes, $now, 1) === null) {
            return null;
        }
        $ticket = $codes['TICKET'] ?? '';
        $period = $ticket !== '' ? TicketNumbersStore::ticketPeriod((int) $object->get('object_id'))
            : TicketNumbersFormat::period($rule['restart'], $now);
        for ($try = 0; $try < 20; $try++) {
            $counter = TicketNumbersStore::next($kind, $period);
            $number = $format->build($codes, $now, $counter);
            if (strlen($number) > TicketNumbersFormat::LENGTH_MAX) {
                throw new RuntimeException("$number is too long");
            }
            if (!TicketNumbersStore::taken($kind, $number)
                    && !TicketNumbersStore::like($kind, $format->anyCode($now, $counter, $ticket), 1)) {
                return $number;
            }
            // Counter behind the numbers in use, e.g. after a changed
            // restart setting: jump to the highest one.
            $max = 0;
            foreach (TicketNumbersStore::like($kind, $format->anyCode($now, null, $ticket), 1000000) as $used) {
                $max = max($max, (int) $format->counter($used));
            }
            TicketNumbersStore::raise($kind, $period, $max);
        }
        throw new RuntimeException('no free number found');
    }

    /** @return array{format:TicketNumbersFormat, restart:string}|null */
    private static function rule($object): ?array
    {
        $onTicket = $object instanceof Task && isset(self::$rules['ticket_task'])
            && $object->get('object_type') === 'T' && (int) $object->get('object_id') > 0;
        return self::$rules[$onTicket ? 'ticket_task' : self::kind($object)] ?? null;
    }

    /** @return array<string, string> */
    private static function codesOf($object): array
    {
        $out = array();
        $rule = self::rule($object);
        if ($rule === (self::$rules['ticket_task'] ?? null)) {
            return array('TICKET' => (string) TicketNumbersStore::numberOf('ticket', (int) $object->get('object_id')));
        }
        foreach ($rule['format']->codes() as $variable) {
            $key = $object->get(self::COLUMNS[$variable]);
            if ($variable === 'SLA' && !$key && isset(self::$fresh[(int) $object->getId()])) {
                $key = self::expectedSla($object);
            }
            $key = $variable === 'SOURCE' ? strtolower((string) $key) : (int) $key;
            $out[$variable] = self::$codes[$variable][$key] ?? '';
        }
        return $out;
    }

    /**
     * osTicket picks the SLA after the insert but before the first mail. Same
     * order as Ticket::selectSLAId(); a filter may still change it, then
     * onUpdated() follows.
     */
    private static function expectedSla($ticket): int
    {
        global $cfg;
        foreach (array($ticket->getDept(), $ticket->getTopic()) as $source) {
            if ($source && $source->getSLAId()) {
                return (int) $source->getSLAId();
            }
        }
        return $cfg ? (int) $cfg->getDefaultSLAId() : 0;
    }

    private static function kind($object): string
    {
        return $object instanceof Task ? 'task' : 'ticket';
    }

    private static function log(string $message): void
    {
        global $ost;
        if ($ost) {
            $ost->logWarning('Ticket Numbers', $message, false);
        }
    }
}
