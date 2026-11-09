(() => {
    const { createElement: el, useEffect, useState } = wp.element;
    const { Button, CheckboxControl, Notice, SelectControl, Spinner, TextControl } = wp.components;
    const { __ } = wp.i18n;
    const Panel = wp.editor.PluginDocumentSettingPanel || wp.editPost.PluginDocumentSettingPanel;
    const domain = 'corsivo-multilingual';

    const TranslationPanel = () => {
        const postId = wp.data.useSelect((select) => select('core/editor').getCurrentPostId(), []);
        const isDirty = wp.data.useSelect((select) => select('core/editor').isEditedPostDirty(), []);
        const [details, setDetails] = useState(null);
        const [error, setError] = useState('');
        const [busy, setBusy] = useState(false);
        const [useAI, setUseAI] = useState(false);
        const [existing, setExisting] = useState({});
        const [job, setJob] = useState(null);
        const [sourceId, setSourceId] = useState(0);
        const path = `/corsivo-multilingual/v1/posts/${postId}/translations`;

        useEffect(() => {
            if (!postId) return undefined;
            let active = true;
            wp.apiFetch({ path }).then((response) => {
                if (active) setDetails(response);
            }).catch((failure) => {
                if (active) setError(failure.message);
            });
            return () => { active = false; };
        }, [path, postId]);

        useEffect(() => {
            if (!details?.job_id) return undefined;
            let active = true;
            let timer;
            const refresh = async () => {
                try {
                    const response = await wp.apiFetch({ path: `/corsivo-multilingual/v1/jobs/${details.job_id}` });
                    if (!active) return;
                    setJob(response);
                    if (['queued', 'running'].includes(response.status)) {
                        timer = window.setTimeout(refresh, 3000);
                    }
                } catch (failure) {
                    if (active) setError(failure.message);
                }
            };
            refresh();
            return () => { active = false; window.clearTimeout(timer); };
        }, [details?.job_id]);

        const act = async (action, argumentsForAction = {}) => {
            setBusy(true);
            setError('');
            try {
                const editor = wp.data.select('core/editor');
                if (editor.isEditedPostDirty() || editor.getCurrentPost()?.status === 'auto-draft') {
                    await wp.data.dispatch('core/editor').savePost();
                    if (wp.data.select('core/editor').didPostSaveRequestFail()) {
                        throw new Error(__('Save the post before continuing.', domain));
                    }
                }
                const response = await wp.apiFetch({ path, method: 'POST', data: { action, ...argumentsForAction } });
                setDetails(response);
                if (response.warning) {
                    setError(response.warning);
                } else if (response.edit_url) {
                    window.location.assign(response.edit_url);
                }
            } catch (failure) {
                setError(failure.message || __('The translation could not be saved.', domain));
            } finally {
                setBusy(false);
            }
        };

        const children = [];
        if (error) children.push(el(Notice, { key: 'error', status: 'error', isDismissible: true, onRemove: () => setError('') }, error));
        if (!details) {
            children.push(el(Spinner, { key: 'loading' }));
            return el(Panel, { name: 'corsivo-translations', title: __('Translations', domain) }, children);
        }
        children.push(el(SelectControl, {
            key: 'language', label: __('Language', domain), value: details.language, disabled: busy,
            options: details.translations.map((translation) => ({ label: translation.name, value: translation.language })),
            onChange: (language) => act('language', { target_language: language }),
        }));
        if (details.state.source_changed) {
            children.push(el(Notice, { key: 'changed', status: 'warning', isDismissible: false }, __('The source changed since this translation was created or reviewed.', domain)));
        }
        if (details.state.source_exists) {
            children.push(el(Button, { key: 'review', variant: 'tertiary', disabled: busy, onClick: () => act('review') }, __('Mark as reviewed', domain)));
        }
        if (details.missing.parent || details.missing.terms?.length) {
            children.push(el(Notice, { key: 'missing', status: 'info', isDismissible: false }, __('Some source terms or the parent page have no translation and were not copied.', domain)));
        }
        if (job) {
            const labels = { queued: __('AI translation queued.', domain), running: __('AI translation in progress.', domain), completed: __('AI translation ready. Reload the editor to review it.', domain), failed: __('AI translation failed.', domain), conflict: __('The post changed during translation. Your edits were preserved.', domain) };
            const content = [labels[job.status] || job.status];
            if (job.error) content.push(` ${typeof job.error === 'string' ? job.error : job.error.message || ''}`);
            if (job.status === 'completed') {
                if (isDirty) content.push(` ${__('Save or discard your current edits before reloading.', domain)}`);
                content.push(el(Button, { key: 'reload', variant: 'link', disabled: isDirty, onClick: () => window.location.reload() }, __('Reload editor', domain)));
            }
            children.push(el(Notice, { key: 'job', status: ['failed', 'conflict'].includes(job.status) ? 'warning' : 'info', isDismissible: false }, content));
        }
        details.translations.forEach((translation) => {
            if (translation.language === details.language) return;
            const actions = [el('strong', { key: 'name' }, translation.name)];
            if (translation.editable) {
                actions.push(el('p', { key: 'actions' }, [
                    el(Button, { key: 'edit', variant: 'secondary', href: translation.edit_url, disabled: busy }, __('Edit', domain)),
                    el(Button, { key: 'unlink', variant: 'tertiary', disabled: busy, onClick: () => act('unlink', { target_id: translation.id }) }, __('Unlink', domain)),
                ]));
            } else if (!translation.exists && details.can_create) {
                actions.push(el('p', { key: 'create' }, el(Button, { variant: 'secondary', disabled: busy, onClick: () => act('create', { target_language: translation.language, use_ai: useAI }) }, __('Create translation', domain))));
                actions.push(el('details', { key: 'existing' }, [
                    el('summary', { key: 'summary' }, __('Link an existing post', domain)),
                    el(TextControl, { key: 'id', label: __('Existing post ID', domain), type: 'number', min: 1, value: existing[translation.language] || '', disabled: busy, onChange: (value) => setExisting({ ...existing, [translation.language]: value }) }),
                    el(Button, { key: 'link', variant: 'tertiary', disabled: busy || !Number(existing[translation.language]), onClick: () => act('link', { target_language: translation.language, target_id: Number(existing[translation.language]) }) }, __('Link existing post', domain)),
                ]));
            } else {
                actions.push(el('p', { key: 'unavailable' }, __('Translation unavailable for your account.', domain)));
            }
            children.push(el('div', { key: translation.language }, actions));
        });
        if (details.ai_available) {
            children.push(el(CheckboxControl, { key: 'ai', label: __('Translate the new draft with AI', domain), checked: useAI, disabled: busy, onChange: setUseAI }));
            const sources = details.translations.filter((translation) => translation.editable && translation.id !== details.id);
            if (sources.length && ['draft', 'pending'].includes(details.status)) {
                const selectedSource = sourceId || details.state.source_id || sources[0].id;
                children.push(el(SelectControl, { key: 'ai-source', label: __('AI source', domain), value: selectedSource, disabled: busy, options: sources.map((source) => ({ label: source.name, value: source.id })), onChange: (value) => setSourceId(Number(value)) }));
                children.push(el(Button, { key: 'ai-translate', variant: 'secondary', disabled: busy || ['queued', 'running'].includes(job?.status), onClick: () => act('translate', { source_id: selectedSource }) }, __('Replace this draft with an AI translation', domain)));
            }
        }
        if (busy) children.push(el(Spinner, { key: 'busy' }));
        return el(Panel, { name: 'corsivo-translations', title: __('Translations', domain) }, children);
    };

    wp.plugins.registerPlugin('corsivo-multilingual', { render: TranslationPanel });
})();
