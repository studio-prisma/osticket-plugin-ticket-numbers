# Installation

Order matters. Stop where a step says so.

1. **Back up** the database and the six files named in `core-patch/old-ticket-numbers.patch`.
2. **Test the core patch** in the osTicket root: `patch -p1 --dry-run --fuzz=0 < old-ticket-numbers.patch`. Stop if a hunk fails: your osTicket version differs from the tested one.
3. **Apply it:** the same command without `--dry-run`. Without the plugin the patch changes nothing except that the agent search also finds complete numbers with letters and sorts such task numbers.
4. **Unzip** the package into `include/plugins/`, so that `include/plugins/ticket-numbers/plugin.php` exists.
5. **Install:** Admin Panel, Manage, Plugins, Add New Plugin, Ticket Numbers. Enable the plugin.
6. **Add an instance**, check the formats, enter the codes, save, set the instance to enabled. From here on new tickets get new numbers.

## Smoke test

| Step | Expected |
|---|---|
| Create a ticket in a department with a code | `SRV-27-0001` |
| Transfer it to another one | Code changed, same digits, internal note |
| Enter the old number in the agent search | The ticket |
| Open the ticket as a customer with address and old number | Access as before |
| The same with someone else's address | Refused |

## Renumber existing tickets

Optional. Do it right after step 6: new tickets already use up numbers, the older ones then get higher ones.

1. **Back up the database.** There is no undo command, going back means restoring this backup.
2. **Dry run** in the osTicket root, as the user of the web server: `php include/plugins/ticket-numbers/tools/renumber.php`. It lists every old and new number, and what stays because its department has no code.
3. **Write:** the same command with `--apply`. All or nothing.

Tickets are counted oldest first in the year they were created in, closed ones included. Old numbers keep working in search, links, customer access and mail replies. No mails, no notes. Numbers written in texts stay as they are.

## Kill switch and removal

- **At once:** create an empty file `DISABLED` in the plugin folder. New tickets get osTicket's own numbers again, existing numbers stay.
- **Remove:** disable the plugin, delete the folder, restore the six core files. Tickets keep their numbers; old ones no longer resolve.
- Counters and old numbers stay in the config table under `studio-prisma.ticket-numbers`, so a reinstall continues where it left off.

An osTicket update overwrites the patched files. Apply the patch again afterwards.
