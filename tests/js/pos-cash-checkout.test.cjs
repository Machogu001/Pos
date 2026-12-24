const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const publicJs = path.resolve(__dirname, '../../public/js');

async function setup(browser, fixture = {}) {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setRequestInterception(true);
    page.on('request', request => request.respond({
        status: 200, contentType: 'text/html', body: '<html><body></body></html>',
    }));
    await page.goto('http://pos-test.local/');
    await page.setContent(`<form id="add_pos_sell_form" action="/save">
        <input id="location_id" value="1"><input id="is_credit_sale" value="0">
        <input id="is_suspend" value="0"><input id="final_total_input" value="25">
        <input id="search_product">
        <table id="pos_table"><tbody><tr class="product_row"><td>Product</td></tr></tbody></table>
        <button type="button" class="pos-express-finalize" data-pay_method="cash">Cash</button>
        <button type="button" id="pos-finalize">Checkout</button>
        <div id="modal_payment" style="display:none" data-cash-label="Cash received"
             data-cash-required="Enter cash" data-cash-balance-required="Complete balance">
            <div id="payment_rows_div">
                <div class="payment_row">
                    <label class="payment-amount-label" data-default-label="Amount:*">Amount:*</label>
                    <input class="payment-amount" name="payment[0][amount]" required value="25">
                    <input type="hidden" class="pos-cash-tendered" name="payment[0][cash_tendered]" value="">
                    <select class="payment_types_dropdown" name="payment[0][method]" id="method_0">
                        <option value="cash">Cash</option><option value="card">Card</option><option value="mpesa">M-Pesa</option>
                    </select>
                </div>
            </div>
            <input id="payment_row_index" value="1"><input type="checkbox" id="mpesa_multipay">
            <button type="button" id="add-payment-row">Add</button>
            <input id="total_paying_input" value="25"><input id="in_balance_due" value="0">
            <div id="change_return_payment_data" class="hide">
                <select id="change_return_method" name="payment[change_return][method]">
                    <option value="cash">Cash</option><option value="card">Card</option>
                </select>
            </div>
            <input id="change_return" name="change_return" value="0"><span class="change_return_span"></span>
            <div id="mpesa_retained_excess_data" class="hide"><span class="mpesa_retained_excess_span"></span></div>
            <button type="submit" id="pos-save">Finalize</button>
        </div>${fixture.inside || ''}</form>${fixture.outside || ''}`);
    await page.addScriptTag({ path: path.join(publicJs, 'vendor.js') });
    await page.evaluate(() => {
        window.LANG = { something_went_wrong: 'Error', paid_amount_is_less_than_payable: 'Short payment' };
        window.toasts = [];
        window.toastr = { error: message => toasts.push(message), warning: message => toasts.push(message) };
        window.__read_number = element => Number(element.val()) || 0;
        window.__write_number = (element, value) => element.val(value);
        window.__currency_trans_from_en = value => String(value);
        window.__highlight = () => {};
        window.__select2 = () => {};
        window.moment_date_format = 'YYYY-MM-DD';
        window.moment_time_format = 'HH:mm';
        window.base_path = '/pos/public';
        window.confirm = () => true;
        window.confirmAction = message => Promise.resolve(window.confirm(message));
        window.posts = [];
        $.fn.modal = function(action) {
            if (action === 'show') {
                this.trigger('show.bs.modal').addClass('in').show().trigger('shown.bs.modal');
            } else {
                this.removeClass('in').hide();
            }
            return this;
        };
        $.ajax = options => {
            if (options.url === '/pos/public/sells/pos/get_payment_row') {
                options.success(`<div class="payment_row">
                    <label class="payment-amount-label" data-default-label="Amount:*">Amount:*</label>
                    <input class="payment-amount" name="payment[1][amount]" required value="0">
                    <input type="hidden" class="pos-cash-tendered" name="payment[1][cash_tendered]" value="">
                    <select class="payment_types_dropdown" name="payment[1][method]" id="method_1">
                        <option value="cash">Cash</option><option value="card">Card</option><option value="mpesa">M-Pesa</option>
                    </select></div>`);
            } else if (options.url === '/save') {
                posts.push(options.data);
            }
        };
    });
    await page.addScriptTag({ path: path.join(publicJs, 'pos.js') });
    await page.waitForFunction(() => window.pos_form_validator);
    assert.deepEqual(errors, []);
    return page;
}

async function setupManualChangeApproval(browser, retainExcess = false) {
    const page = await setup(browser);
    await page.evaluate(retainExcess => {
        $('#add_pos_sell_form').append('<input id="customer_id" name="contact_id" value="7">' +
            '<div id="pos_mpesa_supervisor_approval" data-url="/approval" data-title="Supervisor approval" ' +
            'data-password="Password or PIN" data-invalid="Invalid" data-unavailable="Unavailable"></div>');
        $('#location_id').attr('name', 'location_id');
        $('#final_total_input').attr('name', 'final_total');
        document.getElementById('modal_payment').dataset.bcRetainMpesaExcess = retainExcess ? '1' : '0';
        document.getElementById('modal_payment').dataset.receiptMessages = JSON.stringify({
            giveChange: 'Are you giving :amount cash change?', approvalChanged: 'Sale changed',
            approvalUnavailable: 'Approval unavailable', yes: 'Yes', no: 'No',
        });
        $('#method_0').val('mpesa').trigger('change');
        $('.payment_row').first().append(
            '<input class="mpesa_payment_id" name="payment[0][mpesa_payment_id]" value="9">' +
            '<input class="mpesa_receipt_number" name="payment[0][mpesa_receipt_number]" value="MANUAL1">' +
            '<input class="checkout_request_id" name="payment[0][checkout_request_id]" value="">'
        );
        $('.payment-amount').val('30').prop('readonly', true).trigger('change');
        window.approvalRequests = [];
        window.resetMpesaRowState = row => {
            $(row).find('.mpesa_payment_id, .mpesa_receipt_number, .checkout_request_id').val('');
            $(row).find('.payment-amount').prop('readonly', false);
        };
        const ajax = $.ajax;
        $.ajax = options => {
            if (options.url !== '/approval') return ajax(options);
            approvalRequests.push(options.data);
            const result = $.Deferred();
            if (options.data.password === '654321') {
                result.resolve({ success: true, token: 'approved-mpesa-token' });
            } else {
                result.reject({ responseJSON: { message: 'Invalid supervisor password or PIN' } });
            }
            return result.promise();
        };
        $('#modal_payment').modal('show');
    }, retainExcess);
    await page.addStyleTag({ path: path.resolve(publicJs, '../css/sweetalert2.min.css') });
    await page.addScriptTag({ path: path.join(publicJs, 'sweetalert2.min.js') });
    await page.addScriptTag({ path: path.join(publicJs, 'pos-supervisor.js') });
    await page.addScriptTag({ path: path.join(publicJs, 'pos-mpesa-receipts.js') });
    await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));
    return page;
}

