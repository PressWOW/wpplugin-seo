# Integration: PressWOW SEO

## Overview

PressWOW SEO integrates through constants, registered post and user meta, REST and Abilities APIs, WordPress Entity DataViews, blocks, public routes, a JSON-LD graph filter, and guarded sibling adapters. All feature classes and internal services (`Plugin::get_service()`, `Settings_Repository`, `Title_Resolver`, `Indexability_Policy`, `Breadcrumb_Service`, `Url_Fetcher`, feed classes) are internal.

## Compatibility Rules and Constants

- Baseline: PHP 8.5 and WordPress 7.2. Detect with `defined( 'PWSEO_VERSION' )`.
- Defined constants: `PWSEO_VERSION`, `PWSEO_FILE`, `PWSEO_PATH`, `PWSEO_URL`, `PWSEO_BASENAME`.
- Update URI: `https://console.presswow.com/plugins/presswow-seo`. Native Console updates read installation-wide `PW_CONSOLE_USER` and `PW_CONSOLE_LICENSE`, verify exact Console HTTPS routes, stream without redirects, and validate SHA-256 digests.
- Sibling integrations (PressWOW AI, PressWOW Bulk Editor, Jetpack SEO, PressWOW Multi-Language) are optional and runtime-guarded.

## Title, Robots, and Feed Consumers

- Titles and oEmbed: `title-rewrite` and `social-title` resolve request-based HTML/OG titles when given no post ID and object-isolated oEmbed titles when given a post ID. Integrations configure `_pwseo_title` or filter `oembed_response_data`.
- Robots: `seo-meta` injects `noindex` and `nofollow` directives into WordPress's `wp_robots` filter while preserving unrelated core directives; integrate through `_pwseo_noindex`, `_pwseo_nofollow`, or `wp_robots`.
- WordPress Feeds: `feeds` applies user selections from Settings > SEO > Feeds via core `pre_handle_404`, `redirect_canonical`, and `feed_links_*` filters for six built-in families plus public, publicly queryable taxonomies (with rewrite/query-var) and archive post types. Disabled feeds return normal theme HTML 404 responses with no-cache headers; `/wp-commentsrss2.php` maps to Global Comments Feed.

## Registered Post and User Meta

### Post Meta (`show_in_rest => true`, per-post `edit_post` auth)

`seo-meta` adds `custom-fields` support to REST-exposed public post types so core REST post writes include these keys. All 13 post meta keys enforce `current_user_can( 'edit_post', $object_id )` when `$object_id > 0`, falling back to `current_user_can( 'edit_posts' )` when `$object_id === 0`.

| Key | Type | Purpose |
| --- | --- | --- |
| `_pwseo_title` | `string` | Custom SEO title. |
| `_pwseo_keywords` | `string` | SEO keywords. |
| `_pwseo_description` | `string` | Meta description. |
| `_pwseo_audience_awareness` | `string[]` | Allowed audience-awareness values. |
| `_pwseo_noindex` | `boolean` | Explicit indexability override (`false` overrides broader `noindex` defaults; absent meta falls back to post-type and global settings). |
| `_pwseo_nofollow` | `boolean` | Robots nofollow directive. |
| `_pwseo_audiences` | `string[]` | Validated audience identifiers (unknown IDs stripped). |
| `_pwseo_schema_types` | `string[]` | Enabled schema types. |
| `_pwseo_schema_data` | `object` | Normalized schema payloads keyed by schema type. |
| `_pwseo_schema_author_source` | `string` | `user`, `website`, or `custom`. |
| `_pwseo_schema_author_name` | `string` | Custom schema author name. |
| `_pwseo_schema_author_url` | `string` | Custom schema author URL. |
| `_pwseo_schema_author_image` | `string` | Custom schema author image URL. |

### User Meta (`show_in_rest => true`, `edit_user` auth)

`Admin\Person_Profile_Fields` registers user meta on `init` for `Person` schema. Profile rendering and save hooks run only in admin.

- Single-line strings (`sanitize_text_field`): `pwseo_person_given_name`, `pwseo_person_family_name`, `pwseo_person_alternate_name`, `pwseo_person_job_title`, `pwseo_person_knows_about` (comma-separated), `pwseo_person_knows_language`, `pwseo_person_nationality`, `pwseo_person_home_location`, `pwseo_person_affiliation`, `pwseo_person_alumni_of`, `pwseo_person_short_bio`.
- Multi-line URLs (`sanitize_textarea_field`, preserves newlines): `pwseo_person_same_as`.

## Public Routes

| Route | Behavior |
| --- | --- |
| `/news-sitemap.xml` | News sitemap (`application/xml; charset=UTF-8`); 404 unless a public `NewsArticle` post type has a published, indexable post within 48 hours. |
| `/video-sitemap.xml` | Video sitemap (`application/xml; charset=UTF-8`); 404 unless a published, indexable post has `VideoObject` with a video URL, title, and schema or featured-image thumbnail. |
| `/llms.txt` | Static markdown plus cornerstone links (`text/plain; charset=UTF-8`, `X-Robots-Tag: noindex`); 404 when empty or disabled. |
| `/{IndexNow-key}.txt` | Plain-text IndexNow key (`text/plain; charset=UTF-8`) while enabled. |
| `/{google-issued-filename}` | Validated Google Search Console HTML file (`text/html; charset=UTF-8`). |
| `/BingSiteAuth.xml` | Validated Bing Webmaster Tools XML file (`application/xml; charset=UTF-8`). |

