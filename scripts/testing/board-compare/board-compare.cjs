// Compares the current board (index.php) with the new one (plateau.php), both #svg-view:
// screenshots both at one SVG unit per pixel, diffs them and lists the cells that differ most.
//   node board-compare.cjs <AOO_LOCAL cookie> <output prefix> [base URL, default http://localhost:8126]
const puppeteer = require('puppeteer');
const fs = require('fs');
const [cookie, out, base = 'http://localhost:8126'] = process.argv.slice(2);
const TILE = 50;

async function shoot(browser, url, sel, margin = 0) {
    const p = await browser.newPage();
    await p.setViewport({ width: 1900, height: 1700 });
    await p.setCookie({ name: 'AOO_LOCAL', value: cookie, url: base });
    await p.evaluateOnNewDocument(() => localStorage.setItem('aoo-animation-quality', 'off'));
    const errors = [];
    p.on('pageerror', e => errors.push(e.message));
    await p.goto(base + '/' + url, { waitUntil: 'networkidle0', timeout: 120000 });
    await p.waitForSelector(sel + ' image', { timeout: 30000 });
    await new Promise(r => setTimeout(r, 1500));
    // Render at a device scale where one SVG unit is one screen pixel, whatever size
    // the page gives the board, then crop the HUD's ruler margin.
    const box = await p.evaluate(s => {
        const svg = document.querySelector(s);
        const vb = svg.viewBox.baseVal, r = svg.getBoundingClientRect();
        // default preserveAspectRatio: scaled to fit, centred
        const k = Math.min(r.width / vb.width, r.height / vb.height);
        return { x: r.x + (r.width - vb.width * k) / 2, y: r.y + (r.height - vb.height * k) / 2, cssW: vb.width * k, w: vb.width, h: vb.height, nodes: svg.querySelectorAll('*').length };
    }, sel);
    await p.setViewport({ width: 1900, height: 1700, deviceScaleFactor: box.w / box.cssW });
    await new Promise(r => setTimeout(r, 800));
    const now = await p.evaluate(s => {
        const svg = document.querySelector(s), vb = svg.viewBox.baseVal, r = svg.getBoundingClientRect();
        const k = Math.min(r.width / vb.width, r.height / vb.height);
        return [r.x + (r.width - vb.width * k) / 2, r.y + (r.height - vb.height * k) / 2, vb.width * k];
    }, sel);
    if (Math.abs(now[2] - box.cssW) > 0.5) throw new Error(url + ': board resized from ' + box.cssW + ' to ' + now[2]);
    [box.x, box.y] = now;
    const k = box.cssW / box.w;
    const png = await p.screenshot({ clip: { x: box.x + margin * k, y: box.y + margin * k, width: (box.w - 2 * margin) * k, height: (box.h - 2 * margin) * k } });
    await p.close();
    return { png, ...box, errors };
}

(async () => {
    const b = await puppeteer.launch({ args: ['--no-sandbox', '--disable-gpu'] });
    const oldB = await shoot(b, 'index.php', '#svg-view', 16);
    const newB = await shoot(b, 'plateau.php', '#svg-view', 16);
    fs.writeFileSync(out + '-old.png', oldB.png);
    fs.writeFileSync(out + '-new.png', newB.png);
    const p = await b.newPage();
    const res = await p.evaluate(async (a, c, tile) => {
        const load = src => new Promise(r => { const i = new Image(); i.onload = () => r(i); i.src = 'data:image/png;base64,' + src; });
        const [ia, ic] = [await load(a), await load(c)];
        const w = Math.min(ia.width, ic.width), h = Math.min(ia.height, ic.height);
        const px = img => { const cv = new OffscreenCanvas(w, h); const x = cv.getContext('2d'); x.drawImage(img, 0, 0); return x.getImageData(0, 0, w, h).data; };
        const A = px(ia), C = px(ic);
        // The two crops can land a pixel apart: compare at the best shift of the old one, within 2 px
        let best = [0, 0, Infinity];
        for (let dx = -2; dx <= 2; dx++) for (let dy = -2; dy <= 2; dy++) {
            let sum = 0;
            for (let y = 100; y < h - 100; y += 3) for (let x = 100; x < w - 100; x += 3) {
                const i = (y * w + x) * 4, j = ((y + dy) * w + x + dx) * 4;
                sum += Math.abs(A[j] - C[i]) + Math.abs(A[j+1] - C[i+1]) + Math.abs(A[j+2] - C[i+2]);
            }
            if (sum < best[2]) best = [dx, dy, sum];
        }
        const [sx, sy] = best;
        const cv = new OffscreenCanvas(w, h); const ctx = cv.getContext('2d');
        const diff = ctx.createImageData(w, h);
        const cells = {}; let bad = 0;
        for (let i = 0; i < w * h; i++) {
            const px = i % w + sx, py = Math.floor(i / w) + sy;
            const j = (px < 0 || py < 0 || px >= w || py >= h) ? i : py * w + px;
            const d = Math.abs(A[j*4]-C[i*4]) + Math.abs(A[j*4+1]-C[i*4+1]) + Math.abs(A[j*4+2]-C[i*4+2]);
            const g = (A[i*4] + A[i*4+1] + A[i*4+2]) / 9;
            if (d > 48) {
                bad++;
                diff.data.set([255, 0, 0, 255], i*4);
                const k = Math.floor((i % w) / tile) + ',' + Math.floor(i / w / tile);
                cells[k] = (cells[k] || 0) + 1;
            } else diff.data.set([g, g, g, 255], i*4);
        }
        ctx.putImageData(diff, 0, 0);
        const blob = await cv.convertToBlob();
        const buf = new Uint8Array(await blob.arrayBuffer());
        let s = ''; for (const x of buf) s += String.fromCharCode(x);
        const worst = Object.entries(cells).sort((x, y) => y[1] - x[1]).slice(0, 12)
            .map(([k, n]) => k + ':' + Math.round(n / tile / tile * 100) + '%');
        return { shift: [sx, sy], size: [ia.width, ia.height, ic.width, ic.height], pct: +(bad / w / h * 100).toFixed(2), worst, diff: btoa(s) };
    }, oldB.png.toString('base64'), newB.png.toString('base64'), TILE);
    fs.writeFileSync(out + '-diff.png', Buffer.from(res.diff, 'base64'));
    console.log(JSON.stringify({ shift: res.shift, size: res.size, nodes: [oldB.nodes, newB.nodes], diffPct: res.pct, worstCells: res.worst, errors: [...oldB.errors, ...newB.errors].slice(0, 3) }));
    await b.close();
})();
