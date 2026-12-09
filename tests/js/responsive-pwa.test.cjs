const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');
const read = file => fs.readFileSync(path.join(root, file), 'utf8');
const app = read('resources/views/layouts/app.blade.php');
const scripts = read('resources/views/layouts/partials/javascripts.blade.php');
const prompt = read('resources/views/layouts/partials/install_prompt.blade.php');
const accounting = read('resources/views/modules/accounting/layouts/app.blade.php');

function between(text, start, end) {
    const from = text.indexOf(start);
    const to = text.indexOf(end, from + start.length);
    assert.ok(from !== -1 && to !== -1, `Could not find ${start}`);
    return text.slice(from, to);
}

const viewportScript = between(app, '        (function(){\n            try {\n                var pref', '\n    </script>')
    .replace("@if($in_app) 'mobile' @else (localStorage.getItem('preferred_view') || 'mobile') @endif",
        "(localStorage.getItem('preferred_view') || 'mobile')");
const toggleScript = between(scripts, '        // Initialize view toggle', '        $.ajaxSetup')
    .replace("@json(__('lang_v1.desktop_view'))", "'Desktop view'")
    .replace("@json(__('lang_v1.mobile_view'))", "'Mobile view'");
const layoutStyle = between(app, '    .small-view-side-active {', '\n</style>\n\n</html>');
const accountingStyle = between(accounting, '    html,\n    body {', '\n</style>');
const headerInstallScript = between(scripts, '        // Header PWA install CTA:', '        // Initialize view toggle');
const promptScript = between(prompt, '(function(){\n    // Only run in browser', '\n</script>')
    .replace(/@json\(optional\(auth\(\)->user\(\)\)->pwa_installed_at \? true : false\)/, 'false')
    .replace(/@json\(optional\(auth\(\)->user\(\)\)->pwa_install_dismissed_at \? optional\(auth\(\)->user\(\)\)->pwa_install_dismissed_at->toIso8601String\(\) : null\)/, 'null')
    .replace("{{ max((int) config('constants.pwa_install_dismiss_days', 15), 1) }}", '15')
    .replace(/\{\{[^}]+\}\}/g, '/test')
    .replace("@json(__('lang_v1.ok'))", "'OK'");

async function newPage(browser, width, mobile = true) {
    const page = await browser.newPage();
    await page.setViewport({ width, height: 800, isMobile: mobile, hasTouch: mobile });
    await page.setRequestInterception(true);
    page.on('request', request => request.respond({
        status: 200,
        contentType: 'text/html',
        body: '<!doctype html><html><head><meta id="meta-viewport" name="viewport" content="width=device-width, initial-scale=1"></head><body></body></html>',
    }));
    await page.goto('http://pos-test.local/');
    return page;
}

test('responsive viewport respects saved preferences and the toggle remains reversible', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        for (const width of [360, 768, 1366]) {
            const page = await newPage(browser, width, width < 1000);
            await page.evaluate(() => localStorage.clear());
            await page.setContent('<meta id="meta-viewport" name="viewport" content="width=device-width, initial-scale=1"><button id="view-toggle-btn"><span id="view-toggle-label"></span></button>');
            await page.addScriptTag({ content: viewportScript });
            await page.evaluate(() => { window.setPreferredView = value => { window.selectedView = value; }; });
            await page.addScriptTag({ content: toggleScript });
            assert.equal(await page.$eval('#meta-viewport', node => node.content), 'width=device-width, initial-scale=1');
            assert.equal(await page.$eval('#view-toggle-btn', node => node.style.display), width < 1024 ? '' : 'none');
            if (width < 1024) {
                assert.equal(await page.$eval('#view-toggle-label', node => node.textContent), 'Desktop view');
                await page.click('#view-toggle-btn');
                assert.equal(await page.evaluate(() => window.selectedView), 'desktop');
                await page.addScriptTag({ content: viewportScript });
                await page.evaluate(() => {
                    const button = document.getElementById('view-toggle-btn');
                    button.replaceWith(button.cloneNode(true));
                    window.setPreferredView = value => { window.selectedView = value; };
                });
                await page.addScriptTag({ content: toggleScript });
                assert.equal(await page.$eval('#meta-viewport', node => node.content), 'width=1024');
                assert.equal(await page.$eval('#view-toggle-label', node => node.textContent), 'Mobile view');
                assert.notEqual(await page.$eval('#view-toggle-btn', node => node.style.display), 'none');
                await page.evaluate(() => document.getElementById('view-toggle-btn').click());
                assert.equal(await page.evaluate(() => localStorage.getItem('preferred_view')), 'mobile');
            }
            await page.close();
        }
    } finally {
        await browser.close();
    }
});

