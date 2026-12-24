const assert = require('node:assert/strict');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');

test('received receipts are requested by the exact payment amount and preserve their amount', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200, contentType: 'text/html',
            body: '<html><head><meta name="csrf-token" content="test"></head><body><input id="location_id" value="1"><input id="final_total_input" value="25"><input id="in_balance_due" value="25"><input id="change_return" value="0"><div id="modal_payment"><div id="payment_rows_div"></div><input type="checkbox" id="mpesa_multipay"><button id="add-payment-row" type="button">Add</button></div></body></html>',
        }));
        await page.goto('http://pos-test.local/');
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.evaluate(() => {
            window.rowHtml = '<div class="col-md-12"><div class="payment_row"><select class="payment_types_dropdown"><option value="mpesa">M-Pesa</option></select><input class="payment-amount" value="25"><input class="mpesa_payment_id"><input class="mpesa_receipt_number"><input class="mpesa_status"><input class="checkout_request_id"><input class="mpesa-phone" value="0712345678"><button type="button" class="send-mpesa-stk">Send</button><button type="button" class="check-mpesa-status">Check</button><span class="mpesa-status-badge"></span><button type="button" class="find-mpesa-receipt">Find</button><div class="mpesa-receipt-picker hide" data-url="/receipts"><input class="mpesa-receipt-search"><div class="mpesa-receipt-results"></div></div></div></div>';
            document.getElementById('payment_rows_div').innerHTML = rowHtml;
            document.getElementById('modal_payment').dataset.receiptMessages = JSON.stringify({
                loading: 'Loading', failed: 'Failed', used: 'Used', confirmed: 'Confirmed',
                partial: 'Partial', empty: 'Empty', removeExtra: 'Remove extra',
            });
            window.__write_number = (element, number) => element.val(number);
            window.__read_number = element => Number(element.val() || 0);
            window.calculate_balance_due = () => {
                const paid = Array.from(document.querySelectorAll('.payment-amount')).reduce((sum, input) => sum + Number(input.value), 0);
                document.getElementById('in_balance_due').value = Math.max(0, 25 - paid);
                document.getElementById('change_return').value = Math.max(0, paid - 25);
            };
            window.resetMpesaRowState = row => {
                row.querySelector('.checkout_request_id').value = '';
                row.querySelector('.mpesa_payment_id').value = '';
                row.querySelector('.mpesa_receipt_number').value = '';
                row.querySelector('.payment-amount').readOnly = false;
            };
            window.toastr = { error: message => { window.lastError = message; }, info: message => { window.lastInfo = message; } };
            window.receiptAmount = 25;
            window.receiptRequestUrl = '';
            window.fetch = async url => {
                window.receiptRequestUrl = url;
                return {
                    ok: true,
                    json: async () => ({ receipts: [{
                        id: 1, amount: String(window.receiptAmount), mpesa_receipt_number: 'TESTRECEIPT1',
                        payer_name: '<img src=x onerror="window.injected=true">', phone_number: '254712345678',
                    }] }),
                };
            };
            $('#add-payment-row').on('click', () => {
                const wrapper = document.createElement('div');
                wrapper.className = 'col-md-12';
                wrapper.innerHTML = '<div class="payment_row"><input class="payment-amount"><input class="mpesa_payment_id"></div>';
                wrapper.querySelector('.payment-amount').value = document.getElementById('in_balance_due').value;
                document.getElementById('payment_rows_div').appendChild(wrapper);
            });
        });
        await page.addScriptTag({ path: path.join(root, 'public/js/pos-mpesa-receipts.js') });
        await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));
        for (const amount of [25, 30, 10]) {
            await page.evaluate(amount => {
                window.receiptAmount = amount;
                document.getElementById('payment_rows_div').innerHTML = rowHtml;
                document.querySelector('.payment-amount').value = amount;
                document.getElementById('mpesa_multipay').checked = false;
            }, amount);
            await page.click('.find-mpesa-receipt');
            await page.waitForSelector('.mpesa-receipt-results button');
            await page.click('.mpesa-receipt-results button');
            const state = await page.evaluate(() => ({
                amount: Number(document.querySelector('.payment-amount').value),
                locked: document.querySelector('.payment-amount').readOnly,
                id: document.querySelector('.mpesa_payment_id').value,
                multipay: document.getElementById('mpesa_multipay').checked,
                change: Number(document.getElementById('change_return').value),
                rows: document.querySelectorAll('.payment_row').length,
                injected: !!window.injected,
                requestedAmount: new URL(window.receiptRequestUrl, window.location.origin).searchParams.get('amount'),
            }));
            assert.equal(state.amount, amount);
            assert.equal(state.locked, true);
            assert.equal(state.id, '1');
            assert.equal(state.injected, false);
            assert.equal(state.multipay, false);
            assert.equal(state.rows, 1);
            assert.equal(state.change, Math.max(0, amount - 25));
            assert.equal(state.requestedAmount, String(amount));
        }
        await page.evaluate(() => {
            document.getElementById('payment_rows_div').innerHTML = rowHtml;
            document.querySelector('.mpesa-receipt-search').value = '37.50';
        });
        await page.click('.find-mpesa-receipt');
        assert.equal(await page.evaluate(() =>
            new URL(window.receiptRequestUrl, window.location.origin).searchParams.get('amount')
        ), '37.5');

        await page.evaluate(() => {
            document.getElementById('payment_rows_div').innerHTML = rowHtml;
            document.querySelector('.send-mpesa-stk').addEventListener('click', () => {
                window.stkSent = (window.stkSent || 0) + 1;
            });
        });
        assert.equal(await page.evaluate(() => posEnsureMpesaCheckout(document.getElementById('payment_rows_div'))), false);
        assert.equal(await page.evaluate(() => window.stkSent), 1);
        assert.equal(await page.evaluate(() => posEnsureMpesaCheckout(document.getElementById('payment_rows_div'))), false);
        assert.equal(await page.evaluate(() => window.stkSent), 1);
        await page.evaluate(() => {
            document.querySelector('.checkout_request_id').value = 'pending-checkout';
            document.querySelector('.mpesa_status').value = 'pending';
        });
        assert.equal(await page.evaluate(() => posEnsureMpesaCheckout(document.getElementById('payment_rows_div'))), false);
        assert.equal(await page.evaluate(() => window.stkSent), 1);
        await page.evaluate(() => {
            document.querySelector('.mpesa_status').value = 'paid';
            document.querySelector('.mpesa_receipt_number').value = 'CONFIRMED1';
        });
        assert.equal(await page.evaluate(() => posEnsureMpesaCheckout(document.getElementById('payment_rows_div'))), true);
    } finally {
        await browser.close();
    }
});
