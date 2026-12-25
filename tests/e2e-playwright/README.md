# WooCommerce Tax E2E suite (Playwright, QIT)

A Playwright suite registered as a QIT custom E2E test package. It runs locally
against wp-env, locally through QIT, and in CI on the weekly Cron QIT workflow and
the Manual Test Runner. It does not run per PR.

This is separate from the legacy Puppeteer suite in `tests/e2e/`, which covers the
shipping-label flow for grandfathered stores and runs through `wc-e2e` from the
repository root.

## Coverage

| Spec | What it checks |
| --- | --- |
| `smoke.spec.ts` | wp-admin and the tax settings screen load with no fatal PHP error; the plugin is active. |
| `settings.spec.ts` | Automated taxes turn off and on through the tax settings screen, and the core tax options they manage are locked while on. |
| `tax.spec.ts` | With automated taxes on, the cart shows the TaxJar rates; the request sent to TaxJar has the store as the origin and the customer as the destination; a classic checkout places an order whose total includes the tax; an unpaid order keeps its tax when a fee is added and deleted on the order screen with no saved rates. |
| `pickup-location.spec.ts` | On the Checkout block, an order picked up at a pickup location in another town is taxed there, a delivery is taxed at the customer, and Recalculate keeps both. |

## How TaxJar is stubbed

`support/wc-services-e2e-tax-stub/` is a test-only WordPress plugin, loaded through
`.wp-env.json` and `qit.json`. It never ships: the release zip is built from the
whitelist in `tasks/release.js`, which does not include `tests/`.

Automated taxes normally need a WordPress.com connection. While armed, the stub
stands in for one:

- it turns on Jetpack offline mode (`jetpack_offline_mode`), so the plugin loads;
- it accepts the terms of service if they are not accepted yet;
- it supplies a sentinel token through `wc_connect_jetpack_access_token`, so
  requests to the Connect server can be signed;
- it answers `taxjar/v2/taxes` with a 6.25% state rate and a 2% city rate for every
  line item, `taxjar/v2/addresses/validate` with the address it was sent, and
  `taxjar/v2/categories` with the plugin's shipped copy of TaxJar's product tax codes;
- it fails every other Connect server request with a `WP_Error`, so nothing leaves
  the site.

It records each TaxJar request it answers, so specs can assert on what the plugin
sent. The stub arms only through its REST route (`POST /arm`), and refuses to arm on
a store with a real WordPress.com connection. If a store is connected after arming,
the stub stops acting on it. The Playwright global teardown disarms it and undoes
the terms acceptance it made; deactivating the stub does the same.

The WordPress Playground preview linked from the "Test the build" comment on pull
requests loads the stub too, from the pull request's commit, and arms it by calling
`wc_services_e2e_tax_stub_arm()` directly (`.github/workflows/test_the_build.yml`).
Renaming the stub's file or that function breaks the preview.

While armed, the stub records every tax rate row inserted, and `/reset` and
`/disarm` delete those rows, and any row whose name starts with `E2E COUNTY`. The
tracking goes by row ID only: a rate you add by hand while the stub is armed is
deleted too, and an existing row the plugin updates in place is not tracked, so it
keeps the stub's rate unless it has that name.

## What a run changes on the store

Run the suite only against wp-env or a disposable QIT site. A run:

- **deletes the store's own tax rates.** Turning automated taxes on, which
  `settings.spec.ts` does, empties the WooCommerce tax rate tables. That is the
  plugin's own behavior, not the stub's; it keeps only a CSV backup, in
  `wp-content/uploads/woocommerce_uploads/taxes/`;
- rewrites the store address and enables taxes and the Check payments gateway
  (`utils/provisioning.ts`);
- overwrites the logged-in admin's billing and shipping address;
- adds a product and two pages (`e2e-tax-cart`, `e2e-tax-checkout`), and places
  orders.

## Running locally

Docker is required. From the repository root:

```bash
source ~/.nvm/nvm.sh && nvm use
composer install
npm run dist                          # the plugin needs its built assets
npm run env:start                     # WordPress, WooCommerce, this plugin and the stub
npm run test:e2e-playwright:install   # one-time: the suite's own deps and Chromium
RESET_E2E_SESSION=1 npm run test:e2e-playwright:local
```

`npm run test:e2e-playwright:local:show` runs it headed. If something else holds
port 8888, add a `.wp-env.override.json` with a different `port`. It is gitignored,
and `bin/resolve-base-url.js` prefers it.

If `env:start` fails:

- **Port 8888 is taken.** The repository's own `docker-compose.yml` (`npm run up`)
  publishes 8888 for the webpack dev server, so stop it or use a different port as
  above.
- **It hangs while getting WordPress.** wp-env clones WordPress from GitHub. If your
  global git config rewrites `https://github.com/` to SSH (`url.git@github.com:.insteadOf`),
  run `GIT_CONFIG_GLOBAL=/dev/null npm run env:start`, or set `core` to a
  wordpress.org zip in `.wp-env.override.json`.
- **The first start fails on a database error.** The database container can still be
  starting up. Run `npm run env:start` again.

The suite is its own npm package with a committed `package-lock.json`. QIT installs
it in place. Do not add its dependencies to the root `package.json`.

## Through QIT

```bash
composer run qit:e2e
```

In CI: **Actions → Manual Test Runner**, with **QIT Tests** set to
`Custom Plugin E2E (tests/e2e-playwright)`.

## Shared utilities

`utils/{paths,wp-login,qit,admin-session,php-errors}.ts` and `fixtures/auth.setup.ts`
are byte-identical to the sibling extension suites (for example
`woocommerce-shipping-australia-post`). Keep them that way, so fixes carry across
repositories.

`bin/resolve-base-url.js` is shared too, but differs in one line: it has no
`'use strict';`. This repository's pre-commit hook runs `eslint --fix`, which
removes it, and the script behaves the same without it. Its comments are kept as
in the sibling repositories (they mention `pnpm` and a `tests` archive rule) so the
rest of the file stays identical. Here the scripts are the root `npm run
test:e2e-playwright:local*`, and `tests/` is kept out of the zip by the whitelist in
`tasks/release.js`. When porting a fix from a sibling repository, compare the rest
of the file.