Matched virtual-file routes send no `Location` canonical redirect; verification responses include `X-Robots-Tag: noindex, nofollow` and `X-Content-Type-Options: nosniff`. Sitemaps and `/llms.txt` are added to `robots.txt` when the site is public and eligible output exists.

## REST API, Abilities API, and DataViews

- Audience Generation REST: `POST /wp-json/pwseo/v1/audience-generation/step` (`manage_options`, `token: string` with `minLength: 1` and non-empty `validate_callback`) returns `{ token, progress: { requested, completed, created, failed, next_index, is_complete }, latest_rows }`. `latest_rows` is an empty array or an array containing only the last result with `index` and `status`. A `success` row includes `audience_id` and `name`. A `failed` row includes `message`. Returns `400` invalid token, `401` anonymous, `403` missing capability/ownership, `404` unknown run, `409` active lock, or `500` unexpected error.
- Abilities (`presswow-seo` category, `public: true`, `show_in_rest: true`):
  - `presswow-seo/get-post-seo`: input `{ post_id: int >= 1 }` (`additionalProperties: false`); output `{ post_id, seo_title, meta_title, meta_description, noindex, nofollow, indexable, is_cornerstone, permalink }`; requires `edit_posts` and per-post `edit_post` (`404` `pwseo_post_not_found`).
  - `presswow-seo/get-indexability`: input `{ post_id?: int >= 1, post_type?: string }` (`additionalProperties: false`); output `{ scope: 'post'|'post_type'|'global', indexable, post_id, post_type, global_noindex }`; requires `edit_posts` and `edit_post` for existing `post_id` (`404` `pwseo_post_not_found` or `pwseo_post_type_not_found`).
- Entity DataViews:
  - When Cornerstone is active, registers read-only boolean REST and DataViews field `pwseo_is_cornerstone` (`origin: 'presswow-seo'`) on REST-exposed post types assigned to the registered `pwseo_cornerstone` taxonomy.
  - `Entity_DataViews` registers `pwseo-audit` (`supportsBulk: false`) for users with `edit_posts` on viewable REST-exposed post types. For those users, `presswow-seo-entity-actions` registers on admin `init` and during entity action registration in any context when `assets/js/entity-actions.js` exists. It links published items to `tools.php?page=pwseo-audit&url=...`.

## Schema Graph Filter, Blocks, and Cornerstone Taxonomy

- `pwseo_schema_graph_nodes`: filters `( array $nodes, Schema_Context $context )` before JSON encoding. `Schema_Context`, `Schema_Ids`, and `Site_Entity` (`Site_Entity::id()`, `Site_Entity::ref()`) are supported inside callbacks; use unique `@id` strings and priority `> 10` to inspect earlier nodes.
- Only visible questions and answers from `core/details` blocks marked with `pwseoIsFaqQuestion` (boolean, default `false`) supply `FAQPage` items. The independent `pwseoSummaryDecorator` string accepts `none` (default), `h2`, `h3` or `h4`. Decorated summaries use `.pwseo-details--decorated` on the frontend and `.pwseo-summary-decorator--{level}` in the editor.
- The `presswow-seo/breadcrumb` dynamic block supports `align` (`wide`, `full`), `spacing`, `dimensions`, `typography` and `interactivity.clientNavigation: true`. It reads context `postId`, `postType`, `queryId` and accepts attributes `separatorOverride` (`string`, `'inherit'`), `maxVisibleLevels` (`integer`, `0`), `includeCurrent` (`'inherit'|'show'|'hide'`), `linkColor`, `separatorColor`, `currentColor` (emitted as `--pwseo-breadcrumb-link-color`, `--pwseo-breadcrumb-separator-color`, `--pwseo-breadcrumb-current-color`). `BreadcrumbList` schema is modified only through `pwseo_schema_graph_nodes`.
- `pwseo_cornerstone` taxonomy: registered on public post types when `pwseo_cornerstone_enabled` is `'1'`. Default term names can change; query via core taxonomy APIs or `pwseo_is_cornerstone`.

## Optional Sibling Plugin Integrations

- PressWOW AI: checks `PWAI_VERSION`, `pwai_generate()` (audience generation via `/plugins/presswow-seo/prompt-templates/generate-audience`; `llms.txt` generation via `/plugins/presswow-seo/prompt-templates/generate-llms-txt`), `pwai-gutenberg` script state, `pwai_render_field_button()` for bulk controls, and registers `%title_separator%` and `%separator%` via `pwai_register_placeholders`. Prompt template paths omit `.md` and are relative to `WP_CONTENT_DIR`.
- PressWOW Bulk Editor receives eight fields through `pwbulk_register_fields` for public post types except attachments. Title uses `text`, keywords and description use `textarea`, and noindex and nofollow use `checkbox`. The `multi_select` fields `_pwseo_audiences`, `_pwseo_audience_awareness` and `_pwseo_schema_types` support `set`, `add` and `remove`. Optional field controls use `pwbulk_after_field_input`.
- Jetpack SEO (`seo-tools` active): bidirectional sync between `_pwseo_title` and `jetpack_seo_html_title`, `_pwseo_description` and `advanced_seo_description`, `_pwseo_noindex` and `jetpack_seo_noindex`.
- PressWOW Multi-Language in linked mode exposes real translation maps (`workTranslation` / `translationOfWork`), cornerstone assignment syncing via `pwmlang_post_taxonomy_assignments` (`copy: true`, `link: true`), and root verification exclusion via `pwmlang_excluded_paths`; integrated mode renders localized data from one record without artificial sibling links.
