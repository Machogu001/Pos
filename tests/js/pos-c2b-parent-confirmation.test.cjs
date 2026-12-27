const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');

test('parent confirmation can reopen after cancellation and honors the online check', async () => {
    const view = fs.readFileSync(path.join(root, 'resources/views/business/pos_c2b_parents.blade.php'), 'utf8');
    const handlers = [...view.matchAll(/onsubmit="([^"]*confirmParentC2bAction[^"]*)"/g)].map(match => match[1]);
    const script = view.match(/@section\('javascript'\)\s*<script>([\s\S]*?)<\/script>/)[1]
        .replaceAll("@json(__('messages.yes'))", '"Yes"')
        .replaceAll("@json(__('messages.cancel'))", '"Cancel"')
        .replaceAll("@json(__('payment.request_failed'))", '"Request failed"');
    const common = fs.readFileSync(path.join(root, 'public/js/common.js'), 'utf8').split('$(document).ready')[0];
    assert.equal(handlers.length, 2);

    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setContent('<form><button type="submit">Register</button></form><form><button type="submit">Delete</button></form>');
        await page.addStyleTag({ path: path.join(root, 'public/css/sweetalert2.min.css') });
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.addScriptTag({ path: path.join(root, 'public/js/sweetalert2.min.js') });
        await page.evaluate(onsubmit => {
            window.Swal = window.Sweetalert2;
            window.online = true;
            window.__is_online = () => window.online;
            window.LANG = { not_connected_to_a_network: 'Offline' };
            window.toastr = { error: () => { window.offlineErrors = (window.offlineErrors || 0) + 1; } };
            document.querySelectorAll('form').forEach((form, index) => {
                form.setAttribute('onsubmit', onsubmit[index]);
                form.dataset.confirm = 'Confirm this action';
            });
        }, handlers);
        await page.addScriptTag({ content: common });
        await page.addScriptTag({ content: script });
        await page.evaluate(() => {
            window.submissions = 0;
            document.addEventListener('submit', event => {
                if (!event.defaultPrevented) {
                    window.submissions++;
                    event.preventDefault();
                }
            });
        });

        for (const index of [0, 1]) {
            const button = `form:nth-of-type(${index + 1}) button`;
            await page.click(button);
            assert.ok(await page.evaluate(() => Swal.getTimerLeft()) > 10000);
            await page.evaluate(() => Swal.increaseTimer(-15000));
            await page.waitForFunction(() => !document.querySelector('.swal2-container'));
            assert.equal(await page.$eval(button, element => element.disabled), false);
            assert.equal(await page.evaluate(() => window.submissions), index);

            await page.click(button);
            await page.click('.swal2-cancel');
            await page.waitForFunction(() => !document.querySelector('.swal2-container'));
            assert.equal(await page.$eval(button, element => element.disabled), false);
            assert.equal(await page.evaluate(() => window.submissions), index);

            if (index === 0) {
                await page.evaluate(() => { window.online = false; });
                await page.click(button);
                await page.click('.swal2-confirm');
                await page.waitForFunction(() => !document.querySelector('.swal2-container'));
                assert.equal(await page.evaluate(() => window.submissions), 0);
                assert.equal(await page.evaluate(() => window.offlineErrors), 1);
                assert.equal(await page.$eval(button, element => element.disabled), false);
                await page.evaluate(() => { window.online = true; });
            }

            await page.click(button);
            await page.click('.swal2-confirm');
            await page.waitForFunction(() => !document.querySelector('.swal2-container'));
            assert.equal(await page.evaluate(() => window.submissions), index + 1);
            assert.equal(await page.$eval(button, element => element.disabled), true);
        }
    } finally {
        await browser.close();
    }
});

