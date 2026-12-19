const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const publicJs = path.resolve(__dirname, '../../public/js');

test('weighing scale and account mapping tooltips open on keyboard focus and do not submit the settings form', async () => {
    const root = path.resolve(__dirname, '../..');
    const translations = JSON.parse(execFileSync('php', [
        '-r', 'echo json_encode(require $argv[1]);', path.join(root, 'lang/en/lang_v1.php'),
    ], { encoding: 'utf8' }));
    const escape = text => text.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    const markup = fs.readFileSync(path.join(root, 'resources/views/business/partials/settings_weighing_scale.blade.php'), 'utf8')
        .replace(/@php[\s\S]*?@endphp/g, '')
        .replace(/\{!![\s\S]*?!!\}/g, '')
        .replace(/\{\{\s*__\('lang_v1\.([^']+)'\)\s*\}\}/g, (_, key) => escape(translations[key]))
        .replace(/@lang\('lang_v1\.([^']+)'\)/g, (_, key) => escape(translations[key]));
    const mappingHelp = JSON.parse(execFileSync('php', ['-r', `
        require 'vendor/autoload.php';
        $app = (new class { use \\Tests\\CreatesApplication; })->createApplication();
        $html = '';
        $labels = [];
        foreach (['default_change_return_method', 'default_account_change_return'] as $key) {
            $label = __('business.'.$key);
            $labels[] = __('business.help_for_field', ['field' => $label]);
            $html .= \\Illuminate\\Support\\Facades\\Blade::render(
                '<x-help-tooltip :label="$label" :message="$message" />',
                ['label' => $label, 'message' => __('business.'.$key.'_help')]
            );
        }
        echo json_encode(['html' => $html, 'labels' => $labels]);
    `], {
        cwd: root, encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'testing', LOG_CHANNEL: 'null', CACHE_DRIVER: 'array', SESSION_DRIVER: 'array' },
    }));
    const scripts = fs.readFileSync(path.join(root, 'resources/views/layouts/partials/javascripts.blade.php'), 'utf8');
    const start = scripts.indexOf('        function initializeHelpOverlays(context) {');
    const end = scripts.indexOf('        initializeHelpOverlays(document);', start);
    assert.ok(start >= 0 && end > start);
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setViewport({ width: 390, height: 812, isMobile: true });
        await page.goto(pathToFileURL(path.join(publicJs, 'pos.js')).href);
        await page.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">
            <form id="scale-settings">${markup}${mappingHelp.html}</form>`);
        await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
        await page.addScriptTag({ path: path.join(publicJs, 'vendor.js') });
        await page.addScriptTag({ content: scripts.slice(start, end) + 'initializeHelpOverlays(document);' });
        await page.evaluate(() => {
            window.submissions = 0;
            document.getElementById('scale-settings').addEventListener('submit', event => {
                event.preventDefault();
                window.submissions++;
            });
        });
        for (const [label, expected] of [
            [translations.weighing_scale_help_label, /Enable Weighing Scale.*TOTAL quantity digits.*0\.210 KG.*quantity 25/],
            [translations.weighing_product_sku_prefix_help_label, /ITM10011.*not the printed barcode prefix.*Leave blank/],
            [mappingHelp.labels[0], /If not configured, Cash.*Cash overpayments and M-Pesa cash refunds/],
            [mappingHelp.labels[1], /Leave Automatic.*location account.*Default Payment Account.*BC bank/],
        ]) {
            const selector = `[aria-label="${label}"]`;
            await page.focus(selector);
            await page.waitForSelector('body > .tooltip .tooltip-inner', { visible: true });
            assert.match(await page.$eval('.tooltip-inner', node => node.textContent), expected);
            assert.ok(await page.$eval('.tooltip', node => {
                const rect = node.getBoundingClientRect();
                return rect.left >= 0 && rect.right <= innerWidth && rect.top >= 0 && rect.bottom <= innerHeight;
            }), 'Tooltip instructions must fit the phone viewport');
            await page.click(selector);
            assert.equal(await page.evaluate(() => window.submissions), 0);
            await page.$eval(selector, button => button.blur());
            await page.mouse.move(389, 811);
            await page.waitForFunction(() => !document.querySelector('.tooltip'));
        }
        assert.equal(await page.$('#scale-settings p.help-block'), null);
        await page.setViewport({ width: 1200, height: 812, isMobile: true });
        const widths = await page.$$eval('#scale-settings .row > div', columns =>
            columns.slice(1).map(column => column.getBoundingClientRect().width));
        assert.equal(widths.length, 5);
        assert.ok(widths.every(width => Math.abs(width - widths[0]) < 1),
            'SKU prefix column must match the width of the other setting fields');
    } finally {
        await browser.close();
    }
});

async function setup(browser, inline = false, customer = false, scale = false) {
    const page = await browser.newPage();
    await page.goto(pathToFileURL(path.join(publicJs, 'pos.js')).href);
    await page.setContent(`<html><head><meta name="csrf-token" content="test"></head><body>
        <form>${customer ? '<select id="customer_id"><option value="1">Local</option><option value="2">Foreign</option></select>' : ''}<input type="hidden" id="location_id" value="1">
        ${scale ? '<input type="hidden" id="weighing_scale_scan_enabled" data-prefix="21">' : '<input type="hidden" id="bc_barcode_scan_enabled">'}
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

async function scan(page, selector, barcode = '102026') {
    await page.focus(selector);
    await page.type(selector, barcode);
    await page.keyboard.press('Enter');
}

test('POS adds new items at the top and tab focuses the newest quantity', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        for (const [direct, inline, expected] of [
            [false, false, ['3', '2', '1']],
            [true, false, ['1', '2', '3']],
            [true, true, ['3', '2', '1']],
        ]) {
            const page = await setup(browser, inline);
            await page.evaluate((directSale) => {
                if (directSale) {
                    $('form').append('<input name="is_direct_sale" value="1">');
                }
                window.initializedRows = [];
                window.scrollTargets = [];
                window.pos_each_row = row => initializedRows.push(row.find('.row_variation_id').val());
                $.fn.animate = function(properties) {
                    scrollTargets.push(properties.scrollTop);
                    return this;
                };
                $.ajax = options => {
                    const id = options.url.split('/').at(-2);
                    options.success({
                        success: true,
                        enable_sr_no: '0',
                        html_content: '<tr><td><input class="row_variation_id" value="' + id + '">' +
                            '<input class="pos_quantity" value="1"><input class="pos_line_total" value="1">' +
                            '<span class="pos_line_total_text"></span></td></tr>',
                    });
                };
                [1, 2, 3].forEach(id => pos_product_row(id));
            }, direct);
            assert.deepEqual(await page.$$eval('.row_variation_id', inputs => inputs.map(input => input.value)), expected);
            assert.deepEqual(await page.evaluate(() => initializedRows), ['1', '2', '3']);
            if (!direct || !inline) {
                await page.focus('#search_product');
                await page.keyboard.press('Tab');
                assert.equal(await page.evaluate(() => document.activeElement.closest('tr').querySelector('.row_variation_id').value), '3');
            }
            if (!direct || inline) {
                assert.deepEqual(await page.evaluate(() => scrollTargets), [0, 0, 0]);
            }
            await page.close();
        }
    } finally {
        await browser.close();
    }
});

test('scale labels accumulate decoded pieces and weights in normal and inline search', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        for (const inline of [false, true]) {
            const page = await setup(browser, inline, false, true);
            await page.evaluate(() => {
                $('#item_addition_method').val('0');
                window.scaleLookups = [];
                window.rowRequests = [];
                window.validatedQuantities = [];
                window.pos_form_validator = {
                    element: element => { validatedQuantities.push(Number(element.val())); },
                };
                $.getJSON = (url, data) => {
                    scaleLookups.push(data);
                    const deferred = $.Deferred();
                    setTimeout(() => {
                        if (data.term === '2110011000254') {
                            deferred.reject({ responseJSON: { message: 'Invalid EAN-13 checksum' } });
                        } else {
                            const quantities = {
                                '2110011000253': [42, 25], '2110011000406': [42, 40],
                                '2110010002104': [43, 0.210], '2110010008502': [43, 0.850],
                                '21010010008500': [43, 0.850],
                            };
                            const [variation_id, quantity] = quantities[data.term];
                            deferred.resolve({
                                found: true, quantity,
                                item: { name: 'Scale item', variation_id, enable_stock: 1, qty_available: 1000 },
                            });
                        }
                    }, 30);
                    return deferred.promise();
                };
                $.ajax = options => {
                    rowRequests.push(options.data);
                    options.success({
                        success: true, enable_sr_no: '0',
                        html_content: '<tr><td><input class="row_variation_id" value="' + options.url.split('/').at(-2) + '">' +
                            '<input class="enable_sr_no" value="0"><input class="pos_quantity" value="' + options.data.quantity + '">' +
                            '<input class="base_unit_multiplier" value="1">' +
                            '<input class="pos_unit_price_inc_tax" value="10"><input class="pos_line_total" value="' + options.data.quantity * 10 + '">' +
                            '<span class="pos_line_total_text"></span></td></tr>',
                    });
                };
            });
            const input = inline ? '#bc_inline_product_search' : '#search_product';
            await scan(page, input, '2110011000253');
            await scan(page, input, '2110011000406');
            await scan(page, input, '2110010002104');
            await scan(page, input, '2110010008502');
            await page.waitForFunction(() => window.rowRequests.length === 4);
            assert.deepEqual(await page.evaluate(() => rowRequests.map(request => request.quantity)), [25, 40, 0.210, 0.850]);
            assert.deepEqual(await page.evaluate(() => rowRequests.map(request => request.weighing_scale_barcode)),
                ['2110011000253', '2110011000406', '2110010002104', '2110010008502']);
            assert.deepEqual(await page.$$eval('.pos_quantity', inputs => inputs.map(input => Number(input.value)).sort((a, b) => a - b)), [1.060, 65]);
            assert.deepEqual(await page.$$eval('.pos_line_total', inputs => inputs.map(input => Number(Number(input.value).toFixed(2))).sort((a, b) => a - b)), [10.6, 650]);
            assert.deepEqual(await page.evaluate(() => validatedQuantities), [65, 1.060]);
            assert.equal(await page.$eval('#product_row_count', input => input.value), '2');
            assert.equal(await page.evaluate(() => scaleLookups.every(request => request.weighing_barcode_lookup === 1)), true);
            assert.equal(await page.evaluate(() => document.activeElement.id), input.slice(1));
            await scan(page, input, '2110011000254');
            await page.waitForFunction(() => window.errors.includes('Invalid EAN-13 checksum'));
            assert.equal(await page.evaluate(() => rowRequests.length), 4);
            // A non-scale barcode still follows the existing ordinary autocomplete path.
            await page.evaluate(input => $(input).val(''), input);
            await scan(page, input, '5012345678900');
            assert.equal(await page.evaluate(() => scaleLookups.length), 5);
            await page.$eval('#weighing_scale_scan_enabled', marker => { marker.dataset.customLength = '1'; });
            await page.$eval(input, element => {
                element.value = '21010010008500';
                element.dispatchEvent(new Event('input', { bubbles: true }));
                element.focus();
            });
            await page.keyboard.press('Enter');
            await page.waitForFunction(() => window.rowRequests.length === 5);
            assert.equal(await page.evaluate(() => rowRequests[4].weighing_scale_barcode), '21010010008500');
            assert.equal(await page.evaluate(() => scaleLookups[5].weighing_barcode_lookup), 1);
            assert.equal(await page.$$('input.pos_quantity').then(inputs => inputs.length), 2);
            assert.ok(await page.$$eval('.pos_quantity', inputs => inputs.some(input => Math.abs(Number(input.value) - 1.910) < 1e-9)));
            await page.evaluate(() => {
                $.ajax = options => options.success({ success: false, msg: 'Insufficient stock' });
            });
            await scan(page, input, '2110010002104');
            await page.waitForFunction(() => window.errors.includes('Insufficient stock'));
            assert.ok(await page.$$eval('.pos_quantity', inputs => inputs.some(input => Math.abs(Number(input.value) - 1.910) < 1e-9)));
            await page.close();
        }
    } finally {
        await browser.close();
    }
});

