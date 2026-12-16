<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function register_editor_hooks(): void
{
    add_action('rest_api_init', __NAMESPACE__ . '\register_translation_editor_routes');
    add_action('enqueue_block_editor_assets', __NAMESPACE__ . '\enqueue_translation_editor');
    add_action('add_meta_boxes', __NAMESPACE__ . '\add_translation_meta_box', 10, 2);
    add_action('post_submitbox_misc_actions', __NAMESPACE__ . '\render_classic_editor_language');
    add_action('save_post', __NAMESPACE__ . '\save_translation_meta_box', 30, 3);
    add_filter('redirect_post_location', __NAMESPACE__ . '\redirect_translation_editor');
    add_action('admin_notices', __NAMESPACE__ . '\translation_editor_notice');
}

function translation_editor_permission(\WP_REST_Request $request)
{
    $post = get_post((int) $request['id']);
    if (!$post || !in_array($post->post_type, get_settings()['post_types'], true)) {
        return new \WP_Error('corsivo_invalid_post', __('The post is not available for translation.', 'corsivo-multilingual'), ['status' => 404]);
    }
    if (!current_user_can('edit_post', $post->ID)) {
        return new \WP_Error('corsivo_translation_forbidden', __('You cannot edit this post.', 'corsivo-multilingual'), ['status' => rest_authorization_required_code()]);
    }

    return true;
}

function register_translation_editor_routes(): void
{
    register_rest_route('corsivo-multilingual/v1', '/posts/(?P<id>\d+)/translations/search', [
        'methods' => \WP_REST_Server::READABLE,
        'permission_callback' => __NAMESPACE__ . '\translation_editor_permission',
        'callback' => __NAMESPACE__ . '\search_translation_candidates',
        'args' => [
            'id' => ['type' => 'integer', 'minimum' => 1],
            'target_language' => ['type' => 'string', 'required' => true, 'enum' => array_keys(get_languages())],
            'search' => ['type' => 'string', 'required' => true, 'minLength' => 1, 'maxLength' => 150],
            'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
        ],
    ]);

    register_rest_route('corsivo-multilingual/v1', '/posts/(?P<id>\d+)/translations', [
        'args' => ['id' => ['type' => 'integer', 'minimum' => 1]],
        [
            'methods' => \WP_REST_Server::READABLE,
            'permission_callback' => __NAMESPACE__ . '\translation_editor_permission',
            'callback' => static function ($request) {
                return translation_editor_payload((int) $request['id']);
            },
        ],
        [
            'methods' => \WP_REST_Server::CREATABLE,
            'permission_callback' => __NAMESPACE__ . '\translation_editor_permission',
            'callback' => __NAMESPACE__ . '\update_translation_editor',
            'args' => [
                'action' => ['type' => 'string', 'enum' => ['create', 'link', 'unlink', 'language', 'review', 'translate'], 'default' => 'create'],
                'target_language' => ['type' => 'string', 'default' => ''],
                'target_id' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                'source_id' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                'use_ai' => ['type' => 'boolean', 'default' => false],
            ],
        ],
    ]);
}

function translation_editor_status(string $status): string
{
    return get_post_status_object($status === 'auto-draft' ? 'draft' : $status)->label ?? $status;
}

