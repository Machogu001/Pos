const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');

test('login password visibility has an accessible name and keyboard state', async () => {
    const source = fs.readFileSync(path.join(root, 'resources/views/auth/login.blade.php'), 'utf8');
    const start = source.indexOf(`<div class="form-group has-feedback {{ $errors->has('password')`);
    const end = source.indexOf(`<div class="form-group {{ $errors->has('otp_delivery_method')`, start);
    const scriptStart = source.indexOf("            $('#show_hide_icon').on('click', function(e) {");
    const scriptEnd = source.indexOf('        });\n        })', scriptStart);
    assert.ok(start >= 0 && end > start && scriptStart >= 0 && scriptEnd > scriptStart);
    const compiledViews = fs.mkdtempSync(path.join(os.tmpdir(), 'pos-login-view-'));
    let markup;
    try {
        markup = execFileSync('php', ['-r', `
        require 'vendor/autoload.php';
        $app = (new class { use \\Tests\\CreatesApplication; })->createApplication();
        $source = file_get_contents('php://stdin');
        echo \\Illuminate\\Support\\Facades\\Blade::render(
            $source,
            ['password' => null, 'errors' => new \\Illuminate\\Support\\ViewErrorBag()]
        );
    `], {
        cwd: root,
        input: source.slice(start, end),
        encoding: 'utf8',
            env: { ...process.env, APP_ENV: 'testing', APP_URL: 'http://localhost', LOG_CHANNEL: 'null', CACHE_DRIVER: 'array', SESSION_DRIVER: 'array', VIEW_COMPILED_PATH: compiledViews },
        });
    } finally {
        fs.rmSync(compiledViews, { recursive: true, force: true });
    }
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.goto(pathToFileURL(path.join(root, 'public/js/pos.js')).href);
        await page.setContent(`<form>${markup}</form>`);
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.addScriptTag({ content: source.slice(scriptStart, scriptEnd + '        });'.length) });
        assert.equal(await page.$eval('label[for="password"]', label => label.control.id), 'password');
        assert.equal(await page.$eval('a', link => link.tabIndex), 0);
        assert.equal(await page.$eval('#show_hide_icon', button => button.getAttribute('aria-label')), 'Show password');
        assert.equal(await page.$eval('#show_hide_icon', button => button.closest('label')), null);
        await page.focus('#show_hide_icon');
        await page.keyboard.press('Space');
        assert.equal(await page.$eval('#password', input => input.type), 'text');
        assert.equal(await page.$eval('#show_hide_icon', button => button.getAttribute('aria-pressed')), 'true');
        await page.keyboard.press('Space');
        assert.equal(await page.$eval('#password', input => input.type), 'password');
        assert.equal(await page.$eval('#show_hide_icon', button => button.getAttribute('aria-pressed')), 'false');
    } finally {
        await browser.close();
    }
});