test('POS navigation confirms recovery limitations while browser unload remains protected', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser, {
            inside: '<div id="pos_sale_recovery" data-key="recovery-test" data-error="Recovery failed" ' +
                'data-leave-confirm="Items are recoverable in this tab, not a saved draft. Payment details are not restored." ' +
                'data-leave-unsaved-confirm="Items could not be saved. Leaving may lose the sale."></div>',
            outside: '<a id="leave-pos" href="/other">Leave</a>' +
                '<a id="open-new-tab" href="/other" target="_blank">Open</a>' +
                '<a id="page-anchor" href="#details">Details</a>',
        });
        await page.evaluate(() => {
            LANG.sure = 'Browser warning';
            toastr.info = () => {};
            window.messages = [];
            window.confirmLeave = false;
            window.confirmAction = message => {
                messages.push(message);
                return Promise.resolve(confirmLeave);
            };
        });
        await page.addScriptTag({ path: path.join(publicJs, 'pos-sale-recovery.js') });
        await page.waitForFunction(() => window.posSaleRecovery);

        assert.deepEqual(await page.evaluate(() => {
            const results = [];
            document.addEventListener('click', event => {
                if (event.target.id === 'open-new-tab' || event.target.id === 'page-anchor') {
                    results.push(event.defaultPrevented);
                    event.preventDefault();
                }
            });
            document.getElementById('open-new-tab').click();
            document.getElementById('page-anchor').click();
            return results;
        }), [false, false]);
        assert.equal(await page.evaluate(() => messages.length), 0);

        assert.equal(await page.evaluate(() => {
            const config = document.getElementById('pos_sale_recovery');
            const message = config.getAttribute('data-leave-confirm');
            config.removeAttribute('data-leave-confirm');
            let prevented;
            document.addEventListener('click', event => {
                if (event.target.id === 'leave-pos') {
                    prevented = event.defaultPrevented;
                    event.preventDefault();
                }
            }, { once: true });
            document.getElementById('leave-pos').click();
            config.setAttribute('data-leave-confirm', message);
            return prevented;
        }), false);

        await page.click('#leave-pos');
        await page.waitForFunction(() => messages.length === 1);
        assert.match(await page.evaluate(() => messages[0]), /not a saved draft/);
        assert.equal(await page.evaluate(() => window.location.pathname), '/');
        assert.equal(await page.evaluate(() => window.onbeforeunload()), 'Browser warning');
        assert.ok(await page.evaluate(() => sessionStorage.getItem('recovery-test')));

        await page.evaluate(() => { window.confirmLeave = true; });
        let nativeDialogs = 0;
        page.on('dialog', async dialog => { nativeDialogs++; await dialog.dismiss(); });
        await Promise.all([page.waitForNavigation(), page.click('#leave-pos')]);
        assert.equal(new URL(page.url()).pathname, '/other');
        assert.equal(nativeDialogs, 0);
        assert.ok(await page.evaluate(() => sessionStorage.getItem('recovery-test')));
    } finally {
        await browser.close();
    }
});

test('POS navigation warns when recovery storage is unavailable', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser, {
            inside: '<div id="pos_sale_recovery" data-key="recovery-test" data-error="Recovery failed" ' +
                'data-leave-confirm="Saved" data-leave-unsaved-confirm="Items could not be saved. Leaving may lose the sale."></div>',
            outside: '<a id="leave-pos" href="/other">Leave</a>',
        });
        await page.addScriptTag({ path: path.join(publicJs, 'pos-sale-recovery.js') });
        await page.waitForFunction(() => window.posSaleRecovery);
        await page.evaluate(() => {
            Storage.prototype.setItem = function() { throw new Error('Storage unavailable'); };
            window.messages = [];
            window.confirmAction = message => { messages.push(message); return Promise.resolve(false); };
        });
        await page.click('#leave-pos');
        await page.waitForFunction(() => messages.length === 1);
        assert.match(await page.evaluate(() => messages[0]), /could not be saved/);
        assert.equal(await page.evaluate(() => window.location.pathname), '/');
        assert.deepEqual(await page.evaluate(() => toasts), ['Recovery failed']);
    } finally {
        await browser.close();
    }
});

