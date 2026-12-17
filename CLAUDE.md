# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project

Cene živil (https://www.cene-zivil.si/) compares grocery prices across Slovenian retailers (DM, Hofer, Lidl, Mercator, Spar, Tuš). Built on Symfony 7.4 LTS and Doctrine ORM 3 / DBAL 4 (PHP >= 8.4; production runs 8.5), with a Webpack Encore 7, Tailwind 4 frontend. User-facing text, routes and meta content are in Slovenian.

## Commands

```sh
composer install && npm install

# Frontend assets (Webpack Encore). public/build/ is not committed: deploy.sh builds it on the server
# (Node 22.18+) into public/build-next and swaps it in. The page tests need a build too.
npm run dev | npm run watch | npm run build
npm test   # JavaScript unit tests (node:test, tests/js)

# Database
php bin/console doctrine:migrations:diff        # generate a migration after changing entity mapping attributes
php bin/console doctrine:migrations:migrate     # deploy.sh adds --no-interaction --allow-no-migration

# Local server
symfony server:start

# Scheduler and sync worker (replaces cron in production; systemd unit in deploy/cene-zivil-scheduler.service)
php bin/console debug:scheduler                            # list scheduled tasks and their next run
php bin/console messenger:consume scheduler_default async  # run the worker (async = queued sync batches)

# Data sync (started nightly by src/Scheduler/Schedule.php)
php bin/console app:sync {dm|hofer|lidl|mercator|spar|tus}  # start a run; the worker processes its batches
php bin/console app:check:products        # re-checks 10 stale products per run for 404s or price changes
php bin/console app:handle:promotions     # resets price to regularPrice after promotionEndsDate passes
php bin/console app:queue:image [all]     # pulls EANs out of product images with Gemini (Spar only)
php bin/console app:sitemap
php bin/console app:json-output | app:json-output-spar   # export to var/dump/gtin-dump/

# Dev and test only (tests/Seed): fill an EMPTY database with products and price history
php bin/console app:seed
```

```sh
composer test      # PHPUnit (needs MariaDB; DATABASE_URL in .env.test, override in .env.test.local)
composer phpstan   # level 5, existing issues in phpstan-baseline.neon
composer cs-fix    # PHP-CS-Fixer @Symfony
composer ci        # validate + lint + cs + phpstan + test, as CI runs them
bin/check-production   # after a push to master: waits for the deploy, then checks the live pages and built assets
```

Test layout: `tests/Unit` (helpers, entities, shop parsing against `tests/Fixtures/shops/*`, never the network), `tests/Functional` (controller via WebTestCase), `tests/Integration` (sync runs driven batch by batch with `tests/Support/FakeShopSync`, commands, the schedule). DAMADoctrineTestBundle rolls back each test's transaction. `tests/Support/ProductFactory` creates products; use `backdate()` for `created_at`/`updated_at`, since Gedmo overwrites them on flush. The `async` transport is `in-memory://` in tests; read queued messages with `getSent()`, because `get()` hides delayed ones. A service can only be replaced in the test container before it is first used. Functional tests need `public/build` (run `npm run build` first); in CI the frontend job builds it and the PHP job downloads it as an artifact.

**Seed data for screenshots:** run `app:seed` only when a change needs screenshots of pages that show products and the database has no products yet. Backend-only changes, and databases that already have products, skip it. It refuses to run when the `product` table has any rows and has no wipe mode, so point it at a fresh, migrated database of your own. Never reuse `tests/Fixtures/shops/*` for seed data: those are parser edge cases.

## Architecture

**Data flow:** a shop service (`src/Service/*Service.php`, extends `AbstractShopService`) fetches a retailer's API or HTML and normalizes each product into a plain array. A sync run (`src/Sync`, see Commands below) passes those arrays batch by batch to `ProductUpdater::updateProducts()`, which upserts `Product` rows and adds a `ProductPriceHistory` row whenever the price fields change. `IndexController` renders search results from `ProductRepository::findByTerms()`.

**Normalized item array.** Every service must return items with these keys: `source`, `productId`, `title`, `url`, `price`, `regularPrice`, `discount`, `unit`, `unitPrice`, `unitQuantity`, and optionally `ean`, `eanImage` and `promotionEndsDate`. Use `AbstractShopService::unitPriceCalculation()` to normalize units to `kg` / `l` / `m` / `kos` and `getDiscount()` to compute discounts.

**Commands:**
- `AbstractCommand`: subclasses implement `executeCommand()`, not `execute()`. It adds locking through `$mode` (`MODE_SINGULAR` by default, which exits if another instance is running), timing and memory output, and logs uncaught exceptions as critical. In the `dev` environment it calls `dd()` on exceptions.
- Most commands set their name with `#[AsCommand(name: ...)]`, including `SitemapCommand`, which extends `AbstractCommand`. `CheckProducts`, `HandlePromotionCommand` and `QueueImageCommand` call `$this->setName(...)` in the constructor, before `parent::__construct()`. Symfony 7 ignores `protected static $defaultName`.
- **Sync runs (`src/Sync`):** a `ShopSync` per shop (`src/Sync/Shop`) fetches one batch per cursor: a page (Lidl, Hofer) or a category (Mercator, DM, Spar, Tuš sub-categories), via `SyncBatch::fromPage()` / `fromList()`. A cursor past the end returns an empty last batch. `StartSync` (scheduled nightly, or `app:sync <shop>`) creates a `SyncRun` row, supersedes the shop's unfinished run and queues `SyncBatchMessage` cursor 0 on the `async` transport (Doctrine, `messenger_messages`). `SyncBatchHandler` stores the batch through `ProductUpdater::updateProducts()` and queues the next cursor after `DELAY_MS`. A batch whose fetch or store fails is retried after a minute, after `MAX_ATTEMPTS` it is skipped and logged, and `MAX_CONSECUTIVE_SKIPS` skipped batches in a row abort the run (the shop is down). A store failure that closed the entity manager is rethrown by `ProductUpdater` and the handler resets the manager. The last batch completes the run and soft-deletes the shop's products not updated for `getDeleteProductsOlderThanDays()` days (null never does), but only if no batch was skipped. A run that doesn't see its whole catalog (a batch skipped, superseded, aborted, or broken by a crash) deletes nothing, and a run that completes without fetching any products logs an error and deletes nothing. Shop HTTP requests in `AbstractShopService` have connect and idle timeouts, so a hung shop cannot block the single worker. Batches of a run that is no longer `running` are dropped.
- `ProductUpdater::updateProducts()` clears the entity manager, so re-fetch entities loaded before it.
- **Scheduling:** `src/Scheduler/Schedule.php` (Symfony Scheduler) holds the production schedule as cron expressions: `StartSync` per shop, and `RunScheduledCommand` for console commands, which `RunScheduledCommandHandler` runs as a fresh `php bin/console <command>` process (never in-process: `AbstractCommand` doesn't release its lock after an exception, and the worker is long-lived). One systemd worker consumes `scheduler_default async` and handles one message at a time; `deploy.sh` restarts it with `messenger:stop-workers`. A failed or timed-out command is logged as an error. The bus has the `doctrine_ping_connection` middleware, because handlers run inside the long-lived worker.
- **Error alerts:** in prod, log records at error level and above go to Discord (`DISCORD_WEBHOOK_URL` in `.env.local`) through `filter` → `deduplication` (1 hour) → `App\Logger\DiscordWebhookHandler` in `config/packages/monolog.yaml`. The handler sends one message per request or command and skips 4xx HTTP exceptions. Deduplication compares only a message's first line, so put variable detail on later lines.
- `CheckProducts` finds the service dynamically with `$this->{$product->getSource().'Service'}`, so each service property name must match the source constant (`dmService`, `tusService`, …). Throwing `NotFoundHttpException` from `getProductData()` soft-deletes the product.

**Entities and conventions:**
- Doctrine mapping, Gedmo behaviours and routes use **PHP attributes** (`#[ORM\...]`, `#[Gedmo\...]`, `#[Route]` from `Symfony\Component\Routing\Attribute`). `doctrine/annotations` is no longer installed.
- Gedmo listeners are registered in `config/services.yaml` with one `doctrine.event_listener` tag per event (DoctrineBundle 3 dropped `doctrine.event_subscriber`).
- Shared traits are in `src/Entity/Traits` (`Id`, `Timestampable`, `GedmoSoftDeletable`). The Gedmo SoftDeleteable listener turns `remove()` into setting `deletedAt`, but no soft-delete filter is configured, so queries exclude deleted products explicitly (`p.deletedAt IS NULL`). Products are restored by setting `deletedAt = null` during sync.
- `Product` is unique on `(productId, source)`. Sources are the `Product::SOURCE_*` constants. `Product::SOURCES` maps them to display names and drives the source filter on the homepage.
- `Product.ean` holds one or more EANs as a comma-wrapped string (`,123,456,`). Use `AbstractShopService::parseEan()` to build it. Search relies on this format by matching `%,term,%`.
- Prices are `decimal(20,6)`. Compare them with `ProductUpdater::normalizePrice()`.
- Products that have an `eanImage` but no EAN are added to `CommandQueueImage` for `app:queue:image`. `GeminiApi` falls back through a list of models and caches the one currently in use.

**Frontend:** one entry point, `assets/app.js`, which starts the modules in `assets/js/`. `workspace.js` keeps the store and discount filters and the sort in the URL, fetches `/rezultati` (`IndexController::results()`), swaps `#results` in place and copies each `[data-count]` text into the page. `sort-menu.js`, `price-history.js` (Chart.js, loaded on first open; data from `/chart/{productId}`) and `scanner.js` (html5-qrcode, loaded on first open; `ean.js` validates EAN-8/13) drive the three `<dialog>`s in `templates/index/`. Sort orders are `App\Entity\ProductSort`. Per-store counts come from `ProductRepository::countBySource()`, a grouped query that ignores the store filter. Tailwind only scans `templates/`, `assets/app.js` and `assets/js/` (`@source` in `assets/styles/app.css`): add an `@source` if classes come from somewhere else. Mobile layout is `max-width: 650px` (the `wide` breakpoint). Stimulus is not installed. `webpack.config.js` is an ES module (`"type": "module"`), and Encore 7 only minifies CSS because `configureCssMinimizerPlugin()` sets lightningcss explicitly. Templates are in `templates/`: `index.html.twig` is the search workspace, and the legal and error pages extend `content.html.twig`. `package.json` `overrides` gives `renderkid` (Encore → `pretty-error`, used only to print config errors) `css-select` ^7, because its own `css-select` ^4 pulls in a `css-what` that `npm audit` flags; remove the override only when `renderkid` itself depends on `css-select` 7 or later.

**Database:** production and tests use MariaDB 11.3 (see the README). Configure `DATABASE_URL` in `.env.local`. `GEMINI_API_KEY` is required for the image queue.
