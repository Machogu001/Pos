const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const publicJs = path.resolve(__dirname, '../../public/js');
const posSource = fs.readFileSync(path.join(publicJs, 'pos.js'), 'utf8');
const source = posSource.split('function posPreparePaymentRow')[0];
const productRowSource = 'function pos_product_row' +
    posSource.split('function pos_product_row')[1].split('//Update values for each row')[0];

async function preparePage(browser) {
    const page = await browser.newPage();
    await page.setRequestInterception(true);
    page.on('request', request => request.respond({
        status: 200, contentType: 'text/html',
        body: '<form id="sale"><input class="bc-submission-token" data-storage-key="test-sale-key"></form>',
    }));
    await page.goto('http://localhost/bc-sale-test');
    await page.addScriptTag({ path: path.join(publicJs, 'vendor.js') });
    await page.evaluate(() => { window.toastr = { error: message => { throw new Error(message); } }; });
    await page.addScriptTag({ content: source });
    return page;
}

test('one durable sale identity survives reload and stale tabs cannot post it as a new sale', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const [first, second] = await Promise.all([preparePage(browser), preparePage(browser)]);
        const identities = await Promise.all([first, second].map(page => page.evaluate(async () => {
            const ready = await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return { ready, token: document.querySelector('.bc-submission-token').value };
        })));
        assert.equal(identities[0].ready, true);
        assert.match(identities[0].token, /^[0-9a-f]{32}$/);
        assert.equal(identities[0].token, identities[1].token);

        await first.reload();
        await first.addScriptTag({ path: path.join(publicJs, 'vendor.js') });
        await first.addScriptTag({ content: source });
        const recovered = await first.evaluate(async () => {
            await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return document.querySelector('.bc-submission-token').value;
        });
        assert.equal(recovered, identities[0].token);

        await first.evaluate(() => bcForgetSaleSubmission(document.querySelector('#sale')));
        await first.waitForFunction(() => localStorage.getItem('test-sale-key') === null);
        const staleToken = await second.evaluate(async () => {
            await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return document.querySelector('.bc-submission-token').value;
        });
        assert.equal(staleToken, recovered);
        assert.equal(await first.evaluate(() => localStorage.getItem('test-sale-key')), null);
        const next = await first.evaluate(async () => {
            await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return document.querySelector('.bc-submission-token').value;
        });
        assert.notEqual(next, recovered);
        const staleTabToken = await second.evaluate(async () => {
            await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return document.querySelector('.bc-submission-token').value;
        });
        assert.equal(staleTabToken, recovered);
        await second.evaluate(() => bcForgetSaleSubmission(document.querySelector('#sale')));
        await second.waitForFunction(() => document.querySelector('.bc-submission-token').value === '');
        assert.equal(await first.evaluate(() => localStorage.getItem('test-sale-key')), next);
    } finally {
        await browser.close();
    }
});

test('adding the first item reserves the identity later used for posting', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await preparePage(browser);
        await page.evaluate(() => {
            $('#sale').append('<input id="product_row_count" value="0"><input id="location_id" value="1">' +
                '<table id="pos_table"><tbody></tbody></table><div class="pos_product_div"></div>');
            $.ajax = options => options.success({
                success: true, html_content: '<tr class="product_row"><td></td></tr>', enable_sr_no: '0',
            });

            window.pos_each_row = () => {};
            window.posSupervisorRememberQuantity = () => {};
            window.pos_total_row = () => {};
            window.__read_number = () => 0;
            window.__getUnitMultiplier = () => 1;
            window.round_row_to_iraqi_dinnar = () => {};
            window.__currency_convert_recursively = () => {};
        });
        await page.addScriptTag({ content: productRowSource });
        await page.evaluate(() => pos_product_row(42));
        await page.waitForFunction(() => document.querySelector('.bc-submission-token').value !== '');
        const firstToken = await page.$eval('.bc-submission-token', input => input.value);
        assert.match(firstToken, /^[0-9a-f]{32}$/);
        assert.equal(await page.evaluate(() => localStorage.getItem('test-sale-key')), firstToken);
        await page.evaluate(() => pos_product_row(43));
        const postingToken = await page.evaluate(async () => {
            await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return document.querySelector('.bc-submission-token').value;
        });
        assert.equal(postingToken, firstToken);
    } finally {
        await browser.close();
    }
});

test('a held sale can be left intact while starting a different sale', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const [first, stale] = await Promise.all([preparePage(browser), preparePage(browser)]);
        const original = await first.evaluate(async () => {
            const form = document.querySelector('#sale');
            await bcPrepareSaleSubmission(form);
            return form.querySelector('input').value;
        });
        await stale.evaluate(() => bcPrepareSaleSubmission(document.querySelector('#sale')));
        await first.evaluate(() => {
            $('#sale').attr('id', 'add_pos_sell_form');
            $.fn.modal = function() { return this; };
            window.confirm = () => true;
            window.reset_pos_form = () => { window.saleReset = true; };
            bcShowHeldSaleActions(document.querySelector('#add_pos_sell_form'));
            $('#bc-held-sale-warning button').trigger('click');
        });
        await first.waitForFunction(() => window.saleReset === true);
        assert.equal(await first.evaluate(() => localStorage.getItem('test-sale-key')), null);
        assert.equal(await stale.$eval('input', input => input.value), original);
        const next = await first.evaluate(async () => {
            const form = document.querySelector('#add_pos_sell_form');
            await bcPrepareSaleSubmission(form);
            return form.querySelector('input').value;
        });
        assert.notEqual(next, original);
        assert.equal(await stale.$eval('input', input => input.value), original);
    } finally {
        await browser.close();
    }
});

test('starting a new sale does not overwrite another tab’s newer identity', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await preparePage(browser);
        const result = await page.evaluate(async () => {
            const form = document.querySelector('#sale');
            await bcPrepareSaleSubmission(form);
            const original = form.querySelector('input').value;
            localStorage.setItem('test-sale-key', 'newer-identity');
            window.toastr.error = message => { window.identityError = message; };
            const cleared = await bcForgetSaleSubmission(form, true);
            return { cleared, original, input: form.querySelector('input').value,
                stored: localStorage.getItem('test-sale-key'), error: window.identityError };
        });
        assert.equal(result.cleared, false);
        assert.equal(result.input, result.original);
        assert.equal(result.stored, 'newer-identity');
        assert.match(result.error, /other tab/i);
    } finally {
        await browser.close();
    }
});
