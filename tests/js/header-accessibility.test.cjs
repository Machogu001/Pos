const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test } = require('node:test');

test('clock-in and clock-out buttons have accessible names', () => {
    const compiledViews = fs.mkdtempSync(path.join(os.tmpdir(), 'pos-header-view-'));
    let markup;
    try {
        markup = execFileSync('php', ['-r', `
        require 'vendor/autoload.php';
        $app = (new class { use \\Tests\\CreatesApplication; })->createApplication();
        $source = file_get_contents('Modules/Essentials/Resources/views/layouts/partials/header_part.blade.php');
        echo \\Illuminate\\Support\\Facades\\Blade::render($source, [
            '__is_essentials_enabled' => true,
            'is_employee_allowed' => true,
            'clock_in' => null,
        ]);
    `], {
        cwd: path.resolve(__dirname, '../..'),
        encoding: 'utf8',
            env: { ...process.env, APP_ENV: 'testing', LOG_CHANNEL: 'null', CACHE_DRIVER: 'array', SESSION_DRIVER: 'array', VIEW_COMPILED_PATH: compiledViews },
        });
    } finally {
        fs.rmSync(compiledViews, { recursive: true, force: true });
    }
    assert.match(markup, /data-type="clock_in"\s+aria-label="Clock In"/i);
    assert.match(markup, /data-type="clock_out"\s+aria-label="Clock Out"/i);
});
