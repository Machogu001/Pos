const assert = require('node:assert/strict');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const publicJs = path.resolve(__dirname, '../../public/js');

test('BC prices refresh for quantity breaks and ignore stale responses', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200, contentType: 'text/html', body: '<html><body></body></html>',
        }));
        await page.goto('http://pos-test.local/');
        await page.setContent(`<meta name="csrf-token" content="test"><form id="add_pos_sell_form">
            <input id="location_id" value="1"><input id="customer_id" value="6">
            <input id="search_product">
            <input id="final_total_input" value="0"><input id="discount_type" value="fixed">
            <input class="bc-pricing-checkout-config" data-url="/quote">
            <div class="bc-pricing-checkout-status" hidden></div>
            <span id="total_payable"></span>
            <table id="pos_table"><tbody><tr class="product_row" data-row_index="4"><td>
                <input class="row_variation_id" value="18173"><input class="pos_quantity" name="quantity" value="1">
                <input class="pos_unit_price" value="17.24"><input class="pos_unit_price_inc_tax" value="20">
                <input class="item_tax" value="3"><input class="row_discount_amount" value="0">
                <select class="row_discount_type"><option value="percentage">Percent</option></select>
                <input class="bc-manual-price" value="0"><input class="bc-manual-discount" value="0">
                <input class="pos_line_total" value="20"><span class="pos_line_total_text"></span>
                <select class="tax_id"><option value="15">VAT</option></select>
                <div class="bonus-help"><span class="bonus-help-text"></span></div>
            </td></tr></tbody></table>
        </form>`);
        await page.addScriptTag({ path: path.join(publicJs, 'vendor.js') });
        await page.evaluate(() => {
            window.moment_date_format = 'YYYY-MM-DD';
            window.moment_time_format = 'HH:mm';
            window.LANG = {};
            window.base_path = '/pos/public';
            window.__read_number = input => Number(input.val()) || 0;
            window.__write_number = (input, value) => input.val(value);
            window.__currency_trans_from_en = value => String(value);
            window.__calculate_amount = (type, amount, total) => type === 'percentage' ? total * amount / 100 : amount;
            window.__round = number => ({ number, diff: 0 });
            window.__number_f = value => String(value);
            const rounding = { amountPrecision: 1, vatDirection: 'Nearest', invoiceEnabled: false };
            $('#pos_table tr').attr('data-bc-vat-configuration', JSON.stringify({ rounding, rate: 16, group: 'VAT16' }));
            window.quoteErrors = [];
            window.quoteInfo = [];
            window.toastr = { error: message => quoteErrors.push(message), info: message => quoteInfo.push(message) };
            window.quotes = [];
            $.ajax = options => {
                const deferred = $.Deferred();
                if (options.url === '/quote') window.quotes.push({ data: options.data, deferred });
                else deferred.resolve({});
                return deferred.promise();
            };
        });
        await page.addScriptTag({ path: path.join(publicJs, 'pos.js') });
        await page.waitForFunction(() => window.pos_form_validator);
        await page.evaluate(() => {
            window.adjustComboQty = () => {};
            window.calculate_balance_due = () => {};
        });

        await page.evaluate(() => $('.pos_quantity').val('20').trigger('input').trigger('change'));
        assert.equal(await page.evaluate(() => $('.bc-pricing-checkout-status').prop('hidden')), true);
        await page.waitForFunction(() => window.quotes.length === 1);
        assert.equal(await page.evaluate(() => quotes[0].data.items['4'].quantity), 20);
        await page.evaluate(() => quotes[0].deferred.resolve({
            success: true, data: { checkoutReady: true, total: 100, lines: [{
                variationId: 18173, quantity: 20, unitPrice: 4.31, taxId: 15,
                amounts: { net: 86, vat: 14, gross: 100 },
            }] },
        }));
        await page.waitForFunction(() => Number($('#final_total_input').val()) === 100);
        assert.equal(await page.evaluate(() => Number($('.pos_unit_price').val())), 4.31);
        assert.equal(await page.evaluate(() => $('.bc-pricing-checkout-status').prop('hidden')), true);
        assert.equal(await page.evaluate(() => quoteInfo.length), 0);

        await page.evaluate(() => $('.pos_quantity').val('5').trigger('input'));
        await page.waitForFunction(() => window.quotes.length === 2);
        await page.evaluate(() => {
            $('.pos_quantity').val('10').trigger('input');
            quotes[1].deferred.resolve({
                success: true, data: { checkoutReady: true, total: 30, lines: [{
                    variationId: 18173, quantity: 5, unitPrice: 5.17, taxId: 15,
                    amounts: { net: 26, vat: 4, gross: 30 },
                }] },
            });
        });
        await page.waitForFunction(() => window.quotes.length === 3);
        assert.equal(await page.evaluate(() => Number($('#final_total_input').val())), 100);
        assert.equal(await page.evaluate(() => quotes[2].data.items['4'].quantity), 10);
        await page.evaluate(() => quotes[2].deferred.resolve({
            success: true, data: { checkoutReady: true, total: 50, lines: [{
                variationId: 18173, quantity: 10, unitPrice: 4.31, taxId: 15,
                amounts: { net: 43, vat: 7, gross: 50 },
            }] },
        }));
        await page.waitForFunction(() => Number($('#final_total_input').val()) === 50);
        assert.equal(await page.evaluate(() => $('.bc-pricing-checkout-status').prop('hidden')), true);
        assert.equal(await page.evaluate(() => $('.bc-pricing-checkout-status').text()), '');

        await page.evaluate(() => $('.pos_quantity').val('5').trigger('input'));
        await page.waitForFunction(() => window.quotes.length === 4);
        await page.evaluate(() => quotes[3].deferred.resolve({
            success: true, data: { checkoutReady: true, total: 30, warning: 'The latest BC sync failed.', lines: [{
                variationId: 18173, quantity: 5, unitPrice: 5.17, taxId: 15,
                amounts: { net: 26, vat: 4, gross: 30 },
            }] },
        }));
        await page.waitForFunction(() => $('.bc-pricing-checkout-status').text().includes('latest BC sync failed'));
        assert.equal(await page.evaluate(() => $('.bc-pricing-checkout-status').prop('hidden')), false);
        assert.doesNotMatch(await page.evaluate(() => $('.bc-pricing-checkout-status').text()), /prices updated/i);

        await page.evaluate(() => $('.pos_quantity').val('10').trigger('input'));
        await page.waitForFunction(() => window.quotes.length === 5);
        await page.evaluate(() => { quotes[4].deferred.reject({ responseJSON: { message: 'Quote failed.' } }); });
        await page.waitForFunction(() => $('.bc-pricing-checkout-status').text() === 'Quote failed.');
        assert.equal(await page.evaluate(() => $('.bc-pricing-checkout-status').prop('hidden')), false);
        assert.deepEqual(await page.evaluate(() => quoteErrors), ['Quote failed.']);

        await page.evaluate(() => {
            $('.pos_quantity').val('20');
            bcRefreshPricingQuote($('#add_pos_sell_form'), bcPricingCheckoutRequest($('#add_pos_sell_form')));
        });
        await page.waitForFunction(() => window.quotes.length === 6);
        await page.evaluate(() => quotes[5].deferred.resolve({
            success: true, data: { checkoutReady: true, total: 100, lines: [{
                variationId: 18173, quantity: 20, unitPrice: 4.31, taxId: 15,
                amounts: { net: 86, vat: 14, gross: 100 },
            }] },
        }));
        await page.waitForFunction(() => quoteInfo.length > 0);
        assert.equal(await page.evaluate(() => $('.bc-pricing-checkout-status').prop('hidden')), true);
        assert.match(await page.evaluate(() => quoteInfo[0]), /submit the sale again/i);
    } finally {
        await browser.close();
    }
});
