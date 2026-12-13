(() => {
    document.addEventListener('toggle', event => {
        const panel = event.target;
        if (panel.open && panel.matches('.shelf-new')) panel.querySelector('[name=url]').focus();
    }, true);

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
