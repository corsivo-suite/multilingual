<?php

namespace Corsivo\Multilingual;

defined('ABSPATH') || exit;

function set_string_translator_title(): void
{
    $GLOBALS['title'] = __('String translations', 'corsivo-multilingual');
}

function enqueue_string_translator_assets(string $hook): void
{
    if ($hook !== ($GLOBALS['corsivo_multilingual_admin_page_hooks']['strings'] ?? '')) {
        return;
    }
    $plugin = dirname(__DIR__) . '/corsivo-multilingual.php';
    enqueue_admin_workspace_style();
    wp_enqueue_style('corsivo-multilingual-strings', plugins_url('assets/strings.css', $plugin), ['corsivo-multilingual-workspace'], (string) filemtime(dirname(__DIR__) . '/assets/strings.css'));
    wp_enqueue_script('corsivo-multilingual-strings', plugins_url('assets/strings.js', $plugin), [], (string) filemtime(dirname(__DIR__) . '/assets/strings.js'), true);
}

function string_translator_language_field(array $languages, string $selected, string $id): void
{
    echo '<div class="cm-strings-field"><label for="' . esc_attr($id) . '">' . esc_html__('Translation language', 'corsivo-multilingual') . '</label><select name="language" id="' . esc_attr($id) . '">';
    foreach ($languages as $code => $details) {
        echo '<option value="' . esc_attr($code) . '"' . selected($selected, $code, false) . '>' . esc_html($details['name'] . ' (' . $details['locale'] . ')') . '</option>';
    }
    echo '</select></div>';
}

function render_string_translator_row(array $row, string $language): void
{
    $translations = json_decode($row['translations'], true) ?: [];
    $translated = $translations[$language] ?? [];
    $id = (int) $row['id'];
    $count = $row['plural'] === '' ? 1 : string_plural_translator($language, $row['domain'])->get_plural_forms_count();
    ?>
    <tr>
        <td data-label="<?php esc_attr_e('Original text', 'corsivo-multilingual'); ?>">
            <div class="cm-string-source"><?php echo esc_html($row['source']); ?></div>
            <?php if ($row['context'] !== '') : ?><p class="cm-string-context description"><?php echo esc_html__('Context:', 'corsivo-multilingual') . ' ' . esc_html($row['context']); ?></p><?php endif; ?>
            <?php if ($row['plural'] !== '') : ?><div class="cm-string-plural"><span><?php esc_html_e('Plural', 'corsivo-multilingual'); ?></span><div class="cm-string-source"><?php echo esc_html($row['plural']); ?></div></div><?php endif; ?>
            <details class="cm-string-meta"><summary><?php esc_html_e('String details', 'corsivo-multilingual'); ?></summary>
                <dl><div><dt><?php esc_html_e('Identifier', 'corsivo-multilingual'); ?></dt><dd><code><?php echo esc_html($row['name']); ?></code></dd></div></dl>
                <label class="cm-string-remove"><input type="checkbox" name="strings[<?php echo $id; ?>][delete]" value="1"> <?php esc_html_e('Remove this string in all languages when saving', 'corsivo-multilingual'); ?></label>
            </details>
        </td>
        <td data-label="<?php esc_attr_e('Translation', 'corsivo-multilingual'); ?>">
            <input type="hidden" name="strings[<?php echo $id; ?>][source_hash]" value="<?php echo esc_attr($row['source_hash']); ?>">
            <?php if ($translated && ($translated['source_hash'] ?? '') !== $row['source_hash']) : ?><p class="cm-string-review"><?php esc_html_e('Source changed. Review this translation.', 'corsivo-multilingual'); ?></p><?php endif; ?>
            <?php for ($index = 0; $index < $count; ++$index) : ?>
                <div class="cm-string-form"><label for="cm-string-<?php echo $id . '-' . $index; ?>" <?php echo $row['plural'] === '' ? 'class="screen-reader-text"' : ''; ?>><?php echo esc_html($row['plural'] === '' ? __('Translation', 'corsivo-multilingual') : sprintf(__('Form %d', 'corsivo-multilingual'), $index + 1)); ?></label><textarea id="cm-string-<?php echo $id . '-' . $index; ?>" rows="3" name="strings[<?php echo $id; ?>][forms][]"><?php echo esc_textarea($translated['forms'][$index] ?? ''); ?></textarea></div>
            <?php endfor; ?>
        </td>
    </tr>
    <?php
}

