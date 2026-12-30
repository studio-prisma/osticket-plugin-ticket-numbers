# Changelog

All notable changes to this project are documented here. Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versioning: [SemVer](https://semver.org/).

## [Unreleased]

## [0.1.0] - 2026-12-30

### Added

- Ticket and task numbers from a template: codes for department, help topic, SLA plan and source, year, month and counter.
- A transfer (or a new topic, SLA plan or source) changes only the code and leaves an internal note.
- Tasks on a ticket carry its number (`SRV-27-0123-T001`) and follow when it changes.
- `tools/renumber.php` gives existing tickets and tasks the new numbers.
- Core patch: old numbers keep finding the ticket or task (customer access, mail subjects, agent search, API).
