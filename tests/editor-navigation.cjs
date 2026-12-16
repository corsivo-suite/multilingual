const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { after, test } = require('node:test');
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<!doctype html><body><main></main></body>', {
    runScripts: 'outside-only',
    url: 'https://example.test/wp-admin/post.php?post=1&action=edit',
    pretendToBeVisual: true,
});
const { window } = dom;
after(() => window.close());
for (const key of ['window', 'document', 'HTMLElement', 'HTMLInputElement', 'SVGElement', 'MutationObserver', 'Element', 'Node', 'getComputedStyle', 'requestAnimationFrame', 'cancelAnimationFrame', 'File', 'FileList']) {
    global[key] = window[key];
}
global.matchMedia = window.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} });
global.ShadowRoot = window.ShadowRoot;
global.HTMLDocument = window.HTMLDocument;
global.HTMLIFrameElement = window.HTMLIFrameElement;
global.ResizeObserver = window.ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
global.IS_REACT_ACT_ENVIRONMENT = true;

const { act } = require('react');
const element = require('@wordpress/element');
const el = element.createElement;
const config = { id: 1, type: 'post', language: 'it', name: 'Italiano', listUrl: 'edit.php?corsivo_language=it' };
const details = {
    ...config,
    status: 'publish',
    state: {},
    missing: [],
    can_create: true,
    translations: [
        { ...config, title: 'Testq', status_label: 'Published', exists: true, editable: true },
        { id: 2, language: 'en', name: 'English', title: 'Testq', status_label: 'Draft', exists: true, editable: true, edit_url: 'post.php?post=2&corsivo_language=en' },
        { language: 'fr', name: 'French', exists: false },
        { id: 3, language: 'de', name: 'German', title: 'Testq', status_label: 'Trash', exists: true, editable: true, trash_url: 'edit.php?post_status=trash&corsivo_language=de' },
    ],
};
let dirty = false;
let renderPlugin;
const writes = [];
const searches = [];
const stores = {
    'core/editor': {
        getCurrentPostId: () => 1,
        isEditedPostDirty: () => dirty,
        isSavingPost: () => false,
        getCurrentPost: () => ({ status: details.status }),
    },
    'core/preferences': { get: (scope, key) => key === 'fullscreenMode' },
    'core/viewport': { isViewportMatch: () => true },
};
window.corsivoTranslationEditor = config;
window.wp = {
    element,
    components: require('@wordpress/components'),
    i18n: require('@wordpress/i18n'),
    hooks: require('@wordpress/hooks'),
    data: { select: (key) => stores[key], useSelect: (fn) => fn((key) => stores[key]) },
    editor: {
        PluginSidebar: ({ icon, children }) => el('aside', null, icon, children),
        PluginDocumentSettingPanel: () => null,
        PluginPrePublishPanel: ({ children }) => el('footer', null, children),
    },
    editPost: {
        __experimentalMainDashboardButton: ({ children }) => children({ length: 2 }),
        __experimentalFullscreenModeClose: ({ href }) => el('a', { id: 'back', href }, 'Back'),
    },
    plugins: { registerPlugin: (name, plugin) => { renderPlugin = plugin.render; } },
    domReady: (callback) => callback(),
    apiFetch: async ({ path, method, data }) => {
        if (method === 'POST') writes.push({ ...data });
        if (path.includes('/jobs/')) return { status: 'running' };
        if (path.includes('/search?')) {
            searches.push(path);
            return { items: [{ id: 42, title: 'Pomme', status_label: 'Draft' }], more: false };
        }
        return details;
    },
};
const source = readFileSync(join(__dirname, '../assets/editor.js'), 'utf8');
const button = (text) => Array.from(document.querySelectorAll('button')).find((node) => node.textContent === text);
const click = (node) => act(async () => { node.click(); });

