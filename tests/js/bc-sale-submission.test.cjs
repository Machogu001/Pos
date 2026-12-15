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
const cleanupSource = fs.readFileSync(path.resolve(__dirname,
    '../../resources/views/layouts/partials/bc_submission_cleanup.blade.php'), 'utf8')
    .replace(/<\/?script>/g, '')
    .replace("@json('bc_sale_submission_'.session('user.business_id').'_'.session('user.id'))", "'test-sale-key'");

async function preparePage(browser) {
    const page = await browser.newPage();
    await page.setRequestInterception(true);
    page.on('request', request => request.respond({
        status: 200, contentType: 'text/html',
        body: '<form id="sale"><input class="bc-submission-token" data-storage-key="test-sale-key"></form>',
    }));
    await page.goto('http://localhost/bc-sale-test');
    await page.addScriptTag({ path: path.join(publicJs, 'vendor.js') });
    await page.evaluate(() => {
        window.toastr = { error: message => { throw new Error(message); } };
        window.confirmAction = message => Promise.resolve(window.confirm(message));
    });
    await page.addScriptTag({ content: source });
    return page;
}

async function copiedPage(browser, original) {
    const target = browser.waitForTarget(candidate => candidate.opener() === original.target());
    await original.evaluate(() => window.open('', '_blank'));
    const page = await (await target).page();
    await page.setRequestInterception(true);
    page.on('request', request => request.respond({
        status: 200, contentType: 'text/html',
        body: '<form id="sale"><input class="bc-submission-token" data-storage-key="test-sale-key"></form>',
    }));
    await page.goto('http://localhost/bc-sale-test');
    await page.addScriptTag({ path: path.join(publicJs, 'vendor.js') });
    await page.evaluate(() => {
        window.toastr = { error: message => { throw new Error(message); } };
        window.confirmAction = message => Promise.resolve(window.confirm(message));
    });
    await page.addScriptTag({ content: source });
    return page;
}

test('independent tabs use different identities; a copied tab and refresh retain the original', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const [first, second] = await Promise.all([preparePage(browser), preparePage(browser)]);
        const identities = await Promise.all([first, second].map(page => page.evaluate(async () => {
            const ready = await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return { ready, token: document.querySelector('.bc-submission-token').value };
        })));
        assert.equal(identities[0].ready, true);
        assert.match(identities[0].token, /^[0-9a-f]{32}$/);
        assert.notEqual(identities[0].token, identities[1].token);

        const duplicate = await copiedPage(browser, first);
        const copied = await duplicate.evaluate(async () => {
            await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return document.querySelector('.bc-submission-token').value;
        });
        assert.equal(copied, identities[0].token);

        await first.reload();
        await first.addScriptTag({ path: path.join(publicJs, 'vendor.js') });
        await first.addScriptTag({ content: source });
        const recovered = await first.evaluate(async () => {
            await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return document.querySelector('.bc-submission-token').value;
        });
        assert.equal(recovered, identities[0].token);

        await first.evaluate(() => bcForgetSaleSubmission(document.querySelector('#sale')));
        assert.equal(await first.evaluate(() => sessionStorage.getItem('test-sale-key')), null);
        const staleToken = await duplicate.evaluate(async () => {
            await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return document.querySelector('.bc-submission-token').value;
        });
        assert.equal(staleToken, recovered);
        const next = await first.evaluate(async () => {
            await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return document.querySelector('.bc-submission-token').value;
        });
        assert.notEqual(next, recovered);
        const staleTabToken = await duplicate.evaluate(async () => {
            await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return document.querySelector('.bc-submission-token').value;
        });
        assert.equal(staleTabToken, recovered);
        await duplicate.evaluate(() => bcForgetSaleSubmission(document.querySelector('#sale')));
        assert.equal(await first.evaluate(() => sessionStorage.getItem('test-sale-key')), next);
        assert.equal(await second.evaluate(() => sessionStorage.getItem('test-sale-key')), identities[1].token);
    } finally {
        await browser.close();
    }
});