test('location changes select location defaults and BC customer routing keeps the chosen customer', async () => {
    const defaults = {
        1: { customer: { id: 11, name: 'Branch A customer', shipping_address: 'A', pay_term_number: 3, pay_term_type: 'days', bc_location_code: 'A' }, unavailable: false },
        2: { customer: { id: 22, name: 'Branch B customer', shipping_address: 'B', pay_term_number: 7, pay_term_type: 'days', bc_location_code: 'B' }, unavailable: false },
        3: { customer: null, unavailable: false },
    };
    const routing = {
        locations: { A: { id: 1, name: 'A', allowed: true }, B: { id: 2, name: 'B', allowed: true } },
        attributes: {}, fallbackId: '1', fallbackName: 'A', defaultCustomerLocation: 'A',
    };
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser, {
            inside: '<input id="default_customer_id" value="11"><input id="default_customer_name" value="Branch A customer">' +
                '<input id="default_customer_balance" value=""><input id="default_customer_address" value="A">' +
                '<input id="default_customer_pay_term_number" value="3"><input id="default_customer_pay_term_type" value="days">' +
                '<input id="default_selling_price_group" value=""><input id="pay_term_number"><input id="pay_term_type">' +
                '<input id="shipping_address"><select id="customer_id" name="contact_id" required><option value="">Select</option></select>',
            outside: '<select id="select_location_id"><option value="1">A</option><option value="2">B</option><option value="3">C</option></select>' +
                '<div id="bc-sale-branch-label"></div><div id="pos_default_customer_warning" class="hide"></div>' +
                `<script type="application/json" id="pos_location_customer_defaults">${JSON.stringify(defaults)}</script>` +
                `<script type="application/json" id="bc-branch-routing">${JSON.stringify(routing)}</script>`,
        });
        await page.evaluate(() => { window.pos_total_row = () => {}; });
        assert.equal(await page.$eval('#customer_id', el => el.value), '11');
        await page.evaluate(() => $('#select_location_id').val('2').trigger('change'));
        assert.equal(await page.$eval('#customer_id', el => el.value), '22');
        assert.equal(await page.$eval('#pay_term_number', el => el.value), '7');
        assert.equal(await page.$eval('#shipping_address', el => el.value), 'B');
        await page.evaluate(() => {
            $('tr.product_row').remove();
            const event = $.Event('select2:selecting');
            event.params = { args: { data: { id: 99, bc_location_code: 'A' } } };
            $('#customer_id').trigger(event);
            $('#customer_id').append(new Option('Chosen customer', '99', true, true)).trigger('change');
        });
        assert.equal(await page.$eval('#location_id', el => el.value), '1');
        assert.equal(await page.$eval('#customer_id', el => el.value), '99');
        await page.evaluate(() => $('#select_location_id').val('3').trigger('change'));
        assert.equal(await page.$eval('#customer_id', el => el.value), '');
        assert.equal(await page.$eval('#customer_id', el => el.validity.valueMissing), true);
        assert.equal(await page.$eval('#shipping_address', el => el.value), '');
    } finally {
        await browser.close();
    }
});

test('POS restores the configured default customer or leaves it blank when switched off', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(() => {
            $('#add_pos_sell_form').append(
                '<input id="default_customer_id" value="42"><input id="default_customer_name" value="Customer A">' +
                '<input id="default_customer_balance" value="0"><input id="default_customer_address" value="">' +
                '<select id="customer_id" name="contact_id" required><option value="">Select</option><option value="7">Other</option></select>'
            );
            set_default_customer();
        });
        assert.equal(await page.$eval('#customer_id', el => el.value), '42');
        await page.evaluate(() => {
            $('#customer_id').val('7');
            set_default_customer();
        });
        assert.equal(await page.$eval('#customer_id', el => el.value), '42');
        await page.evaluate(() => {
            $('#default_customer_id').val('');
            set_default_customer();
        });
        assert.equal(await page.$eval('#customer_id', el => el.value), '');
        assert.equal(await page.$eval('#customer_id', el => el.validity.valueMissing), true);
    } finally {
        await browser.close();
    }
});

test('changing a customer branch keeps items on cancellation and switches only after confirmation', async () => {
    const routing = {
        locations: { B: { id: 2, name: 'B', allowed: true } },
        attributes: {}, fallbackId: '1', fallbackName: 'A', defaultCustomerLocation: '',
    };
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser, {
            inside: '<input id="default_customer_id" value="11"><input id="default_customer_name" value="Original">' +
                '<select id="customer_id"><option value="11">Original</option></select>',
            outside: '<select id="select_location_id"><option value="1">A</option><option value="2">B</option></select>' +
                `<script type="application/json" id="bc-branch-routing">${JSON.stringify(routing)}</script>`,
        });
        await page.evaluate(() => {
            window.pos_total_row = () => {};
            window.confirmAction = () => new Promise(resolve => { window.answerBranch = resolve; });
            window.selectBranchCustomer = () => {
                const event = $.Event('select2:selecting');
                event.params = { args: { data: { id: 99, text: 'Customer B', bc_location_code: 'B' } } };
                $('#customer_id').trigger(event);
                return event.isDefaultPrevented();
            };
        });
        assert.equal(await page.evaluate(() => selectBranchCustomer()), true);
        assert.equal(await page.$eval('#location_id', el => el.value), '1');
        await page.evaluate(() => answerBranch(false));
        await page.evaluate(() => Promise.resolve());
        assert.equal(await page.$$('#pos_table tr.product_row').then(rows => rows.length), 1);
        assert.equal(await page.evaluate(() => selectBranchCustomer()), true);
        await page.evaluate(() => answerBranch(true));
        await page.waitForFunction(() => document.querySelector('#customer_id').value === '99');
        assert.equal(await page.$eval('#location_id', el => el.value), '2');
        assert.equal(await page.$$('#pos_table tr.product_row').then(rows => rows.length), 0);
    } finally {
        await browser.close();
    }
});

