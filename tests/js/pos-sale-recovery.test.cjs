const assert = require('node:assert/strict');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const publicJs = path.resolve(__dirname, '../../public/js');
const markup = `
<form id="add_pos_sell_form">
<div id="pos_sale_recovery" data-key="recovery-test" data-error="Recovery failed"
 data-conflict="The saved sale changed" data-discard="Discard"
 data-restored="Your unfinished items were restored."
 data-discard-confirm="Discard this copy?"
 data-pending="Check the sales list" data-review="Review" data-review-url="/sells"
 data-resume="Not saved" data-clear="Saved" data-resume-confirm="Confirm" data-clear-confirm="Clear"></div>
<input id="location_id" value="1"><input id="product_row_count" value="0">
<input class="bc-submission-token" data-storage-key="recovery-identity"><input id="discount_amount" value="0">
<input id="discount_amount_modal" value="0"><button type="button" id="discount-apply">Apply</button>
<select id="customer_id"><option value="1">Walk-in</option><option value="2">Customer</option></select>
<table id="pos_table"><tbody></tbody></table>
<input name="payment[0][card_number]" value="4111111111111111">
<input name="payment[0][mpesa_phone]" value="254700000000">
<button id="pos-finalize" type="button">Pay</button>
</form>`;
const row = `<tr class="product_row"><td>
<input class="pos_quantity" name="products[1][quantity]" value="1">
<input name="products[1][variation_id]" value="42">
<input name="payment[0][card_number]" value="4242424242424242">
<input class="pos_line_total" value="10">
<div class="modal in" style="display: block" aria-modal="true"><input name="line_note" value="saved note"></div>
<span class="pos_line_total_text">10</span></td></tr>`;

async function load(page) {
    await page.goto('http://localhost/pos-recovery-test');
    await page.addScriptTag({ path: path.join(publicJs, 'vendor.js') });
    await page.evaluate(() => {
        window.restoredNotices = [];
        window.toastr = {
            error: message => { window.recoveryError = message; },
            info: message => {
                const notice = { message: message };
                window.restoredNotices.push(notice);
                return notice;
            },
            clear: notice => { notice.cleared = true; }
        };
        window.pos_total_row = () => {};
        window.posSupervisorRememberQuantity = () => {};
        window.confirm = () => true;
        window.confirmAction = message => Promise.resolve(window.confirm(message));
        window.reset_pos_form = () => $('#pos_table tbody').empty();
        $('#discount-apply').on('click', () => $('#discount_amount').val($('#discount_amount_modal').val()));
        $('#customer_id').on('select2:select', event => { window.restoredCustomer = event.params.data; });
        $.ajax = options => {
            if (options.url !== '/contacts/customers') throw new Error('Unexpected request');
            if (sessionStorage.getItem('missing-customer')) return options.success([]);
            options.success([
                { id: 1, text: 'Walk-in', contact_name: 'Walk-in', balance: 0 },
                { id: 2, text: 'Customer (C2)', contact_name: 'Customer', balance: 100 },
            ]);
        };
    });
    await page.addScriptTag({ path: path.join(publicJs, 'pos-sale-recovery.js') });
    await page.waitForFunction(() => !!window.posSaleRecovery);
}

async function setup(browser) {
    const page = await browser.newPage();
    await page.setRequestInterception(true);
    page.on('request', request => request.respond({ status: 200, contentType: 'text/html', body: markup }));
    await load(page);
    return page;
}

test('refresh restores the items, customer, quantities and original reference without payment data', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(html => {
            $('#pos_table tbody').append(html);
            $('#product_row_count').val('1');
            $('.bc-submission-token').val('original-reference');
            $('#customer_id').val('2').trigger('change');
            $('.pos_quantity').val('3').trigger('input');
            $('#discount_amount_modal').val('2').trigger('input');
            $('#discount-apply').trigger('click');
        }, row);
        const saved = await page.evaluate(() => sessionStorage.getItem('recovery-test'));
        assert.ok(!saved.includes('4111111111111111'));
        assert.ok(!saved.includes('254700000000'));
        assert.ok(!saved.includes('4242424242424242'));
        await load(page);
        assert.equal(await page.$eval('.pos_quantity', el => el.value), '3');
        assert.equal(await page.$eval('#customer_id', el => el.value), '2');
        assert.equal(await page.evaluate(() => window.restoredCustomer.balance), 100);
        assert.equal(await page.$eval('#discount_amount', el => el.value), '2');
        assert.equal(await page.$eval('.bc-submission-token', el => el.value), 'original-reference');
        assert.deepEqual(await page.$eval('#pos_table .modal', el => ({
            open: el.classList.contains('in'),
            display: el.style.display,
            note: el.querySelector('input').value,
        })), { open: false, display: 'none', note: 'saved note' });
        await page.evaluate(() => { posSaleRecovery.clear(); $('#pos_table tbody').empty(); });
        await load(page);
        assert.equal(await page.$$('#pos_table tr.product_row').then(rows => rows.length), 0);
    } finally {
        await browser.close();
    }
});

