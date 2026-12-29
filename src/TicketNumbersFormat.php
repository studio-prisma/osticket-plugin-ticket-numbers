<?php

declare(strict_types=1);

/**
 * A number template such as {DEPT}-{YY}-{NNNN}. Pure logic, no database.
 *
 * Codes ({DEPT}, {TOPIC}, {SLA}, {SOURCE}) follow the ticket. Everything
 * else (date, counter, fixed text) is set once and never changes.
 *
 * {TICKET} is for tasks on a ticket: the whole number of that ticket.
 */
final class TicketNumbersFormat
{
    public const CODE_MIN = 2;
    public const CODE_MAX = 6;
    /** Size of the number column, and the limit of the usual API clients. */
    public const LENGTH_MAX = 20;

    public const CODES = array('DEPT', 'TOPIC', 'SLA', 'SOURCE');
    public const TASK_CODES = array('DEPT');
    public const TICKET_TASK_CODES = array('TICKET');

    /** @var array<int, array{0:string, 1:string}> kind (text, code, ticket, date, n) and value */
    private $parts;

    /** @param array<int, array{0:string, 1:string}> $parts */
    private function __construct(array $parts)
    {
        $this->parts = $parts;
    }

    /**
     * @param string[] $codes   codes allowed here
     * @param string   $restart year, month or never
     * @param string[] $errors  filled with readable messages
     */
    public static function compile(string $template, array $codes, string $restart, array &$errors): ?self
    {
        $errors = array();
        $template = self::clean($template);
        $onTicket = in_array('TICKET', $codes, true);
        $parts = array();
        $seen = array();
        foreach (preg_split('/(\{[^{}]*\})/', $template, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $piece) {
            if ($piece[0] !== '{' || substr($piece, -1) !== '}') {
                if (!preg_match('/^[A-Z-]+$/D', $piece)) {
                    $errors[] = sprintf('"%s": only letters A-Z and hyphens are allowed outside of variables.', $piece);
                }
                $parts[] = array('text', $piece);
                continue;
            }
            $name = substr($piece, 1, -1);
            if (preg_match('/^N{1,8}$/D', $name)) {
                $parts[] = array('n', (string) strlen($name));
                $name = 'N';
            } elseif (!$onTicket && in_array($name, array('YY', 'YYYY', 'MM'), true)) {
                $parts[] = array('date', $name);
            } elseif (in_array($name, $codes, true)) {
                $parts[] = array($name === 'TICKET' ? 'ticket' : 'code', $name);
            } else {
                $errors[] = sprintf('%s is not available here.', $piece);
                continue;
            }
            $name = $name === 'YYYY' ? 'YY' : $name;
            if (isset($seen[$name])) {
                $errors[] = sprintf('%s is used twice.', $piece);
            }
            $seen[$name] = true;
        }
        if (!isset($seen['N']) || end($parts)[0] !== 'n') {
            $errors[] = 'The counter, e.g. {NNNN}, has to be at the end.';
        }
        if ($onTicket && (!$parts || $parts[0][0] !== 'ticket' || ($parts[1][0] ?? '') !== 'text')) {
            $errors[] = '{TICKET} has to be at the start, followed by a hyphen or a letter.';
        }
        if ($restart !== 'never' && !isset($seen['YY'])) {
            $errors[] = 'A counter that restarts needs {YY} or {YYYY}, otherwise numbers repeat.';
        }
        if ($restart === 'month' && !isset($seen['MM'])) {
            $errors[] = 'A counter that restarts every month needs {MM}, otherwise numbers repeat.';
        }
        if (preg_match('/^-|--|-$/', $template)) {
            $errors[] = 'No hyphen at the start and no two in a row.';
        }
        $format = new self($parts);
        if (!$errors && !$format->codes() && !preg_match('/[A-Z-]/', preg_replace('/\{[^{}]*\}/', '', $template))) {
            $errors[] = 'Add a letter, a hyphen or a code, so the number differs from osTicket\'s own.';
        }
        return $errors ? null : $format;
    }

    /** @param mixed $value */
    public static function clean($value): string
    {
        return is_scalar($value) ? strtoupper(trim((string) $value)) : '';
    }

    public static function isCode(string $code): bool
    {
        return preg_match('/^[A-Z]{' . self::CODE_MIN . ',' . self::CODE_MAX . '}$/D', $code) === 1;
    }

    /**
     * Key behind a choice field. osTicket stores the choice as JSON,
     * {"year":"Every year"}, and hands it out as string, array or plain key.
     *
     * @param mixed    $value
     * @param string[] $allowed the first one is the default
     */
    public static function choice($value, array $allowed): string
    {
        if (is_string($value) && is_array($json = json_decode($value, true))) {
            $value = $json;
        }
        if (is_array($value)) {
            $value = key($value);
        }
        return in_array($value, $allowed, true) ? $value : $allowed[0];
    }

    /** @return string[] codes used by this template */
    public function codes(): array
    {
        $out = array();
        foreach ($this->parts as $part) {
            if ($part[0] === 'code') {
                $out[] = $part[1];
            }
        }
        return $out;
    }

    /**
     * New number, or null if a code is missing.
     *
     * @param array<string, string> $codes
     */
    public function build(array $codes, DateTimeInterface $now, int $counter): ?string
    {
        $out = '';
        foreach ($this->parts as $part) {
            switch ($part[0]) {
                case 'code':
                    if (!self::isCode($codes[$part[1]] ?? '')) {
                        return null;
                    }
                    $out .= $codes[$part[1]];
                    break;
                case 'ticket':
                    if (!preg_match('/^[A-Za-z0-9-]+$/D', $codes['TICKET'] ?? '')) {
                        return null;
                    }
                    $out .= $codes['TICKET'];
                    break;
                case 'date':
                    $out .= $now->format(array('YY' => 'y', 'YYYY' => 'Y', 'MM' => 'm')[$part[1]]);
                    break;
                case 'n':
                    $out .= str_pad((string) $counter, (int) $part[1], '0', STR_PAD_LEFT);
                    break;
                default:
                    $out .= $part[1];
            }
        }
        return $out;
    }

    /**
     * Same number with other codes. Null if the number was not made by this
     * template or a code is missing.
     *
     * @param array<string, string> $codes
     */
    public function recode(string $number, array $codes): ?string
    {
        if (!preg_match($this->regex(0), $number, $m)) {
            return null;
        }
        $out = '';
        foreach ($this->parts as $i => $part) {
            if ($part[0] === 'code') {
                if (!self::isCode($codes[$part[1]] ?? '')) {
                    return null;
                }
                $out .= $codes[$part[1]];
            } else {
                $out .= $m[$i + 1];
            }
        }
        return $out;
    }

    /** Counter of a number made by this template, else null. */
    public function counter(string $number): ?int
    {
        return preg_match($this->regex(0), $number, $m) ? (int) end($m) : null;
    }

    /**
     * LIKE pattern: this number under any code. Neither codes nor ticket
     * numbers hold wildcards, so nothing needs escaping.
     */
    public function anyCode(DateTimeInterface $now, ?int $counter, string $ticket = ''): string
    {
        $out = '';
        foreach ($this->parts as $part) {
            if ($part[0] === 'code' || ($part[0] === 'n' && $counter === null)) {
                $out .= '%';
            } else {
                $out .= (new self(array($part)))->build(array('TICKET' => $ticket), $now, (int) $counter);
            }
        }
        return $out;
    }

    /**
     * Task number on a ticket => number of the ticket and the rest, e.g.
     * SRV-27-0123-T1 => SRV-27-0123 and -T1.
     *
     * @return array{0:string, 1:string}|null
     */
    public function splitTicket(string $number): ?array
    {
        if ($this->parts[0][0] !== 'ticket' || !preg_match($this->regex(0), $number, $m)) {
            return null;
        }
        return array($m[1], substr($number, strlen($m[1])));
    }

    /** Is this the number without its leading codes and text, e.g. 27-0123? */
    public function isShort(string $number): bool
    {
        foreach ($this->parts as $i => $part) {
            if ($part[0] === 'date') {
                foreach (array_slice($this->parts, $i) as $rest) {
                    if ($rest[0] === 'code') {
                        return false;
                    }
                }
                return $i > 0 && preg_match($this->regex($i), $number) === 1;
            }
        }
        return false;
    }

    /** @param array<string, int> $codeLengths longest code per variable */
    public function maxLength(array $codeLengths): int
    {
        $sum = 1; // room for a counter that outgrows its digits
        foreach ($this->parts as $part) {
            if ($part[0] === 'code' || $part[0] === 'ticket') {
                $sum += $codeLengths[$part[1]] ?? 0;
            } elseif ($part[0] === 'n') {
                $sum += (int) $part[1];
            } else {
                $sum += strlen($part[1]);
            }
        }
        return $sum;
    }

    /** Counter this number draws from. */
    public static function period(string $restart, DateTimeInterface $now): string
    {
        return $restart === 'never' ? 'all' : $now->format($restart === 'month' ? 'Y-m' : 'Y');
    }

    private function regex(int $from): string
    {
        $out = '';
        foreach (array_slice($this->parts, $from) as $part) {
            switch ($part[0]) {
                case 'code':
                    $out .= '([A-Z]{' . self::CODE_MIN . ',' . self::CODE_MAX . '})';
                    break;
                case 'ticket':
                    $out .= '([A-Za-z0-9-]+)';
                    break;
                case 'date':
                    $out .= '(\d{' . strlen($part[1]) . '})';
                    break;
                case 'n':
                    $out .= '(\d+)';
                    break;
                default:
                    $out .= '(' . preg_quote($part[1], '/') . ')';
            }
        }
        return '/^' . $out . '$/D';
    }
}