test('scale popup merges server-decoded quantities but keeps incompatible units and item details separate', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        const cases = [
            { name: 'same base unit and lot', extra: '', merge: true },
            { name: 'different unit', extra: '<input class="base_unit_multiplier" value="12">', merge: false },
            { name: 'different lot', extra: '<select class="lot_number"><option value="7">Lot 7</option></select>', merge: false },
            { name: 'serial number', extra: '', serial: '1', merge: false },
            { name: 'modifiers', extra: '<input class="modifiers_exist" value="1">', merge: false },
            { name: 'different variation', extra: '', variation: '43', merge: false },
        ];
        for (const scenario of cases) {
            const result = await page.evaluate(scenario => {
                $('#pos_table tbody').html('<tr><td>' +
                    '<input class="row_variation_id" value="' + (scenario.variation || '42') + '">' +
                    '<input class="enable_sr_no" value="' + (scenario.serial || '0') + '">' +
                    '<input class="pos_quantity" value="0.210"><input class="pos_unit_price_inc_tax" value="10">' +
                    '<input class="pos_line_total" value="2.10"><span class="pos_line_total_text"></span>' +
                    scenario.extra + '</td></tr>');
                $.ajax = options => options.success({
                    success: true, enable_sr_no: '0',
                    html_content: '<tr><td><input class="row_variation_id" value="42">' +
                        '<input class="enable_sr_no" value="0"><input class="pos_quantity" value="0.850">' +
                        '<input class="base_unit_multiplier" value="1"><input class="pos_unit_price_inc_tax" value="10">' +
                        '<input class="pos_line_total" value="8.50"><span class="pos_line_total_text"></span></td></tr>',
                });
                pos_product_row(null, null, '2110010008502');
                return {
                    rows: $('#pos_table tbody tr').length,
                    firstQuantity: Number($('#pos_table tbody tr').first().find('.pos_quantity').val()),
                };
            }, scenario);
            assert.deepEqual(result, {
                rows: scenario.merge ? 1 : 2,
                firstQuantity: scenario.merge ? 1.060 : 0.850,
            }, scenario.name);
        }
    } finally {
        await browser.close();
    }
});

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
        assert.deepEqual(await page.$$eval('.pos_quantity', elements => elements.map(element => element.value)), ['1', '3']);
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
