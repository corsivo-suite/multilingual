<?php

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}

$core = realpath($argv[1] ?? dirname(__DIR__, 4));
if (!$core || !is_file($core . '/wp-includes/class-wp-error.php')) {
    throw new RuntimeException('Provide a WordPress source directory; this test never loads wp-config.php or a database.');
}
define('ABSPATH', $core . '/');
define('DAY_IN_SECONDS', 86400);
define('OBJECT_K', 'OBJECT_K');
require ABSPATH . 'wp-includes/class-wp-error.php';
require ABSPATH . 'wp-includes/class-wp-post.php';
foreach (['attribute-token', 'span', 'text-replacement', 'decoder', 'tag-processor'] as $class) {
    require ABSPATH . 'wp-includes/html-api/class-wp-html-' . $class . '.php';
}

$options = [];
$events = [];
$user_id = 7;
$after_add_option = null;
$checks = 0;
$option_cache = [];
$cache_options = false;
$reject_completed = false;
$write_log = [];
$metadata = [];

function __($message, $domain = null) { return $message; }
function do_action($hook, ...$arguments) {}
function _doing_it_wrong($function, $message, $version) { throw new RuntimeException($message); }
function is_wp_error($value) { return $value instanceof WP_Error; }
function wp_json_encode($value) { return json_encode($value); }
function wp_is_uuid($value, $version = null) { return is_string($value) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $value); }
function wp_generate_uuid4() { return '00000000-0000-4000-8000-' . bin2hex(random_bytes(6)); }
function maybe_serialize($value) { return is_array($value) || is_object($value) ? serialize($value) : $value; }
function get_option($name, $default = false) { return ($GLOBALS['cache_options'] ? ($GLOBALS['option_cache'][$name] ?? null) : null) ?? $GLOBALS['options'][$name] ?? $default; }
function update_option($name, $value, $autoload = null) {
    if ($GLOBALS['reject_completed'] && is_array($value) && ($value['status'] ?? '') === 'completed') { return false; }
    $GLOBALS['options'][$name] = $value;
    if ($GLOBALS['cache_options']) { $GLOBALS['option_cache'][$name] = $value; }
    $GLOBALS['write_log'][] = is_array($value) ? ($value['status'] ?? $name) : $name;
    return true;
}
function add_option($name, $value, $deprecated = '', $autoload = null) {
    if (array_key_exists($name, $GLOBALS['options'])) { return false; }
    $GLOBALS['options'][$name] = $value;
    if ($GLOBALS['after_add_option']) { ($GLOBALS['after_add_option'])($name); }
    return true;
}
function wp_cache_delete($key, $group) { if ($group === 'options') { unset($GLOBALS['option_cache'][$key]); } return true; }
function get_current_user_id() { return $GLOBALS['user_id']; }
function wp_set_current_user($id) { $GLOBALS['user_id'] = $id; }
function wp_next_scheduled($hook, $arguments) { return $GLOBALS['events'][$hook . serialize($arguments)] ?? false; }
function wp_schedule_single_event($timestamp, $hook, $arguments) { $GLOBALS['events'][$hook . serialize($arguments)] = $timestamp; return true; }
function wp_clear_scheduled_hook($hook, $arguments) { unset($GLOBALS['events'][$hook . serialize($arguments)]); }
function get_post($id) { return $GLOBALS['posts'][$id] ?? null; }
function clean_post_cache($id) {}
function clean_user_cache($id) {}
function get_current_blog_id() { return 1; }
function wp_roles() { return new class { public function for_site($id) {} }; }
function user_can($id, $capability, ...$arguments) { return $id === 7; }
function is_valid_language($language) { return in_array($language, ['it', 'en'], true); }
function relationship_cache_key($value) { return $value; }
function get_settings() { return ['post_types' => ['post']]; }
function get_relationship($type, $id) { return ['translation_group' => 'group', 'language' => $id === 10 ? 'it' : 'en']; }
function relationship_table() { return 'audit_relationships'; }
function parse_blocks($content) { return []; }
function serialize_blocks($blocks) { return ''; }
function request_translation_segments($segments, $source, $target) { return ($GLOBALS['provider'])(); }
function translated_post_content($content, $language) { return $content; }
function wp_slash($value) { return $value; }
function wp_update_post($fields, $return_error = false) {
    foreach ($fields as $key => $value) { $GLOBALS['posts'][$fields['ID']]->$key = $value; }
    return $fields['ID'];
}
function update_post_meta($id, $key, $value) { $GLOBALS['metadata'][$id][$key] = $value; return true; }