function search_translation_candidates(\WP_REST_Request $request): array
{
    $post = get_post((int) $request['id']);
    $language = $request['target_language'];
    $search = trim(sanitize_text_field($request['search']));
    if ($search === '' || isset(get_translations('post', $post->ID)[$language])) {
        return ['items' => [], 'more' => false];
    }

    $query = new \WP_Query([
        'post_type' => $post->post_type,
        'post_status' => array_values(get_post_stati(['internal' => false])),
        's' => $search,
        'search_columns' => ['post_title'],
        'posts_per_page' => 15,
        'paged' => (int) $request['page'],
        'ignore_sticky_posts' => true,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
        'corsivo_language' => $language,
        'corsivo_prime_translations' => true,
    ]);
    $items = [];
    foreach ($query->posts as $candidate) {
        if ($candidate->ID === $post->ID || $candidate->post_type !== $post->post_type
            || in_array($candidate->post_status, ['auto-draft', 'trash'], true)
            || !current_user_can('edit_post', $candidate->ID)
            || object_language('post', $candidate->ID) !== $language
            || count(get_translations('post', $candidate->ID)) > 1) {
            continue;
        }
        $items[] = [
            'id' => $candidate->ID,
            'title' => wp_strip_all_tags($candidate->post_title),
            'slug' => $candidate->post_name,
            'status_label' => translation_editor_status($candidate->post_status),
        ];
    }

    return ['items' => $items, 'more' => $query->max_num_pages > (int) $request['page']];
}

function translation_editor_list_url(\WP_Post $post, string $language): string
{
    $url = admin_url($post->post_type === 'post' ? 'edit.php' : 'edit.php?post_type=' . $post->post_type);
    return admin_content_url($url, $language);
}

function translation_editor_payload(int $post_id): array
{
    $post = get_post($post_id);
    $translations = get_translations('post', $post_id);
    _prime_post_caches(array_values($translations), false, false);
    $rows = [];
    foreach (get_languages() as $language => $configuration) {
        $translated_id = $translations[$language] ?? 0;
        $translated = $translated_id ? get_post($translated_id) : null;
        $editable = $translated && current_user_can('edit_post', $translated_id);
        $trashed = $editable && $translated->post_status === 'trash';
        $rows[] = [
            'language' => $language,
            'name' => $configuration['name'],
            'exists' => (bool) $translated,
            'editable' => (bool) $editable,
            'id' => $editable ? $translated_id : 0,
            'status' => $editable ? $translated->post_status : '',
            'status_label' => $editable ? translation_editor_status($translated->post_status) : '',
            'title' => $editable ? wp_strip_all_tags($translated->post_title) : '',
            'edit_url' => $editable && !$trashed ? get_edit_post_link($translated_id, 'raw') : '',
            'trash_url' => $trashed ? add_query_arg('post_status', 'trash', translation_editor_list_url($translated, $language)) : '',
        ];
    }
    $post_type = $post ? get_post_type_object($post->post_type) : null;

    return [
        'id' => $post_id,
        'language' => object_language('post', $post_id),
        'status' => $post ? $post->post_status : '',
        'translations' => $rows,
        'state' => post_translation_state($post_id),
        'note' => (string) apply_filters('corsivo_multilingual_editor_note', '', $post),
        'missing' => get_post_meta($post_id, '_corsivo_translation_missing', true) ?: [],
        'can_create' => $post_type && current_user_can($post_type->cap->create_posts),
        'ai_available' => function_exists(__NAMESPACE__ . '\ai_translation_available') && ai_translation_available(),
        'job_id' => (string) get_post_meta($post_id, '_corsivo_translation_job', true),
    ];
}

