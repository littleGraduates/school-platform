(() => {
    const $ = selector => document.querySelector('.fa ' + selector);
    const all = selector => document.querySelectorAll('.fa ' + selector);
    const money = n => '₹' + (n / 100).toLocaleString('en-IN', { maximumFractionDigits: 2 });
    const paise = field => Math.round(Number(field.value) * 100);
    function openReceipt() {
        // Deferred scripts can run before Chrome assigns :target on navigation.
        const receipt = document.getElementById(location.hash.slice(1));
        if (receipt?.matches('details.fa-paid-row')) receipt.open = true;
    }
    window.addEventListener('hashchange', openReceipt);
    function init() {
        document.dispatchEvent(new Event('fees:init'));
        const calendar = $('#fee-calendar');
        calendar?.addEventListener('click', event => {
            const cell = event.target.closest('[data-fee-cell]');
            if (!cell) return;
            const detail = calendar.querySelector('.fc-detail');
            const collapse = cell.getAttribute('aria-pressed') === 'true';
            calendar.querySelector('[aria-pressed="true"]')?.setAttribute('aria-pressed', 'false');
            detail.hidden = collapse;
            if (collapse) return;
            cell.setAttribute('aria-pressed', 'true');
            const title = document.createElement('strong');
            title.textContent = cell.dataset.feeCell;
            detail.replaceChildren(title, cell.nextElementSibling.content.cloneNode(true));
        });
        openReceipt();
        all('[data-split]').forEach(form => {
            const fields = [...form.querySelectorAll('input[type=number]')];
            const update = () => {
                const left = Number(form.dataset.split) - fields.reduce((sum, field) => sum + paise(field), 0);
                form.querySelector('output').textContent = left === 0 ? 'Fully allocated'
                    : money(Math.abs(left)) + (left > 0 ? ' remaining' : ' over receipt total');
                form.querySelector('button').disabled = left !== 0 || fields.some(field => !field.validity.valid);
            };
            form.addEventListener('input', update);
            update();
        });
        const receiptSearch = $('[data-receipt-search]');
        if (receiptSearch) {
            const receipts = [...all('.fa-paid-row')].map(row => [row, row.textContent.toLowerCase()]);
            receiptSearch.addEventListener('input', () => {
                const term = receiptSearch.value.toLowerCase().trim();
                let found = false;
                for (const [row, text] of receipts) {
                    row.hidden = !text.includes(term);
                    found ||= !row.hidden;
                }
                $('[data-no-receipts]').hidden = found;
            });
        }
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
        if (search && filter) findChildren();
        if (picker) {
            const selected = $('.fa-child[aria-current]');
            if (selected && !selected.hidden) selected.parentElement.scrollTop = selected.offsetTop - 70;
        }

        const form = $('[data-arrangement]');
        if (form) {
            const f = form.elements;
            const submit = form.querySelector('.primary');
            const box = $('[data-preview]');
            let pending, timer;
            function refresh() {
                clearTimeout(timer);
                pending?.abort();
                submit.disabled = true;
                f.refund.checked = false;
                $('[data-refund]').hidden = true;
                $('[data-refund-fields]').hidden = true;
                box.textContent = 'Updating preview…';
                timer = setTimeout(async () => {
                    pending = new AbortController();
                    const data = new FormData(form);
                    data.set('preview', '1');
                    try {
                        const res = await fetch(location.href, { method:'POST', body:data, signal:pending.signal, redirect:'error' });
                        if (!res.ok && res.status !== 422) throw Error();
                        box.innerHTML = await res.text();
                        $('[data-refund]').hidden = !$('[data-credit]');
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
                if (kind === 'pause' && option?.dataset.recurring !== '1') {
                    preview.textContent = 'Choose a recurring charge. Only the selected billing period is paused.';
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
            const choose = $('[data-select-dates]');
            if (choose) {
                const review = $('[data-review-dates]');
                const selected = new Map();
                const grid = $('.fp-calendar .fa-calendar');
                function mark(cell) {
                    const day = cell.dataset.day;
                    if (selected.has(day)) selected.delete(day);
                    else selected.set(day,cell.dataset.mark);
                    cell.classList.toggle('fp-selected',selected.has(day));
                    cell.setAttribute('aria-pressed',String(selected.has(day)));
                    review.hidden = !selected.size;
                    review.textContent = 'Review ' + selected.size + (selected.size===1?' day':' days');
                }
                choose.onclick = () => {
                    const selecting = choose.getAttribute('aria-pressed') !== 'true';
                    choose.setAttribute('aria-pressed',String(selecting));
                    choose.textContent = selecting ? 'Cancel selection' : 'Select dates for review';
                    grid.classList.toggle('fp-selecting',selecting);
                    for (const cell of grid.querySelectorAll('[data-day]')) {
                        if (!selecting && selected.has(cell.dataset.day)) mark(cell);
                        if (selecting) {
                            cell.tabIndex = 0;
                            cell.setAttribute('role','button');
                            cell.setAttribute('aria-pressed','false');
                        } else {
                            for (const attr of ['role','tabindex','aria-pressed']) cell.removeAttribute(attr);
                        }
                    }
                };
                function select(event) {
                    const cell = event.target.closest('[data-day]');
                    if (!cell || !grid.classList.contains('fp-selecting')) return;
                    event.preventDefault();
                    mark(cell);
                }
                grid.addEventListener('click',select);
                grid.addEventListener('keydown',event => {
                    if (event.key === 'Enter' || event.key === ' ') select(event);
                });
                review.onclick = () => {
                    dialog.reset();
                    const dates = Array.from(selected.keys()).sort();
                    const summary = dates.map(day => day.slice(-2) + ' ' + selected.get(day)).join(', ');
                    dialog.querySelector('[data-reviewed-days]').textContent = dates[0].slice(0,7) + ' · ' + summary;
                    f.dates.value = dates.join(',');
                    quote();
                    panel.showModal();
                };
                panel.addEventListener('close',()=>{
                    f.dates.value = '';
                    dialog.querySelector('[data-reviewed-days]').textContent = '';
                });
            }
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
                reference.placeholder = method.value === 'cofee' ? 'Online payment reference (required)' : 'Transaction reference';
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
                const {today:flag,rates,lead,grace} = day.selectedOptions[0].dataset;
                const today = flag === '1';
                book.elements.kind.replaceChildren(...Object.entries(JSON.parse(rates)).map(([key,text])=>new Option(text,key)));
                book.querySelector('[data-book-info]').textContent = today
                    ? 'Walk-in records attendance and a charge today, with ' + grace + ' days of grace.'
                    : 'Charge due ' + lead + ' day(s) before care.';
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
