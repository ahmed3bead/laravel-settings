# Changelog

All notable changes to `laravel-settings` will be documented in this file.

## 2.1.2 - 2026-12-20
Cache fixes. They only apply with `settings.cache.enabled`.
- The default is no longer cached: `get('d', 'A')` followed by `get('d', 'B')` returned `'A'`
  for good. Missing keys are now cached as missing, and the caller's default is applied after the cache.
  A stored `null` stays `null`, as it does without the cache.
- A write or forget now invalidates every cached read of its scope (group + owner): single keys,
  key lists (`get(['a', 'b'])`), `except()` reads and `all()`. Before, only the exact key written and
  `all()` were forgotten, so `get(['a', 'b'])` kept returning the old `a`.
- Invalidation happens after the write rather than before, so a read racing the write can no longer
  re-cache the old value. Each scope has a version token in the cache, and a write replaces it.
  This works on every cache store, no tags needed.
- Upgrading drops existing cached entries once (the key format changed).
- `forgetCacheIfEnabled()` (protected) takes no arguments now.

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
