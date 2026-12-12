// Exercise the real composer with local file stand-ins. No requests or posts.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const events = {};
const channel = platform => ({
    checked:true, dataset:{platform},
    setCustomValidity(message) { this.message = message; },
});
const fb = channel('Facebook');
const ig = channel('Instagram');
const photos = {
    files:[], dataset:{limit:'4', bytes:'10485760'},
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
    '#sc-error':{}, '#sc-copy':{}, '#sc-to':{}, '.social-preview':{hidden:true},
};
const form = {
    querySelector:selector => controls[selector],
    querySelectorAll:() => [fb, ig],
    elements:{when:{value:'schedule'}},
    addEventListener(type, handler) { events[type] = handler; },
};
const revoked = [];
const context = {
    window:{addEventListener:form.addEventListener},
    document:{querySelector:() => form}, Image:class {},
    URL:{createObjectURL:() => 'blob:photo', revokeObjectURL:url => revoked.push(url)},
};
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../assets/js/social.js'),'utf8'), context);
assert.equal(controls['#sc-copy'].textContent, 'First day');
assert.equal(photos.required, true);
assert.equal(controls['[type=submit]'].textContent, 'Schedule post');
ig.checked = false;
form.elements.when.value = 'now';
events.input();
assert.equal(photos.required, false);
assert.equal(controls['[name=at]'].disabled, true);
assert.equal(controls['[type=submit]'].textContent, 'Post now');
fb.checked = false;
events.input();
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