test('editor navigation, reassignment, search and draft creation stay separate', async () => {
    window.eval(source);
    const root = element.createRoot(document.querySelector('main'));
    const render = () => act(async () => root.render(el(renderPlugin)));
    await render();
    assert.equal(document.querySelector('aside > .cml-editor-badge').textContent, 'ITItaliano');
    assert.match(document.querySelector('footer').textContent, /publishing the Italiano version/);
    assert.equal(document.querySelector('#back').getAttribute('href'), config.listUrl);
    const english = document.querySelector('a[href*="post=2"]');
    assert.equal(english.textContent, 'Open English');
    assert.match(english.closest('section').textContent, /Draft/);
    assert.equal(document.querySelector('a[href*="trash"]').textContent, 'View trash');
    assert.equal(button('Create draft in German'), undefined);

    dirty = true;
    await render();
    assert.equal(english.target, '_blank');
    assert.equal(button('Create draft in French').disabled, true);
    assert.deepEqual(writes, []);
    dirty = false;
    await render();

    const advanced = document.querySelector('.cml-editor-advanced');
    assert.equal(advanced.open, false);
    assert.ok(advanced.contains(button('Unlink English')));
    await click(advanced.querySelector('summary'));
    const language = advanced.querySelector('.cml-editor-correction select');
    assert.deepEqual(Array.from(language.options, (option) => option.value), ['', 'fr']);
    await act(async () => { language.value = 'fr'; language.dispatchEvent(new window.Event('change', { bubbles: true })); });
    window.confirm = () => false;
    await click(button('Change language'));
    await click(button('Unlink English'));
    assert.deepEqual(writes, []);
    window.confirm = () => true;
    await click(button('Change language'));
    await click(button('Unlink English'));
    assert.deepEqual(writes.splice(0), [
        { action: 'language', target_language: 'fr' },
        { action: 'unlink', target_id: 2 },
    ]);

    const input = document.querySelector('.cml-editor-search input');
    await act(async () => {
        Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set.call(input, 'Pomme');
        input.dispatchEvent(new window.Event('input', { bubbles: true }));
    });
    await act(async () => new Promise((resolve) => setTimeout(resolve, 300)));
    assert.match(searches[0], /target_language=fr&search=Pomme/);
    await click(document.querySelector('.cml-editor-candidate input'));
    await click(button('Link French'));
    await click(button('Create draft in French'));
    assert.deepEqual(writes.splice(0), [
        { action: 'link', target_id: 42, target_language: 'fr' },
        { action: 'create', target_language: 'fr', use_ai: false },
    ]);
    details.ai_available = true;
    details.status = 'draft';
    details.job_id = 'job';
    await render();
    assert.match(document.body.textContent, /AI translation in progress/);
    assert.equal(button('Replace this draft with an AI translation').disabled, true);
    await act(async () => root.unmount());
    details.ai_available = false;
    details.status = 'publish';
    delete details.job_id;
});

test('classic editor refuses dirty mutations and never submits the post form', async () => {
    delete window.corsivoTranslationEditor;
    const container = document.createElement('form');
    container.id = 'post';
    container.innerHTML = '<div data-corsivo-translation-editor="1" data-compact="0" data-language="it" data-name="Italiano"></div>';
    document.body.appendChild(container);
    window.wp.autosave = { server: { postChanged: () => true } };
    let submits = 0;
    container.addEventListener('submit', (event) => { submits++; event.preventDefault(); });
    await act(async () => window.eval(source));
    await click(button('Create draft in French'));
    assert.match(container.textContent, /Save or discard your changes/);
    assert.equal(submits, 0);
    assert.deepEqual(writes, []);
    container.remove();
});

test('compact editor loads translations on open and respects the custom dirty guard', async () => {
    const container = document.createElement('header');
    container.innerHTML = '<div data-corsivo-translation-editor="1" data-compact="1" data-language="it" data-name="Italiano"></div>';
    document.body.appendChild(container);
    window.wp.hooks.addFilter('corsivo.multilingual.editorDirty', 'test/guard', (value, id) => id === 1 || value);
    await act(async () => window.eval(source));
    const trigger = container.querySelector('.cml-editor-trigger');
    assert.equal(trigger.textContent, 'ITItaliano');
    assert.equal(document.querySelector('.cml-editor'), null);
    await click(trigger);
    assert.ok(document.querySelector('.cml-editor-popover .cml-editor'));
    await click(button('Create draft in French'));
    assert.match(document.body.textContent, /Save or discard your changes/);
    assert.deepEqual(writes, []);
    await click(trigger);
});
