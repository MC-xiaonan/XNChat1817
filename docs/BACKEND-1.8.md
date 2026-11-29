# Backend compatibility: Flarum 1.8.17

## Latest audit update

The 2026-11-30 audit actually executed PHP8.1.34, Flarum1.8.17/Illuminate8.83.27, PHPUnit10.5.67: **79 tests / 255 assertions passed** including PHP LESS3.2.1. See VALIDATION.md for current evidence and remaining unverified MySQL/browser integration risks; any older 'not run' notes below describe the initial port only. Publication package is now `mc-xiaonan/xnchat1817`, extension ID `mc-xiaonan-xnchat1817`.

## Target and scope

This separate copy targets **Flarum core 1.8.17**, exact source commit
`1fd8e3636ed9fd8a9750faca2f20e4b7180ced9e`. Composer requires the exact version
`1.8.17`, not a 2.x or broad 1.x range. Package name is `mc-xiaonan/xnchat1817`, so the
Flarum extension ID is `mc-xiaonan-xnchat1817`. Install the original and this copy on
**separate forums only**; never enable/install both on the same forum.

PHP **^8.1** is intentional, despite core's lower minimum: this backend uses
readonly promoted properties, `never`, `array_is_list`, and first-class callable
syntax. It does not support PHP 7.3/7.4/8.0. PHPUnit is **^10.5**, which supports
PHP 8.1. Core supplies Illuminate/Laravel **8.x**, Symfony Console 5.x, PSR-15,
and Laminas Diactoros transitively; do not install Laravel 10/11/12 to run it.

Production storage is **MySQL/MariaDB using InnoDB** through `pdo_mysql`.
SQLite appears only in isolated behavior tests; those tests cannot establish
InnoDB row-lock, transaction retry, concurrency, collation or production SQL
compatibility. PostgreSQL is not a supported Flarum 1.8 backend.

## Exact-source audit

The downloaded core is under
[`reference/core-1.8.17/flarum-core-1fd8e3636ed9fd8a9750faca2f20e4b7180ced9e`](../reference/core-1.8.17/flarum-core-1fd8e3636ed9fd8a9750faca2f20e4b7180ced9e/).
The following paths are relative to that directory:

| Contract | Verified source | Result |
| --- | --- | --- |
| Dependencies | `composer.json:38-88` | Illuminate ^8.0, PSR server handler ^1.0, Diactoros ^2.4.1 or ^3.0.0, Symfony Console ^5.2.2. |
| PSR API routes | `src/Extend/Routes.php:32-53,178-200`; `src/Http/RouteHandlerFactory.php:34-42,72-84` | Handler classes implementing `RequestHandlerInterface` are supported directly. Keep all 31 existing custom JSON routes; no conversion to 2.x resources or JSON:API controllers is required. |
| Actor retrieval | `src/Http/RequestUtil.php:17-35` | `getActor` uses `actorReference`; tests must use `RequestUtil::withActor`, not only an `actor` attribute. |
| User serialization | `src/User/User.php:319-335`; `src/Api/Serializer/BasicUserSerializer.php:49-50` | `avatar_url` and `display_name` are the correct accessors. Keep them, including avatar URL expansion and the configured display-name driver; do not replace with raw avatar paths or username. |
| Visibility | `src/Database/ScopeVisibilityTrait.php:41` | `User::whereVisibleTo($actor)` is supported; keep visibility and `xnChat.use` checks. |
| Friend QR server URL | `src/Http/UrlGenerator.php:58-60`; `src/Http/RouteCollectionUrlGenerator.php:68` | `to('api')->base()` is supported. |
| Console cleanup | `src/Extend/Console.php:27-55`; `src/Console/ConsoleServiceProvider.php:82-88`; `src/Console/AbstractCommand.php:32-43` | Register `CleanupCommand` and schedule its class using the documented 1.8 extender contract. Existing `fire()` implementation is valid. |
| Database injection | `src/Database/DatabaseServiceProvider.php:51-58` | `ConnectionInterface` is registered by core. |
| Permission migration | `src/Database/Migration.php:174-210`; `src/Group/Group.php` | `Migration::addPermissions(['xnChat.use' => Group::MEMBER_ID])` remains valid, idempotent on up, and reversible. |
| Supported DB | `src/Install/DatabaseConfig.php:45-62` | Core selects InnoDB and rejects drivers other than mysql (MySQL/MariaDB). |

