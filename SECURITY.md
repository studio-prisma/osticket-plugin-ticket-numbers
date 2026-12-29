# Security Policy

Only the latest minor release receives security fixes.

## Reporting a Vulnerability

Use **[GitHub Security Advisories](https://github.com/studio-prisma/osticket-plugin-ticket-numbers/security/advisories/new)**, private by default. Include plugin and osTicket version, what an attacker gains, and reproduction steps. Expected response: acknowledgement within 7 days, assessment within 30. This is a spare-time project.

## In Scope

- **Access through an old number** that the current number would not give: customer access, mail threading, agent search.
- **SQL injection** through a number, a mail subject or a setting.
- **Two tickets with the same number**, or an old number that leads to another ticket.
- **A failure of the plugin** that stops a ticket from being created or transferred.

## Out of Scope

- **Numbers are guessable.** They are sequential by design and no secret; osTicket checks the mail address as well.
- **Codes are visible to customers**, e.g. the department or the SLA plan. Choose them accordingly.
- Anything that needs admin access or write access to the server.
- Bugs in osTicket itself: report them [upstream](https://github.com/osTicket/osTicket/security).
- Scanner output without a working proof of concept.
