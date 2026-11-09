<?php

use function Corsivo\Multilingual\acquire_translation_lock;
use function Corsivo\Multilingual\assign_language;
use function Corsivo\Multilingual\create_post_translation;
use function Corsivo\Multilingual\get_relationship;
use function Corsivo\Multilingual\get_translations;
use function Corsivo\Multilingual\insert_post;
use function Corsivo\Multilingual\insert_term;
use function Corsivo\Multilingual\link_post_translation;
use function Corsivo\Multilingual\object_language;
use function Corsivo\Multilingual\perform_translation_editor_action;
use function Corsivo\Multilingual\post_translation_state;
use function Corsivo\Multilingual\release_translation_lock;
use function Corsivo\Multilingual\translation_source_fingerprint;
use function Corsivo\Multilingual\unlink_post_translation;

if (!defined('WP_CLI') || !WP_CLI || !defined('CORSIVO_MULTILINGUAL_TEST_RUNTIME') || !CORSIVO_MULTILINGUAL_TEST_RUNTIME
    || !str_starts_with(DB_NAME, 'corsivo_multilingual_phase1_') || $GLOBALS['wpdb']->prefix !== 'cmtest_') {
    throw new RuntimeException('An isolated Corsivo test runtime is required.');
}

$checks = [];
$posts = [];
$terms = [];
$users = [];
$prefix = 'editor-' . substr(wp_generate_uuid4(), 0, 8);
$original_user = get_current_user_id();
$original_submission = $_POST;
$original_redirect = $GLOBALS['corsivo_translation_editor_redirect'] ?? null;
$administrator = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0];
wp_set_current_user($administrator);
$_POST = [];
unset($GLOBALS['corsivo_translation_editor_redirect']);

$check = static function ($actual, $expected, $label) use (&$checks) {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': expected ' . wp_json_encode($expected) . ', received ' . wp_json_encode($actual));
    }
    $checks[] = $label;
};
$valid = static function ($result) {
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_code() . ': ' . $result->get_error_message());
    }
    return $result;
};
$make_post = static function ($suffix, $language = 'it', $arguments = []) use (&$posts, $prefix, $valid) {
    $id = $valid(insert_post(array_merge(['post_title' => $prefix . $suffix, 'post_name' => $prefix . $suffix, 'post_type' => 'page', 'post_status' => 'publish'], $arguments), $language));
    $posts[] = $id;
    return $id;
};
$translate = static function ($source, $language) use (&$posts, $valid) {
    $id = $valid(create_post_translation($source, $language));
    $posts[] = $id;
    return $id;
};