function render_string_translator(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    global $wpdb;
    $languages = get_languages();
    $language = sanitize_key(wp_unslash($_GET['language'] ?? default_language()));
    if (!isset($languages[$language])) {
        $language = default_language();
    }
    $domains = array_keys(get_option('corsivo_multilingual_string_domains', []));
    sort($domains);
    $domain = sanitize_text_field(wp_unslash($_GET['domain'] ?? ($domains[0] ?? '')));
    $view = sanitize_key(wp_unslash($_GET['view'] ?? 'translate'));
    $views = ['translate' => __('Translations', 'corsivo-multilingual'), 'import' => __('Import catalog', 'corsivo-multilingual'), 'register' => __('Add string', 'corsivo-multilingual')];
    if (!isset($views[$view])) {
        $view = 'translate';
    }
    if ($view === 'translate' && !in_array($domain, $domains, true)) {
        $domain = $domains[0] ?? '';
    }
    $base_url = add_query_arg(['page' => 'corsivo-multilingual-strings', 'language' => $language, 'domain' => $domain], admin_url('admin.php'));
    $notice = get_transient('corsivo_multilingual_string_notice_' . get_current_user_id());
    ?>
    <div class="wrap cm-strings corsivo-admin-workspace corsivo-admin-workspace--wide">
        <header class="cm-strings-heading"><h1><?php esc_html_e('String translations', 'corsivo-multilingual'); ?></h1><p class="description"><?php esc_html_e('Translate interface texts registered by themes and plugins.', 'corsivo-multilingual'); ?></p></header>
        <?php if ($notice) : delete_transient('corsivo_multilingual_string_notice_' . get_current_user_id()); ?>
            <div class="notice notice-error"><p><?php echo esc_html($notice); ?></p></div>
        <?php elseif (isset($_GET['saved']) && $_GET['saved'] === '1') : ?>
            <div class="notice notice-success"><p><?php esc_html_e('Catalog updated.', 'corsivo-multilingual'); ?></p></div>
        <?php endif; ?>
        <?php render_admin_workspace_navigation('strings'); ?>
        <div class="corsivo-admin-workspace__layout">
        <nav class="corsivo-admin-workspace__sidebar" aria-label="<?php esc_attr_e('String translation tools', 'corsivo-multilingual'); ?>">
            <?php foreach ($views as $key => $label) : ?><a class="corsivo-admin-workspace__section" href="<?php echo esc_url(add_query_arg('view', $key, $base_url)); ?>" <?php echo $view === $key ? 'aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a><?php endforeach; ?>
        </nav>
        <section class="cm-strings-panel corsivo-admin-workspace__content">
        <?php if ($view === 'translate') :
            $total = $domain === '' ? 0 : (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . string_table() . ' WHERE domain = %s', $domain));
            $pages = max(1, (int) ceil($total / 50));
            $page = min($pages, max(1, (int) ($_GET['paged'] ?? 1)));
            $rows = $total === 0 ? [] : $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . string_table() . ' WHERE domain = %s ORDER BY id LIMIT 50 OFFSET %d', $domain, ($page - 1) * 50), ARRAY_A);
            ?>
            <?php if ($domains) : ?>
                <form method="get" class="cm-strings-filters">
                    <input type="hidden" name="page" value="corsivo-multilingual-strings">
                    <?php string_translator_language_field($languages, $language, 'cm-strings-language'); ?>
                    <div class="cm-strings-field"><label for="cm-strings-domain"><?php esc_html_e('Text domain', 'corsivo-multilingual'); ?></label><select name="domain" id="cm-strings-domain"><?php foreach ($domains as $name) : ?><option value="<?php echo esc_attr($name); ?>" <?php selected($domain, $name); ?>><?php echo esc_html($name); ?></option><?php endforeach; ?></select></div>
                    <button type="submit" class="button"><?php esc_html_e('Apply filters', 'corsivo-multilingual'); ?></button>
                </form>
            <?php endif; ?>
            <?php if (!$rows) : ?>
                <div class="cm-strings-empty"><h2><?php esc_html_e('No strings to translate yet', 'corsivo-multilingual'); ?></h2><p><?php esc_html_e('Import a PO catalog or add a string manually. Registered texts will appear here.', 'corsivo-multilingual'); ?></p><div class="cm-strings-empty-actions"><a class="button button-primary" href="<?php echo esc_url(add_query_arg('view', 'import', $base_url)); ?>"><?php esc_html_e('Import catalog', 'corsivo-multilingual'); ?></a><a class="button" href="<?php echo esc_url(add_query_arg('view', 'register', $base_url)); ?>"><?php esc_html_e('Add string', 'corsivo-multilingual'); ?></a></div></div>
            <?php else : ?>
                <p class="cm-strings-count"><?php echo esc_html(sprintf(__('%1$d–%2$d of %3$d strings', 'corsivo-multilingual'), ($page - 1) * 50 + 1, min($page * 50, $total), $total)); ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="cm-strings-editor" data-cm-strings-form>
                    <?php string_translator_form_fields($domain, $language, 'save'); ?><input type="hidden" name="paged" value="<?php echo $page; ?>">
                    <table class="widefat cm-strings-table"><thead><tr><th scope="col"><?php esc_html_e('Original text', 'corsivo-multilingual'); ?></th><th scope="col"><?php echo esc_html(sprintf(__('Translation · %s', 'corsivo-multilingual'), $languages[$language]['name'])); ?></th></tr></thead><tbody><?php foreach ($rows as $row) { render_string_translator_row($row, $language); } ?></tbody></table>
                    <div class="cm-strings-actions"><button type="submit" class="button button-primary"><?php esc_html_e('Save translations', 'corsivo-multilingual'); ?></button><span data-cm-strings-state role="status" aria-live="polite" data-dirty="<?php esc_attr_e('Unsaved changes', 'corsivo-multilingual'); ?>"></span></div>
                </form>
                <?php if ($pages > 1) : ?><nav class="cm-strings-pagination" aria-label="<?php esc_attr_e('Translation pages', 'corsivo-multilingual'); ?>"><?php echo wp_kses_post(paginate_links(['base' => add_query_arg('paged', '%#%', $base_url), 'total' => $pages, 'current' => $page])); ?></nav><?php endif; ?>
            <?php endif; ?>
        <?php elseif ($view === 'import') : ?>
            <div class="cm-strings-section-head"><h2><?php esc_html_e('Import PO catalog', 'corsivo-multilingual'); ?></h2><p class="description"><?php esc_html_e('Choose the destination language, text domain and PO file.', 'corsivo-multilingual'); ?></p></div>
            <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="cm-strings-tool-form" data-cm-strings-form>
                <?php string_translator_form_fields('', '', 'import'); ?>
                <div class="cm-strings-grid2"><?php string_translator_language_field($languages, $language, 'cm-import-language'); ?><div class="cm-strings-field"><label for="cm-import-domain"><?php esc_html_e('Text domain', 'corsivo-multilingual'); ?></label><input type="text" id="cm-import-domain" name="domain" required value="<?php echo esc_attr($domain); ?>" placeholder="my-plugin"><p class="description"><?php esc_html_e('The text domain used by the theme or plugin.', 'corsivo-multilingual'); ?></p></div></div>
                <div class="cm-strings-field"><label for="cm-import-catalog"><?php esc_html_e('PO file', 'corsivo-multilingual'); ?></label><input type="file" id="cm-import-catalog" name="catalog" accept=".po" required><p class="description"><?php esc_html_e('Imports up to 2,000 strings and their plural rules. Fuzzy translations remain untranslated.', 'corsivo-multilingual'); ?></p></div>
                <div class="cm-strings-actions"><button type="submit" class="button button-primary"><?php esc_html_e('Import catalog', 'corsivo-multilingual'); ?></button><span data-cm-strings-state role="status" aria-live="polite" data-dirty="<?php esc_attr_e('Unsaved changes', 'corsivo-multilingual'); ?>"></span></div>
            </form>
        <?php else : ?>
            <div class="cm-strings-section-head"><h2><?php esc_html_e('Add a string', 'corsivo-multilingual'); ?></h2><p class="description"><?php esc_html_e('Register the original text, then translate it from the Translations section.', 'corsivo-multilingual'); ?></p></div>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="cm-strings-tool-form" data-cm-strings-form>
                <?php string_translator_form_fields('', $language, 'register'); ?>
                <div class="cm-strings-grid2"><div class="cm-strings-field"><label for="cm-register-domain"><?php esc_html_e('Text domain', 'corsivo-multilingual'); ?></label><input type="text" id="cm-register-domain" name="domain" value="<?php echo esc_attr($domain); ?>" required placeholder="my-plugin"><p class="description"><?php esc_html_e('The text domain used by the theme or plugin.', 'corsivo-multilingual'); ?></p></div><div class="cm-strings-field"><label for="cm-register-name"><?php esc_html_e('Identifier', 'corsivo-multilingual'); ?></label><input type="text" id="cm-register-name" name="name" required placeholder="welcome_message"><p class="description"><?php esc_html_e('A stable name to identify this string.', 'corsivo-multilingual'); ?></p></div></div>
                <div class="cm-strings-field"><label for="cm-register-source"><?php esc_html_e('Original text', 'corsivo-multilingual'); ?></label><textarea id="cm-register-source" name="source" required rows="4"></textarea></div>
                <details class="cm-strings-details"><summary><?php esc_html_e('Context and plurals (optional)', 'corsivo-multilingual'); ?></summary><div class="cm-strings-field"><label for="cm-register-context"><?php esc_html_e('Context', 'corsivo-multilingual'); ?></label><input type="text" id="cm-register-context" name="context"><p class="description"><?php esc_html_e('Distinguishes identical texts with different meanings.', 'corsivo-multilingual'); ?></p></div><div class="cm-strings-field"><label for="cm-register-plural"><?php esc_html_e('Plural source, if needed', 'corsivo-multilingual'); ?></label><textarea id="cm-register-plural" name="plural" rows="3"></textarea></div></details>
                <div class="cm-strings-actions"><button type="submit" class="button button-primary"><?php esc_html_e('Add string', 'corsivo-multilingual'); ?></button><span data-cm-strings-state role="status" aria-live="polite" data-dirty="<?php esc_attr_e('Unsaved changes', 'corsivo-multilingual'); ?>"></span></div>
            </form>
        <?php endif; ?>
        </section>
        </div>
        <p class="cm-strings-footer description"><?php esc_html_e('To translate pages and posts, use the Translations panel in the WordPress editor.', 'corsivo-multilingual'); ?></p>
    </div>
    <?php
}
