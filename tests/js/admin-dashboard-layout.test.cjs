const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');

test('operations dashboard fits the viewport and action cards support the keyboard', async () => {
    const source = fs.readFileSync(path.join(root, 'resources/views/admin/dashboard.blade.php'), 'utf8');
    const start = source.indexOf('<div class="dashboard-wrapper"');
    const end = source.indexOf('    <!-- User Management Modal -->', start);
    const cssStart = source.indexOf('        .dashboard-wrapper {\n            --ops-ink:');
    const cssEnd = source.indexOf('        /* eTIMS setup */', cssStart);
    const script = source.match(/document\.querySelector\('\.ops-cards'\)\?\.addEventListener\('keydown', function \(event\) \{[\s\S]*?\n        \}\);/);
    assert.ok(start >= 0 && end > start && cssStart >= 0 && cssEnd > cssStart && script);

    const fragment = source.slice(start, end)
        .replace(/@php\s+\$hrm_enabled = false;[\s\S]*?@endphp/, '@php $hrm_enabled = false; @endphp') + '</div>';
    const compiledViews = fs.mkdtempSync(path.join(os.tmpdir(), 'pos-admin-view-'));
    let markup;
    try {
        markup = execFileSync('php', ['-r', `
            require 'vendor/autoload.php';
            $app = (new class { use \\Tests\\CreatesApplication; })->createApplication();
            echo \\Illuminate\\Support\\Facades\\Blade::render(file_get_contents('php://stdin'), [
                'settings' => (object) [], 'usersIndexRoute' => 'superadmin.admin.users',
                'subscriptionsIndexRoute' => 'superadmin.admin.subscriptions',
                'totalBusinesses' => 4, 'activeUsers' => 3, 'inactiveUsers' => 1,
                'terminatedUsers' => 0,
            ]);
        `], {
            cwd: root,
            input: fragment,
            encoding: 'utf8',
            env: { ...process.env, APP_ENV: 'testing', APP_URL: 'http://localhost', DB_CONNECTION: 'sqlite', DB_DATABASE: ':memory:', LOG_CHANNEL: 'null', CACHE_DRIVER: 'array', SESSION_DRIVER: 'array', VIEW_COMPILED_PATH: compiledViews },
        });

    } finally {
        fs.rmSync(compiledViews, { recursive: true, force: true });
    }

    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">${markup}`);
        await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
        await page.addStyleTag({ path: path.join(root, 'public/css/app.css') });
        await page.addStyleTag({ path: path.join(root, 'public/css/admin-dashboard.css') });
        await page.addStyleTag({ content: source.slice(cssStart, cssEnd) });
        await page.addScriptTag({ content: `window.openModal = id => window.lastOpened = id; ${script[0]}` });

        assert.equal(await page.$$eval('.ops-cards [role="button"][tabindex="0"]', cards => cards.length), 13);
        for (const [width, columns] of [[1440, 3], [900, 2], [390, 1]]) {
            await page.setViewport({ width, height: 900 });
            const layout = await page.evaluate(() => ({
                viewport: document.documentElement.clientWidth,
                content: document.documentElement.scrollWidth,
                columns: getComputedStyle(document.querySelector('.ops-cards')).gridTemplateColumns.split(' ').length,
            }));
            assert.ok(layout.content <= layout.viewport, `Unexpected overflow at ${width}px: ${JSON.stringify(layout)}`);
            assert.equal(layout.columns, columns);
        }
        await page.focus('.ops-cards [onclick="openModal(\'businessCentralModal\')"]');
        await page.keyboard.press('Enter');
        assert.equal(await page.evaluate(() => window.lastOpened), 'businessCentralModal');
        await page.focus('.ops-cards [onclick="openModal(\'registrationModal\')"]');
        await page.keyboard.press('Space');
        assert.equal(await page.evaluate(() => window.lastOpened), 'registrationModal');
        if (process.env.ADMIN_DASHBOARD_PREVIEW) {
            await page.setViewport({ width: 1200, height: 900 });
            await page.screenshot({ path: process.env.ADMIN_DASHBOARD_PREVIEW, fullPage: true });
        }
    } finally {
        await browser.close();
    }
});