function perform_translation_editor_action(int $source_id, array $arguments)
{
    $post = get_post($source_id);
    if (!$post || !in_array($post->post_type, get_settings()['post_types'], true) || !current_user_can('edit_post', $source_id)) {
        return new \WP_Error('corsivo_translation_forbidden', __('You cannot edit this post.', 'corsivo-multilingual'), ['status' => 403]);
    }
    $action = $arguments['action'] ?? 'create';
    $language = (string) ($arguments['target_language'] ?? '');
    $target_id = (int) ($arguments['target_id'] ?? 0);
    $use_ai = !empty($arguments['use_ai']);
    if (in_array($action, ['link', 'unlink'], true) && (!$target_id || !current_user_can('edit_post', $target_id))) {
        return new \WP_Error('corsivo_target_forbidden', __('You cannot edit the selected translation.', 'corsivo-multilingual'), ['status' => 403]);
    }

    if ($action === 'create') {
        $post_type = get_post_type_object($post->post_type);
        if (!current_user_can($post_type->cap->create_posts)) {
            return new \WP_Error('corsivo_create_forbidden', __('You cannot create this type of content.', 'corsivo-multilingual'), ['status' => 403]);
        }
        $existing = get_translations('post', $source_id)[$language] ?? 0;
        if ($existing && !current_user_can('edit_post', $existing)) {
            return new \WP_Error('corsivo_target_forbidden', __('You cannot edit the selected translation.', 'corsivo-multilingual'), ['status' => 403]);
        }
        if ($existing && get_post_status($existing) === 'trash') {
            return new \WP_Error('corsivo_target_trashed', __('Restore the translation from the trash first.', 'corsivo-multilingual'), ['status' => 409]);
        }
        if ($use_ai && (!function_exists(__NAMESPACE__ . '\ai_translation_available') || !ai_translation_available())) {
            return new \WP_Error('corsivo_ai_unavailable', __('Configure an AI provider before requesting a translation.', 'corsivo-multilingual'));
        }
        $result = create_post_translation($source_id, $language);
    } elseif ($action === 'translate') {
        $translation_source = (int) ($arguments['source_id'] ?? 0) ?: (int) get_post_meta($source_id, '_corsivo_translation_source', true);
        if (!$translation_source || !current_user_can('edit_post', $translation_source)) {
            return new \WP_Error('corsivo_source_forbidden', __('You cannot use the selected source post.', 'corsivo-multilingual'), ['status' => 403]);
        }
        if (!function_exists(__NAMESPACE__ . '\\enqueue_translation_job')) {
            return new \WP_Error('corsivo_ai_unavailable', __('Configure an AI provider before requesting a translation.', 'corsivo-multilingual'));
        }
        $result = enqueue_translation_job($translation_source, $source_id);
        if (!is_wp_error($result)) {
            update_post_meta($source_id, '_corsivo_translation_job', $result);
        }
    } elseif ($action === 'link') {
        if (in_array($post->post_status, ['auto-draft', 'trash'], true)) {
            return new \WP_Error('corsivo_invalid_source', __('Save a post before creating its translation.', 'corsivo-multilingual'), ['status' => 409]);
        }
        $result = link_post_translation($source_id, $target_id, $language);
    } elseif ($action === 'unlink') {
        $result = unlink_post_translation($source_id, $target_id);
    } elseif ($action === 'language') {
        $result = assign_language('post', $source_id, $language);
    } elseif ($action === 'review') {
        $state = post_translation_state($source_id);
        if (!$state['source_id'] || !$state['source_exists']) {
            return new \WP_Error('corsivo_missing_source', __('The source post is no longer available.', 'corsivo-multilingual'));
        }
        update_post_meta($source_id, '_corsivo_translation_fingerprint', translation_source_fingerprint($state['source_id']));
        update_post_meta($source_id, '_corsivo_translation_reviewed', '1');
        $result = $source_id;
    } else {
        return new \WP_Error('corsivo_invalid_action', __('The translation action is invalid.', 'corsivo-multilingual'));
    }

    if (is_wp_error($result)) {
        if (!$result->get_error_data()) {
            $result->add_data(['status' => 400]);
        }
        return $result;
    }
    $response = translation_editor_payload($source_id);
    if (in_array($action, ['language', 'link', 'unlink'], true)) {
        $response['edit_url'] = get_edit_post_link($source_id, 'raw');
    }
    if ($action === 'translate') {
        $response['job_id'] = $result;
    }
    if ($action === 'create') {
        $response['target_id'] = $result;
        $response['edit_url'] = get_edit_post_link($result, 'raw');
        if ($use_ai && !$existing && function_exists(__NAMESPACE__ . '\enqueue_translation_job')) {
            $job = enqueue_translation_job($source_id, $result);
            if (is_wp_error($job)) {
                $response['warning'] = $job->get_error_message();
            } else {
                $response['job_id'] = $job;
                update_post_meta($result, '_corsivo_translation_job', $job);
            }
        }
    }

    return $response;
}

