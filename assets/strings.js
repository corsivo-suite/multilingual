(() => {
    const root = document.querySelector('.cm-strings');
    if (!root) return;

    const forms = [...root.querySelectorAll('[data-cm-strings-form]')];
    const dirtyForms = new Set();
    const values = (form) => JSON.stringify([...new FormData(form).entries()].map(([key, value]) => [key, typeof value === 'string' ? value : [value.name, value.size, value.lastModified]]));
    let submitting = false;

    forms.forEach((form) => {
        const initial = values(form);
        const update = () => {
            const dirty = values(form) !== initial;
            if (dirty) dirtyForms.add(form);
            else dirtyForms.delete(form);
            const status = form.querySelector('[data-cm-strings-state]');
            status.textContent = dirty ? status.dataset.dirty : '';
        };
        form.addEventListener('input', update);
        form.addEventListener('change', update);
        form.addEventListener('submit', () => { submitting = true; });
    });

    window.addEventListener('beforeunload', (event) => {
        if (dirtyForms.size && !submitting) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
})();
