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

// Sample both shoulder slopes. Look for a consistent fabric/background edge
// outside the collar, ignoring isolated hair, folds and low-contrast patches.
function shoulderTop(ctx, cx, chin, span, w) {
    const {width, height} = ctx.canvas;
    const top = Math.floor(chin - 0.13 * span);
    const rows = Math.min(height - top, Math.round(span * 0.73));
    const pixels = ctx.getImageData(0, top, width, rows).data;
    const gap = Math.round(span * 0.025);
    const sides = [];
    for (const sign of [-1, 1]) {
        const estimates = [];
        for (const offset of [0.21, 0.23, 0.25, 0.27, 0.29]) {
            const col = Math.round(cx + sign * offset * w);
            if (col < 0 || col >= width) continue;
            let best = 95, edge;
            for (let row = gap; row < rows - gap; row++) {
                const a = 4 * ((row - gap) * width + col);
                const b = a + 8 * gap * width;
                const change = Math.abs(pixels[a] - pixels[b])
                    + Math.abs(pixels[a+1] - pixels[b+1]) + Math.abs(pixels[a+2] - pixels[b+2]);
                if (change > best) { best = change; edge = top + row; }
            }
            // In the supplied polo the shoulder seam slopes down from
            // 9% of the shirt width at the collar to 16% at the sleeve.
            if (edge) estimates.push(edge - w * (0.09 + (offset - 0.19) * 0.44));
        }
        estimates.sort((a, b) => a - b);
        const median = estimates[Math.floor(estimates.length / 2)];
        if (estimates.filter(n => Math.abs(n - median) < span * 0.065).length < 3) return null;
        sides.push(median);
    }
    if (Math.abs(sides[0] - sides[1]) > span * 0.15) return null;
    return Math.min(...sides) - span * 0.05;
}

export function fitPolo(jaw, width, height, ctx = null) {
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
    // Shoulder seams sit 70% of the way across the shirt. Size to the
    // child's jaw, never to the frame, even in a loosely cropped photo.
    const w = span * 2.77;
    const measured = ctx && shoulderTop(ctx, cx, chin, span, w);
    const y = Math.max(chin - span * 0.24, Math.min(chin - span * 0.07, measured ?? chin - span * 0.21));
    if (height - y > w * 0.42 || height - y < w * 0.235) return null;
    const h = w * 0.5;
    return { x: cx - w / 2, y, w, h, cx, chin, span };
}

export async function applyUniform(ctx, outline, crop, force) {
    loading ??= loadUniform().catch(error => { loading = null; throw error; });
    const shirt = await loading;
    const { width, height } = ctx.canvas;
    const scale = width / crop.w;
    const jaw = outline.map(p => ({
        x: (p.x - crop.x) * scale,
        y: (p.y - crop.y) * scale
    }));
    const fit = fitPolo(jaw, width, height, ctx);
    if (!fit) return 'review';
    const {x, y, w, h, cx, chin, span} = fit;
    if (!force && looksUniform(ctx, cx, chin, span)) return 'existing';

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
    ctx.drawImage(shirt, x, y, w, h);
    ctx.restore();
    return 'added';
}