$wpdb = new class {
    public $options = 'audit_options';
    public $posts = 'audit_posts';
    public $postmeta = 'audit_postmeta';
    public $engines = ['InnoDB', 'InnoDB', 'InnoDB', 'InnoDB'];
    public $last_statement;
    public $transaction;
    public $fail_commit = false;
    public function prepare($query, ...$arguments) { return [$query, $arguments]; }
    public function get_var($statement) { $this->last_statement = $statement; return maybe_serialize(get_option($statement[1][0], null)); }
    public function get_col($statement) { $this->last_statement = $statement; return $this->engines; }
    public function get_blog_prefix() { return 'audit_'; }
    public function get_results($statement, $output = null) {
        if (str_contains($statement[0], 'FROM audit_posts')) { return array_map(static fn($post) => clone $post, $GLOBALS['posts']); }
        if (str_contains($statement[0], 'FROM audit_relationships')) {
            return [10 => (object) ['object_id' => 10, 'language' => 'it', 'translation_group' => 'group'], 19 => (object) ['object_id' => 19, 'language' => 'en', 'translation_group' => 'group']];
        }
        if (str_contains($statement[0], 'FROM audit_postmeta')) { return []; }
        throw new RuntimeException('Unexpected test SELECT');
    }
    public function query($statement) {
        if (is_string($statement)) {
            $GLOBALS['write_log'][] = $statement;
            if ($statement === 'START TRANSACTION') {
                $this->transaction = ['options' => $GLOBALS['options'], 'posts' => array_map(static fn($post) => clone $post, $GLOBALS['posts']), 'metadata' => $GLOBALS['metadata']];
            } elseif ($statement === 'COMMIT') {
                if ($this->fail_commit) { return false; }
                $this->transaction = null;
            } elseif ($statement === 'ROLLBACK' && $this->transaction !== null) {
                foreach ($this->transaction as $name => $value) { $GLOBALS[$name] = $value; }
                $this->transaction = null;
            }
            return 1;
        }
        [$query, $arguments] = $statement;
        if (!str_starts_with($query, 'DELETE FROM audit_options')) { throw new RuntimeException('Unexpected test SQL'); }
        if (maybe_serialize(get_option($arguments[0])) !== $arguments[1]) { return 0; }
        unset($GLOBALS['options'][$arguments[0]]);
        return 1;
    }
};

require dirname(__DIR__) . '/includes/translation-content.php';
require dirname(__DIR__) . '/includes/translation-jobs.php';

$check = static function ($actual, $expected, $label) use (&$checks): void {
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': expected ' . json_encode($expected) . ', received ' . json_encode($actual));
    }
    ++$checks;
};

$protected = Corsivo\Multilingual\translation_protected_text('Contact %s: %d results at https://example.test/path and {{name}}');
$check(count($protected['tokens']), 4, 'Printf arguments, URLs and template placeholders are protected');
$check(strtr($protected['text'], $protected['tokens']), 'Contact %s: %d results at https://example.test/path and {{name}}', 'Protection restores exact source values');
$segments = ['test' => ['id' => 'test', 'text' => $protected['text'], 'tokens' => $protected['tokens']]];
$response = static fn($text) => json_encode(['translations' => [['id' => 'test', 'text' => $text]]]);
$check(is_wp_error(Corsivo\Multilingual\validate_translation_response($response($protected['text']), $segments)), false, 'An unchanged protected response is valid');
$tokens = array_keys($protected['tokens']);
$swapped = strtr($protected['text'], [$tokens[0] => $tokens[1], $tokens[1] => $tokens[0]]);
$check(is_wp_error(Corsivo\Multilingual\validate_translation_response($response($swapped), $segments)), true, 'Unnumbered printf placeholders cannot change argument order');
$segments['test']['tokens'][$tokens[0]] = '%1$s';
$segments['test']['tokens'][$tokens[1]] = '%2$d';
$check(is_wp_error(Corsivo\Multilingual\validate_translation_response($response($swapped), $segments)), false, 'Numbered printf placeholders can change display order');
$check(is_wp_error(Corsivo\Multilingual\validate_translation_response($response($swapped . str_replace('00000', '99999', $tokens[0])), $segments)), true, 'Unknown placeholders are rejected');
$check(is_wp_error(Corsivo\Multilingual\validate_translation_response($response(str_replace($tokens[0], '', $swapped)), $segments)), true, 'Removed placeholders are rejected');
$check(is_wp_error(Corsivo\Multilingual\validate_translation_response($response($swapped . $tokens[0]), $segments)), true, 'Duplicated placeholders are rejected');
$check(is_wp_error(Corsivo\Multilingual\validate_translation_response($response($swapped . '<img src=x onerror=alert(1)>'), $segments)), true, 'New markup is rejected');
$check(is_wp_error(Corsivo\Multilingual\validate_translation_response($response($swapped . '[gallery]'), $segments)), true, 'New shortcodes are rejected');
$check(is_wp_error(Corsivo\Multilingual\validate_translation_response($response($swapped . ' %s'), $segments)), true, 'New printf arguments are rejected');
$check(is_wp_error(Corsivo\Multilingual\validate_translation_response($response($swapped . ' {{other}}'), $segments)), true, 'New template placeholders are rejected');
$check(is_wp_error(Corsivo\Multilingual\validate_translation_response($response($swapped . ' https://other.test'), $segments)), true, 'New URLs are rejected');
$check(is_wp_error(Corsivo\Multilingual\validate_translation_response($response($swapped . ' 15%'), $segments)), false, 'Ordinary percentages are still accepted');
$check(is_wp_error(Corsivo\Multilingual\validate_translation_response('{"translations":[{"id":"test","text":"' . "\xB1" . '"}]}', $segments)), true, 'Invalid UTF8 is rejected before regular expression validation');

