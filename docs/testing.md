# Testing PressWOW SEO

Use PHP 8.5, WordPress 7.2, Node 26 and pnpm 12.30.1. Install dependencies with `composer install` and `pnpm install --frozen-lockfile`. Run `./bin/check --full --no-cache` for the complete gate. The plugin uses port 8898 for development and 8899 for tests.

## Test layout

| Tier | Location | Scope |
| --- | --- | --- |
| 1 | `qa/phpunittests/Unit/`, `tests/js/` | Offline PHPUnit and Jest tests for plugin logic, generated registries and editor behavior. |
| 2 | `tests/phpunit/`, `tests/multilingual/` | Real WordPress integration tests for REST permissions, schema, routes, query budgets, lifecycle and language behavior. |
| 3 | `tests/e2e/` | Six Playwright specs cover admin settings, admin workflows, block editing, SEO editing, feeds and public routes. |

The browser suite resets fixtures through the test-only `POST /pwseo-test/v1/reset` route. The shared `tests/e2e/helpers/e2e-fixture.js` guard catches `pageerror` events and failed asset requests.

## Focused checks

Run these commands from the plugin directory. Use the workspace lock for Docker suites so worktrees sharing the same ports run sequentially.

```bash
composer test:unit
pnpm run test:js
composer registry:check
pnpm run build

export PRESSWOW_WP_ENV_LOCK_KEY=presswow-docker
lock=~/projects/presswow/plugins/scripts/with-wp-env-lock
"$lock" composer test:integration
"$lock" composer test:multilingual
"$lock" pnpm run test:e2e
```

`composer coverage:php` runs Xdebug coverage in wp-env. Check the public export with `./bin/sync-public --check`.

## Multilingual Provider Feature Matrix

`composer test:multilingual` runs only `test:multilingual:presswow-multilanguage`. The matrix runner mounts the real `presswow-multilanguage` checkout in an isolated wp-env configuration. Set `PWMLANG_PLUGIN_PATH` to override the detected checkout. The adapter selects `phpunit-multilingual.xml.dist`, which loads `tests/bootstrap-multilingual.php` and runs `tests/multilingual/`.

| Feature / scenario | Shared or provider-specific | PressWOW Multi-Language only |
| --- | --- | --- |
| Provider exclusivity assertion | Shared | Required |
| Language names and flags in settings | Shared | Required |
| Linked schema relationships, locales and localized breadcrumbs | Shared | Required |
| Linked cornerstone assignments and llms.txt alternates | Shared | Required |
| Audit discovery of language homes and translated pages | Shared | Required |
| Integrated mode localizes schema, metadata, breadcrumbs, audit URLs and llms.txt without synthetic siblings | Provider-specific (PressWOW Multi-Language) | Required |
| Off mode leaves former cornerstone siblings untouched | Provider-specific (PressWOW Multi-Language) | Required |
