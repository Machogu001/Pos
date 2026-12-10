const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');
const template = fs.readFileSync(path.join(root, 'resources/views/business/partials/pos_mpesa_settings_modal.blade.php'), 'utf8');
const start = template.indexOf('            function updateC2bSetupType() {');
const end = template.indexOf("            $(document).on('change', '#pos_mpesa_shortcode_type", start);
assert.ok(start >= 0 && end > start);
const switchSource = template.slice(start, end).replaceAll('@json($defaultC2bType)', '"till"');

test('POS M-Pesa settings switch PayBill and Till fields without losing values', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200, contentType: 'text/html', body: '<html><body></body></html>',
        }));
        await page.goto('http://pos-test.local/');
        await page.setContent(`<form id="pos_mpesa_settings_modal">
            <input id="pos_mpesa_enabled" type="checkbox" checked>
            <select id="pos_mpesa_shortcode_type"><option value="paybill">PayBill</option><option value="till">Till</option></select>
            <div id="pos_mpesa_till_stores"><input name="store_numbers[1]" value="12345"></div>
            <div id="pos_mpesa_paybill_children"><input name="child_paybills[1]" value="600123"></div>
            <p id="pos_mpesa_c2b_default_notice"></p>
            <div class="c2b-paybill-setup"><input name="c2b_paybill_numbers[1]" value="55555"></div>
            <div class="c2b-till-setup"><input name="c2b_till_numbers[1]" value="77777"></div>
            <button type="button" class="register-c2b-callbacks" data-setup-available="1"></button>
            <button type="button" class="register-c2b-callbacks unavailable" data-setup-available="0"></button>
        </form>`);
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.addScriptTag({ content: switchSource + "\n$(document).on('change', '#pos_mpesa_shortcode_type, #pos_mpesa_enabled', updateC2bSetupType); updateC2bSetupType();" });

        const display = selector => page.$eval(selector, element => getComputedStyle(element).display);
        assert.deepEqual(errors, []);
        assert.equal(await page.$eval('#pos_mpesa_shortcode_type', element => element.value), 'paybill');
        assert.equal(await display('#pos_mpesa_till_stores'), 'none');
        assert.notEqual(await display('#pos_mpesa_paybill_children'), 'none');
        assert.notEqual(await display('.c2b-paybill-setup'), 'none');
        assert.equal(await display('.c2b-till-setup'), 'none');

        await page.select('#pos_mpesa_shortcode_type', 'till');
        assert.notEqual(await display('#pos_mpesa_till_stores'), 'none');
        assert.equal(await display('#pos_mpesa_paybill_children'), 'none');
        assert.equal(await display('.c2b-paybill-setup'), 'none');
        assert.notEqual(await display('.c2b-till-setup'), 'none');
        await page.select('#pos_mpesa_shortcode_type', 'paybill');
        assert.equal(await page.$eval('[name="store_numbers[1]"]', input => input.value), '12345');
        assert.equal(await page.$eval('[name="child_paybills[1]"]', input => input.value), '600123');
        assert.match(await page.$eval('form', form => $(form).serialize()), /child_paybills%5B1%5D=600123/);
        assert.equal(await page.$eval('[name="c2b_till_numbers[1]"]', input => input.value), '77777');
        assert.match(await page.$eval('form', form => $(form).serialize()), /c2b_till_numbers%5B1%5D=77777/);

        await page.click('#pos_mpesa_enabled');
        assert.notEqual(await display('#pos_mpesa_c2b_default_notice'), 'none');
        assert.notEqual(await display('.c2b-paybill-setup'), 'none');
        assert.equal(await display('.c2b-till-setup'), 'none');
        assert.equal(await page.$eval('.register-c2b-callbacks', button => button.disabled), true);
        await page.select('#pos_mpesa_shortcode_type', 'till');
        assert.equal(await display('.c2b-paybill-setup'), 'none');
        assert.notEqual(await display('.c2b-till-setup'), 'none');
        assert.equal(await page.$eval('.register-c2b-callbacks', button => button.disabled), false);
        assert.equal(await page.$eval('.unavailable', button => button.disabled), true);
        await page.evaluate(() => {
            $('.register-c2b-callbacks').first().data('registering', true);
            updateC2bSetupType();
        });
        assert.equal(await page.$eval('.register-c2b-callbacks', button => button.disabled), true);
        await page.evaluate(() => $('.register-c2b-callbacks').first().data('registering', false));
        await page.select('#pos_mpesa_shortcode_type', 'paybill');
        await page.click('#pos_mpesa_enabled');
        assert.equal(await display('#pos_mpesa_c2b_default_notice'), 'none');
        assert.notEqual(await display('.c2b-paybill-setup'), 'none');
        assert.equal(await page.$eval('.register-c2b-callbacks', button => button.disabled), false);
    } finally {
        await browser.close();
    }
});

test('default PayBill permits registration only when its fields are selected', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200, contentType: 'text/html', body: '<html><body></body></html>',
        }));
        await page.goto('http://pos-test.local/');
        await page.setContent(`<input id="pos_mpesa_enabled" type="checkbox">
            <select id="pos_mpesa_shortcode_type"><option value="paybill">PayBill</option><option value="till" selected>Till</option></select>
            <div id="pos_mpesa_till_stores"></div><p id="pos_mpesa_c2b_default_notice"></p>
            <div class="c2b-paybill-setup"></div><div class="c2b-till-setup"></div>
            <button type="button" class="register-c2b-callbacks" data-setup-available="1"></button>`);
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.addScriptTag({ content: template.slice(start, end).replaceAll('@json($defaultC2bType)', '"paybill"')
            + "\n$(document).on('change', '#pos_mpesa_shortcode_type, #pos_mpesa_enabled', updateC2bSetupType); updateC2bSetupType();" });
        assert.equal(await page.$eval('.register-c2b-callbacks', button => button.disabled), true);
        await page.select('#pos_mpesa_shortcode_type', 'paybill');
        assert.equal(await page.$eval('.register-c2b-callbacks', button => button.disabled), false);
        assert.notEqual(await page.$eval('.c2b-paybill-setup', element => getComputedStyle(element).display), 'none');
        assert.equal(await page.$eval('.c2b-till-setup', element => getComputedStyle(element).display), 'none');
    } finally {
        await browser.close();
    }
});