test('change-return account defaults follow configured, location and payment fallbacks without bypassing cash rules', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(() => {
            window.initialize_printer = () => {};
            $('#change_return_method').addClass('payment_types_dropdown');
            $('#change_return_payment_data').append(
                '<select id="change_return_account" data-change-account="" data-payment-account="3" ' +
                'data-default-account-error="Default change account is unavailable">' +
                '<option value="">None</option><option value="1">Branch A</option>' +
                '<option value="2">Branch B</option><option value="3">Payment fallback</option>' +
                '<option value="4">Change mapping</option></select>'
            );
            $('form').prepend('<select id="select_location_id"><option value="1">A</option><option value="2">B</option></select>');
            $('#select_location_id option[value="1"]').data('default_payment_accounts', {
                cash: { is_enabled: '1', account: '1' },
            });
            $('#select_location_id option[value="2"]').data('default_payment_accounts', {
                cash: { is_enabled: 1, account: '2' },
            });
            set_location();
        });
        assert.equal(await page.$eval('#change_return_account', element => element.value), '1');
        await page.evaluate(() => { $('#select_location_id').val('2'); set_location(); });
        assert.equal(await page.$eval('#change_return_account', element => element.value), '2');
        await page.evaluate(() => {
            $('#change_return_account').attr('data-change-account', '4');
            $('#change_return_method').val('card').trigger('change');
        });
        assert.equal(await page.$eval('#change_return_account', element => element.value), '4');
        await page.evaluate(() => {
            $('#change_return_account').attr('data-change-account', '');
            $('#select_location_id option:selected').data('default_payment_accounts', {
                cash: { is_enabled: '0', account: '2' },
            });
            set_location();
        });
        assert.equal(await page.$eval('#change_return_account', element => element.value), '3');
        await page.evaluate(() => {
            $('#select_location_id option:selected').data('default_payment_accounts', {
                cash: { is_enabled: 1, account: '2' },
            });
            $('#method_0').val('cash');
            $('.payment-amount').val('30');
            calculate_balance_due();
        });
        assert.equal(await page.$eval('#change_return_method', element => element.value), 'cash');
        assert.equal(await page.$eval('#change_return_account', element => element.value), '2');
        assert.equal(await page.$eval('#change_return', element => element.value), '5');
        await page.evaluate(() => {
            $('#change_return_account').attr('data-change-account', '9999');
            $('#change_return_method').trigger('change');
        });
        assert.equal(await page.$eval('#change_return_account', element => element.value), '');
        assert.match(await page.evaluate(() => toasts.at(-1)), /Default change account is unavailable/);
    } finally {
        await browser.close();
    }
});

test('optional checkout fields stay hidden across payment modes without losing mappings, notes or change', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        for (const enabled of [false, true]) {
            const page = await setup(browser);
            await page.addStyleTag({ path: path.resolve(__dirname, '../../public/css/vendor.css') });
            await page.evaluate(enabled => {
                const attributes = 'data-pos-optional-payment-fields' + (enabled ? '' : ' class="hide" hidden');
                $('#location_id').data('default_payment_accounts', {
                    cash: { account: '1' }, card: { account: '2' }, mpesa: { account: '3' },
                });
                $('#payment_rows_div .payment_row').append(
                    '<input type="hidden" class="payment_row_index" value="0">' +
                    '<div ' + attributes + '><div class="form-group">' +
                    '<select class="account-dropdown" id="account_0" name="payment[0][account_id]">' +
                    '<option value="1">Cash</option><option value="2">Bank</option><option value="3">M-Pesa</option>' +
                    '</select><p class="help-block">Account mapping help</p></div></div>' +
                    '<div ' + attributes + '><textarea id="note_0" name="payment[0][note]">Saved payment note</textarea></div>'
                );
                $('#change_return_method').wrap('<div ' + attributes + '></div>').after(
                    '<select id="change_return_account" name="payment[change_return][account_id]"><option value="1">Cash</option></select>'
                );
                $('#modal_payment').append('<div ' + attributes + '>' +
                    '<textarea id="sale_note" name="sale_note">Saved sale note</textarea>' +
                    '<textarea id="staff_note" name="staff_note">Saved staff note</textarea></div>').show();
            }, enabled);
            for (const [method, account] of [['cash', '1'], ['card', '2'], ['mpesa', '3']]) {
                const result = await page.evaluate(method => {
                    $('#method_0').val(method).trigger('change');
                    $('.payment-amount').first().val('30');
                    calculate_balance_due();
                    return {
                        visible: ['account_0', 'note_0', 'sale_note', 'staff_note', 'change_return_method', 'change_return_account']
                            .map(id => document.getElementById(id).checkVisibility()),
                        account: $('#account_0').val(),
                        change: Number($('#change_return').val()),
                        fields: Object.fromEntries($('#add_pos_sell_form').serializeArray().map(field => [field.name, field.value])),
                    };
                }, method);
                assert.deepEqual(result.visible, Array(6).fill(enabled), method);
                assert.equal(result.account, account);
                assert.equal(result.change, 5);
                assert.equal(result.fields['payment[0][account_id]'], account);
                assert.equal(result.fields['payment[0][note]'], 'Saved payment note');
                assert.equal(result.fields['payment[change_return][method]'], 'cash');
                assert.equal(result.fields.sale_note, 'Saved sale note');
                assert.equal(result.fields.staff_note, 'Saved staff note');
            }
            await page.close();
        }
    } finally {
        await browser.close();
    }
});