test('POS and Add Sale warn as a below-cost item is added, with net prices and selected units', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        for (const direct of [false, true]) {
            const page = await preparePage(browser);
            await page.addScriptTag({ content: 'function posUpdatePurchaseCostWarnings' +
                posSource.split('function posUpdatePurchaseCostWarnings')[1].split('function pos_total_row')[0] });
            await page.addScriptTag({ content: 'function calculate_discounted_unit_price' +
                posSource.split('function calculate_discounted_unit_price')[1].split('function get_unit_price_from_discounted_unit_price')[0] });
            await page.addScriptTag({ content: 'function pos_total_row' +
                posSource.split('function pos_total_row')[1].split('function get_subtotal')[0] });
            await page.evaluate(direct => {
                $('#sale').append('<input id="product_row_count" value="0"><input id="location_id" value="1">' +
                    '<input name="is_direct_sale" value="' + (direct ? '1' : '0') + '">' +
                    '<table id="pos_table"><tbody></tbody></table><div class="pos_product_div"></div>');
                $.ajax = options => options.success({
                    success: true, enable_sr_no: '0',
                    html_content: `<tr class="product_row" data-purchase-cost="19.1361"><td>
                        <div class="pos-purchase-cost-warning" hidden data-message="Below purchase cost :cost"></div>
                        <input class="pos_unit_price" value="19.13"><input class="pos_unit_price_inc_tax" value="22.19">
                        <input class="pos_line_total" value="22.19"><input class="pos_quantity" value="1">
                        <input class="row_discount_amount" value="0">
                        <select class="row_discount_type"><option value="percentage">%</option><option value="fixed">Fixed</option></select>
                        <select class="sub_unit"><option data-multiplier="1" value="each">Each</option>
                        <option data-multiplier="10" value="pack">Pack</option></select>
                        </td></tr>`,
                });
                window.pos_each_row = () => {};
                window.posSupervisorRememberQuantity = () => {};
                window.__read_number = input => Number(input.val()) || 0;
                window.__getUnitMultiplier = row => Number(row.find('.sub_unit :selected').data('multiplier'));
                window.__currency_trans_from_en = value => String(value);
                window.__number_f = value => String(value);
                window.__substract_percent = (value, percent) => value * (1 - percent / 100);
                window.bcRecalculateVatRows = () => false;
                window.get_subtotal = () => 0;
                window.calculate_billing_details = () => {};
                window.round_row_to_iraqi_dinnar = () => {};
                window.__currency_convert_recursively = () => {};
            }, direct);
            await page.addScriptTag({ content: productRowSource });
            await page.evaluate(() => pos_product_row(42));
            const states = await page.evaluate(() => {
                const row = $('#pos_table tbody tr');
                const warning = row.find('.pos-purchase-cost-warning');
                const states = [!warning.prop('hidden')];
                row.find('.pos_unit_price').val('19.1361');
                pos_total_row();
                states.push(!warning.prop('hidden'));
                row.find('.sub_unit').val('pack');
                row.find('.pos_unit_price').val('191.361');
                pos_total_row();
                states.push(!warning.prop('hidden'));
                row.find('.row_discount_amount').val('1');
                pos_total_row();
                states.push(!warning.prop('hidden'));
                states.push(warning.text());
                row.find('.row_discount_type').val('fixed');
                row.find('.row_discount_amount').val('0');
                pos_total_row();
                states.push(!warning.prop('hidden'));
                return states;
            });
            assert.deepEqual(states.slice(0, 4), [true, false, false, true]);
            assert.match(states[4], /191\.361/);
            assert.equal(states[5], false);
            await page.close();
        }
    } finally {
        await browser.close();
    }
});

test('Add Sale preserves editable lines and its reference after rejection and can retry after removal', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await preparePage(browser);
        await page.evaluate(async () => {
            window.toastr.error = () => {};
            $('#sale .bc-submission-token').attr('name', 'bc_submission_token');
            $('#sale').attr('action', '/post-sale').append(`
                <input name="contact_id" value="6">
                <table id="pos_table"><tbody>
                <tr id="bad"><td><input name="products[0][product_id]" value="BAD"></td></tr>
                <tr><td><input name="products[1][product_id]" value="GOOD"></td></tr>
                </tbody></table><button id="submit-sell">Post</button><button id="save-and-print">Print</button>`);
            await bcPrepareSaleSubmission($('#sale'));
            $.ajax = options => {
                const attempts = JSON.parse(sessionStorage.getItem('attempts') || '[]');
                attempts.push(Array.from(options.data.entries()));
                sessionStorage.setItem('attempts', JSON.stringify(attempts));
                options.success(attempts.length === 1
                    ? { success: 0, integration: 'business_central', bc_submission_held: false, msg: 'Item BAD: price below cost.' }
                    : { redirect_url: '/sale-saved' });
            };
            bcSubmitDirectSale($('#sale'));
        });
        assert.equal(await page.$eval('#direct-sale-error', el => el.textContent), 'Item BAD: price below cost.');
        assert.equal(await page.$eval('#submit-sell', el => el.disabled), false);
        assert.equal(await page.$eval('[name="contact_id"]', el => el.value), '6');
        assert.equal(await page.$$('#pos_table tr').then(rows => rows.length), 2);
        await Promise.all([
            page.waitForNavigation(),
            page.evaluate(() => {
                $('#bad').remove();
                bcSubmitDirectSale($('#sale'));
            }),
        ]);
        assert.ok(page.url().endsWith('/sale-saved'));
        const attempts = await page.evaluate(() => JSON.parse(sessionStorage.getItem('attempts')));
        const first = Object.fromEntries(attempts[0]);
        const second = Object.fromEntries(attempts[1]);
        assert.equal(first.bc_submission_token, second.bc_submission_token);
        assert.equal(second['products[0][product_id]'], undefined);
        assert.equal(second['products[1][product_id]'], 'GOOD');
    } finally {
        await browser.close();
    }
});

