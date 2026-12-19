'use strict';
const byId = id => document.getElementById(id);
const samples = JSON.parse(byId('samples').textContent);
const csrf = byId('csrf');
const kids = ['Maya','Ravi','Diya','Sam'];
const language = byId('lang');
const reset = byId('reset');
const shorter = byId('short');
let topic, selected, brief, draft, source, ticket = 0;
function button(parent,label,run) {
    const b = document.createElement('button');
    b.textContent = label;
    b.onclick = run;
    parent.append(b);
}
function render() {
    const count = selected.size;
    const words = ['a class','one family','two families','three families','four families'];
    document.querySelector('h1').textContent = 'One note, '+words[count]+'.';
    document.querySelector('.hero p').textContent = count ? 'Start with a classroom moment. Review a private message for each family.' : 'Review a general message for the class.';
    [...byId('topics').children].forEach((b,i)=>b.setAttribute('aria-pressed',i===topic));
    [...byId('people').children].forEach((b,i)=>b.setAttribute('aria-pressed',selected.has(kids[i])));
    byId('note').textContent = samples[topic][2];
    shorter.setAttribute('aria-pressed',brief);
    shorter.textContent = brief ? 'Full version' : 'Shorten';
    shorter.disabled = byId('translate').disabled = !draft;
    byId('results').replaceChildren();
    byId('empty').hidden = !!draft;
    if (!draft) return;
    for (const name of count ? selected : ['']) {
        const card = document.createElement('article');
        const title = document.createElement('strong');
        title.textContent = name ? 'For '+name+'’s family' : 'Class families';
        const body = document.createElement('p');
        body.lang = language.selectedIndex===1?'ml':'en';
        body.textContent = draft.replaceAll('[Child]',()=>name);
        card.append(title,body);
        byId('results').append(card);
    }
}
function clear() {
    ++ticket;
    draft = source = byId('status').textContent = '';
    brief = byId('make').disabled = false;
    render();
}
function composeDemo(useAI,operation) {
    const request = ++ticket;
    const sample = samples[topic];
    if (!useAI) {
        draft = sample[3+language.selectedIndex][Number(brief)];
        source = 'sample';
        byId('status').textContent = 'Prepared example · '+language.value;
        byId('make').disabled = false;
        render();
        return;
    }
    const previous = draft;
    draft = '';
    render();
    byId('make').disabled = true;
    byId('status').textContent = 'Writing a draft…';
    const form = new URLSearchParams({
        _csrf:csrf.value, category:sample[0], audience:'Parent or guardian', facts:sample[2],
        operation, draft:operation==='Generate'?'':previous, safe:'1', tone:'Friendly and warm', language:language.value
    });
    fetch('/lg_si/generate.php?tool=message',{method:'POST',body:form})
        .then(async response=>{
            const data=await response.json();
            if (!response.ok || !data.text || (sample[2].includes('[Child]') && !data.text.includes('[Child]'))) throw Error();
            if (request!==ticket) return;
            draft=data.text;
            source='live';
            byId('status').textContent='Live AI draft · Check the facts and language';
        }).catch(()=>{
            if (request!==ticket) return;
            composeDemo(false);
            byId('status').textContent='Live AI unavailable. Showing a prepared example.';
        }).finally(()=>{
            if (request===ticket) {byId('make').disabled=false;render();}
        });
}
samples.forEach((s,i)=>button(byId('topics'),s[1],()=>{
    topic=i;
    if (i!==1 && !selected.size) selected.add(kids[0]);
    clear();
}));
kids.forEach(name=>button(byId('people'),name,()=>{
    if (selected.has(name)) {
        if (topic!==1 && selected.size===1) {
            byId('status').textContent='Keep at least one student for this example.';
            return;
        }
        selected.delete(name);
    } else selected.add(name);
    render();
}));
reset.onclick=()=>{
    topic=language.selectedIndex=0;
    selected=new Set(kids.slice(0,2));
    clear();
};
byId('make').onclick=()=>{
    brief=false;
    composeDemo(!!csrf,'Generate');
    if (innerWidth<=780) document.querySelector('.preview').scrollIntoView({block:'start'});
};
if (csrf) byId('example').onclick=()=>composeDemo(false);
shorter.onclick=()=>{
    brief=!brief;
    composeDemo(source==='live',brief?'Shorten':'Generate');
};
language.onchange=()=>{
    if (draft) composeDemo(source==='live','Translate');
    else clear();
};
byId('translate').onclick=()=>{
    language.selectedIndex=(language.selectedIndex+1)%language.options.length;
    language.onchange();
};
reset.onclick();
