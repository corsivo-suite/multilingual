(() => {
    const language = window.corsivoWorkLanguage;
    if (!language) return;
    const admin = new URL('./', location.href);
    for (const link of document.querySelectorAll('#adminmenu a[href]')) {
        if (!link.href.startsWith(admin.href) || !link.pathname.endsWith('.php') || link.hash) continue;
        const url = new URL(link.href);
        if (['action', '_wpnonce', 'cm_work', 'corsivo_language'].some(key => url.searchParams.has(key))) continue;
        url.searchParams.set('cm_work', language);
        link.href = url.href;
    }
})();
