const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const { JSDOM } = require('jsdom');

const adapter = readFileSync(join(__dirname, '../assets/admin-teca.js'), 'utf8');
const admin = 'https://example.test/wp-admin/';

test('Teca mounts one toolbar after React renders and guards unsaved slides', async () => {
    const { window } = new JSDOM('<div id="cteca-tour-editor"></div><div hidden id="cm-teca-language"></div>', { runScripts: 'outside-only' });
    const listUrl = admin + 'edit.php?post_type=cteca_tour&corsivo_language=en';
    window.corsivoTecaLanguages = { id: 12, language: 'en', listUrl };
    let dirty;
    window.wp = { hooks: { addFilter: (hook, namespace, fn) => {
        assert.equal(hook, 'corsivo.multilingual.editorDirty');
        dirty = fn;
    } } };
    window.eval(adapter);
    const root = window.document.getElementById('cteca-tour-editor');
    root.innerHTML = '<header><a class="cteca-route__back"></a><div class="cteca-route__heading"></div><span class="cteca-route__saved"></span></header>';
    await Promise.resolve();
    assert.equal(root.querySelector('#cm-teca-language').hidden, false);
    assert.equal(root.querySelector('a').href, listUrl);
    assert.equal(dirty(false, 12), false);
    root.querySelector('span').className = 'cteca-route__unsaved';
    assert.equal(dirty(false, 12), true);
    assert.equal(dirty(false, 13), false);
    window.close();
});

test('Shared media editor retains its working language through Teca saves', async () => {
    const { window } = new JSDOM('', { url: admin + 'post.php?post=7&cm_work=en', runScripts: 'outside-only' });
    const listUrl = admin + 'edit.php?post_type=cteca_image&cm_work=en';
    const image = (id) => ({
        id,
        createTourUrl: admin + 'post-new.php?post_type=cteca_tour&artwork=' + id,
        editUrl: admin + 'post.php?post=' + id,
        listUrl: admin + 'edit.php?post_type=cteca_image',
    });
    window.corsivoTecaLanguages = { id: 7, language: 'en', listUrl };
    window.ctecaImageEditor = { image: image(7) };
    let middleware;
    window.wp = { apiFetch: { use: (fn) => { middleware = fn; } } };
    window.eval(adapter);
    const options = { path: '/corsivo-teca/v1/editor/7', method: 'POST' };
    const saved = await middleware(options, async () => image(7));
    for (const data of [window.ctecaImageEditor.image, saved]) {
        assert.equal(data.createTourUrl, image(7).createTourUrl + '&corsivo_language=en');
        assert.equal(data.editUrl, image(7).editUrl + '&cm_work=en');
        assert.equal(data.listUrl, listUrl);
    }
    assert.deepEqual(await middleware({ path: '/wp/v2/posts/7' }, async () => image(7)), image(7));
    assert.deepEqual(await middleware(options, async () => image(8)), image(8));
    window.close();
});
