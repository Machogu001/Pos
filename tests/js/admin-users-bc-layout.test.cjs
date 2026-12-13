const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');

test('users page and Business Central setup remain usable on desktop and mobile', async () => {
    const users = fs.readFileSync(path.join(root, 'resources/views/admin/users.blade.php'), 'utf8');
    const dashboard = fs.readFileSync(path.join(root, 'resources/views/admin/dashboard.blade.php'), 'utf8');
    const usersStart = users.indexOf('<div class="dashboard-wrapper users-page"');
    const filtersEnd = users.indexOf('@if($isSuperadminAdminPanel)', users.indexOf('<!-- Filters Modal -->'));
    const bcStart = dashboard.indexOf('@php', dashboard.indexOf('<!-- Microsoft Dynamics 365 Business Central Modal -->'));
    const bcEnd = dashboard.indexOf('    <div class="modal fade" id="bcPaymentSettingsModal"', bcStart);
    const usersCss = users.match(/@section\('styles'\)\s*<style>([\s\S]*?)<\/style>/);
    const bcCssStart = dashboard.indexOf('        /* Business Central setup */');
    const bcCssEnd = dashboard.indexOf('        /* ── OTP-style switch', bcCssStart);
    const navStart = dashboard.indexOf('        function navigateBusinessCentralSetup(');
    const navEnd = dashboard.indexOf('        function navigateSystemSetup(', navStart);
    assert.ok(usersStart >= 0 && filtersEnd > usersStart && bcStart >= 0 && bcEnd > bcStart);
    assert.ok(usersCss && bcCssStart >= 0 && bcCssEnd > bcCssStart && navStart >= 0 && navEnd > navStart);

    const compiledViews = fs.mkdtempSync(path.join(os.tmpdir(), 'pos-admin-layout-'));
    let markup;
    try {
        markup = JSON.parse(execFileSync('php', ['-r', `
            require 'vendor/autoload.php';
            $app = (new class { use \\Tests\\CreatesApplication; })->createApplication();
            config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
            \\Illuminate\\Support\\Facades\\DB::purge('sqlite');
            \\Illuminate\\Support\\Facades\\Gate::define('admin', fn () => false);
            $authUser = new class extends \\App\\User {
                public function checkPermissionTo($permission, $guardName = null): bool { return false; }
            };
            $authUser->setRelation('roles', new \\Illuminate\\Database\\Eloquent\\Collection());
            \\Illuminate\\Support\\Facades\\Auth::setUser($authUser->forceFill(['id' => 1]));
            $fragments = json_decode(file_get_contents('php://stdin'), true);
            $user = (object) [
                'id' => 10, 'name' => 'Test User', 'username' => 'test-user', 'email' => 'test@example.invalid',
                'business' => (object) ['name' => 'Test Business'], 'subscriptions_count' => 0,
                'status' => 'active', 'last_login_at' => null,
            ];
            $data = [
                'users' => new \\Illuminate\\Pagination\\LengthAwarePaginator(collect([$user]), 1, 10),
                'stats' => ['total' => 1, 'active' => 1], 'businesses' => collect(),
                'dashboardRoute' => 'superadmin.admin.dashboard', 'usersIndexRoute' => 'superadmin.admin.users',
                'userStatusRoute' => 'superadmin.admin.users.update-status',
                'userShowRoute' => 'superadmin.admin.users.show', 'userDestroyRoute' => 'superadmin.admin.users.destroy',
                'settings' => (object) ['business_central_last_error' => 'Synthetic synchronization error'],
            ];
            echo json_encode([
                'users' => \\Illuminate\\Support\\Facades\\Blade::render($fragments['users'], $data),
                'bc' => \\Illuminate\\Support\\Facades\\Blade::render($fragments['bc'], $data),
            ], JSON_THROW_ON_ERROR);
        `], {
            cwd: root,
            input: JSON.stringify({ users: users.slice(usersStart, filtersEnd), bc: dashboard.slice(bcStart, bcEnd) }),
            encoding: 'utf8',
            env: { ...process.env, APP_ENV: 'testing', APP_URL: 'http://localhost', DB_CONNECTION: 'sqlite', DB_DATABASE: ':memory:', LOG_CHANNEL: 'null', CACHE_DRIVER: 'array', SESSION_DRIVER: 'array', VIEW_COMPILED_PATH: compiledViews },
        }));
    } finally {
        fs.rmSync(compiledViews, { recursive: true, force: true });
    }

    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        const setup = async (html, styles) => {
            await page.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">${html}`);
            await page.addStyleTag({ path: path.join(root, 'public/css/tailwind/app.css') });
            await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
            await page.addStyleTag({ content: styles });
            await page.addStyleTag({ path: path.join(root, 'public/css/app.css') });
        };
        await setup(markup.users, usersCss[1]);
        assert.ok(await page.$('#selectAll[aria-label]'));
        assert.ok(await page.$('.user-checkbox[aria-label]'));
        assert.ok(await page.$('#users-filter-status + select, label[for="users-filter-status"]'));
        const colors = await page.evaluate(() => ({
            heading: getComputedStyle(document.querySelector('.users-hero h1')).color,
            description: getComputedStyle(document.querySelector('.users-hero p')).color,
            filter: getComputedStyle(document.querySelector('#openUsersFiltersModal')).color,
            dashboard: getComputedStyle(document.querySelector('.users-hero-actions a')).color,
        }));
        assert.deepEqual(colors, {
            heading: 'rgb(255, 255, 255)',
            description: 'rgb(224, 236, 252)',
            filter: 'rgb(23, 69, 139)',
            dashboard: 'rgb(255, 255, 255)',
        });
        for (const [width, columns] of [[1440, 4], [900, 2], [390, 2]]) {
            await page.setViewport({ width, height: 800 });
            const layout = await page.evaluate(() => ({
                viewport: document.documentElement.clientWidth,
                content: document.documentElement.scrollWidth,
                columns: getComputedStyle(document.querySelector('.users-stats')).gridTemplateColumns.split(' ').length,
                tableScrollable: document.querySelector('.users-table-card .table-responsive').scrollWidth > document.querySelector('.users-table-card .table-responsive').clientWidth,
            }));
            assert.ok(layout.content <= layout.viewport, `Users page overflows at ${width}px`);
            assert.equal(layout.columns, columns);
            if (width === 390) assert.ok(layout.tableScrollable);
        }
        if (process.env.USERS_PREVIEW) {
            await page.setViewport({ width: 1200, height: 900 });
            await page.screenshot({ path: process.env.USERS_PREVIEW, fullPage: true });
        }

        await setup(markup.bc, dashboard.slice(bcCssStart, bcCssEnd));
        await page.addScriptTag({ content: dashboard.slice(navStart, navEnd) });
        await page.evaluate(() => {
            const modal = document.querySelector('#businessCentralModal');
            modal.style.display = 'block';
            modal.style.opacity = '1';
            modal.classList.add('show', 'in');
            document.querySelector('#bcSyncPanel').classList.remove('d-none');
        });
        const values = await page.$eval('#businessCentralSettingsForm', form => Array.from(new FormData(form).entries()));
        for (const width of [1440, 390]) {
            await page.setViewport({ width, height: 700 });
            const layout = await page.evaluate(() => {
                const modal = document.querySelector('.bc-modal');
                const body = document.querySelector('.bc-modal-body');
                const footer = document.querySelector('.bc-modal-footer').getBoundingClientRect();
                return {
                    width: modal.getBoundingClientRect().width, viewport: innerWidth,
                    bodyHeight: body.clientHeight, bodyScrollHeight: body.scrollHeight,
                    footerTop: footer.top, footerBottom: footer.bottom, viewportHeight: innerHeight,
                };
            });
            assert.ok(layout.width <= layout.viewport, `Modal overflows at ${width}px`);
            assert.ok(layout.bodyScrollHeight > layout.bodyHeight, `Modal body should scroll at ${width}px: ${JSON.stringify(layout)}`);
            assert.ok(layout.footerTop >= 0 && layout.footerBottom <= layout.viewportHeight, `Modal actions are outside the viewport at ${width}px: ${JSON.stringify(layout)}`);
        }
        for (const section of ['connection', 'services', 'locations', 'salespeople', 'invoices', 'behavior']) {
            await page.$eval(`.bc-setup-nav a[href="#bc-setup-${section}"]`, link => link.click());
            assert.equal(await page.$eval('.bc-setup-nav [aria-current="step"]', link => link.getAttribute('href')), `#bc-setup-${section}`);
            assert.ok(await page.$(`#bc-setup-${section}.bc-step-active`));
        }
        assert.deepEqual(await page.$eval('#businessCentralSettingsForm', form => Array.from(new FormData(form).entries())), values);
        assert.equal(await page.$eval('.bc-sync-error', alert => alert.getAttribute('role')), 'alert');
        if (process.env.BC_MODAL_PREVIEW) {
            await page.setViewport({ width: 1200, height: 900 });
            await page.screenshot({ path: process.env.BC_MODAL_PREVIEW });
        }
    } finally {
        await browser.close();
    }
});
