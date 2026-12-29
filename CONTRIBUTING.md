# Contributing

Open an issue first for anything beyond a typo. Never report a vulnerability as a pull request, see [SECURITY.md](SECURITY.md).

## Checks

| Check | Command |
|---|---|
| Unit | `php tests/unit.php` |
| Integration, in a test container with the plugin enabled and the core patch applied | `php tests/integration/run.php prepare`, then `php tests/integration/run.php` |
| HTTP, from the host after the integration run | `node tests/integration/http.mjs <credentials.env> [base URL]` |
| Package | `./tools/build-zip.sh` |

The last two suites change data and expect the accounts and departments named in them. Test stacks only. CI runs syntax and unit tests; run the integration suites locally and say so in the pull request.

## Conventions

- PHP 8.0 compatible, no runtime dependencies.
- `TicketNumbersFormat` stays pure and every rule has an ID in docs/SPEC.md, SQL lives in `TicketNumbersStore`, only `TicketNumbersRunner` touches tickets.
- No nested `$ticket->save()` in the signal handlers.
- Changes to the core patch: keep it to asking the plugin; no logic in there.
- Conventional Commits, English. Changelog entry under `## [Unreleased]`, both READMEs and both install guides kept in step.
