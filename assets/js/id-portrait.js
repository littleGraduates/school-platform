// All processing runs in this page. Only the detector and its weights are fetched.
const vendor = '/assets/vendor/face-api-1.7.15';
let detector;

async function loadDetector() {
    const face = await import(vendor + '/face-api.esm.js');
    // Keep inference predictable on school computers and in WebViews without GPU access.
    await face.tf.setBackend('cpu');
    await face.tf.ready();
    await face.nets.tinyFaceDetector.loadFromUri(vendor);
    const options = new face.TinyFaceDetectorOptions({ inputSize: 256, scoreThreshold: 0.5 });
    return image => face.detectAllFaces(image, options);
}

export async function prepareDetector() {
    detector ??= loadDetector().catch(error => { detector = null; throw error; });
    return detector;
}

const clamp = (value, min, max) => Math.max(min, Math.min(max, value));

// Fit a single head and shoulders with the face just above the centre.
// Work in the original decoded orientation and never stretch the image.
function frame(width, height, face) {
    const h = Math.min(height, width * 1.25, Math.max(face.height * 2.15, face.width * 2.35));
    const w = h * 0.8;
    return {
        x: clamp(face.x + face.width / 2 - w / 2, 0, width - w),
        y: clamp(face.y + face.height / 2 - h * 0.43, 0, height - h),
        w, h
    };
}

// Sample the detected face, excluding the background and outer edges. Bound
// tonal changes and apply one luminance offset to preserve natural colours.
function balance(ctx, face, crop) {
    const { width, height } = ctx.canvas;
    const pixels = ctx.getImageData(0, 0, width, height);
    const data = pixels.data;
    const luminance = i => 0.2126 * data[i] + 0.7152 * data[i + 1] + 0.0722 * data[i + 2];
    const scale = width / crop.w;
    const x = Math.max(0, Math.floor((face.x - crop.x + face.width * 0.18) * scale));
    const y = Math.max(0, Math.floor((face.y - crop.y + face.height * 0.18) * scale));
    const endX = Math.min(width, x + Math.round(face.width * 0.64 * scale));
    const endY = Math.min(height, y + Math.round(face.height * 0.64 * scale));
    let sum = 0, count = 0;
    for (let row = y; row < endY; row += 2) {
        for (let col = x; col < endX; col += 2) {
            sum += luminance((row * width + col) * 4);
            count++;
        }
    }
    const mean = count ? sum / count : 128;
    const exposure = clamp((128 - mean) * 0.28, -12, 18);
    for (let i = 0; i < data.length; i += 4) {
        const light = luminance(i);
        const midtone = 4 * light * (255 - light) / (255 * 255);
        const delta = (exposure + (light - mean) * 0.06) * midtone;
        for (let c = 0; c < 3; c++) data[i + c] += delta;
    }
    ctx.putImageData(pixels, 0, 0);
}

export async function enhancePortrait(image, detect) {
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
    const crop = frame(width, height, face);
    const canvas = document.createElement('canvas');
    canvas.width = 480;
    canvas.height = 600;
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    ctx.imageSmoothingQuality = 'high';
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(image, crop.x, crop.y, crop.w, crop.h, 0, 0, canvas.width, canvas.height);
    balance(ctx, face, crop);
    const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', 0.96));
    if (!blob) throw new Error('Could not prepare portrait');
    return { blob };
}
