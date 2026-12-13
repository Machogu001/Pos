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
