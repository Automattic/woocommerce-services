# Agent Instructions

## Product Scope
- CRITICAL: This repository is now Woo Tax-first; active maintenance and new development focus on tax functionality.
- CRITICAL: Shipping functionality is deprecated for new installs.
- CRITICAL: Shipping label purchase functionality remains supported only for grandfathered installs that purchased at least one label before deprecation.
- CRITICAL: Live rates remain supported only for grandfathered accounts.
- MUST NOT introduce new shipping product surface area for non-grandfathered installs.

## Project Layout
- PHP plugin bootstrap: `woocommerce-services.php`
- PHP classes: `classes/` and `src/`
- JS client code: `client/`
- Build artifacts: `dist/`
- Tests: `tests/`

## Package Managers
- Node/npm: `npm install`, `npm run dist`, `npm run test-client`, `npm run eslint`
- Composer: `composer install`, `composer test`, `composer check-all` (PHPCS — see Linting)

## Runtime Compatibility
- CRITICAL: Always run `source ~/.nvm/nvm.sh && nvm use` before any command that invokes Node (e.g., `npm install`, `npm run`, `git push` — the pre-push hook runs `npm test`). Without this, tests will fail with Node version incompatibilities.
- The pinned runtime is `.nvmrc` (`24.21.0`). Run installation, lint, builds and tests on that runtime.
- The e2e stack installs with everything else and runs on the `.nvmrc` runtime. Two things make that possible, and both are easy to undo by accident: `@automattic/puppeteer-utils` is replaced through `overrides` by a prebuilt copy in `tests/e2e/vendor/puppeteer-utils/` (upstream is a git dependency whose postinstall builds itself with unpinned babel and fails on Node 12+), and `.npmrc` sets `legacy-peer-deps` because legacy packages still declare older peer ranges while the suite runs Jest 30 and Puppeteer 25. Do not move these packages into a nested `package.json`: `@woocommerce/e2e-environment` finds the project root by splitting its own install path on `node_modules`, so `wc-e2e` only works when it is installed at the repository root.
- The `wp-calypso` submodule has been removed. The ~90 modules that were actually reachable from it are vendored under `client/calypso/`, `assets/stylesheets/shared/`, `tasks/babel/` and `tasks/eslint/`; see `client/calypso/README.md`. Jest resolves modules in the same order webpack does (`client/calypso-stubs/` before `client/calypso/`), so tests exercise the code that ships.
- MUST NOT perform incidental Node/toolchain upgrades while making feature or bugfix changes.
- Styles compile with dart-sass and PostCSS 8 through webpack 5. No OpenSSL legacy-provider flag is needed.
- Puppeteer tests use `NODE_OPTIONS=--experimental-vm-modules` for Puppeteer 25's ESM dependencies. `npm run test:e2e-tooling` checks the browser helpers without a WordPress server. Install the browser first with `npx puppeteer browsers install chrome`.

## Common Commands
```bash
npm install
composer install
npm run dist
npm run test-client
npm run eslint
composer test          # PHPUnit; auto-checks the test env and repairs only what's broken
composer test:setup    # one-shot: bring up the Dockerized DB + install WP/WC test deps
composer check-all     # PHPCS (see Linting below)
npm run env:start && npm run test:e2e-playwright:local   # Playwright E2E (see below)
```

### Playwright E2E suite (`tests/e2e-playwright/`)
- A QIT custom E2E test package covering smoke, the automated-taxes setting, and tax at cart and checkout. It runs on the weekly Cron QIT workflow and on the Manual Test Runner (`Custom Plugin E2E (tests/e2e-playwright)`), not per PR. See `tests/e2e-playwright/README.md`.
- It is a separate npm package with its own committed `package-lock.json`. Do not move its dependencies to the root `package.json`. wp-env runs through `npx` (`npm run env:*`), so it adds nothing to `npm-shrinkwrap.json`.
- TaxJar and the WordPress.com connection are stubbed by the test-only plugin in `tests/e2e-playwright/support/wc-services-e2e-tax-stub/`. When the tax path calls a new Connect server endpoint, add it to the stub; the armed stub fails any endpoint it does not know.
- It does not replace the legacy Puppeteer suite in `tests/e2e/`, which still covers the grandfathered shipping-label flow.

### PHPUnit test environment
- `composer test` is the single entry point. It runs `tests/bin/run-tests.sh`, which
  health-checks the environment (`tests/bin/check-test-env.sh`) and repairs only the
  components that fail their probe before running PHPUnit. No manual setup step is needed
  on a healthy machine.
