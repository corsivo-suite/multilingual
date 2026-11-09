<?php

use function Corsivo\Multilingual\assign_language;
use function Corsivo\Multilingual\get_relationship;
use function Corsivo\Multilingual\insert_post;
use function Corsivo\Multilingual\invalidate_language_index;
use function Corsivo\Multilingual\language_index_ready;
use function Corsivo\Multilingual\language_index_state;
use function Corsivo\Multilingual\rebuild_language_index;
use function Corsivo\Multilingual\update_settings;

if (!defined('WP_CLI') || !WP_CLI || !defined('CORSIVO_MULTILINGUAL_TEST_RUNTIME') || !CORSIVO_MULTILINGUAL_TEST_RUNTIME
    || !str_starts_with(DB_NAME, 'corsivo_multilingual_phase1_') || $GLOBALS['wpdb']->prefix !== 'cmtest_') {
    throw new RuntimeException('An isolated Corsivo test runtime is required.');
}

if (!function_exists('Corsivo\\Multilingual\\rebuild_language_index')) {
    throw new RuntimeException('Load the language index module before running its integration tests.');
}

$checks = [];
$created = [];
$original_settings = Corsivo\Multilingual\get_settings();
$test_check = static function ($actual, $expected, string $label) use (&$checks): void {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': expected ' . wp_json_encode($expected) . ', received ' . wp_json_encode($actual));
    }
    $checks[] = $label;
};
$test_result = static function ($result) {
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_code() . ': ' . $result->get_error_message());
    }

    return $result;
};
$complete_index = static function (int $limit = 4) use ($test_result): array {
    for ($batch = 0; $batch < 100; ++$batch) {
        $state = $test_result(rebuild_language_index($limit));
        if ($state['phase'] === 'ready') {
            return $state;
        }
    }

    throw new RuntimeException('The bounded language index rebuild did not finish.');
};
$index_query = static function (array $arguments = []): WP_Query {
    return new WP_Query(array_merge([
        'post_type' => 'cm_index_test',
        'post_status' => 'publish',
        'posts_per_page' => 3,
        'orderby' => 'ID',
        'order' => 'ASC',
        'fields' => 'ids',
        'corsivo_language' => 'it',
        'ignore_sticky_posts' => true,
    ], $arguments));
};
$query_result = static fn(WP_Query $query): array => [array_map('intval', $query->posts), (int) $query->found_posts, (int) $query->max_num_pages];

register_post_type('cm_index_test', ['public' => true, 'rewrite' => false, 'supports' => ['title']]);
register_post_type('cm_index_plain', ['public' => true, 'rewrite' => false, 'supports' => ['title']]);
register_taxonomy('cm_index_topic', 'cm_index_test', ['public' => false]);
$topic = null;

