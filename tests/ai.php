<?php

use function Corsivo\Multilingual\apply_translation_segments;
use function Corsivo\Multilingual\assign_language;
use function Corsivo\Multilingual\enqueue_translation_job;
use function Corsivo\Multilingual\extract_translation_segments;
use function Corsivo\Multilingual\get_relationship;
use function Corsivo\Multilingual\get_translation_job;
use function Corsivo\Multilingual\insert_post;
use function Corsivo\Multilingual\run_translation_job;
use function Corsivo\Multilingual\translation_job_option;
use function Corsivo\Multilingual\validate_translation_response;

if (!defined('WP_CLI') || !WP_CLI || !defined('CORSIVO_MULTILINGUAL_TEST_RUNTIME') || !CORSIVO_MULTILINGUAL_TEST_RUNTIME || !str_starts_with(DB_NAME, 'corsivo_multilingual_phase1_') || $GLOBALS['wpdb']->prefix !== 'cmtest_') {
    throw new RuntimeException('An isolated Corsivo test runtime is required.');
}

if (($args[0] ?? '') === 'configure-transactional-storage') {
    foreach ([$GLOBALS['wpdb']->posts, $GLOBALS['wpdb']->postmeta, $GLOBALS['wpdb']->options, Corsivo\Multilingual\relationship_table()] as $table) {
        if ($GLOBALS['wpdb']->query("ALTER TABLE {$table} ENGINE=InnoDB") === false) {
            throw new RuntimeException('The isolated fixture table could not use InnoDB.');
        }
    }
    WP_CLI::success('Isolated posts, postmeta, options, and translation relationship fixture tables now use InnoDB.');
    return;
}

$checks = 0;
$check = static function ($actual, $expected, string $label) use (&$checks): void {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': expected ' . wp_json_encode($expected) . ', received ' . wp_json_encode($actual));
    }
    ++$checks;
};
$valid = static function ($result) {
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_code() . ': ' . $result->get_error_message());
    }
    return $result;
};
$administrator = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) $administrator[0]);
add_filter('corsivo_multilingual_ai_available', '__return_true');
$provider = static function ($response, array $request) {
    return wp_json_encode(['translations' => array_map(static fn(array $segment): array => ['id' => $segment['id'], 'text' => 'EN ' . $segment['text']], $request['segments'])]);
};
add_filter('corsivo_multilingual_ai_translation_response', $provider, 10, 2);

$make_pair = static function (string $content = '<!-- wp:paragraph --><p>Ciao mondo</p><!-- /wp:paragraph -->') use ($valid): array {
    $source = $valid(insert_post(['post_type' => 'post', 'post_title' => 'Ciao %s', 'post_content' => $content, 'post_excerpt' => '<p>Visita https://example.test/ciao e {{name}}.</p>', 'post_status' => 'publish'], 'it'));
    $target = $valid(insert_post(['post_type' => 'post', 'post_title' => 'Bozza', 'post_content' => $content, 'post_status' => 'draft'], 'en', get_relationship('post', $source)['translation_group']));
    return [$source, $target];
};