test('manual M-Pesa excess asks about cash change, then requires a supervisor PIN before finalization', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setupManualChangeApproval(browser);
        await page.click('#pos-save');
        await page.waitForSelector('.swal2-confirm');
        assert.match(await page.$eval('.swal2-title', title => title.textContent), /giving 5 cash change/);
        assert.equal(await page.evaluate(() => posts.length), 0);
        await page.click('.swal2-cancel');
        await page.waitForFunction(() => !document.querySelector('.swal2-container'));
        assert.equal(await page.evaluate(() => approvalRequests.length), 0);
        assert.equal(await page.evaluate(() => posts.length), 0);

        await page.click('#pos-save');
        await page.waitForSelector('.swal2-confirm');
        await page.click('.swal2-confirm');
        await page.waitForSelector('#pos-supervisor-password');
        await page.type('#pos-supervisor-password', 'wrong');
        await page.click('.swal2-confirm');
        await page.waitForFunction(() => document.querySelector('.swal2-validation-message')?.textContent.includes('Invalid supervisor'));
        assert.equal(await page.evaluate(() => posts.length), 0);
        await page.$eval('#pos-supervisor-password', input => { input.value = ''; });
        await page.type('#pos-supervisor-password', '654321');
        await page.keyboard.press('Enter');
        await page.waitForFunction(() => posts.length === 1);
        const post = new URLSearchParams(await page.evaluate(() => posts[0]));
        assert.equal(post.get('mpesa_change_given'), '1');
        assert.equal(post.get('mpesa_change_approval'), 'approved-mpesa-token');
        assert.equal(post.get('change_return'), '5');
        assert.equal(post.get('payment[0][amount]'), '30');
        const approval = await page.evaluate(() => approvalRequests.at(-1));
        assert.equal(approval.action, 'mpesa_overpayment');
        assert.equal(approval.contact_id, '7');
        assert.equal(approval.final_total, 25);
        assert.equal(approval.change_return, 5);
        assert.equal(approval['payment[0][mpesa_payment_id]'], '9');
    } finally {
        await browser.close();
    }
});

test('switch-off manual M-Pesa excess requires approval but is retained without cash change', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setupManualChangeApproval(browser, true);
        assert.equal(await page.$eval('#change_return', input => input.value), '0');
        assert.equal(await page.$eval('.mpesa_retained_excess_span', span => span.textContent), '5');
        assert.equal(await page.$eval('#mpesa_retained_excess_data', div => div.classList.contains('hide')), false);
        await page.click('#pos-save');
        await page.waitForSelector('#pos-supervisor-password');
        assert.equal(await page.evaluate(() => posts.length), 0);
        await page.type('#pos-supervisor-password', '654321');
        await page.keyboard.press('Enter');
        await page.waitForFunction(() => posts.length === 1);
        const post = new URLSearchParams(await page.evaluate(() => posts[0]));
        assert.equal(post.get('change_return'), '0');
        assert.equal(post.get('payment[0][amount]'), '30');
        assert.equal(post.get('mpesa_excess_retained'), '1');
        assert.equal(post.get('mpesa_change_given'), null);
        assert.equal((await page.evaluate(() => approvalRequests[0])).change_return, 0);
    } finally {
        await browser.close();
    }
});

test('retained split-payment excess uses the remaining balance and changing disposition invalidates approval', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setupManualChangeApproval(browser, true);
        await page.evaluate(() => {
            $('#payment_rows_div').append('<div class="payment_row">' +
                '<input class="payment-amount" name="payment[1][amount]" value="10">' +
                '<select class="payment_types_dropdown" name="payment[1][method]"><option value="card">Card</option></select></div>');
            $('.payment-amount').first().val('20').trigger('change');
        });
        assert.equal(await page.$eval('.mpesa_retained_excess_span', span => span.textContent), '5');
        await page.click('#pos-save');
        await page.waitForSelector('#pos-supervisor-password');
        await page.evaluate(() => { document.getElementById('modal_payment').dataset.bcRetainMpesaExcess = '0'; });
        await page.type('#pos-supervisor-password', '654321');
        await page.keyboard.press('Enter');
        await page.waitForFunction(() => toasts.includes('Sale changed'));
        assert.equal(await page.evaluate(() => posts.length), 0);
        assert.equal(await page.$('input[name="mpesa_change_approval"]'), null);
    } finally {
        await browser.close();
    }
});

test('disabled POS credit rejects forged finalization and explicit enable permits credit checkout', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(() => {
            $('#is_credit_sale').attr({ name: 'is_credit_sale', 'data-disabled': '1', 'data-disabled-message': 'Credit disabled' }).val('1');
            $('#modal_payment').modal('show');
            $('.payment-amount').val('25');
        });
        await page.click('#pos-save');
        assert.equal(await page.evaluate(() => posts.length), 0);
        assert.equal(await page.evaluate(() => toasts.includes('Credit disabled')), true);
        await page.evaluate(() => {
            $('#is_credit_sale').val('0');
            $('#modal_payment').modal('hide');
            $('button[data-pay_method="cash"]').attr('data-pay_method', 'credit_sale');
        });
        await page.click('button[data-pay_method="credit_sale"]');
        assert.equal(await page.evaluate(() => posts.length), 0);
        await page.evaluate(() => $('#is_credit_sale').attr('data-disabled', '0'));
        await page.click('button[data-pay_method="credit_sale"]');
        await page.waitForFunction(() => posts.length === 1);
        assert.equal(new URLSearchParams(await page.evaluate(() => posts[0])).get('is_credit_sale'), '1');
    } finally {
        await browser.close();
    }
});

