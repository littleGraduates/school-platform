// Exercise the real composer with local file stand-ins. No requests or posts.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const events = {};
const channel = platform => ({
    checked:true, dataset:{platform,meta:'1'},
    closest() { return this.label ||= {}; },
    setCustomValidity(message) { this.message = message; },
});
const fb = channel('Facebook');
const ig = channel('Instagram');
const photos = {
    files:[], dataset:{limit:'4', bytes:'10485760',video:'41943040',total:'41943040',seconds:'60'},
    setCustomValidity(message) { this.message = message; },
    addEventListener(type, handler) { events[type] = handler; },
};
const gallery = {
    images:[],
    append(image) { this.images.push(image); },
    replaceChildren() { this.images = []; },
};
const controls = {
    '#sc-content': {value:'First day', maxLength:2200},
    '#sc-photos': photos, '#sc-gallery':gallery, '#sc-length':{},
    '[name=at]':{value:'2027-01-01T10:00'}, '[type=submit]':{},
    '#sc-heading':{}, '#sc-caption':{}, '#sc-caption-label':{}, '#sc-media-label':{}, '#sc-network-help':{},
    '#sc-help':{textContent:'Photos'}, '#sc-remove':{addEventListener(){}}, '#sc-media-info':{}, '.sc-formats':{},
    '#sc-error':{}, '#sc-copy':{}, '#sc-to':{}, '.social-preview':{hidden:true},
};
const form = {
    append() {},
    querySelector:selector => controls[selector],
    querySelectorAll:() => [fb, ig],
    dataset:{}, elements:{format:{value:'post'},when:{value:'schedule'}},
    addEventListener(type, handler) { events[type] = handler; },
};
const revoked = [];
const context = {
    window:{addEventListener:form.addEventListener, matchMedia:() => ({matches:false,addEventListener(){}})},
    document:{querySelector:() => form, createElement:tag => ({tag,setAttribute(){}})}, Image:class {},
    URL:{createObjectURL:() => 'blob:photo', revokeObjectURL:url => revoked.push(url)},
};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../assets/js/social.js'),'utf8'), context);
assert.equal(controls['#sc-copy'].textContent, 'First day');
assert.equal(photos.required, true);
assert.equal(controls['[type=submit]'].textContent, 'Schedule post');
ig.checked = false;
form.elements.when.value = 'now';
events.input({target:fb});
assert.equal(photos.required, false);
assert.equal(controls['[name=at]'].disabled, true);
assert.equal(controls['[type=submit]'].textContent, 'Post now');
fb.checked = false;
events.input({target:fb});
assert.ok(fb.message);
ig.checked = true;
const file = {type:'image/png',size:4096};
photos.files = [file];
events.change();
assert.equal(gallery.images.length, 1);
for (const files of [Array(5).fill(file), [{...file,size:10485761}], [{...file,type:'text/plain'}]]) {
    photos.files = files;
    events.change();
    assert.ok(photos.message);
    assert.equal(gallery.images.length, 0);
}
assert.deepEqual(revoked, ['blob:photo']);
photos.files = [file,file];
events.change();
assert.equal(photos.message, '');
assert.equal(gallery.images.length, 2);
events.submit({});
assert.equal(controls['[type=submit]'].disabled, true);
events.pageshow();
assert.equal(controls['[type=submit]'].disabled, false);
console.log('PASS social preview, photo validation, channels, timing and resubmission guard');

function selectFormat(value) {
    form.elements.format.value = value;
    events.input({target:{name:'format'}});
}
selectFormat('reel');
assert.ok(photos.message, 'Reels reject multiple photos');
assert.equal(photos.accept, 'video/mp4');
assert.equal(photos.multiple, false);
assert.equal(controls['#sc-content'].required, false);
const clip = {type:'video/mp4', size:20*1024*1024};
photos.files = [clip];
events.change();
assert.equal(photos.message, '');
assert.equal(gallery.images[0].tag, 'video');
assert.equal(gallery.images[0].controls, true);
selectFormat('story');
assert.equal(controls['#sc-content'].disabled, true);
assert.equal(controls['#sc-copy'].textContent, '');
assert.equal(controls['[type=submit]'].textContent, 'Share story now');
Object.assign(gallery.images[0], {duration:62,videoWidth:720,videoHeight:1280}).onloadedmetadata();
assert.match(photos.message, /60 seconds/);
photos.files = [{...clip, size:41943041}];
events.change();
assert.match(photos.message, /40 MB/);
photos.files = [file];
events.change();
assert.equal(photos.message, '');
selectFormat('post');
assert.equal(controls['#sc-content'].disabled, false);
assert.equal(controls['#sc-copy'].textContent, 'First day');
assert.equal(photos.multiple, true);
console.log('PASS Reel and Story switching, preview, caption and upload limits');
