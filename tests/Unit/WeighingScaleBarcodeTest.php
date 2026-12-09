<?php

namespace Tests\Unit;

use App\Services\WeighingScaleBarcode;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WeighingScaleBarcodeTest extends TestCase
{
    public function test_ean13_scale_labels_decode_whole_and_decimal_quantities_without_the_checksum(): void
    {
        $parser = app(WeighingScaleBarcode::class);
        $settings = ['label_prefix' => '21', 'product_sku_length' => 4, 'qty_length' => 4, 'qty_length_decimal' => -1];
        $this->assertEquals(['sku' => '10011', 'unpadded_sku' => '10011', 'quantity' => 25], $parser->parse('2110011000253', $settings));
        $settings['qty_length'] = 1;
        $settings['qty_length_decimal'] = 2;
        $this->assertEquals(['sku' => '10011', 'unpadded_sku' => '10011', 'quantity' => 1.25], $parser->parse($this->ean13('211001101250'), $settings));
        $settings['product_sku_prefix'] = 'ITM';
        $this->assertEquals(['sku' => 'ITM00123', 'unpadded_sku' => 'ITM123', 'quantity' => 0.001], $parser->parse($this->ean13('210012300001'), $settings));
    }

    public function test_total_quantity_digits_use_the_product_unit_for_pieces_and_weights(): void
    {
        $settings = [
            'label_prefix' => '21', 'product_sku_length' => 4, 'qty_length' => 4,
            'qty_length_decimal' => 2, 'quantity_length_includes_decimals' => 1, 'product_sku_prefix' => 'ITM',
        ];
        $parser = app(WeighingScaleBarcode::class);
        $this->assertEquals(25, $parser->parse('2110011000253', $settings, false)['quantity']);
        $weight = $parser->parse('2110010002104', $settings, true);
        $this->assertSame('ITM10010', $weight['sku']);
        $this->assertEquals(0.210, $weight['quantity']);
        $this->assertEquals(0.850, $parser->parse('2110010008502', $settings, true)['quantity']);
    }

    public function test_custom_lengths_check_the_final_digit_without_including_it_in_quantity(): void
    {
        $settings = [
            'label_prefix' => '21', 'product_sku_length' => 5, 'qty_length' => 4,
            'qty_length_decimal' => 2, 'quantity_length_includes_decimals' => 1,
        ];
        $parser = app(WeighingScaleBarcode::class);
        foreach (['2101001000850' => '010010', '2110100850' => '101'] as $data => $sku) {
            $settings['product_sku_length'] = strlen($sku) - 1;
            $barcode = $this->ean13((string) $data);
            $parsed = $parser->parse($barcode, $settings);
            $this->assertSame($sku, $parsed['sku']);
            $this->assertEquals(0.850, $parsed['quantity']);
            $invalid = substr($barcode, 0, -1).(((int) substr($barcode, -1) + 1) % 10);
            try {
                $parser->parse($invalid, $settings);
                $this->fail('Invalid custom-length checksum was accepted.');
            } catch (ValidationException $exception) {
                $this->assertSame(__('lang_v1.weighing_ean13_checksum_invalid'), $exception->validator->errors()->first());
            }
        }
    }

    public function test_new_layout_rejects_missing_digits_and_impossible_decimal_widths(): void
    {
        $settings = [
            'label_prefix' => '21', 'product_sku_length' => 4, 'qty_length' => 4,
            'qty_length_decimal' => 2, 'quantity_length_includes_decimals' => 1,
        ];
        foreach ([
            ['211001000210', $settings, __('lang_v1.weighing_scale_length_invalid', ['digits' => 13])],
            ['2110010002104', array_replace($settings, ['qty_length' => 0]), __('lang_v1.weighing_scale_layout_invalid')],
        ] as [$barcode, $layout, $message]) {
            try {
                app(WeighingScaleBarcode::class)->parse($barcode, $layout);
                $this->fail('Invalid configured scale label was accepted.');
            } catch (ValidationException $exception) {
                $this->assertSame($message, $exception->validator->errors()->first());
            }
        }
    }

    public function test_settings_convert_old_split_quantity_width_without_changing_its_decoded_value(): void
    {
        $settings = [
            'label_prefix' => '21', 'product_sku_length' => 4, 'qty_length' => 1, 'qty_length_decimal' => 2,
        ];
        $html = view('business.partials.settings_weighing_scale', ['weighing_scale_setting' => $settings])->render();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($document);
        $selected = $xpath->query('//select[@id="qty_length"]/option[@selected]')->item(0);
        $this->assertNotNull($selected);
        $this->assertSame('4', $selected->getAttribute('value'));
        $settings['qty_length'] = (int) $selected->getAttribute('value');
        $settings['quantity_length_includes_decimals'] = 1;
        $this->assertEquals(0.210, app(WeighingScaleBarcode::class)->parse('2110010002104', $settings)['quantity']);
    }

    public function test_invalid_labels_and_layouts_report_actionable_errors_instead_of_wrong_quantities(): void
    {
        $settings = ['label_prefix' => '21', 'product_sku_length' => 4, 'qty_length' => 4, 'qty_length_decimal' => -1];
        foreach ([
            ['2110011000254', $settings, 'weighing_ean13_checksum_invalid'],
            ['211001100025', $settings, 'weighing_ean13_invalid'],
            [$this->ean13('221001100025'), $settings, 'prefix_did_not_match'],
            [$this->ean13('211001100000'), $settings, 'weighing_ean13_quantity_invalid'],
            ['2110011000253', array_replace($settings, ['qty_length_decimal' => 0]), 'weighing_ean13_layout_invalid'],
            ['2110011000253', array_replace($settings, ['qty_length_decimal' => 'bad']), 'weighing_ean13_layout_invalid'],
            ['2110011000253', [], 'weighing_ean13_layout_invalid'],
        ] as [$barcode, $layout, $error]) {
            try {
                app(WeighingScaleBarcode::class)->parse($barcode, $layout);
                $this->fail('Invalid scale label was accepted.');
            } catch (ValidationException $exception) {
                $this->assertSame(__('lang_v1.'.$error), $exception->validator->errors()->first());
            }
        }
    }

    private function ean13(string $data): string
    {
        $sum = 0;
        foreach (str_split($data) as $position => $digit) {
            $sum += (int) $digit * ((strlen($data) - $position) % 2 === 0 ? 1 : 3);
        }

        return $data.((10 - $sum % 10) % 10);
    }
}