try {
    register_post_meta('page', 'editor_public_note', ['type' => 'string', 'single' => true, 'show_in_rest' => true]);
    register_post_meta('page', '_editor_secret', ['type' => 'string', 'single' => true, 'show_in_rest' => true]);
    $parent = $make_post('-parent');
    $parent_en = $translate($parent, 'en');
    $content = '<!-- wp:paragraph --><p>It\'s <strong>native</strong> \\ content.</p><!-- /wp:paragraph -->';
    $source = $make_post('-source', 'it', ['post_parent' => $parent, 'post_content' => wp_slash($content), 'post_excerpt' => 'Excerpt', 'post_password' => 'translation-password']);
    update_post_meta($source, 'editor_public_note', wp_slash('Copy \\ me'));
    update_post_meta($source, '_editor_secret', 'Do not copy');
    update_post_meta($source, '_edit_lock', '123:1');
    update_post_meta($source, '_wp_page_template', 'default');
    $target = $translate($source, 'en');
    $check(get_post_status($target), 'draft', 'Translations start as drafts');
    $check(get_post_field('post_content', $target), $content, 'Gutenberg content and escaping survive cloning');
    $check(get_post_field('post_excerpt', $target), 'Excerpt', 'The excerpt is copied');
    $check(get_post_field('post_password', $target), 'translation-password', 'Translations preserve password protection when later published');
    $check((int) get_post_field('post_parent', $target), $parent_en, 'Translated parent is mapped');
    $check(object_language('post', $target), 'en', 'The target language is assigned');
    $check(get_translations('post', $source)['en'], $target, 'The new post shares the translation group');
    $check(create_post_translation($source, 'en'), $target, 'Repeated creation returns the existing translation');
    $check(get_post_meta($target, 'editor_public_note', true), 'Copy \\ me', 'Approved metadata is copied without losing slashes');
    $check(get_post_meta($target, '_editor_secret', true), '', 'Protected registered metadata is excluded');
    $check(get_post_meta($target, '_edit_lock', true), '', 'Editor locks are not copied');
    $check(get_post_meta($target, '_wp_page_template', true), 'default', 'The native page template is preserved');
    $check(post_translation_state($target)['source_changed'], false, 'A new translation records the source fingerprint');
    wp_update_post(['ID' => $source, 'post_title' => 'Changed source title']);
    $check(post_translation_state($target)['source_changed'], true, 'Source edits mark translations stale');
    $valid(perform_translation_editor_action($target, ['action' => 'review']));
    $check(post_translation_state($target)['source_changed'], false, 'Review acknowledges the current source');
    $check(post_translation_state($target)['reviewed'], true, 'Review state is recorded');
    $before = translation_source_fingerprint($source);
    update_post_meta($source, '_edit_lock', '456:1');
    $check(translation_source_fingerprint($source), $before, 'Editor locks do not mark content stale');
    $missing_parent = $translate($source, 'fr');
    $check((int) get_post_field('post_parent', $missing_parent), 0, 'An untranslated parent is not reused across languages');
    $check(get_post_meta($missing_parent, '_corsivo_translation_missing', true)['parent'], true, 'An untranslated parent is reported');
    $classic = $make_post('-classic', 'it', ['post_content' => wp_slash('<p>Classic \\ editor: <em>text</em></p>')]);
    $classic_en = $translate($classic, 'en');
    $check(get_post_field('post_content', $classic_en), get_post_field('post_content', $classic), 'Classic content is copied verbatim');
    $classic_form = $make_post('-classic-form', 'it', ['post_status' => 'draft', 'post_content' => '<p>Previously saved content.</p>']);
    $submitted_content = '<p>The latest Classic edit: <strong>saved before translation</strong> \\ path.</p>';
    $_POST = [
        '_corsivo_translation_nonce' => wp_create_nonce('corsivo_translation_editor_' . $classic_form),
        'corsivo_post_language' => 'it',
        'corsivo_translation_create' => 'en',
    ];
    $valid(wp_update_post(wp_slash(['ID' => $classic_form, 'post_content' => $submitted_content, 'post_title' => 'Latest Classic title']), true));
    $classic_created = get_translations('post', $classic_form)['en'] ?? 0;
    if ($classic_created) {
        $posts[] = $classic_created;
    }
    $check($classic_created > 0 && get_post_status($classic_created) === 'draft', true, 'The native Classic save hook creates a translated draft');
    $check(get_post_field('post_content', $classic_created), $submitted_content, 'Classic save translates the content just saved, including its escaping');
    $check(get_post_field('post_title', $classic_created), 'Latest Classic title', 'Classic save copies the latest title rather than the previous post snapshot');
    $classic_source_url = get_edit_post_link($classic_form, 'raw');
    $check(apply_filters('redirect_post_location', $classic_source_url, $classic_form), get_edit_post_link($classic_created, 'raw'), 'Classic submission redirects to the translated post native editor');
    unset($GLOBALS['corsivo_translation_editor_redirect']);
    $_POST['_corsivo_translation_nonce'] = 'invalid-classic-form-nonce';
    $_POST['corsivo_translation_create'] = 'fr';
    $valid(wp_update_post(['ID' => $classic_form, 'post_title' => 'Save without a valid translation nonce'], true));
    $check(isset(get_translations('post', $classic_form)['fr']), false, 'Classic save does not create a translation when its nonce is invalid');
    $check(apply_filters('redirect_post_location', $classic_source_url, $classic_form), $classic_source_url, 'An invalid Classic nonce preserves the native save redirect');
    $_POST = [];
    $subscriber = $valid(wp_insert_user(['user_login' => $prefix . '-subscriber', 'user_pass' => wp_generate_password(32), 'role' => 'subscriber']));
    $users[] = $subscriber;
    wp_set_current_user($subscriber);
    $_POST = [
        '_corsivo_translation_nonce' => wp_create_nonce('corsivo_translation_editor_' . $classic_form),
        'corsivo_post_language' => 'it',
        'corsivo_translation_create' => 'fr',
    ];
    $valid(wp_update_post(['ID' => $classic_form, 'post_title' => 'Save hook with insufficient permissions'], true));
    $check(isset(get_translations('post', $classic_form)['fr']), false, 'A valid Classic nonce cannot bypass the post edit capability');
    $check(apply_filters('redirect_post_location', $classic_source_url, $classic_form), $classic_source_url, 'A forbidden Classic translation does not replace the native redirect');
    $_POST = [];
    wp_set_current_user($administrator);
    $collision = $make_post('-collision', 'en');
    $collision_source = $make_post('-collision', 'it');
    $collision_target = $translate($collision_source, 'en');
    $check(get_post_field('post_name', $collision_target), $prefix . '-collision-2', 'An existing target-language slug receives a native suffix');
    $blocked = $make_post('-lock');
    $lock = $valid(acquire_translation_lock($blocked));
    $check(create_post_translation($blocked, 'en')->get_error_code(), 'corsivo_translation_busy', 'Concurrent creation is blocked by an atomic lock');
    release_translation_lock($lock);
    $unblocked = $translate($blocked, 'en');
    $check(get_post_status($unblocked), 'draft', 'The lock is released after use');
    $link_source = $make_post('-link');
    $link_target = $make_post('-link-target', 'en');
    $check($valid(link_post_translation($link_source, $link_target, 'en')), $link_target, 'An existing standalone translation can be linked');
    $steal_source = $make_post('-steal');
    $check(link_post_translation($steal_source, $link_target, 'en')->get_error_code(), 'corsivo_target_already_linked', 'Linked posts cannot be stolen from another group');
    $check(link_post_translation($steal_source, $link_target, 'fr')->get_error_code(), 'corsivo_target_language_mismatch', 'Linking does not silently change the target language');
    $valid(unlink_post_translation($link_source, $link_target));
    $check(get_translations('post', $link_source), ['it' => $link_source], 'Unlink removes only the requested relationship');
    $check(get_translations('post', $link_target), ['en' => $link_target], 'An unlinked post keeps its language');
    $check(get_post_meta($link_target, '_corsivo_translation_source', true), '', 'Unlink removes source tracking');
    $check(get_post_status($link_target), 'publish', 'Unlink preserves the translated content');
    $valid(link_post_translation($link_source, $link_target, 'en'));
    $valid(unlink_post_translation($link_target, $link_source));
    $check(get_post_meta($link_target, '_corsivo_translation_source', true), '', 'Unlinking the source clears stale references on its former translations');
    $failed_source = $make_post('-failed');
    update_post_meta($failed_source, 'editor_public_note', 'Fail this copy');
    $fail_copy = static function ($value, $object_id, $key) use ($failed_source) {
        return $key === 'editor_public_note' && $object_id !== $failed_source ? false : $value;
    };
    add_filter('add_post_metadata', $fail_copy, 10, 3);
    try {
        $check(create_post_translation($failed_source, 'en')->get_error_code(), 'corsivo_meta_copy_failed', 'Metadata copy failures are reported');
    } finally {
        remove_filter('add_post_metadata', $fail_copy, 10);
    }
    $check(get_translations('post', $failed_source), ['it' => $failed_source], 'A failed clone removes its partially-created post and relationship');
    $server = rest_get_server();
    $request = new WP_REST_Request('GET', '/corsivo-multilingual/v1/posts/' . $source . '/translations');
    $check($server->dispatch($request)->get_status(), 200, 'Editors can read their translation panel');
    $request = new WP_REST_Request('POST', '/corsivo-multilingual/v1/posts/' . $classic . '/translations');
    $request->set_param('target_language', 'en');
    $response = $server->dispatch($request);
    $check($response->get_data()['target_id'], $classic_en, 'REST creation is idempotent');
    $check(str_contains($response->get_data()['edit_url'], 'post=' . $classic_en), true, 'REST returns the native post editor URL');
    wp_set_current_user(0);
    $check($server->dispatch(new WP_REST_Request('GET', '/corsivo-multilingual/v1/posts/' . $source . '/translations'))->get_status(), 401, 'Anonymous users cannot read the editor translation API');
    $check(perform_translation_editor_action($source, ['action' => 'create', 'target_language' => 'fr'])->get_error_code(), 'corsivo_translation_forbidden', 'Direct editor actions enforce capabilities');
} finally {
    $_POST = [];
    wp_set_current_user($administrator);
    foreach (array_reverse(array_unique($posts)) as $post_id) {
        wp_delete_post($post_id, true);
    }
    foreach ($terms as $term) {
        wp_delete_term($term['id'], $term['taxonomy']);
    }
    unregister_post_meta('page', 'editor_public_note');
    unregister_post_meta('page', '_editor_secret');
    if ($users) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        foreach ($users as $user_id) {
            wp_delete_user($user_id);
        }
    }
    $_POST = $original_submission;
    if ($original_redirect === null) {
        unset($GLOBALS['corsivo_translation_editor_redirect']);
    } else {
        $GLOBALS['corsivo_translation_editor_redirect'] = $original_redirect;
    }
    wp_set_current_user($original_user);
}

echo '@@CM_EDITOR_REPORT@@' . wp_json_encode(['checks' => $checks]) . PHP_EOL;