[$source, $target] = $make_pair('<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>Ciao <strong>mondo</strong> [gallery ids="1,2"] <a href="/it/ciao" title="Vai">Vai</a> <code>const answer = "ciao";</code><span translate="no">Marca</span></p><!-- /wp:paragraph --><!-- wp:image {"id":12} --><figure class="wp-block-image"><img src="/image.jpg" alt="Un gatto"/></figure><!-- /wp:image --><!-- wp:search {"label":"Cerca","placeholder":"Testo","buttonText":"Trova"} /--><!-- wp:code --><pre class="wp-block-code"><code>echo "ciao";</code></pre><!-- /wp:code --></div><!-- /wp:group -->');
$post = get_post($source);
$segments = $valid(extract_translation_segments($post));
$segment_text = implode(' ', array_column($segments, 'text'));
$check(str_contains($segment_text, 'const answer'), false, 'Inline code excluded');
$check(str_contains($segment_text, 'echo'), false, 'Code block excluded');
$check(str_contains($segment_text, 'Marca'), false, 'translate=no excluded');
$check(str_contains($segment_text, 'Cerca'), true, 'Dynamic block textual attributes included');
$check(str_contains($segment_text, '/image.jpg'), false, 'Image source excluded');
$response = $provider(null, ['segments' => array_values($segments)]);
$translations = $valid(validate_translation_response($response, $segments));
$fields = apply_translation_segments($post, $translations);
$check(str_contains($fields['post_content'], '[gallery ids="1,2"]'), true, 'Shortcodes preserved');
$check(str_contains($fields['post_content'], 'href="/it/ciao"'), true, 'Links preserved');
$check(str_contains($fields['post_content'], 'src="/image.jpg"'), true, 'Image URL preserved');
$check(str_contains($fields['post_content'], 'alt="EN Un gatto"'), true, 'Image alt translated');
$check(str_contains($fields['post_content'], '<code>const answer = "ciao";</code>'), true, 'Inline code unchanged');
$check(str_contains($fields['post_content'], '"label":"EN Cerca"'), true, 'Dynamic block attribute translated');
$check(str_contains($fields['post_excerpt'], 'https://example.test/ciao'), true, 'Visible URL preserved');
$check(str_contains($fields['post_excerpt'], '{{name}}'), true, 'Template placeholder preserved');
$check($fields['post_title'], 'EN Ciao %s', 'Printf placeholder preserved');
$bad = json_decode($response, true);
$bad['translations'][0]['text'] = '<script>alert(1)</script>';
$check(is_wp_error(validate_translation_response(wp_json_encode($bad), $segments)), true, 'Markup injection rejected');
$bad['translations'][0]['text'] = 'Translated without the placeholder';
$check(is_wp_error(validate_translation_response(wp_json_encode($bad), $segments)), true, 'Missing placeholder rejected');
$bad = json_decode($response, true);
$bad['translations'][1] = $bad['translations'][0];
$check(is_wp_error(validate_translation_response(wp_json_encode($bad), $segments)), true, 'Duplicate segment rejected');
$check(is_wp_error(validate_translation_response('```json' . $response . '```', $segments)), true, 'Wrapped JSON rejected');
$placeholder_segment = ['id' => 'printf', 'text' => '?CM00000? has ?CM00001? results', 'tokens' => ['?CM00000?' => '%s', '?CM00001?' => '%d']];
$placeholder_response = wp_json_encode(['translations' => [['id' => 'printf', 'text' => '?CM00001? results for ?CM00000?']]]);
$check(is_wp_error(validate_translation_response($placeholder_response, ['printf' => $placeholder_segment])), true, 'Non-positional printf placeholders cannot exchange argument order');
$placeholder_segment['tokens'] = ['?CM00000?' => '%1$s', '?CM00001?' => '%2$d'];
$check(is_wp_error(validate_translation_response($placeholder_response, ['printf' => $placeholder_segment])), false, 'Positional printf placeholders may be reordered');
$placeholder_response = wp_json_encode(['translations' => [['id' => 'printf', 'text' => '?CM00000? ?CM00001? %s']]]);
$check(is_wp_error(validate_translation_response($placeholder_response, ['printf' => $placeholder_segment])), true, 'New raw printf placeholders are rejected');

$unsupported_engine = static function (string $query): string {
    return str_contains($query, 'SELECT ENGINE FROM information_schema.TABLES') ? "SELECT 'MyISAM' AS ENGINE UNION ALL SELECT 'MyISAM'" : $query;
};
add_filter('query', $unsupported_engine);
$unsupported = enqueue_translation_job($source, $target);
$check(is_wp_error($unsupported) ? $unsupported->get_error_code() : '', 'corsivo_ai_requires_innodb', 'Nontransactional tables rejected before job submission');
remove_filter('query', $unsupported_engine);
$job = $valid(enqueue_translation_job($source, $target));
$check($valid(enqueue_translation_job($source, $target)), $job, 'Queued submission idempotent');
$state_before_commit = null;
$observe_commit = static function (string $query) use ($job, &$state_before_commit): string {
    if ($query === 'COMMIT') {
        $state_before_commit = Corsivo\Multilingual\translation_job_record($job);
    }
    return $query;
};
add_filter('query', $observe_commit);
try {
    run_translation_job($job);
} finally {
    remove_filter('query', $observe_commit);
}
$check($state_before_commit['status'] ?? '', 'completed', 'Job completion is persisted inside the draft transaction');
$check($state_before_commit['result_fingerprint'] ?? '', Corsivo\Multilingual\translation_job_fingerprint(get_post($target)), 'The transaction records the final draft fingerprint');
$check($valid(get_translation_job($job))['status'], 'completed', 'Job completes');
$check(get_post($target)->post_title, 'EN Ciao %s', 'Translated title saved');
$check(get_post($target)->post_status, 'draft', 'AI never publishes');
$check(get_post_meta($target, '_corsivo_translation_reviewed', true), '0', 'AI result requires review');
$check($valid(enqueue_translation_job($source, $target)), $job, 'Completed unchanged submission idempotent');
update_post_meta($target, '_corsivo_translation_job', $job);
Corsivo\Multilingual\expire_translation_job($job);
$check(get_post_meta($target, '_corsivo_translation_job', true), '', 'Expired jobs remove the stale editor status reference');

