/* Local manual search. No network, account access or application actions. */
(() => {
    'use strict';
    const pages = [...document.querySelectorAll('.manual-page')];
    const search = document.getElementById('manual-search');
    const scope = document.getElementById('manual-scope');
    const count = document.getElementById('manual-count');
    function filter() {
        const query = search.value.trim().toLocaleLowerCase();
        let visible = 0;
        for (const page of pages) {
            const show = (!scope.value || page.dataset.scope === scope.value)
                && (!query || page.textContent.toLocaleLowerCase().includes(query));
            page.classList.toggle('hidden', !show);
            if (show) visible++;
        }
        for (const section of document.querySelectorAll('.category-group, .scope-section')) {
            section.classList.toggle('hidden', ![...section.querySelectorAll('.manual-page')].some(page => !page.classList.contains('hidden')));
        }
        count.textContent = `${visible} / ${pages.length} بندًا`;
    }
    search.addEventListener('input', filter);
    scope.addEventListener('change', filter);
    document.getElementById('manual-print').addEventListener('click', () => window.print());
    document.addEventListener('click', event => {
        const link = event.target.closest('a[href^="#"]');
        if (!link || (!search.value && !scope.value)) return;
        let id;
        try { id = decodeURIComponent(link.getAttribute('href').slice(1)); } catch (_) { return; }
        if (!id.startsWith('p-') && !id.startsWith('scope-')) return;
        if (!document.getElementById(id)) return;
        search.value = ''; scope.value = ''; filter();
    });
    window.addEventListener('beforeprint', () => {
        for (const detail of document.querySelectorAll('details')) detail.open = true;
    });
})();