function update_translation_editor(\WP_REST_Request $request)
{
    return perform_translation_editor_action((int) $request['id'], $request->get_params());
}

function enqueue_translation_editor(): void
{
    global $post;

    $screen = get_current_screen();
    if (!$screen || !$post instanceof \WP_Post || $screen->base !== 'post'
        || !in_array($post->post_type, get_settings()['post_types'], true) || count(get_languages()) < 2) {
        return;
    }
    enqueue_translation_editor_assets(true);
    $language = object_language('post', $post->ID);
    $config = [
        'id' => $post->ID,
        'type' => $post->post_type,
        'language' => $language,
        'name' => get_languages()[$language]['name'] ?? $language,
        'listUrl' => translation_editor_list_url($post, $language),
    ];
    wp_add_inline_script('corsivo-multilingual-editor', 'window.corsivoTranslationEditor = ' . wp_json_encode($config, JSON_HEX_TAG) . ';', 'before');
}

function enqueue_translation_editor_assets(bool $block_editor): void
{
    $handle = 'corsivo-multilingual-editor';
    $plugin = dirname(__DIR__) . '/corsivo-multilingual.php';
    $assets = dirname(__DIR__) . '/assets/';
    $dependencies = ['wp-api-fetch', 'wp-components', 'wp-dom-ready', 'wp-element', 'wp-hooks', 'wp-i18n'];
    if ($block_editor) {
        $dependencies = array_merge($dependencies, ['wp-data', 'wp-edit-post', 'wp-editor', 'wp-plugins', 'wp-preferences', 'wp-viewport']);
    }
    wp_enqueue_style($handle, plugins_url('assets/editor.css', $plugin), ['wp-components'], (string) filemtime($assets . 'editor.css'));
    wp_enqueue_script($handle, plugins_url('assets/editor.js', $plugin), $dependencies, (string) filemtime($assets . 'editor.js'), true);
    wp_set_script_translations($handle, 'corsivo-multilingual', dirname(__DIR__) . '/languages');
}

function render_translation_editor(\WP_Post $post, bool $compact = false): void
{
    if (!in_array($post->post_type, get_settings()['post_types'], true) || count(get_languages()) < 2
        || !current_user_can('edit_post', $post->ID)) {
        return;
    }
    $language = object_language('post', $post->ID);
    $name = get_languages()[$language]['name'] ?? $language;
    printf(
        '<div data-corsivo-translation-editor="%d" data-compact="%d" data-language="%s" data-name="%s"><strong>%s</strong> %s</div>',
        $post->ID, (int) $compact, esc_attr($language), esc_attr($name), esc_html(strtoupper($language)), esc_html($name)
    );
}

function render_classic_editor_language($post = null): void
{
    if (!$post instanceof \WP_Post || count(get_languages()) < 2 || !in_array($post->post_type, get_settings()['post_types'], true)) {
        return;
    }
    $language = object_language('post', $post->ID);
    $name = get_languages()[$language]['name'] ?? $language;
    printf(
        '<div class="misc-pub-section cml-editor-language">%s <strong>%s</strong> %s</div>',
        esc_html__('Content language', 'corsivo-multilingual'), esc_html(strtoupper($language)), esc_html($name)
    );
}

function add_translation_meta_box(string $post_type, $post): void
{
    if (!$post instanceof \WP_Post || count(get_languages()) < 2 || !in_array($post_type, get_settings()['post_types'], true)
        || (function_exists('use_block_editor_for_post') && use_block_editor_for_post($post))) {
        return;
    }
    enqueue_translation_editor_assets(false);
    add_meta_box('corsivo-translations', __('Translations', 'corsivo-multilingual'), __NAMESPACE__ . '\render_translation_meta_box', $post_type, 'side', 'high');
}

