<?php

use function Corsivo\Multilingual\assign_language;
use function Corsivo\Multilingual\get_relationship;
use function Corsivo\Multilingual\run_wpml_migration_batch;
use function Corsivo\Multilingual\start_wpml_migration;
use function Corsivo\Multilingual\update_settings;
use function Corsivo\Multilingual\wpml_migration_plan;

if (!defined('WP_CLI') || !WP_CLI || !defined('CORSIVO_MULTILINGUAL_TEST_RUNTIME') || !CORSIVO_MULTILINGUAL_TEST_RUNTIME
    || !str_starts_with(DB_NAME, 'corsivo_multilingual_phase1_') || $GLOBALS['wpdb']->prefix !== 'cmtest_') {
    throw new RuntimeException('An isolated Corsivo test runtime is required.');
}

global $wpdb;
$checks = [];
$created_posts = [];
$created_terms = [];
$run_id = null;
$orphan_term = 0;
$old_settings = Corsivo\Multilingual\get_settings();
$old_wpml = get_option('icl_sitepress_settings');
$old_run = get_option(Corsivo\Multilingual\WPML_MIGRATION_OPTION);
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

foreach (['translations', 'languages'] as $name) {
    if (Corsivo\Multilingual\wpml_source_exists($name) && (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Corsivo\Multilingual\wpml_source_table($name)) > 0) {
        throw new RuntimeException('The isolated runtime already contains WPML source rows; refusing to replace them.');
    }
}

$source = Corsivo\Multilingual\wpml_source_table();
$languages = Corsivo\Multilingual\wpml_source_table('languages');
$wpdb->query("CREATE TABLE IF NOT EXISTS {$source} (
    translation_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY,
    element_type varchar(60) NOT NULL,
    element_id bigint NULL,
    trid bigint NOT NULL,
    language_code varchar(7) NOT NULL,
    source_language_code varchar(7) NULL,
    UNIQUE KEY element (element_type, element_id),
    UNIQUE KEY translation (trid, language_code)
) ENGINE=InnoDB {$wpdb->get_charset_collate()}");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$languages} (
    code varchar(7) NOT NULL PRIMARY KEY,
    english_name varchar(128) NOT NULL,
    default_locale varchar(35) NOT NULL,
    active tinyint NOT NULL
) ENGINE=InnoDB {$wpdb->get_charset_collate()}");

$source_row = static function (string $type, int $id, int $group, string $language) use ($wpdb, $source): void {
    if ($wpdb->insert($source, ['element_type' => $type, 'element_id' => $id, 'trid' => $group, 'language_code' => $language, 'source_language_code' => $language === 'it' ? null : 'it']) === false) {
        throw new RuntimeException('Could not insert the isolated WPML source fixture.');
    }
};
$make_post = static function (string $title, string $type = 'post', int $parent = 0) use (&$created_posts, $test_result): int {
    $post_id = $test_result(wp_insert_post(['post_title' => $title, 'post_type' => $type, 'post_status' => 'publish', 'post_parent' => $parent], true));
    $created_posts[] = $post_id;

    return $post_id;
};
$make_term = static function (string $name) use (&$created_terms, $test_result): array {
    $term = $test_result(wp_insert_term($name, 'category'));
    $created_terms[] = (int) $term['term_id'];

    return $term;
};
$source_snapshot = static function () use ($wpdb, $source, $languages): string {
    return hash('sha256', serialize([
        $wpdb->get_results("SELECT * FROM {$source} ORDER BY translation_id", ARRAY_A),
        $wpdb->get_results("SELECT * FROM {$languages} ORDER BY code", ARRAY_A),
        get_option('icl_sitepress_settings'),
    ]));
};

