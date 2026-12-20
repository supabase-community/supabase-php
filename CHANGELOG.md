# Changelog

All notable changes to `supabase/supabase-php` are documented in this file.

## [0.2.0]

### Added

- `Supabase\SupabaseClient::auth()` and `Supabase\SupabaseClient::storage()`
  accessors backed by `supabase/gotrue-php` (`Supabase\Auth\`) and
  `supabase/storage-php` (`Supabase\Storage\`).
- Optional `SessionStorageInterface` parameter on `SupabaseClient::__construct()`
  and `SupabaseClient::create()`.
- Automatic JWT propagation and 401 session refresh from `auth()` into
  `postgrest()`, `functions()`, and `storage()` when no custom token provider is
  configured.

## [0.1.0]

### Added

- `Supabase\SupabaseClient` with `from()`, `rpc()`, `functions()`, and
  `schema()` accessors.
- `Supabase\SupabaseClientOptions` with URL, key, headers, schema, service URL,
  and redirect validation.
- `Supabase\Service` enum for Supabase service paths.
- `Supabase\Http\SupabaseHttpClient`, a PSR-18 decorator that injects `apikey`
  and `Authorization` headers, follows redirects safely, and retries once after
  a `401` when a token refresher is configured.
- `Supabase\Exception\SupabaseException`, `InvalidOptionsException`,
  `HttpException`, and `TransportException`.
- PostgREST and Edge Functions integration through `supabase/postgrest-php` and
  `supabase/functions-php`.
- Unit tests, PHPStan at maximum level, Laravel Pint formatting, and a PHP 8.3
  and 8.4 CI matrix.

### Changed

- The package is now the base Supabase SDK rather than a legacy umbrella client.
- PHP 8.3 is the minimum supported version.
- Dependencies use PSR-18 and PSR-17 as the HTTP boundary.

### Removed

- The legacy `Supabase\CreateClient` API.
- Legacy Auth, Storage, and Realtime integrations from the umbrella package.

Auth, Storage, and Realtime are deferred to future releases. Applications that
need the legacy umbrella can pin the `0.0.x` tags.

[0.1.0]: https://github.com/supabase-community/supabase-php/releases/tag/v0.1.0
