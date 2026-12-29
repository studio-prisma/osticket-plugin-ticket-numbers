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

    /** @var array<string, array{format:TicketNumbersFormat, restart:string}> by kind */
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
        if (!isset(self::$rules[$kind]) || !is_array($data) || !is_array($data['dirty'] ?? null)) {
            return;
        }
        $format = self::$rules[$kind]['format'];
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
            if (self::$note && !$fresh && ($thread = $object->getThread())) {
                $errors = array();
                $thread->addNote(array(
                    'title'   => $kind === 'task' ? 'Task number changed' : 'Ticket number changed',
                    'note'    => new TextThreadEntryBody($old . ' → ' . $new),
                    'staffId' => 0,
                    'poster'  => 'SYSTEM',
                ), $errors);
            }
        } catch (Throwable $e) {
            self::log(ucfirst($kind) . " $id keeps its number: " . $e->getMessage());
        }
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
            $current = TicketNumbersStore::current($kind, $number);
            $format = self::$rules[$kind]['format'] ?? null;
            if ($current === null && $format && $format->isShort($number)) {
                $hits = array_values(array_filter(TicketNumbersStore::like($kind, '%' . $number, 20),
                    static function ($hit) use ($format) { return $format->counter($hit) !== null; }));
                $current = count($hits) === 1 ? $hits[0] : null;
            }
            if ($current !== null) {
                $data['current'] = $current;
            }
        } catch (Throwable $e) {
            self::log('Lookup failed: ' . $e->getMessage());
        }
    }

    private static function assign($object): void
    {
        $kind = self::kind($object);
        if (!isset(self::$rules[$kind])) {
            return;
        }
        $format = self::$rules[$kind]['format'];
        $restart = self::$rules[$kind]['restart'];
        try {
            $codes = self::codesOf($object);
            $now = self::$now ?: new DateTimeImmutable();
            if ($format->build($codes, $now, 1) === null) {
                return; // a code is missing: osTicket's number stays, no counter is used up
            }
            $period = TicketNumbersFormat::period($restart, $now);
            for ($try = 0; $try < 20; $try++) {
                $counter = TicketNumbersStore::next($kind, $period);
                $number = $format->build($codes, $now, $counter);
                if (strlen($number) > TicketNumbersFormat::LENGTH_MAX) {
                    throw new RuntimeException("$number is too long");
                }
                if (!TicketNumbersStore::taken($kind, $number)
                        && !TicketNumbersStore::like($kind, $format->anyCode($now, $counter), 1)) {
                    TicketNumbersStore::setNumber($kind, (int) $object->getId(), $number);
                    $object->ht['number'] = $number;
                    return;
                }
                // Counter behind the numbers in use, e.g. after a changed
                // restart setting: jump to the highest one.
                $max = 0;
                foreach (TicketNumbersStore::like($kind, $format->anyCode($now, null), 1000000) as $used) {
                    $max = max($max, (int) $format->counter($used));
                }
                TicketNumbersStore::raise($kind, $period, $max);
            }
            throw new RuntimeException('no free number found');
        } catch (Throwable $e) {
            self::log('New ' . $kind . ' ' . (int) $object->getId() . ' keeps its number: ' . $e->getMessage());
        }
    }

    /** @return array<string, string> */
    private static function codesOf($object): array
    {
        $out = array();
        foreach (self::$rules[self::kind($object)]['format']->codes() as $variable) {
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
