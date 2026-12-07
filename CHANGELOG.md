# Changelog

All notable changes to this fork are documented in this file. Upstream's history is in its
commit log (UNIMOODLE/moodle-local_notificationsagent).

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Releases are
named `<upstream release>+uai.<N>`.

## Unreleased

### Added

- Moodle 5.3 only: `$plugin->supported = [503, 503]` and `$plugin->requires = 2026100500`.
- GitHub CI through the moodle-an-hochschulen reusable workflow, one job for Moodle 5.3.
- Brazilian Portuguese language packs for the plugin and its 30 subplugins.
- `LICENSE` and `COPYING.txt` (GPL v3), release hygiene in `.gitattributes`, the plugins
  directory readiness test.

### Changed

### Removed

- Upstream's GitHub workflows (Moodle directory release, issue auto-assignment).

### Fixed
