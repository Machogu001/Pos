const assert = require('node:assert/strict');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const publicJs = path.resolve(__dirname, '../../public/js');

async function setup(browser, inline = false, customer = false) {
    const page = await browser.newPage();
    await page.goto(pathToFileURL(path.join(publicJs, 'pos.js')).href);
    await page.setContent(`<html><head><meta name="csrf-token" content="test"></head><body>
        <form>${customer ? '<select id="customer_id"><option value="1">Local</option><option value="2">Foreign</option></select>' : ''}<input type="hidden" id="location_id" value="1">
        <input type="hidden" id="bc_barcode_scan_enabled">
        <input type="hidden" id="item_addition_method" value="0">
        <input type="hidden" id="product_row_count" value="0">
        <input id="search_product">${inline ? '<input id="bc_inline_product_search">' : ''}<button type="button" id="pos-cancel"></button></form>
        <div class="pos_product_div"><table id="pos_table"><tbody></tbody></table></div></body></html>`);
    await page.addScriptTag({ path: path.join(publicJs, 'vendor.js') });
    await page.evaluate(() => {
        window.__currency_trans_from_en = value => String(value || 0);
        window.LANG = { out_of_stock: 'out of stock' };
        window.errors = [];
        window.alerts = [];
        window.toasts = [];
        window.warningSounds = 0;
        window.toastr = { error: message => window.errors.push(message) };
        window.showToast = (type, message) => window.toasts.push({ type, message });
        window.playWarning = () => window.warningSounds++;
        window.alert = message => window.alerts.push(message);
        window.moment_date_format = 'YYYY-MM-DD';
        window.moment_time_format = 'HH:mm';
    });
    await page.addScriptTag({ path: path.join(publicJs, 'pos-supervisor.js') });
    await page.addScriptTag({ path: path.join(publicJs, 'pos.js') });
    await page.waitForFunction(() => window.jQuery('#search_product').autocomplete('instance'));
    await page.evaluate(() => {
        window.__read_number = element => Number(element.val()) || 0;
        window.__write_number = (element, value) => element.val(value);
        window.pos_each_row = () => {};
        window.pos_total_row = () => {};
        window.round_row_to_iraqi_dinnar = () => {};
        window.__getUnitMultiplier = () => 1;
        window.__currency_convert_recursively = () => {};
        window.adjustComboQty = () => {};
        window.sell_form_validator = null;
        window.pos_form_validator = null;
        window.stock = 10;
        window.creates = 0;
        window.lookups = 0;
        window.jQuery.getJSON = () => {
            window.lookups++;
            const deferred = window.jQuery.Deferred();
            setTimeout(() => deferred.resolve({
                found: true,
                item: { name: 'BC item', variation_id: 42, enable_stock: 1, qty_available: window.stock },
            }), 100);
            return deferred.promise();
        };
        window.jQuery.ajax = options => {
            window.creates++;
            options.success({
                success: true,
                html_content: '<tr><td><input class="row_variation_id" value="42"><input class="enable_sr_no" value="0"><input class="pos_quantity" value="1"><input class="pos_unit_price_inc_tax" value="1"><input class="pos_line_total" value="1"><span class="pos_line_total_text"></span></td></tr>',
                enable_sr_no: '0',
            });
        };
    });
    return page;
}

async function scan(page, selector) {
    await page.focus(selector);
    await page.type(selector, '102026');
    await page.keyboard.press('Enter');
}

