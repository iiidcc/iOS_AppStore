// The server decides if a check is due. This job cannot download a ZIP or install an update.
(() => {
    const token = document.querySelector('meta[name="xgp-update-token"]')?.content;
    if (!token || document.getElementById('xu')) return;
    const run = async () => {
        if (document.hidden) return;
        try {
            const response = await fetch('updates.php', {
                method: 'POST', credentials: 'same-origin', mode:'same-origin', cache:'no-store', redirect:'error',
                body: new URLSearchParams({action:'auto', csrf_token:token})
            });
            if (!response.ok) return;
            const result = await response.json();
            if (result.ok && typeof result.badge === 'boolean') {
                document.querySelectorAll('[data-update-dot]').forEach(el => { el.hidden = !result.badge; });
            }
        } catch { /* A release host outage must not interrupt normal admin tasks. */ }
    };
    if (typeof requestIdleCallback === 'function') requestIdleCallback(run, {timeout:3000});
    else setTimeout(run, 1500);
})();
