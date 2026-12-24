// parents.php: show only the boxes a post needs, and note when a link was sent.
(() => {
    const csrf = document.currentScript.dataset.csrf;
    const form = document.querySelector('.post-form');
    if (form) {
        const update = () => {
            const kind = form.querySelector('[name=kind]:checked').value;
            const show = (selector, on) => form.querySelectorAll(selector).forEach(el => { el.hidden = !on; });
            show('[data-dated]', kind !== 'message');
            show('[data-timed]', kind === 'event' || kind === 'meeting');
            form.starts_on.required = kind !== 'message';
            form.notes.required = kind === 'message';
            // A hidden tick must not turn a message into a staff-only one.
            if (kind === 'message') form.staff_only.checked = false;
        };
        form.addEventListener('change', event => { if (event.target.name === 'kind') update(); });
        update();
    }
    document.querySelectorAll('[data-sent]').forEach(link => link.addEventListener('click', () => {
        const body = new FormData();
        body.append('_csrf', csrf);
        body.append('op', 'sent');
        body.append('link_id', link.dataset.sent);
        navigator.sendBeacon('/parents.php', body);
        const state = link.closest('li').querySelector('[data-state]');
        if (state) state.textContent = 'Sent just now';
    }));
})();
