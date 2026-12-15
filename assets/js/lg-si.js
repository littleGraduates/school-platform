'use strict';
for (const form of document.querySelectorAll('.si [data-writer]')) {
    const status = form.querySelector('[role=status]');
    const buttons = [...form.querySelectorAll('[data-operation]')];
    if(form.dataset.writer==='poster') form.onsubmit = e=>e.preventDefault();
    for (const button of buttons) button.onclick = async () => {
        const data = new FormData(form);
        const context = () => JSON.stringify([...new FormData(form).entries()]);
        const submitted = context();
        if (!data.get('safe') || !data.get('facts')?.trim()) {
            status.textContent = 'Add notes and confirm that you removed identifying details.';
            return;
        }
        data.set('operation',button.dataset.operation);
        for (const key of [...data.keys()]) {
            if (!['_csrf','student','students[]','language','tone','operation','category','audience','facts','draft','safe','evidence'].includes(key)) data.delete(key);
        }
        buttons.forEach(b => b.disabled = true);
        status.textContent = 'Preparing your draft…';
        const target = form.elements.draft;
        const before = target.value;
        try {
            const response = await fetch('/lg_si/generate.php?tool='+form.dataset.writer,{method:'POST',body:data});
            const result = await response.json();
            if (!response.ok || !result.text) throw Error(result.error || 'Please retry.');
            if (target.value !== before || context()!==submitted) throw Error('Your edits were kept. Try again when you finish editing.');
            target.value = form.dataset.writer === 'poster' ? result.text.slice(0,65) : result.text;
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
        if (['draft','facts','student','students[]'].includes(e.target.name)) {
            form.elements.safe.checked = false;
            if (form.elements.evidence) form.elements.evidence.checked = false;
        }
    };
    const outline = form.querySelector('[data-outline]');
    if (outline) outline.onclick = () => {
        const field = form.elements.facts;
        const topic = form.elements.category;
        const prompts = {
            'Child update':['What you observed','When it happened','Care already provided','What the family needs to know'],
            'Daily':['What to bring or expect','Date and time','Action for families'],
            'Events':['Occasion and date','Venue and time','What to prepare'],
            'Administrative':['Purpose','Confirmed details','Next step or deadline'],
            'Staff':['Task and timing','Responsibility','Handover'],
            'Student support':['Recorded observation','Specific example','Practice suggestion'],
            'Weekly writing':['Activity and materials','Observed participation','One detail to share']
        };
        const group = topic.selectedOptions[0]?.parentElement.label;
        if (!field.value) {
            field.value = [topic.value,...(prompts[group]||['Learning goal','Materials','Activity','Teacher observations'])].join('\n• ');
            field.dispatchEvent(new Event('input',{bubbles:true}));
        }
        field.focus();
    };
});
for (const box of document.querySelectorAll('[data-people]')) {
    const form = box.closest('form'), draft = form.elements.draft;
    const people = [...box.querySelectorAll('[data-first]')];
    const search = box.querySelector('input[type=search]');
    const name = input => input.parentElement.textContent.trim();
    const preview = form.querySelector('[data-preview]');
    const chosen = () => people.filter(p => p.checked);
    const updatePreview = () => {
        preview.replaceChildren();
        if (!draft.value.trim()) return;
        for (const input of chosen()) {
            const card = document.createElement('details');
            const title = document.createElement('summary');
            title.textContent = 'Preview for ' + name(input);
            const copy = document.createElement('p');
            copy.className = 'draft';
            copy.textContent = draft.value.replaceAll('[Child]', () => input.dataset.first);
            card.append(title,copy);
            preview.append(card);
        }
    };
    const sync = () => {
        const chips = box.querySelector('[data-chips]');
        chips.replaceChildren();
        const selected = chosen();
        box.querySelector('[data-count]').textContent = selected.length ? selected.length+' selected' : 'General message';
        for (const input of selected) {
            const chip = document.createElement('button');
            chip.type = 'button';
            chip.setAttribute('aria-label','Remove '+name(input));
            chip.textContent = name(input)+' ×';
            chip.onclick = () => {input.click();search.focus();};
            chips.append(chip);
        }
        updatePreview();
    };
    search.oninput = () => {
        for (const p of people) p.parentElement.hidden = !name(p).toLocaleLowerCase().includes(search.value.trim().toLocaleLowerCase());
        box.querySelector('[data-empty]').hidden = people.some(p => !p.parentElement.hidden);
    };
    search.onkeydown = e => {
        if (e.key==='Enter') {
            e.preventDefault();
            const visible = people.filter(p => !p.parentElement.hidden);
            if (visible.length===1 && !visible[0].checked) visible[0].click();
        }
    };
    box.addEventListener('change', e => {
        if (!people.includes(e.target)) return;
        search.value = '';
        search.oninput();
        sync();
    });
    draft.addEventListener('input',updatePreview);
    sync();
}
for (const b of document.querySelectorAll('[data-confirm-delete]')) b.onclick = () => confirm('Delete this private image?');
for (const form of document.querySelectorAll('[data-poster]')) {
    const f = form.elements, canvas = document.querySelector('.si canvas');
    const ctx = canvas.getContext('2d'), status = form.querySelector('[role=status]');
    const save = form.querySelector('[type=submit]');
    const logo = new Image(), photo = new Image();
    const colors = ['#ffb844','#ff7674','#17847a','#8f77d9',form.dataset.color];
    let variant = 0;
    function circle(x,y,r,color) {
        ctx.fillStyle=color;ctx.beginPath();ctx.arc(x,y,r,0,Math.PI*2);ctx.fill();
    }
    function picture(img,x,y,size) {
        const side = Math.min(img.naturalWidth,img.naturalHeight);
        ctx.save();circle(x,y,size/2,'#fff');ctx.clip();
        ctx.drawImage(img,(img.naturalWidth-side)/2,(img.naturalHeight-side)/2,side,side,x-size/2,y-size/2,size,size);
        ctx.restore();
    }
    function type(text,y,size,color) {
        if (!text) return;
        ctx.fillStyle=color;ctx.textAlign='center';ctx.textBaseline='middle';
        ctx.font='800 '+size+'px "Plus Jakarta Sans", sans-serif';
        const rows=[''];
        for (const word of text.split(/\s+/)) {
            let row=rows.length-1;
            if(rows[row] && ctx.measureText(rows[row]+' '+word).width>890 && row===0) rows.push(word);
            else rows[row]=(rows[row]+' '+word).trim();
        }
        rows.forEach((line,i)=>ctx.fillText(line,540,y+(i-(rows.length-1)/2)*size*1.05,890));
    }
    function paint(){
        save.disabled=true;
        if (!logo.naturalWidth || !f.layout.value) {status.textContent='Check the logo and available designs.';return;}
        const h=canvas.height=Number(f.format.value), accent=form.dataset.color;
        const usePhoto=f.with_photo?.checked;
        const n=variant+f.layout.selectedIndex;
        ctx.fillStyle=['#fff6e9','#fdf1f6','#e8f8f3'][n%3];ctx.fillRect(0,0,1080,h);
        for (let i=0;i<24;i++) {
            const y=(i*127+n*51)%h;
            circle(i%2?1080:0,y,22+(i*43+n*9)%92,colors[(i+n)%5]);
        }
        for(let i=0;i<46;i++){
            const x=(i*307+n*71)%1080,y=(i*199+n*33)%h;
            if(x>150&&x<930&&y>100&&y<h-100) continue;
            ctx.save();ctx.translate(x,y);ctx.rotate(i+n);ctx.fillStyle=colors[(i+2+n)%5];ctx.fillRect(-6,-12,12,24);ctx.restore();
        }
        const w=Math.min(300,110*logo.width/logo.height);
        ctx.drawImage(logo,540-w/2,h*.081-w*logo.height/logo.width/2,w,w*logo.height/logo.width);
        if (usePhoto) {
            if (!photo.naturalWidth) {status.textContent='Photo unavailable. Switch off photo use to continue.';return;}
            circle(540,h*.34,h*.163,accent);picture(photo,540,h*.34,h*.31);
        } else {
            for(let i=0;i<10;i++) circle(540+Math.cos(i*Math.PI/5)*80,h*.315+Math.sin(i*Math.PI/5)*80,40,colors[(n+1)%5]);
            circle(540,h*.315,68,'#ffd663');
            circle(519,h*.306,7,'#322335');circle(561,h*.306,7,'#322335');
            ctx.strokeStyle='#322335';ctx.lineWidth=5;ctx.beginPath();ctx.arc(540,h*.32,24,.2,Math.PI-.2);ctx.stroke();
        }
        type(f.headline.value,h*.577,66,accent);
        type(f.subject.value,h*.715,75,'#282344');
        type(f.subtitle.value,h*.826,36,'#464163');
        type(form.dataset.brand,h*.933,30,accent);
        status.textContent='';save.disabled=false;
    }
    function reset(){
        f.headline.value=f.layout.value==='portrait'?'Happy Birthday':f.layout.selectedOptions[0]?.textContent||'';
        paint();
    }
    logo.onload=paint;photo.onload=paint;logo.src='/assets/img/logo.png';
    if (form.dataset.photo) photo.src=form.dataset.photo;
    const suggestion=document.querySelector('[data-apply-headline]');
    if(suggestion) suggestion.onclick=()=>{
        const headline=suggestion.form.elements.draft.value.trim();
        if (headline) { f.headline.value=headline; f.approved.checked=false; paint(); }
    };
    f.layout.onchange=reset;
    form.oninput=e=>{ if(e.target!==f.approved){f.approved.checked=false;paint();} };
    form.querySelector('[data-remix]').onclick=()=>{variant++;f.approved.checked=false;paint();};
    form.onsubmit=async e=>{
        e.preventDefault();
        const data=new FormData(form);
        save.disabled=true;
        try {
            const image=await new Promise(resolve=>canvas.toBlob(resolve,'image/jpeg',.95));
            data.set('poster',image,'poster.jpg');
            const r=await fetch(location.href,{method:'POST',body:data});
            if(!r.ok || !r.redirected || !r.url.includes('/lg_si/index.php')) throw Error();
            location.assign(r.url);
        }catch {status.textContent='Could not save. Check your access, consent and image size.';save.disabled=false;}
    };
    reset();
    if(f.headline.dataset.title){f.headline.value=f.headline.dataset.title;paint();}
}
for (const form of document.querySelectorAll('[data-upload]')) {
    const button=form.querySelector('[type=submit]'), status=form.querySelector('[role=status]');
    form.onsubmit=async event=>{
        event.preventDefault();
        const data=new FormData(form), files=data.getAll('photos[]');
        data.delete('photos[]');
        button.disabled=true;
        status.textContent='Preparing private photos…';
        try {
            if (files.length>6) throw Error('Choose up to six photos.');
            let total=0;
            for (const file of files) {
                if (file.size>12582912 || !['image/jpeg','image/png','image/webp'].includes(file.type)) throw Error('Choose JPEG, PNG or WebP up to 12 MB each.');
                const img=await createImageBitmap(file);
                const canvas=document.createElement('canvas');
                const scale=Math.min(1,1800/Math.max(img.width,img.height));
                canvas.width=Math.max(1,Math.round(img.width*scale));canvas.height=Math.max(1,Math.round(img.height*scale));
                canvas.getContext('2d').drawImage(img,0,0,canvas.width,canvas.height);
                img.close();
                const blob=await new Promise(resolve=>canvas.toBlob(resolve,'image/jpeg',.9));
                total+=blob.size;
                if (total>7340032) throw Error('Choose fewer photos per upload.');
                data.append('photos[]',blob,'activity.jpg');
            }
            const response=await fetch(location.href,{method:'POST',body:data});
            if(!response.ok || !response.redirected || !response.url.includes('/lg_si/index.php')) throw Error('Review the student, consent and upload size.');
            location.assign(response.url+'#week');
        }catch(e){button.disabled=false;status.textContent=e.message;}
    };
}
for (const b of document.querySelectorAll('[data-confirm-event]')) b.onclick=()=>confirm('Delete this occasion?');

for (const example of document.querySelectorAll('[data-example]')) {
    example.onclick = () => {
        const fields = document.querySelector('[data-writer=message]').elements;
        if ((fields.facts.value || fields.draft.value) && !confirm('Replace your notes and draft with this example?')) return;
        fields.category.value = example.dataset.topic;
        fields.tone.value = 'Friendly and warm';
        fields.draft.value = '';
        fields.draft.dispatchEvent(new Event('input',{bubbles:true}));
        fields.facts.value = example.dataset.example;
        fields.facts.focus();
    };
}
