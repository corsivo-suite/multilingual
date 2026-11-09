const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const mount = (hash = '') => {
    const sections = ['languages', 'urls', 'content', 'advanced'];
    const dom = new JSDOM(`<div class="cm-settings"><form id="cm-settings-form" data-home="https://example.test">
        <input name="_wp_http_referer"><span id="cm-save-state"></span>
        <nav class="cm-nav">${sections.map((section) => `<a href="#${section}" data-cm-tab="${section}">${section}</a>`).join('')}</nav>
        <section class="cm-panel" id="cm-panel-languages"><span id="cm-language-count"></span><div id="cm-language-list">
        <details data-cm-language="0"><summary><span data-cm-name-label></span><span data-cm-code-label></span><span data-cm-locale-label></span><span data-cm-default-badge></span><span data-cm-edit-label></span></summary>
        <input name="code" data-cm-field="code" value="it" required><input name="name" data-cm-field="name" value="Italiano" required><input name="locale" data-cm-field="locale" value="it_IT" required>
        <input name="default" type="radio" data-cm-default checked><button data-cm-remove type="button">Remove</button></details></div><button id="cm-add-language" type="button">Add</button></section>
        <section class="cm-panel" id="cm-panel-urls"><input name="settings[url_mode]" type="radio" value="directory" checked><input id="cm-language-parameter" name="parameter" value="lang" required><input id="cm-prefix-default" type="checkbox">
        <div data-cm-modes="domain"><div id="cm-domains"><div data-cm-domain="0"><label>Italiano</label><input name="domain" type="url"></div></div></div><div id="cm-url-examples"></div></section>
        <section class="cm-panel" id="cm-panel-content"><input name="post_types[]" value="page" type="checkbox" checked></section>
        <section class="cm-panel" id="cm-panel-advanced"><input name="provider" value=""></section>
        </form></div>`, { url: `https://example.test/wp-admin/admin.php?page=corsivo-languages${hash}`, runScripts: 'outside-only' });
    dom.window.wp = { i18n: { __: (value) => value } };
    dom.window.eval(readFileSync(join(__dirname, '../assets/settings.js'), 'utf8'));
    return dom;
};

const values = (window) => [...new window.FormData(window.document.querySelector('form')).entries()].filter(([key]) => key !== '_wp_http_referer');

test('deep links, section navigation and history preserve every form value', () => {
    const dom = mount('#advanced');
    const { window } = dom;
    const { document } = window;
    assert.equal(document.querySelector('#cm-panel-advanced').hidden, false);
    const name = document.querySelector('[name="name"]');
    name.value = 'Italiano modificato';
    const before = values(window);
    document.querySelector('[data-cm-tab="urls"]').click();
    assert.equal(window.location.hash, '#urls');
    assert.equal(document.querySelector('[data-cm-tab="urls"]').getAttribute('aria-current'), 'page');
    assert.equal(document.querySelector('#cm-panel-advanced').hidden, true);
    assert.deepEqual(values(window), before);
    window.history.replaceState(null, '', '#content');
    window.dispatchEvent(new window.PopStateEvent('popstate'));
    assert.equal(document.querySelector('#cm-panel-content').hidden, false);
    assert.equal(document.querySelector('[name="_wp_http_referer"]').value.endsWith('#content'), true);
    assert.deepEqual(values(window), before);
    assert.equal(document.querySelectorAll('[disabled]').length, 1);
    dom.window.close();
});

test('invalid hidden language fields reveal their panel and details without allowing save', () => {
    const dom = mount('#advanced');
    const { window } = dom;
    const { document } = window;
    const name = document.querySelector('[name="name"]');
    name.value = '';
    name.dispatchEvent(new window.Event('input', { bubbles: true }));
    const submit = new window.Event('submit', { bubbles: true, cancelable: true });
    document.querySelector('form').dispatchEvent(submit);
    assert.equal(submit.defaultPrevented, true);
    assert.equal(document.querySelector('#cm-panel-languages').hidden, false);
    assert.equal(document.querySelector('details').open, true);
    assert.equal(document.activeElement, name);
    const unload = new window.Event('beforeunload', { cancelable: true });
    window.dispatchEvent(unload);
    assert.equal(unload.defaultPrevented, true);
    dom.window.close();
});