- Output format: `composer test` uses PHPUnit's compact progress output when its stdout is
  captured (CI logs, pre-commit hooks, AI agents) and the readable `--testdox` format at an
  interactive terminal. Force it either way with `TESTDOX=1` / `TESTDOX=0` (e.g.
  `TESTDOX=1 composer test`).
- The test DB is a throwaway MariaDB container defined in `tests/docker-compose.yml`
  (published on `127.0.0.1:4416`; credentials in `tests/test.env`). Docker is required.
  A local mysql client is not: `mysql` and `mysqladmin` always run inside the DB container,
  and a host client is never used.
- `composer test:setup` installs/repairs every missing component; for a full rebuild that
  also wipes the DB volume run `bash tests/bin/install-wc-tests.sh --force`.
- WP/WC are installed under the system temp dir (honors `TMPDIR`), or on macOS under
  `${XDG_CACHE_HOME:-~/.cache}/wc-test-env/`, where macOS does not delete them. They are
  shared with the other WooCommerce extensions' suites on the machine. A lock in `tests/bin/shared-trees.sh`
  coordinates changes to them, so several plugins can run their suites at the same time.
  Each run writes this checkout's own `tests/.wp-tests-config.php` (gitignored), which the
  bootstrap loads through `WP_TESTS_CONFIG_FILE_PATH`, so a run never uses another
  plugin's DB. `vendor/bin/phpunit` by hand reads that file, but it uses the trees in the
  system temp dir. On macOS, or after a pinned run, first export `WC_DEVELOP_DIR`,
  `WP_CORE_DIR` and `WP_TESTS_DIR` with the `WC`, `WP` and `WP tests` paths `composer test`
  prints in its `==> Running PHPUnit` line. Without them, a hand run on macOS uses the old
  trees in the temp dir, or, when macOS has deleted them, prints `Could not determine test
  root directory` and exits 0 without running a test. With them, in a checkout where
  `composer test` never ran, the file is missing and a hand run stops and says so (outside
  CI, which uses the shared file).
- To run a second checkout of this plugin at the same time, override the compose name and
  ports: `WC_TEST_COMPOSE_PROJECT=wcservices_test2 WC_TEST_DB_PORT=4417
  WC_TEST_ADMINER_PORT=8063 composer test`. Without them, a second run on the same DB
  stops with exit code 75 while the first one runs (`WC_TEST_DB_WAIT=1` waits instead).
- `bash tests/bin/run-tests.sh --prune` lists the shared trees, and `--prune --go` deletes
  the ones no run used for more than 30 days. On macOS it looks only in
  `${XDG_CACHE_HOME:-~/.cache}/wc-test-env/`: delete the trees older versions left in
  `$TMPDIR` by hand.
- PHPUnit needs no Node. The installer does not build WooCommerce's JS, so the plugin's
  pinned Node (`.nvmrc` = 24.21.0) does not matter for `composer test`.
- By default the installer clones the **latest** WooCommerce release, whereas CI tests
  the 3 latest WC minors — so a local `composer test` can run against a different WC than
  the merge gate. To test a specific version, pin it: `WC_VERSION=9.4.0 composer test`
  (`EXPECTED_WP_VERSION` pins WordPress the same way). A pinned version gets its own trees
  under `wc-test-trees/` in the tree folder above, so the default trees are left alone.
- The test-env scripts in `tests/bin/` (`run-tests.sh`, `check-test-env.sh`,
  `install-wc-tests.sh`, `test-config.sh`, `shared-trees.sh`) are vendored copies of the
  canonical scripts in `woocommerce/escargot-dev-environment` (`tools/phpunit-test-env/`),
  pinned by `tests/bin/test-env.sha256`. Do not edit them here: the
  `Test-env scripts identity` workflow fails on any local change. Change them upstream and
  copy the new version in with `manifest.sh vendor`. `tests/bin/local-files.txt` names this
  plugin's own files in `tests/bin/`, so that workflow does not warn about them.

## Linting (PHPCS) — split by concern
The PHPCS ruleset is split into concern-specific files, all importing `.phpcs.common.xml` (shared file/exclude/arg/config). Run `check-all` (the `phpcs.xml.dist` aggregator) before pushing, or a single scope while iterating:
```bash
composer run check-all          # Aggregator (phpcs.xml.dist): runs security + identity + php together
composer run check-php          # Generic PHP rules only (WC-Core + WP-Core/Extra/Docs, minus security & i18n)
composer run check-php:fix      # Auto-fix for the check-php scope
composer run check-security     # Security sniffs (escaping, sanitization, nonces, eval)
composer run check-identity     # Plugin identity: text_domain (i18n) + global prefix whitelist
```
The husky pre-commit hook (`bin/wc-phpcbf.sh` via lint-staged) auto-fixes staged PHP using the same `phpcs.xml.dist` aggregator, so pre-commit fixes stay aligned with `check-all`.

