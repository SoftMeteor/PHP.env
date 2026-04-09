# Drop-In PHP ENV Loader

Single-file `.env` loader for plain PHP projects.

## Quick Start

1. Copy `env.php` into your project.
2. Include it once.
3. Call `ENV::load()`.

```php
<?php
require_once __DIR__ . '/env.php';

ENV::load();

$dbHost = env('DB_HOST', '127.0.0.1');
```

## Default .env Path

By default, the loader reads:

- `__DIR__ . '/.env'` from inside `env.php`

You can pass a custom path explicitly:

```php
ENV::load(__DIR__ . '/.env.local');
```

## Load Options

```php
ENV::load(?string $path = null, bool $override = false, bool $strict = false): array
```

- `$path`: custom env file path.
- `$override`: when `true`, overwrite existing env values.
- `$strict`: when `true`, throw on invalid declarations and unmatched quotes.

Return shape:

- `loaded_keys`: keys loaded in this call.
- `skipped_keys`: keys skipped because they already existed and override is off.
- `warnings`: non-fatal parse warnings.

## Supported Syntax

- `KEY=value`
- `export KEY=value`
- Single and double quotes
- Inline comments for unquoted values (`value # comment`)
- Multiline continuation with trailing backslash
- Variable expansion with `${VAR}`

## Helper Function

If no global `env()` function exists, this file defines:

```php
env(string $key, mixed $default = null): mixed
```

If `env()` already exists in your project, this file will not override it.

## Notes

- Variable names support letters, numbers, and underscores, and must start with a letter or underscore.
- Undefined `${VAR}` placeholders are expanded to an empty string and added to `warnings`.

## Strict Mode Example

```php
ENV::load(__DIR__ . '/.env', false, true);
```

In strict mode, invalid declarations and unmatched quotes throw `RuntimeException`.

## Smoke Test

Run the built-in smoke test:

```bash
php scripts/smoke-test.php
```

Fixtures used by the smoke test:

- `examples/basic.env`
- `examples/edge.env`
