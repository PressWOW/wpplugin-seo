# Testing: PressWOW SEO

## Plugin Verification Setup

- `wp-env` ports: dev `8898` (`.wp-env.json`), test `8899` (`.wp-env.test.json`), both mapping the plugin to `wp-content/plugins/presswow-seo`.
- Run plugin PHPUnit gates via `composer test` (executes `qa/phpunittests` unit tests then `.wp-env.test.json` WordPress integration tests), plus `composer qa` (`php -l`, PHPStan level 6 with `treatPhpDocTypesAsCertain: false` covering `uninstall.php`, PHPCS with `WordPress.WP.I18n` text domain `'presswow-seo'`), `npm run build`, `npm run lint` (ESLint `--max-warnings=0` including `jest.config.js`), `npm run test:js` (`jest.config.js` ignores `.worktrees/` and `.wp-env-home/`), `npm run test:e2e`, and `composer release:gate` / `npm run release:gate`.
- Intentional differences:
  - `composer.json` omits `version`; Composer metadata validation uses `--no-check-publish --no-check-lock --no-check-version`.
  - ESLint lists WordPress packages as core externals (`@wordpress/*` externalized by `@wordpress/scripts`). The package has zero production Node dependencies (`npm run audit:prod` and `npm run audit:dev` omit peer dependencies and must report zero findings).
  - Isolated worktrees sharing SEO's `wp-env` ports must export `PRESSWOW_WP_ENV_LOCK_KEY=presswow-seo` before calling `~/projects/presswow/plugins/scripts/with-wp-env-lock`.

## Test Layout and Focused Commands

- Pure unit suite (`qa/phpunittests/Unit`) runs without WordPress (`Console_Update_Client_Test`, `Plugin_Structure_Test`, `Translation_Relationship_Builder_Test`, `Feed_Family_Registry_Test`, `Feed_Settings_Test`, `Feed_Request_Classifier_Test`, `Url_Lifecycle_Planner_Test`, `File_Verification_Test`, `Settings_Repository_Test`):

```bash
composer test:unit -- --filter '(Console_Update_Client|Plugin_Structure)'
composer test:unit -- --filter Translation_Relationship_Builder_Test
```

- Docker-backed integration tests (`tests/phpunit`, executed inside `.wp-env.test.json`, serialized via `~/projects/presswow/plugins/scripts/with-wp-env-lock`) and Playwright suites (`tests/e2e`, plus Jest `tests/js`):

```bash
PRESSWOW_WP_ENV_LOCK_KEY=presswow-seo ~/projects/presswow/plugins/scripts/with-wp-env-lock composer test:integration -- --filter '(PageContextCoverage|ArticleTypeMatrix|RichTypeMatrix|FaqDetailsGraph|SiteEntityPerson|GraphIntegrityEdgeCases|SchemaGraphSmoke|WebPageProvider|PersonProvider|ArticleGraphNode|SchemaPostOutputMatrix|SingularSchemaRequestSnapshotTest)'
PRESSWOW_WP_ENV_LOCK_KEY=presswow-seo ~/projects/presswow/plugins/scripts/with-wp-env-lock composer test:integration -- --filter '(FeedsFeatureIntegration|FeatureLoading|FeatureSettings|SettingsRepository)'
PRESSWOW_WP_ENV_LOCK_KEY=presswow-seo ~/projects/presswow/plugins/scripts/with-wp-env-lock composer test:integration -- --filter '(IndexabilityPolicy|SeoMetaFrontendOutput|PostMetaRestTest|SitemapFeature|SitemapServices|BreadcrumbServiceIntegrationTest|TitleRewriteIntegrationTest|IndexNowFeatureIntegrationTest|UrlFetcherIntegrationTest|AuditRunnerIntegrationTest|FeedAuditRunnerIntegrationTest|AuditChecksEdgeCasesIntegrationTest|DetailsFaqIntegrationTest|AbilitiesAndEntityDataViewsIntegrationTest|UninstallIntegrationTest)'
npm run test:js -- --runTestsByPath tests/js/file-verification.test.js --runInBand
PRESSWOW_WP_ENV_LOCK_KEY=presswow-seo ~/projects/presswow/plugins/scripts/with-wp-env-lock npm run test:e2e -- tests/e2e/features/feeds/feed-controls.spec.js
PRESSWOW_WP_ENV_LOCK_KEY=presswow-seo ~/projects/presswow/plugins/scripts/with-wp-env-lock npm run test:e2e -- tests/e2e/features/public/public-routes.spec.js
```

