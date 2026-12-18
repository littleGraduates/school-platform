// All portrait processing runs locally with school-hosted models and artwork.
const vendor = '/assets/vendor/face-api-1.7.15';
let detector;

async function loadDetector() {
    const face = await import(vendor + '/face-api.esm.js');
    // Keep inference predictable on school computers and in WebViews without GPU access.
    await face.tf.setBackend('cpu');
    await face.tf.ready();
    await face.nets.tinyFaceDetector.loadFromUri(vendor);
    const options = new face.TinyFaceDetectorOptions({ inputSize: 256, scoreThreshold: 0.5 });
    const detailed = new face.TinyFaceDetectorOptions({ inputSize: 320, scoreThreshold: 0.5 });
    const distant = new face.TinyFaceDetectorOptions({ inputSize: 416, scoreThreshold: 0.5 });
    return async image => {
        const faces = await face.detectAllFaces(image, options);
        // Retry a missed portrait at higher resolution without relaxing
        // confidence or overriding a multiple-face result.
        if (faces.length) return faces;
        const retry = await face.detectAllFaces(image, detailed);
        return retry.length ? retry : face.detectAllFaces(image, distant);
    };
}

export async function prepareDetector() {
    detector ??= loadDetector().catch(error => { detector = null; throw error; });
    return detector;
}

const clamp = (value, min, max) => Math.max(min, Math.min(max, value));

let segmentation;

async function studioBackground(ctx, face, crop) {
    const { tf } = await import(vendor + '/face-api.esm.js');
    segmentation ??= tf.loadGraphModel('/assets/vendor/selfie-segmentation-1/model.json')
        .catch(error => { segmentation = null; throw error; });
    const model = await segmentation;
    const {width, height} = ctx.canvas;
    const mask = tf.tidy(() => {
        const rgb = tf.browser.fromPixels(ctx.canvas);
        const input = tf.image.resizeBilinear(rgb, [256, 256]).toFloat().div(255).expandDims();
        const person = model.predict(input).slice([0,0,0,1], [1,256,256,1]);
        return tf.image.resizeBilinear(person, [height, width]);
    });
    try {
        const confidence = await mask.data();
        // Reject empty, inverted or unusable masks before saving a copy.
        const cx = Math.round((face.x + face.width / 2 - crop.x) * width / crop.w);
        const cy = Math.round((face.y + face.height / 2 - crop.y) * height / crop.h);
        if (!(confidence[cy * width + cx] > 0.8) || !confidence.some(v => v < 0.2)) return false;
        const image = ctx.getImageData(0, 0, width, height);
        const colour = [235, 239, 242];
        for (let p = 0; p < confidence.length; p++) {
            const t = clamp((confidence[p] - 0.2) / 0.6, 0, 1);
            const alpha = t * t * (3 - 2 * t);
            if (alpha === 1) continue;
            for (let c = 0; c < 3; c++) {
                const i = p * 4 + c;
                image.data[i] = alpha * image.data[i] + (1 - alpha) * colour[c];
            }
        }
        ctx.putImageData(image, 0, 0);
        return true;
    } finally {
        mask.dispose();
    }
}

let landmarks;
async function jawOutline(sample, box, ratio) {
    const face = await import(vendor + '/face-api.esm.js');
    const model = face.nets.faceLandmark68TinyNet;
    landmarks ??= model.loadFromUri(vendor).catch(error => { landmarks = null; throw error; });
    await landmarks;
    const [head] = await face.extractFaces(sample, [box]);
    const marks = await model.detectLandmarks(head);
    return marks.getJawOutline().map(p => ({
        x: (p.x + box.x) / ratio,
        y: (p.y + box.y) / ratio
    }));
}

// Centre the head within a 4:5 portrait. Using jaw width and height keeps
// the scale consistent across full-length and tightly framed source photos.
export function frame(width, height, face, jaw) {
    let cx = face.x + face.width / 2;
    let h = Math.max(face.height * 2.15, face.width * 2.35);
    let anchor = face.y + face.height / 2, position = 0.43;
    if (jaw?.length === 17 && jaw.every(p => Number.isFinite(p.x) && Number.isFinite(p.y))) {
        const span = jaw[16].x - jaw[0].x;
        const chin = Math.max(...jaw.map(p => p.y));
        const rise = chin - (jaw[0].y + jaw[16].y) / 2;
        cx = (jaw[0].x + jaw[16].x) / 2;
        h = Math.max(span * 2.5, rise * 3.65, face.width * 1.4, face.height * 1.55);
        anchor = chin;
        position = 0.70;
    }
    h = Math.min(height, width * 1.25, h);
    const w = h * 0.8;
    return { x: clamp(cx - w / 2, 0, width - w), y: clamp(anchor - h * position, 0, height - h), w, h };
}