[$source, $target] = $make_pair();
$job = $valid(enqueue_translation_job($source, $target));
$reject_completion = static function ($value, $old_value) {
    return is_array($value) && ($value['status'] ?? '') === 'completed' ? $old_value : $value;
};
add_filter('pre_update_option_' . translation_job_option($job), $reject_completion, 10, 2);
try {
    run_translation_job($job);
    $check($valid(get_translation_job($job))['status'], 'failed', 'A failed completed-state write is reported');
    $check($valid(get_translation_job($job))['error']['code'], 'corsivo_job_storage_failed', 'A failed completed-state write reports storage failure');
    $check(get_post($target)->post_title, 'Bozza', 'A failed completed-state write rolls back the translated draft');
} finally {
    remove_filter('pre_update_option_' . translation_job_option($job), $reject_completion, 10);
}

[$source, $target] = $make_pair();
$job = $valid(enqueue_translation_job($source, $target));
$record = Corsivo\Multilingual\translation_job_record($job);
$segments = $valid(extract_translation_segments(get_post($source)));
$record['translations'] = $valid(validate_translation_response($provider(null, ['segments' => array_values($segments)]), $segments));
$lock = $valid(Corsivo\Multilingual\translation_job_lock($target));
$reject_commit = static fn(string $query): string => $query === 'COMMIT' ? 'SELECT * FROM corsivo_deliberately_missing_commit_fixture' : $query;
$suppress_errors = $GLOBALS['wpdb']->suppress_errors(true);
add_filter('query', $reject_commit);
try {
    $result = Corsivo\Multilingual\commit_translation_job($record, $lock);
    $check(is_wp_error($result), true, 'A failed database commit is reported');
    $check(get_post($target)->post_title, 'Bozza', 'A failed database commit rolls back the draft');
    $restored = Corsivo\Multilingual\translation_job_record($job);
    $check($restored['status'], 'queued', 'A failed commit restores job state and clears the completed option cache');
    $check(isset($restored['result_fingerprint']), false, 'A failed commit does not retain the result fingerprint');
} finally {
    remove_filter('query', $reject_commit);
    $GLOBALS['wpdb']->suppress_errors($suppress_errors);
    Corsivo\Multilingual\release_translation_job_lock($target, $lock);
}

[$source, $target] = $make_pair();
$job = $valid(enqueue_translation_job($source, $target));
$failed_notification = static function ($finished_id) use ($job): void {
    if ($finished_id === $job) {
        throw new RuntimeException('An integration notification failed after commit');
    }
};
add_action('corsivo_multilingual_translation_job_finished', $failed_notification);
try {
    run_translation_job($job);
    $check($valid(get_translation_job($job))['status'], 'completed', 'A notification exception cannot turn a committed result into a failure');
    $check(get_post($target)->post_title, 'EN Ciao %s', 'A notification exception preserves the committed translation');
} finally {
    remove_action('corsivo_multilingual_translation_job_finished', $failed_notification);
}

[$linked_source, $linked_target] = $make_pair();
[$source, $target] = $make_pair('<!-- wp:navigation-link ' . wp_json_encode(['id' => $linked_source, 'kind' => 'post-type', 'type' => 'post', 'url' => get_permalink($linked_source), 'label' => 'Visita']) . ' /-->');
$job = $valid(enqueue_translation_job($source, $target));
run_translation_job($job);
$translated_link = parse_blocks(get_post($target)->post_content)[0];
$check($valid(get_translation_job($job))['status'], 'completed', 'AI translates a navigation block');
$check($translated_link['attrs']['id'], $linked_target, 'AI output retains target-language object references');
$check($translated_link['attrs']['url'], get_permalink($linked_target), 'AI output retains target-language object URLs');

