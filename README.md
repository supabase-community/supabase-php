# Supabase PHP Client

The Supabase PHP client provides a typed, PSR-18/17 entry point for calling
Supabase Auth, PostgREST, Storage, and Edge Functions from PHP 8.3+
applications.

## `0.1.0` rewrite

`0.1.0` is a rewrite of the base `supabase/supabase-php` package. It replaces
the legacy `CreateClient` umbrella API with:

- `Supabase\SupabaseClient`, a typed convenience client.
- `Supabase\SupabaseClientOptions`, immutable configuration.
- `Supabase\Http\SupabaseHttpClient`, a PSR-18 HTTP decorator that injects the
  Supabase API key and bearer token, handles same-origin and cross-origin
  redirects safely, and refreshes an expired token once after a `401`.
- PostgREST and Edge Functions integrations built on the shared transport.

The legacy `0.0.x` tags remain available on Packagist and in the repository
history for applications that still use the old umbrella API.

In `0.2.0`, Auth (`$client->auth()`) and Storage (`$client->storage()`) are
wired into `SupabaseClient` with automatic JWT propagation and 401 session
refresh. Realtime is deferred to a future release.

## Installation

```bash
composer require supabase/supabase-php
```

The package requires PHP 8.3 or newer and a PSR-18 HTTP client plus a PSR-17
factory implementation. `php-http/discovery` is used to discover installed
implementations, or you can pass your own client and factories explicitly.

## Quickstart

```php
<?php

use Supabase\SupabaseClient;

$client = SupabaseClient::create(
    'https://<project-ref>.supabase.co',
    '<anon-key>',
);

// Select rows from a table.
$response = $client->from('todos')->select()->execute();

// Call a Postgres function through PostgREST.
$response = $client->rpc('my_function', ['a' => 1])->execute();

// Invoke an Edge Function.
$response = $client->functions()->invoke('hello', ['name' => 'world']);

// Sign in via Auth (JWT automatically propagates to PostgREST, Functions, and Storage).
$auth = $client->auth()->signInWithPassword([
    'email' => 'ada@example.com',
    'password' => 'secret',
]);

// Work with Storage buckets and objects.
$buckets = $client->storage()->listBuckets();
$publicUrl = $client->storage()->from('avatars')->getPublicUrl('ada.png');
```

### Authentication tokens

Pass a token provider when requests should use a signed-in user's access token
instead of the project key. The optional refresher runs once when a request
returns `401`.

```php
use Supabase\SupabaseClient;
use Supabase\SupabaseClientOptions;

$client = new SupabaseClient(
    new SupabaseClientOptions(
        url: 'https://<project-ref>.supabase.co',
        key: '<anon-key>',
    ),
    tokenProvider: fn (): ?string => $session?->accessToken,
    tokenRefresher: function (): void {
        // Refresh the session and persist the new access token.
    },
);
```

### Custom services and HTTP clients

```php
use Nyholm\Psr7\Factory\Psr17Factory;
use Supabase\Service;
use Supabase\SupabaseClientOptions;

$factory = new Psr17Factory;

$options = new SupabaseClientOptions(
    url: 'https://<project-ref>.supabase.co',
    key: '<anon-key>',
    httpClient: $psr18Client,
    requestFactory: $factory,
    streamFactory: $factory,
    headers: ['X-Application' => 'my-app'],
    serviceUrls: [
        Service::Rest->value => 'https://api.example.com/rest/v1',
    ],
);
```

## Migrating from `0.0.x`

The legacy client created services through magic properties:

```php
use Supabase\CreateClient;

$client = new CreateClient($apiKey, $referenceId);

$client->from('todos')->select()->execute();
$client->functions->invoke('hello', ['name' => 'world']);
```

In `0.1.0`, create the client from the full project URL and call functions
explicitly:

```php
use Supabase\SupabaseClient;

$client = SupabaseClient::create('https://<project-ref>.supabase.co', $apiKey);

$client->from('todos')->select()->execute();
$client->functions()->invoke('hello', ['name' => 'world']);
```

`CreateClient`, the Auth client, and the Storage client are not exposed by
`0.1.0`. Pin `^0.0` if you depend on the legacy umbrella. Auth, Storage, and
Realtime will be reintroduced as separate, focused packages.

## Requirements

- PHP 8.3+
- A PSR-18 HTTP client
- PSR-17 request, stream, and URI factories

## License

MIT
