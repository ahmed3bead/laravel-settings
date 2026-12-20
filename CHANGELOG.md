# Changelog

All notable changes to `laravel-settings` will be documented in this file.

## 2.0.1 - 2026-12-20
- Fix: rows written by 1.x (`{"$value": …, "$cast": …}`) read back as their value again,
  at the top level and inside nested arrays, with casts resolved the same way as 2.x rows
  (`{"__sv__": …, "__sc__": …}`). Under 2.0.0 they came back as the raw envelope array.
  No data migration is needed; writes keep the 2.x format, so a 1.x row is converted when it is next written.
- A legacy cast stored as a subclass of a configured cast type (1.x stored `get_class()` for object handlers) resolves to that cast.
- Dev: allow `orchestra/testbench` 10 and 11 so the suite installs on Laravel 12/13 with PHPUnit 12.

## 1.0.0 - 2021-05-29
- initial release
