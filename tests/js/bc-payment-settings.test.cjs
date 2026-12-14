const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');
const template = fs.readFileSync(path.join(root, 'resources/views/admin/dashboard.blade.php'), 'utf8');
const withoutBladeValues = text => text
    .replace(/@foreach \(\$businessCentralPaymentTypes as \$paymentType => \$paymentLabel\)([\s\S]*?)@endforeach/g, (_, fields) =>
        ['cash', 'mpesa', 'card', 'cheque', 'bank_transfer', 'other', ...Array.from({ length: 7 }, (_, i) => `custom_pay_${i + 1}`)]
            .map(method => fields.replace(/@if .*|@endif/g, '')
                .replace(/\{\{ \$paymentType \}\}/g, method)
                .replace(/\{\{ \$paymentLabel \}\}/g, method))
            .join(''))
    .replace(/@foreach \(\$businessCentralPaymentTypes as \$branchType => \$branchLabel\)([\s\S]*?)@endforeach/g, (_, fields) =>
        ['cash', 'mpesa', 'card', 'cheque', 'bank_transfer', 'other', ...Array.from({ length: 7 }, (_, i) => `custom_pay_${i + 1}`)]
            .map(method => fields.replace(/\{\{ \$branchType \}\}/g, method)
                .replace(/\{\{ \$branchLabel \}\}/g, method))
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
            $(document).on('shown.bs.modal', event => { window.lastShownModal = event.target.id; });
            document.getElementById('businessCentralSettingsForm').noValidate = true;
            window.fetch = async (url, options) => {
                window.savedSettings = {
                    method: options.body.get('business_central_mpesa_payment_method'),
                    toggle: options.body.getAll('business_central_mpesa_auto_post_enabled').at(-1),
                    changeFields: Array.from(options.body.keys()).filter(key => key.startsWith('business_central_change_methods')),
                    mpesaChangeEnabled: options.body.getAll('business_central_change_methods[mpesa][enabled]').at(-1),
                    cashMethod: options.body.get('business_central_payment_methods[cash]'),
                    cardMethod: options.body.get('business_central_payment_methods[card]'),
                    customMethod: options.body.get('business_central_payment_methods[custom_pay_7]'),
                    optionalToggle: options.body.getAll('business_central_show_optional_payment_codes').at(-1),
                    branchCustomMethod: options.body.get('business_central_branch_payment_methods[][custom_pay_7]'),
                };
                return { json: async () => ({ success: true }) };
            };
        });

        for (const name of ['toggleBcOptionalPaymentCodes', 'openBusinessCentralPaymentSettings', 'openModal', 'navigateBusinessCentralSetup', 'handleModalFormSubmit']) {
            await page.addScriptTag({ content: functionSource(name) });
        }
        const layoutScript = fs.readFileSync(path.join(root, 'resources/views/layouts/partials/javascripts.blade.php'), 'utf8');
        const helpStart = layoutScript.indexOf('        function initializeHelpOverlays(context) {');
        const helpEnd = layoutScript.indexOf('        initializeHelpOverlays(document);', helpStart);
        assert.ok(helpStart >= 0 && helpEnd > helpStart);
        await page.addScriptTag({ content: layoutScript.slice(helpStart, helpEnd) + 'initializeHelpOverlays(document);' });
        await page.evaluate(() => openModal('businessCentralModal'));
        await page.waitForFunction(() => window.lastShownModal === 'businessCentralModal');
        await page.click('#businessCentralMpesaAutoPost');
        await page.click('#bc-setup-behavior button[onclick="openBusinessCentralPaymentSettings()"]');
        await page.waitForFunction(() => window.lastShownModal === 'bcPaymentSettingsModal' && !$('#businessCentralModal').is(':visible'));
        const optionalModes = ['other', ...Array.from({ length: 7 }, (_, i) => `custom_pay_${i + 1}`)];
        for (const mode of optionalModes) {
            assert.deepEqual(await page.$$eval(`[data-bc-payment-mode="${mode}"]`, fields => fields.map(field => field.hidden)), [true, true]);
        }
        assert.deepEqual(await page.$$eval('[data-bc-payment-mode="cash"]', fields => fields.map(field => field.hidden)), [false, false]);
        await page.click('#bc_show_optional_payment_codes');
        await page.$eval('#bcPaymentSettingsModal details', details => { details.open = true; });
        for (const mode of optionalModes) {
            assert.deepEqual(await page.$$eval(`[data-bc-payment-mode="${mode}"]`, fields => fields.map(field => field.hidden)), [false, false]);
        }
        await page.type('#bc_branch__custom_pay_7', 'BRANCH7');
        await page.type('#bc_mpesa_payment_method', 'MPESA');
        for (const [label, expected] of [
            ['Help with BC payment setup', /balancing bank or G\/L account/],
            ['Help with M-Pesa change posting', /ON:.*OFF:.*do not give cash change.*supervisor approval/],
            ['Help with payment posting rules', /Cash posts net of change.*Existing retries keep their original accounting/],
        ]) {
            await page.focus(`[aria-label="${label}"]`);
            await page.waitForSelector('#bcPaymentSettingsModal .tooltip .tooltip-inner', { visible: true });
            assert.match(await page.$eval('#bcPaymentSettingsModal .tooltip .tooltip-inner', tooltip => tooltip.textContent), expected);
            await page.$eval(`[aria-label="${label}"]`, button => button.blur());
            await page.waitForFunction(() => !document.querySelector('#bcPaymentSettingsModal .tooltip'));
        }
        assert.deepEqual(await page.$$eval('[id^="bc_change_enabled_"]', inputs => inputs.map(input => input.id)), ['bc_change_enabled_mpesa']);
        assert.equal(await page.$$eval('[id^="bc_change_code_"]', inputs => inputs.length), 0);
        await page.click('#bc_change_enabled_mpesa');
        await page.type('#bc_payment_method_cash', 'CASH');
        await page.type('#bc_payment_method_card', 'CARD');
        await page.type('#bc_payment_method_custom_pay_7', 'CUSTOM7');
        await page.click('#bc_show_optional_payment_codes');
        assert.equal(await page.$eval('#bc_payment_method_custom_pay_7', input => input.closest('[data-bc-payment-mode]').hidden), true);
        assert.equal(await page.$eval('#bc_branch__custom_pay_7', input => input.closest('[data-bc-payment-mode]').hidden), true);
        await page.click('#bcPaymentSettingsModal .modal-footer [data-dismiss="modal"]');
        await page.waitForFunction(() => window.lastShownModal === 'businessCentralModal' && !$('#bcPaymentSettingsModal').is(':visible'));
        assert.equal(await page.$eval('#businessCentralMpesaAutoPost', input => input.checked), true);
        assert.equal(await page.$eval('#bc_mpesa_payment_method', input => input.value), 'MPESA');

        await page.evaluate(() => {
            document.getElementById('bc-setup-behavior').classList.remove('bc-step-active');
            document.getElementById('bc-setup-services').classList.add('bc-step-active');
        });
        await page.click('#bc-setup-services button[onclick="openBusinessCentralPaymentSettings()"]');
        await page.waitForFunction(() => window.lastShownModal === 'bcPaymentSettingsModal' && !$('#businessCentralModal').is(':visible'));
        await page.click('#bcPaymentSettingsModal button[type="submit"]');
        await page.waitForFunction(() => window.savedSettings && window.lastShownModal === 'businessCentralModal' && !$('#bcPaymentSettingsModal').is(':visible'));
        assert.deepEqual(await page.evaluate(() => window.savedSettings), {
            method: 'MPESA', toggle: '1',
            changeFields: ['business_central_change_methods[mpesa][enabled]', 'business_central_change_methods[mpesa][enabled]'],
            mpesaChangeEnabled: '1',
            cashMethod: 'CASH', cardMethod: 'CARD', customMethod: 'CUSTOM7',
            optionalToggle: '0', branchCustomMethod: 'BRANCH7',
        });
        assert.equal(await page.$$('.modal-backdrop').then(backdrops => backdrops.length), 1);
    } finally {
        await browser.close();
    }
});

