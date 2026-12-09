const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');

async function setup(browser) {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setRequestInterception(true);
    page.on('request', request => request.respond({
        status: 200, contentType: 'text/html', body: '<html><body></body></html>',
    }));
    await page.goto('http://pos-test.local/');
    let template = fs.readFileSync(path.join(root, 'resources/views/layouts/partials/business_central_sync_modal.blade.php'), 'utf8');
    template = template.slice(template.indexOf('<div class="modal'), template.indexOf('<script'));
    template = template.replace(/\{\{[\s\S]*?\}\}/g, '').replace(/@lang\('[^']*'\)/g, 'Close');
    await page.setContent(`<meta name="csrf-token" content="test-token">
        <button type="button" id="bc-sync-launch" data-url="/sync" data-status-url="/status">BC Sync</button>${template}`);
    await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
    await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
    await page.evaluate(() => {
        document.getElementById('bc-user-sync-modal').dataset.messages = JSON.stringify({
            starting: 'Starting', complete: 'Complete', warning: 'Warning', failed: 'Failed', skipped: 'Skipped',
            requestFailed: 'Request failed', invalid: 'Invalid status', stalled: 'No progress reported',
            startUnconfirmed: 'Start unconfirmed; may still be running',
            stillRunning: 'Still running', counts: { items: 'Items' },
        });
        window.requests = [];
        window.mode = 'running';
        window.realNow = Date.now;
        const realSetTimeout = window.setTimeout;
        window.setTimeout = (callback, delay, ...args) =>
            realSetTimeout(callback, delay === 30000 && mode.endsWith('Timeout') ? 10 : delay, ...args);
        window.fetch = async (url, options = {}) => {
            requests.push({ url, method: options.method || 'GET', headers: options.headers, body: options.body });
            if ((url === '/sync' && mode === 'startTimeout') || (url === '/status' && mode === 'statusTimeout')) {
                return new Promise((resolve, reject) => {
                    options.signal.addEventListener('abort', () => reject(new DOMException('Timed out', 'AbortError')));
                });
            }
            if (url === '/sync') {
                if (mode === 'startFailure') return { ok: false, json: async () => ({ message: 'Worker unavailable' }) };
                return { ok: true, json: async () => ({
                    success: true, already_running: requests.filter(request => request.method === 'POST').length > 1,
                    status: { state: 'starting', progress: 0 },
                }) };
            }
            if (mode === 'networkFailure') throw new TypeError('Network unavailable');
            if (mode === 'statusFailure') return { ok: false, json: async () => ({ message: '<Field> BC error\nOriginal text' }) };
            if (mode === 'invalid') return { ok: true, json: async () => ({ state: 'running', progress: 'wrong' }) };
            if (mode === 'stalled') {
                Date.now = () => realNow() + 80000;
                return { ok: true, json: async () => ({ state: 'starting', progress: 0 }) };
            }
            return { ok: true, json: async () => ({
                state: mode === 'running' ? 'running' : mode,
                step: 'Importing items', progress: mode === 'running' ? 37.5 : 100,
                counts: { items: 42 }, message: '<b>Original BC text</b>',
            }) };
        };
    });
    await page.addScriptTag({ path: path.join(root, 'public/js/business-central-sync.js') });
    await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));
    assert.deepEqual(errors, []);
    return { page, errors };
}

