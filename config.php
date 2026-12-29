<?php

declare(strict_types=1);

require_once INCLUDE_DIR . 'class.plugin.php';
require_once INCLUDE_DIR . 'class.forms.php';
require_once __DIR__ . '/src/TicketNumbersFormat.php';
require_once __DIR__ . '/src/TicketNumbersStore.php';

class TicketNumbersConfig extends PluginConfig
{
    public const DEFAULTS = array('ticket' => '{DEPT}-{YY}-{NNNN}', 'ticket_task' => '{TICKET}-T{NNN}', 'task' => '{DEPT}-T{YY}-{NNNN}');
    public const RESTART = array('year', 'month', 'never');
    private const NAMES = array('DEPT' => 'departments', 'TOPIC' => 'help topics', 'SLA' => 'SLA plans', 'SOURCE' => 'ticket sources');

    /** @return string[] */
    public static function variables(string $kind): array
    {
        return array('task' => TicketNumbersFormat::TASK_CODES, 'ticket_task' => TicketNumbersFormat::TICKET_TASK_CODES)[$kind]
            ?? TicketNumbersFormat::CODES;
    }

    public function getOptions()
    {
        $restart = array('year' => 'Every year', 'month' => 'Every month', 'never' => 'Never');
        $options = array(
            'sec_format' => new SectionBreakField(array(
                'label' => 'Number format',
                'hint'  => 'Variables: {DEPT} {TOPIC} {SLA} {SOURCE} = codes from below, {YY} {YYYY} {MM} = date, '
                         . '{NNN} = counter with at least as many digits as N, always at the end. Fixed text: A-Z and hyphens. '
                         . 'If a code changes on the ticket, its number changes too; the old one keeps working. Empty: osTicket\'s own numbers.',
            )),
        );
        $kinds = array(
            'ticket'      => array('Tickets', ''),
            'ticket_task' => array('Tasks on a ticket', '{TICKET} = number of the ticket, e.g. SRV-27-0123-T001. Counted per ticket. '
                . 'If the number of the ticket changes, its tasks follow. Empty: same format as tasks without a ticket.'),
            'task'        => array('Tasks without a ticket', 'Only {DEPT} of the codes. A counter of their own.'),
        );
        foreach ($kinds as $kind => $text) {
            $options[$kind . '_format'] = new TextboxField(array(
                'label'         => $text[0],
                'default'       => self::DEFAULTS[$kind],
                'hint'          => $text[1],
                'configuration' => array('size' => 40, 'length' => 80),
            ));
            if ($kind !== 'ticket_task') {
                $options[$kind . '_restart'] = new ChoiceField(array(
                    'label'   => $text[0] . ': counter restarts',
                    'default' => 'year',
                    'choices' => $restart,
                ));
            }
        }
        $options['note'] = new BooleanField(array(
            'label'         => 'Internal note',
            'default'       => true,
            'configuration' => array('desc' => 'Write an internal note when a number changes.'),
        ));
        foreach (self::NAMES as $variable => $name) {
            $options['sec_' . strtolower($variable)] = new SectionBreakField(array(
                'label' => sprintf('{%s}: codes for %s', $variable, $name),
                'hint'  => sprintf('%d to %d letters A-Z, e.g. SRV or IDEA. Only needed if a format uses {%s}. Empty: new tickets there keep osTicket\'s own number.',
                    TicketNumbersFormat::CODE_MIN, TicketNumbersFormat::CODE_MAX, $variable),
            ));
            foreach (TicketNumbersStore::options($variable) as $key => $label) {
                $options[self::codeKey($variable, $key)] = new TextboxField(array(
                    'label'         => $label,
                    'default'       => '',
                    'configuration' => array('size' => 10, 'length' => TicketNumbersFormat::CODE_MAX),
                ));
            }
        }
        return $options;
    }

    /** @param int|string $key */
    public static function codeKey(string $variable, $key): string
    {
        return 'code_' . strtolower($variable) . '_' . $key;
    }

    public function pre_save(&$config, &$errors)
    {
        $longest = array('TICKET' => 6); // osTicket's own numbers, if tickets have no format
        foreach (TicketNumbersFormat::CODES as $variable) {
            $longest[$variable] = 0;
            foreach (TicketNumbersStore::options($variable) as $key => $name) {
                $field = self::codeKey($variable, $key);
                $code = $config[$field] = TicketNumbersFormat::clean($config[$field] ?? '');
                if ($code !== '' && !TicketNumbersFormat::isCode($code)) {
                    $errors[$field] = sprintf('%s: %d to %d letters A-Z.', $name,
                        TicketNumbersFormat::CODE_MIN, TicketNumbersFormat::CODE_MAX);
                }
                $longest[$variable] = max($longest[$variable], strlen($code));
            }
        }
        $seen = array();
        foreach (array_keys(self::DEFAULTS) as $kind) {
            $field = $kind . '_format';
            $config[$field] = TicketNumbersFormat::clean($config[$field] ?? '');
            if ($config[$field] === '') {
                continue;
            }
            $problems = array();
            $format = TicketNumbersFormat::compile($config[$field], self::variables($kind),
                $kind === 'ticket_task' ? 'never' : TicketNumbersFormat::choice($config[$kind . '_restart'] ?? null, self::RESTART), $problems);
            if ($format && $format->maxLength($longest) > TicketNumbersFormat::LENGTH_MAX) {
                $problems[] = sprintf('Too long: with the longest codes and one spare digit it has %d characters, %d fit.',
                    $format->maxLength($longest), TicketNumbersFormat::LENGTH_MAX);
            }
            if ($format && $kind === 'ticket') {
                $longest['TICKET'] = $format->maxLength($longest);
            }
            if (isset($seen[$config[$field]])) {
                $problems[] = 'Tickets and tasks need different formats, e.g. a T for tasks.';
            }
            $seen[$config[$field]] = true;
            if ($problems) {
                $errors[$field] = implode(' ', $problems);
            }
        }
        if ($errors && !isset($errors['err'])) {
            $errors['err'] = 'Not saved. ' . implode(' ', $errors);
        }
        return !$errors;
    }
}
