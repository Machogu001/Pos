const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');
const template = fs.readFileSync(path.join(root, 'resources/views/admin/dashboard.blade.php'), 'utf8');
const withoutBladeValues = text => text
    .replace(/@foreach \(\$businessCentralPaymentTypes as \$paymentType => \$paymentLabel\)([\s\S]*?)@endforeach/g, (_, fields) =>
        ['cash', 'card', 'cheque', 'bank_transfer', 'other', ...Array.from({ length: 7 }, (_, i) => `custom_pay_${i + 1}`)]
            .map(method => fields.replace(/@if .*|@endif/g, '')
                .replace(/\{\{ \$paymentType \}\}/g, method)
                .replace(/\{\{ \$paymentLabel \}\}/g, method))
            .join(''))
    .replace(/\{\{[\s\S]*?\}\}/g, '');
const functionSource = name => {
    const start = template.indexOf(`        function ${name}(`);
    const end = template.indexOf('\n        function ', start + 1);
    assert.ok(start >= 0 && end > start);
    return withoutBladeValues(template.slice(start, end));
};

test('BC payment settings opens from either setup section and saves through the BC form', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        const start = template.indexOf('    <div class="modal fade" id="businessCentralModal"');
        const end = template.indexOf('    <!-- Subscription Enforcement Modal -->', start);
        assert.ok(start >= 0 && end > start);
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200,
            contentType: 'text/html',
            body: `<html><head><meta name="csrf-token" content="test"></head><body>${withoutBladeValues(template.slice(start, end))}</body></html>`,
        }));
        await page.goto('http://pos-test.local/');
        await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
        await page.addStyleTag({ content: '.bc-step-card { display: none; } .bc-step-active { display: block; }' });
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.evaluate(() => {
            window.toggleBusinessCentralAuthFields = () => {};
            window.showToast = () => {};
            document.getElementById('businessCentralSettingsForm').noValidate = true;
            window.fetch = async (url, options) => {
                window.savedSettings = {
                    method: options.body.get('business_central_mpesa_payment_method'),
                    toggle: options.body.getAll('business_central_mpesa_auto_post_enabled').at(-1),
                    changeMethod: options.body.get('business_central_mpesa_change_payment_method'),
                    cashMethod: options.body.get('business_central_payment_methods[cash]'),
                    cardMethod: options.body.get('business_central_payment_methods[card]'),
                    customMethod: options.body.get('business_central_payment_methods[custom_pay_7]'),
                };
                return { json: async () => ({ success: true }) };
            };
        });
        for (const name of ['openBusinessCentralPaymentSettings', 'openModal', 'navigateBusinessCentralSetup', 'handleModalFormSubmit']) {
            await page.addScriptTag({ content: functionSource(name) });
        }
        await page.evaluate(() => openModal('businessCentralModal'));
        await page.waitForFunction(() => $('#businessCentralModal').is(':visible'));
        await page.click('#businessCentralMpesaAutoPost');
        await page.click('#bc-setup-behavior button[onclick="openBusinessCentralPaymentSettings()"]');
        await page.waitForFunction(() => $('#bcPaymentSettingsModal').is(':visible') && !$('#businessCentralModal').is(':visible'));
        await page.type('#bc_mpesa_payment_method', 'MPESA');
        await page.type('#bc_mpesa_change_payment_method', 'CASH');
        await page.type('#bc_payment_method_cash', 'CASH');
        await page.type('#bc_payment_method_card', 'CARD');
        await page.type('#bc_payment_method_custom_pay_7', 'CUSTOM7');
        await page.click('#bcPaymentSettingsModal .modal-footer [data-dismiss="modal"]');
        await page.waitForFunction(() => $('#businessCentralModal').is(':visible') && !$('#bcPaymentSettingsModal').is(':visible'));
        assert.equal(await page.$eval('#businessCentralMpesaAutoPost', input => input.checked), true);
        assert.equal(await page.$eval('#bc_mpesa_payment_method', input => input.value), 'MPESA');

        await page.evaluate(() => {
            document.getElementById('bc-setup-behavior').classList.remove('bc-step-active');
            document.getElementById('bc-setup-services').classList.add('bc-step-active');
        });
        await page.click('#bc-setup-services button[onclick="openBusinessCentralPaymentSettings()"]');
        await page.waitForFunction(() => $('#bcPaymentSettingsModal').is(':visible') && !$('#businessCentralModal').is(':visible'));
        await page.click('#bcPaymentSettingsModal button[type="submit"]');
        await page.waitForFunction(() => window.savedSettings && $('#businessCentralModal').is(':visible') && !$('#bcPaymentSettingsModal').is(':visible'));
        assert.deepEqual(await page.evaluate(() => window.savedSettings), {
            method: 'MPESA', toggle: '1', changeMethod: 'CASH',
            cashMethod: 'CASH', cardMethod: 'CARD', customMethod: 'CUSTOM7',
        });
        assert.equal(await page.$$('.modal-backdrop').then(backdrops => backdrops.length), 1);
    } finally {
        await browser.close();
    }
});
