// Portable CPU inference. The model, runner and WASM are served by MTT.
const root = '/assets/vendor/mediapipe-portrait-1';
let model;

async function load() {
    const { ImageSegmenter } = await import(root + '/vision.js');
    const wasm = root + '/vision_wasm_nosimd_internal';
    return ImageSegmenter.createFromOptions({
        wasmLoaderPath: wasm + '.js', wasmBinaryPath: wasm + '.wasm'
    }, {
        baseOptions: {modelAssetPath: root + '/portrait.tflite', delegate: 'CPU'},
        runningMode: 'IMAGE', outputCategoryMask: false, outputConfidenceMasks: true
    });
}

export async function clothingMask(canvas) {
    model ??= load().catch(error => { model = null; throw error; });
    const segmenter = await model;
    const result = segmenter.segment(canvas);
    try {
        const masks = result.confidenceMasks;
        if (masks?.length !== 6 || masks[0].width !== canvas.width || masks[0].height !== canvas.height) {
            throw new Error('Clothing mask unavailable');
        }
        const read = n => masks[n].getAsFloat32Array().slice();
        return {hair: read(1), skin: read(2), face: read(3), fabric: read(4)};
    } finally {
        result.close();
    }
}

const clamp01 = value => Math.max(0, Math.min(1, value));

// Top of the editable area in each column. Retain all face pixels even
// where the clothing model accidentally labels a jaw shadow as fabric.
export function jawBoundary(jaw, width, chin, span) {
    const boundary = new Float32Array(width).fill(chin - span * 0.31);
    for (let i = 1; i < jaw.length; i++) {
        const a = jaw[i-1], b = jaw[i];
        if (b.x <= a.x) continue;
        for (let x = Math.max(0, Math.ceil(a.x)); x < Math.min(width, b.x); x++) {
            const y = a.y + (b.y - a.y) * (x - a.x) / (b.x - a.x);
            boundary[x] = Math.max(boundary[x], y);
        }
    }
    return boundary;
}

// A plain high collar can look like neck skin. Detect continuous fabric
// from both shoulders without assuming the shade of the garment or child.
// Only use a match if a flat patch is present on both sides of this row.
function refineFabric(pixels, mask, boundary, width, height, {cx, chin, span}) {
    const distance = (a, b) => Math.max(Math.abs(pixels[a] - pixels[b]),
        Math.abs(pixels[a+1] - pixels[b+1]), Math.abs(pixels[a+2] - pixels[b+2]));
    const patch = Math.round(span * 0.045);
    for (let y = Math.floor(chin - 0.3 * span); y < height; y++) {
        const row = y * width;
        for (let d = Math.round(span * 0.42); d < span * 0.86; d += patch) {
            const left = Math.round(cx - d), right = Math.round(cx + d);
            if (left < patch || right >= width - patch) break;
            const a = (row + left) * 4, b = (row + right) * 4;
            if (distance(a,b) > 8 || distance(a,a-4*patch) > 8 || distance(b,b+4*patch) > 8
                || Math.abs(pixels[a]-235) + Math.abs(pixels[a+1]-239) + Math.abs(pixels[a+2]-242) < 25
                || mask.hair[row+left] > 0.3 || mask.hair[row+right] > 0.3) continue;
            for (let x = 0; x < width; x++) {
                const p = row + x;
                if (y <= boundary[x] || mask.hair[p] > 0.5) continue;
                if (distance(p*4, a) <= 8 && distance(p*4, b) <= 8) mask.fabric[p] = 1;
            }
            break;
        }
    }
}

