// Measures what each board costs the browser on the viewer's current cell:
// load time, bytes over the wire, SVG nodes, then CPU and main-thread time
// over a few idle seconds (animations as the player set them).
//   node board-perf.cjs <AOO_LOCAL cookie> [base URL, default http://localhost:8126] [animation quality, default smooth]
// Run Chrome without GPU (as on WSL): the figures compare the two boards, they are not a player's.
const puppeteer = require('puppeteer');
const fs = require('fs');
const [cookie, base = 'http://localhost:8126', quality = 'smooth'] = process.argv.slice(2);
const IDLE_MS = 8000;

/** CPU time of a process tree, in clock ticks (Linux /proc). */
function treeCpu(root) {
    const stat = {};
    for (const pid of fs.readdirSync('/proc')) {
        if (!/^\d+$/.test(pid)) continue;
        try {
            const s = fs.readFileSync(`/proc/${pid}/stat`, 'utf8');
            const f = s.slice(s.lastIndexOf(')') + 2).split(' ');
            stat[pid] = { parent: f[1], ticks: +f[11] + +f[12] };
        } catch { /* gone */ }
    }
    let total = 0;
    const walk = (pid) => {
        total += stat[pid]?.ticks ?? 0;
        for (const child in stat) if (stat[child].parent === pid) walk(child);
    };
    walk(String(root));
    return total;
}

async function measure(url, sel) {
    const browser = await puppeteer.launch({ args: ['--no-sandbox', '--disable-gpu'], protocolTimeout: 180000 });
    const page = await browser.newPage();
    await page.setViewport({ width: 1400, height: 900 });
    await page.setCookie({ name: 'AOO_LOCAL', value: cookie, url: base });
    await page.evaluateOnNewDocument((q) => localStorage.setItem('aoo-animation-quality', q), quality);
    const cdp = await page.createCDPSession();
    await cdp.send('Network.enable');
    let bytes = 0;
    cdp.on('Network.loadingFinished', (e) => { bytes += e.encodedDataLength; });
    const start = Date.now();
    await page.goto(base + '/' + url, { waitUntil: 'networkidle0', timeout: 180000 });
    await page.waitForSelector(sel + ' image', { timeout: 60000 });
    const load = Date.now() - start;
    await new Promise((r) => setTimeout(r, 2000));
    const pid = browser.process().pid;
    const [c0, m0] = [treeCpu(pid), await page.metrics()];
    await new Promise((r) => setTimeout(r, IDLE_MS));
    const [c1, m1] = [treeCpu(pid), await page.metrics()];
    const nodes = await page.evaluate((s) => document.querySelector(s).querySelectorAll('*').length, sel);
    await browser.close();
    return {
        loadMs: load,
        kB: Math.round(bytes / 1024),
        nodes,
        // ticks are 1/100 s: per second of idle, in % of one core
        idleCpuPct: Math.round((c1 - c0) / (IDLE_MS / 1000)),
        mainThreadPct: Math.round((m1.TaskDuration - m0.TaskDuration) / (IDLE_MS / 1000) * 100),
        heapMB: Math.round(m1.JSHeapUsedSize / 1048576),
    };
}

(async () => {
    const result = { old: await measure('index.php', '#svg-view'), new: await measure('plateau.php', '#svg-view') };
    console.log(JSON.stringify(result));
})();
