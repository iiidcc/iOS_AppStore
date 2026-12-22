(() => {
    'use strict';
    const sidebar = document.getElementById('sidebar');
    if (!sidebar) return;
    const prefix = 'admin-nav:v1:' + location.pathname.slice(0, location.pathname.lastIndexOf('/') + 1);
    for (const group of sidebar.querySelectorAll('details[data-section]')) {
        const key = prefix + group.dataset.section;
        // A direct visit should reveal the current page. Keep a deliberate collapse on reload.
        const current = group.querySelector('[aria-current="page"]')?.getAttribute('href');
        try {
            const saved = localStorage.getItem(key);
            group.open = current ? saved !== 'closed:' + current : saved === 'open';
        } catch {}
        let last = group.open;
        group.addEventListener('toggle', () => {
            if (last === group.open) return;
            last = group.open;
            try { localStorage.setItem(key, last ? 'open' : 'closed:' + (current || '')); } catch {}
        });
    }
    const active = sidebar.querySelector('.nav-link.active');
    if (active?.getClientRects().length) active.scrollIntoView({block:'nearest'});
    const button = document.querySelector('.mobile-toggle');
    const shade = document.querySelector('.sidebar-overlay');
    const main = document.querySelector('.admin-main');
    const small = matchMedia('(max-width: 1024px)');
    if (!button || !shade || !main) return;
    function show(open) {
        const wasOpen = sidebar.classList.contains('open');
        sidebar.classList.toggle('open', open);
        sidebar.inert = small.matches && !open;
        main.inert = open;
        shade.hidden = !open;
        shade.classList.toggle('active', open);
        button.setAttribute('aria-expanded', String(open));
        if (open) {
            const focus = active?.getClientRects().length ? active : sidebar.querySelector('.nav-link');
            focus?.focus({preventScroll:true});
        } else if (wasOpen && small.matches) button.focus({preventScroll:true});
    }
    button.addEventListener('click', () => show(true));
    shade.addEventListener('click', () => show(false));
    sidebar.addEventListener('keydown', event => {
        if (event.key === 'Escape') show(false);
    });
    small.addEventListener('change', () => show(false));
    window.addEventListener('pageshow', () => show(false));
    show(false);
})();
