const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const source = readFileSync(join(__dirname, '../assets/admin-terms.js'), 'utf8');

test('Gutenberg scopes the parent picker and translated terms to the edited document', (t) => {
    const { window } = new JSDOM('', { url: 'https://example.test/wp-admin/post.php', runScripts: 'outside-only' });
    t.after(() => window.close());
    window.corsivoAdminTerms = {
        language: 'en', postId: 42, parents: '/wp/v2/pages', terms: ['/wp/v2/categories'],
    };
    let middleware;
    window.wp = { apiFetch: { use: (fn) => { middleware = fn; } } };
    window.eval(source);
    const route = (options) => new URL(middleware(options, (request) => request).path, window.location.origin);
    const parents = route({ path: '/wp/v2/pages?parent_exclude=42&search=home' });
    assert.equal(parents.searchParams.get('corsivo_language'), 'en');
    assert.equal(parents.searchParams.get('search'), 'home');
    const terms = route({ path: '/wp/v2/categories?_fields=id,name,parent' });
    assert.equal(terms.searchParams.get('corsivo_language'), 'en');
    const created = route({ path: '/wp/v2/categories', method: 'POST', data: { name: 'Sculpture' } });
    assert.equal(created.searchParams.get('cm_editor_post'), '42');
    for (const path of [
        '/wp/v2/pages?parent_exclude=5', '/wp/v2/pages?search=home',
        '/wp/v2/tags?_fields=id,name,parent', '/wp/v2/categories/2',
        '/wp/v2/categories?_fields=name,parent&corsivo_language=all',
        'https://elsewhere.test/wp/v2/categories?_fields=name,parent',
    ]) {
        const request = { path };
        assert.equal(middleware(request, (result) => result), request);
    }
});

test('translated term lists retain language through search and inline updates', async (t) => {
    const { window } = new JSDOM(`
        <div class="wrap"><form class="search-form"></form></div>
        <nav class="cm-list-languages">
            <a data-language="it"><span data-count="1"></span></a>
            <a data-language="en"><span data-count="2"></span></a>
            <a data-language="all"><span data-count="3"></span></a>
        </nav>
        <form id="posts-filter"><table><tbody id="the-list"></tbody></table></form>
    `, { url: 'https://example.test/wp-admin/edit-tags.php', runScripts: 'outside-only' });
    t.after(() => window.close());
    window.corsivoAdminTerms = { language: 'en', translatePosts: true };
    window.eval(source);
    const { document } = window;
    assert.equal(document.querySelector('[name="corsivo_language"]').value, 'en');
    const row = document.querySelector('#the-list').insertRow();
    row.innerHTML = '<td data-term-language="en"></td><td class="column-posts"><a href="edit.php?cat=6">2</a></td>';
    await Promise.resolve();
    const counts = () => Array.from(document.querySelectorAll('[data-count]'), (node) => node.dataset.count);
    assert.deepEqual(counts(), ['1', '3', '4']);
    assert.equal(row.querySelector('a').search, '?cat=6&corsivo_language=en');
    row.remove();
    await Promise.resolve();
    assert.deepEqual(counts(), ['1', '2', '3']);
});