test('barcode scans increment one sale line and preserve ordinary selection', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await scan(page, '#search_product');
        await scan(page, '#search_product');
        await scan(page, '#search_product');
        await page.waitForFunction(() => window.lookups === 3 && window.jQuery('.pos_quantity').val() === '3');
        assert.deepEqual(await page.evaluate(() => ({
            rows: window.jQuery('#pos_table tbody tr').length,
            creates: window.creates,
            focus: document.activeElement.id,
            errors: window.errors,
        })), { rows: 1, creates: 1, focus: 'search_product', errors: [] });

        await page.evaluate(() => {
            window.jQuery.getJSON = () => {
                const deferred = window.jQuery.Deferred();
                setTimeout(() => deferred.resolve({ found: false }), 10);
                return deferred.promise();
            };
            const input = window.jQuery('#search_product');
            input.autocomplete('instance')._renderItem = (ul, item) => window.jQuery('<li>').text(item.label).appendTo(ul);
            input.autocomplete('option', {
                source: [{ label: 'manual item', value: 'manual item', variation_id: 42, enable_stock: 1, qty_available: 10 }],
                autoFocus: true,
            });
            input.val('manual').autocomplete('search', 'manual').focus();
        });
        await page.waitForFunction(() => window.jQuery('#search_product').autocomplete('instance').menu.active);
        await page.keyboard.press('Enter');
        await page.waitForFunction(() => window.jQuery('#pos_table tbody tr').length === 2);
        assert.equal(await page.$eval('.pos_quantity', element => element.value), '3');
        await page.close();

        const inlinePage = await setup(browser, true);
        await scan(inlinePage, '#bc_inline_product_search');
        await scan(inlinePage, '#bc_inline_product_search');
        await inlinePage.waitForFunction(() => window.jQuery('.pos_quantity').val() === '2');
        assert.equal(await inlinePage.evaluate(() => document.activeElement.id), 'bc_inline_product_search');
        await inlinePage.evaluate(() => { window.stock = 0; });
        await scan(inlinePage, '#bc_inline_product_search');
        await inlinePage.waitForFunction(() => window.toasts.length === 1);
        assert.deepEqual(await inlinePage.evaluate(() => ({
            quantity: window.jQuery('.pos_quantity').val(),
            alerts: window.alerts,
            toasts: window.toasts,
            warningSounds: window.warningSounds,
        })), { quantity: '2', alerts: [], toasts: [{ type: 'warning', message: 'out of stock' }], warningSounds: 1 });
        await inlinePage.evaluate(() => { window.stock = 10; });
        await scan(inlinePage, '#bc_inline_product_search');
        await inlinePage.evaluate(() => window.jQuery('#location_id').val('2'));
        await inlinePage.waitForFunction(() => window.errors.length === 1);
        assert.equal(await inlinePage.$eval('.pos_quantity', element => element.value), '2');
        assert.match(await inlinePage.evaluate(() => window.errors[0]), /Sale details changed/);
        await inlinePage.close();
    } finally {
        await browser.close();
    }
});

test('out-of-stock product selections show a toast and do not add a sale line', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser, true);
        for (const selector of ['#search_product', '#bc_inline_product_search']) {
            await page.evaluate(input => {
                window.jQuery(input).autocomplete('instance')._trigger('select', null, {
                    item: { variation_id: 42, enable_stock: 1, qty_available: 0 },
                });

            }, selector);
        }
        assert.deepEqual(await page.evaluate(() => ({
            rows: window.jQuery('#pos_table tbody tr').length,
            alerts: window.alerts,
            toasts: window.toasts,
            warningSounds: window.warningSounds,
        })), {
            rows: 0,
            alerts: [],
            toasts: [
                { type: 'warning', message: 'out of stock' },
                { type: 'warning', message: 'out of stock' },
            ],
            warningSounds: 2,
        });
    } finally {
        await browser.close();
    }
});

test('changing customer cannot leave BC VAT lines priced for a different customer', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser, false, true);
        await page.waitForFunction(() => window.jQuery('#customer_id').data('select2'));
        const result = await page.evaluate(() => {
            const $ = window.jQuery;
            $('#pos_table tbody').append('<tr class="product_row" data-bc-vat-customer="1"><td>VAT16</td></tr>');
            const change = $.Event('select2:selecting', { params: { args: { data: { id: '2' } } } });
            $('#customer_id').trigger(change);
            const same = $.Event('select2:selecting', { params: { args: { data: { id: '1' } } } });
            $('#customer_id').trigger(same);
            const rowsPreserved = $('.product_row').length;
            $('.product_row').remove();
            const empty = $.Event('select2:selecting', { params: { args: { data: { id: '2' } } } });
            $('#customer_id').trigger(empty);
            return { blocked: change.isDefaultPrevented(), sameBlocked: same.isDefaultPrevented(), emptyBlocked: empty.isDefaultPrevented(), rowsPreserved, errors: window.errors };
        });
        assert.equal(result.blocked, true);
        assert.equal(result.sameBlocked, false);
        assert.equal(result.emptyBlocked, false);
        assert.equal(result.rowsPreserved, 1);
        assert.match(result.errors[0], /BC VAT/);
    } finally {
        await browser.close();
    }
});