Additional Illuminate **v8.83.27** reference source is under
[`reference/illuminate-8.83.27`](../reference/illuminate-8.83.27/):

- `database/database-8.83.27/Query/Builder.php:699-720,970-1024` explicitly
  supports associative-array predicates, nested Closure/arrow-function
  predicates, `whereIn` subquery builders and Arrayable collections, and
  `whereNotIn`. Existing `whereNull`, `whereNotNull`, `whereRaw`, `orderByDesc`,
  `lockForUpdate`, `updateOrInsert`, aggregate and insert/update/delete methods
  are available in that class. No newer `whereNot`/`whereAny` API is needed.
- `collections/collections-8.83.27/Collection.php` supplies `map`, `filter`,
  `pluck`, `unique`, `values`, `all` and `count`; the existing query results and
  `Illuminate\Support\Collection` return type are valid on Laravel 8.
- `container/container-8.83.27/Container.php:1022-1047` catches a failed class
  resolution and uses an available default. A non-instantiable optional
  `?Closure $permission = null` therefore resolves to null, rather than
  requiring a Closure binding. Existing test permission hooks are retained;
  null uses Flarum's real `User::can('xnChat.use')` authorization.
- `console/console-8.83.27/Scheduling/Schedule.php:120-132` accepts command
  classes and resolves their names. The five-minute non-overlapping cleanup
  schedule is retained. Configure the forum's normal `php flarum schedule:run`
  cron; registration alone does not execute cleanup.

## Changes made

- Pin core to `1.8.17`, lower the backend PHP constraint from ^8.3 to **^8.1**,
  and use PHPUnit **^10.5** instead of 11/12.
- Pass `CleanupCommand::class` to `Extend\Console::schedule` as documented by
  core 1.8 (Laravel 8 also accepted the old command-name string).
- Explain why the two optional permission Closure constructors are safe under
  Illuminate 8 instead of changing their authorization behavior.
- Add [`tests/BackendCompatibilityTest.php`](../tests/BackendCompatibilityTest.php)
  for dependency injection, the real core route factory and guest handling,
  and idempotent/reversible member permission migration.
- Keep all six existing migration names/schema contracts and all original
  backend functionality: encrypted text, preview/original images, direct and
  group conversations, direct and group call signaling, friends and QR codes.
  No original-project files were changed by this backend adaptation.

## Validation status and required runtime acceptance

**Source review is not a passing runtime test.** At the time this backend
adaptation was written, no PHP executable or Composer-installed vendor tree
was available, so **PHP lint, Composer dependency installation/resolution and
PHPUnit have not passed or been run**. The compatibility tests are added, not
claimed successful. There is no running Flarum/MySQL forum here, so installation,
six migration up/down cycles on MySQL, authenticated HTTP flows, scheduled
cleanup, concurrent first-wins/quotas, browser end-to-end chat, images, friends,
direct calls and group calls have **not passed** either. If later validation is
performed, record its exact command/runtime/results separately; do not infer it
from frontend builds or source inspection.

On a staging Flarum 1.8.17 forum with PHP 8.1+ and required extensions:

```sh
composer install
composer test
# In the forum root after adding this package and enabling xn-chat:
php flarum migrate
php flarum cache:clear
php flarum xn-chat:cleanup
php flarum schedule:list
php flarum schedule:run
```

`pdo_sqlite` is additionally needed to execute SQLite tests rather than skip
them. Retain a real MySQL/MariaDB InnoDB staging acceptance run: enable/disable
and upgrade the extension, verify member permission defaults and revoked access,
exercise all HTTP routes with session/token authentication and CSRF protection,
confirm TTL/ACK/attachment deletion, and race simultaneous accepts/sends across
workers. Back up the forum before testing destructive migration rollback.