test('system automation exposes a touch-operable BC sync schedule', async () => {
    const source = fs.readFileSync(path.join(root, 'resources/views/admin/dashboard.blade.php'), 'utf8');
    const start = source.indexOf('<div class="col-12 sys-tab-pane" id="sys-setup-bc-sync">');
    const end = source.indexOf('{{-- Card 1: Auto-close Register --}}', start);
    const navStart = source.indexOf('<a href="#sys-setup-bc-sync"');
    const navEnd = source.indexOf('</a>', navStart) + 4;
    const scriptStart = source.indexOf('function navigateSystemSetup(');
    const scriptEnd = source.indexOf('function navigateEtimsSetup(', scriptStart);
    const cssStart = source.indexOf('        .bc-toggle-control {');
    const cssEnd = source.indexOf('        .bc-setup-nav {', cssStart);
    const sysCssStart = source.indexOf('            .sys-modal {');
    const sysCssEnd = source.indexOf('            @media (max-width: 991.98px)', sysCssStart);
    assert.ok(start >= 0 && end > start && navStart >= 0 && navEnd > navStart && scriptStart >= 0 && scriptEnd > scriptStart && cssStart >= 0 && cssEnd > cssStart && sysCssStart >= 0 && sysCssEnd > sysCssStart);

    const compiledViews = fs.mkdtempSync(path.join(os.tmpdir(), 'pos-admin-view-'));
    let markup;
    try {
        markup = execFileSync('php', ['-r', `
            require 'vendor/autoload.php';
            $app = (new class { use \\Tests\\CreatesApplication; })->createApplication();
            echo \\Illuminate\\Support\\Facades\\Blade::render(file_get_contents('php://stdin'), ['settings' => (object) []]);
        `], {
            cwd: root,
            input: source.slice(start, end),
            encoding: 'utf8',
            env: { ...process.env, APP_ENV: 'testing', APP_URL: 'http://localhost', DB_CONNECTION: 'sqlite', DB_DATABASE: ':memory:', LOG_CHANNEL: 'null', CACHE_DRIVER: 'array', SESSION_DRIVER: 'array', VIEW_COMPILED_PATH: compiledViews },
        });
    } finally {
        fs.rmSync(compiledViews, { recursive: true, force: true });
    }

    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setViewport({ width: 900, height: 900, hasTouch: true });
        await page.setContent(`<div id="systemModal"><div class="sys-setup-nav">${source.slice(navStart, navEnd)}</div><form><div class="sys-scheduled-shell d-none">${markup}</div></form></div>`);
        await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
        await page.addStyleTag({ path: path.join(root, 'public/css/app.css') });
        await page.addStyleTag({ path: path.join(root, 'public/css/admin-dashboard.css') });
        await page.addStyleTag({ content: source.slice(cssStart, cssEnd) });
        await page.addStyleTag({ content: source.slice(sysCssStart, sysCssEnd) });
        await page.addScriptTag({ content: source.slice(scriptStart, scriptEnd) });
        await page.tap('a[href="#sys-setup-bc-sync"]');
        assert.equal(await page.$eval('#sys-setup-bc-sync', el => el.classList.contains('sys-tab-active')), true);
        assert.equal(await page.$eval('#businessCentralSyncScheduleEnabled', el => el.checked), true);
        await page.tap('label[for="businessCentralSyncScheduleEnabled"]');
        assert.equal(await page.$eval('#businessCentralSyncScheduleEnabled', el => el.checked), false);
        assert.ok(await page.$eval('#businessCentralSyncInterval', el => el.getBoundingClientRect().width) <= 85);
        assert.ok(await page.$eval('#businessCentralFullSyncTime', el => el.getBoundingClientRect().width) <= 96);
        await page.$eval('#businessCentralSyncInterval', el => { el.value = '7'; });
        await page.$eval('#businessCentralFullSyncTime', el => { el.value = '18:45'; });
        assert.deepEqual(await page.$eval('#systemModal form', form => ({
            enabled: new FormData(form).getAll('business_central_sync_schedule_enabled'),
            interval: new FormData(form).get('business_central_sync_interval_minutes'),
            fullTime: new FormData(form).get('business_central_sync_full_time'),
        })), { enabled: ['0'], interval: '7', fullTime: '18:45' });
        await page.tap('label[for="businessCentralSyncScheduleEnabled"]');
        assert.equal(await page.$eval('#businessCentralSyncScheduleEnabled', el => el.checked), true);
    } finally {
        await browser.close();
    }
});
