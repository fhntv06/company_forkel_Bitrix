(() => {
    if (window.ledcobWishlistLoaded) return;
    window.ledcobWishlistLoaded = true;
    const endpoint = '/bitrix/tools/ledcob.wishlist.php';
    let state;
    let busy = false;

    function render() {
        document.querySelectorAll('[data-lw-count]').forEach(counter => {
            counter.textContent = state.count;
            if (counter.hasAttribute('data-lw-hide-empty')) counter.hidden = state.count === 0;
        });
        document.querySelectorAll('[data-lw-id]').forEach(button => {
            const active = state.ids.includes(Number(button.dataset.lwId));
            if (!button.closest('[data-lw-list]')) {
                const glyph = button.querySelector('[data-lw-glyph]');
                if (glyph) glyph.textContent = active ? '♥' : '♡';
                button.setAttribute('aria-pressed', String(active));
                button.setAttribute('aria-label', active ? 'Убрать из избранного' : 'В избранное');
            }
            if (button.hasAttribute('data-lw-reveal')) button.hidden = false;
            button.disabled = busy;
        });
    }

    async function request(body) {
        const response = await fetch(endpoint, body ? { method: 'POST', body } : { cache: 'no-store' });
        if (!response.ok) throw new Error('Ошибка избранного');
        state = await response.json();
        render();
    }

    document.addEventListener('click', async event => {
        const button = event.target.closest('[data-lw-id]');
        if (!button || !state || busy) return;
        const id = Number(button.dataset.lwId);
        const list = button.closest('[data-lw-list]');
        busy = true;
        button.setAttribute('aria-busy', 'true');
        const spinner = document.createElement('span');
        spinner.setAttribute('aria-hidden', 'true');
        const styles = getComputedStyle(button);
        const position = button.style.position;
        if (styles.position === 'static') button.style.position = 'relative';
        const color = button.style.color;
        Object.assign(spinner.style, {
            position: 'absolute', inset: '0', margin: 'auto', width: '16px', height: '16px',
            boxSizing: 'border-box', border: '2px solid ' + styles.color,
            borderRightColor: 'transparent', borderRadius: '50%',
        });
        const children = Array.from(button.children, child => [child, child.style.visibility]);
        children.forEach(([child]) => { child.style.visibility = 'hidden'; });
        button.style.color = 'transparent';
        button.append(spinner);
        if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
            spinner.animate([{ transform: 'rotate(0deg)' }, { transform: 'rotate(360deg)' }],
                { duration: 700, iterations: Infinity });
        }
        render();
        try {
            await request(new URLSearchParams({
                sessid: state.sessid,
                id: String(id),
                action: state.ids.includes(id) ? 'remove' : 'add'
            }));
            if (list && !state.ids.includes(id)) {
                button.closest('[data-lw-item]')?.remove();
                const empty = list.querySelector('[data-lw-empty]');
                if (empty) empty.hidden = list.querySelector('[data-lw-item]') !== null;
            }
        } catch {
            window.alert('Не удалось обновить избранное.');
        } finally {
            spinner.remove();
            children.forEach(([child, visibility]) => { child.style.visibility = visibility; });
            button.style.position = position;
            button.style.color = color;
            button.removeAttribute('aria-busy');
            busy = false;
            render();
        }
    }, true);
    new MutationObserver(records => {
        if (state && records.some(record => [...record.addedNodes].some(node =>
            node.nodeType === 1 && (node.matches('[data-lw-id], [data-lw-count]') || node.querySelector('[data-lw-id], [data-lw-count]'))
        ))) render();
    }).observe(document.documentElement, { childList: true, subtree: true });

    request().catch(() => {
        document.querySelectorAll('[data-lw-count]').forEach(counter => counter.textContent = '—');
    });
})();
