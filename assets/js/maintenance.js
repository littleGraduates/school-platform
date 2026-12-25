(() => {
    'use strict';
    const one = (sel, root = document) => root.querySelector(sel);
    const create = one('#md-new'), detail = one('#md-detail');
    const report = one('form', create), search = one('.md-search');
    const record = one('#md-record'), status = one('#md-record-status');
    let recorder, stream, timer, preparing = false, recording, picture, generation = 0;
    const fileInputs = {voice: report.elements.voice, photo: report.elements.photo};

    function preview(kind, file) {
        const box = one(kind === 'voice' ? '#md-audio' : '#md-picture');
        const media = one('audio,img', box);
        if (media.src) URL.revokeObjectURL(media.src);
        media.removeAttribute('src');
        if (file) media.src = URL.createObjectURL(file);
        if (kind === 'voice') media.load();
        box.hidden = !file;
        if (kind === 'voice') recording = file;
        else picture = file;
        record.hidden = !!recording;
    }
    function mediaBusy() {
        one('[type=submit]',report).disabled = preparing || !!recorder || processingPhoto;
        fileInputs.photo.disabled = processingPhoto;
        fileInputs.voice.disabled = preparing || !!recorder;
    }
    let processingPhoto = false, photoTicket = 0;
    for (const [kind, input] of Object.entries(fileInputs)) {
        one('[data-remove="'+kind+'"]').onclick = () => {
            input.value = '';
            preview(kind, null);
            if (kind === 'voice') status.textContent = '';
        };
        input.onchange = async () => {
            let file = input.files[0];
            if (!file) return;
            input.value = '';
            const ticket = kind === 'photo' ? ++photoTicket : null;
            if (kind === 'photo' && ['image/jpeg','image/png','image/webp'].includes(file.type) && file.size <= 25000000) {
                processingPhoto = true;
                mediaBusy();
                try {
                    const bitmap = await createImageBitmap(file);
                    const ratio = Math.min(1,1800/Math.max(bitmap.width,bitmap.height));
                    const canvas = document.createElement('canvas');
                    canvas.width = Math.max(1,Math.round(bitmap.width*ratio));
                    canvas.height = Math.max(1,Math.round(bitmap.height*ratio));
                    const ctx = canvas.getContext('2d');
                    ctx.fillStyle = '#fff';
                    ctx.fillRect(0,0,canvas.width,canvas.height);
                    ctx.drawImage(bitmap,0,0,canvas.width,canvas.height);
                    bitmap.close();
                    const small = await new Promise(resolve => canvas.toBlob(resolve,'image/jpeg',.86));
                    if (small && small.size < file.size) file = new File([small],'issue.jpg',{type:small.type});
                } catch { /* Original will still be validated on upload. */ }
                if (ticket !== photoTicket) return;
                processingPhoto = false;
                mediaBusy();
            }
            if (file.size > 4194304) { status.textContent = 'Choose a smaller file, up to 4 MB.'; return; }
            status.textContent = '';
            preview(kind,file);
        };
    }
    function release() {
        clearInterval(timer);
        stream?.getTracks().forEach(t => t.stop());
        stream = null;
    }
    function stop() {
        if (recorder?.state === 'recording') recorder.stop();
        release();
    }
    async function recordVoice() {
        if (recorder) { stop(); return; }
        if (preparing || recording) return;
        if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
            status.textContent = 'Recording requires a supported browser and HTTPS. Upload an audio file or type a note here.';
            return;
        }
        const ticket = ++generation;
        preparing = true;
        mediaBusy();
        status.textContent = 'Allow microphone access to start recording.';
        try {
            const mic = await navigator.mediaDevices.getUserMedia({audio:true});
            if (ticket !== generation || !create.open) { mic.getTracks().forEach(t => t.stop()); return; }
            stream = mic;
            const format = ['audio/webm;codecs=opus','audio/mp4','audio/ogg;codecs=opus'].find(type => MediaRecorder.isTypeSupported(type));
            const parts = [];
            const current = new MediaRecorder(mic,format ? {mimeType:format,audioBitsPerSecond:64000} : {});
            current.ondataavailable = ev => { if (ev.data.size) parts.push(ev.data); };
            current.onerror = () => { parts.length = 0; stop(); };
            current.onstop = () => {
                release();
                recorder = null;
                record.classList.remove('md-live');
                one('span',record).textContent = 'Record voice';
                mediaBusy();
                if (ticket !== generation) return;
                const mime = (current.mimeType || parts[0]?.type || '').split(';')[0];
                const ext = mime.includes('mp4') ? 'm4a' : mime.includes('ogg') ? 'ogg' : 'webm';
                const file = new File(parts,'voice.'+ext,{type:mime});
                if (!file.size || file.size > 4194304) {
                    status.textContent = 'Could not save the recording. Try a shorter note or upload audio.';
                    return;
                }
                preview('voice',file);
                status.textContent = 'Voice note ready. Listen before sending.';
            };
            current.start();
            recorder = current;
            status.textContent = 'Recording · up to 90 seconds';
            record.classList.add('md-live');
            const start = Date.now();
            const tick = () => {
                const seconds = Math.floor((Date.now()-start)/1000);
                one('span',record).textContent = 'Stop '+Math.floor(seconds/60)+':'+String(seconds%60).padStart(2,'0');
                if (seconds >= 90) stop();
            };
            tick();
            timer = setInterval(tick,250);
        } catch {
            release();
            if (ticket===generation) status.textContent = 'Microphone unavailable. Allow access in browser settings, upload audio or type a note.';
        } finally {
            if (ticket===generation) { preparing = false; mediaBusy(); }
        }
    }
    record.onclick = recordVoice;
    create.addEventListener('close', () => {
        if (create.open) return;
        generation++;
        photoTicket++;
        processingPhoto = false;
        preparing = false;
        stop();
        mediaBusy();
        report.reset();
        for (const kind of ['photo','voice']) preview(kind,null);
        status.textContent = '';
        one('[role=alert]',report).hidden = true;
        one('[data-safety]').hidden = true;
    });
    window.addEventListener('pagehide',stop);
    document.addEventListener('visibilitychange',()=>{ if (document.hidden) stop(); });
    report.onchange = () => { one('[data-safety]').hidden = report.elements.priority.value !== 'urgent'; };
    document.querySelectorAll('[data-place]').forEach(b=>b.onclick=()=>{
        report.elements.area.value = b.textContent==='Other' ? '' : b.textContent;
        if (!report.elements.area.value) report.elements.area.focus();
    });

    function setupPanel() {
        const edit = one('.md-edit form',detail);
        if (edit) edit.elements.priority.onchange = () => {
            const due = edit.elements.due_on;
            if (edit.elements.priority.value === 'urgent' && due.value > due.dataset.today) {
                due.value = due.dataset.today;
            }
        };
        const form = one('.md-progress', detail);
        if (!form) return;
        const choose = () => {
            one('button',form).textContent = form.elements.action.selectedOptions[0].textContent;
            const note = form.elements.note;
            note.required = !['start','close'].includes(form.elements.action.value);
            note.placeholder = ({resolve:'What was fixed and how was it checked?', wait:'What is blocking the work? When will you follow up?',
                reopen:'What still needs attention?', return:'What needs to be redone?'})[form.elements.action.value]
                || (note.required ? 'Add an update for the team' : 'Optional update for the team');
        };
        form.elements.action.onchange = choose;
        choose();
    }
    function closeSheet(sheet) {
        sheet.close();
        if (sheet===detail) detail.replaceChildren();
        const url = new URL(location.href);
        for (const k of ['new','id','saved']) url.searchParams.delete(k);
        history.replaceState(null,'',url);
    }
    for (const sheet of [create,detail]) {
        sheet.addEventListener('cancel', event => {
            event.preventDefault();
            if (!sheet.matches('[aria-busy=true]')) closeSheet(sheet);
        });
        if (sheet.open) {
            sheet.close();
            sheet.showModal();
            if (sheet===detail) setupPanel();
        }
    }
    let pendingPanel;
    document.addEventListener('click', async ev => {
        const a = ev.target.closest('a');
        if (!a || ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey) return;
        if (a.hasAttribute('data-dismiss')) {
            ev.preventDefault();
            const sheet = a.closest('dialog');
            if (!sheet.matches('[aria-busy=true]')) closeSheet(sheet);
        }
        if (a.dataset.new) {
            ev.preventDefault();
            pendingPanel?.abort();
            create.showModal();
            if (a.dataset.new==='voice') recordVoice();
        }
        if (a.hasAttribute('data-issue')) {
            ev.preventDefault();
            pendingPanel?.abort();
            pendingPanel = new AbortController();
            try {
                const res = await fetch(a.href+'&panel=1',{signal:pendingPanel.signal});
                if (!res.ok || res.redirected) throw Error();
                detail.innerHTML = await res.text();
                setupPanel();
                detail.showModal();
                detail.scrollTop = 0;
                history.replaceState(null,'',a.href);
            } catch (err) { if (err.name!=='AbortError') location.assign(a.href); }
        }
    });
    document.addEventListener('submit',async ev=>{
        const form = ev.target;
        if (!form.matches('.md-form')) return;
        ev.preventDefault();
        const sheet = form.closest('dialog'), error = one('[role=alert]',form);
        if (sheet.matches('[aria-busy=true]')) return;
        const data = new FormData(form);
        if (form===report) {
            if (preparing || recorder || processingPhoto) return;
            for (const k of ['photo','voice']) data.delete(k);
            if (recording) data.set('voice',recording);
            if (picture) data.set('photo',picture);
            if (!recording && !picture && !report.elements.description.value.trim()) {
                error.textContent = 'Add a voice note, photo or short description.';
                error.hidden = false;
                return;
            }
        }
        const btn = one('button[type=submit]',form), old = btn.textContent;
        sheet.setAttribute('aria-busy','true');
        btn.textContent = 'Saving…';
        btn.disabled = true;
        error.hidden = true;
        try {
            const res = await fetch(form.getAttribute('action'),{method:'POST',body:data,headers:{Accept:'application/json'}});
            if (res.redirected || res.status===400) throw Error('Session expired. Sign in again and refresh before submitting.');
            if (res.status===413) throw Error('The file is too large. Please choose a smaller one.');
            const json = await res.json();
            if (!json.url) throw Error(json.error || 'Please try again.');
            location.replace(json.url);
        } catch (err) {
            error.textContent = err instanceof TypeError || err instanceof SyntaxError ? 'Could not confirm the save. Check your connection and try again.' : err.message;
            error.hidden = false;
            btn.textContent = old;
            btn.disabled = false;
            sheet.removeAttribute('aria-busy');
            error.scrollIntoView({block:'nearest'});
        }
    });
    const filters = one('.md-filters');
    one('[data-filters]').onclick = ev=>{
        filters.hidden = !filters.hidden;
        ev.currentTarget.setAttribute('aria-expanded',String(!filters.hidden));
    };
    let timeout, pending;
    const find = () => {
        clearTimeout(timeout);
        pending?.abort();
        pending = new AbortController();
        const signal = pending.signal;
        const url = new URL(location.pathname,location.origin);
        for (const [key,value] of new FormData(search)) if (value) url.searchParams.set(key,value);
        timeout = setTimeout(async()=>{
            try {
                const res = await fetch(url,{signal});
                if (!res.ok || res.redirected) throw Error();
                const doc = new DOMParser().parseFromString(await res.text(),'text/html');
                if (signal.aborted || detail.open || create.open) return;
                one('#md-results').replaceWith(one('#md-results',doc));
                one('[data-filters]').innerHTML = one('[data-filters]',doc).innerHTML;
                history.replaceState(null,'',url);
            } catch (err) { if (!signal.aborted) location.assign(url); }
        },240);
    };
    search.onsubmit = e=>{e.preventDefault();find();};
    search.elements.q.oninput = find;
    search.querySelectorAll('[data-auto]').forEach(el=>el.onchange=find);
    const branch = one('.md-campus select');
    if (branch) branch.onchange = ()=>branch.form.submit();
    const print = one('[data-print]');
    if (print) print.onclick = ()=>window.print();
})();
