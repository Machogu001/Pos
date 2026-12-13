const assert = require('node:assert/strict');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

test('POS clock advances from server time in the business timezone and catches up', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        const serverTime = Date.UTC(2026, 0, 1, 20, 59, 59);
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200, contentType: 'text/html', body: '<html><body></body></html>',
        }));
        await page.goto('http://pos-test.local/');
        await page.setContent(`<span class="curr_datetime" data-server-timestamp="${serverTime}">server time</span>`);
        await page.addScriptTag({ path: path.resolve(__dirname, '../../public/js/vendor.js') });
        await page.evaluate(() => {
            moment.tz.setDefault('Africa/Nairobi');
            window.moment_date_format = 'DD/MM/YYYY';
            window.moment_time_format = 'HH:mm:ss';
            window.deviceTime = Date.UTC(2030, 0, 1);
            Date.now = () => window.deviceTime;
            window.clockTimers = [];
            window.setInterval = (callback, delay) => window.clockTimers.push({ callback, delay });
        });
        await page.addScriptTag({ path: path.resolve(__dirname, '../../public/js/functions.js') });
        await page.waitForFunction(() => window.clockTimers.length > 0);

        assert.deepEqual(await page.evaluate(() => ({
            time: document.querySelector('.curr_datetime').textContent,
            intervals: window.clockTimers.map(timer => timer.delay),
        })), { time: '01/01/2026 23:59:59', intervals: [1000] });

        assert.equal(await page.evaluate(() => {
            window.deviceTime += 2000;
            window.clockTimers[0].callback();
            return document.querySelector('.curr_datetime').textContent;
        }), '02/01/2026 00:00:01');

        assert.equal(await page.evaluate(() => {
            window.deviceTime += 120000;
            document.dispatchEvent(new Event('visibilitychange'));
            return document.querySelector('.curr_datetime').textContent;
        }), '02/01/2026 00:02:01');
    } finally {
        await browser.close();
    }
});