test('standalone sync shows progress, prevents duplicate clicks, and resumes after closing on mobile', async () => {
    const browser = await puppeteer.launch({ headless: true, args: ['--no-sandbox'] });
    try {
        const { page, errors } = await setup(browser);
        await page.setViewport({ width: 375, height: 812 });
        await page.evaluate(() => {
            const button = document.getElementById('bc-sync-launch');
            button.dispatchEvent(new MouseEvent('click'));
            button.dispatchEvent(new MouseEvent('click'));
        });
        await page.waitForFunction(() => document.getElementById('bc-user-sync-progress').getAttribute('aria-valuenow') === '37.5');
        assert.equal(await page.$eval('#bc-user-sync-progress', element => element.style.width), '37.5%');
        assert.equal(await page.$eval('#bc-user-sync-progress', element => element.textContent), '38%');
        assert.equal(await page.$eval('#bc-user-sync-counts', element => element.textContent), 'Items: 42');
        assert.equal(await page.$eval('#bc-user-sync-message', element => element.textContent), '<b>Original BC text</b>');
        assert.equal(await page.$('#bc-user-sync-message b'), null);
        let requests = await page.evaluate(() => window.requests);
        assert.equal(requests.filter(request => request.method === 'POST').length, 1);
        assert.equal(requests[0].headers['X-CSRF-TOKEN'], 'test-token');
        assert.equal(requests[0].body, undefined);
        assert.equal(await page.$('#business-central-modal'), null);
        assert.ok(await page.$eval('#bc-user-sync-modal .modal-body', element =>
            element.getBoundingClientRect().width <= window.innerWidth && element.style.overflowY === 'auto'));
        await page.evaluate(() => $('#bc-user-sync-modal').modal('hide'));
        await page.waitForFunction(() => !document.getElementById('bc-sync-launch').disabled);
        const count = await page.evaluate(() => requests.length);
        await new Promise(resolve => setTimeout(resolve, 2700));
        assert.equal(await page.evaluate(() => requests.length), count);
        await page.click('#bc-sync-launch');
        await page.waitForFunction(() => requests.filter(request => request.method === 'POST').length === 2);
        await page.evaluate(() => { window.mode = 'succeeded'; });
        await page.waitForFunction(() => document.getElementById('bc-user-sync-step').textContent === 'Complete');
        assert.equal(await page.$eval('#bc-user-sync-progress', element => element.getAttribute('aria-valuenow')), '100');
        assert.equal(await page.$eval('#bc-sync-launch', element => element.disabled), false);
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
});

test('startup, status, network, invalid data and stalled runs report errors and allow retry', async () => {
    const browser = await puppeteer.launch({ headless: true, args: ['--no-sandbox'] });
    try {
        const { page, errors } = await setup(browser);
        for (const [mode, expected] of [
            ['startFailure', 'Worker unavailable'], ['statusFailure', '<Field> BC error\nOriginal text'],
            ['networkFailure', 'Network unavailable'], ['invalid', 'Invalid status'], ['stalled', 'No progress reported'],
            ['startTimeout', 'Start unconfirmed; may still be running'], ['statusTimeout', 'Request failed'],
        ]) {
            await page.evaluate(mode => { window.mode = mode; Date.now = realNow; }, mode);
            await page.evaluate(() => document.getElementById('bc-sync-launch').click());
            await page.waitForFunction(expected => document.getElementById('bc-user-sync-message').textContent === expected, {}, expected);
            assert.equal(await page.$eval('#bc-sync-launch', element => element.disabled), false);
            assert.equal(await page.$eval('#bc-user-sync-step', element => element.textContent), 'Failed');
        }
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
});

test('warnings, failures and skipped jobs preserve terminal outcomes without endless polling', async () => {
    const browser = await puppeteer.launch({ headless: true, args: ['--no-sandbox'] });
    try {
        const { page, errors } = await setup(browser);
        for (const [mode, expected] of [['warning', 'Warning'], ['failed', 'Failed'], ['skipped', 'Skipped']]) {
            await page.evaluate(mode => { window.mode = mode; }, mode);
            await page.evaluate(() => document.getElementById('bc-sync-launch').click());
            await page.waitForFunction(expected => document.getElementById('bc-user-sync-step').textContent === expected, {}, expected);
            assert.equal(await page.$eval('#bc-sync-launch', element => element.disabled), false);
            assert.equal(await page.$eval('#bc-user-sync-message', element => element.textContent), '<b>Original BC text</b>');
        }
        const count = await page.evaluate(() => requests.length);
        await new Promise(resolve => setTimeout(resolve, 2700));
        assert.equal(await page.evaluate(() => requests.length), count);
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
});