test('BC checkout failures show the complete error as plain text in the persistent BC popup', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setupManualChangeApproval(browser);
        const layout = fs.readFileSync(path.resolve(__dirname, '../../resources/views/layouts/app.blade.php'), 'utf8');
        const start = layout.indexOf('            window.showBusinessCentralError = function(message, notice) {');
        const end = layout.indexOf('        </script>', start);
        assert.ok(start >= 0 && end > start);
        await page.addScriptTag({ content: layout.slice(start, end) });
        await page.addStyleTag({ path: path.resolve(publicJs, '../css/vendor.css') });
        await page.evaluate(() => {
            // A nested checkout window must not cover an error acknowledgement.
            $('#modal_payment').addClass('modal in').css({ display: 'block', zIndex: 1070 });
        });
        const messages = [
            'Posting Date is not within your range of allowed posting dates.',
            'Check the posting group. '.repeat(60) + '\nField <b class="bc-field">Item No.</b> must be set. End of BC error.',
        ];
        for (const message of messages) {
            await page.evaluate(message => {
                window.playWarning = () => {};
                $('.payment-amount').first().val('25').trigger('change');
                const ajax = $.ajax;
                $.ajax = options => {
                    if (options.url === '/save') {
                        options.success({
                            success: 0, integration: 'business_central', msg: message,
                            business_central_notice: 'Sale was not saved in POS.',
                        });
                    } else {
                        return ajax(options);
                    }
                };
            }, message);
            await page.click('#pos-save');
            await page.waitForSelector('.swal2-html-container', { visible: true });
            assert.equal(await page.$eval('.swal2-title', title => title.textContent), 'Business Central Sync Failed');
            assert.equal(await page.$eval('.swal2-html-container', detail => detail.textContent), message);
            assert.equal(await page.$('.swal2-html-container .bc-field'), null);
            assert.equal(await page.$eval('.swal2-html-container', detail => detail.style.whiteSpace), 'pre-wrap');
            assert.equal(await page.$eval('.swal2-footer', footer => footer.textContent), 'Sale was not saved in POS.');
            assert.equal(await page.$eval('.swal2-confirm', button => {
                const rect = button.getBoundingClientRect();
                return document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2) === button;
            }), true, 'BC error acknowledgement must be above the payment window');
            await page.click('.swal2-confirm');
            await page.waitForFunction(() => !document.querySelector('.swal2-container'));
        }
        const message = messages.at(-1);
        const fallback = await page.evaluate(message => {
            window.Swal = undefined;
            window.toastr.warning = (text, title, options) => { window.bcFallback = { text, title, options }; };
            window.showBusinessCentralError(message);
            return window.bcFallback;
        }, message);
        assert.equal(fallback.text, message);
        assert.equal(fallback.options.escapeHtml, true);
        assert.equal(fallback.options.timeOut, 0);
    } finally {
        await browser.close();
    }
});

test('changing a manual M-Pesa sale while supervisor approval is open prevents posting with the stale approval', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setupManualChangeApproval(browser);
        await page.click('#pos-save');
        await page.waitForSelector('.swal2-confirm');
        await page.click('.swal2-confirm');
        await page.waitForSelector('#pos-supervisor-password');
        await page.evaluate(() => $('#customer_id').val('8'));
        await page.type('#pos-supervisor-password', '654321');
        await page.click('.swal2-confirm');
        await page.waitForFunction(() => toasts.includes('Sale changed'));
        await page.waitForFunction(() => !document.querySelector('.swal2-container'));
        assert.equal(await page.evaluate(() => posts.length), 0);
        assert.equal(await page.$('input[name="mpesa_change_approval"]'), null);
        await page.click('#pos-save');
        await page.waitForSelector('.swal2-confirm');
        await page.click('.swal2-confirm');
        await page.waitForSelector('#pos-supervisor-password');
        await page.type('#pos-supervisor-password', '654321');
        await page.click('.swal2-confirm');
        await page.waitForFunction(() => posts.length === 1);
        assert.equal(await page.evaluate(() => approvalRequests.at(-1).contact_id), '8');
    } finally {
        await browser.close();
    }
});

test('exact manual M-Pesa and cash-only excess do not request M-Pesa supervisor approval', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setupManualChangeApproval(browser);
        await page.evaluate(() => $('.payment-amount').val('25').trigger('change'));
        await page.click('#pos-save');
        assert.equal(await page.evaluate(() => posts.length), 1);
        assert.equal(await page.evaluate(() => approvalRequests.length), 0);
        assert.equal(await page.$('.swal2-container'), null);
        await page.evaluate(() => {
            enable_pos_form_actions();
            $('#method_0').val('cash').trigger('change');
            $('.mpesa_payment_id, .mpesa_receipt_number').val('');
            $('.payment-amount').val('30').trigger('input').trigger('change');
        });
        await page.click('#pos-save');
        assert.equal(await page.evaluate(() => posts.length), 2);
        assert.equal(await page.evaluate(() => approvalRequests.length), 0);
    } finally {
        await browser.close();
    }
});

test('split payments require approval when a manual M-Pesa receipt exceeds the remaining payable amount', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setupManualChangeApproval(browser);
        await page.evaluate(() => {
            $('.payment-amount').val('20');
            $('#payment_rows_div').append('<div class="payment_row">' +
                '<input class="payment-amount" name="payment[1][amount]" value="10">' +
                '<select class="payment_types_dropdown" name="payment[1][method]"><option value="card">Card</option></select></div>');
            calculate_balance_due();
        });
        await page.click('#pos-save');
        await page.waitForSelector('.swal2-confirm');
        assert.match(await page.$eval('.swal2-title', title => title.textContent), /giving 5 cash change/);
        await page.click('.swal2-confirm');
        await page.waitForSelector('#pos-supervisor-password');
        await page.type('#pos-supervisor-password', '654321');
        await page.click('.swal2-confirm');
        await page.waitForFunction(() => posts.length === 1);
        const approval = await page.evaluate(() => approvalRequests[0]);
        assert.equal(approval['payment[0][amount]'], '20');
        assert.equal(approval['payment[1][amount]'], '10');
        assert.equal(approval['payment[1][method]'], 'card');
        assert.equal(approval.final_total, 25);
        assert.equal(approval.change_return, 5);
    } finally {
        await browser.close();
    }
});

