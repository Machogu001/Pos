const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');

test('stock help remains available when legacy tooltips are disabled', () => {
    const output = JSON.parse(execFileSync('php', ['-r', `
        require 'vendor/autoload.php';
        $app = (new class { use \\Tests\\CreatesApplication; })->createApplication();
        $source = file_get_contents('resources/views/product/partials/quick_add_product.blade.php');
        preg_match("/@show_tooltip\\(__\\('tooltip.enable_stock'\\)\\).*?@endif/s", $source, $matches);
        if (empty($matches[0])) { throw new \\RuntimeException('Stock help not found'); }
        session()->put('business.enable_tooltip', 1);
        $enabled = \\Illuminate\\Support\\Facades\\Blade::render($matches[0]);
        session()->put('business.enable_tooltip', 0);
        $disabled = \\Illuminate\\Support\\Facades\\Blade::render($matches[0]);
        echo json_encode(['enabled' => $enabled, 'disabled' => $disabled]);
    `], {
        cwd: root,
        encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'testing', LOG_CHANNEL: 'null', CACHE_DRIVER: 'array', SESSION_DRIVER: 'array' },
    }));
    assert.match(output.enabled, /help-popover-trigger/);
    assert.doesNotMatch(output.enabled, /help-block/);
    assert.doesNotMatch(output.disabled, /help-popover-trigger/);
    assert.match(output.disabled, /Enable stock management at product level/);
});

test('table header help remains accessible without sorting the column', async () => {
    const markup = execFileSync('php', ['-r', `
        require 'vendor/autoload.php';
        $app = (new class { use \\Tests\\CreatesApplication; })->createApplication();
        echo view('purchase.partials.purchase_table')->render();
    `], {
        cwd: root,
        encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'testing', LOG_CHANNEL: 'null', CACHE_DRIVER: 'array', SESSION_DRIVER: 'array' },
    });
    const scripts = fs.readFileSync(path.join(root, 'resources/views/layouts/partials/javascripts.blade.php'), 'utf8');
    const start = scripts.indexOf('        function initializeHelpOverlays(context) {');
    const end = scripts.indexOf("        $('.side-bar-collapse')", start);
    assert.ok(start >= 0 && end > start);
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.goto(pathToFileURL(path.join(root, 'public/js/pos.js')).href);
        await page.setContent(markup);
        await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.addScriptTag({ content: scripts.slice(start, end) });
        await page.evaluate(() => {
            window.headerEvents = 0;
            const header = document.querySelector('th:has(.help-tooltip-trigger)');
            header.addEventListener('click', () => window.headerEvents++);
            header.addEventListener('keydown', () => window.headerEvents++);
        });
        await page.focus('th .help-tooltip-trigger');
        await page.waitForSelector('.tooltip-inner', { visible: true });
        assert.match(await page.$eval('.tooltip-inner', element => element.textContent), /Amount to receive.*Amount to pay/);
        await page.keyboard.press('Enter');
        await page.click('th .help-tooltip-trigger');
        assert.equal(await page.evaluate(() => window.headerEvents), 0);
        await page.$eval('th:has(.help-tooltip-trigger)', header => header.click());
        assert.equal(await page.evaluate(() => window.headerEvents), 1);
    } finally {
        await browser.close();
    }
});

