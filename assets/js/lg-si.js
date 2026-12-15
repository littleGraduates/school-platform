'use strict';
for (const form of document.querySelectorAll('.si [data-writer]')) {
    const status = form.querySelector('[role=status]');
    const buttons = [...form.querySelectorAll('[data-operation]')];
    for (const button of buttons) button.onclick = async () => {
        const data = new FormData(form);
        if (!data.get('safe') || !data.get('facts')?.trim()) {
            status.textContent = 'Add notes and confirm that you removed identifying details.';
            return;
        }
        data.set('operation',button.dataset.operation);
        for (const key of [...data.keys()]) {
            if (!['_csrf','student','language','tone','operation','category','audience','facts','draft','safe'].includes(key)) data.delete(key);
        }
        buttons.forEach(b => b.disabled = true);
        status.textContent = 'Preparing your draft…';
        const target = form.elements.draft;
        const before = target.value;
        try {
            const response = await fetch('/lg_si/generate.php?tool='+form.dataset.writer,{method:'POST',body:data});
            const result = await response.json();
            if (!response.ok || !result.text) throw Error(result.error || 'Please retry.');
            if (target.value !== before) throw Error('Your edits were kept. Try again when you finish editing.');
            target.value = result.text;
            target.dispatchEvent(new Event('input',{bubbles:true}));
            status.textContent = 'Ready for review. Check the facts and wording before approval.';
        } catch (error) {
            status.textContent = error instanceof SyntaxError ? 'Please check your access or sign in again.' : error.message;
        } finally { buttons.forEach(b => b.disabled = false); }
    };
}
document.querySelectorAll('[data-copy]').forEach(b => b.onclick = async () => {
    const text = b.closest('details').querySelector('.draft').textContent;
    try { await navigator.clipboard.writeText(text); b.textContent = 'Copied'; }
    catch { b.textContent = 'Select the text above to copy'; }
});
document.querySelectorAll('[data-writer]').forEach(form => {
    form.oninput = e => {
        if (e.target.name !== 'reviewed' && form.elements.reviewed) form.elements.reviewed.checked = false;
        if (['draft','facts','student'].includes(e.target.name)) form.elements.safe.checked = false;
    };
    const outline = form.querySelector('[data-outline]');
    if (outline) outline.onclick = () => {
        const field = form.elements.facts;
        if (!field.value) field.value = form.elements.category.value + '\n• Verified facts\n• Date or time, if known\n• Next step, if any';
        field.focus();
    };
});
