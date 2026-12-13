const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');

for (const form of ['create', 'edit']) {
    test(`${form} employee leave corrections remain visible separately from help`, async () => {
        const template = fs.readFileSync(path.join(root, `Modules/Hrm/Resources/views/employees/${form}.blade.php`), 'utf8');
        assert.match(template, /<x-help-tooltip[^>]+remaining_leave_days/);
        assert.match(template, /id="remaining_help"[^>]+role="status"[^>]+aria-live="polite"/);
        const script = template.match(/<script>([\s\S]*?)<\/script>/)[1]
            .replace("@json(!empty($existing_users) ? $existing_users->keyBy('id') : [])", '{}')
            .replace(/\{\{\s*__\('([^']+)'\)\s*\}\}/g, (_, key) => key);

        const browser = await puppeteer.launch({ headless: true });
        try {
            const page = await browser.newPage();
            await page.setContent('<form><input id="total_leave" type="number" value="10">' +
                '<input id="remaining_leave" type="number" value="5">' +
                '<small id="remaining_help" role="status" aria-live="polite"></small></form>');
            await page.addScriptTag({ content: script });
            await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));

            const change = value => page.$eval('#remaining_leave', (input, next) => {
                input.value = next;
                input.dispatchEvent(new Event('input', { bubbles: true }));
            }, value);
            await change('11');
            assert.equal(await page.$eval('#remaining_leave', input => input.value), '10');
            assert.equal(await page.$eval('#remaining_help', el => el.textContent), 'ui.remaining_cannot_exceed_total_adjusted_to_total');
            await change('-1');
            assert.equal(await page.$eval('#remaining_leave', input => input.value), '0');
            assert.equal(await page.$eval('#remaining_help', el => el.textContent), 'ui.remaining_cannot_be_negative');
            await change('5');
            assert.equal(await page.$eval('#remaining_help', el => el.textContent), '');
        } finally {
            await browser.close();
        }
    });
}
