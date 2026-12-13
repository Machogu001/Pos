const assert = require('node:assert/strict');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const publicDir = path.resolve(__dirname, '../../public');
const devices = [
    { name: 'Windows touchscreen', userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36' },
    { name: 'Android phone', userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36' },
    { name: 'iPad', userAgent: 'Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1' },
];

for (const device of devices) {
    test(`checkboxes respond to touch on ${device.name}`, async () => {
        const browser = await puppeteer.launch({ headless: true });
        try {
            const page = await browser.newPage();
            await page.setUserAgent(device.userAgent);
            await page.setViewport({ width: 800, height: 800, hasTouch: true, isMobile: true });
            await page.setRequestInterception(true);
            page.on('request', request => request.respond({
                status: 200, contentType: 'text/html', body: '<html><body></body></html>',
            }));
            await page.goto('http://pos-test.local/');
            await page.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">
                <label id="check-label"><input type="checkbox" class="input-icheck" id="check"> Toggle setting</label>
                <label id="disabled-label"><input type="checkbox" class="input-icheck" id="disabled" disabled> Disabled</label>
                <label id="native-label"><input type="checkbox" id="native"> Native checkbox</label><br>
                <input type="checkbox" class="input-icheck" id="external"><label id="external-label" for="external">Separate label</label><br>
                <label><input type="radio" name="choice" id="radio-a" class="input-icheck" checked> First</label>
                <label><input type="radio" name="choice" id="radio-b" class="input-icheck"> Second</label>
                <div id="dynamic"></div>`);
            await page.addStyleTag({ path: path.join(publicDir, 'css/tailwind/app.css') });
            await page.addStyleTag({ path: path.join(publicDir, 'css/vendor.css') });
            await page.addStyleTag({ path: path.join(publicDir, 'css/app.css') });
            await page.addScriptTag({ path: path.join(publicDir, 'js/vendor.js') });
            await page.addScriptTag({ path: path.join(publicDir, 'js/functions.js') });
            await page.evaluate(() => {
                $('input.input-icheck').iCheck({ checkboxClass: 'icheckbox_square-blue', radioClass: 'iradio_square-blue' });
                window.changes = [];
                $('#check').on('ifChecked ifUnchecked', event => changes.push(event.type));
            });

            await page.tap('#check-label .iCheck-helper');
            assert.equal(await page.$eval('#check', input => input.checked), true);
            await page.tap('#check-label .iCheck-helper');
            assert.equal(await page.$eval('#check', input => input.checked), false);
            await page.tap('#check-label');
            assert.equal(await page.$eval('#check', input => input.checked), true);
            assert.deepEqual(await page.evaluate(() => changes), ['ifChecked', 'ifUnchecked', 'ifChecked']);
            await page.tap('#disabled-label .iCheck-helper');
            assert.equal(await page.$eval('#disabled', input => input.checked), false);
            await page.tap('#native');
            assert.equal(await page.$eval('#native', input => input.checked), true);
            await page.tap('#external-label');
            assert.equal(await page.$eval('#external', input => input.checked), true);
            await page.tap('#radio-b + .iCheck-helper');
            assert.equal(await page.$eval('#radio-b', input => input.checked), true);
            assert.equal(await page.$eval('#radio-a', input => input.checked), false);

            await page.evaluate(() => {
                $('#dynamic').html('<label id="dynamic-label"><input type="checkbox" class="input-icheck" id="dynamic-check"> Dynamic</label>');
                $('#dynamic').iCheck({ checkboxClass: 'icheckbox_square-blue' });
                $('#dynamic-check').iCheck({ checkboxClass: 'icheckbox_square-blue' });
            });
            await page.tap('#dynamic-label .iCheck-helper');
            assert.equal(await page.$eval('#dynamic-check', input => input.checked), true);
            await page.click('#dynamic-label .iCheck-helper');
            assert.equal(await page.$eval('#dynamic-check', input => input.checked), false);
            await page.evaluate(() => $('#dynamic-check').iCheck('check'));
            assert.equal(await page.$eval('#dynamic-check', input => input.checked), true);
            if (device.name === 'Windows touchscreen') {
                await page.focus('#dynamic-check');
                await page.keyboard.press('Space');
                assert.equal(await page.$eval('#dynamic-check', input => input.checked), false);
            }
        } finally {
            await browser.close();
        }
    });
}
