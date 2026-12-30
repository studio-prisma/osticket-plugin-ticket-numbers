# Specification

What the plugin guarantees. The IDs appear in the test output: F in `tests/unit.php`, T in `tests/integration/run.php`; `http.mjs` repeats the main paths through the real pages and the API.

## Terms

- **Format:** template for a number, e.g. `{DEPT}-{YY}-{NNNN}`. One for tickets, one for tasks on a ticket, one for other tasks.
- **Code:** 2 to 6 letters standing for a department, help topic, SLA plan or source. Follows the ticket.
- **Fixed part:** date, counter and text. Set once, never changed.

## Format

| ID | Rule |
|---|---|
| F1 | Variables: `{DEPT}` `{TOPIC}` `{SLA}` `{SOURCE}`, `{YY}` or `{YYYY}`, `{MM}`, `{N}` to `{NNNNNNNN}`. Text: A-Z and hyphens. Input is upper-cased |
| F2 | Refused: no counter or counter not at the end, unknown or repeated variables, digits or other characters as text, only digits (looks like osTicket's own), a restart without its date in the number. Tasks: only `{DEPT}`; on a ticket: F10 |
| F3 | A missing code means no number from the plugin; osTicket's stays |
| F4 | The counter grows past its digits. Longest possible number plus one digit must fit 20 characters |
| F5 | A change of code touches only the code. Numbers of another format are left alone |
| F6 | A number can be found without its leading code (`27-0123`) if it then starts with the date |
| F7 | A counter value is used once per period, whatever the code |
| F8 | Periods: year, month, never; the time zone is PHP's |
| F9 | Settings are read in every form osTicket stores them in |
| F10 | Tasks on a ticket: `{TICKET}` first, then text, then the counter, nothing else |

## Behaviour

| ID | Case | Result |
|---|---|---|
| T1 | New ticket | Number final before the first message and any mail. No code: osTicket's number, no counter used up |
| T2 | Transfer | Code changes, one internal note. osTicket numbers stay. Target without a code: number stays, a later move changes it |
| T3 | Old number, lower case, without code | Finds the ticket. With a mail address, only for its owner or collaborators, as in the core. A code the ticket never had finds nothing |
| T4 | There and back | The first number again, all numbers keep working |
| T5 | Mail with an old number in the subject | Goes to the ticket for its owner, not for strangers |
| T6 | New year, 9999 to 10000, lost counter | Starts at 1; five digits; continues behind the highest number. Numbers of deleted tickets are not given out again while the counter exists |
| T7 | Ticket deleted | Its old numbers are removed |
| T8 | Settings changed | Existing numbers stay. Old numbers of a former format or code still resolve. A changed restart does not create duplicates |
| T9 | Number set by hand in the database | Skipped at creation; a transfer that would create a duplicate is dropped with a warning |
| T10 | SLA in the format | osTicket sets the SLA after the insert; the plugin works it out in advance and follows a filter without a note, all before the first mail. Several changed codes: one change, one note |
| T11 | Tasks without a ticket | Own format, own counter, same rules. Ticket and task numbers never find each other |
| T12 | Error | The ticket or task is created or moved anyway and keeps its number; warning in the system log |
| T13 | Invalid settings | Not saved, with a reason per field |
| T14 | Tasks on a ticket | Number of the ticket plus a counter per ticket. If the ticket number changes, all its tasks follow, without a note of their own. Moved to another ticket, put on or taken off one: new number there, with a note. Tasks with osTicket numbers stay. Old and short numbers (`27-0123-T001`) resolve |
| T15 | Existing tickets and tasks | Only on request, with `tools/renumber.php`: counted in the year (month) of creation, oldest first, no notes, old numbers resolve. All or nothing, a second run changes nothing. Without a code the number stays. Refused without the core patch |

## Left out on purpose

- **`{PRIORITY}`:** stored in form data, not on the ticket, and changes too often for a number.
- **A counter per department:** a transfer could then hit a number already in use.
- **Deleting a department:** osTicket moves its tickets in one query without telling plugins. They keep their code until the next move.
- **Merged and linked tickets** keep their own numbers.
