(() => {
    const $ = selector => document.querySelector('.fa ' + selector);
    const all = selector => document.querySelectorAll('.fa ' + selector);
    const money = n => '₹' + (n / 100).toLocaleString('en-IN', { maximumFractionDigits: 2 });
    const paise = field => Math.round(Number(field.value) * 100);
    function init() {
        const picker = $('[data-picker]');
        if (picker && matchMedia('(max-width: 1050px)').matches) picker.open = false;
        const search = $('[data-find]');
        const filter = $('[data-filter]');
        function findChildren() {
            const norm = value => value.toLowerCase().replace(/[\s-]/g, '');
            let found = false;
            all('.fa-child').forEach(row => {
                row.hidden = !norm(row.textContent + (row.dataset.search || '')).includes(norm(search.value))
                    || (filter.value !== '' && !row.dataset.filterValues.split(' ').includes(filter.value));
                found ||= !row.hidden;
            });
            $('[data-empty]').hidden = found;
        }
        search?.addEventListener('input', findChildren);
        filter?.addEventListener('change', findChildren);
        if (picker) {
            findChildren();
            const selected = $('.fa-child[aria-current]');
            if (selected && !selected.hidden) selected.parentElement.scrollTop = selected.offsetTop - 70;
        }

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
        const dialog = $('[data-adjust]');
        if (dialog) {
            const f = dialog.elements;
            const panel = dialog.closest('dialog');
            const submit = dialog.querySelector('.primary');
            const preview = $('[data-adjust-preview]');
            function quote() {
                const kind = f.namedItem('action').value;
                const option = f.charge.selectedOptions[0];
                const cost = Number(option?.dataset.cost || 0);
                const paid = Number(option?.dataset.paid || 0);
                const extra = kind === 'extra';
                const full = ['waive','pause'].includes(kind);
                const refund = kind === 'refund';
                const amount = full ? cost : paise(f.amount);
                const revised = extra ? amount : cost - amount;
                const carry = Math.max(0, Math.min(cost,paid)-revised);
                $('[data-target]').hidden = f.charge.disabled = extra;
                $('[data-extra]').hidden = f.label.disabled = !extra;
                f.label.required = extra;
                $('[data-amount]').hidden = f.amount.disabled = full;
                const fields = $('[data-refund-details]');
                fields.disabled = fields.hidden = !refund;
                submit.disabled = true;
                if (kind === 'pause' && !/^(care|school|ukg)-/.test(f.charge.value)) {
                    preview.textContent = 'Choose a school, care or readiness charge. Only the selected billing period is paused.';
                } else if ((refund || kind === 'credit') && paid < cost) {
                    preview.textContent = 'Choose a fully paid fee. For partial payments use Reduce a fee.';
                } else if (amount <= 0 || revised < 0 || !Number.isFinite(amount)) {
                    preview.textContent = extra ? 'Enter a charge to add today.' : 'Enter an amount up to ' + money(cost) + '.';
                } else {
                    preview.textContent = extra ? 'New charge due today · ' + money(amount) :
                        money(cost) + ' → ' + money(revised) + (refund ? ' · Refund ' + money(amount) :
                        (carry ? ' · ' + money(carry) + ' carried forward' : '')) +
                        (kind === 'pause' ? ' · Resumes next period' : '');
                    submit.disabled = false;
                }
            }
            $('[data-open-adjust]').onclick = () => { quote(); panel.showModal(); };
            $('[data-dismiss]').onclick = () => panel.close();
            dialog.addEventListener('input', e => {
                if (['action','charge','amount'].includes(e.target.name)) {
                    if (e.target.name === 'action') f.amount.value = '';
                    f.confirmed.checked = false;
                    quote();
                }
            });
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
            const allocation = collect.elements.allocation;
            function update(fill) {
                if (fill) allocation.value = 'oldest';
                const automatic = allocation.value === 'oldest';
                $('[data-allocation]').textContent = automatic ? 'Oldest first · automatic allocation' : 'Custom allocation · edit the split below';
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
                const advance = [...rows].filter(r => r.dataset.due === '0').reduce((n,r) => n + paise(r),0);
                $('[data-remaining]').textContent = remaining === 0 ? (advance ? money(advance) + ' will go toward future charges.' : 'All allocated') :
                    money(Math.abs(remaining)) + (remaining > 0 ? ' left to place' : ' over the amount received');
                collect.querySelector('.primary').disabled = remaining !== 0 || paise(total) <= 0;
            }
            collect.oninput = e => {
                if (e.target.hasAttribute('data-max')) allocation.value = 'custom';
                update(e.target === total && allocation.value === 'oldest');
            };
            $('[data-fill]').onclick = () => update(true);
            update(true);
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

    }
    init();
    // Keep the child picker, filters and scroll position while changing context.
    // Use normal navigation for modified clicks, sign-in redirects and errors.
    let navigation;
    document.addEventListener('click', async e => {
        const link = e.target.closest('.fa-desk a[data-desk]');
        if (!link || e.defaultPrevented || e.button || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        e.preventDefault();
        const url = link.href;
        navigation?.abort();
        const request = navigation = new AbortController();
        const panel = $('[data-detail]');
        panel.inert = true;
        try {
            const response = await fetch(url, {signal: request.signal, cache: 'no-store'});
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (request.signal.aborted) return;
            const desk = page.querySelector('.fa-desk');
            if (!response.ok || !desk || response.redirected) return location.assign(url);
            desk.querySelector('[data-find]').value = $('[data-find]').value;
            desk.querySelector('[data-filter]').value = $('[data-filter]').value;
            history.pushState({}, '', url);
            document.title = page.title;
            $('.fa-desk').replaceWith(desk);
            $('.fa-nav').replaceWith(page.querySelector('.fa-nav'));
            document.querySelectorAll('main .flash').forEach(el => el.remove());
            init();
            window.scrollTo(0,0);
        } catch (error) {
            if (!request.signal.aborted) location.assign(url);
        } finally {
            panel.inert = false;
        }
    });
    if ($('.fa-desk')) window.addEventListener('popstate', () => location.reload());
})();
