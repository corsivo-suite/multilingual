=== Corsivo Multilingual ===
Contributors: salvatorecorsi
Tags: multilingual, translation, languages
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: trunk
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Native WordPress translations, language-aware URLs and optional AI assistance.

== Description ==

Development release 0.3.0. Translations are ordinary WordPress posts and terms
with stable IDs. Create a translation from the source editor, then edit the new
draft in the same native Gutenberg or Classic editor. No separate translation
editor is needed for posts and terms.

With two or more languages, the admin toolbar selects the content language.
Lists open in the site default language. Each tab keeps its own selection in
the URL, independently of the user's interface language. Media and other
shared screens remain unfiltered. All languages shows a language column and
creates new content in the site default language. Empty Trash is only available
from All languages because WordPress empties the entire post type's trash.

Open another version from the Translations column or the editor language
badge. Creating a linked draft copies the saved source. Search by title to
link a separate post. Advanced tools let you correct the current post's
language or unlink a translation. The editor follows the post's actual language
even when an old bookmark carries a different selection.

For Teca tours the visual editor has a language control. Texts only means
translated strings are available while the slide structure is still shared.
Create a separate version to edit that language's slides independently.

Use Translations > Texts for interface strings and Translations > Languages and
settings for language configuration (Traduzioni > Testi / Lingue e impostazioni).
The plugin owns this menu and does not require another Corsivo plugin.
Both screens use the Corsivo workspace: Texts / Languages and settings across
the top, with the tools for the current area in the sidebar. Texts retains its
Translations, Import catalog and Add string views, with a wide editing panel.
The workspace stylesheet is shipped locally; no other Corsivo plugin is loaded.
Existing Settings URLs redirect to these screens while preserving query parameters.
Settings > General keeps a short language summary and a link to this screen.
The dedicated screen separates configuration into four sections:

* Languages: add languages from presets or enter a custom locale, choose the
  default, and expand each language to edit its name or translated archive bases.
* URLs: choose directories, domains or a query parameter. Only the relevant
  fields are shown, with a preview of the addresses for each language.
* Content: select which post types and taxonomies have separate translations.
* Advanced: optional AI provider/model settings, string translation and WPML
  migration tools.

All sections share one Save changes button. Switching sections or URL modes
preserves entered values until saved; hidden domain, query and archive settings
are retained. Existing language codes stay fixed to preserve their links.
Section links support URL hashes and browser history. Validation reveals the
section and language details containing the first invalid field before saving.
The interface is available in Italian and uses native WordPress form controls.

Posts, pages, custom content types and taxonomies can be enabled individually.
Templates, template parts, patterns and navigation are opt-in. Existing content
without an explicit relationship belongs to the default language.

URLs support directories, domains/subdomains and a language query parameter,
with an optional marker for the default language. Language domains must point
to the same WordPress installation and use the same installation path. DNS,
TLS and web-server domain aliases are configured outside this plugin.
Posts and terms can share a slug across languages; native hierarchy constraints
remain in place. Archive bases can be translated, including custom post type
archives whose base differs from their single-item base. Conflicting route bases and
reserved query parameters are rejected. Missing translations return 404.

The language switcher is a dynamic block, shortcode [corsivo_languages], or
PHP function. It emits semantic HTML without frontend CSS or JavaScript.
Public translation groups produce hreflang and x-default links. Core sitemaps
include all languages. Canonical/sitemap hooks and selected metadata policies
are provided for Yoast SEO and Rank Math; these are scoped adapters, not full
certification of every SEO-plugin feature.

Native menu locations can be assigned by language. Object links, reusable
blocks and database-backed FSE templates resolve to their translations.
Unpublished navigation targets are omitted. File-based theme templates remain
shared until represented by translated database templates.
Media files are shared, with language-specific alt text, title, caption and
description in the media editor. Captions authored inside post content remain
part of the translated content.

== AI translation ==

AI translation uses the native WordPress AI Client and Connectors when available.
Configure provider credentials in WordPress Connectors; optionally choose a
provider/model identifier in the language settings. No bundled AI SDK or API
keys are stored by this plugin. Manual translation does not require AI.

An explicit editor action queues a persistent job. The selected provider receives
source/target locales and extracted title, excerpt, body and approved metadata
text. Protected markup, URLs, identifiers, shortcodes and formatting placeholders
are preserved. There are no automatic provider calls while viewing the site.
Provider terms, retention and charges depend on the configured connector.

Results are saved only to a draft or pending translation, never published
automatically. Permissions, source/target fingerprints and translation groups
are rechecked before writing. Concurrent edits cause a conflict instead of
being overwritten. Transient failures have bounded retries. Processing uses
WP-Cron, so a working scheduled-task setup is required. Job records expire
30 days after completion; pending jobs resume after plugin reactivation.

