(() => {
    const $ = selector => document.querySelector('.fa ' + selector);
    const all = selector => document.querySelectorAll('.fa ' + selector);
    const money = n => '₹' + (n / 100).toLocaleString('en-IN', { maximumFractionDigits: 2 });
    const paise = field => Math.round(Number(field.value) * 100);
    const search = $('[data-find]');
    search?.addEventListener('input', () => {
        const norm = value => value.toLowerCase().replace(/[\s-]/g, '');
        let found = false;
        all('.fa-child').forEach(row => {
            row.hidden = !norm(row.textContent).includes(norm(search.value));
            found ||= !row.hidden;
        });
        $('[data-empty]').hidden = found;
    });

    const form = $('[data-arrangement]');
    if (form) {
        const setup = form.dataset.arrangement === 'setup';
        const f = form.elements;
        const submit = form.querySelector('.primary');
        const box = $('[data-preview]');
        let pending, timer;
        function refresh() {
            clearTimeout(timer);
            pending?.abort();
            submit.disabled = true;
            if (setup) {
                const rates = JSON.parse(f.planId.selectedOptions[0].dataset.rates);
                const school = f.pack.value === 'school';
                for (const option of f.care.options) {
                    option.disabled = option.value !== 'none' && school === ['after', 'evening'].includes(option.value);
                }
                if (f.care.selectedOptions[0].disabled) f.care.value = school ? 'none' : 'after';
                all('[data-rate]').forEach(opt => {
                    opt.dataset.label ||= opt.textContent;
                    const amount = rates[opt.dataset.rate];
                    opt.textContent = opt.dataset.label + (amount == null ? '' : ' · ' + money(amount * 100));
                });
                all('[data-price]').forEach(span => span.textContent = money(rates[span.dataset.price] * 100));
                all('[data-school]').forEach(el => el.hidden = !school);
                $('[data-exception]').hidden = !school || !f.joining.checked;
                const waive = school && f.joining.checked && f.exception.checked;
                all('[data-waive]').forEach(el => el.hidden = !waive);
                f.reason.required = waive;
                f.admission.disabled = !waive;
                f.reviewed.checked = false;
            } else {
                f.refund.checked = false;
                $('[data-refund]').hidden = true;
                $('[data-refund-fields]').hidden = true;
            }
            box.textContent = 'Updating preview…';
            timer = setTimeout(async () => {
                pending = new AbortController();
                const data = new FormData(form);
                data.set('preview', '1');
                try {
                    const res = await fetch(location.href, { method:'POST', body:data, signal:pending.signal, redirect:'error' });
                    if (!res.ok && res.status !== 422) throw Error();
                    box.innerHTML = await res.text();
                    if (!setup) $('[data-refund]').hidden = !$('[data-credit]');
                    submit.disabled = !res.ok;
                } catch (err) {
                    if (err.name !== 'AbortError') box.textContent = 'Preview unavailable. Reload and try again.';
                }
            }, 180);
        }
        form.addEventListener('input', e => {
            if (e.target.name === 'refund') $('[data-refund-fields]').hidden = !f.refund.checked;
            if (!['reviewed','legacy','reason','refund','method','reference','date'].includes(e.target.name)) refresh();
        });
        all('[data-copy]').forEach(btn => btn.onclick = () => {
            Object.entries(JSON.parse(btn.dataset.copy)).forEach(([key,val]) => {
                if (key === 'allowDays') f[key].checked = val;
                else f[key].value = val;
            });
            refresh();
        });
        if (setup) refresh();
        else submit.disabled = true;
    }
    const method = $('[name=method]');
    if (method) {
        const reference = $('[name=reference]');
        method.onchange = () => {
            reference.required = method.value === 'cofee' && (!form || form.elements.refund?.checked);
            reference.placeholder = method.value === 'cofee' ? 'CoFee reference (required)' : 'Transaction reference';
        };
        method.onchange();
        form?.addEventListener('input', method.onchange);
    }
    const collect = $('[data-collect]');
    if (collect) {
        const total = collect.elements.total;
        const rows = all('[data-max]');
        function update(fill) {
            let remaining = paise(total), due = 0, soon = 0;
            rows.forEach(row => {
                const max = Number(row.dataset.max);
                if (fill) row.value = remaining > 0 ? (Math.min(remaining, max) / 100).toFixed(2) : '';
                const amount = paise(row);
                remaining -= amount;
                row.parentElement.querySelector('[data-left]').textContent = money(max - amount) + ' left';
                if (row.dataset.due === '1') due += max - amount;
                else if (row.dataset.on <= collect.dataset.end) soon += max - amount;
            });
            $('[data-applied]').textContent = money(paise(total) - remaining);
            $('[data-balance]').textContent = money(due);
            $('[data-soon]').textContent = money(soon);
            $('[data-remaining]').textContent = remaining === 0 ? '✓ Split matches payment' :
                money(Math.abs(remaining)) + (remaining > 0 ? ' left to place' : ' over the amount received');
            collect.querySelector('.primary').disabled = remaining !== 0 || paise(total) <= 0;
        }
        collect.oninput = () => update(false);
        $('[data-fill]').onclick = () => update(true);
        update(false);
    }
    const book = $('[data-book]');
    if (book) {
        const day = book.elements.day;
        day.onchange = () => {
            const today = day.selectedOptions[0].dataset.today === '1';
            book.querySelector('[value=book]').hidden = today;
            book.querySelector('[value=arrive]').hidden = !today;
        };
        day.onchange();
        all('button[data-day]').forEach(btn => btn.onclick = () => {
            day.value = btn.dataset.day;
            day.onchange();
            day.focus();
        });
    }
    $('[data-print]')?.addEventListener('click', () => window.print());
    all('button[data-share], .fa button[data-copy-message]').forEach(btn => btn.onclick = async () => {
        const { share, email, phone } = btn.dataset;
        const message = share ? new URL(share, location.origin).href : $('[data-message]').textContent;
        const body = encodeURIComponent(message);
        if (phone) window.open('https://wa.me/' + phone + '?text=' + body, '_blank', 'noopener,noreferrer');
        else if (email) location.href = 'mailto:' + encodeURIComponent(email) + '?subject=Fee%20receipt&body=' + body;
        else {
            try { await navigator.clipboard.writeText(message); btn.textContent = 'Copied ✓'; }
            catch { window.prompt('Copy this text', message); }
        }
    });
})();