test('shortcut help displays its formatted table safely on focus', async () => {
    const markup = execFileSync('php', ['-r', `
        require 'vendor/autoload.php';
        $app = (new class { use \\Tests\\CreatesApplication; })->createApplication();
        echo \\Illuminate\\Support\\Facades\\Blade::render(
            '<x-help-popover label="Keyboard shortcuts">@include("purchase.partials.keyboard_shortcuts_details")</x-help-popover>',
            ['shortcuts' => ['pos' => ['recent_product_quantity' => '" <img src=x onerror=alert(1)>']]]
        );
    `], {
        cwd: root,
        encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'testing', LOG_CHANNEL: 'null', CACHE_DRIVER: 'array', SESSION_DRIVER: 'array' },
    });
    const scripts = fs.readFileSync(path.join(root, 'resources/views/layouts/partials/javascripts.blade.php'), 'utf8');
    const start = scripts.indexOf('        function initializeHelpOverlays(context) {');
    const end = scripts.indexOf("        $('.side-bar-collapse')", start);
    assert.ok(start >= 0 && end > start);
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.goto(pathToFileURL(path.join(root, 'public/js/pos.js')).href);
        await page.setContent(markup);
        await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.addScriptTag({ content: scripts.slice(start, end) });
        await page.focus('.help-popover-trigger');
        await page.waitForSelector('.popover table', { visible: true });
        assert.match(await page.$eval('.popover', element => element.textContent), /<img src=x onerror=alert\(1\)>/);
        assert.equal(await page.$('.popover img'), null);
        await page.keyboard.press('Escape');
        await page.waitForFunction(() => !document.querySelector('.popover'));
    } finally {
        await browser.close();
    }
});

test('mouse users can hover help content and dismiss it with Escape', async () => {
    const markup = execFileSync('php', ['-r', `
        require 'vendor/autoload.php';
        $app = (new class { use \\Tests\\CreatesApplication; })->createApplication();
        echo \\Illuminate\\Support\\Facades\\Blade::render(
            '<x-help-tooltip label="Field" message="A helpful explanation" /> @show_tooltip("A formatted hint")'
        );
    `], {
        cwd: root,
        encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'testing', LOG_CHANNEL: 'null', CACHE_DRIVER: 'array', SESSION_DRIVER: 'array' },
    });
    const scripts = fs.readFileSync(path.join(root, 'resources/views/layouts/partials/javascripts.blade.php'), 'utf8');
    const start = scripts.indexOf('        function initializeHelpOverlays(context) {');
    const end = scripts.indexOf("        $('.side-bar-collapse')", start);
    const styles = fs.readFileSync(path.join(root, 'resources/views/layouts/partials/css.blade.php'), 'utf8');
    const helpStyles = styles.match(/@media \(any-hover: hover\)\s*\{\s*\.help-hoverable\s*\{[^}]*\}\s*\}/);
    assert.ok(start >= 0 && end > start);
    assert.ok(helpStyles);
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.goto(pathToFileURL(path.join(root, 'public/js/pos.js')).href);
        await page.setContent(`<input aria-label="Other field"><div style="margin:150px">${markup}</div>`);
        await page.evaluate(() => {
            const matchMedia = window.matchMedia.bind(window);
            window.matchMedia = query => query === '(any-hover: hover)' ? { matches: true } : matchMedia(query);
        });
        await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
        await page.addStyleTag({ content: helpStyles[0].match(/\.help-hoverable\s*\{[^}]*\}/)[0] });
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.addScriptTag({ content: scripts.slice(start, end) });
        await page.evaluate(() => {
            window.inputEscapes = 0;
            document.querySelector('input').addEventListener('keydown', event => {
                if (event.key === 'Escape') window.inputEscapes++;
            });
        });

        for (const [trigger, overlay] of [
            ['.help-tooltip-trigger', '.tooltip'],
            ['.help-popover-trigger', '.popover'],
        ]) {
            await page.focus('input');
            await page.hover(trigger);
            await page.waitForSelector(`${overlay}.in`, { visible: true });
            await page.hover(overlay);
            await new Promise(resolve => setTimeout(resolve, 600));
            assert.ok(await page.$(`${overlay}.in`), 'Help should remain visible while hovering its content');
            await page.keyboard.press('Escape');
            await page.waitForFunction(selector => !document.querySelector(selector), {}, overlay);
            assert.equal(await page.evaluate(() => window.inputEscapes), 0);
            await page.mouse.move(10, 10);
        }
    } finally {
        await browser.close();
    }
});