test('a missing customer leaves the browser copy intact and blocks checkout', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(html => {
            $('#pos_table tbody').append(html);
            $('#customer_id').val('2').trigger('change');
            sessionStorage.setItem('missing-customer', '1');
        }, row);
        await load(page);
        assert.equal(await page.evaluate(() => posSaleRecovery.isPending()), true);
        assert.ok(await page.evaluate(() => sessionStorage.getItem('recovery-test')));
        assert.equal(await page.$$('#pos_table tr.product_row').then(rows => rows.length), 0);
    } finally {
        await browser.close();
    }
});

test('clearing a restored sale also clears its visible recovery notice', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(html => {
            $('#pos_table tbody').append(html);
            $('#customer_id').val('2').trigger('change');
        }, row);
        await load(page);
        assert.equal(await page.evaluate(() => window.restoredNotices.length), 1);
        await page.evaluate(() => posSaleRecovery.clear());
        assert.equal(await page.evaluate(() => window.restoredNotices[0].cleared), true);
    } finally {
        await browser.close();
    }
});

test('a failed restore can discard its own identity without affecting another tab', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        const other = await setup(browser);
        await page.evaluate(html => {
            $('#pos_table tbody').append(html);
            $('.bc-submission-token').val('original-reference');
            sessionStorage.setItem('recovery-identity', 'original-reference');
            $('#customer_id').val('2').trigger('change');
            posSaleRecovery.capture();
            sessionStorage.setItem('missing-customer', '1');
        }, row);
        await other.evaluate(() => sessionStorage.setItem('recovery-identity', 'other-reference'));
        await load(page);
        assert.equal(await page.$eval('.bc-submission-token', el => el.value), '');
        const source = require('node:fs').readFileSync(path.join(publicJs, 'pos.js'), 'utf8')
            .split('function posPreparePaymentRow')[0];
        await page.addScriptTag({ content: source });
        await page.evaluate(() => $('#pos-recovery-warning button').last().trigger('click'));
        await page.waitForFunction(() => sessionStorage.getItem('recovery-test') === null);
        assert.equal(await page.evaluate(() => sessionStorage.getItem('recovery-identity')), null);
        assert.equal(await other.evaluate(() => sessionStorage.getItem('recovery-identity')), 'other-reference');
    } finally {
        await browser.close();
    }
});

test('discarding a guarded recovery requires the identity helper', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(html => {
            $('#pos_table tbody').append(html);
            $('.bc-submission-token').val('original-reference');
            posSaleRecovery.capture();
            posSaleRecovery.markPending();
        }, row);
        await load(page);
        await page.evaluate(() => $('#pos-recovery-warning button').last().trigger('click'));
        assert.ok(await page.evaluate(() => sessionStorage.getItem('recovery-test')));
        assert.match(await page.evaluate(() => window.recoveryError), /safely/i);
        assert.equal(await page.$eval('.bc-submission-token', el => el.value), 'original-reference');
    } finally {
        await browser.close();
    }
});

test('interrupted submission remains blocked across refresh until cashier confirms review', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(html => {
            $('#pos_table tbody').append(html);
            posSaleRecovery.markPending();
            $('.pos_quantity').val('99').trigger('input');
        }, row);
        await load(page);
        assert.equal(await page.evaluate(() => posSaleRecovery.isPending()), true);
        assert.equal(await page.$eval('.pos_quantity', el => el.value), '1');
        assert.equal(await page.$eval('.pos_quantity', el => el.disabled), true);
        assert.match(await page.$eval('#pos-recovery-warning', el => el.textContent), /Check the sales list/);
        const blocked = await page.evaluate(() => {
            let clicked = false;
            $('#pos-finalize').on('click', () => { clicked = true; });
            document.querySelector('#pos-finalize').click();
            return !clicked;
        });
        assert.equal(blocked, true);
        await page.evaluate(() => $('#pos-recovery-warning button').first().trigger('click'));
        assert.equal(await page.evaluate(() => posSaleRecovery.isPending()), false);
        assert.equal(await page.$eval('.pos_quantity', el => el.disabled), false);
        await load(page);
        assert.equal(await page.evaluate(() => posSaleRecovery.isPending()), false);
        assert.equal(await page.$eval('.pos_quantity', el => el.value), '1');
    } finally {
        await browser.close();
    }
});