test('BC payment settings is wide on desktop and fits a mobile viewport', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        const start = template.indexOf('    <div class="modal fade" id="bcPaymentSettingsModal"');
        const end = template.indexOf('    <!-- Subscription Enforcement Modal -->', start);
        const cssStart = template.indexOf('        /* Business Central setup */');
        const cssEnd = template.indexOf('        /* ── OTP-style switch', cssStart);
        assert.ok(start >= 0 && end > start && cssStart >= 0 && cssEnd > cssStart);
        const modalMarkup = withoutBladeValues(template.slice(start, end))
            .replace(/^\s*@(?:if|endif|forelse|empty|endforelse|php)\b[^\n]*$/gm, '')
            .replace(/@(?:checked|selected)\([^\n]*?\)(?=>)/g, '');
        await page.setContent(`<html><body>${modalMarkup}</body></html>`);
        await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
        await page.addStyleTag({ content: template.slice(cssStart, cssEnd) });
        await page.addScriptTag({ content: functionSource('toggleBcOptionalPaymentCodes') });
        await page.evaluate(() => {
            const modal = document.getElementById('bcPaymentSettingsModal');
            modal.classList.add('show');
            modal.style.display = 'block';
            toggleBcOptionalPaymentCodes();
        });
        for (const [width, height] of [[1440, 900], [390, 844]]) {
            await page.setViewport({ width, height });
            const layout = await page.evaluate(() => {
                const rect = selector => document.querySelector(selector).getBoundingClientRect();
                const dialog = rect('#bcPaymentSettingsModal .modal-dialog');
                const left = rect('#bc-payment-defaults-title');
                const right = rect('#bc-payment-branches-title');
                const footer = rect('#bcPaymentSettingsModal .modal-footer');
                const body = document.querySelector('.bc-payment-body');
                return {
                    dialogWidth: dialog.width, leftX: left.left, rightX: right.left,
                    leftY: left.top, rightY: right.top, footerBottom: footer.bottom,
                    horizontalOverflow: body.scrollWidth > body.clientWidth,
                    scrollable: body.scrollHeight > body.clientHeight,
                };
            });
            assert.equal(layout.horizontalOverflow, false);
            assert.ok(layout.dialogWidth <= width && layout.footerBottom <= height);
            if (width > 1000) {
                assert.ok(layout.dialogWidth >= 1100 && layout.rightX > layout.leftX + 300);
                assert.ok(Math.abs(layout.rightY - layout.leftY) < 5);
                assert.equal(await page.$eval('[data-bc-payment-mode="custom_pay_7"]', field => getComputedStyle(field).display), 'none');
                await page.click('label[for="bc_show_optional_payment_codes"].bc-toggle-slider');
                assert.notEqual(await page.$eval('[data-bc-payment-mode="custom_pay_7"]', field => getComputedStyle(field).display), 'none');
                await page.click('label[for="bc_show_optional_payment_codes"].bc-toggle-slider');
                assert.equal(await page.$eval('[data-bc-payment-mode="custom_pay_7"]', field => getComputedStyle(field).display), 'none');
            } else {
                assert.ok(layout.dialogWidth > 350 && Math.abs(layout.rightX - layout.leftX) < 5);
                assert.ok(layout.rightY > layout.leftY);
                assert.equal(layout.scrollable, true);
                await page.$eval('.bc-payment-body', body => { body.scrollTop = body.scrollHeight; });
                assert.ok(await page.$eval('.bc-payment-body', body => body.scrollTop) > 0);
                assert.equal(await page.$eval('#bcPaymentSettingsModal .modal-footer', footer => footer.getBoundingClientRect().bottom), layout.footerBottom);
            }
        }
    } finally {
        await browser.close();
    }
});

