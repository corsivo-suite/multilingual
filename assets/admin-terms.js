(() => {
    const config = window.corsivoAdminTerms;
    if (!config) return;

    if (config.terms) {
        wp.apiFetch.use((options, next) => {
            if (!options.path || options.url || options.data?.corsivo_language !== undefined) return next(options);
            const url = new URL(options.path, window.location.origin);
            if (url.origin !== window.location.origin) return next(options);
            const route = url.pathname.replace(/\/$/, '');
            const params = url.searchParams;
            if (params.has('corsivo_language') || params.has('cm_editor_post')) return next(options);
            const method = (options.method || 'GET').toUpperCase();
            if (method === 'GET') {
                const fields = (params.get('_fields') || '').split(',');
                const parents = route === config.parents && params.get('parent_exclude') === String(config.postId);
                const terms = config.terms.includes(route) && fields.includes('name')
                    && (fields.includes('parent') || params.has('search'));
                if (!terms && !parents) return next(options);
                params.set('corsivo_language', config.language);
            } else if (method === 'POST' && config.terms.includes(route) && options.data?.name) {
                params.set('cm_editor_post', config.postId);
            } else {
                return next(options);
            }
            return next({ ...options, path: url.pathname + url.search });
        });
        return;
    }

    if (config.postId) {
        jQuery.ajaxPrefilter((options) => {
            const url = new URL(options.url, window.location.href);
            if (url.origin !== window.location.origin || !url.pathname.endsWith('/admin-ajax.php')) return;
            if (options.data && typeof options.data !== 'string') return;
            const params = new URLSearchParams(options.data);
            const action = params.get('action') || '';
            const taxonomy = ['get-tagcloud', 'ajax-tag-search'].includes(action) ? params.get('tax')
                : (action.startsWith('add-') ? action.slice(4) : '');
            if (!config.taxonomies.includes(taxonomy) || params.has('corsivo_language')) return;
            params.set('cm_editor_post', config.postId);
            options.data = params.toString();
        });
        return;
    }

    const list = document.querySelector('#posts-filter #the-list');
    if (list) {
        const form = document.querySelector('.wrap form.search-form');
        if (form && !form.elements.corsivo_language) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'corsivo_language';
            input.value = config.language;
            form.append(input);
        }
        const updateRow = (row, change) => {
            const language = row.querySelector?.('[data-term-language]')?.dataset.termLanguage;
            if (!language) return;
            const link = row.querySelector('.column-posts a');
            if (link && config.translatePosts) {
                const url = new URL(link.href);
                url.searchParams.set('corsivo_language', language);
                link.href = url.href;
            }
            if (!change) return;
            for (const tab of document.querySelectorAll('.cm-list-languages [data-language]')) {
                if (![language, 'all'].includes(tab.dataset.language)) continue;
                const count = tab.querySelector('[data-count]');
                if (!count) continue;
                const value = Math.max(0, Number(count.dataset.count) + change);
                count.dataset.count = value;
                count.textContent = '(' + value.toLocaleString(document.documentElement.lang || undefined) + ')';
            }
        };
        list.querySelectorAll('tr').forEach((row) => updateRow(row, 0));
        new MutationObserver((changes) => {
            for (const change of changes) {
                change.removedNodes.forEach((row) => updateRow(row, -1));
                change.addedNodes.forEach((row) => updateRow(row, 1));
            }
        }).observe(list, { childList: true });
        return;
    }

    const search = document.getElementById('cm-term-search');
    if (!search) return;
    const results = document.getElementById('cm-term-results');
    const status = document.getElementById('cm-term-status');
    const confirm = search.form.elements.corsivo_confirm_term_link;
    let timer;
    let request;
    search.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') event.preventDefault();
    });
    search.addEventListener('input', () => {
        clearTimeout(timer);
        request?.abort();
        results.replaceChildren();
        results.hidden = results.disabled = confirm.disabled = true;
        status.textContent = '';
        const query = search.value.trim();
        if (!query) return;
        timer = setTimeout(async () => {
            request = new AbortController();
            const params = new URLSearchParams({
                action: 'corsivo_find_terms',
                term_id: search.form.elements.tag_ID.value,
                _ajax_nonce: search.dataset.nonce,
                s: query,
            });
            try {
                const response = await fetch(window.ajaxurl + '?' + params, { signal: request.signal });
                const body = await response.json();
                if (!body.success) throw new Error();
                for (const item of body.data) results.add(new Option(item.label, item.id));
                results.hidden = results.disabled = confirm.disabled = !results.options.length;
                if (results.hidden) status.textContent = status.dataset.empty;
            } catch (error) {
                if (error.name !== 'AbortError') status.textContent = status.dataset.error;
            }
        }, 250);
    });
})();