AI writes require InnoDB for posts, postmeta, options and the translation table.
Existing core tables are never converted automatically. New plugin tables use
InnoDB. AI requires the native AI and HTML APIs; older WordPress versions retain
the manual editor workflow.

== Strings and custom fields ==

The dedicated string translator handles registered strings, context and plurals.
Translation editing, PO import and manual registration have separate tabs.
Original text and translations are shown side by side, with technical identifiers
and catalog removal in expandable details. Saving keeps the current catalog page;
leaving an edited form warns about unsaved changes.
PO catalogs can be imported. Only registered domains participate in gettext
translation; catalogs are cached per language/domain, with no frontend database
writes. Changed source strings fall back to their new source until retranslated.

Custom-field policies are explicit: copy, translate or ignore. Thumbnails,
page templates and public REST-registered fields are copied by default; private
fields are excluded unless registered by an adapter. Use the
corsivo_multilingual_post_meta_policies filter for site-specific policies.
Selected SEO titles/descriptions are translatable; canonical overrides are not
copied between languages. Arbitrary ACF field groups/page-builder structures
are not interpreted automatically.

== WooCommerce ==

The optional adapter supports simple and variable products created through the
translation workflow. Translated content shares one commercial source: stock,
SKU, prices, variations and order/cart product IDs remain canonical. Source
product edits synchronize catalog properties using WooCommerce CRUD.

Classic cart and Store API requests normalize translated product IDs. Cart and
checkout blocks receive the language through a small inline wp-api-fetch
middleware, only when WooCommerce and that existing script are present. This
is the only frontend scripting added by the plugin.

Independent products cannot be linked as translations because their stock and
order history cannot be safely merged. Grouped, external and subscription
products are currently rejected. Custom integrations calling WC_Cart directly
must normalize translated variable IDs with woocommerce_cart_product_id().
Payment gateways, subscription extensions, localized attributes and transactional
email translation are outside this adapter's tested scope.

Language domains do not transfer WooCommerce sessions or carts between hosts.
Use directory or query-parameter language URLs when a shared cart is required;
cross-domain session handoff is not implemented by this adapter.

== WPML migration ==

The migration screen previews WPML language configuration and post/term groups.
Deactivate WPML before importing; its source tables remain available and are
never modified. Work in resumable batches. Native content IDs are preserved.
Term taxonomy IDs are mapped to native term IDs before assigning relationships.

A journal records created relationships. Rollback removes only unchanged
relationships created by that run and preserves later edits. Applied settings
are retained. One import journal is active at a time.

This importer covers ordinary post/term relationships. It does not migrate
WPML string catalogs, media, menu-item metadata, commercial identities or
WooCommerce products. It is not a complete WPML site-conversion tool.

== Query, storage and cache ==

The indexed corsivo_translations table is authoritative for language and group
integrity. Ordinary queries use this table and the native WordPress count.
No taxonomy projection is built or synchronized by default.

An experimental, rebuildable corsivo_language taxonomy remains available via
the corsivo_multilingual_language_index_enabled filter. It must be explicitly
enabled and verified before use. Incomplete or inconsistent projections fall
back to the relationship table. Separate counts are also explicit experiments,
not the default. Unknown SQL shapes retain the native count mechanism.

Language filtering happens before pagination. WordPress query/object caches
remain responsible for cached results and totals. Group/path reads are primed
and cached; writes invalidate related caches and core generations. No frontend
rewrite flushing, automatic browser-language redirect or language cookie.

WP_Query/get_posts/get_terms accept corsivo_language; 'all' explicitly bypasses
filtering. Native REST collections accept the same parameter, while individual
REST IDs stay unchanged. Admin/CLI/cron/REST do not acquire implicit language
filtering unless a context is established. with_language() restores context
in a finally block. Permalinks use the object's own language.

Diagnostic PHP query arguments corsivo_language_index and corsivo_separate_count
can select experimental query paths. They are not public URL parameters.
All-InnoDB measurements on 10,000 posts favored the relationship table with
native counts over the taxonomy projection. Earlier MyISAM results are not
directly comparable; benchmark your actual hosting before changing the defaults.

== Installation and lifecycle ==

Install the plugin ZIP or copy corsivo-multilingual into wp-content/plugins.
Activate on a single site, enable pretty permalinks for directory mode, and
configure languages under Settings > Languages. Network-wide activation is not
supported. Test representative content and integrations before deployment.

