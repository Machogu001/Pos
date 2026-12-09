const assert = require('node:assert/strict');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const publicJs = path.resolve(__dirname, '../../public/js');

test('BC VAT retains fractional unit prices through unit changes with zero-decimal business settings', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto(pathToFileURL(path.join(publicJs, 'pos.js')).href);
        await page.setContent(`<html><head><meta name="csrf-token" content="test"></head><body>
            <input id="__precision" value="0"><input id="__quantity_precision" value="0">
            <input id="__symbol" value="KSh"><input id="__decimal" value=".">
            <input id="__thousand" value=","><input id="__symbol_placement" value="before">
            <form><input id="search_product"><input id="discount_type" value="fixed"><input id="discount_amount" value="0">
            <input id="final_total_input"><input id="round_off_amount"><input id="shipping_charges" value="0">
            <div id="payment_rows_div"><input class="payment-amount" value="0"></div>
            <input id="total_paying_input"><input id="in_balance_due"><input id="change_return">
            <table id="pos_table" data-bc-vat-enabled="1"><tbody><tr data-bc-vat-customer="1">
                <td><input class="hidden_base_unit_sell_price" value="5.382"><input class="base_unit_multiplier" value="1">
                <input class="pos_unit_price" value="5.3820"><input class="pos_unit_price_inc_tax" value="6.2431">
                <input class="item_tax" value="0.8611"><input class="pos_quantity input_quantity" name="quantity" value="1">
                <input class="pos_line_total" value="6.24"><input class="bc_line_total" value="6.24"><input class="row_discount_amount" value="0">
                <select class="row_discount_type"><option value="fixed">Fixed</option></select>
                <select class="tax_id"><option value="15" data-rate="16">VAT16</option></select>
                <select class="sub_unit"><option value="1" data-multiplier="1">PCS</option>
                <option value="61" data-multiplier="100">Pack</option></select></td>
            </tr></tbody></table></form></body></html>`);
        await page.addScriptTag({ path: path.join(publicJs, 'vendor.js') });
        await page.evaluate(() => {
            window.LANG = {};
            window.toastr = { options: {} };
            window.app_locale = 'en';
            window.non_utf8_languages = [];
            window.__default_datatable_page_entries = 25;
            window.datepicker_date_format = 'yyyy-mm-dd';
            window.moment_date_format = 'YYYY-MM-DD';
            window.moment_time_format = 'HH:mm';
            window.financial_year = { start: moment().startOf('year'), end: moment().endOf('year') };
            window.base_path = '';
            const rounding = {
                amountPrecision: 0.01, unitAmountPrecision: 0.0001, vatDirection: 'Nearest',
                invoiceEnabled: false, invoicePrecision: 0.01, invoiceDirection: 'Nearest',
            };
            window.jQuery('#pos_table').attr('data-bc-vat-rounding', JSON.stringify(rounding));
            window.jQuery('#pos_table tr').attr('data-bc-vat-configuration', JSON.stringify({ rounding, rate: 16, group: 'VAT16' }));
        });

        await test('quantity validation and keyboard input follow the selected unit', async () => {
            const browser = await puppeteer.launch({ headless: true });
            try {
                const page = await browser.newPage();
                const errors = [];
                page.on('pageerror', error => errors.push(error.message));
                await page.goto(pathToFileURL(path.join(publicJs, 'pos.js')).href);
                await page.setContent(`<html><head><meta name="csrf-token" content="test"></head><body>
                    <input id="__precision" value="2"><input id="__quantity_precision" value="1">
                    <input id="__symbol" value="KSh"><input id="__decimal" value=".">
                    <input id="__thousand" value=","><input id="__symbol_placement" value="before">
                    <form><input id="search_product">
                    <table id="pos_table"><tbody><tr><td>
                        <input class="hidden_base_unit_sell_price" value="10"><input class="base_unit_multiplier" value="1">
                        <input class="pos_unit_price" value="10"><input class="pos_unit_price_inc_tax" value="10">
                        <input class="item_tax" value="0"><input class="row_discount_amount" value="0">
                        <input class="pos_quantity input_number input_quantity" name="quantity" value="1.0"
                            data-decimal="0" data-rule-abs_digit="true" data-msg-abs_digit="Whole quantities only"
                            data-qty_available="10" data-rule-max-value="10">
                        <input class="pos_line_total" value="10"><span class="pos_line_total_text"></span>
                        <select class="row_discount_type"><option value="fixed">Fixed</option></select>
                        <select class="tax_id"><option data-rate="0">None</option></select>
                        <select class="sub_unit"><option value="whole" data-multiplier="1" data-allow_decimal="0" data-unit_name="PCS">PCS</option>
                        <option value="decimal" data-multiplier="2" data-allow_decimal="1" data-unit_name="KGS">KGS</option></select>
                    </td></tr></tbody></table></form></body></html>`);
                await page.addScriptTag({ path: path.join(publicJs, 'vendor.js') });
                await page.evaluate(() => {
                    window.LANG = {};
                    window.toastr = { options: {} };
                    window.app_locale = 'en';
                    window.non_utf8_languages = [];
                    window.__default_datatable_page_entries = 25;
                    window.datepicker_date_format = 'yyyy-mm-dd';
                    window.moment_date_format = 'YYYY-MM-DD';
                    window.moment_time_format = 'HH:mm';
                    window.financial_year = { start: moment().startOf('year'), end: moment().endOf('year') };
                    window.base_path = '';
                });
                await page.addScriptTag({ path: path.join(publicJs, 'functions.js') });
                await page.addScriptTag({ path: path.join(publicJs, 'common.js') });
                await page.addScriptTag({ path: path.join(publicJs, 'pos.js') });
                await page.waitForFunction(() => window.jQuery('#search_product').autocomplete('instance'));
                const result = await page.evaluate(() => {
                    const $ = window.jQuery;
                    $('form').validate();
                    window.pos_total_row = () => {};
                    window.adjustComboQty = () => {};
                    window.updateBonusInfo = () => {};
                    window.__translate = () => 'Stock limit';
                    const row = $('#pos_table tbody tr');
                    const qty = row.find('.pos_quantity');
                    const unit = row.find('.sub_unit');
                    const snapshot = () => {
                        qty.val('1.5');
                        const event = $.Event('keypress', { which: 46, charCode: 46 });
                        qty.trigger(event);
                        return { valid: qty.valid(), decimalKeyBlocked: event.isDefaultPrevented(), decimal: qty.data('decimal') };
                    };
                    const initialWhole = snapshot();
                    unit.val('decimal').trigger('change');
                    const decimal = snapshot();
                    qty.trigger('change');
                    const total = __read_number(row.find('.pos_line_total'));
                    __write_number(qty, __read_number(qty) + 1);
                    const incremented = __read_number(qty);
                    qty.val('5.1');
                    const overStockValid = qty.valid();
                    unit.val('whole').trigger('change');
                    const wholeAgain = snapshot();
                    unit.val('decimal').trigger('change');
                    const decimalAgain = snapshot();
                    return { initialWhole, decimal, total, incremented, overStockValid, wholeAgain, decimalAgain };
                });
                assert.deepEqual(errors, []);
                assert.deepEqual(result.initialWhole, { valid: false, decimalKeyBlocked: true, decimal: 0 });
                assert.deepEqual(result.decimal, { valid: true, decimalKeyBlocked: false, decimal: 1 });
                assert.equal(result.total, 30);
                assert.equal(result.incremented, 2.5);
                assert.equal(result.overStockValid, false);
                assert.deepEqual(result.wholeAgain, result.initialWhole);
                assert.deepEqual(result.decimalAgain, result.decimal);
            } finally {
                await browser.close();
            }
        });
        await page.addScriptTag({ path: path.join(publicJs, 'functions.js') });
        await page.addScriptTag({ path: path.join(publicJs, 'common.js') });
        await page.addScriptTag({ path: path.join(publicJs, 'pos.js') });
        await page.waitForFunction(() => window.jQuery('#search_product').autocomplete('instance'));
        assert.deepEqual(errors, []);
        const results = await page.evaluate(() => {
            const $ = window.jQuery;
            $('form').validate();
            window.pos_total_row = () => {};
            window.adjustComboQty = () => {};
            window.updateBonusInfo = () => {};
            const row = $('#pos_table tbody tr');
            const values = () => ({
                net: __read_number(row.find('.pos_unit_price')),
                gross: __read_number(row.find('.pos_unit_price_inc_tax')),
                tax: __read_number(row.find('.item_tax')),
                total: __read_number(row.find('.pos_line_total')),
            });
            row.find('.pos_unit_price').trigger('change');
            const pcs = values();
            row.find('.sub_unit').val('61').trigger('change');
            const pack = values();
            row.find('.sub_unit').val('1').trigger('change');
            const back = values();
            const config = row.data('bc-vat-configuration');
            config.rounding.amountPrecision = 1;
            config.rounding.vatDirection = 'Down';
            config.rounding.invoiceEnabled = true;
            config.rounding.invoicePrecision = 1;
            config.rounding.invoiceDirection = 'Up';
            row.find('.pos_unit_price').trigger('change');
            const whole = values();
            row.find('.sub_unit').val('61').trigger('change');
            const wholePack = values();
            row.find('.sub_unit').val('1').trigger('change');
            row.find('.pos_quantity').val('10').trigger('change');
            bcRecalculateVatRows();
            const ten = values();
            const second = row.clone().appendTo('#pos_table tbody');
            second.data('bc-vat-configuration', config);
            second.find('.pos_quantity').val('1');
            row.find('.pos_quantity').val('1');
            bcRecalculateVatRows();
            const grouped = { first: values(), secondTax: __read_number(second.find('.item_tax')), total: __read_number(second.find('.bc_line_total')) };
            const invoiceRounding = $('#pos_table').data('bc-vat-rounding');
            Object.assign(invoiceRounding, config.rounding, { invoicePrecision: 5 });
            config.rounding.invoicePrecision = 5;
            calculate_billing_details(values().total + grouped.total);
            const payment = {
                total: __read_number($('#final_total_input')),
                rounding: __read_number($('#round_off_amount')),
                amount: __read_number($('.payment-amount')),
                due: __read_number($('#in_balance_due')),
            };
            second.remove();
            config.rounding = Object.assign({}, config.rounding, {
                currencyCode: 'KSH', vatDirection: 'Nearest', invoicePrecision: 1, invoiceDirection: 'Nearest',
            });
            row.find('.pos_quantity').val('1');
            row.find('.pos_unit_price').trigger('change');
            const explicitKsh = values();
            calculate_billing_details(explicitKsh.total);
            const explicitPayment = __read_number($('.payment-amount'));
            row.find('.pos_quantity').val('2');
            row.find('.pos_unit_price').trigger('change');
            const explicitTwo = values();
            row.find('.pos_quantity').val('10');
            row.find('.pos_unit_price').trigger('change');
            const explicitTen = values();
            row.removeAttr('data-bc-vat-customer');
            __write_number(row.find('.pos_unit_price'), 5.382, false, 0);
            return { pcs, pack, back, whole, wholePack, ten, grouped, payment, explicitKsh, explicitPayment, explicitTwo, explicitTen, unmanaged: row.find('.pos_unit_price').val(), precision: __currency_precision };
        });
        assert.deepEqual(errors, []);
        assert.equal(results.precision, 2);
        assert.deepEqual(results.pcs, { net: 5.382, gross: 6.24, tax: 0.86, total: 6.24 });
        assert.deepEqual(results.pack, { net: 538.2, gross: 624.31, tax: 86.11, total: 624.31 });
        assert.deepEqual(results.back, results.pcs);
        assert.deepEqual(results.whole, { net: 5.382, gross: 5, tax: 0, total: 5 });
        assert.deepEqual(results.wholePack, { net: 538.2, gross: 624, tax: 86, total: 624 });
        assert.deepEqual(results.ten, { net: 5.382, gross: 6.2, tax: 0.8, total: 62 });
        assert.equal(results.grouped.first.tax, 0);
        assert.equal(results.grouped.secondTax, 1);
        assert.equal(results.grouped.total, 6);
        assert.deepEqual(results.payment, { total: 15, rounding: 4, amount: 15, due: 0 });
        assert.deepEqual(results.explicitKsh, { net: 5.382, gross: 6, tax: 1, total: 6 });
        assert.equal(results.explicitPayment, 6);
        assert.deepEqual(results.explicitTwo, { net: 5.382, gross: 6.5, tax: 1, total: 13 });
        assert.deepEqual(results.explicitTen, { net: 5.382, gross: 6.3, tax: 0.9, total: 63 });
        assert.equal(results.unmanaged, '5');
    } finally {
        await browser.close();
    }
});
