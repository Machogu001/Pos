const assert = require('node:assert/strict');
const fs = require('node:fs');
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
            status: 200, contentType: 'text/html; charset=utf-8',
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
            new URL(window.receiptRequestUrl, window.location.origin).searchParams.get('search')
        ), '37.50');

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

test('STK confirmations do not finalize a sale containing a direct receipt', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200, contentType: 'text/html; charset=utf-8',
            body: '<html><body><input id="in_balance_due" value="0"><table id="pos_table"><tbody><tr class="product_row"></tr></tbody></table><div id="payment_rows_div"><div class="payment_row"><input class="mpesa_payment_id" value="1"></div><div class="payment_row"><input class="mpesa_payment_id"><input class="checkout_request_id" value="checkout"><input class="mpesa_status" value="pending"><input class="mpesa_receipt_number"><input class="mpesa-phone" value="0712345678"><button class="send-mpesa-stk">Send</button><button class="check-mpesa-status">Check</button><span class="mpesa-status-badge"></span></div></div><button id="pos-save">Finalize</button></body></html>',
        }));
        await page.goto('http://pos-test.local/');
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.evaluate(() => {
            window.__read_number = element => Number(element.val() || 0);
            window.calculate_balance_due = () => {};
            window.toastr = { error: () => {}, info: () => {}, warning: () => {}, success: () => {} };
            window.fetch = async () => ({
                ok: true, headers: { get: () => 'application/json' },
                json: async () => ({ success: true, transaction_status: 'paid', checkout_request_id: 'checkout', mpesa_receipt_number: 'STKRECEIPT1' }),
            });
            document.getElementById('pos-save').addEventListener('click', () => { window.finalized = true; });
        });
        const template = fs.readFileSync(path.join(root, 'resources/views/sale_pos/partials/payment_modal.blade.php'), 'utf8');
        const script = template.match(/<script>([\s\S]*?)<\/script>/)[1]
            .replace(/@json\(__\('[^']+'\)\)/g, '"message"')
            .replace(/\{\{[\s\S]*?\}\}/g, 'test')
            .replace(/@lang\('[^']+'\)/g, 'message');
        await page.addScriptTag({ content: script });
        await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));
        await page.click('.check-mpesa-status');
        await page.waitForFunction(() => document.querySelector('.mpesa_status').value === 'paid');
        await new Promise(resolve => setTimeout(resolve, 300));
        assert.equal(await page.evaluate(() => !!window.finalized), false);

        await page.evaluate(() => {
            document.querySelector('.mpesa_status').value = 'pending';
            window.successfulFetch = window.fetch;
            window.fetch = () => new Promise((resolve, reject) => { window.rejectStatus = reject; });
        });
        await page.click('.check-mpesa-status');
        await page.waitForFunction(() => typeof window.rejectStatus === 'function');
        await page.evaluate(() => {
            document.querySelectorAll('.mpesa_payment_id')[1].value = '2';
            document.querySelector('.checkout_request_id').value = '';
            document.querySelector('.mpesa_status').value = 'paid';
            window.rejectStatus(new Error('network error'));
        });
        await new Promise(resolve => setTimeout(resolve, 50));
        assert.equal(await page.$eval('.mpesa_status', el => el.value), 'paid');
        assert.equal(await page.$eval('.check-mpesa-status', el => el.disabled), true);

        await page.evaluate(() => {
            document.querySelector('.mpesa_payment_id').value = '';
            document.querySelectorAll('.mpesa_payment_id')[1].value = '';
            document.querySelector('.checkout_request_id').value = 'checkout';
            document.querySelector('.mpesa_status').value = 'pending';
            document.querySelector('.check-mpesa-status').disabled = false;
            window.fetch = window.successfulFetch;
        });
        await page.click('.check-mpesa-status');
        await page.waitForFunction(() => document.querySelector('.mpesa_status').value === 'paid');
        await page.evaluate(() => { document.querySelector('.mpesa_payment_id').value = '1'; });
        await new Promise(resolve => setTimeout(resolve, 300));
        assert.equal(await page.evaluate(() => !!window.finalized), false);

        await page.evaluate(() => {
            document.querySelector('.mpesa_payment_id').value = '';
            document.querySelector('.mpesa_status').value = 'pending';
            delete document.querySelectorAll('.payment_row')[1].dataset.mpesaUsed;
        });
        await page.click('.check-mpesa-status');
        await page.waitForFunction(() => window.finalized === true);
    } finally {
        await browser.close();
    }
});