$check(Corsivo\Multilingual\translation_job_storage_supported(), true, 'Transactional posts, metadata, options and relationships support AI writes');
$check(in_array('audit_options', $wpdb->last_statement[1], true), true, 'Transactional storage validation includes worker lease options');
$wpdb->engines[2] = 'MyISAM';
$check(Corsivo\Multilingual\translation_job_storage_supported(), false, 'A nontransactional options table rejects AI writes');
$wpdb->engines[2] = 'InnoDB';

$lock = Corsivo\Multilingual\translation_job_lock(19);
$check(is_wp_error($lock), false, 'A free job lock is acquired');
$check(Corsivo\Multilingual\owns_translation_job_lock(19, $lock), true, 'An active owner is recognized');
$check(Corsivo\Multilingual\owns_translation_job_lock(19, $lock, true), true, 'The transaction can lock its active lease');
$check(str_ends_with($wpdb->last_statement[0], ' FOR UPDATE'), true, 'The transaction reads its lease with a locking read');
$check(is_wp_error(Corsivo\Multilingual\translation_job_lock(19)), true, 'A second worker cannot acquire an active lock');
$successor = ['token' => wp_generate_uuid4(), 'expires' => time() + 180];
$options['_corsivo_translation_lock_19'] = $successor;
$check(Corsivo\Multilingual\owns_translation_job_lock(19, $lock), false, 'A replaced worker loses ownership even before its local expiration');
Corsivo\Multilingual\release_translation_job_lock(19, $lock);
$check(get_option('_corsivo_translation_lock_19'), $successor, 'A replaced worker cannot delete the current lease');
$expired = ['token' => wp_generate_uuid4(), 'expires' => time() - 1];
$options['_corsivo_translation_lock_19'] = $expired;
$check(Corsivo\Multilingual\owns_translation_job_lock(19, $expired), false, 'An expired owner cannot write');
$replacement = Corsivo\Multilingual\translation_job_lock(19);
$check(is_wp_error($replacement), false, 'An expired lease is recoverable');
Corsivo\Multilingual\release_translation_job_lock(19, $replacement);
$check(get_option('_corsivo_translation_lock_19'), false, 'The current owner can release its lease');

$job_id = wp_generate_uuid4();
$job_name = Corsivo\Multilingual\translation_job_option($job_id);
$options[$job_name] = ['id' => $job_id, 'target_id' => 19, 'status' => 'queued'];
$after_add_option = static function ($name) use ($job_name): void {
    if ($name === '_corsivo_translation_lock_19') { $GLOBALS['options'][$job_name]['status'] = 'completed'; }
};
Corsivo\Multilingual\run_translation_job($job_id);
$check($options[$job_name]['status'], 'completed', 'The worker rereads completion after acquiring its lock');
$check($user_id, 7, 'The worker restores the original user when it exits early');
$check(get_option('_corsivo_translation_lock_19'), false, 'A completed job releases its acquired lock');
$after_add_option = null;
$options[$job_name]['status'] = 'queued';
$lock = Corsivo\Multilingual\translation_job_lock(19);
Corsivo\Multilingual\run_translation_job($job_id);
$check(wp_next_scheduled('corsivo_multilingual_translate', [$job_id]) !== false, true, 'Lock contention retains a future cron attempt');
Corsivo\Multilingual\release_translation_job_lock(19, $lock);

