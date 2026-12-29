<?php

declare(strict_types=1);

/**
 * Database access. Counters and old numbers live in osTicket's config table
 * under a namespace of their own: no new table, and they survive removing the
 * plugin. $kind is 'ticket' or 'task'.
 */
final class TicketNumbersStore
{
    private const NS = 'studio-prisma.ticket-numbers';

    /**
     * What can have a code. Keys end up in the settings as code_<variable>_<key>.
     *
     * @return array<int|string, string> key => name
     */
    public static function options(string $variable): array
    {
        if ($variable === 'SOURCE') {
            // The ENUM of ticket.source
            return array('web' => 'Web', 'email' => 'Email', 'phone' => 'Phone', 'api' => 'API', 'other' => 'Other');
        }
        $sql = array(
            'DEPT'  => 'SELECT id, name FROM ' . DEPT_TABLE . ' ORDER BY name',
            'TOPIC' => 'SELECT topic_id, topic FROM ' . TOPIC_TABLE . ' ORDER BY topic',
            'SLA'   => 'SELECT id, name FROM ' . SLA_TABLE . ' ORDER BY name',
        );
        $out = array();
        $res = isset($sql[$variable]) ? db_query($sql[$variable]) : null;
        while ($res && ($row = db_fetch_row($res))) {
            $out[(int) $row[0]] = (string) $row[1];
        }
        return $out;
    }

    /**
     * Next counter value. One atomic UPDATE; LAST_INSERT_ID(expr) hands the
     * new value to this connection only, so parallel requests never share it.
     */
    public static function next(string $kind, string $period): int
    {
        $key = self::counterKey($kind, $period);
        $bump = 'UPDATE ' . CONFIG_TABLE . ' SET value=LAST_INSERT_ID(CAST(value AS UNSIGNED)+1), updated=NOW()' . self::where($key);
        if (!db_query($bump) || db_affected_rows() < 1) {
            db_query('INSERT IGNORE INTO ' . CONFIG_TABLE . ' (namespace, `key`, value, updated) VALUES ('
                . db_input(self::NS) . ', ' . db_input($key) . ", '0', NOW())");
            if (!db_query($bump) || db_affected_rows() < 1) {
                throw new RuntimeException('counter not available');
            }
        }
        $value = (int) self::scalar('SELECT LAST_INSERT_ID()');
        if ($value < 1) {
            throw new RuntimeException('counter returned no value');
        }
        return $value;
    }

    /** Never moves a counter back. */
    public static function raise(string $kind, string $period, int $value): void
    {
        db_query('UPDATE ' . CONFIG_TABLE . ' SET value=GREATEST(CAST(value AS UNSIGNED), ' . $value . '), updated=NOW()'
            . self::where(self::counterKey($kind, $period)));
    }

    /** @return string[] */
    public static function like(string $kind, string $pattern, int $limit): array
    {
        $out = array();
        $res = db_query('SELECT number FROM ' . self::table($kind) . ' WHERE number LIKE ' . db_input($pattern)
            . ' LIMIT ' . $limit);
        while ($res && ($row = db_fetch_row($res))) {
            $out[] = (string) $row[0];
        }
        return $out;
    }

    /** Is the number in use, now or as an old number? */
    public static function taken(string $kind, string $number): bool
    {
        return (bool) self::scalar('SELECT COUNT(*) FROM ' . self::table($kind) . ' WHERE number=' . db_input($number))
            || self::scalar('SELECT value FROM ' . CONFIG_TABLE . self::where(self::oldKey($kind, $number))) !== null;
    }

    /** The old number first, so there is no moment in which it finds nothing. */
    public static function rename(string $kind, int $id, string $old, string $new): void
    {
        if (!db_query('INSERT INTO ' . CONFIG_TABLE . ' (namespace, `key`, value, updated) VALUES (' . db_input(self::NS) . ', '
                . db_input(self::oldKey($kind, $old)) . ', ' . db_input((string) $id) . ', NOW())'
                . ' ON DUPLICATE KEY UPDATE value=VALUES(value), updated=NOW()')) {
            throw new RuntimeException('old number not stored');
        }
        self::setNumber($kind, $id, $new);
    }

    public static function setNumber(string $kind, int $id, string $number): void
    {
        if (!db_query('UPDATE ' . self::table($kind) . ' SET number=' . db_input($number)
                . ' WHERE ' . self::idColumn($kind) . '=' . $id) || db_affected_rows() !== 1) {
            throw new RuntimeException('number not written');
        }
    }

    /** Current number behind an old one. */
    public static function current(string $kind, string $old): ?string
    {
        $id = (int) self::scalar('SELECT value FROM ' . CONFIG_TABLE . self::where(self::oldKey($kind, $old)));
        return $id ? self::numberOf($kind, $id) : null;
    }

    public static function numberOf(string $kind, int $id): ?string
    {
        $number = self::scalar('SELECT number FROM ' . self::table($kind) . ' WHERE ' . self::idColumn($kind) . '=' . $id);
        return $number === null ? null : (string) $number;
    }

    /** @return array<int, string> task ID => number */
    public static function tasksOf(int $ticketId): array
    {
        $out = array();
        $res = db_query('SELECT id, number FROM ' . TASK_TABLE . " WHERE object_type='T' AND object_id=" . $ticketId);
        while ($res && ($row = db_fetch_row($res))) {
            $out[(int) $row[0]] = (string) $row[1];
        }
        return $out;
    }

    /** Old numbers, and the task counter, of something that was deleted. */
    public static function forget(string $kind, int $id): void
    {
        db_query('DELETE FROM ' . CONFIG_TABLE . ' WHERE namespace=' . db_input(self::NS)
            . ' AND `key` LIKE ' . db_input('old.' . $kind . '.%') . ' AND value=' . db_input((string) $id));
        if ($kind === 'ticket') {
            db_query('DELETE FROM ' . CONFIG_TABLE . self::where(self::counterKey('task', self::ticketPeriod($id))));
        }
    }

    /** Tasks on a ticket are counted per ticket. */
    public static function ticketPeriod(int $ticketId): string
    {
        return 'ticket-' . $ticketId;
    }

    private static function table(string $kind): string
    {
        return $kind === 'task' ? TASK_TABLE : TICKET_TABLE;
    }

    private static function idColumn(string $kind): string
    {
        return $kind === 'task' ? 'id' : 'ticket_id';
    }

    private static function counterKey(string $kind, string $period): string
    {
        return 'counter.' . $kind . '.' . $period;
    }

    private static function oldKey(string $kind, string $number): string
    {
        return 'old.' . $kind . '.' . $number;
    }

    private static function where(string $key): string
    {
        return ' WHERE namespace=' . db_input(self::NS) . ' AND `key`=' . db_input($key);
    }

    /** @return mixed */
    private static function scalar(string $sql)
    {
        $res = db_query($sql);
        $row = $res ? db_fetch_row($res) : null;
        return $row ? $row[0] : null;
    }
}