test('checkout records its recovery state before sending the sale', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser, {
            inside: '<div id="pos_sale_recovery" data-key="checkout-recovery" data-error="Recovery failed"></div>',
        });
        await page.evaluate(() => { toastr.info = () => {}; });
        await page.addScriptTag({ path: path.join(publicJs, 'pos-sale-recovery.js') });
        await page.waitForFunction(() => !!window.posSaleRecovery);
        await page.click('.pos-express-finalize');
        await page.$eval('.payment-amount', input => { input.value = '25'; input.dispatchEvent(new Event('input', { bubbles: true })); });
        await page.click('#pos-save');
        await page.waitForFunction(() => posts.length === 1);
        const snapshot = await page.evaluate(() => JSON.parse(sessionStorage.getItem('checkout-recovery')));
        assert.equal(snapshot.pending, true);
        assert.equal(snapshot.rows.length, 1);
        assert.ok(!JSON.stringify(snapshot).includes('payment[0]'));
    } finally {
        await browser.close();
    }
});

test('cash checkout requires tender, blocks short payment, and sends the calculated change', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.click('[data-pay_method="cash"]');
        assert.equal(await page.$eval('#method_0', input => input.value), 'cash');
        assert.equal(await page.$eval('.payment-amount', input => input.value), '');
        assert.equal(await page.$eval('.payment-amount-label', label => label.textContent), 'Cash received:*');
        assert.equal(await page.evaluate(() => posts.length), 0);

        await page.type('.payment-amount', '20');
        await page.click('#pos-save');
        assert.equal(await page.evaluate(() => posts.length), 0);
        assert.equal(await page.evaluate(() => toasts.at(-1)), 'Complete balance');
        await page.evaluate(() => $('#modal_payment').modal('hide'));
        await page.click('[data-pay_method="cash"]');
        assert.equal(await page.$eval('.payment-amount', input => input.value), '20');

        await page.$eval('.payment-amount', input => { input.value = ''; input.dispatchEvent(new Event('input', { bubbles: true })); });
        await page.type('.payment-amount', '30');
        assert.equal(await page.$eval('#change_return', input => Number(input.value)), 5);
        await page.click('#pos-save');
        assert.equal(await page.evaluate(() => posts.length), 1);
        const data = new URLSearchParams(await page.evaluate(() => posts[0]));
        assert.equal(data.get('payment[0][amount]'), '30');
        assert.equal(data.get('payment[0][cash_tendered]'), '30');
        assert.equal(data.get('change_return'), '5');
        assert.equal(data.get('payment[change_return][method]'), 'cash');
        await page.evaluate(() => {
            $('#modal_payment').modal('hide');
            $('#payment_rows_div .payment_row').removeData('pos-cash-initialized').removeData('pos-payment-method');
            $('.payment-amount').val('25');
        });
        await page.click('[data-pay_method="cash"]');
        assert.equal(await page.$eval('.payment-amount', input => input.value), '');
        await page.type('.payment-amount', '10');
        await page.evaluate(() => {
            $('#modal_payment').modal('hide');
            $('#method_0').val('card').trigger('change');
            $('.payment-amount').val('25');
            $('#method_0').val('cash').trigger('change');
        });
        await page.click('[data-pay_method="cash"]');
        assert.equal(await page.$eval('.payment-amount', input => input.value), '');
    } finally {
        await browser.close();
    }
});

test('split checkout asks for cash in the new row without changing the non-cash amount', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.click('#pos-finalize');
        await page.select('#method_0', 'card');
        await page.$eval('[name="payment[0][amount]"]', input => {
            input.value = '15';
            input.dispatchEvent(new Event('input', { bubbles: true }));
        });

        await page.click('#add-payment-row');
        assert.equal(await page.$eval('[name="payment[1][amount]"]', input => input.value), '');
        await page.type('[name="payment[1][amount]"]', '15');
        assert.equal(await page.$eval('[name="payment[0][amount]"]', input => input.value), '15');
        assert.equal(await page.$eval('#change_return', input => Number(input.value)), 5);
        await page.click('#pos-save');
        const data = new URLSearchParams(await page.evaluate(() => posts[0]));
        assert.equal(data.get('payment[0][method]'), 'card');
        assert.equal(data.get('payment[1][method]'), 'cash');
        assert.equal(data.get('payment[1][cash_tendered]'), '15');
        assert.equal(data.get('change_return'), '5');
    } finally {
        await browser.close();
    }
});

test('a held checkout offers a new sale without reusing the held reference', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser, {
            inside: '<input class="bc-submission-token" data-storage-key="held-checkout-key">',
        });
        await page.evaluate(() => {
            Object.defineProperty(navigator, 'locks', { value: { request: (key, callback) => Promise.resolve().then(callback) } });
            window.startBcPostStatusWatch = () => {};
            window.stopBcPostStatusWatch = () => {};
            window.reset_pos_form = () => { window.saleReset = true; };
            const ajax = $.ajax;
            $.ajax = options => {
                if (options.url !== '/save') return ajax(options);
                options.success({ success: 0, integration: 'business_central', bc_submission_held: true, msg: 'Sale held' });
            };
        });
        await page.click('#pos-finalize');
        await page.select('#method_0', 'card');
        await page.click('#pos-save');
        await page.waitForSelector('#bc-held-sale-warning button');
        const original = await page.$eval('.bc-submission-token', input => input.value);
        assert.match(original, /^[0-9a-f]{32}$/);
        await page.click('#bc-held-sale-warning button');
        await page.waitForFunction(() => window.saleReset === true);
        assert.equal(await page.evaluate(() => sessionStorage.getItem('held-checkout-key')), null);
        const next = await page.evaluate(async () => {
            await bcPrepareSaleSubmission(document.querySelector('#add_pos_sell_form'));
            return document.querySelector('.bc-submission-token').value;
        });
        assert.notEqual(next, original);
    } finally {
        await browser.close();
    }
});

