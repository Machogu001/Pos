const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const publicJs = path.resolve(__dirname, '../../public/js');
const source = fs.readFileSync(path.join(publicJs, 'pos.js'), 'utf8');
const between = (start, end) => source.slice(source.indexOf(start), source.indexOf(end, source.indexOf(start)));
const helpers = between('function posSupervisorQuantityState', 'function notifyDashboardSaleFinalized');
const quantityHandler = between('    //Update line total and check for quantity', '    //If change in unit price');
const unitHandler = between("    $('table#pos_table').on('change', 'select.sub_unit'", '    //Confirmation before page load.');
const subtotalHandler = between('//Update quantity if line subtotal changes', "$('div#product_list_body').on('scroll'");

async function setup(browser, enabled = true, saved = true) {
    const page = await browser.newPage();
    await page.setRequestInterception(true);
    page.on('request', request => request.respond({
        status: 200, contentType: 'text/html', body: `
        ${enabled ? '<div id="pos_supervisor_approval" data-unavailable="Unavailable"></div>' : ''}
        <form><table id="pos_table"><tbody><tr class="product_row"><td>
        ${saved ? '<input name="products[0][transaction_sell_lines_id]" value="4">' : ''}
        <input class="pos_quantity" value="5"><input class="base_unit_multiplier" value="1">
        <select class="sub_unit"><option value="each" data-multiplier="1" selected>Each</option>
        <option value="half" data-multiplier="0.5">Half</option></select>
        <input class="pos_unit_price_inc_tax" value="10"><input class="pos_unit_price" value="10">
        <input class="hidden_base_unit_sell_price" value="10"><input class="pos_line_total" value="50">
        <span class="pos_line_total_text"></span></td></tr></tbody></table></form>`,
    }));
    await page.goto('http://localhost/quantity-test');
    await page.addScriptTag({ path: path.join(publicJs, 'vendor.js') });
    await page.evaluate(() => {
        window.__read_number = input => Number(input.val());
        window.__write_number = (input, value) => input.val(String(value));
        window.__currency_trans_from_en = value => String(value);
        window.pos_total_row = window.adjustComboQty = window.updateBonusInfo = () => {};
        window.sell_form_validator = window.pos_form_validator = null;
        window.toastr = { error: message => { throw new Error(message); } };
        $.fn.rules = function() { return this; };
        window.approvalRequests = [];
        window.__pos_supervisor_approval = (action, lineId, saleId, locationId, details) => new Promise(resolve => {
            window.approvalRequests.push({ action, lineId, details, resolve });
        });
    });
    await page.addScriptTag({ content: helpers + quantityHandler + unitHandler + subtotalHandler });
    await page.evaluate(() => posSupervisorRememberQuantity($('#pos_table tr')));
    return page;
}

test('quantity and unit reductions require approval and cancellation restores the original values', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser);
        await page.evaluate(() => $('.pos_quantity').val('3').trigger('change'));
        assert.equal(await page.$eval('.pos_quantity', input => input.value), '5');
        assert.equal(await page.evaluate(() => approvalRequests[0].details.new_base_quantity), 3);
        await page.evaluate(() => approvalRequests[0].resolve(null));
        await page.evaluate(() => $('.pos_quantity').val('3').trigger('change'));
        await page.evaluate(() => approvalRequests[1].resolve({ token: 'approved' }));
        await page.waitForFunction(() => document.querySelector('.pos_quantity').value === '3');
        assert.equal(await page.$eval('[name="pos_quantity_approvals[4]"]', input => input.value), 'approved');
        await page.evaluate(() => $('.pos_quantity').val('4').trigger('change'));
        assert.equal(await page.evaluate(() => approvalRequests.length), 2);
        await page.evaluate(() => $('.sub_unit').val('half').trigger('change'));
        assert.equal(await page.$eval('.sub_unit', select => select.value), 'each');
        assert.equal(await page.evaluate(() => approvalRequests[2].details.new_base_quantity), 2);
        await page.evaluate(() => approvalRequests[2].resolve({ token: 'unit-approved' }));
        await page.waitForFunction(() => document.querySelector('.sub_unit').value === 'half');
        assert.equal(await page.$eval('[name="pos_quantity_approvals[4]"]', input => input.value), 'unit-approved');
    } finally {
        await browser.close();
    }
});

test('subtotal reductions are guarded and disabling supervisor mode preserves normal edits', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await setup(browser, true, false);
        await page.evaluate(() => $('.pos_line_total').val('20').trigger('change'));
        assert.equal(await page.$eval('.pos_quantity', input => input.value), '5');
        await page.evaluate(() => approvalRequests[0].resolve({ token: null }));
        await page.waitForFunction(() => document.querySelector('.pos_quantity').value === '2');
        const disabled = await setup(browser, false);
        await disabled.evaluate(() => $('.pos_quantity').val('1').trigger('change'));
        assert.equal(await disabled.$eval('.pos_quantity', input => input.value), '1');
        assert.equal(await disabled.evaluate(() => approvalRequests.length), 0);
    } finally {
        await browser.close();
    }
});
