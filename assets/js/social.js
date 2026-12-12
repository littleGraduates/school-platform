(() => {
    const form = document.querySelector('.social-compose');
    if (!form) return;
    const content = form.querySelector('#sc-content');
    const photos = form.querySelector('#sc-photos');
    const channels = [...form.querySelectorAll('[name="channels[]"]')];
    const time = form.querySelector('[name=at]');
    const submit = form.querySelector('[type=submit]');
    const gallery = form.querySelector('#sc-gallery');
    const error = form.querySelector('#sc-error');
    const preview = form.querySelector('.social-preview');
    let urls = [];
    function update() {
        const selected = channels.filter(input => input.checked);
        const files = [...photos.files];
        const instagram = selected.some(input => input.dataset.platform === 'Instagram');
        channels[0].setCustomValidity(selected.length ? '' : 'Choose at least one page.');
        const warning = files.length > Number(photos.dataset.limit) ? 'Choose up to four photos.'
            : files.some(file => file.size > Number(photos.dataset.bytes)) ? 'Each photo must be 10 MB or smaller.'
            : files.some(file => !['image/jpeg', 'image/png', 'image/webp'].includes(file.type)) ? 'Choose JPG, PNG or WebP photos.'
            : '';
        photos.required = instagram;
        photos.setCustomValidity(warning);
        error.textContent = warning;
        const scheduled = form.elements.when.value === 'schedule';
        time.hidden = time.disabled = !scheduled;
        time.required = scheduled;
        submit.textContent = scheduled ? 'Schedule post' : 'Post now';
        form.querySelector('#sc-length').textContent = content.value.length + ' / ' + content.maxLength;
        form.querySelector('#sc-copy').textContent = content.value || 'Your caption will appear here.';
        form.querySelector('#sc-to').textContent = selected.map(input => input.dataset.platform).join(' · ') || 'Choose a page';
    }
    function showPhotos() {
        urls.forEach(url => URL.revokeObjectURL(url));
        urls = [];
        gallery.replaceChildren();
        if (error.textContent) return;
        [...photos.files].forEach((file, index) => {
            const image = new Image();
            image.alt = 'Selected photo ' + (index + 1);
            image.src = URL.createObjectURL(file);
            urls.push(image.src);
            gallery.append(image);
        });
    }
    form.addEventListener('input', update);
    photos.addEventListener('change', () => { update(); showPhotos(); });
    form.addEventListener('submit', event => {
        if (submit.disabled) { event.preventDefault(); return; }
        if (!time.disabled && time.value) submit.textContent = 'Scheduling…';
        else submit.textContent = 'Posting…';
        submit.disabled = true;
    });
    window.addEventListener('pageshow', () => {
        submit.disabled = false;
        update();
        showPhotos();
    });
    update();
    preview.hidden = false;
})();