## Shell Script Portability (GNU vs BSD)
The test-env scripts (`tests/bin/*.sh`) and hook helpers (`bin/*.sh`) run on Linux/CI (GNU userland) **and** on contributors' machines (stock macOS ships BSD `grep`/`sed`). CI is GNU-only, so BSD-only breakage never shows up in the merge gate — keep both in mind when editing any shell script:
- Use POSIX character classes, not GNU regex shorthands: `[[:space:]]` / `[[:digit:]]` / `[[:alnum:]]` instead of `\s` / `\d` / `\w`. BSD `grep -E`/`sed -E` treat `\s` as a literal `s`, so patterns silently stop matching — this once caused a full-reinstall misfire in a test-env probe.
- `sed -i` is not portable: GNU is `sed -i`, BSD needs a backup suffix (`sed -i .bak`). Branch on `[[ "$(uname -s)" == 'Darwin' ]]` and remove the `.bak` afterward.
- Prefer ERE (`grep -E` / `sed -E`) with POSIX quantifiers; avoid GNU-only escapes like `\+`, `\?`, `\|` in BRE. When a script carries regex, test it on macOS or reason through the BSD case before merging.

## Key Conventions
- Base new behavior on tax-only mode rules and existing shipping eligibility checks.
- Keep shipping logic gated by eligibility; preserve grandfathered behavior.
- Keep changes in source files; do not hand-edit generated build outputs in `dist/`.
- Follow existing WordPress/WooCommerce coding standards and linting rules in this repository.
- Plugin Check runs on the built package through `.github/workflows/plugin_check.yml`. Any finding fails CI unless its code is listed in `.github/plugin-check-ignored-codes.txt`. Fix the finding, suppress it at the line with `phpcs:ignore`, or add the code there with a reason - the file covers the whole plugin, so prefer the first two.

## Fix Problems at the Right Layer

We solve each problem at the right layer of the stack, working upstream: extension or service, then WooCommerce core, then WordPress core. An extension that needs a workaround is a WooCommerce core gap.

- Before working around WooCommerce or WordPress behavior (overriding a core template, re-implementing a core function, undoing core output through hooks or JS), check whether the fix belongs upstream. If it does, say so in the PR description and link the upstream issue or PR; open one if none exists.
- Fixing upstream means a PR to `woocommerce/woocommerce` or WordPress core, never editing core or `vendor/` files in place.
- Ship a workaround here only when merchants cannot wait for the upstream release. Keep it small and guarded, and leave a comment next to it that links the upstream issue and states when it can be removed (for example, the minimum WooCommerce version that includes the fix).

## Backward Compatibility

Any change to a **public or externally exposed** class, interface, function, or method signature is **high-risk** and **must state its backward-compatibility impact in the PR description** - regardless of which namespace the symbol lives in. The `WC_Connect_*` classes live in the global namespace and are referenced by third-party code; treat all of them as externally exposed. Newer code under `Automattic\WCServices\*` is not automatically safe either: a modern namespace is a code-organization choice, not a privacy guarantee, and anything reachable from outside can already have consumers.

Treat a symbol as **externally exposed** when it is implemented or consumed outside this repository - by other plugins, themes, or site snippets - even if it looks internal. When in doubt, assume it is exposed and state the BC impact.

**Adding a method to an interface that external code can implement must be flagged explicitly.** It is a backward-incompatible change: existing implementers fatal on load because they no longer satisfy the contract. Likewise, **removing a required method from an interface is breaking** for existing implementers (they carry a now-dead method, which static analysis such as PHPStan will flag). Prefer a non-breaking alternative: add the method to the concrete class rather than the interface, introduce a separate new interface, or supply a default implementation via an abstract base class.

**Deprecate, don't rename.** For existing public symbols (classes, interfaces, methods, constants, hooks), never rename or remove them in place. Mark the old symbol `@deprecated`, introduce the replacement alongside it, and keep both working through a deprecation window so external consumers have time to migrate.

> This rule exists because WooCommerce 10.9.0 was reverted on WP Cloud: a required method added to a published interface fataled every older WooCommerce Stripe Gateway version that implemented it. The same failure mode applies to any contract this plugin publishes.

Deprecation also cuts the other way here: because shipping is compatibility-only for grandfathered installs, removing or narrowing an existing shipping surface is a BC change for those stores, not cleanup. See Product Scope.

### The compatibility surface is wider than PHP signatures

WordPress exposes more contracts than class and function signatures. The following are equally binding: a change to any of them is **high-risk** and requires the same backward-compatibility impact statement in the PR description.