test('refresh cannot restore an unapproved quantity reduction', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(html => {
            $('#pos_table tbody').append(html);
            $('.pos_quantity').val('5');
            $('#pos_table tr').data('supervisor-quantity', { quantity: '5', unit: null, base: 5 });
            window.posSupervisorQuantityState = row => ({ base: Number(row.find('.pos_quantity').val()) });
            $('.pos_quantity').val('2').trigger('input');
        }, row);
        await load(page);
        assert.equal(await page.$eval('.pos_quantity', el => el.value), '5');
    } finally {
        await browser.close();
    }
});

test('a changed saved sale is not overwritten by an older browser snapshot', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        let initialQuantity = 5;
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200, contentType: 'text/html',
            body: markup.replace('add_pos_sell_form', 'edit_pos_sell_form')
                .replace('<tbody></tbody>', `<tbody>${row.replace('value="1"', `value="${initialQuantity}"`)
                    .replace('<td>', '<td><input name="products[1][transaction_sell_lines_id]" value="44">')}</tbody>`),
        }));
        await load(page);
        await page.evaluate(() => $('.pos_quantity').val('4').trigger('input'));
        initialQuantity = 6;
        await load(page);
        assert.equal(await page.$eval('.pos_quantity', el => el.value), '6');
        assert.equal(await page.evaluate(() => posSaleRecovery.isPending()), true);
        assert.ok(await page.$('#pos-recovery-warning'));
        assert.ok(await page.evaluate(() => sessionStorage.getItem('recovery-test')));
    } finally {
        await browser.close();
    }
});

test('a saved BC branch is restored only if its current mapping is still valid', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200, contentType: 'text/html',
            body: markup.replace('<input id="location_id"', '<script id="bc-branch-routing" type="application/json">{}</script>' +
                '<input id="bc_routing_location_code" value="A"><input id="location_id"'),
        }));
        await page.evaluateOnNewDocument(() => {
            window.posRestoreSaleLocation = id => {
                if (sessionStorage.getItem('branch-invalid')) return false;
                document.querySelector('#location_id').value = id;
                document.querySelector('#bc_routing_location_code').value = 'B';
                return true;
            };
        });
        await load(page);
        await page.evaluate(html => {
            $('#location_id').val('2');
            $('#bc_routing_location_code').val('B');
            $('#pos_table tbody').append(html);
            posSaleRecovery.capture();
        }, row);
        await load(page);
        assert.equal(await page.$eval('#location_id', el => el.value), '2');
        assert.equal(await page.$eval('#bc_routing_location_code', el => el.value), 'B');
        assert.equal(await page.$$('#pos_table tr.product_row').then(rows => rows.length), 1);
        await page.evaluate(() => sessionStorage.setItem('branch-invalid', '1'));
        await load(page);
        assert.equal(await page.evaluate(() => posSaleRecovery.isPending()), true);
        assert.equal(await page.$$('#pos_table tr.product_row').then(rows => rows.length), 0);
        assert.ok(await page.evaluate(() => sessionStorage.getItem('recovery-test')));
    } finally {
        await browser.close();
    }
});

test('stored row markup cannot execute scripts or inline event handlers on recovery', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(html => {
            $('#pos_table tbody').append(html);
            posSaleRecovery.capture();
            const snapshot = JSON.parse(sessionStorage.getItem('recovery-test'));
            snapshot.rows[0] = snapshot.rows[0].replace('</td>', '<img src="bad" onerror="window.injected=true">' +
                '<script>window.injected=true</script></td>');
            sessionStorage.setItem('recovery-test', JSON.stringify(snapshot));
        }, row);
        await load(page);
        assert.equal(await page.evaluate(() => window.injected), undefined);
        assert.equal(await page.$$eval('#pos_table script, #pos_table [onerror]', els => els.length), 0);
    } finally {
        await browser.close();
    }
});