test('POS line removal and cancellation require supervisor approval', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.addScriptTag({ path: path.join(publicJs, 'sweetalert2.min.js') });
        await page.evaluate(() => {
            window.pos_form_obj = window.jQuery('form');
            window.pos_total_row = () => {};
            window.resetCount = 0;
            window.reset_pos_form = () => window.resetCount++;
            window.requests = [];
            window.jQuery('form').append('<div id="pos_supervisor_approval" data-url="/approval" data-transaction-id="7" data-title="Supervisor" data-password="Password or PIN" data-invalid="Invalid" data-unavailable="Unavailable"></div>');
            window.jQuery('#pos_table tbody').append('<tr class="product_row"><td><input name="products[0][transaction_sell_lines_id]" value="42"><i class="pos_remove_row">remove</i></td></tr>');
            window.jQuery.ajax = options => {
                window.requests.push({ ...options.data, password: '[redacted]' });
                const deferred = window.jQuery.Deferred();
                if (options.data.password === 'correct') {
                    deferred.resolve({ success: true, token: 'approved-token' });
                } else {
                    deferred.reject({ responseJSON: { message: 'Invalid' } });
                }
                return deferred.promise();
            };
        });

        await page.click('.pos_remove_row');
        await page.type('#pos-supervisor-password', 'wrong');
        await page.keyboard.press('Enter');
        await page.waitForSelector('.swal2-validation-message', { visible: true });
        assert.equal(await page.$$('#pos_table tbody tr').then(rows => rows.length), 1);
        await page.$eval('#pos-supervisor-password', input => { input.value = ''; });
        await page.type('#pos-supervisor-password', 'correct');
        await page.keyboard.press('Enter');
        await page.waitForFunction(() => window.jQuery('#pos_table tbody tr').length === 0);
        assert.equal(await page.$eval('input[name="pos_line_approvals[42]"]', input => input.value), 'approved-token');
        assert.deepEqual(await page.evaluate(() => window.requests.map(item => [item.action, item.transaction_id, item.line_id])),
            [['remove_line', 7, '42'], ['remove_line', 7, '42']]);
        assert.equal(await page.evaluate(() => window.requests.some(item => 'username' in item)), false);

        await page.click('#pos-cancel');
        await page.click('.swal2-cancel');
        assert.equal(await page.evaluate(() => window.resetCount), 0);
        await page.click('#pos-cancel');
        await page.type('#pos-supervisor-password', 'correct');
        await page.click('.swal2-confirm');
        await page.waitForFunction(() => window.resetCount === 1);
        assert.equal(await page.evaluate(() => window.requests.at(-1).action), 'cancel');
    } finally {
        await browser.close();
    }
});

test('POS line removal and cancellation work normally when supervisor approval is disabled', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(() => {
            window.resetCount = 0;
            window.reset_pos_form = () => window.resetCount++;
            window.swal = () => Promise.resolve(true);
            window.jQuery('#pos_table tbody').append('<tr class="product_row"><td><i class="pos_remove_row">remove</i></td></tr>');
        });

        await page.click('.pos_remove_row');
        assert.equal(await page.$$('#pos_table tbody tr').then(rows => rows.length), 0);
        await page.click('#pos-cancel');
        await page.waitForFunction(() => window.resetCount === 1);
    } finally {
        await browser.close();
    }
});

test('supervisor PIN can be entered when deleting from the suspended-sales modal', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.addStyleTag({ path: path.resolve(__dirname, '../../public/css/app.css') });
        await page.addStyleTag({ path: path.resolve(__dirname, '../../public/css/sweetalert2.min.css') });
        await page.addScriptTag({ path: path.join(publicJs, 'sweetalert2.min.js') });
        await page.evaluate(() => {
            window.jQuery('body').append(
                '<div id="pos_supervisor_approval" data-url="/approval" data-title="Supervisor" data-password="Password or PIN" data-invalid="Invalid" data-unavailable="Unavailable"></div>' +
                '<div class="modal fade view_modal" tabindex="-1"><div class="modal-dialog"><div class="modal-content"><button id="delete-suspended">Delete</button></div></div></div>'
            );
            window.jQuery.ajax = options => {
                window.approvalRequest = options.data;
                return window.jQuery.Deferred().resolve({ success: true, token: 'token' }).promise();
            };
            window.jQuery('#delete-suspended').on('click', () => {
                window.__pos_supervisor_approval('cancel', null, 7, 1);
            });
            window.jQuery('.view_modal').modal('show');
        });
        await page.waitForSelector('.view_modal.in', { visible: true });
        await page.click('#delete-suspended');
        await page.waitForSelector('#pos-supervisor-password', { visible: true });
        await page.click('.swal2-cancel');
        await page.waitForSelector('#pos-supervisor-password', { hidden: true });
        assert.equal(await page.evaluate(() => Boolean(window.approvalRequest)), false);
        assert.equal(await page.$eval('.view_modal', modal => modal.classList.contains('in')), true);
        await page.click('#delete-suspended');
        await page.waitForSelector('#pos-supervisor-password', { visible: true });
        await page.click('#pos-supervisor-password');
        await page.type('#pos-supervisor-password', '123456');
        assert.equal(await page.$eval('#pos-supervisor-password', input => input.value), '123456');
        await page.keyboard.press('Enter');
        await page.waitForFunction(() => window.approvalRequest);
        assert.equal(await page.evaluate(() => window.approvalRequest.password), '123456');
        assert.equal(await page.evaluate(() => window.approvalRequest.transaction_id), 7);
    } finally {
        await browser.close();
    }
});
