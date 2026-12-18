// Use the same browser module in Node without needing a DOM or the detector.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

(async () => {
    const source = fs.readFileSync(path.join(__dirname, '../assets/js/id-portrait.js'));
    const {balance} = await import('data:text/javascript;base64,' + source.toString('base64'));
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
})().catch(error => { console.error(error.message); process.exitCode = 1; });