[$source, $target] = $make_pair();
$job = $valid(enqueue_translation_job($source, $target));
$busy_lock = $valid(Corsivo\Multilingual\translation_job_lock($target));
wp_clear_scheduled_hook('corsivo_multilingual_translate', [$job]);
run_translation_job($job);
$check(wp_next_scheduled('corsivo_multilingual_translate', [$job]) !== false, true, 'A busy worker retains a scheduled retry after cron consumes its event');
Corsivo\Multilingual\release_translation_job_lock($target, $busy_lock);
run_translation_job($job);
$check($valid(get_translation_job($job))['status'], 'completed', 'A previously busy translation can complete');

[$source, $target] = $make_pair();
$job = $valid(enqueue_translation_job($source, $target));
$finish_before_lock = static function (string $name) use ($target, $job): void {
    if ($name === '_corsivo_translation_lock_' . $target) {
        $record = Corsivo\Multilingual\translation_job_record($job);
        $record['status'] = 'completed';
        update_option(translation_job_option($job), $record, false);
    }
};
add_action('added_option', $finish_before_lock);
try {
    run_translation_job($job);
    $check(get_post($target)->post_title, 'Bozza', 'The worker rereads job state after acquiring its lock');
    $check($valid(get_translation_job($job))['status'], 'completed', 'A job completed before lock acquisition is not processed again');
} finally {
    remove_action('added_option', $finish_before_lock);
}

foreach (['error', 'exception'] as $lease_failure) {
    [$source, $target] = $make_pair();
    $job = $valid(enqueue_translation_job($source, $target));
    $successor_lock = ['token' => wp_generate_uuid4(), 'expires' => time() + 180];
    $replace_worker = static function () use ($job, $target, $successor_lock, $lease_failure) {
        update_option('_corsivo_translation_lock_' . $target, $successor_lock, false);
        $successor = Corsivo\Multilingual\translation_job_record($job);
        $successor['status'] = 'completed';
        update_option(translation_job_option($job), $successor, false);
        if ($lease_failure === 'exception') {
            throw new RuntimeException('Provider failed after the worker lost its lease');
        }
        return new WP_Error('prompt_network_error', 'Provider failed after the worker lost its lease', ['status' => 503]);
    };
    remove_filter('corsivo_multilingual_ai_translation_response', $provider);
    add_filter('corsivo_multilingual_ai_translation_response', $replace_worker);
    try {
        run_translation_job($job);
        $check($valid(get_translation_job($job))['status'], 'completed', 'A displaced worker cannot overwrite successor status after provider ' . $lease_failure);
        $check(get_option('_corsivo_translation_lock_' . $target), $successor_lock, 'A displaced worker cannot remove the successor lock after provider ' . $lease_failure);
    } finally {
        remove_filter('corsivo_multilingual_ai_translation_response', $replace_worker);
        add_filter('corsivo_multilingual_ai_translation_response', $provider, 10, 2);
        Corsivo\Multilingual\release_translation_job_lock($target, $successor_lock);
    }
}

[$source, $target] = $make_pair();
$meta_policy = static function (array $policies): array {
    $policies['audit_translation_text'] = 'translate';
    return $policies;
};
add_filter('corsivo_multilingual_post_meta_policies', $meta_policy);
update_post_meta($source, 'audit_translation_text', 'Testo originale');
update_post_meta($target, 'audit_translation_text', 'Bozza originale');
$job = $valid(enqueue_translation_job($source, $target));
$reject_meta = static fn($value, $post_id, $key) => $post_id === $target && $key === 'audit_translation_text' ? false : $value;
add_filter('update_post_metadata', $reject_meta, 10, 3);
try {
    run_translation_job($job);
    $check($valid(get_translation_job($job))['status'], 'failed', 'A failed translated metadata write is reported');
    $check(get_post($target)->post_title, 'Bozza', 'A failed translated metadata write rolls back translated post fields');
    $check(get_post_meta($target, 'audit_translation_text', true), 'Bozza originale', 'A failed translated metadata write preserves the original field');
} finally {
    remove_filter('update_post_metadata', $reject_meta, 10);
    remove_filter('corsivo_multilingual_post_meta_policies', $meta_policy);
}