// Build reusable transparent foreground layers once. Redrawing the shirt
// must not bring back the old sleeves or the old collar under the placket.
export function separateClothing(ctx, jaw, fit, mask) {
    const {width, height} = ctx.canvas;
    const {chin, span, cx} = fit;
    const boundary = jawBoundary(jaw, width, chin, span);
    const layer = () => {
        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;
        return canvas.getContext('2d');
    };
    const person = layer(), locks = layer();
    const portrait = ctx.getImageData(0, 0, width, height);
    const hair = ctx.getImageData(0, 0, width, height);
    const pixels = portrait.data;
    refineFabric(pixels, mask, boundary, width, height, fit);
    // Compare against the child's own jaw/neck colours to refine the
    // soft mask at the seam. Measure relative chroma so a chin shadow
    // does not become a cutout or a translucent strip across the neck.
    const samples = [];
    for (let dy = -0.12; dy < 0.04; dy += 0.03) {
        for (let dx = -0.13; dx < 0.14; dx += 0.04) {
            const k = 4 * (Math.round(chin + span * dy) * width + Math.round(cx + dx * span));
            const sum = pixels[k] + pixels[k+1] + pixels[k+2] || 1;
            samples.push([pixels[k] / sum, pixels[k+2] / sum, sum]);
        }
    }
    const mid = channel => samples.map(p => p[channel]).sort((a,b) => a-b)[samples.length >> 1];
    const red = mid(0), blue = mid(1), light = mid(2);
    const top = Math.floor(Math.min(...boundary));
    for (let y = 0, p = 0; y < height; y++) {
        for (let x = 0; x < width; x++, p++) {
            const k = p * 4;
            hair.data[k+3] = 0;
            if (y < top || y < boundary[x]) continue;
            const side = Math.abs(x - cx) / span;
            const drop = (y - chin) / span;
            const fabric = mask.fabric[p];
            const face = mask.face[p];
            const skin = mask.skin[p];
            const strands = clamp01((mask.hair[p] - 0.26) * 2.1);
            const outer = clamp01((side - 0.34) * 18);
            const sum = pixels[k] + pixels[k+1] + pixels[k+2] || 1;
            const distance = Math.abs(pixels[k] / sum - red) + Math.abs(pixels[k+2] / sum - blue);
            // Use nearby clothing predictions to trim its anti-aliased
            // outline. Colour alone cannot distinguish tan fabric from skin.
            const nearFabric = Math.max(fabric, mask.fabric[p+3] || 0, mask.fabric[p-3] || 0,
                mask.fabric[p+3*width] || 0, mask.fabric[p-3*width] || 0);
            const similar = clamp01((0.15 - distance) * 20);
            const nearChin = clamp01((0.26 - side) * 14) * clamp01((0.2 - drop) * 7);
            const shadow = clamp01((sum / light - 0.30) * 6 + nearChin);
            // Preserve hair in front of the new shoulder, including locks
            // extending below the chin. Avoid introducing the old matte.
            const hairAlpha = strands * clamp01((0.22 - fabric) * 7);
            hair.data[k+3] = Math.round(255 * hairAlpha);
            const neck = clamp01((skin + face - 0.12) * 3.5) * (1 - outer * clamp01((drop + 0.30) * 9));
            const edge = clamp01((0.08 + similar * 0.10 - fabric) * 12);
            const clean = clamp01((0.05 - fabric) * 40) * clamp01((0.23 - distance) * 13);
            const border = clamp01((0.59 - nearFabric) * 3.5);
            const keep = Math.max(hairAlpha, neck * shadow * Math.max(clean, edge * similar) * border);
            const fade = clamp01((y - top) / 7);
            pixels[k+3] = Math.round(255 * (1 - fade * (1 - keep)));
        }
    }
    person.putImageData(portrait, 0, 0);
    locks.putImageData(hair, 0, 0);
    return {person: person.canvas, hair: locks.canvas, chin, span, cx, boundary};
}

// The inside back of a polo is dark green. It sits behind the actual
// neck and inside the fold, so no skin needs to be drawn or extended.
export function dressBase(ctx, mask, cx, cy, w, angle) {
    ctx.fillStyle = 'rgb(235,239,242)';
    ctx.fillRect(0, 0, ctx.canvas.width, ctx.canvas.height);
    // Close the back of the neckline even at the lowest manual position.
    ctx.fillStyle = '#0e3028';
    ctx.beginPath();
    ctx.moveTo(mask.cx - 0.29 * mask.span, mask.chin - 0.09 * mask.span);
    ctx.quadraticCurveTo(mask.cx, mask.chin - 0.10 * mask.span,
        mask.cx + 0.29 * mask.span, mask.chin - 0.09 * mask.span);
    ctx.lineTo(mask.cx + 0.29 * mask.span, mask.chin + 0.09 * mask.span);
    ctx.lineTo(cx + w * 0.145, cy + 0.09 * w);
    ctx.lineTo(cx - w * 0.145, cy + 0.09 * w);
    ctx.lineTo(mask.cx - 0.29 * mask.span, mask.chin + 0.09 * mask.span);
    ctx.closePath();
    ctx.fill();
    ctx.save();
    ctx.translate(cx, cy);
    ctx.rotate(angle);
    ctx.scale(w, w);
    const inner = ctx.createLinearGradient(0, -0.055, 0, 0.09);
    inner.addColorStop(0, '#0d3027');
    inner.addColorStop(0.7, '#081d17');
    inner.addColorStop(1, '#05140e');
    ctx.fillStyle = inner;
    ctx.beginPath();
    ctx.moveTo(-0.131, -0.061);
    ctx.quadraticCurveTo(0, -0.085, 0.131, -0.061);
    ctx.lineTo(0.135, 0.12);
    ctx.lineTo(-0.135, 0.12);
    ctx.closePath();
    ctx.fill();
    ctx.restore();
    ctx.drawImage(mask.person, 0, 0);
}

// Check the rendered pixels, including the original shirt outside the new
// shoulder seams. Reject a visible patch or any change within the jaw.
export function coverageOK(before, after, boundary, fabric, jaw) {
    const {width, height} = before;
    const a = before.data, b = after.data;
    let samples = 0, residual = 0;
    for (let y = 0, p = 0; y < height; y++) {
        let run = 0;
        for (let x = 0; x < width; x++, p++) {
            const k = p * 4;
            const same = a[k] === b[k] && a[k+1] === b[k+1] && a[k+2] === b[k+2];
            if (y < boundary[x]) {
                if (x >= jaw[0].x && x <= jaw[16].x && !same) return false;
            } else if (fabric[p] > 0.6) {
                samples++;
                if (same && (Math.abs(a[k]-235) + Math.abs(a[k+1]-239) + Math.abs(a[k+2]-242) > 12)) {
                    residual++;
                    if (++run >= 6) return false;
                    continue;
                }
            }
            run = 0;
        }
    }
    return samples > 200 && residual <= Math.max(8, samples * 0.001);
}
