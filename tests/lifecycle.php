<?php

use function Corsivo\Multilingual\clear_plugin_events;
use function Corsivo\Multilingual\resume_translation_jobs;
use function Corsivo\Multilingual\translation_job_option;

if (!defined('WP_CLI') || !WP_CLI || !defined('CORSIVO_MULTILINGUAL_TEST_RUNTIME') || !CORSIVO_MULTILINGUAL_TEST_RUNTIME || !str_starts_with(DB_NAME, 'corsivo_multilingual_phase1_') || $GLOBALS['wpdb']->prefix !== 'cmtest_') {
    throw new RuntimeException('An isolated Corsivo test runtime is required.');
}

$checks = 0;
$check = static function ($actual, $expected, string $label) use (&$checks): void {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': ' . wp_json_encode($actual));
    }
    ++$checks;
};
$jobs = [];
$cron = get_option('cron');
$original_settings = Corsivo\Multilingual\get_settings();
$race_post = 0;
$relationship_race = null;
try {
    foreach (['queued', 'running', 'completed', 'failed', 'conflict'] as $status) {
        $id = wp_generate_uuid4();
        $jobs[$status] = $id;
        add_option(translation_job_option($id), ['id' => $id, 'status' => $status, 'updated_at' => time()], '', false);
    }
    resume_translation_jobs();
    foreach ($jobs as $status => $id) {
        $hook = in_array($status, ['queued', 'running'], true) ? 'corsivo_multilingual_translate' : 'corsivo_multilingual_expire_job';
        $check((bool) wp_next_scheduled($hook, [$id]), true, 'Reactivation resumes ' . $status);
    }
    wp_schedule_single_event(time() + 60, 'unrelated_test_event');
    clear_plugin_events();
    foreach ($jobs as $id) {
        $check(wp_next_scheduled('corsivo_multilingual_translate', [$id]), false, 'Deactivation clears pending work');
        $check(wp_next_scheduled('corsivo_multilingual_expire_job', [$id]), false, 'Deactivation clears expiration');
    }
    $check((bool) wp_next_scheduled('unrelated_test_event'), true, 'Other plugin schedules preserved');
    $protected = Corsivo\Multilingual\translation_protected_text('Titolo %%title%% — %s e {{name}}');
    $check(array_values($protected['tokens']), ['%%title%%', '%s', '{{name}}'], 'SEO and formatting tokens remain indivisible');
    $policies = Corsivo\Multilingual\post_meta_policies('page');
    $check($policies['_yoast_wpseo_title'], 'translate', 'SEO title translated');
    $check(isset($policies['_yoast_wpseo_canonical']), false, 'Canonical never copied across languages');
    $GLOBALS['sitepress'] = true;
    $check(Corsivo\Multilingual\start_wpml_migration()->get_error_code(), 'corsivo_wpml_active', 'Active WPML cannot start migration');
    $check(Corsivo\Multilingual\run_wpml_migration_batch()->get_error_code(), 'corsivo_wpml_active', 'Active WPML cannot continue migration');
    unset($GLOBALS['sitepress']);

    $settings_result = Corsivo\Multilingual\update_settings([
        'languages' => array_replace($original_settings['languages'], [
            'it' => ['name' => 'Italiano', 'locale' => 'it_IT'],
            'en' => ['name' => 'English', 'locale' => 'en_US'],
            'fr' => ['name' => 'Français', 'locale' => 'fr_FR'],
        ]),
        'post_types' => array_values(array_unique(array_merge($original_settings['post_types'], ['post']))),
    ]);
    if (is_wp_error($settings_result)) {
        throw new RuntimeException($settings_result->get_error_message());
    }
    $race_post = Corsivo\Multilingual\insert_post(['post_title' => 'Relationship race fixture', 'post_status' => 'draft'], 'it');
    if (is_wp_error($race_post)) {
        throw new RuntimeException($race_post->get_error_message());
    }
    $relationship_race = static function ($valid, $type, $object_id, $language) use ($race_post) {
        if ($type === 'post' && $object_id === $race_post && $language === 'fr') {
            $GLOBALS['wpdb']->update(Corsivo\Multilingual\relationship_table(), ['language' => 'en'], ['object_type' => 'post', 'object_id' => $race_post]);
            Corsivo\Multilingual\invalidate_relationship_cache('post', $race_post);
        }
        return $valid;
    };
    add_filter('corsivo_multilingual_validate_assignment', $relationship_race, 100, 4);
    $conflict = Corsivo\Multilingual\assign_language('post', $race_post, 'fr');
    remove_filter('corsivo_multilingual_validate_assignment', $relationship_race, 100);
    $check($conflict->get_error_code(), 'corsivo_relationship_conflict', 'Concurrent reassignment is reported');
    $check(Corsivo\Multilingual\get_relationship('post', $race_post)['language'], 'en', 'Concurrent assignment is preserved and reloaded');
    $relationship_race = static function ($valid, $type, $object_id) use ($race_post) {
        if ($type === 'post' && $object_id === $race_post) {
            $GLOBALS['wpdb']->delete(Corsivo\Multilingual\relationship_table(), ['object_type' => 'post', 'object_id' => $race_post]);
            Corsivo\Multilingual\invalidate_relationship_cache('post', $race_post);
        }
        return $valid;
    };
    add_filter('corsivo_multilingual_validate_assignment', $relationship_race, 100, 4);
    $conflict = Corsivo\Multilingual\assign_language('post', $race_post, 'fr');
    remove_filter('corsivo_multilingual_validate_assignment', $relationship_race, 100);
    $check($conflict->get_error_code(), 'corsivo_relationship_conflict', 'Concurrent relationship deletion is reported');
    $check(Corsivo\Multilingual\get_relationship('post', $race_post), null, 'A zero-row update never fabricates a cached relationship');
} finally {
    unset($GLOBALS['sitepress']);
    if ($relationship_race) {
        remove_filter('corsivo_multilingual_validate_assignment', $relationship_race, 100);
    }
    if (is_int($race_post) && $race_post) {
        wp_delete_post($race_post, true);
    }
    Corsivo\Multilingual\update_settings($original_settings);
    foreach ($jobs as $id) {
        delete_option(translation_job_option($id));
    }
    update_option('cron', $cron);
}
WP_CLI::success($checks . ' lifecycle and integration assertions passed.');