Deactivation/uninstall clear plugin cron events and preserve content, settings,
relationships, string catalogs and migration history. No automatic destructive
cleanup is performed. Reactivation resumes pending work. Do not edit internal
tables/options directly: use the services so validation and invalidation run.

== Developer API ==

All functions use the Corsivo\Multilingual namespace:

update_settings($changes), get_settings(), current_language(),
with_language($language, $callback), get_relationship($type, $id),
get_translations($type, $id), assign_language($type, $id, $language, $group),
insert_post($post, $language, $group), insert_term($name, $taxonomy, $language,
$group, $arguments), create_post_translation($source_id, $language),
get_language_url($url, $language), language_switcher($arguments),
register_string($domain, $name, $source, $context, $plural),
translate_string($domain, $name, $source, $context, $language, $number, $plural).

Mutation services return a result or WP_Error. Editor endpoints enforce native
permissions and REST nonces. Programmatic relationship APIs are internal trusted
services: callers remain responsible for capability checks.

== Development verification ==

The source checkout includes guarded tests requiring a disposable runtime,
random database name beginning corsivo_multilingual_phase1_ and cmtest_ tables.
The release ZIP excludes tests and development reports. Run suites sequentially.
The fixture object-cache adapter is test-only and not a Redis/Memcached substitute.

Baseline: php tests/run.php --site=<runtime>/site --wp-cli=<wp-cli.phar>
--url=http://127.0.0.1:8878/site, with the fixture PHP router running.
Additional suites use WP-CLI eval-file tests/<suite>.php: settings, editor,
editor-extensions, ai, strings, language-index, migration, urls, lifecycle,
and woocommerce (requires an active WooCommerce fixture).
FSE frontend: php tests/editor-extensions.php --frontend <runtime>/site.
Benchmark: WP-CLI eval-file tests/benchmark-index.php 10000 7, after seeding
the guarded benchmark.php dataset. Reports contain parity checks, SQL, EXPLAIN,
cold/warm timings, write costs and storage engines.

Automated AI tests use deterministic provider responses, not paid network calls.
Real provider quality, Redis/Memcached, network multisite and payment gateways
have not been certified. Measurements are WP_Query timings on an isolated local
runtime, not page-load timings and not a comparison against WPML.

Additional audit regressions can run without a database:
php tests/audit-settings.php <wordpress-core>
php tests/audit-routes.php
php tests/audit-storage.php
php tests/audit-ui.php <wordpress-core>
php tests/audit-woocommerce.php
php tests/audit-jobs.php <wordpress-core>
php tests/audit-teca.php <wordpress-core>
php tests/admin-navigation.php <wordpress-core>
php tests/admin-post-list.php <wordpress-core>
Run these as standalone CLI scripts, not through WP-CLI eval-file. They use
in-memory persistence and selected core parsers, and do not replace the guarded
WordPress, MySQL, HTTP and WooCommerce integration suites.

Run node --test tests/admin-teca.cjs tests/admin-terms.cjs tests/editor-navigation.cjs tests/workspace-navigation.cjs
with jsdom, React and the WordPress components, element, hooks and i18n packages
available to Node.

== Changelog ==

= 0.3.0 =
* Keep the selected content language across admin lists, editors and site links.
* Show translations, publication status and language counts in native lists.
* Open, create or link translations by title in Gutenberg and the Classic editor.
* Filter page parents and translated terms by the document's language.
* Distinguish translated texts from independent tours in the Teca editor.
* Protect unsaved edits and require the all-languages view to empty the trash.

= 0.2.1 =
* Point Update URI to the Corsivo channel, so updates arrive through Corsivo Updater.
* Add a dedicated Settings > Languages screen with four sections, language presets,
  URL previews, scoped assets and Italian translations; retain existing settings.
* Protect relationship updates and WPML imports against concurrent changes.
* Preserve source passwords and protect AI jobs, metadata and placeholders.
* Validate complete PO catalogs before writing and honor per-term capabilities.
* Fix translated menu state, privacy links, shared homepages and permalink bases.
* Translate separate custom post type archive bases and reject route collisions.
* Prevent independent variations on translated products and synchronize sales.

= 0.2.0 =
* Native translation editor and General settings; directory/query/domain URLs.
* Rebuildable native language index with authoritative translation relationships.
* AI jobs, protected content segmentation, registered strings and PO import.
* Hreflang, sitemaps, language switcher, navigation, FSE and shared media metadata.
* Resumable WPML relationship import and guarded rollback.
* Simple/variable WooCommerce commercial-source adapter and Store API language.
* Lifecycle recovery, validation, integration tests and installable packaging.

= 0.1.0 =
* Initial mapping, language queries, directory routing and cache foundation.
* Conservative archive count optimization and comparative benchmarks.
