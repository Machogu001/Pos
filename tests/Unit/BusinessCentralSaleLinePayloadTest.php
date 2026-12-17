<?php

namespace Tests\Unit;

use App\Product;
use App\Services\BusinessCentralSyncService;
use App\TransactionSellLine;
use App\Unit;
use App\Utils\ProductUtil;
use App\Variation;
use Mockery;
use Tests\TestCase;

class BusinessCentralSaleLinePayloadTest extends TestCase
{
    public function test_it_restores_the_selected_unit_quantity_and_price_for_bc(): void
    {
        $productUtil = Mockery::mock(ProductUtil::class);
        $productUtil->shouldReceive('getProductUnitMultiplier')
            ->once()
            ->with(1, 10, 2, 1)
            ->andReturn(100);

        $baseUnit = new Unit(['short_name' => 'PCS']);
        $baseUnit->id = 1;
        $wholesaleUnit = new Unit(['short_name' => 'WHL']);
        $wholesaleUnit->id = 2;
        $product = new Product(['unit_id' => 1, 'sku' => 'ITM00038']);
        $product->id = 10;
        $product->setRelation('unit', $baseUnit);
        $variation = new Variation(['sub_sku' => 'ITM00038']);
        $line = new TransactionSellLine([
            'product_id' => 10,
            'sub_unit_id' => 2,
            'quantity' => 100,
            'unit_price_before_discount' => 6.05,
        ]);
        $line->setRelation('product', $product);
        $line->setRelation('sub_unit', $wholesaleUnit);
        $line->setRelation('variations', $variation);

        $payload = (new TestableBusinessCentralSyncService($productUtil))->linePayload($line, 1);

        $this->assertSame('WHL', $payload['unitOfMeasureCode']);
        $this->assertSame(1.0, $payload['quantity']);
        $this->assertSame(605.0, $payload['unitPrice']);
    }

    public function test_bc_bonus_is_converted_from_base_units_once_and_preserves_charged_quantity(): void
    {
        [$service, $line] = $this->bonusLine(100);
        $line->bc_unit_multiplier = 100;
        $line->bonus_quantity = 100;
        $line->bc_bonus_quantity = 100;
        $payload = $service->linePayload($line, 1);

        $this->assertSame(2.0, $payload['quantity']);
        $this->assertSame(1.0, $payload['bonusQuantity']);
        $this->assertSame(100.0, $payload['expectedQtyPerUnit']);
        $this->assertSame(300.0, $payload['expectedBaseQuantity']);
        $this->assertSame(605.0, $payload['unitPrice']);
    }

    public function test_bc_bonus_uses_the_configured_selected_unit(): void
    {
        [$service, $line] = $this->bonusLine(1, 'KGS');
        $line->quantity = 3;
        $line->unit_price_before_discount = 350;
        $line->bc_unit_multiplier = 1;
        $line->bonus_quantity = 1;
        $line->bc_bonus_quantity = 1;

        $payload = $service->linePayload($line, 1);

        $this->assertSame('KGS', $payload['unitOfMeasureCode']);
        $this->assertSame(3.0, $payload['quantity']);
        $this->assertSame(1.0, $payload['bonusQuantity']);
        $this->assertSame(4.0, $payload['expectedBaseQuantity']);
    }

    public function test_changed_unit_conversion_cannot_reinterpret_a_saved_bc_sale(): void
    {
        [$service, $line] = $this->bonusLine(120);
        $line->bc_unit_multiplier = 100;
        $line->bonus_quantity = 100;
        $line->bc_bonus_quantity = 100;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unit conversion for POS item ITM00038 changed');
        $service->linePayload($line, 1);
    }

    public function test_bc_base_quantity_is_rounded_to_the_saved_quantity_precision(): void
    {
        [$service, $line] = $this->bonusLine(100);
        $line->quantity = 0.1;
        $line->bc_unit_multiplier = 100;
        $line->bonus_quantity = 0.2;
        $line->bc_bonus_quantity = 0.2;

        $payload = $service->linePayload($line, 1);

        $this->assertSame(0.3, $payload['expectedBaseQuantity']);
        $this->assertStringContainsString('"expectedBaseQuantity":0.3', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public function test_bc_base_quantity_is_included_without_a_bonus(): void
    {
        [$service, $line] = $this->bonusLine(100);
        $line->bc_unit_multiplier = 100;
        $line->bonus_quantity = 0;
        $line->bc_bonus_quantity = 0;

        $payload = $service->linePayload($line, 1);

        $this->assertSame(200.0, $payload['expectedBaseQuantity']);
        $this->assertArrayNotHasKey('bonusQuantity', $payload);
    }

    public function test_bc_and_pos_bonuses_cannot_be_stacked_in_a_saved_line(): void
    {
        [$service, $line] = $this->bonusLine(100);
        $line->bc_unit_multiplier = 100;
        $line->bonus_quantity = 200;
        $line->bc_bonus_quantity = 100;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('saved BC bonus quantity');
        $service->linePayload($line, 1);
    }

    public function test_a_saved_bc_bonus_requires_its_original_unit_conversion(): void
    {
        [$service, $line] = $this->bonusLine(100);
        $line->bonus_quantity = 100;
        $line->bc_bonus_quantity = 100;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('saved BC unit conversion');
        $service->linePayload($line, 1);
    }

    private function bonusLine(float $multiplier, string $unitCode = 'WHL'): array
    {
        $productUtil = Mockery::mock(ProductUtil::class);
        $productUtil->shouldReceive('getProductUnitMultiplier')->once()->with(1, 10, 2, 1)->andReturn($multiplier);
        $baseUnit = new Unit(['short_name' => 'PCS']);
        $baseUnit->id = 1;
        $selectedUnit = new Unit(['short_name' => $unitCode]);
        $selectedUnit->id = 2;
        $product = new Product(['unit_id' => 1, 'sku' => 'ITM00038']);
        $product->id = 10;
        $product->setRelation('unit', $baseUnit);
        $line = new TransactionSellLine([
            'product_id' => 10, 'sub_unit_id' => 2, 'quantity' => 200, 'unit_price_before_discount' => 6.05,
        ]);
        $line->setRelation('product', $product);
        $line->setRelation('sub_unit', $selectedUnit);
        $line->setRelation('variations', new Variation(['sub_sku' => 'ITM00038']));

        return [new TestableBusinessCentralSyncService($productUtil), $line];
    }
}

class TestableBusinessCentralSyncService extends BusinessCentralSyncService
{
    public function __construct(ProductUtil $productUtil)
    {
        $this->productUtil = $productUtil;
    }

    public function linePayload(TransactionSellLine $line, int $businessId): array
    {
        return $this->saleLinePayload($line, $businessId);
    }
}
