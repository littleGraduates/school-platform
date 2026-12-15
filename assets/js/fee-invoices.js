(() => {
    const planner = document.querySelector('[data-batch]');
    if (!planner) return;
    const find = s => planner.querySelector(s);
    const list = s => [...planner.querySelectorAll(s)];
    const options = find('[data-options]');
    const form = find('[data-invoices]');
    // Changing any parameter invalidates the visible quote until recalculated.
    function invalidate() {
        if (form) form.hidden = true;
        options.querySelector('button[type=submit]').textContent = 'Refresh dates and rates';
    }
    options?.addEventListener('input', invalidate);
    list('[data-horizon]').forEach(button => button.onclick = () => {
        const start = options.elements.from.value;
        if (!start) return options.reportValidity();
        const [y, m, d] = start.split('-').map(Number);
        const end = button.dataset.horizon === 'school' ? Date.UTC(y + Number(m > 5), 5, 0) : Date.UTC(y + 1, m - 1, d - 1);
        options.elements.through.value = new Date(end).toISOString().slice(0, 10);
        invalidate();
    });
    if (!form) return;
    const money = n => '₹' + (n / 100).toLocaleString('en-IN', { maximumFractionDigits: 2 });
    const action = form.elements.batch_action;
    const children = list('[data-child]');
    const picks = list('[data-pick]');
    const dialog = find('[data-confirm]');
    const sum = items => items.reduce((n, item) => n + Number(item.dataset.value), 0);
    const available = p => !p.disabled && !p.closest('[data-child]').hidden && !p.closest('[data-row]').hidden;
    const selected = () => picks.filter(p => p.checked && available(p));
    const verbs = {generate:'Generate drafts', cancel:'Cancel drafts', issue:'Issue invoices'};
    const impact = {
        generate:'These drafts are for review. Billing follows confirmed plans. Return to Saved drafts to issue due invoices.',
        cancel:'Only the selected drafts will be cancelled. Existing agreements and charges stay in place.',
        issue:'These charges will be posted to the school ledger. No payments will be collected and no messages sent.'
    };
    function update() {
        const query = find('[data-search-child]').value.trim().toLowerCase();
        const status = find('[data-status]').value;
        const cycle = find('[data-cycle]').value;
        children.forEach(child => {
            const rows = [...child.querySelectorAll('[data-row]')];
            rows.forEach(row => {
                const state = row.dataset.state;
                row.hidden = !!((status && state !== status) || (cycle && row.dataset.cycleName !== cycle));
                const input = row.querySelector('input');
                input.disabled = action.value === 'issue' ? state !== 'Ready to issue' : action.value === 'generate' && state === 'Already covered';
            });
            child.hidden = !child.dataset.name.toLowerCase().includes(query) || rows.every(r => r.hidden);
            const all = rows.map(r => r.querySelector('input'));
            all.filter(p => !available(p)).forEach(p => p.checked = false);
            const allowed = all.filter(available);
            const n = allowed.filter(p => p.checked).length;
            const check = child.querySelector('[data-whole]');
            check.checked = n > 0 && n === allowed.length;
            check.indeterminate = n > 0 && n < allowed.length;
            check.disabled = !allowed.length;
            const shown = all.filter(p => !p.closest('[data-row]').hidden);
            const states = [...new Set(shown.map(p => p.closest('[data-row]').dataset.state))];
            child.querySelector('[data-subtotal]').textContent = shown.length + (shown.length === 1 ? ' invoice · ' : ' invoices · ') + money(sum(shown)) + ' · ' + states.join(', ');
        });
        const visible = picks.filter(available);
        const chosen = selected();
        const count = new Set(chosen.map(p => p.closest('[data-child]'))).size;
        const summary = count + (count === 1 ? ' child · ' : ' children · ') + chosen.length + (chosen.length === 1 ? ' invoice' : ' invoices');
        find('[data-count]').textContent = summary + ' selected';
        find('[data-total]').textContent = money(sum(chosen));
        find('[data-footer]').textContent = summary + ' · ' + money(sum(chosen));
        find('[data-review]').disabled = !chosen.length;
        find('[data-visible]').textContent = visible.length + ' selectable · Filters clear hidden selections';
        find('[data-none]').hidden = children.some(c => !c.hidden);
        const months = list('[data-month]');
        const groups = months.map(b => visible.filter(p => p.dataset.on.startsWith(b.dataset.month)));
        const peak = Math.max(1, ...groups.map(sum));
        months.forEach((b,i) => {
            const group = groups[i], checked = group.filter(p => p.checked);
            b.disabled = !group.length;
            b.setAttribute('aria-pressed', !checked.length ? 'false' : checked.length === group.length ? 'true' : 'mixed');
            b.querySelector('b').textContent = money(sum(group));
            b.querySelector('i').style.setProperty('--bar', (100 * sum(group) / peak) + '%');
            b.querySelector('small').textContent = checked.length + ' / ' + group.length;
        });
    }
    function select(group, checked) {
        group.filter(available).forEach(p => p.checked = checked);
        update();
    }
    list('[data-month]').forEach(b => b.onclick = () => select(picks.filter(p => p.dataset.on.startsWith(b.dataset.month)), b.getAttribute('aria-pressed') !== 'true'));
    children.forEach(child => child.querySelector('[data-whole]').onchange = e => select([...child.querySelectorAll('[data-pick]')],e.target.checked));
    find('[data-all]').onclick = () => select(picks, true);
    find('[data-clear]').onclick = () => select(picks, false);
    find('[data-search-child]').oninput = update;
    action.onchange = () => select(picks,false);
    form.onchange = update;
    find('[data-close]').onclick = () => dialog.close();
    find('[data-review]').onclick = () => {
        const selection = {};
        const lines = find('[data-review-lines]');
        lines.replaceChildren();
        for (const p of selected()) {
            const child = p.closest('[data-child]');
            (selection[child.dataset.child] ??= []).push(p.value);
            const line = document.createElement('div');
            line.className = 'fb-review';
            line.textContent = child.dataset.name + ' · ' + [...p.closest('[data-row]').children].slice(1).map(el => el.textContent.trim().replace(/\s+/g,' ')).join(' · ');
            lines.append(line);
        }
        form.elements.selection.value = JSON.stringify(selection);
        form.elements.reviewed.checked = false;
        find('[data-question]').textContent = find('[data-footer]').textContent;
        find('[data-impact]').textContent = impact[action.value];
        find('[data-commit]').textContent = verbs[action.value];
        dialog.showModal();
    };
    form.onsubmit = e => {
        if (!dialog.open || !form.elements.reviewed.checked || !selected().length) e.preventDefault();
        else find('[data-commit]').disabled = true;
    };
    update();
})();