test('Add Sale cannot resubmit a held or unconfirmed posting outcome', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        for (const outcome of ['held', 'lost-response']) {
            const page = await preparePage(browser);
            await page.evaluate(outcome => {
                window.toastr.error = () => {};
                $('#sale').append('<input name="product" value="UNCHANGED"><button id="submit-sell">Post</button>');
                $.ajax = options => outcome === 'held'
                    ? options.success({ success: 0, bc_submission_held: true, msg: 'This reference needs review.' })
                    : options.error({ status: 0 });
                bcSubmitDirectSale($('#sale'));
            }, outcome);
            assert.equal(await page.$eval('#submit-sell', el => el.disabled), true);
            assert.equal(await page.evaluate(() => $('#sale').data('bc-submitting')), true);
            assert.equal(await page.$eval('[name="product"]', el => el.value), 'UNCHANGED');
            await page.close();
        }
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
        assert.equal(await page.evaluate(() => sessionStorage.getItem('test-sale-key')), firstToken);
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
        const first = await preparePage(browser);
        const original = await first.evaluate(async () => {
            const form = document.querySelector('#sale');
            await bcPrepareSaleSubmission(form);
            return form.querySelector('input').value;
        });
        const stale = await copiedPage(browser, first);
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
        assert.equal(await first.evaluate(() => sessionStorage.getItem('test-sale-key')), null);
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

test('a mismatched saved identity is not overwritten or cleared', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await preparePage(browser);
        const result = await page.evaluate(async () => {
            const form = document.querySelector('#sale');
            await bcPrepareSaleSubmission(form);
            const original = form.querySelector('input').value;
            sessionStorage.setItem('test-sale-key', 'newer-identity');
            window.toastr.error = message => { window.identityError = message; };
            const ready = await bcPrepareSaleSubmission(form);
            const cleared = await bcForgetSaleSubmission(form, true);
            return { ready, cleared, original, input: form.querySelector('input').value,
                stored: sessionStorage.getItem('test-sale-key'), error: window.identityError };
        });

        assert.equal(result.ready, false);
        assert.equal(result.cleared, false);
        assert.equal(result.input, result.original);
        assert.equal(result.stored, 'newer-identity');
        assert.match(result.error, /saved sale/i);
    } finally {
        await browser.close();
    }
});

test('direct sale completion clears only the redirected tab and restores its original fragment', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const [first, second] = await Promise.all([preparePage(browser), preparePage(browser)]);
        const original = await first.evaluate(async () => {
            await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return document.querySelector('input').value;
        });
        const other = await second.evaluate(async () => {
            await bcPrepareSaleSubmission(document.querySelector('#sale'));
            return document.querySelector('input').value;
        });
        const duplicate = await copiedPage(browser, first);
        await first.evaluate(token => { location.hash = '#bc-sale-completed=' + token + '&return=previous'; }, original);
        await first.addScriptTag({ content: cleanupSource });
        assert.equal(await first.evaluate(() => sessionStorage.getItem('test-sale-key')), null);
        assert.equal(await first.evaluate(() => location.hash), '#previous');
        assert.equal(await second.evaluate(() => sessionStorage.getItem('test-sale-key')), other);
        assert.equal(await duplicate.evaluate(() => sessionStorage.getItem('test-sale-key')), original);
        await second.evaluate(token => { location.hash = '#bc-sale-completed=' + token; }, original);
        await second.addScriptTag({ content: cleanupSource });
        assert.equal(await second.evaluate(() => sessionStorage.getItem('test-sale-key')), other);
    } finally {
        await browser.close();
    }
});

test('unavailable session storage prevents submitting a guarded sale', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await preparePage(browser);
        const result = await page.evaluate(async () => {
            window.toastr.error = message => { window.identityError = message; };
            Object.defineProperty(window, 'sessionStorage', { get() { throw new Error('Storage disabled'); } });
            return { ready: await bcPrepareSaleSubmission(document.querySelector('#sale')),
                token: document.querySelector('input').value, error: window.identityError };
        });
        assert.equal(result.ready, false);
        assert.equal(result.token, '');
        assert.match(result.error, /browser storage/i);
    } finally {
        await browser.close();
    }
});
