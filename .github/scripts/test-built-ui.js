// Run against the exact folder produced by stage-site.sh. Intercept all
// requests in memory. No network, credentials, production data or live jobs.
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const source = path.resolve(__dirname, '../../Cottage Holidays Blakeney');
const build = path.resolve(process.argv[2]);
const { chromium } = require(require.resolve('playwright', { paths: [source, __dirname] }));
const types = { '.js': 'text/javascript', '.html': 'text/html', '.css': 'text/css', '.png': 'image/png', '.svg': 'image/svg+xml', '.woff2': 'font/woff2' };
const bundle = (file) => fs.readFileSync(path.join(build, file), 'utf8');
const refs = [...(bundle('app.js') + bundle('admin.js')).matchAll(/chbFeature\("([^"]+)","(\w+)"/g)];
const chunks = [...new Set(refs.map(([, file]) => file))];
assert.ok(chunks.length >= 13 && refs.length >= 150, 'split features missing');
assert.ok(fs.statSync(path.join(build, 'app.js.br')).size < 150000, 'guest mobile transfer budget');
assert.ok(fs.statSync(path.join(build, 'admin.js.br')).size < 310000, 'owner transfer budget');

async function draw(browser, folder, width) {
    const page = await browser.newPage({ viewport: { width, height: 844 }, reducedMotion: 'reduce', serviceWorkers: 'block' });
    const errors = [];
    const visited = new Set();
    page.on('pageerror', (err) => errors.push(err.message));
    await page.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.host !== 'fixture.test') return route.abort();
        const file = url.pathname.slice(1);
        visited.add(file);
        if (file.endsWith('.php')) return route.fulfill({ json: { ok: true, bookings: [], enquiries: [], threads: [], reviews: [], photos: [], experiences: [], events: [], logs: {}, content: {}, blocks: [], ranges: [], payments: [], seasons: {}, occupancy: {}, properties: [] } });
        const asset = path.resolve(folder, file);
        const contentType = types[path.extname(file)];
        if (!contentType || !asset.startsWith(folder + path.sep) || !fs.existsSync(asset)) return route.abort();
        return route.fulfill({ path: asset, contentType });
    });
    await page.clock.setFixedTime(new Date('2026-08-12T10:00:00Z'));
    await page.goto('https://fixture.test/index.html');
    await page.waitForFunction(() => !!window.__BUILD);
    await page.addStyleTag({ content: '*{animation:none!important;transition:none!important;caret-color:transparent!important}' });
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(350);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), true);
    assert.ok(!visited.has('admin.js') && !chunks.some((f) => visited.has(f)), 'guest boot fetched a deferred feature ' + JSON.stringify([...visited].filter((f) => f.includes('.js'))));
    const screenshot = await page.screenshot({ animations: 'disabled' });
    if (folder === build) {
        await page.evaluate(() => loadAdminBundle());
        await page.evaluate(async () => { await Promise.all([loadAnalytics(30), loadAnalytics(30)]); });
        await page.evaluate(async (paths) => {
            for (const file of paths) {
                if (!chbFeatureExports.has(file)) {
                    await new Promise((resolve, reject) => {
                        const script = document.createElement('script');
                        script.src = file;
                        script.onload = resolve;
                        script.onerror = reject;
                        document.head.appendChild(script);
                    });
                }
            }
        }, chunks);
        assert.deepEqual(await page.evaluate((exports) => exports.filter(([file, name]) => typeof chbFeatureExports.get(file)?.[name] !== 'function'),
            refs.map(([, file, name]) => [file, name])), []);
        assert.equal(await page.locator('script[src$="/analytics.js"]').count(), 1);
    }
    assert.deepEqual(errors, []);
    await page.close();
    return screenshot;
}
(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHB_CHROMIUM || undefined, args: ['--no-sandbox'] });
    try {
        for (const width of [390, 1280]) {
            const baseline = await draw(browser, source, width);
            const actual = await draw(browser, build, width);
            if (!baseline.equals(actual)) {
                fs.writeFileSync('/tmp/chb-source-' + width + '.png', baseline);
                fs.writeFileSync('/tmp/chb-release-' + width + '.png', actual);
                throw new Error('Release screenshot changed at width ' + width);
            }
            console.log('PASS', width, 'px, source and release match,', chunks.length, 'features,', refs.length, 'exports');
        }
    } finally {
        await browser.close();
    }
})().catch((error) => { console.error(error); process.exitCode = 1; });