**Hooks and filters are public contracts.** Every `do_action` and `apply_filters` call is an interface that third-party callbacks depend on, including this plugin's `wc_connect_*`, `wc_services_*`, `wcservices_*`, and `wcship_*` hooks. Removing a hook, renaming it, or removing/reordering its arguments breaks every attached callback. Changing *when* or *whether* a hook fires can break consumers that depend on its timing. Additive is the safe path: append new arguments at the end, never remove or reorder existing ones. To retire a hook, fire it through `do_action_deprecated()` / `apply_filters_deprecated()` for a deprecation window instead of deleting it.

**Never trust data that flows through hooks.** Keep hook callback parameters untyped and validate or coerce the value before passing it to strictly typed code, since any callback can receive a value another one produced. And when firing a filter, validate the final return value before using it, since any callback in the chain can return the wrong thing.

**Overridable classes are contracts too, including which internal methods get called.** Third-party code extends the global `WC_Connect_*` classes (the abstract `WC_REST_Connect_Base_Controller` exists to be subclassed) and overrides individual methods, so the public and protected methods of any non-`final` class are contracts: changing their signatures or removing them breaks subclasses. Adding a fast path or skip that avoids calling an overridable method silently disables those overrides even though no signature changed: the override simply stops running. When optimizing such a class, ensure overridable methods are still invoked on every code path, or treat the change as breaking.

**Registered script and style handles are public contracts.** Third-party code enqueues this plugin's handles, lists them as dependencies, or dequeues them by name - including handles that were only ever registered incidentally. Renaming or removing a handle breaks those consumers. To rename with a compatibility window, register the legacy handle as an alias that depends on the new handle (the same pattern WordPress core uses for `jquery` → `jquery-core`); do not register the same file under both handles, or pages with mixed consumers will load it twice.

**Do not assume global state.** Tax calculation is reachable from the cart and checkout, the Store API, the REST API, cron, WP-CLI, and webhooks, and not all of those set the globals a front-end request does (`$post`, `$wp_query`, an initialized session or cart). A newly introduced read of a global, or of `WC()->...` state, in a path reachable outside a standard request is a fatal or a silent misbehavior in the contexts that do not set it - REST order updates are a repeat offender in this repo. Guard the exact dependency explicitly: use `function_exists`/`class_exists` for symbols, `isset` for variables, `did_action` for lifecycle state, and verify that `WC()` and the required component are initialized before dereferencing `WC()->...`.

**Do not assume single-site.** Multisite changes where data lives: site-scoped vs network-scoped options (`get_option` vs `get_site_option`), per-site tables, user roles and capabilities, and upload paths all differ. This plugin's settings, service schemas, and connection state are site-scoped, so a network-activated install holds one set per site. A change that reads or writes site state must state in its PR whether it behaves correctly under multisite - and if it was not tested there, say so explicitly.

**Do not assume install layout.** WordPress could be configured to run in a subdirectory, with relocated `wp-content`, and behind reverse proxies. Never build paths or URLs by concatenation from the domain root; derive them (`plugins_url()`, `plugin_dir_path()`, `wp_upload_dir()`, and mind the `home_url()` vs `site_url()` distinction). This matters for `dist/` asset URLs and for any store URL sent to the Connect server. A path that works on a root install and breaks elsewhere is a compatibility bug, not an edge case.

### Before changing any public or externally exposed surface (agent checklist)

1. Identify the contract you are touching: signature, hook, global/scope expectation, site topology, or install layout.
2. Assume unseen consumers. You cannot enumerate third-party code; if the surface is reachable from outside this plugin, someone consumes it.
3. Prefer the additive path (new optional method, appended hook argument, new symbol + deprecation) over changing what exists.
4. State the impact in the PR description: what changed, who could consume it, and why it is safe or what the deprecation path is.
5. If you cannot establish the impact, stop and flag it to the user as needing review.

## Architecture Notes
- `has_only_tax_functionality()` and `should_load_shipping_features()` in `woocommerce-services.php` are core gates for tax-only vs shipping-enabled behavior.
- Shipping behavior must remain compatibility-only for eligible legacy stores.
- Tax behavior is the primary development path.

## Common Pitfalls
- Accidentally enabling shipping UI/features for non-grandfathered stores.
- Regressing legacy label purchase support for eligible installs.
- Treating shipping migrations as feature expansion instead of compatibility maintenance.

## Local Skills
- Use `create-pr` for PR preparation workflows. See `.agents/skills/create-pr/SKILL.md`.
- Use `write-changelog` for changelog entry workflows. See `.agents/skills/write-changelog/SKILL.md`.