function render_translation_meta_box(\WP_Post $post): void
{
    render_translation_editor($post);
    echo '<noscript>';
    $payload = translation_editor_payload($post->ID);
    wp_nonce_field('corsivo_translation_editor_' . $post->ID, '_corsivo_translation_nonce');
    $sources = array_filter($payload['translations'], static fn($translation) => $translation['edit_url'] && $translation['id'] !== $post->ID);
    $missing = array_filter($payload['translations'], static fn($translation) => !$translation['exists']);
    if ($payload['state']['source_changed']) {
        echo '<p>' . esc_html__('The source changed since this translation was created or reviewed.', 'corsivo-multilingual') . '</p>';
    }
    if ($payload['state']['source_exists']) {
        echo '<p><button class="button" name="corsivo_translation_review" value="1">' . esc_html__('Mark as reviewed', 'corsivo-multilingual') . '</button></p>';
    }
    if ($payload['missing']) {
        echo '<p>' . esc_html__('Some source terms or the parent page have no translation and were not copied.', 'corsivo-multilingual') . '</p>';
    }
    foreach ($payload['translations'] as $translation) {
        if ($translation['language'] === $payload['language']) {
            continue;
        }
        echo '<p><strong>' . esc_html($translation['name']) . '</strong><br>';
        if ($translation['trash_url']) {
            echo '<a href="' . esc_url($translation['trash_url']) . '">' . esc_html__('View trash', 'corsivo-multilingual') . '</a>';
        } elseif ($translation['editable']) {
            echo esc_html($translation['status_label']) . ' ';
            echo '<a href="' . esc_url($translation['edit_url']) . '">' . esc_html__('Open', 'corsivo-multilingual') . '</a>';
        } elseif (!$translation['exists'] && $payload['can_create']) {
            echo '<button class="button" name="corsivo_translation_create" value="' . esc_attr($translation['language']) . '">' . esc_html__('Save and create draft', 'corsivo-multilingual') . '</button>';
        } else {
            echo esc_html__('Translation unavailable for your account.', 'corsivo-multilingual');
        }
        echo '</p>';
    }
    if ($payload['ai_available']) {
        echo '<p><label><input type="checkbox" name="corsivo_translation_ai" value="1"> ' . esc_html__('Translate the new draft with AI', 'corsivo-multilingual') . '</label></p>';
        if ($sources && in_array($post->post_status, ['draft', 'pending'], true)) {
            echo '<p><label>' . esc_html__('AI source', 'corsivo-multilingual') . ' <select name="corsivo_translation_source">';
            foreach ($sources as $source) {
                echo '<option value="' . esc_attr((string) $source['id']) . '"' . selected($payload['state']['source_id'], $source['id'], false) . '>' . esc_html($source['name']) . '</option>';
            }
            echo '</select></label></p><p><button class="button" name="corsivo_translation_retry" value="1">' . esc_html__('Replace this draft with an AI translation', 'corsivo-multilingual') . '</button></p>';
        }
    }
    if ($payload['job_id'] && function_exists(__NAMESPACE__ . '\\get_translation_job')) {
        $job = get_translation_job($payload['job_id']);
        if (!is_wp_error($job)) {
            echo '<p>' . esc_html(sprintf(__('AI translation: %s', 'corsivo-multilingual'), $job['status'])) . '</p>';
        }
    }
    if ($missing || $sources) {
        echo '<details><summary>' . esc_html__('Advanced tools', 'corsivo-multilingual') . '</summary>';
        if ($missing) {
            echo '<p><strong>' . esc_html__('Correct the language of this post', 'corsivo-multilingual') . '</strong></p>';
            echo '<p>' . esc_html__('This changes the language and URL of this post without creating a translation.', 'corsivo-multilingual') . '</p>';
            echo '<p><label for="corsivo-post-language">' . esc_html__('New language', 'corsivo-multilingual') . '</label> ';
            echo '<select id="corsivo-post-language" name="corsivo_post_language">';
            echo '<option value="">' . esc_html__('Choose a language', 'corsivo-multilingual') . '</option>';
            foreach ($missing as $translation) {
                echo '<option value="' . esc_attr($translation['language']) . '">' . esc_html($translation['name']) . '</option>';
            }
            echo '</select></p>';
            echo '<button class="button" name="corsivo_confirm_language" value="1">' . esc_html__('Save and change language', 'corsivo-multilingual') . '</button>';
        }
        foreach ($sources as $translation) {
            echo '<details><summary>' . esc_html(sprintf(__('Unlink %s', 'corsivo-multilingual'), $translation['name'])) . '</summary><p>';
            echo '<button class="button" name="corsivo_translation_unlink" value="' . esc_attr((string) $translation['id']) . '">' . esc_html__('Save and unlink', 'corsivo-multilingual') . '</button></p></details>';
        }
        echo '</details>';
    }
    echo '</noscript>';
}

