# PressWOW SEO architecture

## Bootstrap and lifecycle

`presswow-seo.php` defines the plugin constants and loads `src/Generated/Plugin_Kernel.php`. In `Plugin_Kernel::register_hooks()`, the kernel binds startup to `plugins_loaded` and the Console update client to `init`. Startup checks PHP 8.5 and WordPress 7.2, loads Composer and calls `Plugin::instance()->init()`. The updater can run independently of Composer.

`Plugin_Kernel::register_lifecycle_hooks()` loads dependencies before both callbacks. Activation synchronizes `Route_Manifest` and flags a rewrite flush for `init` at priority 99. Route changes reuse this flag. Deactivation clears the flag, video availability transient and plugin cron hooks, then flushes immediately. `uninstall.php` removes plugin data across sites and the network.

## Feature loading and settings

`src/Plugin.php` initializes shared services and defers REST, frontend and admin work to the relevant requests. `Admin\Feature_Manager` reads `generated/feature-registry.php`. `Features\Feature_Loader` registers all 14 modules, supplies shared title, indexability and schema services, and orders settings through `DISPLAY_ORDER`. Neither `schema-post` nor `details-faq` has a standalone settings section. The breadcrumb block uses `generated/block-registry.php` and `generated/block-metadata/blocks.php`. Regenerate registries after changing feature or block manifests and verify with `composer registry:check`.

`Options\Settings_Repository` validates `pwseo_` option names and relies on WordPress option caches. It uses a sentinel for missing values and `wp_prime_option_caches()` for batch reads. Its `should_autoload()` policy applies on adds and updates. API keys, verification data, audiences, locations, llms.txt content and Google/Bing IndexNow settings default to non-autoloaded storage.

## Indexability, titles and schema

- `Indexability_Policy` resolves explicit post overrides before post-type and global defaults. It also builds sitemap query constraints. The `wp_robots` filter preserves unrelated directives. The 13 REST-visible post meta keys and their types are listed in [Integration](integration.md).
- `Title_Resolver` evaluates placeholders lazily. HTML and Open Graph use request context. oEmbed resolves an explicit post in its language context.
- `Graph_Collector` assembles one JSON-LD graph, merges duplicate node IDs and applies `pwseo_schema_graph_nodes` before encoding. `Schema_Context` shares a lazy `Singular_Schema_Snapshot` across providers. `schema-post` supplies schema selections to `schema-article` and `seo-meta`.
- `Details_FAQ_Service` parses marked `core/details` blocks for visible questions and answers, the sole source of `FAQPage` items. Summary decoration is independent. `Breadcrumb_Service` keeps schema trails independent of visual block overrides.

## Languages and discovery

`Language_Detector` selects `PressWOW_Multilanguage_Provider` when the plugin and its language API are available, otherwise `Null_Provider`. Linked mode uses exact translation URLs for `workTranslation` and `translationOfWork`, synchronizes cornerstone assignments and lists llms.txt alternates. Integrated mode localizes a single record without creating sibling links.

`Feed_Request_Classifier` maps built-in, taxonomy and post-type feeds to families. Disabled feeds return 404 and suppress canonical redirects. `Public_Route` handles recognized virtual files at `template_redirect` priority 0. The autoloaded `Route_Manifest` (`v=2`) caches verification and IndexNow routes. It retains the configured `google_excluded_filename` for language exclusions even when verification fails and `google_filename` is empty.

`Sitemap_Renderer` extends the WordPress renderer for image entries and preserves the core XSL instruction when present. News and Video share `Sitemap_Xml_Endpoint` and emit XML without a stylesheet. Each advertises its URL in robots.txt only for public sites with eligible entries. See [public routes](integration.md#public-routes) for eligibility rules.

## Audits and browser assets

`Admin_Bar_Dashboard` registers on `wp` for logged-in users with `edit_posts`. The indicator appears on singular views, and its CSS loads only when the toolbar is visible there.

Site and feed audits use `Audit\Url_Fetcher` for safe WordPress HTTP requests and redirect checks. The runners persist session state in scoped transients. Both pages use `assets/js/audit-page.js` without jQuery.

Settings, Locations and Audiences share `assets/css/settings-page.css` and load `assets/js/admin-ui.js` as a deferred dependency of each page script. Admin and editor styles use WordPress 7.2 `--wpds-*` tokens. Block defaults use zero-specificity `:where(...)` selectors so themes can override them. The Details feature loads decorator CSS through `enqueue_block_assets` inside the editor iframe. The breadcrumb editor registers its SVG icon in `src/js/breadcrumb-block/index.js`.
