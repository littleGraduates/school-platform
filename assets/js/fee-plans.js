(() => {
    function preview(form, panel, ready) {
        let request, timer;
        return () => {
            clearTimeout(timer);
            request?.abort();
            ready(false);
            panel.textContent = 'Calculating…';
            timer = setTimeout(async () => {
                const signal = (request = new AbortController()).signal;
                const data = new FormData(form);
                data.set('preview','1');
                if (form.matches('[data-editor]') && !data.get('name').trim()) data.set('name','Preview');
                try {
                    const response = await fetch(location.href,{method:'POST',body:data,signal,redirect:'error'});
                    if (!response.ok && response.status !== 422) throw Error();
                    const html = await response.text();
                    if (signal.aborted || !form.isConnected) return;
                    panel.innerHTML = html;
                    ready(response.ok);
                } catch (error) {
                    if (!signal.aborted) panel.textContent = 'Preview unavailable. Reload to retry.';
                }
            },160);
        };
    }
    function editor(form) {
        const items = form.querySelector('[data-items]');
        const submit = form.querySelector('[value="published"]');
        const confirm = form.elements.confirm;
        let valid = false;
        const review = preview(form,form.querySelector('[data-rate-preview]'), ok => {
            valid = ok;
            submit.disabled = !ok || !confirm.checked;
        });
        function update() {
            form.querySelector('[data-state]').textContent = 'Unsaved preview';
            form.querySelector('[data-preview-status]').textContent = 'Unsaved preview';
            confirm.checked = false;
            for (const row of items.children) {
                const field = key => row.querySelector('[data-' + key + ']');
                const show = (key,visible) => {
                    const label = field(key);
                    label.hidden = !visible;
                    label.querySelector('input,select').disabled = !visible;
                };
                const type = field('type').value, cycle = field('cycle').value;
                const tuition = type === 'tuition';
                const calculated = tuition && cycle === 'quarter';
                const derived = calculated && field('derived').querySelector('input').checked;
                const care = type === 'daycare' && ['monthly','use'].includes(cycle);

                show('binding',care);
                if (care) {
                    const select = field('binding').querySelector('select');
                    const allowed = cycle === 'use' ? ['halfDay','fullDay'] :
                        (form.elements.pack.value === 'school' ? ['early','mid','full'] : ['after','evening']);
                    for (const option of select.options) option.disabled = !!option.value && !allowed.includes(option.value);
                    if (select.selectedOptions[0]?.disabled) select.value = '';
                }
                const slot = care && field('binding').querySelector('select').value;
                show('derived',calculated);
                show('base',derived);
                show('optional',!tuition && !slot);
                show('prorate',!slot && ['monthly','quarter'].includes(cycle));
                const amount = field('amount');
                amount.readOnly = derived;
                if (derived) amount.value = Number(field('base').querySelector('input').value)*3;
            }
            review();
        }
        form.addEventListener('input',event => {
            if (event.target === confirm) submit.disabled = !valid || !confirm.checked;
            else update();
        });
        form.addEventListener('click',event => {
            if (event.target.matches('[data-remove]')) {
                event.target.closest('.fp-item').remove();
                update();
            }
            if (event.target.matches('[data-add]')) {
                const key = 'i' + crypto.getRandomValues(new Uint32Array(1))[0].toString(16);
                items.insertAdjacentHTML('beforeend',form.querySelector('template').innerHTML.replaceAll('NEWKEY',key));
                items.lastElementChild.querySelector('input[required]').focus();
                update();
            }
        });
        const state = form.querySelector('[data-state]');
        const label = state.textContent;
        update();
        state.textContent = label;
        form.querySelector('[data-preview-status]').textContent = label;
    }
    function assignment(form) {
        const choices = document.querySelector('[data-choices]');
        choices.addEventListener('change',event => {
            form.inert = true;
            document.querySelectorAll('button[form="fp-assignment"]').forEach(button=>button.disabled=true);
            if (event.target.name === 'programme') choices.elements.planId.disabled = true;
            choices.requestSubmit();
        });
        const submit = Object.fromEntries(Array.from(form.elements,field => [field.name==='op'?field.value:field.name,field]));
        let valid = false;
        function enable(ok) {
            valid = ok;
            if (submit.selection) submit.selection.disabled = !valid;
            if (submit.assign) submit.assign.disabled = !valid || !submit.reviewed.checked || (submit.legacy && !submit.legacy.checked);
        }
        const review = preview(form,document.querySelector('[data-bill-preview]'),enable);
        for (const checkbox of [submit.reviewed,submit.legacy]) checkbox?.addEventListener('change',()=>enable(valid));
        function update() {
            if (submit.reviewed) submit.reviewed.checked = false;
            if (submit.exception) {
                submit.exception.disabled = !submit.joining.checked;
                const hide = !submit.exception.checked || submit.exception.disabled;
                form.querySelector('[data-concession]').hidden = hide;
                submit.admission.disabled = submit.reason.disabled = hide;
            }
            review();
        }
        form.addEventListener('input',update);
        update();
    }
    document.addEventListener('fees:init',()=>{
        const edit = document.querySelector('[data-editor]');
        if (edit) editor(edit);
        const setup = document.querySelector('[data-assignment]');
        if (setup) assignment(setup);
    });
})();
