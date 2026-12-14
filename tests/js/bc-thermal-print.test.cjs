const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { test } = require('node:test');
const puppeteer = require('puppeteer');

const root = path.resolve(__dirname, '../..');

test('invoice and sale notifications expire even while hovered, without stopping printing', async () => {
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setRequestInterception(true);
        page.on('request', request => request.respond({
            status: 200,
            contentType: 'text/html',
            body: '<html><head><meta name="csrf-token" content="test"></head><body><audio id="success-audio"></audio><audio id="error-audio"></audio><div id="receipt_section"></div></body></html>',
        }));
        await page.goto('http://pos-test.local/');
        for (const css of ['public/css/tailwind/app.css', 'public/css/vendor.css', 'public/css/app.css']) {
            await page.addStyleTag({ path: path.join(root, css) });
        }
        await page.addScriptTag({ path: path.join(root, 'public/js/vendor.js') });
        await page.addScriptTag({ path: path.join(root, 'public/js/functions.js') });
        await page.evaluate(() => {
            window.base_path = '';
            window.LANG = {};
            window.datepicker_date_format = 'yyyy-mm-dd';
            window.app_locale = 'en';
            window.non_utf8_languages = [];
        });
        await page.addScriptTag({ path: path.join(root, 'public/js/common.js') });
        await page.waitForFunction(() => toastr.options.closeOnHover === false && toastr.options.timeOut === '3000');

        await page.evaluate(() => {
            window.print = () => { window.printCalled = true; };
            $.ajax = options => { window.printRequest = options; };
            document.getElementById('success-audio').play = () => { throw new Error('Audio playback unavailable'); };
            document.getElementById('error-audio').play = () => Promise.reject(new Error('Audio playback blocked'));
            toastr.error('Product out of stock. Quantity 0 PCS available');
            toastr.success('Sale added successfully');
            __print_bc_invoice('/test-invoice');
        });
        await page.hover('.toast-success');
        await page.waitForFunction(() => !document.querySelector('#toast-container .toast'), { timeout: 6000 });
        assert.equal(await page.evaluate(() => !!window.printRequest), true);

        await page.evaluate(() => {
            __print_bc_invoice('/test-invoice');
            window.printRequest.success({ success: 1, html: '<div>Invoice</div>' });
            window.progressAfterSuccess = !!document.querySelector('.toast-info');
        });
        assert.equal(await page.evaluate(() => window.progressAfterSuccess), false);
        await page.waitForFunction(() => window.printCalled === true, { timeout: 3000 });
        await page.waitForFunction(() => !document.querySelector('.toast-info'), { timeout: 3000 });
        assert.equal(await page.$eval('#receipt_section', el => el.textContent), 'Invoice');

        await page.evaluate(() => {
            toastr.success('Another notification');
            window.__print_bc_thermal_receipt = () => {
                window.progressAtThermalPrint = !!document.querySelector('.toast-info');
            };
            __print_bc_invoice('/test-invoice');
            window.printRequest.success({ success: 1, html: '<div>Receipt</div>', thermal_receipt: true });
        });
        assert.equal(await page.evaluate(() => window.progressAtThermalPrint), false);
        assert.ok(await page.$('.toast-success'));

        await page.evaluate(() => {
            __print_bc_invoice('/test-invoice');
            window.printRequest.error();
            window.progressAfterError = !!document.querySelector('.toast-info');
        });
        assert.equal(await page.evaluate(() => window.progressAfterError), false);
        await page.waitForFunction(() => !document.querySelector('.toast-info'), { timeout: 3000 });
        assert.ok(await page.$('.toast-error'));
        await page.waitForFunction(() => !document.querySelector('#toast-container .toast'), { timeout: 6000 });
    } finally {
        await browser.close();
    }
});