test('Load companies works on new setup with entered credentials and preserves selection on errors', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        const start = template.indexOf('    <div class="modal fade" id="businessCentralModal"');
        const end = template.indexOf('    <!-- Subscription Enforcement Modal -->', start);
        await page.setContent(`<html><head><meta name="csrf-token" content="test"></head><body>${withoutBladeValues(template.slice(start, end))}</body></html>`);
        await page.addStyleTag({ content: '.modal { display: block; }' });
        const loaderStart = template.indexOf('        async function loadBusinessCentralCompanies(');
        const loaderEnd = template.indexOf('        function syncBusinessCentralCompanyName(', loaderStart);
        assert.ok(loaderStart >= 0 && loaderEnd > loaderStart);
        await page.addScriptTag({ content: withoutBladeValues(template.slice(loaderStart, loaderEnd)) });
        await page.addScriptTag({ content: functionSource('syncBusinessCentralCompanyName') });
        await page.evaluate(() => {
            window.companyRequests = [];
            window.companyErrors = [];
            window.addEventListener('error', event => window.companyErrors.push(event.message));
            window.companyResponse = {
                success: true,
                companies: [{ id: 'company-1', label: 'TEST' }, { id: 'company-2', label: 'Main company' }],
                message: '2 Business Central companies loaded',
            };
            window.showToast = () => {};
            window.fetch = async (url, options) => {
                window.companyRequests.push({
                    method: options.method,
                    apiUrl: options.body.get('business_central_api_url'),
                    username: options.body.get('business_central_username'),
                    secret: options.body.get('business_central_secret'),
                    company: options.body.get('business_central_company_id'),
                });
                return { ok: window.companyResponse.success, json: async () => window.companyResponse };
            };
            const form = document.getElementById('businessCentralSettingsForm');
            form.elements.business_central_enabled.checked = true;
            form.elements.business_central_api_url.value = 'https://bc.test/api/v2.0';
            form.elements.business_central_auth_type.value = 'basic';
            form.elements.business_central_username.value = 'new-bc-user';
            form.elements.business_central_secret.value = 'test-password';
        });
        const button = '#bc-setup-services button[onclick="loadBusinessCentralCompanies(this)"]';
        await page.click(button);
        await page.waitForFunction(() => window.companyRequests.length > 0 || window.companyErrors.length > 0);
        assert.deepEqual(await page.evaluate(() => window.companyErrors), []);
        await page.waitForFunction(() => document.getElementById('businessCentralCompany').options.length === 3);
        assert.deepEqual(await page.evaluate(() => window.companyRequests[0]), {
            method: 'POST', apiUrl: 'https://bc.test/api/v2.0',
            username: 'new-bc-user', secret: 'test-password', company: '',
        });
        await page.select('#businessCentralCompany', 'company-1');
        assert.equal(await page.$eval('#businessCentralCompanyName', input => input.value), 'TEST');
        await page.click(button);
        await page.waitForFunction(() => window.companyRequests.length === 2);
        assert.equal(await page.$eval('#businessCentralCompany', select => select.value), 'company-1');
        await page.evaluate(() => {
            window.companyResponse = { success: false, errors: { business_central_secret: ['Enter valid BC credentials.'] } };
        });
        await page.click(button);
        await page.waitForFunction(() => document.getElementById('businessCentralCompanyStatus').textContent === 'Enter valid BC credentials.');
        assert.equal(await page.$eval('#businessCentralCompany', select => select.value), 'company-1');
        assert.equal(await page.$eval(button, element => element.disabled), false);
        await page.evaluate(() => {
            window.companyResponse = { success: true, companies: [{ id: 'company-3', label: 'Only company' }], message: 'One company loaded' };
        });
        await page.click(button);
        await page.waitForFunction(() => document.getElementById('businessCentralCompany').value === 'company-3');
        assert.equal(await page.$eval('#businessCentralCompanyName', input => input.value), 'Only company');
    } finally {
        await browser.close();
    }
});
