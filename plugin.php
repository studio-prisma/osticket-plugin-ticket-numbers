<?php

/** osTicket plugin manifest: Ticket Numbers */

return array(
    'id'          => 'studio-prisma:ticket-numbers',
    'version'     => '0.1.0',
    'ost_version' => '1.18',
    'name'        => 'Ticket Numbers',
    'author'      => 'Studio Prisma',
    'url'         => 'https://github.com/studio-prisma/osticket-plugin-ticket-numbers',
    'description' => 'Ticket and task numbers from a template, e.g. {DEPT}-{YY}-{NNNN} for SRV-27-0123. '
                   . 'A transfer changes only the code; the old number keeps finding the ticket.',
    'plugin'      => 'class.TicketNumbersPlugin.php:TicketNumbersPlugin',
);