test('thermal receipt prints in isolation without clipping on short paper', async () => {
    const receipt = execFileSync('php', ['-r', `
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
        $file = tempnam(sys_get_temp_dir(), 'bc-receipt-test');
        try {
            $image = imagecreatetruecolor(1241, 1754);
            $white = imagecolorallocate($image, 255, 255, 255);
            $black = imagecolorallocate($image, 0, 0, 0);
            imagefill($image, 0, 0, $white);
            foreach ([120, 750, 1500] as $y) {
                imagefilledrectangle($image, 24, $y, 400, $y + 20, $black);
            }
            imagepng($image, $file);
            imagedestroy($image);
            $method = new ReflectionMethod(App\\Http\\Controllers\\SellPosController::class, 'businessCentralThermalReceiptHtml');
            $method->setAccessible(true);
            echo $method->invoke($app->make(App\\Http\\Controllers\\SellPosController::class), [$file], 150);
        } finally {
            unlink($file);
        }
    `], {
        cwd: root,
        encoding: 'utf8',
        env: { ...process.env, APP_ENV: 'testing', DB_CONNECTION: 'sqlite', DB_DATABASE: ':memory:' },
    });

    const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'bc-thermal-print-'));
    const browser = await puppeteer.launch({ headless: true });
    try {
        const page = await browser.newPage();
        await page.setContent('<html><body><main>POS screen</main></body></html>');
        await page.addScriptTag({ path: path.join(root, 'public/js/functions.js') });
        await page.evaluate(html => {
            const append = document.body.appendChild;
            document.body.appendChild = function(element) {
                const result = append.call(this, element);
                if (element.tagName === 'IFRAME') {
                    element.contentWindow.print = () => { window.printCalled = true; };
                }
                return result;
            };
            window.$ = () => { throw new Error('Thermal printing must not use the application receipt section'); };
            window.$.ajax = options => options.success({
                success: 1, html, print_title: 'TEST-INVOICE', thermal_receipt: true,
            });
            window.__print_bc_invoice('/test-invoice');
        }, receipt);
        await page.waitForFunction(() => window.printCalled === true);
        const frame = page.frames().find(item => item !== page.mainFrame());
        assert.equal(await frame.title(), 'TEST-INVOICE');
        assert.equal(await frame.$('main'), null);

        const printPage = await browser.newPage();
        await printPage.setContent(await frame.content(), { waitUntil: 'load' });
        for (const [name, options, expectedPages] of [
            ['a4', { format: 'A4' }, 1],
            ['short-roll', { width: '80mm', height: '58mm' }, 6],
        ]) {
            const pdf = path.join(dir, `${name}.pdf`);
            await printPage.pdf({ path: pdf, ...options, preferCSSPageSize: false });
            const info = execFileSync('pdfinfo', [pdf], { encoding: 'utf8' });
            assert.equal(Number(info.match(/^Pages:\s+(\d+)/m)[1]), expectedPages);
            execFileSync('pdftoppm', ['-r', '72', '-png', pdf, path.join(dir, name)]);
            const images = fs.readdirSync(dir).filter(file => file.startsWith(`${name}-`) && file.endsWith('.png')).sort();
            const marks = JSON.parse(execFileSync('php', ['-r', `
                $marks = [];
                foreach (array_slice($argv, 1) as $file) {
                    $im = imagecreatefrompng($file);
                    $min = imagesx($im); $max = -1;
                    for ($y = 0; $y < imagesy($im); $y++) {
                        for ($x = 0; $x < imagesx($im); $x++) {
                            if ((imagecolorat($im, $x, $y) & 0xFFFFFF) < 0x808080) {
                                $min = min($min, $x); $max = max($max, $x);
                            }
                        }
                    }
                    $marks[] = $max < 0 ? 0 : $max - $min + 1;
                    imagedestroy($im);
                }
                echo json_encode($marks);
            `, ...images.map(file => path.join(dir, file))], { encoding: 'utf8' }));
            assert.ok(marks[0] >= 175 && marks[0] <= 185, 'first page contains an unscaled mark');
            if (name === 'short-roll') {
                assert.equal(marks.filter(width => width >= 175 && width <= 185).length, 3);
            }
        }
        await page.evaluate(() => {
            const printWindow = document.querySelector('iframe').contentWindow;
            printWindow.dispatchEvent(new Event('afterprint'));
        });
        assert.equal(await page.$('iframe'), null);
    } finally {
        await browser.close();
        for (const file of fs.readdirSync(dir)) fs.unlinkSync(path.join(dir, file));
        fs.rmdirSync(dir);
    }
});
