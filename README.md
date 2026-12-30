# Ticket Numbers for osTicket

Ticket and task numbers that say something, built from a template you choose: department code, year, a counter that restarts every January.

```
{DEPT}-{YY}-{NNNN}         SRV-27-0123       IDEA-27-0124
{TICKET}-T{NNN}            SRV-27-0123-T001  (tasks on a ticket)
{DEPT}-T{YY}-{NNNN}        SRV-T27-0045      (other tasks)
{DEPT}-{SLA}-{YY}-{NNN}    SRV-PRO-27-007
```

When a ticket moves to another department, only the code changes: `ALR-27-0125` becomes `SRV-27-0125`. The tasks of the ticket follow. Old numbers keep working.

[Deutsche Fassung](README.de.md)

## Requirements

- osTicket 1.18.x (tested: 1.18.5), PHP 8.0 or newer (tested: 8.4)
- Write access to the osTicket files for the core patch (six files, optional but recommended)

## Installation

[docs/INSTALL.md](docs/INSTALL.md). Kill switch: a file named `DISABLED` in the plugin folder.

## Variables

| Variable | Value | Changes later? |
|---|---|---|
| `{DEPT}` | Code of the department | with a transfer |
| `{TOPIC}` | Code of the help topic (tickets only) | with the topic |
| `{SLA}` | Code of the SLA plan (tickets only) | with the SLA plan |
| `{SOURCE}` | Code of the source: web, email, phone, API, other (tickets only) | with the source |
| `{TICKET}` | Whole number of the ticket (tasks on a ticket only) | with the ticket's number, or on another ticket |
| `{YY}` `{YYYY}` `{MM}` | Year and month of creation | never |
| `{N}` to `{NNNNNNNN}` | Counter with at least that many digits, always at the end | never |

Fixed text: letters A-Z and hyphens. A number has at most 20 characters.

## Settings

| Setting | Default | Meaning |
|---|---|---|
| Tickets | `{DEPT}-{YY}-{NNNN}` | Format for tickets. Empty: osTicket's own numbers |
| Tasks on a ticket | `{TICKET}-T{NNN}` | Counted per ticket. Empty: same format as other tasks |
| Tasks without a ticket | `{DEPT}-T{YY}-{NNNN}` | Empty: osTicket's own numbers |
| Counter restarts | every year | Every year, every month or never, for tickets and tasks without a ticket separately |
| Internal note | on | Note on the ticket or task when its number changes |
| Codes | empty | 2 to 6 letters A-Z per department, help topic, SLA plan and source. Without a code, osTicket's own number is used |

## How it works

- **One counter for all codes.** `27-0123` exists once, so the code can change without a conflict.
- **The number is set right after the ticket is stored**, before the first mail goes out.
- **Old numbers** are kept in osTicket's config table and resolved by the [core patch](core-patch/old-ticket-numbers.patch): when osTicket finds nothing for a number, it asks the plugin. This covers ticket access for customers, `[#number]` in mail subjects, the agent search for tickets and tasks, and plugins that use `Ticket::lookupByNumber()` or `Task::lookupIdByNumber()`. All access checks stay in the core and run as before.
- **A task moved to another ticket** gets the next number there.
- **Changing the format or a code** affects new tickets. Existing and old numbers keep working.
- **If something fails**, the number stays as it was and the system log gets a warning.

Every rule and edge case: [docs/SPEC.md](docs/SPEC.md).

## Known limits

- Existing tickets keep their numbers, also on transfer, until you [renumber them](docs/INSTALL.md#renumber-existing-tickets).
- Without the core patch, old numbers find nothing. Mail replies still thread by message ID.
- The search suggestions match from the start of a number. For the last digits alone, press Enter.
- 20 characters have to hold the ticket number plus the task counter. With the default formats, codes can have up to 5 letters.
- A number format set on a help topic is replaced as soon as the plugin gives out a number.
- Deleting a department moves its tickets without telling plugins; they keep their code until the next move.
- The year follows PHP's time zone.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE).
