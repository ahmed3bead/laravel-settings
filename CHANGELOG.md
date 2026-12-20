# Changelog

All notable changes to `laravel-settings` will be documented in this file.

## 2.1.1 - 2026-12-20
- Fix: the default returned for a missing key keeps its type. `get('x', 5)` returned `"5"`,
  `true` returned `"1"`, `false` returned `""` and floats came back as strings, because the payload
  stripper took `string|null|array` by reference and PHP coerced the value in place. An object
  default (a `Carbon`, say) threw a `TypeError`. Stored values were not affected.
- `Settings::stripSettingsPayload()` is now `mixed &$payload): void`; a subclass that overrides it must widen its signature to match.

## 2.1.0 - 2026-12-20
- `for()`, `group()` and `except()` return a scoped copy instead of changing the instance they are
  called on, and the copy keeps its scope for every call. Fixes:
  - an instance kept in a variable (for example `$s = $model->settings()`) lost its model and group
    after the first call, so later `set/all/forget` calls ran against the **global** settings;
  - a scope leaking into the next call on the shared facade instance when a call threw, or after an
    `all()` served from the cache.
- Upgrade note: use the returned value. A bare `$settings->group('x');` statement no longer scopes `$settings`.

## 2.0.1 - 2026-12-20
- Fix: rows written by 1.x (`{"$value": …, "$cast": …}`) read back as their value again,
  at the top level and inside nested arrays, with casts resolved the same way as 2.x rows
  (`{"__sv__": …, "__sc__": …}`). Under 2.0.0 they came back as the raw envelope array.
  No data migration is needed; writes keep the 2.x format, so a 1.x row is converted when it is next written.
- A legacy cast stored as a subclass of a configured cast type (1.x stored `get_class()` for object handlers) resolves to that cast.
- Dev: allow `orchestra/testbench` 10 and 11 so the suite installs on Laravel 12/13 with PHPUnit 12.

## 1.0.0 - 2021-05-29
- initial release
