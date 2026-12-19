(() => {
    'use strict';
    const byId = id => document.getElementById('id-' + id);
    const dialog = byId('dialog');
    const master = byId('all');
    const print = byId('print');
    const search = byId('search');
    const group = byId('class');
    const branch = byId('branch');
    const assign = byId('assign');
    const year = byId('year');
    const photos = byId('photos');
    const sync = byId('sync');
    const save = byId('save');
    const csrf = document.querySelector('.id-studio').dataset.csrf;
    const kinds = [...document.querySelectorAll('[data-kind-filter]')];
    const enhanceButtons = document.querySelectorAll('[data-enhance]');
    const restoreButtons = document.querySelectorAll('[data-restore]');
    const enhanceAll = byId('enhance-all');
    const uniform = byId('uniform');
    const dialogUniform = byId('dialog-uniform');
    const poloToggle = byId('polo-toggle');
    const fitButton = byId('fit');
    const fitting = byId('fitting');
    const fitCanvas = fitting.querySelector('canvas');
    const fitInputs = [...fitting.querySelectorAll('input')];
    let drawFit = null;
    const portraitTools = () => import('./id-portrait.js?v=7');
    const poloLabels = {
        added: 'Polo added', existing: 'Uniform detected', review: 'Check uniform fit',
        unavailable: 'Polo unavailable'
    };
    const student = item => item.el.dataset.kind === 'student';
    const checkPolo = item => ['review', 'unavailable'].includes(item.uniform);
    const restoreAll = byId('restore-all');
    const stopButtons = document.querySelectorAll('[data-stop]');
    const items = [...document.querySelectorAll('.id-item')].map(el => ({
        el, pick: el.querySelector('.id-pick'), stock: el.querySelector('.id-stock'),
        original: el.querySelector('.id-source img'), portrait: el.querySelector('.id-photo'),
        name: el.querySelector('.id-name').textContent,
        number: el.querySelector('.id-number').textContent + ' ' + el.dataset.admission,
        classes: JSON.parse(el.dataset.classes), url: null, review: '',
        saved: el.dataset.saved, pending: null
    }));
    let active = null, busy = false, kind = 'all';
    let stopRequested = false;
    const selected = () => items.filter(item => item.pick.checked);
    const available = item => item.original && !item.original.hidden;
    const plural = count => count === 1 ? 'card' : 'cards';
    const savedMessage = count => count + (count === 1 ? ' ID photo saved' : ' ID photos saved');

    function notice(message = '') {
        byId('notice').textContent = message;
        byId('dialog-notice').textContent = message;
    }

    // Fit actual glyphs, including long unbroken names and admission numbers.
    // Group measurements by size to avoid a layout pass for every student.
    function fitCards(cards) {
        const headings = cards.map(card => card.querySelector('.id-brand strong'));
        const details = cards.flatMap(card => [...card.querySelectorAll('.id-details, .id-emergency, .id-location')]);
        for (const el of [...headings, ...details]) el.style.fontSize = '';
        const widths = headings.map(el => el.clientWidth / el.scrollWidth);
        headings.forEach((el, i) => {
            if (widths[i] < 1) el.style.fontSize = Math.max(5, 8.3 * widths[i]) + 'cqw';
        });
        const tooWide = el => el.scrollWidth > el.clientWidth + 1;
        const exceedsBox = el => el.scrollHeight > el.clientHeight + 1 || tooWide(el);
        let overflow = details.filter(exceedsBox);
        for (const size of [0.94, 0.88, 0.82, 0.76, 0.7]) {
            if (!overflow.length) break;
            for (const el of overflow) el.style.fontSize = size + 'cqw';
            overflow = overflow.filter(exceedsBox);
        }
        const fixed = cards.flatMap(card => [...card.querySelectorAll('.id-office, .id-fields')]);
        // The single-line brand font has extra vertical space below its baseline.
        return [...overflow, ...headings.filter(tooWide), ...fixed.filter(exceedsBox)];
    }

    document.fonts.ready.then(() => {
        const observer = new ResizeObserver(entries => {
            fitCards(entries.filter(entry => entry.contentRect.width > 0).map(entry => entry.target));
        });
        items.forEach(item => observer.observe(item.stock));
    });

    function preview() {
        if (!active) return;
        const stock = active.stock.cloneNode(true);
        stock.querySelectorAll('img').forEach(img => img.loading = 'eager');
        byId('focus').replaceChildren(stock);
        const comparison = dialog.querySelector('.id-comparison');
        comparison.replaceChildren();
        fitButton.hidden = !student(active) || !available(active);
        poloToggle.hidden = !student(active) || !active.url || active.uniform === 'review';
        poloToggle.textContent = active.uniform === 'added' ? 'Remove polo from this card' : 'Add polo to this card';
        if (available(active)) {
            const image = active.original.cloneNode(true);
            image.loading = 'eager';
            if (active.url) {
                const edited = active.portrait.cloneNode(true);
                edited.loading = 'eager';
                for (const [photo, label] of [[image, active.el.dataset.label], [edited, poloLabels[active.uniform] || 'Enhanced']]) {
                    const figure = document.createElement('figure');
                    const caption = document.createElement('figcaption');
                    caption.textContent = label;
                    figure.append(photo, caption);
                    comparison.append(figure);
                }
            } else {
                comparison.append(image, active.el.dataset.label + (active.review ? ' · ' + active.review : ''));
            }
        } else {
            comparison.append(active.el.querySelector('.id-fix').cloneNode(true));
        }
    }

    function update() {
        const query = search.value.trim().toLocaleLowerCase();
        let visible = 0, checked = 0;
        for (const item of items) {
            const status = available(item) ? 'ready' : 'missing';
            const show = (kind === 'all' || item.el.dataset.kind === kind)
                && (!branch.value || item.el.dataset.branch === branch.value)
                && (!group.value || item.classes.includes(group.value))
                && (!year?.value || item.el.dataset.year === year.value)
                && (!photos.value || photos.value === status || (photos.value === 'enhanced' && item.url)
                    || (photos.value === 'saved' && item.saved && !item.pending)
                    || (photos.value === 'unsaved' && item.pending)
                    || (photos.value === 'review' && (item.review || checkPolo(item) || item.el.dataset.review === '1'))
                    || (photos.value === 'uniform' && item.uniform === 'added')
                    || (photos.value === 'fit' && checkPolo(item))
                    || (photos.value === 'contact' && item.el.dataset.contactMissing === '1')
                    || (photos.value === 'pending' && item.el.dataset.pending === '1')
                    || (available(item) && photos.value === item.el.dataset.source))
                && (item.name + ' ' + item.number).toLocaleLowerCase().includes(query);
            item.el.hidden = !show;
            if (show) { visible++; if (item.pick.checked) checked++; }
            item.el.classList.toggle('is-picked', item.pick.checked);
            item.pick.disabled = busy;
        }
        const batch = selected();
        master.checked = visible > 0 && visible === checked;
        master.indeterminate = checked > 0 && checked < visible;
        master.disabled = busy || !visible;
        byId('empty').hidden = visible > 0;
        byId('count').textContent = visible + ' shown · ' + batch.length + ' selected'
            + (batch.length > checked ? ' (' + (batch.length - checked) + ' hidden)' : '');
        byId('clear').hidden = !batch.length;
        byId('clear').disabled = byId('new').disabled = busy;
        if (sync) sync.querySelector('button').disabled = busy;
        if (assign) assign.querySelector('button').disabled = busy || !batch.length;
        print.disabled = busy || !batch.some(available);
        print.querySelector('span').textContent = batch.length ? 'Print selected (' + batch.length + ')' : 'Print selected';
        byId('batch-actions').hidden = !batch.length;
        enhanceAll.disabled = busy || !items.some(available);
        uniform.disabled = dialogUniform.disabled = poloToggle.disabled = fitButton.disabled = busy;
        byId('dialog-option').hidden = !batch.some(student);
        restoreAll.hidden = busy || !items.some(item => item.url || item.review);
        const pending = items.filter(item => item.pending).length;
        save.hidden = busy || !pending;
        save.textContent = 'Save preview photos (' + pending + ')';
        for (const btn of enhanceButtons) btn.disabled = busy || !batch.some(available);
        for (const btn of restoreButtons) {
            btn.hidden = !batch.some(item => item.url || item.review);
            btn.disabled = busy;
        }
        byId('dialog-count').textContent = 'Apply to ' + batch.length + ' selected ' + plural(batch.length);
        kinds.forEach(btn => btn.setAttribute('aria-pressed', String(btn.dataset.kindFilter === kind)));
    }

    function setPortrait(item, url, review = '', polo = null, pending = null) {
        if (item.pending && item.url !== url) URL.revokeObjectURL(item.url);
        item.pending = pending;
        item.url = url;
        item.review = review;
        item.uniform = polo;
        if (available(item) && item.portrait.getAttribute('src') !== (url || item.original.getAttribute('src'))) {
            item.portrait.src = url || item.original.getAttribute('src');
        }
        item.el.classList.toggle('is-enhanced', !!url);
        item.el.classList.toggle('needs-review', !!review || checkPolo(item));
        item.el.querySelector('.id-source-label').textContent = [item.el.dataset.label,
            pending ? 'Unsaved preview' : url && 'ID saved', poloLabels[polo], review].filter(Boolean).join(' · ');
        if (active === item) preview();
    }

    function showSaved(item, review = '') {
        const params = item.saved && new URL(item.saved, location.href).searchParams;
        const polo = params && params.get('polo');
        item.fit = null;
        if (params && params.has('fit')) {
            const [x, y, size, angle] = params.get('fit').split(',').map(Number);
            item.fit = {x, y, scale: 100 + size, angle};
        }
        setPortrait(item, item.saved || null, review, polo === '1' ? 'added' : polo || null);
    }

    async function storePortrait(item, blob = null, polo = null, settings = null) {
        const data = item.el.dataset;
        if (!data.fingerprint) throw new Error('Reload the updated source');
        const form = new FormData();
        form.set('_csrf', csrf);
        form.set('kind', data.kind);
        form.set('id', data.person);
        form.set('source', data.fingerprint);
        form.set('action', blob ? 'save' : 'restore');
        if (blob) {
            form.set('previous', item.saved || '');
            form.set('photo', blob, 'portrait.png');
            form.set('polo', polo === 'added' ? '1' : polo || '0');
            if (settings) form.set('fit', [settings.x, settings.y, settings.scale - 100, settings.angle].join(','));
        }
        const response = await fetch('/id_cards/portrait.php', { method: 'POST', body: form, redirect: 'error' });
        const result = await response.json();
        if (!response.ok || !result.ok || typeof result.url !== 'string' || !!result.url !== !!blob) {
            throw new Error('Could not update ID photo');
        }
        item.saved = result.url;
        item.fit = settings;
        setPortrait(item, item.saved || null, '', polo);
    }

    function missing(item) {
        if (!available(item)) return;
        // A file can disappear between the roster query and a lazy image request.
        const data = item.el.dataset;
        data.fingerprint = '';
        item.saved = '';
        if (data.fallback) {
            data.source = 'profile';
            data.label = data.profileLabel;
            data.review = '1';
            item.original.src = data.fallback;
            data.fallback = '';
            setPortrait(item, null, 'Check survey');
            update();
            return;
        }
        item.original.hidden = item.portrait.hidden = true;
        setPortrait(item, null);
        item.el.querySelector('.id-placeholder').hidden = false;
        item.el.querySelector('.id-source-label').hidden = true;
        item.el.querySelector('.id-fix').hidden = false;
        if (item === active) preview();
        update();
    }

    byId('manage').addEventListener('click', event => {
        if (busy || (items.some(item => item.pending) && !confirm('Leave this page and discard unsaved previews?'))) event.preventDefault();
    });
    assign?.addEventListener('submit', event => {
        const batch = selected();
        const hidden = batch.filter(item => item.el.hidden).length;
        const target = assign.elements.branch_id.selectedOptions[0].textContent;
        const message = 'Assign ' + batch.length + ' ' + plural(batch.length) + ' to ' + target + '?'
            + (hidden ? ' This includes ' + hidden + ' hidden by filters.' : '')
            + (items.some(item => item.pending) ? ' Unsaved previews will be lost.' : '')
            + ' Permanent IDs and saved photos will stay the same.';
        if (busy || !batch.length || !confirm(message)) {
            event.preventDefault();
            return;
        }
        assign.elements.people.value = JSON.stringify(batch.map(item => item.el.dataset.key));
        assign.querySelector('button').disabled = true;
    });
    sync?.addEventListener('submit', event => {
        const message = 'Update all ' + sync.dataset.count + ' pending profiles with original survey photos, including hidden cards? '
            + 'Previous files will be kept. This reloads the page and clears temporary AI edits and selections.';
        if (busy || !confirm(message)) event.preventDefault();
        else sync.querySelector('button').disabled = true;
    });
    for (const item of items) {
        if (item.original) {
            if (item.saved) showSaved(item);
            const failed = () => {
                if (!item.saved || item.pending) return;
                item.saved = '';
                showSaved(item, 'Reload ID photo');
                update();
            };
            item.portrait.addEventListener('error', failed);
            if (item.portrait.complete && !item.portrait.naturalWidth) failed();
            item.original.addEventListener('error', () => missing(item));
            if (item.original.complete && !item.original.naturalWidth) missing(item);
        }
        item.pick.addEventListener('change', () => { notice(); update(); });
        item.el.querySelector('.id-preview').addEventListener('click', () => {
            if (busy) return;
            item.pick.checked = true;
            active = item;
            notice();
            update();
            preview();
            dialog.showModal();
            fitCards([byId('focus').firstElementChild]);
        });
    }
    dialog.querySelector('.id-close').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        active = null;
        endFit();
        byId('focus').replaceChildren();
    });
    master.addEventListener('change', () => {
        items.filter(item => !item.el.hidden).forEach(item => item.pick.checked = master.checked);
        notice();
        update();
    });
    kinds.forEach(btn => btn.addEventListener('click', () => {
        kind = btn.dataset.kindFilter;
        if (year && kind === 'teacher') year.value = '';
        if (year) year.hidden = kind === 'teacher';
        update();
    }));
    [search, branch, group, year, photos].filter(Boolean).forEach(el => el.addEventListener('input', update));
    function resetFilters() {
        kind = 'all';
        search.value = branch.value = group.value = photos.value = '';
        if (year) { year.value = ''; year.hidden = false; }
        update();
    }
    byId('reset').addEventListener('click', resetFilters);
    byId('clear').addEventListener('click', () => {
        items.forEach(item => item.pick.checked = false);
        notice();
        update();
    });
    byId('new').addEventListener('click', () => {
        if (items.some(item => item.pending || item.pick.checked || item.review)
            && !confirm('Clear selections and unsaved previews? Saved ID photos will stay on the cards.')) return;
        for (const item of items) {
            item.pick.checked = false;
            if (item.pending || item.review) showSaved(item);
        }
        uniform.checked = dialogUniform.checked = true;
        notice('New session started.');
        resetFilters();
    });
    async function changeCopies(batch, restore) {
        if (busy) return;
        const count = batch.filter(item => item.saved).length;
        if (restore && count && !confirm('Remove saved ID photos from ' + count + ' ' + plural(count)
            + ' and use the originals? This includes any hidden cards in this batch.')) return;
        let failed = 0;
        busy = true;
        update();
        try {
            for (const [index, item] of batch.entries()) {
                notice((restore ? 'Restoring ' : 'Saving ') + (index + 1) + ' of ' + batch.length + '…');
                try {
                    if (restore && !item.saved) showSaved(item);
                    else if (restore) await storePortrait(item);
                    else if (item.pending) await storePortrait(item, item.pending, item.uniform);
                    else failed++;
                } catch { failed++; }
            }
            notice((restore ? (batch.length - failed) + ' restored' : savedMessage(batch.length - failed))
                + (failed ? ' · ' + failed + ' failed. Check your connection and reload the roster if photos changed.' : ''));
        } finally {
            busy = false;
            update();
        }
    }
    restoreButtons.forEach(btn => btn.addEventListener('click', () => changeCopies(selected(), true)));
    restoreAll.addEventListener('click', () => changeCopies(items.filter(item => item.url || item.review), true));
    save.addEventListener('click', () => changeCopies(items.filter(item => item.pending), false));
    stopButtons.forEach(btn => btn.addEventListener('click', () => {
        stopRequested = true;
        notice('Stopping after the current photo…');
    }));

    async function enhance(batch, mode = uniform.checked ? 'auto' : null, previewOnly = false) {
        if (busy) return;
        let done = 0, skipped = 0, review = 0, saved = 0;
        let added = 0, check = 0, existing = 0, fitted = 0;
        busy = true;
        stopRequested = false;
        stopButtons.forEach(btn => btn.hidden = false);
        update();
        notice('Loading the on-device AI model…');
        try {
            const { prepareDetector, enhancePortrait } = await portraitTools();
            const detect = await prepareDetector();
            for (const [index, item] of batch.entries()) {
                if (stopRequested) break;
                if (!available(item)) { skipped++; continue; }
                // A batch must never undo a fit a staff member saved by hand.
                if (item.fit && (mode === 'auto' || batch.length > 1 || previewOnly)) { fitted++; continue; }
                notice('Enhancing ' + (index + 1) + ' of ' + batch.length + '… Keep this tab open.');
                await new Promise(resolve => setTimeout(resolve, 32));
                if (stopRequested) break;
                try {
                    // Always work from the database original, even on a second pass.
                    item.original.loading = 'eager';
                    const result = await enhancePortrait(item.original, detect, student(item) ? mode : null);
                    if (result.review) {
                        showSaved(item, result.review);
                        review++;
                    } else {
                        let pending = true;
                        if (!previewOnly) {
                            try {
                                await storePortrait(item, result.blob, result.uniform);
                                pending = false;
                                saved++;
                            } catch { /* Leave a printable preview and offer a retry. */ }
                        }
                        if (pending) setPortrait(item, URL.createObjectURL(result.blob),
                            previewOnly ? '' : 'Save failed', result.uniform, result.blob);
                        if (item.uniform === 'added') added++;
                        if (item.uniform === 'existing') existing++;
                        if (checkPolo(item)) check++;
                        done++;
                    }
                } catch {
                    showSaved(item, 'Check photo');
                    review++;
                }
            }
            notice([stopRequested && 'Stopped', done + ' enhanced', saved && savedMessage(saved),
                batch.length === 1 && batch[0].review,
                done > saved && (done - saved) + (previewOnly ? ' previews ready to save' : ' not saved. Retry or reload if photos changed'),
                review && review + ' to review (previous photos kept)',
                added && added + ' with polo added', existing && existing + ' already in uniform',
                fitted && fitted + (fitted === 1 ? ' manual fit kept' : ' manual fits kept'),
                check && check + ' to check (polo skipped)', added && 'Check fit before printing',
                skipped && skipped + (skipped === 1 ? ' missing photo' : ' missing photos')].filter(Boolean).join(' · '));
            return {state: stopRequested ? 'stopped' : 'finished', saved, review, skipped, check, existing, fitted, unsaved: done - saved};
        } catch {
            notice('The AI model could not load. Check your connection and try again. Your photos are unchanged.');
            return {state: 'failed', saved, review, skipped, check, existing, fitted, unsaved: done - saved};
        } finally {
            stopButtons.forEach(btn => btn.hidden = true);
            busy = false;
            update();
        }
    }
    enhanceButtons.forEach(btn => btn.addEventListener('click', () => enhance(selected())));
    enhanceAll.addEventListener('click', () => enhance(items));
    uniform.addEventListener('change', () => { dialogUniform.checked = uniform.checked; });
    dialogUniform.addEventListener('change', () => { uniform.checked = dialogUniform.checked; });
    poloToggle.addEventListener('click', () => {
        if (active && student(active)) enhance([active], active.uniform === 'added' ? null : 'force');
    });

    function endFit() {
        drawFit = null;
        fitCanvas.getContext('2d').clearRect(0, 0, fitCanvas.width, fitCanvas.height);
        fitting.hidden = true;
        byId('preview-body').hidden = false;
        byId('dialog-title').textContent = 'Card preview';
    }

    function renderFit() {
        if (!drawFit) return;
        const adjustments = {};
        for (const field of fitInputs) {
            const value = field.valueAsNumber;
            const unit = field.name === 'scale' ? '%' : field.name === 'angle' ? '°' : ' px';
            field.nextElementSibling.value = value + unit;
            adjustments[field.name] = field.name === 'scale' ? value / 100 : value;
        }
        drawFit(fitCanvas.getContext('2d'), adjustments);
    }

    fitButton.addEventListener('click', async () => {
        if (busy || !active || !student(active) || !available(active)) return;
        const item = active;
        busy = true;
        update();
        notice('Finding the neckline…');
        try {
            const { prepareDetector, enhancePortrait } = await portraitTools();
            item.original.loading = 'eager';
            let draw;
            const result = await enhancePortrait(item.original, await prepareDetector(), 'force', fn => { draw = fn; });
            if (!dialog.open || active !== item) return;
            if (!draw || result.uniform !== 'added') {
                notice((result.review || poloLabels[result.uniform] || 'Check photo')
                    + '. Use a front-facing photo with both shoulders visible.');
                return;
            }
            drawFit = draw;
            fitting.reset();
            for (const field of fitInputs) {
                if (item.fit) field.value = item.fit[field.name];
            }
            renderFit();
            notice();
            byId('preview-body').hidden = true;
            byId('dialog-title').textContent = 'Adjust uniform fit';
            fitting.hidden = false;
            dialog.scrollTop = 0;
            fitInputs[0].focus({ preventScroll: true });
        } catch {
            notice('Could not prepare the fit preview. Reload the card and try again.');
        } finally {
            busy = false;
            update();
        }
    });
    fitting.addEventListener('input', renderFit);
    byId('fit-reset').addEventListener('click', () => { fitting.reset(); renderFit(); });
    byId('fit-cancel').addEventListener('click', () => { endFit(); notice(); fitButton.focus(); });
    fitting.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || !drawFit || !active) return;
        const item = active;
        const settings = Object.fromEntries(new FormData(fitting));
        busy = true;
        update();
        for (const control of fitting.elements) control.disabled = true;
        notice('Saving this ID photo…');
        try {
            const blob = await new Promise(resolve => fitCanvas.toBlob(resolve, 'image/png'));
            if (!blob) throw new Error('No image');
            await storePortrait(item, blob, 'added', settings);
            endFit();
            notice('ID photo saved. The original is unchanged.');
            dialog.scrollTop = 0;
        } catch {
            notice('Fit not saved. Retry or reload if the source photo changed.');
        } finally {
            for (const control of fitting.elements) control.disabled = false;
            busy = false;
            update();
        }
    });

    // Compose only the chosen cards, including any hidden by the current filter.
    // Separate nine-card sheets prevent grid pagination from splitting a card.
    const sheets = byId('sheets');
    function compose(batch) {
        sheets.replaceChildren();
        let page;
        batch.forEach((item, index) => {
            if (index % 9 === 0) {
                page = document.createElement('div');
                page.className = 'id-sheet';
                sheets.append(page);
            }
            const copy = item.stock.cloneNode(true);
            copy.querySelectorAll('img').forEach(img => img.loading = 'eager');
            page.append(copy);
        });
    }

    print.addEventListener('click', async () => {
        if (busy) return;
        busy = true;
        update();
        notice('Preparing cards for print…');
        try {
            const batch = selected();
            await Promise.all([document.fonts.load('800 20px "LG Baloo"'), document.fonts.load('900 18px "School Nunito"')]);
            const ready = [];
            for (const item of batch) {
                if (!available(item)) continue;
                item.portrait.loading = 'eager';
                try { await item.portrait.decode(); ready.push(item); }
                catch { missing(item); }
            }
            if (!ready.length) { notice('Add a photo before printing.'); return; }
            const excluded = batch.length - ready.length;
            const flagged = ready.filter(item => item.review).length;
            const warnings = [];
            const missingContacts = ready.filter(item => item.el.dataset.contactMissing === '1').length;
            if (missingContacts) warnings.push('Missing a parent or emergency number on ' + missingContacts + ' ' + plural(missingContacts) + '.');
            if (ready.some(checkPolo)) warnings.push('Some student photos could not be fitted and retain their own clothing.');
            if (ready.some(item => item.uniform === 'added')) warnings.push('Check that each added polo fits below the chin.');
            if (excluded) warnings.push('Skipping ' + excluded + ' ' + plural(excluded) + ' without a usable photo.');
            if (flagged) warnings.push('Check ' + flagged + ' ' + plural(flagged) + ' flagged for review.');
            if (warnings.length && !confirm([...warnings, 'Print ' + ready.length + ' ' + plural(ready.length) + '?'].join('\n'))) {
                notice('Printing cancelled. Check the selected photos and contact details.');
                return;
            }
            compose(ready);
            await Promise.all([...sheets.querySelectorAll('img')].map(image => image.decode()));
            const overflow = fitCards([...sheets.querySelectorAll('.id-stock')]);
            if (overflow.length) {
                const name = overflow[0].closest('.id-stock').querySelector('.id-name').textContent;
                sheets.replaceChildren();
                notice('The name or contact details do not fit on the card for ' + name + '. Review the record or deselect the card before printing.');
                return;
            }
            notice(ready.length + ' ' + plural(ready.length) + ' prepared for A4. Choose 100% or Actual size.');
            window.print();
        } catch {
            sheets.replaceChildren();
            notice('A photo or font could not load. Check your connection before printing.');
        } finally {
            busy = false;
            update();
        }
    });
    document.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'p' && !event.altKey && !event.shiftKey) {
            event.preventDefault();
            if (!print.disabled) print.click();
            else if (!busy) notice('Select cards with photos before printing.');
        }
    });
    window.addEventListener('afterprint', () => sheets.replaceChildren());
    update();
    // An explicit shortcut can start an all-card preview. Consume it once
    // so a refresh never restarts a stopped or restored session.
    async function runAuthorizedBatch(key) {
        const post = async (action, report = {}) => {
            const body = new URLSearchParams({_csrf: csrf, batch: key, action, report: JSON.stringify(report)});
            const response = await fetch('/id_cards/portrait.php', {method: 'POST', body, redirect: 'error'});
            if (!response.ok || !(await response.json()).ok) throw new Error('Batch unavailable');
        };
        busy = true;
        update();
        notice('Checking the administrator’s ID photo request…');
        try {
            await post('claim');
        } catch {
            notice('This batch is unavailable or the roster changed. No photos were changed.');
            return;
        } finally {
            busy = false;
            update();
        }
        uniform.checked = dialogUniform.checked = true;
        const report = await enhance(items, 'auto');
        try { await post('finish', report); }
        catch { notice(byId('notice').textContent + ' · Could not report batch totals to MCP.'); }
    }
    const job = location.hash.match(/^#id-batch-([a-f0-9]{64})$/);
    if (job) {
        history.replaceState(history.state, '', location.pathname + location.search);
        runAuthorizedBatch(job[1]);
    } else if (location.hash === '#enhance-all' || location.hash === '#uniform-all') {
        uniform.checked = dialogUniform.checked = location.hash === '#uniform-all';
        history.replaceState(history.state, '', location.pathname + location.search);
        // Opening a link must never change stored photos.
        enhance(items, uniform.checked ? 'auto' : null, true);
    }
})();
