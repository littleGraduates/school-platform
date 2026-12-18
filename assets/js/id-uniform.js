// All measurements are temporary and local to this card. The shirt is the
// only generated asset. No photo or landmark coordinates leave the browser.
let loading;

async function loadUniform() {
    const shirt = new Image();
    shirt.src = '/assets/img/id-polo.webp';
    await shirt.decode();
    return shirt;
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

const clamp = (value, min, max) => Math.max(min, Math.min(value, max));
const median = values => values.sort((a, b) => a - b)[Math.floor(values.length / 2)];

// Measure the neckline and shoulders after studioBackground has replaced
// the backdrop. Local contrast avoids assumptions about skin or fabric colour.
function measureTorso(ctx, centre, chin, span) {
    const {width, height} = ctx.canvas;
    const top = Math.floor(chin - span * 0.1);
    const rows = Math.min(height - top, Math.round(span * 0.7));
    const pixels = ctx.getImageData(0, top, width, rows).data;
    const gap = Math.max(1, Math.round(span * 0.014));
    const index = (x, row) => 4 * (row * width + x);
    const contrast = (i, j) => Math.abs(pixels[i] - pixels[j]) +
        Math.abs(pixels[i+1] - pixels[j+1]) + Math.abs(pixels[i+2] - pixels[j+2]);

    // Stop at the first sustained edge on each side of the neck, before
    // reaching a shirt stripe or the outside edge of a turned-up collar.
    const neck = [];
    for (let row = gap; row < 0.19 * span; row += gap) {
        const edges = [-1, 1].map(sign => {
            for (let dx = Math.round(span * 0.2); dx < span * 0.44; dx++) {
                const x = Math.round(centre) + sign * dx;
                if (x < gap || x + gap >= width) break;
                if (contrast(index(x - gap, row), index(x + gap, row)) > 115) return x;
            }
        });
        if (edges.every(Number.isFinite)) neck.push(edges);
    }
    let cx = centre;
    let neckWidth = 0;
    if (neck.length >= 5) {
        const left = median(neck.map(e => e[0])), right = median(neck.map(e => e[1]));
        const consistent = neck.filter(([l, r]) => Math.max(Math.abs(l - left), Math.abs(r - right)) < span * 0.05);
        if (consistent.length >= 5) {
            cx = (left + right) / 2;
            neckWidth = right - left;
        }
    }

    // Find the first foreground transition on both shoulders. A dark fold
    // lower on the shirt can have stronger contrast than its real outline.
    const shoulders = [];
    for (let offset = 0.43; offset < 1; offset += 0.05) {
        const dx = Math.round(offset * span);
        const pair = [-1, 1].map(sign => {
            const x = Math.round(cx) + sign * dx;
            if (x < 0 || x >= width) return;
            for (let row = gap; row < rows - gap; row++) {
                const i = index(x, row - gap);
                if (Math.abs(pixels[i] - 235) + Math.abs(pixels[i+1] - 239) + Math.abs(pixels[i+2] - 242) > 55) continue;
                if (contrast(i, index(x, row + gap)) > 70) return top + row;
            }
        });
        if (pair.every(Number.isFinite)) shoulders.push({dx, y: (pair[0] + pair[1]) / 2, slope: (pair[1] - pair[0]) / (2 * dx)});
    }

    // In the artwork the neck opening is 23% of the width. The sleeves
    // start at 35% either side of centre. Blend both estimates when visible.
    const shoulder = shoulders.find(p => p.dx > span * 0.7 && p.y >= chin + span * 0.31);
    const bodyWidth = shoulder ? shoulder.dx / 0.35 : span * 2.77;
    const w = clamp(neckWidth ? (neckWidth / 0.23 + bodyWidth) / 2 : bodyWidth, span * 2.45, span * 3.05);
    const seams = shoulders.filter(p => p.dx >= w * 0.19 && p.dx <= w * 0.35 && Math.abs(p.slope) < 0.22);
    if (seams.length < 3) return {cx, w, angle: 0};

    // The seam rises by 0.4 px for every px towards the collar. Anchor
    // just above it to hide the old top, allowing for segmentation blur.
    const origins = seams.map(p => p.y - w * 0.095 - (p.dx - w * 0.2) * 0.4);
    const y = median(origins);
    if (origins.filter(v => Math.abs(v - y) < span * 0.065).length < 3) return {cx, w, angle: 0};
    const angle = Math.atan(median(seams.map(p => p.slope)));
    // A raised original collar and the curve over each upper arm can
    // otherwise peek out even when the shoulder seams are aligned.
    let origin = y - span * 0.035;
    for (const {dx, y: edge, slope} of shoulders) {
        if (Math.abs(slope - angle) > 0.08) continue;
        const x = dx / w;
        if (x >= 0.15 && x < 0.19) origin = Math.min(origin, edge - w * (x - 0.095));
        if (x > 0.35 && x < 0.41) origin = Math.min(origin, edge - w * (0.16 + (x - 0.35) * 1.3));
    }
    return {cx, w, angle: clamp(angle, -0.14, 0.14), y: origin};
}

export function fitPolo(jaw, width, height, ctx = null, force = false, preview = false) {
    if (jaw.length !== 17 || !jaw.every(p => Number.isFinite(p.x) && Number.isFinite(p.y))) return null;
    const span = jaw[16].x - jaw[0].x;
    const mid = (jaw[16].x + jaw[0].x) / 2;
    const chin = Math.max(...jaw.map(p => p.y));
    // Avoid guesses on turned/tilted heads or tight crops without shoulders.
    // In the interactive editor the operator can correct moderate tilt
    // and tight framing before saving. Automatic runs stay conservative.
    if (span < width * 0.23 || span > width * (preview ? 0.75 : 0.65) ||
        chin - Math.max(jaw[0].y, jaw[16].y) < span * 0.25 ||
        Math.abs(jaw[8].x - mid) > span * (preview ? 0.24 : 0.19) ||
        Math.abs(jaw[16].y - jaw[0].y) > span * (preview ? 0.32 : 0.22) ||
        chin < height * 0.42 || chin > height * (preview ? 0.82 : 0.76) ||
        Math.abs(mid - width / 2) > width * (preview ? 0.2 : 0.14)) return null;
    const centre = (mid + jaw[8].x) / 2;
    const torso = ctx && measureTorso(ctx, centre, chin, span);
    const {cx, angle} = torso || {cx: centre, angle: 0};
    const w = torso?.w ?? span * 2.77;
    const y = clamp(torso?.y ?? chin - span * 0.21, chin - span * 0.24, chin - span * 0.07);
    // Manual fitting can tolerate a tighter crop if there is enough room
    // for the neckline and the bottom edge of the artwork stays off-card.
    if (height - y > w * (preview ? 0.48 : 0.42)
        || height - y < w * (preview ? 0.175 : force ? 0.205 : 0.235)) return null;
    return { x: cx - w / 2, y, w, h: w / 2, cx, chin, span, angle };
}

export async function applyUniform(ctx, outline, crop, force, onReady) {
    loading ??= loadUniform().catch(error => { loading = null; throw error; });
    const shirt = await loading;
    const { width, height } = ctx.canvas;
    const scale = width / crop.w;
    const jaw = outline.map(p => ({
        x: (p.x - crop.x) * scale,
        y: (p.y - crop.y) * scale
    }));
    let fit = fitPolo(jaw, width, height, ctx, force, force && !!onReady);
    // A tilted portrait may already have the correct uniform. Recognize
    // the original clothing even if overlay placement would be uncertain.
    if (!force) {
        const pose = fit || fitPolo(jaw, width, height, ctx, false, true);
        if (pose && looksUniform(ctx, pose.cx, pose.chin, pose.span)) return 'existing';
        // Retry tight framing only when both jaw and neck can be verified.
        if (!fit && pose && Math.abs(jaw[16].y - jaw[0].y) < pose.span * 0.22
            && Math.abs(jaw[8].x - pose.cx) < pose.span * 0.12
            && pose.chin <= height * 0.79 && height - pose.y >= pose.w * 0.20) fit = pose;
    }
    if (!fit) return 'review';

    const {clothingMask, separateClothing, dressBase, coverageOK} = await import('./id-clothing.js?v=1');
    const mask = await clothingMask(ctx.canvas);
    const before = ctx.getImageData(0, 0, width, height);
    fit.mask = separateClothing(ctx, jaw, fit, mask);
    fit.dressBase = dressBase;
    onReady?.({shirt, jaw, fit});
    drawUniform(ctx, shirt, jaw, fit);
    if (!coverageOK(before, ctx.getImageData(0, 0, width, height), fit.mask.boundary, mask.fabric, jaw)) {
        ctx.putImageData(before, 0, 0);
        return 'review';
    }
    return 'added';
}

// Redraw on the clean portrait. Adjustments are canvas pixels, a scale
// factor and clockwise degrees, relative to the measured pose.
export function drawUniform(ctx, shirt, jaw, fit, adjustments = {}) {
    const {width, height} = ctx.canvas;
    const {chin, span} = fit;
    const adjust = (key, min, max, fallback = 0) => Number.isFinite(adjustments[key])
        ? clamp(adjustments[key], min, max) : fallback;
    const cx = fit.cx + adjust('x', -36, 36);
    const angle = (fit.angle ?? 0) + adjust('angle', -10, 10) * Math.PI / 180;
    // Pivot at the neck opening so changing size doesn't move the collar.
    const cy = fit.y + fit.w * 0.1 + adjust('y', -36, 36);
    const reach = angle > 0 ? cx : width - cx;
    const depth = (height - cy) * Math.cos(angle) + reach * Math.abs(Math.sin(angle));
    const w = fit.w * adjust('scale', 0.8, 1.2, 1);

    fit.dressBase(ctx, fit.mask, cx, cy, w, angle);

    // Constrain the overlay to the region below the jaw with a safety
    // margin. Keep a protected band under the chin even in angled photos.
    ctx.save();
    ctx.beginPath();
    ctx.moveTo(0, height);
    const highest = Math.floor(chin - span * 0.15);
    ctx.lineTo(0, highest);
    for (const p of jaw) ctx.lineTo(p.x, Math.max(highest, p.y + span * 0.045));
    ctx.lineTo(width, highest);
    ctx.lineTo(width, height);
    ctx.closePath();
    ctx.clip();
    ctx.translate(cx, cy);
    ctx.rotate(angle);
    // The opening is 10% down from the top and the curved hem
    // starts 43% down (all fractions relative to the artwork width).
    const hem = w * 0.33;
    if (depth <= hem) {
        ctx.drawImage(shirt, -w / 2, -w * 0.1, w, w / 2);
    } else {
        // At smaller sizes or steeper angles, extend only the fabric
        // below the last button to keep the curved hem outside the photo.
        // Overlap by one pixel so a rotated join cannot show through.
        const sw = shirt.naturalWidth, sh = shirt.naturalHeight;
        const split = sw * 0.37, join = w * 0.27;
        const stretch = (depth - join) / (hem - join);
        ctx.drawImage(shirt, 0, split, sw, sh - split, -w / 2, join, w, w * 0.13 * stretch);
        ctx.drawImage(shirt, 0, 0, sw, split + sw / w, -w / 2, -w * 0.1, w, w * 0.37 + 1);
    }
    ctx.restore();
    ctx.drawImage(fit.mask.hair, 0, 0);
}