test('a short non-cash payment is not submitted until confirmed', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(() => {
            window.showToast = (type, message) => { window.confirmationToast = { type, message }; };
            window.confirmAction = () => {
                window.confirmations = (window.confirmations || 0) + 1;
                return new Promise(resolve => { window.answerCheckout = resolve; });
            };
        });
        await page.click('#pos-finalize');
        await page.select('#method_0', 'card');
        await page.evaluate(() => {
            $('#in_balance_due').val('5');
            $('#pos-save').trigger('click');
            $('#pos-save').trigger('click');
        });
        assert.equal(await page.evaluate(() => window.confirmations), 1);
        assert.equal(await page.evaluate(() => posts.length), 0);
        await page.evaluate(() => answerCheckout(false));
        await page.evaluate(() => Promise.resolve());
        assert.equal(await page.evaluate(() => posts.length), 0);
        await page.click('#pos-save');
        await page.evaluate(() => {
            document.querySelector('[name="payment[0][amount]"]').value = '20';
            answerCheckout(true);
        });
        await page.waitForFunction(() => window.confirmationToast);
        assert.equal(await page.evaluate(() => posts.length), 0);
        await page.click('#pos-save');
        await page.evaluate(() => answerCheckout(true));
        await page.waitForFunction(() => posts.length === 1);
    } finally {
        await browser.close();
    }
});

test('resetting a sale clears its identity, except during recovery restoration', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser, {
            inside: '<input class="bc-submission-token" data-storage-key="reset-checkout-key">',
        });
        const result = await page.evaluate(async () => {
            const form = document.querySelector('#add_pos_sell_form');
            await bcPrepareSaleSubmission(form);
            const original = form.querySelector('.bc-submission-token').value;
            window.posSaleRecovery = { isRestoring: () => true, clear: () => {} };
            reset_pos_form();
            const duringRestore = sessionStorage.getItem('reset-checkout-key');
            form.querySelector('.bc-submission-token').value = original;
            window.posSaleRecovery.isRestoring = () => false;
            reset_pos_form();
            return { original, duringRestore, afterReset: sessionStorage.getItem('reset-checkout-key') };
        });
        assert.equal(result.duringRestore, result.original);
        assert.equal(result.afterReset, null);
    } finally {
        await browser.close();
    }
});

test('fractional balance and change remain accurate with zero-decimal display settings', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(() => {
            window.__currency_precision = 0;
            window.__write_number = (element, value, pageCurrency, precision = 0) => element.val(Number(value).toFixed(precision));
            window.__currency_trans_from_en = (value, symbol, pageCurrency, precision = 0) => Number(value).toFixed(precision);
        });
        await page.click('[data-pay_method="cash"]');
        await page.type('.payment-amount', '24.99');
        assert.equal(await page.$eval('#in_balance_due', input => Number(input.value)), 0.01);
        await page.click('#pos-save');
        assert.equal(await page.evaluate(() => posts.length), 0);
        await page.$eval('.payment-amount', input => { input.value = ''; input.dispatchEvent(new Event('input', { bubbles: true })); });
        await page.type('.payment-amount', '25.01');
        assert.equal(await page.$eval('#change_return', input => Number(input.value)), 0.01);
        assert.equal(await page.$eval('.change_return_span', span => span.textContent), '0.01');
    } finally {
        await browser.close();
    }
});

test('an exact confirmed M-Pesa receipt completes payment without an extra row', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(() => {
            document.getElementById('modal_payment').dataset.receiptMessages = JSON.stringify({
                loading: 'Loading', failed: 'Failed', used: 'Used', confirmed: 'Confirmed',
                partial: 'Partial', empty: 'Empty', removeExtra: 'Remove extra',
            });
            document.querySelector('#payment_rows_div .payment_row').insertAdjacentHTML('beforeend', `
                <input class="mpesa_payment_id"><input class="mpesa_receipt_number"><input class="mpesa_status">
                <input class="checkout_request_id"><input class="mpesa-phone">
                <button type="button" class="check-mpesa-status">Check</button>
                <span class="mpesa-status-badge"></span><button type="button" class="find-mpesa-receipt">Find</button>
                <div class="mpesa-receipt-picker hide" data-url="/receipts">
                    <input class="mpesa-receipt-search"><div class="mpesa-receipt-results"></div>
                </div>`);
            window.resetMpesaRowState = row => {
                row.querySelector('.mpesa_payment_id').value = '';
                row.querySelector('.payment-amount').readOnly = false;
            };
            window.toastr.info = () => {};
            window.fetch = async url => {
                window.receiptRequestUrl = url;
                return { ok: true, json: async () => ({
                    receipts: [{ id: 1, amount: '25', mpesa_receipt_number: 'RECEIPT1', phone_number: '254700000000' }],
                }) };
            };
        });
        await page.addScriptTag({ path: path.join(publicJs, 'pos-mpesa-receipts.js') });
        await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));
        await page.click('#pos-finalize');
        await page.select('#method_0', 'mpesa');
        await page.click('.find-mpesa-receipt');
        await page.waitForSelector('.mpesa-receipt-results button');
        await page.click('.mpesa-receipt-results button');
        assert.equal(await page.$eval('[name="payment[0][amount]"]', input => input.value), '25');
        assert.equal(await page.$$eval('.payment_row', rows => rows.length), 1);
        assert.equal(await page.evaluate(() => new URL(window.receiptRequestUrl).searchParams.get('amount')), '25');
        assert.equal(await page.$eval('#change_return', input => Number(input.value)), 0);
        await page.click('#pos-save');
        const data = new URLSearchParams(await page.evaluate(() => posts[0]));
        assert.equal(data.get('payment[1][amount]'), null);
        assert.equal(data.get('change_return'), '0');
    } finally {
        await browser.close();
    }
});