$posts = [
    10 => new WP_Post((object) ['ID' => 10, 'post_type' => 'post', 'post_title' => 'Originale', 'post_status' => 'publish']),
    19 => new WP_Post((object) ['ID' => 19, 'post_type' => 'post', 'post_title' => 'Bozza', 'post_status' => 'draft']),
];
foreach (['error', 'exception'] as $failure) {
    $options[$job_name] = [
        'id' => $job_id, 'source_id' => 10, 'target_id' => 19, 'status' => 'queued', 'user_id' => 7,
        'source_language' => 'it', 'target_language' => 'en', 'translation_group' => 'group',
        'source_fingerprint' => Corsivo\Multilingual\translation_job_fingerprint($posts[10]),
        'target_fingerprint' => Corsivo\Multilingual\translation_job_fingerprint($posts[19]),
        'attempts' => 0, 'created_at' => time(), 'translations' => [],
    ];
    $successor = ['token' => wp_generate_uuid4(), 'expires' => time() + 180];
    $provider = static function () use ($failure, $successor, $job_name) {
        $GLOBALS['options']['_corsivo_translation_lock_19'] = $successor;
        $GLOBALS['options'][$job_name]['status'] = 'completed';
        if ($failure === 'exception') { throw new RuntimeException('Provider failed'); }
        return new WP_Error('prompt_network_error', 'Provider failed', ['status' => 503]);
    };
    Corsivo\Multilingual\run_translation_job($job_id);
    $check($options[$job_name]['status'], 'completed', 'A replaced worker cannot overwrite successor status after provider ' . $failure);
    $check(get_option('_corsivo_translation_lock_19'), $successor, 'A replaced worker cannot release successor lease after provider ' . $failure);
    Corsivo\Multilingual\release_translation_job_lock(19, $successor);
}

$cache_options = true;
foreach (['success', 'job-write-failure', 'commit-failure'] as $outcome) {
    $posts[19]->post_title = 'Bozza';
    $segments = Corsivo\Multilingual\extract_translation_segments($posts[10]);
    $record = [
        'id' => $job_id, 'source_id' => 10, 'target_id' => 19, 'status' => 'running', 'user_id' => 7,
        'source_language' => 'it', 'target_language' => 'en', 'translation_group' => 'group',
        'source_fingerprint' => Corsivo\Multilingual\translation_job_fingerprint($posts[10]),
        'target_fingerprint' => Corsivo\Multilingual\translation_job_fingerprint($posts[19]),
        'translations' => array_fill_keys(array_keys($segments), 'Translated'),
    ];
    $options[$job_name] = $record;
    unset($option_cache[$job_name]);
    $lock = Corsivo\Multilingual\translation_job_lock(19);
    $reject_completed = $outcome === 'job-write-failure';
    $wpdb->fail_commit = $outcome === 'commit-failure';
    $write_log = [];
    $result = Corsivo\Multilingual\commit_translation_job($record, $lock);
    $saved = Corsivo\Multilingual\translation_job_record($job_id);
    if ($outcome === 'success') {
        $check($result, 19, 'Atomic completion keeps the commit API return value');
        $check($posts[19]->post_title, 'Translated', 'The transaction saves translated content');
        $check($saved['status'], 'completed', 'The transaction persists completed state');
        $check($saved['result_fingerprint'], Corsivo\Multilingual\translation_job_fingerprint($posts[19]), 'The completed fingerprint describes the saved draft');
        $check(isset($saved['translations']), false, 'Completed records discard intermediate translations');
        $check(array_search('completed', $write_log, true) < array_search('COMMIT', $write_log, true), true, 'Completed state is written before COMMIT');
    } else {
        $check(is_wp_error($result), true, 'Atomic completion reports ' . $outcome);
        $check($posts[19]->post_title, 'Bozza', 'Translated content rolls back after ' . $outcome);
        $check($saved['status'], 'running', 'Job state rolls back and its cache is cleared after ' . $outcome);
        $check(isset($saved['result_fingerprint']), false, 'A rolled-back job has no completed fingerprint after ' . $outcome);
    }
    Corsivo\Multilingual\release_translation_job_lock(19, $lock);
}

echo $checks . " standalone AI assertions passed using in-memory options and no database.\n";
