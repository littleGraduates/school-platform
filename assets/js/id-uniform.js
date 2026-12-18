// All measurements are temporary and local to this card. The shirt is the
// only generated asset. No photo or landmark coordinates leave the browser.
const vendor = '/assets/vendor/face-api-1.7.15';
let loading;

async function loadUniform() {
    const shirt = new Image(), logo = new Image();
    shirt.src = '/assets/img/id-polo.webp';
    logo.src = '/assets/img/logo.png';
    const face = await import(vendor + '/face-api.esm.js');
    await Promise.all([shirt.decode(), logo.decode(), face.nets.faceLandmark68TinyNet.loadFromUri(vendor)]);
    return { face, shirt, logo };
}

// A conservative colour check near the chest and collar. A red top alone
// isn't enough. The preview lets the operator correct either decision.
export function looksUniform(ctx, cx, chin, width) {
    const x = Math.round(cx - width * 0.85);
    const y = Math.round(chin + width * 0.08);
    const w = Math.round(width * 1.7);
    const h = Math.min(ctx.canvas.height - y, Math.round(width * 0.95));
    if (h <= 0) return false;
    const pixels = ctx.getImageData(x, y, w, h).data;
    let red = 0, green = 0;
    for (let row = 0; row < h; row += 2) {
        for (let col = 0; col < w; col += 2) {
            const i = 4 * (row * w + col);
            const r = pixels[i], g = pixels[i+1], b = pixels[i+2];
            if (r > 65 && r > 1.8 * g && r > 1.5 * b) red++;
            if (row < h * 0.75 && Math.abs(col - w / 2) < w * 0.32 &&
                g < 135 && g > r * 1.16 && g > b * 0.85 && g > r + 6) green++;
        }
    }
    return red * 4 > w * h * 0.18 && green * 4 > w * h * 0.012;
}

export function fitPolo(jaw, width, height) {
    if (jaw.length !== 17 || !jaw.every(p => Number.isFinite(p.x) && Number.isFinite(p.y))) return null;
    const span = jaw[16].x - jaw[0].x;
    const mid = (jaw[16].x + jaw[0].x) / 2;
    const chin = Math.max(...jaw.map(p => p.y));
    // Avoid guesses on turned/tilted heads or tight crops without shoulders.
    if (span < width * 0.23 || span > width * 0.65 ||
        chin - Math.max(jaw[0].y, jaw[16].y) < span * 0.25 ||
        Math.abs(jaw[8].x - mid) > span * 0.19 ||
        Math.abs(jaw[16].y - jaw[0].y) > span * 0.22 ||
        chin < height * 0.42 || chin > height * 0.76 ||
        Math.abs(mid - width / 2) > width * 0.14) return null;
    const cx = (mid + jaw[8].x) / 2;
    const w = Math.max(span * 2.75, width * 1.27);
    const y = chin - span * 0.44;
    const h = Math.max(w * 0.42, (height - y) * 1.07);
    return { x: cx - w / 2, y, w, h, cx, chin, span };
}

export async function applyUniform(ctx, sample, box, ratio, crop, force) {
    loading ??= loadUniform().catch(error => { loading = null; throw error; });
    const { face, shirt, logo } = await loading;
    const [head] = await face.extractFaces(sample, [box]);
    const marks = await face.nets.faceLandmark68TinyNet.detectLandmarks(head);
    const { width, height } = ctx.canvas;
    const scale = width / crop.w;
    const jaw = marks.getJawOutline().map(p => ({
        x: ((p.x + box.x) / ratio - crop.x) * scale,
        y: ((p.y + box.y) / ratio - crop.y) * scale
    }));
    const fit = fitPolo(jaw, width, height);
    if (!fit) return 'review';
    const {x, y, w, h, cx, chin, span} = fit;
    if (!force && looksUniform(ctx, cx, chin, span)) return 'existing';

    // Constrain the overlay to the region below the jaw with a safety
    // margin. Keep a protected band under the chin even in angled photos.
    ctx.save();
    ctx.beginPath();
    ctx.moveTo(0, height);
    const highest = Math.floor(chin - span * 0.18);
    ctx.lineTo(0, highest);
    for (const p of jaw) ctx.lineTo(p.x, Math.max(highest, p.y + span * 0.045));
    ctx.lineTo(width, highest);
    ctx.lineTo(width, height);
    ctx.closePath();
    ctx.clip();
    // Fit the opening independently of the shoulders. The button strip
    // should keep its proportions even on narrower necks.
    const neck = Math.min(w * 0.4, span * 0.96);
    const sw = shirt.naturalWidth, sh = shirt.naturalHeight;
    const side = (w - neck) / 2;
    const buttons = Math.min(h * 0.16, neck * 0.3);
    const collar = (neck - buttons) / 2;
    const strip = (start, end, offset, length) => ctx.drawImage(shirt,
        start * sw, 0, (end - start) * sw, sh, offset, y, length + 1, h);
    // Dark fabric on the underside of the folded collar.
    ctx.fillStyle = '#0e2824';
    const tip = y + h * 0.38;
    ctx.beginPath();
    ctx.moveTo(cx - neck * 0.27, tip - collar * 0.82);
    ctx.lineTo(cx, tip - collar * 0.32);
    ctx.lineTo(cx + neck * 0.27, tip - collar * 0.82);
    ctx.lineTo(cx, tip + collar);
    ctx.fill();
    for (const sign of [-1, 1]) {
        ctx.beginPath();
        ctx.moveTo(cx + sign * neck * 0.44, chin + span * 0.12);
        ctx.lineTo(cx + sign * neck * 0.29, chin - span * 0.17);
        ctx.lineTo(cx + sign * neck * 0.24, chin + span * 0.27);
        ctx.fill();
    }
    strip(0, 0.3, x, side);
    strip(0.3, 0.46, x + side, collar);
    strip(0.46, 0.54, cx - buttons / 2, buttons);
    strip(0.54, 0.7, cx + buttons / 2, collar);
    strip(0.7, 1, x + side + neck, side);
    // Keep the original full-colour artwork legible against the red fabric.
    const size = w * 0.105;
    const left = Math.min(x + w * 0.61, width - size * 1.2);
    const top = Math.min(y + h * 0.47, height - size * 1.2);
    ctx.beginPath();
    ctx.arc(left + size / 2, top + size / 2, size * 0.59, 0, 2 * Math.PI);
    ctx.fillStyle = '#fffdf6';
    ctx.fill();
    ctx.drawImage(logo, left, top, size, size);
    ctx.restore();
    return 'added';
}
