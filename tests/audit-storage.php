<?php

namespace {
    if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
        exit(1);
    }

    define('ABSPATH', __DIR__ . '/');
    define('ARRAY_A', 'ARRAY_A');

    class WP_Error
    {
        public function __construct(public string $code, public string $message) {}
        public function get_error_code(): string { return $this->code; }
    }

    function is_wp_error($value): bool { return $value instanceof WP_Error; }
    function __($message, $domain): string { return $message; }
    function get_post_type($id): string { return 'post'; }
    function absint($value): int { return abs((int) $value); }
    function wp_is_uuid($value, $version): bool { return is_string($value) && strlen($value) === 36; }
    function wp_generate_uuid4(): string { return 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'; }
    function wp_cache_get($key, $group, $force = false, &$found = null) {
        $found = array_key_exists($key, $GLOBALS['cache']);
        return $GLOBALS['cache'][$key] ?? false;
    }
    function wp_cache_set($key, $value, $group): void { $GLOBALS['cache'][$key] = $value; }
    function wp_cache_delete($key, $group): void { unset($GLOBALS['cache'][$key]); }
    function wp_cache_set_posts_last_changed(): void {}
    function wp_cache_set_terms_last_changed(): void {}
    function do_action($hook, ...$args): void { $GLOBALS['actions'][] = $hook; }
    function apply_filters($hook, $value, ...$args) {
        if ($hook === 'corsivo_multilingual_validate_assignment' && isset($GLOBALS['interleave'])) {
            $callback = $GLOBALS['interleave'];
            unset($GLOBALS['interleave']);
            $callback();
        }
        return $value;
    }

    class StorageDatabase
    {
        public string $prefix = 'cmtest_';
        public string $last_error = '';
        public ?array $row = null;
        public array $group_rows = [];
        public array $commands = [];
        public int $inserts = 0;

        public function prepare($query, ...$arguments): string { return $query; }
        public function get_results($query, $format): array {
            return str_contains($query, 'FOR UPDATE') ? $this->group_rows : ($this->row ? [$this->row] : []);
        }
        public function update($table, $value, $where, $format, $where_format): int {
            if (!$this->row || array_diff_assoc($where, $this->row)) {
                return 0;
            }
            $this->row = $value;
            return 1;
        }
        public function insert($table, $value, $format): int {
            ++$this->inserts;
            return 1;
        }
        public function query($query): int {
            $this->commands[] = $query;
            return 1;
        }
    }
}

namespace Corsivo\Multilingual {
    function get_settings(): array { return ['post_types' => ['post'], 'taxonomies' => []]; }
    function is_valid_language($language): bool { return in_array($language, ['it', 'en', 'fr'], true); }
    function default_language(): string { return 'it'; }
    function begin_language_index_write(): void {}
    function finish_language_index_write($post_id): void {}
}

namespace {
    require dirname(__DIR__) . '/includes/relationships.php';
    require dirname(__DIR__) . '/includes/migration.php';

    $wpdb = new StorageDatabase();
    $cache = [];
    $actions = [];
    $checks = 0;
    $check = static function ($actual, $expected, string $label) use (&$checks): void {
        if ($actual !== $expected) {
            throw new \RuntimeException($label . ': ' . json_encode($actual));
        }
        ++$checks;
    };
    $original = ['object_type' => 'post', 'object_id' => 11, 'language' => 'it', 'translation_group' => wp_generate_uuid4()];
    $wpdb->row = $original;
    $interleave = static function () use ($wpdb): void { $wpdb->row['language'] = 'en'; };
    $result = Corsivo\Multilingual\assign_language('post', 11, 'fr');
    $check($result->get_error_code(), 'corsivo_relationship_conflict', 'A concurrent language edit produces a conflict');
    $check($wpdb->row['language'], 'en', 'The concurrent edit is preserved');
    $check(Corsivo\Multilingual\get_relationship('post', 11)['language'], 'en', 'The relationship cache reloads the winner');
    $check($actions, [], 'Failed assignments emit no success action');

    $cache = [];
    $wpdb->row = $original;
    $interleave = static function () use ($wpdb): void { $wpdb->row = null; };
    $result = Corsivo\Multilingual\assign_language('post', 11, 'fr');
    $check($result->get_error_code(), 'corsivo_relationship_conflict', 'A concurrent deletion produces a conflict');
    $check(Corsivo\Multilingual\get_relationship('post', 11), null, 'A deleted relationship is not recreated in cache');

    $cache = [];
    $wpdb->row = $original;
    $result = Corsivo\Multilingual\assign_language('post', 11, 'fr');
    $check($result['language'], 'fr', 'An uncontested assignment succeeds');
    $check($wpdb->row['language'], 'fr', 'An uncontested assignment is persisted');

    $group = [
        'translation_group' => $original['translation_group'], 'trid' => 42,
        'members' => [
            ['object_type' => 'post', 'object_id' => 11, 'language' => 'it', 'existing' => true],
            ['object_type' => 'post', 'object_id' => 12, 'language' => 'en', 'existing' => false],
        ],
    ];
    $wpdb->group_rows = [['object_type' => 'post', 'object_id' => 11, 'language' => 'fr']];
    $result = Corsivo\Multilingual\import_wpml_group($group, ['run_id' => wp_generate_uuid4()]);
    $check($result->get_error_code(), 'corsivo_wpml_group_changed', 'Import rejects a changed existing group member');
    $check($wpdb->inserts, 0, 'A changed group writes neither relationships nor journal entries');
    $check(end($wpdb->commands), 'ROLLBACK', 'A changed group rolls back its transaction');

    $wpdb->group_rows = [
        ['object_type' => 'post', 'object_id' => 11, 'language' => 'it'],
        ['object_type' => 'post', 'object_id' => 13, 'language' => 'fr'],
    ];
    $result = Corsivo\Multilingual\import_wpml_group($group, ['run_id' => wp_generate_uuid4()]);
    $check($result->get_error_code(), 'corsivo_wpml_group_changed', 'Import rejects members added after validation');

    $wpdb->group_rows = [['object_type' => 'post', 'object_id' => 11, 'language' => 'it']];
    $result = Corsivo\Multilingual\import_wpml_group($group, ['run_id' => wp_generate_uuid4()]);
    $check($result, 1, 'An unchanged group imports its missing translation');
    $check($wpdb->inserts, 2, 'A successful import writes its relationship and journal entry');
    $check(end($wpdb->commands), 'COMMIT', 'A successful import commits');
    echo json_encode(['passed' => $checks, 'scope' => 'Storage interleavings with an in-memory database double']) . PHP_EOL;
}
