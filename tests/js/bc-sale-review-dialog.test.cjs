const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');
const view = fs.readFileSync(path.join(root, 'resources/views/admin/business_central_sale_review.blade.php'), 'utf8');
const script = view.split("@section('javascript')")[1].split('<script>')[1].split('</script>')[0];

test('release requires a confirmed SweetAlert and displays the saved result as a toast', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200, contentType: 'text/html',
            body: `<div id="bc-sale-resolution">The verified unposted sale was released. Saved POS sales can sync again.</div>
                <form id="bc-sale-release-form"><textarea required minlength="15"></textarea>
                <input type="checkbox" required><button>Release</button></form>`,
        }));
        await page.goto('http://localhost/bc-review-test');
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.addScriptTag({ path: path.join(root, 'public/js/sweetalert2.min.js') });
        await page.evaluate(() => {
            window.Swal = window.Sweetalert2;
            window.showToast = (type, message) => { window.toast = { type, message }; };
            HTMLFormElement.prototype.submit = function() { window.submissions = (window.submissions || 0) + 1; };
        });
        await page.addScriptTag({ path: path.join(root, 'public/js/app-dialogs.js') });
        await page.addScriptTag({ content: script });
        await page.waitForFunction(() => window.toast);
        assert.deepEqual(await page.evaluate(() => window.toast), {
            type: 'success', message: 'The verified unposted sale was released. Saved POS sales can sync again.',
        });
        assert.equal(await page.$('#bc-sale-resolution'), null);
        await page.click('#bc-sale-release-form button');
        assert.equal(await page.$('.swal2-popup'), null);
        await page.type('textarea', 'Verified no invoice or payment.');
        await page.click('input[type=checkbox]');
        await page.click('#bc-sale-release-form button');
        await page.waitForSelector('.swal2-popup');
        await page.click('.swal2-cancel');
        assert.equal(await page.evaluate(() => window.submissions || 0), 0);
        await page.click('#bc-sale-release-form button');
        await page.waitForSelector('.swal2-popup');
        await page.click('.swal2-confirm');
        await page.waitForFunction(() => window.submissions === 1);
    } finally {
        await browser.close();
    }
});