// Use the face's actual tonal range instead of targeting one complexion.
// No pixels are relocated. All three channels receive the same bounded offset.
export function balance(ctx, face, crop) {
    const { width, height } = ctx.canvas;
    const pixels = ctx.getImageData(0, 0, width, height);
    const data = pixels.data;
    const light = new Float32Array(width * height);
    for (let p = 0, i = 0; p < light.length; p++, i += 4) {
        light[p] = 0.2126 * data[i] + 0.7152 * data[i + 1] + 0.0722 * data[i + 2];
    }
    const scale = width / crop.w;
    const x = Math.max(0, Math.floor((face.x - crop.x + face.width * 0.18) * scale));
    const y = Math.max(0, Math.floor((face.y - crop.y + face.height * 0.18) * scale));
    const endX = Math.min(width, x + Math.round(face.width * 0.64 * scale));
    const endY = Math.min(height, y + Math.round(face.height * 0.64 * scale));
    const histogram = new Uint32Array(256);
    let count = 0;
    for (let row = y; row < endY; row += 2) {
        for (let col = x; col < endX; col += 2) {
            histogram[Math.round(light[row * width + col])]++;
            count++;
        }
    }
    if (!count) return;
    function percentile(fraction) {
        let remaining = count * fraction;
        for (let value = 0; value < histogram.length; value++) {
            remaining -= histogram[value];
            if (remaining <= 0) return value;
        }
        return 255;
    }
    const shadows = percentile(0.08), highlights = percentile(0.92);
    const centre = percentile(0.5);
    const exposure = clamp((145 - highlights) * 0.30, 0, 16) - clamp((shadows - 135) * 0.18, 0, 10);
    const contrast = clamp((125 - (highlights - shadows)) / 950, 0, 0.09);
    const cx = (face.x - crop.x + face.width / 2) * scale;
    const cy = (face.y - crop.y + face.height / 2) * scale;
    const rx = face.width * scale * 0.78, ry = face.height * scale * 0.78;
    for (let row = 0; row < height; row++) {
        const dy = (row - cy) / ry;
        for (let col = 0; col < width; col++) {
            const p = row * width + col, i = p * 4;
            const dx = (col - cx) / rx;
            const weight = clamp((1 - dx * dx - dy * dy) * 1.8, 0, 1);
            if (!weight) continue;
            const lum = light[p];
            let detail = 0;
            if (col > 0 && col < width - 1 && row > 0 && row < height - 1) {
                const nearby = (light[p-1] + light[p+1] + light[p-width] + light[p+width]) / 4;
                const edge = lum - nearby;
                // Suppress sensor noise and avoid halos on high-contrast edges.
                if (Math.abs(edge) > 2) detail = clamp(edge * 0.45, -5, 5);
            }
            const midtone = 4 * lum * (255 - lum) / (255 * 255);
            const delta = weight * (exposure + (lum - centre) * contrast + detail) * midtone;
            const offset = clamp(Math.round(delta), -Math.min(14, data[i], data[i+1], data[i+2]),
                Math.min(18, 255 - data[i], 255 - data[i+1], 255 - data[i+2]));
            for (let c = 0; c < 3; c++) data[i+c] += offset;
        }
    }
    ctx.putImageData(pixels, 0, 0);
}

export async function enhancePortrait(image, detect, uniformMode = null, onFit = null) {
    await image.decode();
    const width = image.naturalWidth, height = image.naturalHeight;
    const sample = document.createElement('canvas');
    const ratio = Math.min(1, 640 / Math.max(width, height));
    sample.width = Math.max(1, Math.round(width * ratio));
    sample.height = Math.max(1, Math.round(height * ratio));
    sample.getContext('2d').drawImage(image, 0, 0, sample.width, sample.height);
    const results = await detect(sample);
    if (results.length !== 1) return { review: results.length ? 'Multiple faces' : 'No clear face' };
    const box = results[0].box;
    const face = { x: box.x / ratio, y: box.y / ratio, width: box.width / ratio, height: box.height / ratio };
    const jaw = await jawOutline(sample, box, ratio).catch(() => null);
    let crop = frame(width, height, face, jaw);
    const outside = () => face.x < crop.x || face.y < crop.y || face.x + face.width > crop.x + crop.w
        || face.y + face.height > crop.y + crop.h;
    if (outside()) crop = frame(width, height, face, null);
    if (outside()) return { review: 'Check framing' };
    const canvas = document.createElement('canvas');
    canvas.width = 480;
    canvas.height = 600;
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    ctx.imageSmoothingQuality = 'high';
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(image, crop.x, crop.y, crop.w, crop.h, 0, 0, canvas.width, canvas.height);
    balance(ctx, face, crop);
    try {
        if (!await studioBackground(ctx, face, crop)) return { review: 'Check background' };
    } catch {
        return { review: 'Background unavailable' };
    }
    let uniform = null;
    if (uniformMode) {
        try {
            const { applyUniform, drawUniform } = await import('./id-uniform.js?v=4');
            const ready = onFit && (({ shirt, jaw, fit }) => {
                const base = ctx.getImageData(0, 0, canvas.width, canvas.height);
                onFit((target, adjustments) => {
                    target.putImageData(base, 0, 0);
                    drawUniform(target, shirt, jaw, fit, adjustments);
                });
            });
            uniform = jaw ? await applyUniform(ctx, jaw, crop, uniformMode === 'force', ready) : 'unavailable';
        } catch {
            // Model/network failures must not overwrite a saved ID portrait.
            return {review: 'Clothing model unavailable'};
        }
    }
    const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/png'));
    if (!blob) throw new Error('Could not prepare portrait');
    return { blob, uniform };
}
