const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');

test('subscription page is responsive and plan selection stays in sync', async () => {
    const source = fs.readFileSync(path.join(root, 'resources/views/subscription/plans.blade.php'), 'utf8');
    const start = source.indexOf('<div class="subscription-page">');
    const end = source.indexOf("@if(!$user->is_admin)\n<script>", start);
    const styles = source.match(/<style>([\s\S]*?)<\/style>/);
    assert.ok(start >= 0 && end > start && styles);

    const compiledViews = fs.mkdtempSync(path.join(os.tmpdir(), 'pos-subscription-view-'));
    let variants;
    try {
        variants = Object.fromEntries(['pending', 'active', 'expired', 'cancelled', 'none', 'admin'].map(status => [status, execFileSync('php', ['-r', `
            require 'vendor/autoload.php';
            $app = (new class { use \\Tests\\CreatesApplication; })->createApplication();
            config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
            \\Illuminate\\Support\\Facades\\DB::purge('sqlite');
            \\Illuminate\\Support\\Facades\\DB::statement('CREATE TABLE subscriptions (id INTEGER PRIMARY KEY, user_id INTEGER)');
            \\Illuminate\\Support\\Facades\\DB::statement('CREATE TABLE transactions (id INTEGER PRIMARY KEY, type TEXT, sub_type TEXT, subscription_no TEXT, transaction_date TEXT, created_at TEXT, invoice_no TEXT, final_total REAL)');
            \\Illuminate\\Support\\Facades\\DB::table('subscriptions')->insert(['id' => 1, 'user_id' => 1]);
            \\Illuminate\\Support\\Facades\\DB::table('transactions')->insert([
                'id' => 1, 'type' => 'sell', 'sub_type' => 'subscription_invoice',
                'subscription_no' => 'sub_invoice_1_test', 'transaction_date' => '2026-01-01',
                'created_at' => '2026-01-01', 'invoice_no' => 'TEST-001', 'final_total' => 100,
            ]);
            $status = getenv('SUBSCRIPTION_STATUS');
            $user = (new \\App\\User())->forceFill(['id' => 1, 'is_admin' => $status === 'admin', 'role' => 'user']);
            $user->setRelation('business', new \\App\\Business());
            \\Illuminate\\Support\\Facades\\Auth::setUser($user);
            $subscription = in_array($status, ['none', 'admin']) ? null : (object) [
                'id' => 1, 'status' => $status, 'billing_cycle' => 'yearly',
                'plan_name' => 'Yearly Plan', 'amount' => 1200, 'mpesa_receipt' => null,
                'start_date' => '2026-01-01', 'end_date' => '2099-01-01',
            ];
            echo \\Illuminate\\Support\\Facades\\Blade::render(file_get_contents('php://stdin'), [
                'user' => $user, 'userSubscription' => $subscription,
                'hasActiveSubscription' => $status === 'active', 'hasExpiredSubscription' => $status === 'expired',
                'canShowActionButtons' => $status !== 'active', 'latestPayment' => null,
                'paymentHistory' => collect([(object) [
                    'id' => 1, 'created_at' => \\Carbon\\Carbon::parse('2026-01-01'),
                    'amount' => 100, 'transaction_status' => 'paid', 'mpesa_receipt_number' => 'TEST-RECEIPT',
                ]]),
                'plans' => [
                    'monthly' => ['name' => 'Monthly', 'price' => 100],
                    'quarterly' => ['name' => 'Quarterly', 'price' => 300],
                    'yearly' => ['name' => 'Yearly', 'price' => 1200],
                ],
            ]);
        `], {
            cwd: root,
            input: source.slice(start, end),
            encoding: 'utf8',
            env: { ...process.env, SUBSCRIPTION_STATUS: status, APP_ENV: 'testing', APP_URL: 'http://localhost', DB_CONNECTION: 'sqlite', DB_DATABASE: ':memory:', LOG_CHANNEL: 'null', CACHE_DRIVER: 'array', SESSION_DRIVER: 'array', VIEW_COMPILED_PATH: compiledViews },
        })]));
    } finally {
        fs.rmSync(compiledViews, { recursive: true, force: true });
    }

    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.goto(pathToFileURL(path.join(root, 'public/js/pos.js')).href);
        await page.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">${variants.pending}`);
        await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
        await page.addStyleTag({ path: path.join(root, 'public/css/app.css') });
        await page.addStyleTag({ content: styles[1] });

        assert.equal(await page.$eval('[data-plan-key="yearly"]', button => button.getAttribute('aria-pressed')), 'true');
        assert.equal(await page.$eval('#phone', input => input.type), 'tel');
        assert.equal(await page.$$eval('.subscription-history table', tables => tables.length), 2);
        for (const width of [1440, 900, 390]) {
            await page.setViewport({ width, height: 900 });
            const layout = await page.evaluate(() => ({
                viewport: document.documentElement.clientWidth,
                content: document.documentElement.scrollWidth,
                planColumns: getComputedStyle(document.querySelector('#planCardsGrid')).gridTemplateColumns.split(' ').length,
            }));
            assert.ok(layout.content <= layout.viewport, `Unexpected page overflow at ${width}px: ${JSON.stringify(layout)}`);
            assert.equal(layout.planColumns, width <= 420 ? 1 : 3);
        }
        await page.click('[data-plan-key="monthly"]');
        assert.equal(await page.$eval('#subscription_plan', select => select.value), 'monthly');
        assert.equal(await page.$eval('[data-plan-key="monthly"]', button => button.getAttribute('aria-pressed')), 'true');
        assert.equal(await page.$$eval('.plan-check', checks => checks.length), 1);
        await page.click('[data-plan-key="quarterly"]');
        assert.equal(await page.$eval('#subscription_plan', select => select.value), 'quarterly');
        assert.equal(await page.$$eval('.plan-check', checks => checks.length), 1);
        if (process.env.SUBSCRIPTION_PREVIEW) {
            await page.setViewport({ width: 1200, height: 1000 });
            await page.screenshot({ path: process.env.SUBSCRIPTION_PREVIEW, fullPage: true });
        }
        for (const status of ['active', 'expired', 'cancelled', 'none', 'admin']) {
            await page.setContent(variants[status]);
            if (status === 'admin') {
                assert.equal(await page.$('.subscription-layout'), null);
            } else if (status === 'active') {
                assert.ok(await page.$('#subscriptionActionPanel.d-none'));
                assert.equal(await page.$('#phone'), null);
            } else {
                assert.ok(await page.$('#phone'), `Missing payment form for ${status}`);
            }
        }
    } finally {
        await browser.close();
    }
});
