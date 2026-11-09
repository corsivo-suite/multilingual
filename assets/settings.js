(() => {
    const root = document.querySelector('.cm-settings');
    if (!root) return;

    const { __ } = wp.i18n;
    const domain = 'corsivo-multilingual';
    const form = root.querySelector('#cm-settings-form');
    const list = root.querySelector('#cm-language-list');
    const domains = root.querySelector('#cm-domains');
    const tabs = [...root.querySelectorAll('[data-cm-tab]')];
    const panels = [...root.querySelectorAll('.cm-panel')];
    const saveState = root.querySelector('#cm-save-state');
    const rows = () => [...list.querySelectorAll('[data-cm-language]')];
    const field = (row, name) => row.querySelector(`[data-cm-field="${name}"]`);
    let nextIndex = rows().length;
    let dirty = false;
    let submitting = false;

    const setDirty = () => {
        dirty = true;
        saveState.textContent = __('Unsaved changes', domain);
    };

    const activateTab = (key, updateHistory = false) => {
        if (!tabs.some((tab) => tab.dataset.cmTab === key)) key = 'languages';
        tabs.forEach((tab) => {
            const selected = tab.dataset.cmTab === key;
            if (selected) tab.setAttribute('aria-current', 'page');
            else tab.removeAttribute('aria-current');
        });
        panels.forEach((panel) => { panel.hidden = panel.id !== `cm-panel-${key}`; });
        const url = new URL(window.location.href);
        url.hash = key;
        if (updateHistory && url.href !== window.location.href) window.history.pushState(null, '', url);
        const referer = form.querySelector('[name="_wp_http_referer"]');
        if (referer) referer.value = `${url.pathname}${url.search}${url.hash}`;
    };

    tabs.forEach((tab) => {
        tab.addEventListener('click', (event) => {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            activateTab(tab.dataset.cmTab, true);
        });
    });
    window.addEventListener('hashchange', () => activateTab(window.location.hash.slice(1)));
    window.addEventListener('popstate', () => activateTab(window.location.hash.slice(1)));

    const updatePreview = () => {
        const mode = form.querySelector('[name$="[url_mode]"]:checked').value;
        const parameter = root.querySelector('#cm-language-parameter').value.trim() || 'lang';
        const prefixDefault = root.querySelector('#cm-prefix-default').checked;
        root.querySelectorAll('[data-cm-modes]').forEach((group) => {
            group.hidden = !group.dataset.cmModes.split(' ').includes(mode) && !group.contains(document.activeElement);
        });
        domains.querySelectorAll('input').forEach((input) => { input.required = mode === 'domain'; });
        const preview = root.querySelector('#cm-url-examples');
        preview.replaceChildren();
        rows().forEach((row) => {
            const code = field(row, 'code').value.trim();
            if (!code) return;
            const isDefault = row.querySelector('[data-cm-default]').checked;
            let base = form.dataset.home.replace(/\/$/, '');
            if (mode === 'domain') {
                base = domains.querySelector(`[data-cm-domain="${row.dataset.cmLanguage}"] input`).value.trim().replace(/\/$/, '');
            }
            const item = document.createElement('div');
            item.className = 'cm-url-example';
            const label = document.createElement('span');
            label.textContent = field(row, 'name').value || code;
            const address = document.createElement('code');
            let url = `${base}/`;
            if (mode === 'directory' && (!isDefault || prefixDefault)) url += `${code}/`;
            if (mode === 'query' && (!isDefault || prefixDefault)) url += `?${parameter}=${code}`;
            address.textContent = base ? url : __('Enter a domain to see the preview.', domain);
            item.append(label, address);
            preview.append(item);
        });
    };

    const refreshRows = () => {
        const languages = rows();
        const codes = languages.map((row) => field(row, 'code').value.trim());
        root.querySelector('#cm-language-count').textContent = languages.length;
        languages.forEach((row) => {
            const codeField = field(row, 'code');
            const code = codeField.value.trim();
            const name = field(row, 'name').value || __('New language', domain);
            const selected = row.querySelector('[data-cm-default]');
            selected.value = code;
            row.querySelector('[data-cm-name-label]').textContent = name;
            row.querySelector('[data-cm-code-label]').textContent = code.toUpperCase() || '+';
            row.querySelector('[data-cm-locale-label]').textContent = field(row, 'locale').value;
            row.querySelector('[data-cm-default-badge]').hidden = !selected.checked;
            const remove = row.querySelector('[data-cm-remove]');
            remove.disabled = languages.length === 1 || selected.checked;
            remove.title = languages.length === 1 ? __('Keep at least one language.', domain) : (selected.checked ? __('Choose another default language before removing this one.', domain) : '');
            codeField.setCustomValidity(code && codes.filter((value) => value === code).length > 1 ? __('Each language code must be unique.', domain) : '');
            domains.querySelector(`[data-cm-domain="${row.dataset.cmLanguage}"] label`).textContent = name;
        });
        updatePreview();
    };

    const bindRow = (row) => {
        row.addEventListener('toggle', () => {
            row.querySelector('[data-cm-edit-label]').textContent = row.open ? __('Close', domain) : __('Edit', domain);
        });
        row.querySelector('[data-cm-preset]')?.addEventListener('change', (event) => {
            const option = event.target.selectedOptions[0];
            if (!option.value || option.value === 'custom') {
                field(row, 'name').focus();
                return;
            }
            field(row, 'name').value = option.dataset.name;
            field(row, 'locale').value = option.value;
            field(row, 'code').value = option.dataset.code;
            refreshRows();
            setDirty();
        });
        row.querySelector('[data-cm-remove]').addEventListener('click', () => {
            if (rows().length === 1 || row.querySelector('[data-cm-default]').checked) return;
            if (!window.confirm(__('Remove this language? Changes take effect when you save.', domain))) return;
            domains.querySelector(`[data-cm-domain="${row.dataset.cmLanguage}"]`).remove();
            row.remove();
            refreshRows();
            setDirty();
            root.querySelector('#cm-add-language').focus();
        });
    };

    const cloneTemplate = (selector, index) => {
        const fragment = root.querySelector(selector).content.cloneNode(true);
        fragment.querySelectorAll('*').forEach((element) => {
            [...element.attributes].forEach((attribute) => {
                if (attribute.value.includes('__INDEX__')) element.setAttribute(attribute.name, attribute.value.replaceAll('__INDEX__', String(index)));
            });
        });
        return fragment;
    };

    root.querySelector('#cm-add-language').addEventListener('click', () => {
        const incomplete = rows().find((row) => !field(row, 'code').value || !field(row, 'name').value || !field(row, 'locale').value);
        if (incomplete) {
            incomplete.open = true;
            (incomplete.querySelector('[data-cm-preset]') || field(incomplete, 'name')).focus();
            return;
        }
        const index = nextIndex++;
        domains.append(cloneTemplate('#cm-domain-template', index));
        list.append(cloneTemplate('#cm-language-template', index));
        const row = list.lastElementChild;
        bindRow(row);
        refreshRows();
        setDirty();
        row.querySelector('[data-cm-preset]').focus();
    });

    form.addEventListener('input', () => { refreshRows(); setDirty(); });
    form.addEventListener('change', () => { refreshRows(); setDirty(); });
    form.noValidate = true;
    form.addEventListener('submit', (event) => {
        refreshRows();
        const invalid = [...form.elements].find((input) => input.willValidate && !input.validity.valid);
        if (invalid) {
            event.preventDefault();
            const panel = invalid.closest('.cm-panel');
            if (panel) activateTab(panel.id.replace('cm-panel-', ''), true);
            let parent = invalid.parentElement;
            while (parent && parent !== form) {
                if (parent.tagName === 'DETAILS') parent.open = true;
                if (parent.hasAttribute('data-cm-modes')) parent.hidden = false;
                parent = parent.parentElement;
            }
            invalid.focus();
            invalid.reportValidity();
            return;
        }
        submitting = true;
        saveState.textContent = __('Saving…', domain);
    });
    window.addEventListener('beforeunload', (event) => {
        if (dirty && !submitting) { event.preventDefault(); event.returnValue = ''; }
    });

    rows().forEach(bindRow);
    refreshRows();
    root.classList.add('cm-enhanced');
    activateTab(window.location.hash.slice(1));
})();
