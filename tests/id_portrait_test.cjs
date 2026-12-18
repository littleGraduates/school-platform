// Use the same browser module in Node without needing a DOM or the detector.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

(async () => {
    const source = fs.readFileSync(path.join(__dirname, '../assets/js/id-portrait.js'));
    const {balance, frame} = await import('data:text/javascript;base64,' + source.toString('base64'));
    const width = 100, height = 120;
    const face = {x:30, y:24, width:40, height:50};
    const crop = {x:0, y:0, w:width, h:height};
    for (const base of [40, 116, 191]) {
        const data = new Uint8ClampedArray(width * height * 4);
        for (let p = 0; p < width * height; p++) {
            const v = base + (p % width === 50 ? 12 : 0);
            data.set([v + 29, v + 13, v, 255], p * 4);
        }
        const before = data.slice();
        let written = false;
        balance({
            canvas:{width, height},
            getImageData: () => ({data}),
            putImageData: () => { written = true; }
        }, face, crop);
        assert(written);
        for (let i = 0; i < data.length; i += 4) {
            const d = data[i] - before[i];
            assert(d >= -14 && d <= 18);
            assert.equal(data[i+1] - before[i+1], d);
            assert.equal(data[i+2] - before[i+2], d);
            assert.equal(data[i+3], before[i+3]);
            if (i >= width * 95 * 4) assert.equal(d, 0, 'clothing remains untouched');
        }
        const centre = (width * 45 + 50) * 4;
        assert(data[centre] - data[centre - 4] > 12, 'sharpened detail at the original position');
        if (base === 40) assert(data[centre] > before[centre]);
        if (base === 191) assert(data[centre] < before[centre]);
    }
    console.log('PASS face detail, lighting bounds, colour differences and untouched background');

    const uniform = fs.readFileSync(path.join(__dirname, '../assets/js/id-uniform.js'));
    const {fitPolo, looksUniform} = await import('data:text/javascript;base64,' + uniform.toString('base64'));
    const jaw = Array.from({length:17}, (_, i) => ({
        x:120 + i * 15, y:255 + 165 * Math.sin(i * Math.PI / 16)
    }));
    const fit = fitPolo(jaw, 480, 600);
    assert.equal(fit.cx, 240);
    assert.equal(fit.chin, 420);
    assert(fit.h + fit.y >= 600);
    assert.equal(fit.w / fit.h, 2, 'preserve the supplied shirt proportions');
    const small = jaw.map(({x,y}) => ({x:240 + (x-240)*2/3, y:y-90}));
    assert.equal(fitPolo(small, 480, 600), null, 'never stretch a polo over a distant torso');
    const tight = jaw.map(({x, y}) => ({x, y: y + 42}));
    assert.equal(fitPolo(tight, 480, 600, null, true), null, 'skip uncertain close-ups even with one-click polo');
    assert(fitPolo(tight, 480, 600, null, true, true), 'offer a manual preview for a tighter collar');
    assert.equal(fitPolo(small, 480, 600, null, true, true), null, 'keep the distant torso guard in the editor');
    for (const scale of [0.5, 1, 2]) {
        const outline = jaw.map(({x,y}) => ({x:600+(x-240)*scale, y:900+(y-420)*scale}));
        const box = {x:600-180*scale, y:900-220*scale, width:360*scale, height:270*scale};
        const crop = frame(1200, 1500, box, outline);
        assert.equal(crop.w / crop.h, 0.8);
        assert.equal(crop.x + crop.w / 2, 600);
        assert(Math.abs((900 - crop.y) / crop.h - 0.70) < 0.001);
        assert(240 * scale / crop.w > 0.48, 'head stays prominent even in a full-length source');
    }
    const fallback = frame(480, 600, {x:0,y:0,width:300,height:400}, null);
    assert.deepEqual(fallback, {x:0,y:0,w:480,h:600});
    assert.equal(fitPolo([], 480, 600), null);
    for (const [index, changes] of [[0, {x:NaN}], [8, {x:190}], [16, {y:322}], [8, {y:480}]]) {
        const invalid = jaw.map((p, i) => i === index ? {...p, ...changes} : p);
        assert.equal(fitPolo(invalid, 480, 600), null);
    }
    const colourCheck = (top, collar) => looksUniform({
        canvas:{height:600},
        getImageData(x, y, w, h) {
            const data = new Uint8ClampedArray(w * h * 4);
            for (let i = 0; i < w * h; i++) {
                const nearNeck = i < 0.3 * w * h && Math.abs(i % w - w / 2) < w * 0.2;
                data.set(nearNeck ? collar : top, i * 4);
            }
            return {data};
        }
    }, fit.cx, fit.chin, fit.span);
    const red = [180, 15, 33], green = [11, 40, 29], blue = [35, 60, 135];
    assert(colourCheck(red, green));
    assert(!colourCheck(red, blue));
    assert(!colourCheck(blue, green));
    console.log('PASS polo placement, uncertain jaw rejection and uniform colour checks');

    const clothing = fs.readFileSync(path.join(__dirname, '../assets/js/id-clothing.js'));
    const {jawBoundary, coverageOK} = await import('data:text/javascript;base64,' + clothing.toString('base64'));
    const boundary = jawBoundary(jaw, 480, 420, 240);
    assert.equal(boundary[240], 420);
    const before = {width:480, height:600, data:new Uint8ClampedArray(480*600*4).fill(100)};
    const after = {...before, data:before.data.slice()};
    const fabric = new Float32Array(480*600);
    const covered = () => coverageOK(before, after, boundary, fabric, jaw);
    assert(!covered(), 'an empty clothing mask cannot pass');
    fabric.fill(0.96, 440*480);
    after.data.fill(200, 440*480*4);
    assert(covered(), 'full replacement below the chin');
    const edge = (457*480+370)*4;
    after.data.fill(100, edge, edge+8*4);
    assert(!covered(), 'catch a narrow exposed shoulder strip');
    after.data.fill(200, edge, edge+8*4);
    after.data[(407*480+240)*4] = 77;
    assert(!covered(), 'reject a one-pixel change inside the jaw');
    console.log('PASS clothing coverage and face protection');
})().catch(error => { console.error(error.message); process.exitCode = 1; });
