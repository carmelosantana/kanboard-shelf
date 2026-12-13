(() => {
    // Focus the URL field only when the person opens "Add a link", never for a panel rendered open.
    let opening = null;
    document.addEventListener('click', event => {
        opening = event.target.closest?.('.shelf-new > summary')?.parentElement || null;
    }, true);
    document.addEventListener('toggle', event => {
        const panel = event.target;
        if (panel !== opening) return;
        opening = null;
        if (panel.open) panel.querySelector('[name=url]')?.focus();
    }, true);

    // A re-rendered form with errors puts the cursor on the first field to fix.
    const firstInvalid = () => document.querySelector('.shelf [aria-invalid=true]')?.focus();
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', firstInvalid);
    else firstInvalid();

    // One submit per form. The pressed button must stay enabled until the browser has collected its value.
    document.addEventListener('submit', event => {
        const form = event.target;
        if (!form.matches('.shelf form[method=post]')) return;
        if (form.dataset.busy) {
            event.preventDefault();
            return;
        }
        form.dataset.busy = '1';
        setTimeout(() => form.querySelectorAll('button').forEach(button => { button.disabled = true; }));
    });
    // Coming back through the history cache shows a usable form again.
    addEventListener('pageshow', event => {
        if (!event.persisted) return;
        document.querySelectorAll('.shelf form[data-busy]').forEach(form => {
            delete form.dataset.busy;
            form.querySelectorAll('button').forEach(button => { button.disabled = false; });
        });
    });

    // Keep native GET navigation when scripting is unavailable or the request fails.
    let timer, pending;
    document.addEventListener('input', event => {
        if (!event.target.matches('.shelf-search [name=q]')) return;
        const form = event.target.form;
        clearTimeout(timer);
        pending?.abort();
        timer = setTimeout(async () => {
            const url = new URL(form.getAttribute('action'), document.baseURI);
            url.search = new URLSearchParams(new FormData(form));
            const request = pending = new AbortController();
            try {
                const response = await fetch(url, {
                    headers: {'X-Requested-With':'XMLHttpRequest'},
                    signal: request.signal
                });
                if (!response.ok || response.redirected) return;
                const fragment = document.createElement('template');
                fragment.innerHTML = await response.text();
                const results = fragment.content.querySelector('.shelf-results');
                if (!results || request.signal.aborted || !form.isConnected) return;
                document.querySelector('.shelf-results').replaceChildren(...results.childNodes);
                history.replaceState(null, '', url);
            } catch (error) {
                if (!request.signal.aborted) form.querySelector('button').focus();
            }
        }, 180);
    });
})();