## Multilingual Provider Environment

- `.wp-env.test.json` maps the plugin and `tests/e2e/mu-plugins/`. `bin/run-multilingual-provider-matrix.sh` builds provider-exclusive configs for `bin/run-multilingual-wp-env-adapter.sh` (`bin/run-wp-env-e2e.sh`) and cleans volumes on exit unless `KEEP_WP_ENV=1`.
- Polylang installs from the WordPress.org ZIP (`composer test:multilingual:polylang`); PressWOW Multi-Language resolves from `PWMLANG_PLUGIN_PATH` (`../multilanguage` locally; pinned commit SHA via `PWMLANG_TEST_REF` + `PW_GITHUB_TOKEN` in CI for `composer test:multilingual:presswow-multilanguage`).
- `PressWOW_Multilanguage_Provider_Test` checks provider helpers, modes, and precedence; `provider-compatibility.spec.js` executes the shared Playwright matrix in both isolated runs; `schema-multilingual.spec.js` adds Polylang regression coverage.

## Multilingual Provider Feature Matrix

| Feature / scenario | Shared or provider-specific | Polylang only | PressWOW Multi-Language only |
| --- | --- | --- | --- |
| Provider exclusivity assertion | Shared | Required | Required |
| Language names and flag-backed settings controls | Shared | Required | Required |
| Linked source and translated schema relationships, language metadata, exact URLs, and locale output | Shared | Required | Required |
| Language-specific breadcrumb homes and labels | Shared | Required | Required |
| Cornerstone linked taxonomy assignment propagation | Shared | Required | Required |
| LLMs.txt alternate translated URLs | Shared | Required | Required |
| Audit discovery for language homes and translated pages | Shared | Required | Required |
| Integrated same-record schema, metadata, and breadcrumb projection without fake siblings | Provider-specific (PressWOW Multi-Language) | Not applicable | Required |
| Integrated audit URL discovery and default-language LLMs.txt projection without artificial alternates | Provider-specific (PressWOW Multi-Language) | Not applicable | Required |
| Off-mode cornerstone assignment leaves former linked siblings untouched | Provider-specific (PressWOW Multi-Language) | Not applicable | Required |

## Coverage, Assets, and Packaging Scope

- Combined Xdebug coverage (`composer coverage:php` via `bin/run-wp-env-coverage.sh`) measures `presswow-seo.php`, `src/`, `features/`, and `blocks/` as a baseline metric without a fixed pass threshold.
- Generated metadata check `composer registry:check` (run inside `composer qa` and `composer release:gate`) verifies `generated/feature-registry.php`, `generated/block-registry.php`, and `generated/block-metadata/blocks.php` against the 14 feature manifests and breadcrumb `block.json`.
- Package smoke checks require `presswow-seo.php` and `LICENSE.md`, excluding dev directories, uncompiled JS source, test fixtures (`tests/e2e/mu-plugins/`), browser artifacts, and local configs.
- `tests/js/details-block.test.js` and `tests/e2e/features/blocks/block-editor.spec.js` cover non-destructive `core/details` FAQ extensions; `SettingsRepositoryIntegrationTest` and `SitemapFeatureIntegrationTest` assert cold-read query budgets and hyphenated `team-member` post-type keys; `AbilitiesAndEntityDataViewsIntegrationTest`, `PostMetaRestTest`, and `UninstallIntegrationTest` cover REST/Ability contracts, per-post meta authorization, deactivation cleanup, and Multisite-aware `uninstall.php`.
