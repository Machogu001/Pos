const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');

test('subscription cancellation waits for confirmation before the AJAX handler', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200, contentType: 'text/html',
            body: '<form class="confirm-subscription-cancel"><button>Cancel subscription</button></form>',
        }));
        await page.goto('http://localhost/subscription-dialog-test');
        await page.addScriptTag({ path: path.join(root, 'public/js/sweetalert2.min.js') });
        await page.evaluate(() => { window.Swal = window.Sweetalert2; });
        await page.addScriptTag({ path: path.join(root, 'public/js/app-dialogs.js') });
        const view = fs.readFileSync(path.join(root, 'resources/views/admin/users/show.blade.php'), 'utf8');
        const handler = "document.addEventListener('submit'" +
            view.split("document.addEventListener('submit'")[1].split('document.addEventListener("DOMContentLoaded"')[0];
        await page.addScriptTag({ content: handler });
        await page.evaluate(() => {
            document.querySelector('form').addEventListener('submit', event => {
                event.preventDefault();
                window.ajaxRequests = (window.ajaxRequests || 0) + 1;
            });
        });
        await page.click('button');
        await page.waitForSelector('.swal2-popup');
        await page.click('.swal2-cancel');
        assert.equal(await page.evaluate(() => window.ajaxRequests || 0), 0);
        await page.click('button');
        await page.waitForSelector('.swal2-popup');
        await page.click('.swal2-confirm');
        await page.waitForFunction(() => window.ajaxRequests === 1);
    } finally {
        await browser.close();
    }
});

test('confirmation fails closed when SweetAlert is unavailable', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.goto('about:blank');
        await page.evaluate(() => { window.toastr = { error: message => { window.errorMessage = message; } }; });
        await page.addScriptTag({ path: path.join(root, 'public/js/app-dialogs.js') });
        assert.equal(await page.evaluate(() => confirmAction('Continue?')), false);
        assert.match(await page.evaluate(() => window.errorMessage), /reload/i);
    } finally {
        await browser.close();
    }
});

test('the shared SweetAlert toast treats messages as plain text', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.goto('about:blank');
        await page.addScriptTag({ path: path.join(root, 'public/js/sweetalert2.min.js') });
        await page.evaluate(() => { window.Swal = window.Sweetalert2; });
        const layout = fs.readFileSync(path.join(root, 'resources/views/layouts/partials/javascripts.blade.php'), 'utf8');
        const toast = layout.split('// Global toast helper')[1].split('</script>')[0];
        await page.addScriptTag({ content: '// Global toast helper' + toast });
        await page.evaluate(() => showToast('error', '<img src=x onerror="window.executed=1">'));
        await page.waitForSelector('.swal2-title');
        assert.equal(await page.$eval('.swal2-title', el => el.textContent), '<img src=x onerror="window.executed=1">');
        assert.equal(await page.evaluate(() => window.executed), undefined);
        assert.equal(await page.$('.swal2-title img'), null);
    } finally {
        await browser.close();
    }
});

test('success notifications disappear promptly without dismissing persistent warnings', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200, contentType: 'text/html',
            body: '<html><head><meta name="csrf-token" content="test"></head><body></body></html>',
        }));
        await page.goto('http://pos-test.local/');
        await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
        await page.addStyleTag({ path: path.join(root, 'public/css/sweetalert2.min.css') });
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.addScriptTag({ path: path.join(root, 'public/js/sweetalert2.min.js') });
        await page.evaluate(() => { window.Swal = window.Sweetalert2; });
        const common = fs.readFileSync(path.join(root, 'public/js/common.js'), 'utf8');
        const settingsStart = common.indexOf('    toastr.options.preventDuplicates = true;');
        const settingsEnd = common.indexOf("\n\n    window.addEventListener('online'", settingsStart);
        assert.ok(settingsStart >= 0 && settingsEnd > settingsStart);
        await page.addScriptTag({ content: common.slice(settingsStart, settingsEnd) });
        const layout = fs.readFileSync(path.join(root, 'resources/views/layouts/partials/javascripts.blade.php'), 'utf8');
        const toast = layout.split('// Global toast helper')[1].split('</script>')[0];
        await page.addScriptTag({ content: '// Global toast helper' + toast });

        await page.mouse.move(790, 20);
        await page.evaluate(() => {
            toastr.warning('Reconcile this sale', '', { timeOut: 0, extendedTimeOut: 0 });
            toastr.success('Sale added successfully');
            showToast('success', 'Sale saved');
        });
        assert.notEqual(await page.$('.toast-success'), null);
        assert.notEqual(await page.$('.swal2-popup'), null);
        await new Promise(resolve => setTimeout(resolve, 3600));
        assert.equal(await page.$('.toast-success'), null);
        assert.equal(await page.$('.swal2-popup'), null);
        assert.notEqual(await page.$('.toast-warning'), null);
    } finally {
        await browser.close();
    }
});