[$source, $target] = $make_pair();
$job = $valid(enqueue_translation_job($source, $target));
wp_update_post(['ID' => $target, 'post_title' => 'Modifica manuale']);
run_translation_job($job);
$check($valid(get_translation_job($job))['status'], 'conflict', 'Target edit conflicts');
$check(get_post($target)->post_title, 'Modifica manuale', 'Target edit survives');

[$source, $target] = $make_pair();
$job = $valid(enqueue_translation_job($source, $target));
wp_update_post(['ID' => $source, 'post_title' => 'Sorgente aggiornata']);
run_translation_job($job);
$check($valid(get_translation_job($job))['status'], 'conflict', 'Source edit conflicts');

[$source, $target] = $make_pair();
$job = $valid(enqueue_translation_job($source, $target));
$edit_during_request = static function ($response, array $request) use ($provider, $target) {
    wp_update_post(['ID' => $target, 'post_content' => '<p>Editing during provider request</p>']);
    return $provider($response, $request);
};
remove_filter('corsivo_multilingual_ai_translation_response', $provider);
add_filter('corsivo_multilingual_ai_translation_response', $edit_during_request, 10, 2);
run_translation_job($job);
$check($valid(get_translation_job($job))['status'], 'conflict', 'Edit while provider runs conflicts at commit');
$check(get_post($target)->post_content, '<p>Editing during provider request</p>', 'Concurrent edit preserved');
remove_filter('corsivo_multilingual_ai_translation_response', $edit_during_request);
add_filter('corsivo_multilingual_ai_translation_response', $provider, 10, 2);

[$source, $target] = $make_pair();
$job = $valid(enqueue_translation_job($source, $target));
$change_language = static function ($response, array $request) use ($provider, $target, $valid) {
    $valid(assign_language('post', $target, 'fr'));
    return $provider($response, $request);
};
remove_filter('corsivo_multilingual_ai_translation_response', $provider);
add_filter('corsivo_multilingual_ai_translation_response', $change_language, 10, 2);
run_translation_job($job);
$check($valid(get_translation_job($job))['status'], 'conflict', 'Language change while provider runs conflicts');
$check(get_post($target)->post_title, 'Bozza', 'Language change preserves untranslated draft');
remove_filter('corsivo_multilingual_ai_translation_response', $change_language);
add_filter('corsivo_multilingual_ai_translation_response', $provider, 10, 2);

[$source, $target] = $make_pair();
$other_source = $valid(insert_post(['post_type' => 'post', 'post_title' => 'Other translation group', 'post_status' => 'draft'], 'it'));
$other_group = get_relationship('post', $other_source)['translation_group'];
$job = $valid(enqueue_translation_job($source, $target));
$change_group = static function ($response, array $request) use ($provider, $target, $other_group, $valid) {
    $valid(assign_language('post', $target, 'en', $other_group));
    return $provider($response, $request);
};
remove_filter('corsivo_multilingual_ai_translation_response', $provider);
add_filter('corsivo_multilingual_ai_translation_response', $change_group, 10, 2);
run_translation_job($job);
$check($valid(get_translation_job($job))['status'], 'conflict', 'Group move while provider runs conflicts');
$check(get_post($target)->post_title, 'Bozza', 'Group move preserves untranslated draft');
remove_filter('corsivo_multilingual_ai_translation_response', $change_group);
add_filter('corsivo_multilingual_ai_translation_response', $provider, 10, 2);

