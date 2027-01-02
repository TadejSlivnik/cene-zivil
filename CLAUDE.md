# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project

Cene živil (https://www.cene-zivil.si/) compares grocery prices across Slovenian retailers (DM, Hofer, Lidl, Mercator, Spar, Tuš). Symfony 7.4 LTS, Doctrine ORM 3 / DBAL 4, PHP >= 8.4 (production runs 8.5), MariaDB 11.3 in production and tests, Webpack Encore 7 with Tailwind 4 (Node 22.18+). User-facing text, routes and meta content are in Slovenian.

## Commands

```sh
composer install && npm install
symfony server:start
npm run dev | npm run watch | npm run build     # public/build/ is not committed

php bin/console doctrine:migrations:diff        # after changing entity mapping attributes
php bin/console doctrine:migrations:migrate

php bin/console debug:scheduler                            # scheduled tasks and their next run
php bin/console app:sync {dm|hofer|lidl|mercator|spar|tus} # start a sync run; the worker processes its batches
php bin/console messenger:consume scheduler_default async  # the worker

composer test                                   # PHPUnit
composer test -- --filter testName              # one test; or pass a file path
npm test                                        # JavaScript unit tests (tests/js)
composer phpstan                                # level 5, existing issues in phpstan-baseline.neon
composer cs-fix                                 # PHP-CS-Fixer @Symfony
composer ci                                     # every PHP check CI runs
```

## Deployment

A push to `master` deploys to production: a webhook runs `deploy.sh`, which migrates the database, builds the assets on the server and restarts the worker (`deploy/cene-zivil-scheduler.service`). After a push, run `bin/check-production`: it waits for the deploy, then checks the live pages and assets.

## Tests

- `tests/Unit` never uses the network: shop parsing runs against `tests/Fixtures/shops/*`. `tests/Functional` covers the controller, `tests/Integration` the sync runs (`tests/Support/FakeShopSync`), commands and schedule.
- The database settings are in `.env.test`. `doctrine.yaml` appends `_test` and the `TEST_TOKEN` environment variable to the database name: with `TEST_TOKEN=_abc` the tests use `cene_zivil_test_abc`. Each test's transaction is rolled back.
- Functional tests need `public/build`: run `npm run build` first.
- Create products with `tests/Support/ProductFactory`, and set `created_at`/`updated_at` with its `backdate()`.
- A service can only be replaced in the test container before it is first used.
- **Seed data:** run `app:seed` (dev and test only) only when a change needs screenshots of pages that show products and the database has none. It needs an empty, migrated database of your own: with `TEST_TOKEN` exported, run `php bin/console --env=test doctrine:database:create --if-not-exists`, then `php bin/console --env=test doctrine:migrations:migrate --no-interaction`, then `php bin/console --env=test app:seed`. Without `--env=test` it fills the database that `.env` names.

## Where things start

| Feature | Starts in |
|---|---|
| Search page and results fragment | `IndexController::search()`, `ProductRepository::findByTerms()`, `templates/index.html.twig` |
| Filters, sort, price history, barcode scanner | `assets/app.js`, one module each in `assets/js/`; dialogs in `templates/index/` |
| Nightly schedule | `src/Scheduler/Schedule.php` |
| Sync run | `StartSyncHandler`, then `SyncBatchHandler` per batch (rules in its docblock) |
| A shop's catalog and parsing | `src/Sync/Shop/*Sync.php` (batches), `src/Service/*Service.php` (parsing) |
| Storing products and price history | `ProductUpdater::updateProducts()` |
| Ended promotions | `HandlePromotionCommand` |
| Error alerts to Discord | `config/packages/monolog.yaml`, `DiscordWebhookHandler` |

## Architecture

- **Data flow:** a shop service normalizes each product into the array described in the `AbstractShopService` docblock. A sync run passes those arrays batch by batch to `ProductUpdater`, which upserts `Product` rows and adds a `ProductPriceHistory` row when the price fields change.
- **One worker** handles scheduled tasks and sync batches, one message at a time, so a slow handler blocks everything else.
- **`AbstractCommand`** adds locking, timing and error logging to a console command. Subclasses implement `executeCommand()`, not `execute()`.
- **Old prices:** a price is old when its product is soft-deleted or, for Lidl and dm, was last seen over 90 days ago (`Product::isOld()`, and `ProductRepository::oldCondition()` in DQL). No Doctrine filter hides old prices, so every query for products to show must leave them out itself. Only a search with `o=1` shows them. `ProductUpdater` must find deleted products too: it restores them.
- **Prices** are `decimal(20,6)`: compare them with `ProductUpdater::normalizePrice()`.
- **Error logs:** Discord deduplication compares only a message's first line, so put variable detail on later lines.

## Deliberate — do not flag in review

- Scheduled commands run in a new process, and their failures are logged, not thrown: `RunScheduledCommandHandler` docblock.
- `SyncBatchHandler` retries and skips failed batches itself instead of leaving it to Messenger: its docblock.
- `package.json` overrides `renderkid`'s `css-select` to ^7, because its own ^4 pulls in a `css-what` that `npm audit` flags. Encore uses `renderkid` only to print config errors. Remove the override only when `renderkid` itself depends on `css-select` 7 or later. (JSON has no comments, so the reasoning is here.)