test('branch registration confirmation expires without sending a request and can be reopened', async () => {
    const view = fs.readFileSync(path.join(root, 'resources/views/business/partials/pos_mpesa_settings_modal.blade.php'), 'utf8');
    const script = view.match(/@push\('scripts'\)\s*<script>([\s\S]*?)<\/script>/)[1]
        .replaceAll('@json($defaultC2bType)', '"till"')
        .replace(/@json\(__\('[^']+'\)\)/g, '"message"')
        .replace('@json(csrf_token())', '"token"');
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setContent('<div id="pos_mpesa_settings_modal"><form><input id="pos_mpesa_enabled" type="checkbox" checked><select id="pos_mpesa_shortcode_type"><option value="till">Till</option></select><div class="form-group"><input name="c2b_till_numbers[1]" value="7573199"><button type="button" class="register-c2b-callbacks" data-setup-available="1" data-saved-type="till" data-saved-number="7573199" data-saved-shared="0" data-confirm="Confirm" data-url="/register">Register</button><span class="c2b-register-status"></span></div></form></div>');
        await page.addStyleTag({ path: path.join(root, 'public/css/sweetalert2.min.css') });
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.addScriptTag({ path: path.join(root, 'public/js/sweetalert2.min.js') });
        await page.evaluate(() => {
            window.Swal = window.Swal || window.Sweetalert2;
            window.toastr = { success: () => {}, error: () => {} };
            window.requests = 0;
            $.ajax = () => { window.requests++; return $.Deferred().resolve({ message: 'Registered' }).promise(); };
        });
        await page.addScriptTag({ content: script });
        await page.click('.register-c2b-callbacks');
        assert.ok(await page.evaluate(() => Swal.getTimerLeft()) > 10000);
        await page.evaluate(() => Swal.increaseTimer(-15000));
        await page.waitForFunction(() => !document.querySelector('.swal2-container'));
        assert.equal(await page.evaluate(() => window.requests), 0);
        assert.equal(await page.$eval('.register-c2b-callbacks', button => button.disabled), false);

        await page.click('.register-c2b-callbacks');
        await page.click('.swal2-confirm');
        await page.waitForFunction(() => window.requests === 1);
        assert.equal(await page.$eval('.c2b-register-status', el => el.textContent), 'Registered');
    } finally {
        await browser.close();
    }
});

test('timed toasts keep counting down while hovered', async () => {
    const cases = [
        ['resources/views/admin/dashboard.blade.php', 'function showToast(', 'function showNativeToast(', 'showToast', ['success', 'Saved']],
        ['resources/views/stocktake/variance_report.blade.php', 'function exportWithToast(', 'function confirmExport(', 'exportWithToast', ['pdf']],
        ['resources/views/stocktake/create.blade.php', 'function requestStocktakeDraftRestore(', 'function rebuildStocktakeStateFromDom(', 'requestStocktakeDraftRestore', []],
        ['resources/views/purchase/create.blade.php', 'function requestPurchaseDraftRestore(', 'function restorePurchaseDraft(', 'requestPurchaseDraftRestore', []],
        ['resources/views/purchase/edit.blade.php', 'function requestPurchaseDraftRestore(', 'function restorePurchaseDraft(', 'requestPurchaseDraftRestore', []],
    ];
    const browser = await puppeteer.launch({ headless: true });
    try {
        for (const [file, start, end, functionName, args] of cases) {
            const view = fs.readFileSync(path.join(root, file), 'utf8');
            const script = view.slice(view.indexOf(start), view.indexOf(end, view.indexOf(start)));
            const page = await browser.newPage();
            await page.setContent('<html><head><meta charset="utf-8"></head><body></body></html>');
            await page.addStyleTag({ path: path.join(root, 'public/css/sweetalert2.min.css') });
            await page.addScriptTag({ path: path.join(root, 'public/js/sweetalert2.min.js') });
            await page.evaluate(() => {
                window.Swal = window.Swal || window.Sweetalert2;
                window.exportVarianceReport = () => {};
            });
            await page.addScriptTag({ content: script });
            await page.evaluate((name, args) => {
                const result = window[name](...args);
                if (result && typeof result.then === 'function') result.then(value => { window.draftResult = value; });
            }, functionName, args);
            await page.hover('.swal2-popup');
            assert.equal(await page.evaluate(() => Swal.isTimerRunning()), true, file);
            await page.evaluate(() => Swal.increaseTimer(-20000));
            await page.waitForFunction(() => !document.querySelector('.swal2-container'));
            if (functionName.startsWith('request')) {
                assert.equal(await page.evaluate(() => window.draftResult), 'skip');
            }
            await page.close();
        }
    } finally {
        await browser.close();
    }
});