$administrator_id = get_current_user_id();
$capabilities_key = $GLOBALS['wpdb']->get_blog_prefix() . 'capabilities';
$original_capabilities = get_user_meta($administrator_id, $capabilities_key, true);
$restore_capabilities = static function () use ($administrator_id, $capabilities_key, $original_capabilities): void {
    update_user_meta($administrator_id, $capabilities_key, $original_capabilities);
    clean_user_cache($administrator_id);
    wp_set_current_user(0);
    wp_set_current_user($administrator_id);
};
[$source, $target] = $make_pair();
$job = $valid(enqueue_translation_job($source, $target));
$revoke_during_request = static function ($response, array $request) use ($provider, $administrator_id, $capabilities_key) {
    update_user_meta($administrator_id, $capabilities_key, ['subscriber' => true]);
    return $provider($response, $request);
};
remove_filter('corsivo_multilingual_ai_translation_response', $provider);
add_filter('corsivo_multilingual_ai_translation_response', $revoke_during_request, 10, 2);
try {
    run_translation_job($job);
} finally {
    $restore_capabilities();
    remove_filter('corsivo_multilingual_ai_translation_response', $revoke_during_request);
    add_filter('corsivo_multilingual_ai_translation_response', $provider, 10, 2);
}
$check($valid(get_translation_job($job))['status'], 'failed', 'Permissions revoked during provider prevent save');
$check($valid(get_translation_job($job))['error']['code'], 'corsivo_job_forbidden', 'Revoked capability reported explicitly');
$check(get_post($target)->post_title, 'Bozza', 'Revoked permissions preserve untranslated draft');

[$source, $target] = $make_pair();
$job = $valid(enqueue_translation_job($source, $target));
$revoke_during_save = static function (array $fields, array $postarr) use ($target, $administrator_id, $capabilities_key): array {
    if ((int) ($postarr['ID'] ?? 0) === $target) {
        update_user_meta($administrator_id, $capabilities_key, ['subscriber' => true]);
    }
    return $fields;
};
add_filter('wp_insert_post_data', $revoke_during_save, 20, 2);
try {
    run_translation_job($job);
} finally {
    remove_filter('wp_insert_post_data', $revoke_during_save, 20);
    $restore_capabilities();
}
$check($valid(get_translation_job($job))['status'], 'failed', 'Permissions checked again immediately before commit');
$check(get_post($target)->post_title, 'Bozza', 'Permission failure before commit rolls back translated fields');

[$source, $target] = $make_pair(str_repeat('<!-- wp:paragraph --><p>Ciao mondo</p><!-- /wp:paragraph -->', 45));
$job = $valid(enqueue_translation_job($source, $target));
run_translation_job($job);
$check($valid(get_translation_job($job))['status'], 'queued', 'Large document split into bounded batches');
$check(get_post($target)->post_title, 'Bozza', 'Partial batch does not mutate draft');
run_translation_job($job);
$check($valid(get_translation_job($job))['status'], 'completed', 'Batched job completes');

[$source, $target] = $make_pair();
$job = $valid(enqueue_translation_job($source, $target));
$failure = static fn() => new WP_Error('prompt_network_error', 'Temporary failure', ['status' => 503]);
remove_filter('corsivo_multilingual_ai_translation_response', $provider);
add_filter('corsivo_multilingual_ai_translation_response', $failure);
run_translation_job($job);
$check($valid(get_translation_job($job))['status'], 'queued', 'Transient provider failure retried');
run_translation_job($job);
run_translation_job($job);
$check($valid(get_translation_job($job))['status'], 'failed', 'Retries bounded to three attempts');
$check(get_post($target)->post_title, 'Bozza', 'Provider failure preserves draft');
remove_filter('corsivo_multilingual_ai_translation_response', $failure);
add_filter('corsivo_multilingual_ai_translation_response', $provider, 10, 2);

[$source, $target] = $make_pair();
wp_update_post(['ID' => $target, 'post_status' => 'publish']);
$check(is_wp_error(enqueue_translation_job($source, $target)), true, 'Published target rejected');
wp_update_post(['ID' => $target, 'post_status' => 'draft']);
$job = $valid(enqueue_translation_job($source, $target));
$record = get_option(translation_job_option($job));
$record['user_id'] = 0;
update_option(translation_job_option($job), $record, false);
run_translation_job($job);
$check($valid(get_translation_job($job))['status'], 'failed', 'Worker rechecks initiator permissions');
$administrator_id = get_current_user_id();
wp_set_current_user(0);
$check(is_wp_error(get_translation_job($job)), true, 'Anonymous job read rejected');
$check(is_wp_error(enqueue_translation_job($source, $target)), true, 'Anonymous enqueue rejected');
wp_set_current_user($administrator_id);

remove_filter('corsivo_multilingual_ai_available', '__return_true');
remove_filter('corsivo_multilingual_ai_translation_response', $provider);
WP_CLI::success($checks . ' AI translation assertions passed without external API calls.');