try {
    $test_result(update_settings([
        'languages' => ['it' => ['name' => 'Italiano', 'locale' => 'it_IT'], 'en' => ['name' => 'English', 'locale' => 'en_US'], 'fr' => ['name' => 'Français', 'locale' => 'fr_FR']],
        'default_language' => 'it', 'post_types' => ['post', 'page'], 'taxonomies' => ['category', 'post_tag'],
        'url_mode' => 'directory', 'prefix_default' => false,
    ]));
    update_option('icl_sitepress_settings', ['default_language' => 'it', 'language_negotiation_type' => 1, 'urls' => ['directory_for_default_language' => false]], false);
    delete_option(Corsivo\Multilingual\WPML_MIGRATION_OPTION);
    foreach (['it' => ['Italian', 'it_IT'], 'en' => ['English', 'en_US'], 'fr' => ['French', 'fr_FR']] as $code => $language) {
        $wpdb->insert($languages, ['code' => $code, 'english_name' => $language[0], 'default_locale' => $language[1], 'active' => 1]);
    }
    remove_action('wp_insert_post', 'Corsivo\\Multilingual\\assign_inserted_post_language', 10);
    remove_action('created_term', 'Corsivo\\Multilingual\\assign_created_term_language', 10);

    $post_it = $make_post('Migration source IT');
    $post_en = $make_post('Migration source EN');
    $wpdb->update($wpdb->posts, ['post_name' => 'migration-source'], ['ID' => $post_it]);
    $wpdb->update($wpdb->posts, ['post_name' => 'migration-source'], ['ID' => $post_en]);
    clean_post_cache($post_it);
    clean_post_cache($post_en);
    $source_row('post_post', $post_it, 10, 'it');
    $source_row('post_post', $post_en, 10, 'en');

    $wpdb->insert($wpdb->terms, ['name' => 'Migration ID gap', 'slug' => 'migration-id-gap']);
    $orphan_term = (int) $wpdb->insert_id;
    $term_it = $make_term('Migration term IT');
    $term_en = $make_term('Migration term EN');
    $test_check((int) $term_it['term_id'] !== (int) $term_it['term_taxonomy_id'], true, 'The fixture exercises distinct term and term-taxonomy IDs');
    $source_row('tax_category', (int) $term_it['term_taxonomy_id'], 20, 'it');
    $source_row('tax_category', (int) $term_en['term_taxonomy_id'], 20, 'en');

    $parent_it = $make_post('Migration parent IT', 'page');
    $parent_en = $make_post('Migration parent EN', 'page');
    $child_it = $make_post('Migration child IT', 'page', $parent_it);
    $child_en = $make_post('Migration child EN', 'page', $parent_en);
    $source_row('post_page', $parent_it, 30, 'it');
    $source_row('post_page', $parent_en, 30, 'en');
    $source_row('post_page', $child_it, 40, 'it');
    $source_row('post_page', $child_en, 40, 'en');

    $existing_it = $make_post('Migration existing IT');
    $new_en = $make_post('Migration existing EN');
    $existing = $test_result(assign_language('post', $existing_it, 'it'));
    $source_row('post_post', $existing_it, 50, 'it');
    $source_row('post_post', $new_en, 50, 'en');
    $conflicting = $make_post('Migration conflicting');
    $conflicting_relationship = $test_result(assign_language('post', $conflicting, 'fr'));
    $source_row('post_post', $conflicting, 60, 'en');
    $wrong_type_post = $make_post('Migration wrong group type');
    $wrong_type_term = $make_term('Migration wrong group term');
    $source_row('post_post', $wrong_type_post, 70, 'it');
    $source_row('tax_category', (int) $wrong_type_term['term_taxonomy_id'], 70, 'en');
    $source_row('post_post', 999999999, 80, 'it');

    add_action('wp_insert_post', 'Corsivo\\Multilingual\\assign_inserted_post_language', 10, 3);
    add_action('created_term', 'Corsivo\\Multilingual\\assign_created_term_language', 10, 3);

    $source_before = $source_snapshot();
    $settings_before = Corsivo\Multilingual\get_settings();
    $relationships_before = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Corsivo\Multilingual\relationship_table());
    $plan = $test_result(wpml_migration_plan(0, 3));
    $test_check(count($plan['groups']), 3, 'Dry-run respects the group batch limit');
    $test_check($plan['complete'], false, 'Dry-run reports a resumable next cursor');
    $test_check($plan['settings']['languages']['it']['locale'], 'it_IT', 'Dry-run maps WPML language locales');
    $test_check($plan['settings']['url_mode'], 'directory', 'Dry-run maps directory URL negotiation');
    $test_check(Corsivo\Multilingual\get_settings(), $settings_before, 'Dry-run never writes plugin settings');
    $test_check((int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Corsivo\Multilingual\relationship_table()), $relationships_before, 'Dry-run never writes relationships');
    $test_check($source_snapshot(), $source_before, 'Dry-run leaves WPML source rows and settings untouched');
    $plan_tail = $test_result(wpml_migration_plan($plan['cursor'], 100));
    $error_codes = array_column(array_filter($plan_tail['groups'], static fn($group) => isset($group['error'])), 'error');
    $test_check(in_array('corsivo_wpml_existing_relationship', $error_codes, true), true, 'Dry-run reports existing relationship conflicts');
    $test_check(in_array('corsivo_wpml_group_conflict', $error_codes, true), true, 'Dry-run rejects groups with mixed native object types');
    $test_check(in_array('corsivo_wpml_post_type', $error_codes, true), true, 'Dry-run reports missing source objects');

    $storage = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', Corsivo\Multilingual\relationship_table()), ARRAY_A);
    if (strtolower($storage['Engine']) !== 'innodb') {
        $test_check(start_wpml_migration(true)->get_error_code(), 'corsivo_wpml_transactional_storage', 'Migration refuses nontransactional translation storage before importing');
        $test_check(Corsivo\Multilingual\get_settings(), $settings_before, 'A storage preflight failure preserves settings');
        $test_check($wpdb->query('ALTER TABLE ' . Corsivo\Multilingual\relationship_table() . ' ENGINE=InnoDB') !== false, true, 'The explicitly authorized isolated translation table conversion succeeds');
    }
    $started = $test_result(start_wpml_migration(true));
    $run_id = $started['run_id'];
    $test_check($started['status'], 'importing', 'Starting a migration stores resumable progress');
    $test_check(Corsivo\Multilingual\get_settings()['languages']['it']['name'], 'Italian', 'An explicit import option applies proposed language settings');
    $test_check(is_wp_error(start_wpml_migration()), true, 'An active run cannot be replaced accidentally');
    $first = $test_result(run_wpml_migration_batch(1));
    $test_check($first['cursor'], 10, 'The first import batch stores its group cursor');
    $test_check($first['created'], 2, 'The first group creates exactly its missing relationships');
    $test_check(get_relationship('post', $post_it)['translation_group'], get_relationship('post', $post_en)['translation_group'], 'Post translations retain native IDs and share a new group');
    $test_check(get_post_field('post_name', $post_it), get_post_field('post_name', $post_en), 'Import preserves identical translated slugs');
    $held = Corsivo\Multilingual\acquire_wpml_migration_lock();
    $test_check(run_wpml_migration_batch(1)->get_error_code(), 'corsivo_wpml_busy', 'Concurrent import batches are refused');
    Corsivo\Multilingual\release_wpml_migration_lock($held);
    for ($batch = 0; $batch < 20; ++$batch) {
        $state = $test_result(run_wpml_migration_batch(2));
        if ($state['status'] === 'complete') {
            break;
        }
    }
    $test_check($state['status'], 'complete', 'Bounded import batches finish without scanning the whole source per request');
    $test_check($state['created'], 9, 'Import journals only newly created relationships');
    $test_check($state['groups_failed'], 3, 'Import reports each conflicting or invalid source group');
    $test_check(get_relationship('term', (int) $term_en['term_id'])['language'], 'en', 'WPML term-taxonomy IDs are converted to native term IDs');
    $test_check(get_relationship('post', $parent_en)['language'], 'en', 'Parent translation language is validated against the WPML source');
    $test_check(get_relationship('post', $child_en)['language'], 'en', 'Child translations can follow their parent in a later batch');
    $test_check(get_relationship('post', $existing_it), $existing, 'Import preserves pre-existing compatible Corsivo relationships');
    $test_check(get_relationship('post', $new_en)['translation_group'], $existing['translation_group'], 'Missing group members can join an existing compatible translation group');
    $test_check(get_relationship('post', $conflicting), $conflicting_relationship, 'Conflicting pre-existing relationships are never overwritten');
    $test_check(get_relationship('post', $wrong_type_post), null, 'Invalid groups never import partial relationships');
    $test_check($source_snapshot(), $source_before, 'Completed import leaves every WPML source row and setting untouched');

    $modified = $test_result(assign_language('post', $post_en, 'fr'));
    $settings_imported = Corsivo\Multilingual\get_settings();
    for ($batch = 0; $batch < 20; ++$batch) {
        $rollback = $test_result(Corsivo\Multilingual\rollback_wpml_migration_batch(2));
        if ($rollback['status'] === 'rolled_back') {
            break;
        }
    }
    $test_check($rollback['status'], 'rolled_back', 'Rollback is bounded and resumable');
    $test_check($rollback['removed'], 8, 'Rollback removes only unchanged relationships created by the current run');
    $test_check($rollback['preserved'], 1, 'Rollback reports relationships changed after import');
    $test_check(get_relationship('post', $post_en), $modified, 'Rollback preserves user edits made after import');
    $test_check(get_relationship('post', $existing_it), $existing, 'Rollback preserves relationships that existed before import');
    $test_check(get_relationship('post', $post_it), null, 'Rollback removes its own unchanged post relationship');
    $test_check(get_relationship('term', (int) $term_it['term_id']), null, 'Rollback removes its own unchanged term relationship');
    $test_check(Corsivo\Multilingual\get_settings(), $settings_imported, 'Rollback leaves explicitly applied settings in place');
    $test_check((bool) get_post($post_it), true, 'Rollback never deletes native content');
    $test_check($source_snapshot(), $source_before, 'Rollback never modifies WPML source content or settings');

    $stale_group = $test_result(Corsivo\Multilingual\wpml_migration_group(50, Corsivo\Multilingual\get_settings()));
    $test_result(assign_language('post', $existing_it, 'fr'));
    $conflict = Corsivo\Multilingual\import_wpml_group($stale_group, ['run_id' => $run_id]);
    $test_check($conflict->get_error_code(), 'corsivo_wpml_group_changed', 'Import rechecks existing members inside the transaction');
    $test_check(get_relationship('post', $new_en), null, 'A concurrent source reassignment prevents partial import');
    $test_result(assign_language('post', $existing_it, 'it'));

    $failed_read_state = get_option(Corsivo\Multilingual\WPML_MIGRATION_OPTION);
    $failed_read_state['status'] = 'complete';
    update_option(Corsivo\Multilingual\WPML_MIGRATION_OPTION, $failed_read_state, false);
    $journal_read_failure = static function (string $query): string {
        return str_starts_with($query, 'SELECT journal_id, object_type, object_id, language, translation_group FROM ' . Corsivo\Multilingual\wpml_migration_journal())
            ? 'SELECT FROM' : $query;
    };
    $previous_suppression = $wpdb->suppress_errors(true);
    add_filter('query', $journal_read_failure);
    try {
        $failed_rollback = Corsivo\Multilingual\rollback_wpml_migration_batch(2);
    } finally {
        remove_filter('query', $journal_read_failure);
        $wpdb->suppress_errors($previous_suppression);
    }
    $test_check($failed_rollback->get_error_code(), 'corsivo_wpml_journal_read', 'A journal read failure is reported instead of treated as an empty journal');
    $test_check(get_option(Corsivo\Multilingual\WPML_MIGRATION_OPTION)['status'], 'rolling_back', 'A failed journal read keeps rollback resumable');
} finally {
    add_action('wp_insert_post', 'Corsivo\\Multilingual\\assign_inserted_post_language', 10, 3);
    add_action('created_term', 'Corsivo\\Multilingual\\assign_created_term_language', 10, 3);
    foreach ($created_posts as $post_id) {
        wp_delete_post($post_id, true);
    }
    foreach ($created_terms as $term_id) {
        wp_delete_term($term_id, 'category');
    }
    if ($orphan_term) {
        $wpdb->delete($wpdb->terms, ['term_id' => $orphan_term], ['%d']);
    }
    $wpdb->query("DELETE FROM {$source}");
    $wpdb->query("DELETE FROM {$languages}");
    if ($run_id) {
        $wpdb->delete(Corsivo\Multilingual\wpml_migration_journal(), ['run_id' => $run_id], ['%s']);
    }
    if ($old_run === false) {
        delete_option(Corsivo\Multilingual\WPML_MIGRATION_OPTION);
    } else {
        update_option(Corsivo\Multilingual\WPML_MIGRATION_OPTION, $old_run, false);
    }
    if ($old_wpml === false) {
        delete_option('icl_sitepress_settings');
    } else {
        update_option('icl_sitepress_settings', $old_wpml, false);
    }
    $test_result(update_settings($old_settings));
}

echo wp_json_encode(['passed' => count($checks), 'checks' => $checks], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
