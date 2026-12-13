(() => {
    const form = document.querySelector('.social-compose');
    if (!form) return;
    const find = selector => form.querySelector(selector);
    const content = find('#sc-content');
    const media = find('#sc-photos');
    const preview = find('.social-preview');
    const channels = [...form.querySelectorAll('[name="channels[]"]')];
    const time = find('[name=at]');
    const submit = find('[type=submit]');
    const gallery = find('#sc-gallery');
    const error = find('#sc-error');
    const info = find('#sc-media-info');
    const remove = find('#sc-remove');
    const help = find('#sc-help');
    const photoHelp = help.textContent;
    const mb = bytes => Number((bytes / 1048576).toFixed(1));
    const photoTypes = ['image/jpeg', 'image/png', 'image/webp'];
    const videoHelp = 'MP4 up to ' + mb(media.dataset.video) + ' MB';
    const formats = {
        post: {title:'Create a post', label:'Photos', help:photoHelp, types:photoTypes},
        reel: {title:'Create a Reel', label:'Reel video', types:['video/mp4'],
            help:videoHelp + ', at least 3 seconds. Use vertical video (9:16). Facebook receives a Page video.'},
        story: {title:'Create a Story', label:'Story photo or video', types:[...photoTypes, 'video/mp4'],
            help:'One photo (JPG, PNG or WebP up to ' + mb(media.dataset.bytes) + ' MB) or ' + videoHelp +
                ' and ' + media.dataset.seconds + ' seconds. Add text to the media before uploading.'},
    };
    let format, urls = [], videoError = '';

    function setFormat() {
        format = form.elements.format?.value || 'post';
        const spec = formats[format];
        form.dataset.format = format;
        find('#sc-heading').textContent = spec.title;
        find('#sc-caption').hidden = content.disabled = format === 'story';
        content.required = format === 'post';
        find('#sc-caption-label').textContent = format === 'reel' ? 'Caption (optional)' : 'Post';
        find('#sc-media-label').textContent = spec.label;
        help.textContent = spec.help;
        media.accept = spec.types.join(',');
        media.multiple = format === 'post';
        for (const input of channels) {
            input.disabled = format !== 'post' && input.dataset.meta !== '1';
            input.closest('label').hidden = input.disabled;
            input.setCustomValidity('');
        }
        find('#sc-network-help').hidden = !channels.some(input => input.disabled);
        refreshMedia();
    }

    function fileWarning(files) {
        if (format !== 'post' && files.length > 1) return 'Choose just one file.';
        if (files.length > Number(media.dataset.limit)) return 'Choose up to four photos.';
        for (const file of files) {
            if (!formats[format].types.includes(file.type)) {
                if (format === 'post') return 'Choose photos here or select Reel or Story for video.';
                return format === 'reel' ? 'Choose one MP4 video for your Reel.' : 'Choose a JPG, PNG, WebP or MP4.';
            }
            const video = file.type === 'video/mp4';
            const limit = video ? media.dataset.video : media.dataset.bytes;
            if (file.size > Number(limit)) return (video ? 'Video' : 'Each photo') + ' must be ' + mb(limit) + ' MB or smaller.';
        }
        if (files.reduce((sum, file) => sum + file.size, 0) > Number(media.dataset.total)) return 'Choose smaller files for this upload.';
        return videoError;
    }

    function update() {
        const available = channels.filter(input => !input.disabled);
        const selected = available.filter(input => input.checked);
        available[0].setCustomValidity(selected.length ? '' : 'Choose at least one page.');
        media.required = format !== 'post' || selected.some(input => input.dataset.platform === 'Instagram');
        error.textContent = fileWarning([...media.files]);
        media.setCustomValidity(error.textContent);
        remove.hidden = !media.files.length;
        form.dataset.hasMedia = String(media.files.length > 0 && !error.textContent);
        const scheduled = form.elements.when.value === 'schedule';
        time.hidden = time.disabled = !scheduled;
        time.required = scheduled;
        if (!submit.disabled) submit.textContent = scheduled ? 'Schedule ' + format : (format === 'post' ? 'Post now' : 'Share ' + format + ' now');
        find('#sc-length').textContent = content.value.length + ' / ' + content.maxLength;
        find('#sc-copy').hidden = format === 'story';
        find('#sc-copy').textContent = content.disabled ? '' : content.value || 'Your caption will appear here.';
        find('#sc-to').textContent = selected.map(input => input.dataset.platform).join(' · ') || 'Choose a page';
    }

    function refreshMedia() {
        urls.forEach(url => URL.revokeObjectURL(url));
        urls = [];
        gallery.replaceChildren();
        info.textContent = videoError = '';
        update();
        if (error.textContent) return;
        [...media.files].forEach((file, index) => {
            const url = URL.createObjectURL(file);
            urls.push(url);
            if (file.type === 'video/mp4') {
                const video = document.createElement('video');
                video.controls = video.playsInline = true;
                video.preload = 'metadata';
                video.setAttribute('aria-label', 'Selected video');
                video.onloadedmetadata = () => {
                    if (!urls.includes(url)) return;
                    const size = file.size < 1048576 ? Math.ceil(file.size / 1024) + ' KB' : mb(file.size) + ' MB';
                    info.textContent = Math.round(video.duration) + ' sec · ' + size + ' · ' + video.videoWidth + ' × ' + video.videoHeight;
                    if (!video.videoWidth) videoError = 'Choose an MP4 with a video track.';
                    else if (format === 'story' && video.duration > Number(media.dataset.seconds)) videoError = 'Trim the Story to 60 seconds or less.';
                    else if (format === 'reel' && video.duration < 3) videoError = 'Choose a Reel at least 3 seconds long.';
                    update();
                };
                video.onerror = () => {
                    if (urls.includes(url)) info.textContent = 'Preview unavailable in this browser. H.264 MP4 is recommended.';
                };
                video.src = url;
                gallery.append(video);
            } else {
                const image = new Image();
                image.alt = 'Selected photo ' + (index + 1);
                image.src = url;
                gallery.append(image);
            }
        });
    }
    form.addEventListener('input', event => {
        if (event.target.name === 'format') setFormat();
        else update();
    });
    media.addEventListener('change', refreshMedia);
    remove.addEventListener('click', () => { media.value = ''; refreshMedia(); media.focus(); });
    form.addEventListener('submit', event => {
        if (submit.disabled) { event.preventDefault(); return; }
        submit.textContent = media.files.length ? 'Uploading…' : time.disabled ? 'Posting…' : 'Scheduling…';
        submit.disabled = true;
    });
    window.addEventListener('pageshow', () => { submit.disabled = false; setFormat(); });
    setFormat();
    if (find('.sc-formats')) find('.sc-formats').hidden = false;
    // On phones the preview belongs beside the picker, before the share button.
    const narrow = window.matchMedia('(max-width:1040px)');
    function placePreview() {
        if (narrow.matches) find('.social-channels').before(preview);
        else form.append(preview);
    }
    narrow.addEventListener('change', placePreview);
    placePreview();
    preview.hidden = false;
})();
