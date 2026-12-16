(() => {
    const { createElement: el, createRoot, Fragment, useEffect, useRef, useState } = wp.element;
    const { Button, CheckboxControl, Dropdown, Notice, SelectControl, Spinner, TextControl } = wp.components;
    const { __, sprintf } = wp.i18n;
    const domain = 'corsivo-multilingual';
    const config = window.corsivoTranslationEditor;
    const fieldProps = { __next40pxDefaultSize: true, __nextHasNoMarginBottom: true };
    const action = (label, onClick, disabled, props = {}) =>
        el(Button, { type: 'button', variant: 'secondary', onClick, disabled, ...props }, label);
    const notice = (text, status = 'info') => el(Notice, { status, isDismissible: false }, text);
    const languageBadge = ({ language, name }) => el('span', { className: 'cml-editor-badge' },
        el('strong', null, language.toUpperCase()), el('span', null, name)
    );

    function isDirty(postId) {
        if (config) {
            const editor = wp.data.select('core/editor');
            return editor.isEditedPostDirty() || editor.isSavingPost();
        }
        const changed = !!document.getElementById('post') && (
            wp.autosave?.server?.postChanged?.() || window.tinymce?.get('content')?.isDirty()
        );
        return wp.hooks.applyFilters('corsivo.multilingual.editorDirty', !!changed, postId);
    }

    function LinkSearch({ path, translation, busy, act }) {
        const [search, setSearch] = useState('');
        const [page, setPage] = useState(1);
        const [result, setResult] = useState(null);
        const [selected, setSelected] = useState(0);
        const [error, setError] = useState('');
        const query = search.trim();

        useEffect(() => {
            setResult(null);
            setSelected(0);
            setError('');
            if (!query) return;
            let active = true;
            const timer = window.setTimeout(async () => {
                const params = new URLSearchParams({ target_language: translation.language, search: query, page });
                try {
                    const response = await wp.apiFetch({ path: `${path}/search?${params}` });
                    if (active) setResult(response);
                } catch (failure) {
                    if (active) setError(failure.message);
                }
            }, 250);
            return () => { active = false; window.clearTimeout(timer); };
        }, [path, translation.language, query, page]);

        const label = sprintf(__('Search by title in %s', domain), translation.name);
        return el('details', { className: 'cml-editor-search' },
            el('summary', null, __('Link an existing post', domain)),
            el(TextControl, {
                ...fieldProps, type: 'search', label, value: search, maxLength: 150, disabled: busy,
                onChange: (value) => { setSearch(value); setPage(1); },
                onKeyDown: (event) => { if (event.key === 'Enter') event.preventDefault(); },
            }),
            error && notice(error, 'error'),
            query && !result && !error && el(Spinner),
            result && el('div', { 'aria-live': 'polite' },
                !result.items.length && el('p', null, __('No available posts on this page.', domain)),
                result.items.map((item) => el('label', { key: item.id, className: 'cml-editor-candidate' },
                    el('input', {
                        type: 'radio', name: `cml-link-${translation.language}`, value: item.id, disabled: busy,
                        checked: selected === item.id, onChange: () => setSelected(item.id),
                    }),
                    el('span', null, item.title || __('(no title)', domain),
                        el('small', null, [item.status_label, item.slug, `#${item.id}`].filter(Boolean).join(' · '))
                    )
                )),
                el('div', { className: 'cml-editor-actions' },
                    page > 1 && action(__('Previous', domain), () => setPage(page - 1), busy, { variant: 'link' }),
                    result.more && action(__('Next', domain), () => setPage(page + 1), busy, { variant: 'link' })
                ),
                !!result.items.length && action(
                    sprintf(__('Link %s', domain), translation.name),
                    () => act('link', { target_id: selected, target_language: translation.language }),
                    busy || !selected
                )
            )
        );
    }

    function TranslationJob({ jobId, dirty, postId, setActiveJob }) {
        const [job, setJob] = useState(null);
        useEffect(() => {
            let active = true;
            setActiveJob(true);
            let timer;
            const refresh = async () => {
                try {
                    const response = await wp.apiFetch({ path: `/corsivo-multilingual/v1/jobs/${jobId}` });
                    if (!active) return;
                    setJob(response);
                    if (['queued', 'running'].includes(response.status)) {
                        timer = window.setTimeout(refresh, 3000);
                    } else {
                        setActiveJob(false);
                    }
                } catch (failure) {
                    if (active) {
                        setActiveJob(false);
                        setJob({ status: 'failed', error: failure.message });
                    }
                }
            };
            refresh();
            return () => { active = false; window.clearTimeout(timer); };
        }, [jobId, setActiveJob]);
        if (!job) return el(Spinner);
        const labels = {
            queued: __('AI translation queued.', domain),
            running: __('AI translation in progress.', domain),
            completed: __('AI translation ready. Reload the editor to review it.', domain),
            failed: __('AI translation failed.', domain),
            conflict: __('The post changed during translation. Your edits were preserved.', domain),
        };
        return el(Notice, { status: ['failed', 'conflict'].includes(job.status) ? 'warning' : 'info', isDismissible: false },
            labels[job.status] || job.status,
            job.error && ` ${typeof job.error === 'string' ? job.error : job.error.message || ''}`,
            job.status === 'completed' && action(__('Reload editor', domain), () => {
                if (isDirty(postId)) window.alert(__('Save or discard your current edits before reloading.', domain));
                else window.location.reload();
            }, dirty, { variant: 'link' })
        );
    }

    function TranslationPanel({ postId, dirty = false, status }) {
        const path = `/corsivo-multilingual/v1/posts/${postId}/translations`;
        const [details, setDetails] = useState(null);
        const [error, setError] = useState('');
        const [busy, setBusy] = useState(false);
        const [activeJob, setActiveJob] = useState(false);
        const [useAI, setUseAI] = useState(false);
        const [sourceId, setSourceId] = useState(0);
        const [correction, setCorrection] = useState('');
        const [revision, setRevision] = useState(0);
        const pending = useRef(false);

        useEffect(() => {
            let active = true;
            const refresh = () => { if (!pending.current) setRevision((value) => value + 1); };
            window.addEventListener('corsivo:refresh-translations', refresh);
            wp.apiFetch({ path }).then((response) => {
                if (active && !pending.current) { setDetails(response); setError(''); }
            }).catch((failure) => {
                if (active) setError(failure.message);
            });
            return () => { active = false; window.removeEventListener('corsivo:refresh-translations', refresh); };
        }, [path, revision, status]);

        const act = async (operation, args = {}, confirmText = '') => {
            if (pending.current) return;
            if (isDirty(postId)) {
                setError(__('Save or discard your changes before continuing.', domain));
                return;
            }
            if (confirmText && !window.confirm(confirmText)) return;
            pending.current = true;
            setBusy(true);
            setError('');
            try {
                const response = await wp.apiFetch({ path, method: 'POST', data: { action: operation, ...args } });
                setDetails(response);
                setSourceId(0);
                setCorrection('');
                if (response.warning) setError(response.warning);
                else if (response.edit_url && isDirty(postId)) setError(__('Save or discard your current edits before reloading.', domain));
                else if (response.edit_url) window.location.assign(response.edit_url);
                else window.dispatchEvent(new CustomEvent('corsivo:refresh-translations'));
            } catch (failure) {
                setError(failure.message || __('The translation could not be saved.', domain));
            } finally {
                pending.current = false;
                setBusy(false);
            }
        };

        if (!details) return el('div', { className: 'cml-editor' }, error
            ? el(Fragment, null, notice(error, 'error'), action(__('Try again', domain), () => setRevision(revision + 1)))
            : el(Spinner)
        );

        const current = details.translations.find((item) => item.language === details.language);
        const others = details.translations.filter((item) => item.language !== details.language);
        const missing = others.filter((item) => !item.exists);
        const sources = others.filter((item) => item.edit_url);
        const source = sources.find((item) => item.id === details.state.source_id);
        const aiSource = sources.find((item) => item.id === sourceId) || source || sources[0];
        const target = missing.find((item) => item.language === correction);
        const draft = (status || details.status) === 'auto-draft';
        const disabled = busy || dirty;
        const open = (item) => el(Button, {
            variant: 'link', href: item.trash_url || item.edit_url, disabled: busy,
            target: dirty ? '_blank' : undefined, rel: dirty ? 'noopener' : undefined,
            onClick: (event) => {
                if (!dirty && isDirty(postId)) {
                    event.preventDefault();
                    window.open(item.trash_url || item.edit_url, '_blank', 'noopener');
                }
            },
        }, item.trash_url ? __('View trash', domain) : sprintf(__('Open %s', domain), item.name));

        function translationRow(item) {
            const title = item.exists && item.editable ? item.title || __('(no title)', domain) : '';
            return el('section', { className: 'cml-editor-row', key: item.language },
                el('div', { className: 'cml-editor-heading' },
                    languageBadge(item),
                    el('span', null, item.exists ? item.status_label : __('Missing', domain))
                ),
                title && el('span', { className: 'cml-editor-title' }, title),
                item.editable && el('div', { className: 'cml-editor-actions' }, open(item)),
                !item.exists && !draft && details.can_create && action(
                    sprintf(__('Create draft in %s', domain), item.name),
                    () => act('create', { target_language: item.language, use_ai: useAI }), disabled
                ),
                !item.exists && !draft && el(LinkSearch, { path, translation: item, busy: disabled, act }),
                item.exists && !item.editable && el('p', null, __('Translation unavailable for your account.', domain))
            );
        }

        return el('div', { className: 'cml-editor', 'aria-busy': busy },
            el('div', { className: 'cml-editor-current' },
                el('span', null, __('You are editing', domain)),
                el('div', { className: 'cml-editor-heading' }, languageBadge(current), current.status_label),
                source && el('span', null, sprintf(__('Translated from %s', domain), source.name))
            ),
            details.note && el('p', null, details.note),
            error && el(Notice, { status: 'error', onRemove: () => setError('') }, error),
            busy && el(Spinner),
            dirty && notice(__('Save or discard your changes before continuing. Other versions open in a new tab.', domain)),
            draft && !dirty && notice(__('Save the first draft to create or link translations.', domain)),
            details.state.source_changed && notice(__('The source changed since this translation was created or reviewed.', domain), 'warning'),
            details.state.source_exists && (details.state.source_changed || !details.state.reviewed)
                && action(__('Mark as reviewed', domain), () => act('review'), disabled, { variant: 'link' }),
            (details.missing.parent || !!details.missing.terms?.length)
                && notice(__('Some source terms or the parent page have no translation and were not copied.', domain)),
            details.job_id && el(TranslationJob, { key: details.job_id, jobId: details.job_id, dirty, postId, setActiveJob }),
            !draft && !!missing.length && details.can_create && el('div', { className: 'cml-editor-copy' },
                el('p', null, sprintf(__('New drafts copy the saved content in %s.', domain), current.name)),
                details.ai_available && el(CheckboxControl, {
                    __nextHasNoMarginBottom: true, label: __('Translate the new draft with AI', domain),
                    checked: useAI, disabled, onChange: setUseAI,
                })
            ),
            others.map(translationRow),
            details.ai_available && aiSource && ['draft', 'pending'].includes(status || details.status)
                && el('details', { className: 'cml-editor-row' },
                    el('summary', null, __('Translate with AI', domain)),
                    el(SelectControl, {
                        ...fieldProps, label: __('AI source', domain), value: aiSource.id, disabled,
                        options: sources.map((item) => ({ label: item.name, value: item.id })),
                        onChange: (value) => setSourceId(Number(value)),
                    }),
                    action(__('Replace this draft with an AI translation', domain),
                        () => act('translate', { source_id: aiSource.id }, sprintf(
                            __('Replace this draft with an AI translation from %s?', domain), aiSource.name
                        )), disabled || (activeJob && !!details.job_id)
                    )
                ),
            (missing.length + sources.length > 0) && el('details', { className: 'cml-editor-row cml-editor-advanced' },
                el('summary', null, __('Advanced tools', domain)),
                !!missing.length && el('div', { className: 'cml-editor-correction' },
                    el('strong', null, __('Correct the language of this post', domain)),
                    el('p', null, __('This changes the language and URL of this post without creating a translation.', domain)),
                    el(SelectControl, {
                        ...fieldProps, label: __('New language', domain), value: correction, disabled,
                        options: [{ label: __('Choose a language', domain), value: '' },
                            ...missing.map((item) => ({ label: item.name, value: item.language }))],
                        onChange: setCorrection,
                    }),
                    action(__('Change language', domain), () => act('language', { target_language: correction }, sprintf(
                        __('Change this post from %1$s to %2$s? Its URL will change.', domain), current.name, target?.name
                    )), disabled || !target)
                ),
                sources.map((item) => el('div', { key: item.language },
                    action(sprintf(__('Unlink %s', domain), item.name),
                        () => act('unlink', { target_id: item.id }, sprintf(
                            __('Unlink “%1$s” (%2$s)? Both posts will remain available separately.', domain),
                            item.title || __('(no title)', domain), item.name
                        )), disabled, { variant: 'link', isDestructive: true }
                    )
                ))
            )
        );
    }

    function CompactEditor({ postId, language, name }) {
        return el(Dropdown, {
            contentClassName: 'cml-editor-popover',
            popoverProps: { placement: 'bottom-end', offset: 8, focusOnMount: 'firstElement' },
            renderToggle: ({ isOpen, onToggle }) => el(Button, {
                type: 'button', className: 'cml-editor-trigger', onClick: onToggle, 'aria-expanded': isOpen,
                label: sprintf(__('Translations · %s', domain), name),
            }, languageBadge({ language, name }), el('span', { className: 'dashicons dashicons-arrow-down-alt2', 'aria-hidden': true })),
            renderContent: () => el(TranslationPanel, { postId }),
        });
    }

    function BlockEditor() {
        const { PluginSidebar, PluginDocumentSettingPanel, PluginPrePublishPanel } = wp.editor.PluginSidebar ? wp.editor : wp.editPost;
        const { __experimentalMainDashboardButton: BackButton, __experimentalFullscreenModeClose: BackLink } = wp.editPost;
        const { postId, dirty, status, fullscreen, wide, showLabels } = wp.data.useSelect((select) => {
            const editor = select('core/editor');
            const preferences = select('core/preferences');
            return {
                postId: editor.getCurrentPostId(),
                dirty: editor.isEditedPostDirty() || editor.isSavingPost(),
                status: editor.getCurrentPost()?.status,
                fullscreen: preferences.get('core/edit-post', 'fullscreenMode'),
                wide: select('core/viewport').isViewportMatch('medium'),
                showLabels: preferences.get('core', 'showIconLabels'),
            };
        }, []);
        const title = sprintf(__('Translations · %s', domain), config.name);
        const panel = el(TranslationPanel, { postId, dirty, status });
        const back = BackButton && BackLink && fullscreen && wide && el(BackButton, null, ({ length = 2 } = {}) => (
            length <= 2 && el('div', null, el(BackLink, {
                href: config.listUrl, initialPost: config, showTooltip: !showLabels,
            }))
        ));
        if (Number(postId) !== config.id) return back || null;

        return el(Fragment, null, back,
            el(PluginSidebar, {
                name: 'translations', title, icon: languageBadge(config), className: 'cml-editor-sidebar',
                header: el('h2', { className: 'interface-complementary-area-header__title' }, __('Translations', domain)),
            }, panel),
            el(PluginDocumentSettingPanel, { name: 'corsivo-translations', title }, panel),
            el(PluginPrePublishPanel, { title: __('Content language', domain), initialOpen: true },
                el('p', null, sprintf(__('You are publishing the %s version.', domain), config.name)),
                languageBadge(config)
            )
        );
    }

    if (config) wp.plugins.registerPlugin('corsivo-multilingual', { render: BlockEditor });
    wp.domReady(() => {
        document.querySelectorAll('[data-corsivo-translation-editor]').forEach((container) => {
            const { corsivoTranslationEditor, language, name, compact } = container.dataset;
            createRoot(container).render(el(compact === '1' ? CompactEditor : TranslationPanel, {
                postId: Number(corsivoTranslationEditor), language, name,
            }));
        });
    });
})();