try {
    $test_check(Corsivo\Multilingual\language_index_enabled(), false, 'The derived language index is disabled by default');
    $before_queries = $GLOBALS['wpdb']->num_queries;
    Corsivo\Multilingual\initialize_language_index();
    $test_check(language_index_ready(), false, 'A disabled index cannot be selected by queries');
    Corsivo\Multilingual\run_language_index_batch();
    $test_check(rebuild_language_index()->get_error_code(), 'corsivo_index_disabled', 'Rebuild requires explicit experimental opt-in');
    $test_check($GLOBALS['wpdb']->num_queries - $before_queries, 0, 'Disabled initialization, readiness and cron perform no SQL');
    $test_result(update_settings([
        'languages' => ['it' => ['name' => 'Italiano', 'locale' => 'it_IT'], 'en' => ['name' => 'English', 'locale' => 'en_US'], 'fr' => ['name' => 'Français', 'locale' => 'fr_FR']],
        'default_language' => 'it',
        'post_types' => ['cm_index_test'],
    ]));
    $default_post = $created[] = $test_result(insert_post(['post_type' => 'cm_index_test', 'post_status' => 'publish', 'post_title' => 'Default storage fixture'], 'en'));
    $default_query = $index_query(['corsivo_language' => 'en', 'corsivo_language_index' => true]);
    $test_check(str_contains($default_query->request, 'corsivo_post_language'), true, 'A query argument cannot enable the experimental projection');
    $test_check(str_contains($default_query->request, 'SQL_CALC_FOUND_ROWS'), true, 'Production archives retain the core count by default');
    $default_terms = $GLOBALS['wpdb']->get_col($GLOBALS['wpdb']->prepare(
        "SELECT tr.term_taxonomy_id FROM {$GLOBALS['wpdb']->term_relationships} tr INNER JOIN {$GLOBALS['wpdb']->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id WHERE tr.object_id = %d AND tt.taxonomy = %s",
        $default_post, Corsivo\Multilingual\LANGUAGE_INDEX_TAXONOMY
    ));
    $test_check($default_terms, [], 'Default post writes create no taxonomy projection');
    wp_delete_post($default_post, true);
    $created = array_values(array_diff($created, [$default_post]));
    add_filter('corsivo_multilingual_language_index_enabled', '__return_true');
    Corsivo\Multilingual\initialize_language_index();
    $topic = $test_result(wp_insert_term('Index test topic ' . wp_generate_uuid4(), 'cm_index_topic'));
    $italian = [];
    $english = [];
    foreach (range(1, 8) as $position) {
        $post = ['post_type' => 'cm_index_test', 'post_status' => 'publish', 'post_title' => 'Language index article ' . $position, 'post_name' => 'index-article-' . $position];
        $italian[] = $created[] = $test_result(insert_post($post, 'it'));
        $group = get_relationship('post', end($italian))['translation_group'];
        $english[] = $created[] = $test_result(insert_post($post, 'en', $group));
        if ($position % 2 === 0) {
            foreach ([end($italian), end($english)] as $post_id) {
                wp_set_object_terms($post_id, [(int) $topic['term_id']], 'cm_index_topic');
                add_post_meta($post_id, 'cm_index_match', 'yes');
                add_post_meta($post_id, 'cm_index_match', 'yes');
            }
        }
    }
    $solo = $created[] = $test_result(insert_post(['post_type' => 'cm_index_test', 'post_status' => 'publish', 'post_title' => 'Independent index article', 'post_name' => 'index-independent'], 'it'));
    $legacy = $created[] = $test_result(insert_post(['post_type' => 'cm_index_test', 'post_status' => 'publish', 'post_title' => 'Legacy index article', 'post_name' => 'index-legacy'], 'it'));
    $test_result(Corsivo\Multilingual\delete_relationship('post', $legacy));
    $plain = $created[] = wp_insert_post(['post_type' => 'cm_index_plain', 'post_status' => 'publish', 'post_title' => 'Untranslated index article']);

    invalidate_language_index();
    $test_result(rebuild_language_index(2));
    $partial = language_index_state();
    $test_check($partial['phase'], 'building', 'A bounded first batch leaves the index incomplete');
    $test_check($partial['cursor'] > 0, true, 'The rebuild stores a resumable cursor');
    $test_check(language_index_ready(), false, 'An incomplete index is never marked ready');
    $fallback = $index_query(['corsivo_language_index' => true]);
    $test_check(str_contains($fallback->request, 'corsivo_post_language'), true, 'Incomplete index queries use the authoritative map');
    $complete_index();
    $test_check(language_index_ready(), true, 'A rebuilt and verified index becomes ready');

    $scenarios = [
        'first page' => [],
        'second page' => ['paged' => 2],
        'last page' => ['paged' => 4],
        'beyond last page' => ['paged' => 100],
        'offset' => ['offset' => 2],
        'search' => ['s' => 'article'],
        'metadata duplicates' => ['meta_query' => [['key' => 'cm_index_match', 'value' => 'yes']]],
        'topic' => ['tax_query' => [['taxonomy' => 'cm_index_topic', 'field' => 'term_id', 'terms' => [$topic['term_id']]]]],
        'topic and metadata' => ['tax_query' => [['taxonomy' => 'cm_index_topic', 'field' => 'term_id', 'terms' => [$topic['term_id']]]], 'meta_query' => [['key' => 'cm_index_match', 'value' => 'yes']]],
        'mixed post types' => ['post_type' => ['cm_index_test', 'cm_index_plain']],
        'without totals' => ['no_found_rows' => true],
        'unpaginated' => ['posts_per_page' => -1],
    ];
    foreach (['it', 'en'] as $language) {
        foreach ($scenarios as $label => $arguments) {
            $map = $index_query(array_merge($arguments, ['corsivo_language' => $language, 'corsivo_language_index' => false]));
            $indexed = $index_query(array_merge($arguments, ['corsivo_language' => $language, 'corsivo_language_index' => true]));
            $test_check($query_result($indexed), $query_result($map), $language . ' ' . $label . ': IDs, count and pagination match');
        }
    }
    $test_check(str_contains($index_query()->request, 'AS corsivo_language_index'), true, 'Default language archive selects the native taxonomy index');
    $test_check(str_contains($index_query(['corsivo_language' => 'en'])->request, 'AS corsivo_language_index'), true, 'An explicitly enabled experiment uses the index for secondary-language archives');
    $test_check(str_contains($index_query(['corsivo_language' => 'en', 'paged' => 2])->request, 'AS corsivo_language_index'), true, 'Later secondary-language pages use the taxonomy index');
    $test_check(str_contains($index_query(['no_found_rows' => true])->request, 'corsivo_post_language'), true, 'Queries without totals retain the map fast path');
    $test_check(str_contains($index_query(['p' => $italian[0]])->request, 'corsivo_post_language'), true, 'Singular queries retain the map fast path');
    $test_check(in_array($legacy, $index_query(['posts_per_page' => 50, 'corsivo_language_index' => true])->posts, true), true, 'The index includes unassigned legacy content in the default language');
    $translations = Corsivo\Multilingual\get_translations('post', $italian[0]);
    ksort($translations);
    $test_check($translations, ['en' => $english[0], 'it' => $italian[0]], 'Translation groups remain authoritative in the relationship table');

    wp_cache_flush();
    $index_query(['corsivo_language_index' => true]);
    $before = $GLOBALS['wpdb']->num_queries;
    $index_query(['corsivo_language_index' => true]);
    $test_check($GLOBALS['wpdb']->num_queries - $before, 0, 'A warm indexed query executes no SQL');
    $old_total = (int) $index_query(['corsivo_language_index' => true])->found_posts;
    $test_result(assign_language('post', $solo, 'en'));
    $test_check(language_index_ready(), true, 'A successful language reassignment keeps the index ready');
    $test_check((int) $index_query(['corsivo_language_index' => true])->found_posts, $old_total - 1, 'Language changes invalidate cached archive totals');
    $test_result(Corsivo\Multilingual\delete_relationship('post', $solo));
    $test_check(language_index_ready(), true, 'Removing a language relationship keeps the default-language projection ready');
    $test_check((int) $index_query(['corsivo_language_index' => true])->found_posts, $old_total, 'Removing a relationship returns the post to the default-language archive');
    wp_update_post(['ID' => $solo, 'post_status' => 'draft']);
    $test_check(language_index_ready(), true, 'Post status changes preserve index readiness');
    $test_check((int) $index_query(['corsivo_language_index' => true])->found_posts, $old_total - 1, 'Post status changes invalidate indexed archive totals');
    wp_update_post(['ID' => $solo, 'post_status' => 'publish', 'post_type' => 'cm_index_plain']);
    $test_check(language_index_ready(), true, 'Changing to an untranslated post type keeps the projection consistent');
    $test_check(wp_get_object_terms($solo, Corsivo\Multilingual\LANGUAGE_INDEX_TAXONOMY, ['fields' => 'ids']), [], 'Untranslated post types have no derived language assignment');
    wp_update_post(['ID' => $solo, 'post_type' => 'cm_index_test']);
    $test_check(language_index_ready(), true, 'Changing back to a translated post type restores its projection');

    $test_result(update_settings(['default_language' => 'en']));
    $test_check(language_index_ready(), false, 'Changing the default language invalidates the index');
    $complete_index();
    $test_check(in_array($legacy, $index_query(['corsivo_language' => 'en', 'posts_per_page' => 50, 'corsivo_language_index' => true])->posts, true), true, 'Rebuild moves unassigned legacy content to the new default language');
    $test_result(update_settings(['default_language' => 'it']));
    $complete_index();

    $state = language_index_state();
    wp_set_object_terms($solo, [(int) $state['terms']['en']['term_id']], Corsivo\Multilingual\LANGUAGE_INDEX_TAXONOMY);
    $test_check(language_index_ready(), false, 'External projection edits invalidate readiness before reuse');
    $test_check(Corsivo\Multilingual\object_language('post', $solo), 'it', 'Editing the derived taxonomy cannot alter the authoritative language');
    $test_check(in_array($solo, $index_query(['posts_per_page' => 50, 'corsivo_language_index' => true])->posts, true), true, 'A drifted projection falls back to correct map results');
    $complete_index();
    $test_check(wp_get_object_terms($solo, Corsivo\Multilingual\LANGUAGE_INDEX_TAXONOMY, ['fields' => 'ids']), [(int) language_index_state()['terms']['it']['term_id']], 'Rebuild repairs externally changed projection data');

    $held_lock = Corsivo\Multilingual\acquire_language_index_lock();
    $test_check(is_array($held_lock), true, 'The rebuild mutex can be acquired');
    $test_result(assign_language('post', $solo, 'en'));
    Corsivo\Multilingual\release_language_index_lock($held_lock);
    $test_check(language_index_ready(), false, 'Overlapping writes keep queries on the map until verification');
    $complete_index();
    Corsivo\Multilingual\begin_language_index_write();
    invalidate_language_index('concurrent_generation');
    Corsivo\Multilingual\finish_language_index_write($solo);
    $test_check(language_index_ready(), false, 'A stale writer cannot restore readiness over a newer generation');
    $complete_index();

    unregister_taxonomy(Corsivo\Multilingual\LANGUAGE_INDEX_TAXONOMY);
    $test_result(assign_language('post', $solo, 'it'));
    $test_check(language_index_ready(), false, 'A projection failure invalidates readiness while preserving the authoritative write');
    $test_check(Corsivo\Multilingual\object_language('post', $solo), 'it', 'A projection failure never replaces authoritative language storage');
    Corsivo\Multilingual\register_language_index_taxonomy();
    $complete_index();

    $state = language_index_state();
    $GLOBALS['wpdb']->delete($GLOBALS['wpdb']->term_relationships, ['object_id' => $solo, 'term_taxonomy_id' => $state['terms']['it']['term_taxonomy_id']], ['%d', '%d']);
    $audit = Corsivo\Multilingual\audit_language_index(0, 500);
    $test_check(in_array($solo, $audit['mismatches'], true), true, 'A bounded audit detects direct SQL projection drift');
    $test_check(language_index_ready(), false, 'Detected drift disables the index');
    $complete_index();

    remove_filter('corsivo_multilingual_language_index_enabled', '__return_true');
    $test_result(assign_language('post', $solo, 'en'));
    $test_check(language_index_state()['phase'], 'disabled', 'A write while disabled retires the previous ready projection');
    $test_check(language_index_ready(), false, 'Disabled projection state cannot be reused after content changes');
    add_filter('corsivo_multilingual_language_index_enabled', '__return_true');
    Corsivo\Multilingual\initialize_language_index();
    $test_check(language_index_ready(), false, 'Re-enabling an experiment requires rebuilding its retired projection');
    $complete_index();
    $test_result(assign_language('post', $solo, 'it'));

    $old_total = (int) $index_query(['corsivo_language_index' => true])->found_posts;
    wp_delete_post($solo, true);
    $created = array_values(array_diff($created, [$solo]));
    $test_check(language_index_ready(), true, 'Deleting a post keeps the remaining index ready');
    $test_check((int) $index_query(['corsivo_language_index' => true])->found_posts, $old_total - 1, 'Deleting a post invalidates indexed archive totals');
} finally {
    Corsivo\Multilingual\register_language_index_taxonomy();
    foreach ($created as $post_id) {
        wp_delete_post($post_id, true);
    }
    if (is_array($topic)) {
        wp_delete_term((int) $topic['term_id'], 'cm_index_topic');
    }
    $test_result(update_settings($original_settings));
    remove_filter('corsivo_multilingual_language_index_enabled', '__return_true');
    invalidate_language_index();
}

echo wp_json_encode(['passed' => count($checks), 'checks' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