test('wide content can scroll and nested flex dropdowns are not clipped in both layouts', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        for (const [width, style] of [360, 768, 1366].flatMap(width => [[width, layoutStyle], [width, accountingStyle]])) {
            const page = await newPage(browser, width, width < 1000);
            await page.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">
                <style>${style}</style>
                <div id="scrollable-container" style="width: 100%;"><div class="tw-flex"><table style="width: 1600px"><tr><td>Table</td></tr></table></div></div>`);
            const result = await page.evaluate(() => {
                const container = document.getElementById('scrollable-container');
                container.scrollLeft = container.scrollWidth;
                return {
                    overflow: getComputedStyle(container).overflowX,
                    flexOverflow: getComputedStyle(container.firstElementChild).overflowX,
                    scrolled: container.scrollLeft,
                };
            });

            assert.equal(result.overflow, 'auto');
            assert.equal(result.flexOverflow, 'visible');
            assert.ok(result.scrolled > 0);
            await page.close();
        }
    } finally {
        await browser.close();
    }
});

test('header controls wrap within the phone viewport', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await newPage(browser, 360);
        await page.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">
            <style>${layoutStyle} .tw-flex { display:flex } .bremac-header-actions button { width:80px }</style>
            <div class="bremac-header-row tw-flex"><button style="width:40px">Menu</button>
                <div class="bremac-header-actions tw-flex">${'<button>Action</button>'.repeat(6)}</div>
            </div>`);
        const result = await page.evaluate(() => ({
            documentWidth: document.documentElement.scrollWidth,
            viewportWidth: document.documentElement.clientWidth,
            actionHeight: document.querySelector('.bremac-header-actions').getBoundingClientRect().height,
            buttonHeight: document.querySelector('.bremac-header-actions button').getBoundingClientRect().height,
        }));
        assert.ok(result.documentWidth <= result.viewportWidth);
        assert.ok(result.actionHeight > result.buttonHeight);
    } finally {
        await browser.close();
    }
});

test('static manifests resolve app and icons within root or subdirectory deployments', () => {
    for (const file of ['public/manifest.json', 'public/manifest.webmanifest']) {
        const manifest = JSON.parse(read(file));
        assert.equal(manifest.id, '/');
        assert.ok(!manifest.orientation || manifest.orientation === 'any');
        for (const base of ['https://example.test/manifest.webmanifest', 'https://example.test/pos/public/manifest.webmanifest']) {
            const directory = new URL('.', base).href;
            assert.equal(new URL(manifest.start_url, base).href, directory);
            assert.equal(new URL(manifest.scope, base).href, directory);
            for (const icon of manifest.icons) {
                assert.ok(new URL(icon.src, base).href.startsWith(directory));
                assert.ok(fs.existsSync(path.join(root, 'public', icon.src)));
            }
        }
    }
});

test('install prompt stays hidden in standalone mode even when forced', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        for (const standalone of [true, false]) {
            const page = await newPage(browser, 390);
            await page.goto('http://pos-test.local/?pwa_test=1');
            await page.setContent('<meta name="csrf-token" content="test"><div id="pwa-install-modal"></div><button id="pwa-install-btn"></button><div id="pwa-ios-instructions"></div>');
            await page.evaluate(value => {
                localStorage.setItem('pwa-installed', '1');
                window.matchMedia = () => ({ matches: value });
                window.fetch = async () => ({ ok: true, status: 200, headers: new Headers() });
                window.shown = 0;
                window.bootstrap = { Modal: class { show() { window.shown++; } } };
            }, standalone);
            await page.addScriptTag({ content: promptScript });
            await page.evaluate(() => {
                const event = new Event('beforeinstallprompt', { cancelable: true });
                window.dispatchEvent(event);
                window.__bremac_show_install_modal();
            });

            assert.equal(await page.evaluate(() => window.shown), standalone ? 0 : 2);
            await page.close();
        }
    } finally {
        await browser.close();
    }
});

test('header install action is not exposed inside a standalone app', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        for (const standalone of [true, false]) {
            const page = await newPage(browser, 390);
            await page.setContent('<button id="header-pwa-install-btn" class="tw-hidden" aria-hidden="true">Install</button>');
            await page.evaluate(value => {
                localStorage.clear();
                window.matchMedia = () => ({ matches: value });
            }, standalone);
            await page.addScriptTag({ content: headerInstallScript });
            await page.evaluate(() => window.dispatchEvent(new Event('beforeinstallprompt', { cancelable: true })));
            assert.equal(await page.$eval('#header-pwa-install-btn', button => button.classList.contains('tw-hidden')), standalone);
            await page.close();
        }
    } finally {
        await browser.close();
    }
});