function save_translation_meta_box(int $post_id, \WP_Post $post, bool $update): void
{
    if (empty($_POST['_corsivo_translation_nonce']) || !is_string($_POST['_corsivo_translation_nonce'])
        || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_corsivo_translation_nonce'])), 'corsivo_translation_editor_' . $post_id)
        || wp_is_post_autosave($post_id) || wp_is_post_revision($post_id)
        || !current_user_can('edit_post', $post_id)
        || !in_array($post->post_type, get_settings()['post_types'], true)) {
        return;
    }
    $arguments = null;
    if (!empty($_POST['corsivo_confirm_language']) && isset($_POST['corsivo_post_language']) && is_string($_POST['corsivo_post_language'])) {
        $arguments = ['action' => 'language', 'target_language' => sanitize_text_field(wp_unslash($_POST['corsivo_post_language']))];
    } elseif (!empty($_POST['corsivo_translation_create']) && is_string($_POST['corsivo_translation_create'])) {
        $arguments = ['action' => 'create', 'target_language' => sanitize_text_field(wp_unslash($_POST['corsivo_translation_create'])), 'use_ai' => !empty($_POST['corsivo_translation_ai'])];
    } elseif (!empty($_POST['corsivo_translation_link']) && is_string($_POST['corsivo_translation_link'])) {
        $language = sanitize_text_field(wp_unslash($_POST['corsivo_translation_link']));
        $arguments = ['action' => 'link', 'target_language' => $language, 'target_id' => absint($_POST['corsivo_translation_existing'][$language] ?? 0)];
    } elseif (!empty($_POST['corsivo_translation_unlink'])) {
        $arguments = ['action' => 'unlink', 'target_id' => absint($_POST['corsivo_translation_unlink'])];
    } elseif (!empty($_POST['corsivo_translation_retry'])) {
        $arguments = ['action' => 'translate', 'source_id' => absint($_POST['corsivo_translation_source'] ?? 0)];
    } elseif (!empty($_POST['corsivo_translation_review'])) {
        $arguments = ['action' => 'review'];
    }
    if (!$arguments) {
        return;
    }
    $response = perform_translation_editor_action($post_id, $arguments);
    if (is_wp_error($response)) {
        save_translation_editor_notice($response->get_error_message());
    } elseif (!empty($response['edit_url'])) {
        $GLOBALS['corsivo_translation_editor_redirect'] = $response['edit_url'];
        if (!empty($response['warning'])) {
            save_translation_editor_notice($response['warning']);
        }
    }
}

function save_translation_editor_notice(string $message): void
{
    set_transient('corsivo_translation_notice_' . get_current_user_id(), $message, MINUTE_IN_SECONDS);
}

function translation_editor_notice(): void
{
    $key = 'corsivo_translation_notice_' . get_current_user_id();
    $notice = get_transient($key);
    if (!is_string($notice) || $notice === '') {
        return;
    }
    delete_transient($key);
    echo '<div class="notice notice-error is-dismissible"><p>' . esc_html($notice) . '</p></div>';
}

function redirect_translation_editor(string $location): string
{
    return $GLOBALS['corsivo_translation_editor_redirect'] ?? $location;
}