test('direct receipts match safely and always wait for cashier finalization', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200, contentType: 'text/html; charset=utf-8',
            body: '<html><body><input id="location_id" value="1"><input id="final_total_input" value="25"><div id="modal_payment"><div id="payment_rows_div"></div><input type="checkbox" id="mpesa_multipay"><button id="add-payment-row"></button><button id="pos-save">Finalize</button></div></body></html>',
        }));
        await page.goto('http://pos-test.local/');
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.evaluate(() => {
            window.rowHtml = '<div class="payment_row"><select class="payment_types_dropdown"><option value="mpesa">M-Pesa</option><option value="cash">Cash</option></select><input class="payment-amount" value="25"><input class="mpesa_payment_id"><input class="mpesa_receipt_number"><input class="mpesa_status"><input class="checkout_request_id"><input class="mpesa-phone"><button type="button" class="send-mpesa-stk">Send</button><button type="button" class="check-mpesa-status">Check</button><span class="mpesa-status-badge"></span><span class="mpesa-payer-details"></span><button type="button" class="clear-mpesa-receipt hide">Clear</button><button type="button" class="find-mpesa-receipt">Find</button><div class="mpesa-receipt-picker hide" data-url="/receipts"><input class="mpesa-receipt-search"><button type="button" class="search-mpesa-receipts">Search</button><div class="mpesa-receipt-results"></div></div></div>';
            document.getElementById('payment_rows_div').innerHTML = rowHtml;
            document.getElementById('modal_payment').dataset.receiptMessages = JSON.stringify({
                loading: 'Loading', failed: 'Failed', used: 'Used', confirmed: 'Confirmed', empty: 'Empty',
                payerName: 'Payer', payerUnknown: 'Name unavailable', autoMatched: 'Confirm name',
                multipleMatches: 'Multiple matches', stkInProgress: 'STK in progress',
                searchInvalid: 'Enter an amount or at least four code characters',
                amountMatch: 'Amount match', codeMatch: 'Code match',
            });
            window.__write_number = (element, number) => element.val(number);
            window.__read_number = element => Number(element.val() || 0);
            window.calculate_balance_due = () => {};
            window.resetMpesaRowState = row => {
                for (const selector of ['.checkout_request_id', '.mpesa_payment_id', '.mpesa_receipt_number', '.mpesa_status', '.mpesa-payer-details']) {
                    row.querySelector(selector).value = '';
                }
                row.querySelector('.mpesa-payer-details').textContent = '';
                row.querySelector('.payment-amount').readOnly = false;
                row.querySelector('.clear-mpesa-receipt').classList.add('hide');
                delete row.dataset.c2bAutoSelected;
            };
            window.toastr = { error: message => { window.lastError = message; }, info: message => { window.lastInfo = message; } };
            window.setInterval = callback => { window.scan = callback; return 1; };
            window.clearInterval = () => {};
            window.receipts = [];
            window.requests = [];
            window.fetch = async (url, options) => {
                window.requests.push(String(url));
                if (window.restrictLocation && new URL(url).searchParams.get('location_id') !== '1') {
                    return { ok: true, json: async () => ({ receipts: [] }) };
                }
                if (window.holdRequest) {
                    return new Promise((resolve, reject) => {
                        window.releaseRequest = () => resolve({ ok: true, json: async () => ({ receipts: window.receipts }) });
                        options.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
                    });
                }
                return { ok: true, json: async () => ({ receipts: window.receipts }) };
            };
            document.getElementById('pos-save').addEventListener('click', () => { window.finalized = true; });
        });
        await page.addScriptTag({ path: path.join(root, 'public/js/pos-mpesa-receipts.js') });
        await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));
        const reset = async receipts => page.evaluate(receipts => {
            $('#modal_payment').trigger('hidden.bs.modal');
            document.getElementById('payment_rows_div').innerHTML = rowHtml;
            document.getElementById('location_id').value = '1';
            document.getElementById('final_total_input').value = '25';
            window.receipts = receipts;
            window.requests = [];
            window.holdRequest = false;
            window.restrictLocation = false;
            window.finalized = false;
            window.lastInfo = '';
        }, receipts);
        const open = async () => {
            await page.evaluate(() => $('#modal_payment').trigger('shown.bs.modal'));
            await page.waitForFunction(() => window.requests.length > 0);
        };
        const receipt = { id: 1, amount: '25.00', mpesa_receipt_number: 'RECEIPT001', payer_name: 'Jane Customer' };

        await reset([receipt]);
        await open();
        await page.waitForFunction(() => document.querySelector('.mpesa_payment_id').value === '1');
        assert.equal(await page.$eval('.mpesa-payer-details', el => el.textContent), 'Payer: Jane Customer — Confirm name');
        assert.equal(await page.evaluate(() => window.finalized), false);
        await page.click('.clear-mpesa-receipt');
        assert.equal(await page.$eval('.mpesa_payment_id', el => el.value), '');
        await page.evaluate(() => window.scan());
        assert.equal(await page.$eval('.mpesa_payment_id', el => el.value), '');

        await reset([receipt]);
        await open();
        await page.waitForFunction(() => document.querySelector('.mpesa_payment_id').value === '1');
        await page.evaluate(() => {
            window.restrictLocation = true;
            const location = document.getElementById('location_id');
            location.value = '2';
            location.dispatchEvent(new Event('change', { bubbles: true }));
        });
        assert.equal(await page.$eval('.mpesa_payment_id', el => el.value), '');

        await reset([receipt, { ...receipt, id: 2, mpesa_receipt_number: 'RECEIPT002', payer_name: 'Other Customer' }]);
        await open();
        await page.waitForSelector('.mpesa-receipt-results button');
        assert.equal(await page.$eval('.mpesa_payment_id', el => el.value), '');
        assert.match(await page.$eval('.mpesa-receipt-results', el => el.textContent), /Multiple matches/);
        await page.click('.mpesa-receipt-results button:nth-of-type(2)');
        assert.equal(await page.$eval('.mpesa_payment_id', el => el.value), '2');
        assert.equal(await page.evaluate(() => window.finalized), false);

        await reset([{ ...receipt, payer_name: '' }]);
        await open();
        await page.waitForSelector('.mpesa-receipt-results button');
        assert.equal(await page.$eval('.mpesa_payment_id', el => el.value), '');
        assert.match(await page.$eval('.mpesa-receipt-results', el => el.textContent), /Name unavailable/);
        await page.click('.mpesa-receipt-results button');
        assert.equal(await page.$eval('.mpesa-payer-details', el => el.textContent), 'Name unavailable');

        await reset([receipt]);
        await page.evaluate(() => { document.querySelector('.payment_row').dataset.mpesaRequestActive = '1'; });
        await page.click('.find-mpesa-receipt');
        await page.waitForSelector('.mpesa-receipt-results button');
        await page.click('.mpesa-receipt-results button');
        assert.equal(await page.$eval('.mpesa_payment_id', el => el.value), '');
        assert.equal(await page.evaluate(() => window.lastInfo), 'STK in progress');

        await reset([receipt]);
        await page.evaluate(() => { window.holdRequest = true; });
        await open();
        await page.evaluate(() => {
            document.getElementById('location_id').value = '2';
            window.releaseRequest();
        });
        await new Promise(resolve => setTimeout(resolve, 50));
        assert.equal(await page.$eval('.mpesa_payment_id', el => el.value), '');
        await page.evaluate(() => {
            window.holdRequest = false;
            const input = document.querySelector('.mpesa-receipt-search');
            input.value = 't001';
            input.dispatchEvent(new Event('input', { bubbles: true }));
        });
        await page.waitForFunction(() => new URL(window.requests.at(-1)).searchParams.get('search') === 'T001');
        await page.waitForSelector('.mpesa-receipt-results button');
        assert.match(await page.$eval('.mpesa-receipt-results', el => el.textContent), /Code match/);
        assert.equal(await page.evaluate(() => new URL(window.requests.at(-1)).searchParams.has('amount')), false);
        assert.equal(await page.evaluate(() => window.finalized), false);

        await page.evaluate(() => {
            window.receipts = [
                { id: 2, amount: '1800.00', mpesa_receipt_number: 'AMOUNTTEST', payer_name: 'Amount Payer' },
                { id: 3, amount: '25.00', mpesa_receipt_number: 'CODEXX1800', payer_name: 'Code Payer' },
            ];
            const input = document.querySelector('.mpesa-receipt-search');
            input.value = '1800';
            input.dispatchEvent(new Event('input', { bubbles: true }));
        });
        await page.waitForFunction(() => new URL(window.requests.at(-1)).searchParams.get('search') === '1800');
        await page.waitForFunction(() => document.querySelectorAll('.mpesa-receipt-results button').length === 2);
        const labels = await page.$$eval('.mpesa-receipt-results button', buttons => buttons.map(button => button.textContent));
        assert.match(labels[0], /Amount match/);
        assert.match(labels[1], /Code match/);
        assert.equal(await page.$eval('.mpesa_payment_id', el => el.value), '');

        const requestCount = await page.evaluate(() => window.requests.length);
        await page.evaluate(() => {
            const input = document.querySelector('.mpesa-receipt-search');
            input.value = 'ABC';
            input.dispatchEvent(new Event('input', { bubbles: true }));
        });
        await new Promise(resolve => setTimeout(resolve, 400));
        assert.equal(await page.evaluate(() => window.requests.length), requestCount);
        assert.match(await page.$eval('.mpesa-receipt-results', el => el.textContent), /at least four/);

        await page.evaluate(() => {
            window.originalFetch = window.fetch;
            window.fetch = (url, options) => {
                if (new URL(url).searchParams.get('search') === 'ABCD') {
                    return new Promise(resolve => { window.releaseOld = () => resolve({
                        ok: true, json: async () => ({ receipts: [{ id: 8, amount: '25', mpesa_receipt_number: 'ABCD9999' }] }),
                    }); });
                }
                return window.originalFetch(url, options);
            };
            const input = document.querySelector('.mpesa-receipt-search');
            input.value = 'ABCD';
            input.dispatchEvent(new Event('input', { bubbles: true }));
        });
        await page.waitForFunction(() => typeof window.releaseOld === 'function');
        await page.evaluate(() => {
            const input = document.querySelector('.mpesa-receipt-search');
            input.value = '1800';
            input.dispatchEvent(new Event('input', { bubbles: true }));
        });
        await page.waitForFunction(() => document.querySelectorAll('.mpesa-receipt-results button').length === 2);
        await page.evaluate(() => { window.releaseOld(); window.fetch = window.originalFetch; });
        await new Promise(resolve => setTimeout(resolve, 50));
        assert.equal(await page.$$eval('.mpesa-receipt-results button', buttons => buttons.length), 2);

        await reset([receipt]);
        await page.evaluate(() => {
            document.getElementById('payment_rows_div').insertAdjacentHTML('beforeend', rowHtml);
            $('#modal_payment').trigger('shown.bs.modal');
        });
        assert.equal(await page.evaluate(() => window.requests.length), 0);

        await reset([receipt]);
        await page.evaluate(() => { window.holdRequest = true; });
        await open();
        await page.evaluate(() => $('#modal_payment').trigger('hidden.bs.modal'));
        await new Promise(resolve => setTimeout(resolve, 50));
        assert.equal(await page.$eval('.mpesa_payment_id', el => el.value), '');
    } finally {
        await browser.close();
    }
});
