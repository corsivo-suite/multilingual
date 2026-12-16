(() => {
    const config = window.corsivoTecaLanguages;
    const root = document.getElementById('cteca-tour-editor');
    const menu = document.getElementById('cm-teca-language');
    if (!config) return;

    if (!root || !menu) {
        const artwork = window.ctecaImageEditor?.image;
        if (!artwork) return;

        const workingLanguage = new URL(config.listUrl).searchParams.get('cm_work');
        const withLanguage = (href, key, language) => {
            const url = new URL(href, window.location.href);
            url.searchParams.set(key, language);
            return url.href;
        };
        const localize = (value) => {
            if (Number(value?.id) !== config.id) return;
            if (value.createTourUrl) value.createTourUrl = withLanguage(value.createTourUrl, 'corsivo_language', config.language);
            if (workingLanguage && value.editUrl) value.editUrl = withLanguage(value.editUrl, 'cm_work', workingLanguage);
            if (value.listUrl) value.listUrl = config.listUrl;
        };
        localize(artwork);
        wp.apiFetch.use((options, next) => {
            if (!options.path?.startsWith('/corsivo-teca/v1/')) return next(options);
            return next(options).then((response) => {
                if (options.method === 'DELETE' && options.path === '/corsivo-teca/v1/editor/' + config.id && response?.listUrl) {
                    response.listUrl = config.listUrl;
                }
                localize(response);
                localize(response?.editor);
                return response;
            });
        });
        return;
    }

    wp.hooks.addFilter('corsivo.multilingual.editorDirty', 'corsivo-multilingual/teca', (dirty, id) =>
        dirty || (Number(id) === config.id && !!root.querySelector('.cteca-route__unsaved, .cteca-route__body[aria-busy="true"]'))
    );

    const mount = () => {
        const heading = root.querySelector('.cteca-route__heading');
        if (!heading) return false;
        const back = root.querySelector('.cteca-route__back');
        if (back) back.href = config.listUrl;
        heading.before(menu);
        menu.hidden = false;
        return true;
    };
    if (!mount()) {
        const observer = new MutationObserver(() => {
            if (mount()) observer.disconnect();
        });
        observer.observe(root, { childList: true });
    }
})();