test('help buttons work on initial and dynamically inserted forms', async () => {
    const markup = execFileSync('php', ['-r', `
        require 'vendor/autoload.php';
        $app = (new class { use \\Tests\\CreatesApplication; })->createApplication();
        echo \\Illuminate\\Support\\Facades\\Blade::render(
            '<x-help-tooltip :label="$label" :message="$message" />',
            ['label' => 'Payment account', 'message' => 'Choose an account for this payment.']
        );
    `], {
        cwd: root,
        encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'testing', LOG_CHANNEL: 'null', CACHE_DRIVER: 'array', SESSION_DRIVER: 'array' },
    });

    const scripts = fs.readFileSync(path.join(root, 'resources/views/layouts/partials/javascripts.blade.php'), 'utf8');
    const start = scripts.indexOf('        function initializeHelpOverlays(context) {');
    const end = scripts.indexOf("        $('.side-bar-collapse')", start);
    assert.ok(start >= 0 && end > start);
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setViewport({ width: 390, height: 812, isMobile: true, hasTouch: true });
        await page.goto(pathToFileURL(path.join(root, 'public/js/pos.js')).href);
        await page.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">
            <form id="form">${markup}</form><div id="dynamic"></div>
            <div id="outside" style="position:fixed; right:0; bottom:0; width:40px; height:40px"></div>`);
        await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.addScriptTag({ content: scripts.slice(start, end) });
        await page.evaluate(() => {
            window.submissions = 0;
            document.querySelector('#form').addEventListener('submit', event => {
                event.preventDefault();
                window.submissions++;
            });
        });

        assert.equal(await page.$eval('#form button', button => button.type), 'button');
        const color = await page.$eval('#form button', button => getComputedStyle(button).color);
        const channels = color.match(/\d+/g).map(Number);
        assert.ok(channels[2] > channels[0] && channels[2] > channels[1], 'Help icons should be blue');
        await page.focus('#form button');
        await page.waitForSelector('.tooltip .tooltip-inner', { visible: true });
        assert.equal(await page.$eval('.tooltip-inner', el => el.textContent), 'Choose an account for this payment.');
        await page.keyboard.press('Escape');
        await page.waitForFunction(() => !document.querySelector('.tooltip'));

        await page.$eval('#form button', button => button.blur());
        await page.$eval('#dynamic', (container, html) => { container.innerHTML = html; }, markup);
        await page.focus('#dynamic button');
        await page.waitForSelector('.tooltip .tooltip-inner', { visible: true });
        assert.equal(await page.$eval('.tooltip-inner', el => el.textContent), 'Choose an account for this payment.');
        await page.hover('#dynamic button');
        await page.mouse.move(700, 500);
        assert.ok(await page.$('.tooltip'), 'Moving the mouse away must not dismiss focused help');
        await page.$eval('#dynamic button', button => button.blur());
        await page.waitForFunction(() => !document.querySelector('.tooltip'));
        await page.click('#form button');
        assert.equal(await page.evaluate(() => window.submissions), 0);
        await page.waitForSelector('.tooltip .tooltip-inner', { visible: true });
        await page.tap('#outside');
        await page.waitForFunction(() => !document.querySelector('.tooltip'));
        await page.tap('#dynamic button');
        await page.waitForFunction(() => {
            const button = document.querySelector('#dynamic button');
            const tooltip = document.getElementById(button.getAttribute('aria-describedby'));
            return tooltip && tooltip.classList.contains('in');
        });
        await page.tap('#outside');
        await page.waitForFunction(() => !document.querySelector('.tooltip'));
    } finally {
        await browser.close();
    }
});

test('legacy help preserves formatted content and supports keyboard and touch', async () => {
    const result = JSON.parse(execFileSync('php', ['-r', `
        require 'vendor/autoload.php';
        $app = (new class { use \\Tests\\CreatesApplication; })->createApplication();
        $message = 'A "quoted" <b>hint</b>';
        session()->put('business.enable_tooltip', 1);
        $enabled = \\Illuminate\\Support\\Facades\\Blade::render('@show_tooltip($message)', ['message' => $message]);
        session()->put('business.enable_tooltip', 0);
        $disabled = \\Illuminate\\Support\\Facades\\Blade::render('@show_tooltip($message)', ['message' => $message]);
        echo json_encode(['enabled' => $enabled, 'disabled' => $disabled]);
    `], {
        cwd: root,
        encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'testing', LOG_CHANNEL: 'null', CACHE_DRIVER: 'array', SESSION_DRIVER: 'array' },
    }));
    assert.equal(result.disabled.trim(), '');
    const scripts = fs.readFileSync(path.join(root, 'resources/views/layouts/partials/javascripts.blade.php'), 'utf8');
    const start = scripts.indexOf('        function initializeHelpOverlays(context) {');
    const end = scripts.indexOf("        $('.side-bar-collapse')", start);
    assert.ok(start >= 0 && end > start);
    const styles = fs.readFileSync(path.join(root, 'resources/views/layouts/partials/css.blade.php'), 'utf8');
    const tabStyles = styles.match(/\.nav-tabs > li\.help-tab \{[\s\S]*?\n\t\}/);
    assert.ok(tabStyles);

    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setViewport({ width: 390, height: 812, isMobile: true, hasTouch: true });
        await page.goto(pathToFileURL(path.join(root, 'public/js/pos.js')).href);
        await page.setContent(`<meta name="viewport" content="width=device-width, initial-scale=1">
            <form id="form"><ul class="nav nav-tabs"><li class="help-tab active">
            <a id="tab" href="#tab">Pending</a><span class="help-tab-trigger">${result.enabled}</span>
            </li></ul></form><div id="dynamic"></div>
            <div id="outside" style="position:fixed; right:0; bottom:0; width:40px; height:40px"></div>`);
        await page.addStyleTag({ path: path.join(root, 'public/css/vendor.css') });
        await page.addStyleTag({ content: tabStyles[0] });
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.addScriptTag({ content: scripts.slice(start, end) });
        await page.evaluate(() => {
            window.submissions = 0;
            window.tabActivations = 0;
            document.querySelector('#tab').addEventListener('click', event => {
                event.preventDefault();
                window.tabActivations++;
            });
            document.querySelector('#form').addEventListener('submit', event => {
                event.preventDefault();
                window.submissions++;
            });
        });

        assert.equal(await page.$eval('#form button', el => el.getAttribute('aria-label')), 'A "quoted" hint');
        const bounds = await page.evaluate(() => {
            const text = document.createRange();
            text.selectNodeContents(document.querySelector('#tab'));
            return { text: text.getBoundingClientRect().right, help: document.querySelector('#form button').getBoundingClientRect().left };
        });
        assert.ok(bounds.text < bounds.help, `Tab text and help overlap: ${JSON.stringify(bounds)}`);
        await page.focus('#form button');
        await page.waitForSelector('.popover .popover-content', { visible: true });
        assert.equal(await page.$eval('.popover-content b', el => el.textContent), 'hint');
        assert.match(await page.$eval('.popover-content', el => el.textContent), /A "quoted"/);
        await page.keyboard.press('Escape');
        await page.waitForFunction(() => !document.querySelector('.popover'));
        await page.click('#form button');
        assert.equal(await page.evaluate(() => window.tabActivations), 0);

        await page.$eval('#form button', el => el.blur());
        await page.mouse.move(350, 750);
        await page.waitForFunction(() => !document.querySelector('.popover'));
        await page.$eval('#dynamic', (container, html) => { container.innerHTML = html; }, result.enabled);
        await page.tap('#dynamic button');
        await page.waitForFunction(() => {
            const button = document.querySelector('#dynamic button');
            const popover = document.getElementById(button.getAttribute('aria-describedby'));
            return popover && popover.classList.contains('in');
        });
        await page.tap('#outside');
        await page.waitForFunction(() => !document.querySelector('.popover'));
        assert.equal(await page.evaluate(() => window.submissions), 0);
    } finally {
        await browser.close();
    }
});
