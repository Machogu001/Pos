const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const publicRoot = path.resolve(__dirname, '../../public');
const scope = '/pos/public/';

test('installed worker uses live authenticated responses and UI assets, preserving offline navigation only', async () => {
    const postingDateError = 'Posting Date is not within your range of allowed posting dates.';
    const requests = [];
    let networkAvailable = true;
    const server = http.createServer((request, response) => {
        if (!networkAvailable) {
            response.destroy();
            return;
        }
        requests.push({ url: request.url, method: request.method, cookie: request.headers.cookie });
        response.setHeader('Cache-Control', 'no-store');
        const file = request.url.split('?')[0].slice(scope.length);
        if (['service-worker.js', 'offline.html', 'pwa-icons/mobile-app-192.png',
            'pwa-icons/mobile-app-512.png', 'favicon-bremac360.ico'].includes(file)) {
            response.setHeader('Content-Type', file.endsWith('.js') ? 'application/javascript'
                : file.endsWith('.html') ? 'text/html' : 'image/png');
            response.end(fs.readFileSync(path.join(publicRoot, file)));
        } else if (file === 'checkout') {
            response.writeHead(422, { 'Content-Type': 'application/json' });
            response.end(JSON.stringify({ integration: 'business_central', msg: postingDateError }));
        } else if (file === 'ui.js') {
            response.setHeader('Content-Type', 'application/javascript');
            response.end('window.currentUi = true;');
        } else {
            response.setHeader('Content-Type', 'text/html');
            response.setHeader('Set-Cookie', 'pos_session=current-user; Path=/; HttpOnly; SameSite=Lax');
            response.end('<!doctype html><title>Current authenticated POS</title><body>Current POS</body>');
        }
    });
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const base = `http://127.0.0.1:${server.address().port}${scope}`;
    let browser;
    try {
        browser = await puppeteer.launch({ headless: true, args: ['--no-sandbox'] });
        const page = await browser.newPage();
        await page.goto(base);
        await page.evaluate(async () => {
            await caches.open('bremac-pos-cache-v5');
            const unrelated = await caches.open('unrelated-app-cache');
            await unrelated.put('/unrelated', new Response('Do not delete'));
            await navigator.serviceWorker.register('./service-worker.js', { updateViaCache: 'none' });
            await navigator.serviceWorker.ready;
            if (!navigator.serviceWorker.controller) {
                await new Promise(resolve => navigator.serviceWorker.addEventListener('controllerchange', resolve, { once: true }));
            }
        });
        assert.deepEqual(await page.evaluate(async () => (await caches.keys()).sort()),
            ['bremac-pos-cache-v6', 'unrelated-app-cache']);
        // Even a previously populated current cache cannot replace live UI or a logged-in page.
        await page.evaluate(async () => {
            const cache = await caches.open('bremac-pos-cache-v6');
            await cache.put('./ui.js', new Response('window.currentUi = false;', {
                headers: { 'Content-Type': 'application/javascript' },
            }));
            await cache.put('./', new Response('<title>Stale session</title>'));
            await cache.put('./checkout', new Response(JSON.stringify({ msg: 'Stale BC error' }), {
                headers: { 'Content-Type': 'application/json' },
            }));
        });
        await page.reload();
        assert.equal(await page.title(), 'Current authenticated POS');
        await page.addScriptTag({ url: `${base}ui.js` });
        assert.equal(await page.evaluate(() => window.currentUi), true);
        const result = await page.evaluate(async () => {
            const response = await fetch('./checkout', {
                method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': 'current-token' },
                body: 'sale=1',
            });
            return { status: response.status, data: await response.json() };
        });
        assert.equal(result.status, 422);
        assert.equal(result.data.msg, postingDateError);
        assert.ok(requests.some(request => request.method === 'POST'
            && request.url === `${scope}checkout` && request.cookie.includes('pos_session=current-user')));
        networkAvailable = false;
        const networkFailure = await page.evaluate(async () => {
            try {
                await fetch('./checkout', { method: 'POST', headers: { Accept: 'text/html' } });
                return false;
            } catch (error) {
                return error instanceof TypeError;
            }
        });
        assert.equal(networkFailure, true, 'An offline payment must fail, never receive cached HTML or success');
        await page.goto(`${base}offline-check`);
        assert.equal(await page.title(), 'Offline - Bremac POS');
        assert.match(await page.$eval('body', body => body.textContent), /check your network connection/);
    } finally {
        if (browser) await browser.close();
        await new Promise(resolve => server.close(resolve));
    }
});
