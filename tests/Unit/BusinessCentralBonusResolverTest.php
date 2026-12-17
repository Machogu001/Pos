<?php

namespace Tests\Unit;

use App\Exceptions\BusinessCentralConfigurationException;
use App\Services\BusinessCentralBonusResolver;
use PHPUnit\Framework\TestCase;

class BusinessCentralBonusResolverTest extends TestCase
{
    public function test_bonus_uses_inclusive_quantity_brackets_and_does_not_repeat(): void
    {
        $resolver = new BusinessCentralBonusResolver();
        $setup = $this->promotionSetup();

        $this->assertSame(0.0, $resolver->resolve($setup, 'ITEM1', 'WHL', 4, '2026-12-16'));
        $this->assertSame(2.0, $resolver->resolve($setup, 'ITEM1', 'WHL', 5, '2026-12-16'));
        $this->assertSame(2.0, $resolver->resolve($setup, 'ITEM1', 'WHL', 10, '2026-12-16'));
        $this->assertSame(0.0, $resolver->resolve($setup, 'ITEM1', 'WHL', 11, '2026-12-16'));
    }

    public function test_zero_bonus_upper_limit_is_unbounded(): void
    {
        $setup = $this->promotionSetup();
        $setup['bonusRules'][0]['maximumQuantity'] = 0;
        $resolver = new BusinessCentralBonusResolver();

        $this->assertSame(0.0, $resolver->resolve($setup, 'ITEM1', 'WHL', 4, '2026-12-16'));
        $this->assertSame(2.0, $resolver->resolve($setup, 'ITEM1', 'WHL', 5, '2026-12-16'));
        $this->assertSame(2.0, $resolver->resolve($setup, 'ITEM1', 'WHL', 100, '2026-12-16'));
    }

    public function test_legacy_bonus_rules_are_restricted_to_wholesale_and_honor_item_flag(): void
    {
        $resolver = new BusinessCentralBonusResolver();
        $setup = $this->promotionSetup();
        $this->assertSame(0.0, $resolver->resolve($setup, 'ITEM1', 'PCS', 5, '2026-12-16'));
        $setup['items'][0]['allowBonus'] = false;
        $this->assertSame(0.0, $resolver->resolve($setup, 'ITEM1', 'WHL', 5, '2026-12-16'));
    }

    public function test_dated_bonus_uses_its_configured_unit_instead_of_a_fixed_unit(): void
    {
        $setup = $this->promotionSetup();
        $setup['bonusRules'][0]['unitOfMeasureCode'] = 'PCS';
        $resolver = new BusinessCentralBonusResolver();

        $this->assertSame(2.0, $resolver->resolve($setup, 'ITEM1', 'PCS', 5, '2026-12-16'));
        $this->assertSame(0.0, $resolver->resolve($setup, 'ITEM1', 'WHL', 5, '2026-12-16'));
    }

    public function test_overlapping_rules_use_first_bc_entry(): void
    {
        $setup = $this->promotionSetup();
        $setup['bonusRules'][] = [
            'itemNumber' => 'ITEM1', 'entryNumber' => 1,
            'minimumQuantity' => 5, 'maximumQuantity' => 10, 'bonusQuantity' => 1,
        ];
        $this->assertSame(1.0, (new BusinessCentralBonusResolver())->resolve($setup, 'ITEM1', 'WHL', 5, '2026-12-16'));
    }

    public function test_bonus_requires_matching_unit_and_inclusive_active_dates(): void
    {
        $setup = $this->promotionSetup();
        $setup['bonusRules'][0] += [
            'unitOfMeasureCode' => 'WHL',
            'startingDate' => '2026-12-01',
            'endingDate' => '2026-12-31',
        ];
        $resolver = new BusinessCentralBonusResolver();

        $this->assertSame(2.0, $resolver->resolve($setup, 'ITEM1', 'WHL', 5, '2026-12-01'));
        $this->assertSame(2.0, $resolver->resolve($setup, 'ITEM1', 'WHL', 5, '2026-12-31'));
        $this->assertSame(0.0, $resolver->resolve($setup, 'ITEM1', 'WHL', 5, '2026-11-30'));
        $this->assertSame(0.0, $resolver->resolve($setup, 'ITEM1', 'WHL', 5, '2027-01-01'));
        $this->assertSame(0.0, $resolver->resolve($setup, 'ITEM1', 'PCS', 5, '2026-12-16'));
    }

    public function test_missing_item_for_matching_rule_is_an_error(): void
    {
        $setup = $this->promotionSetup();
        $setup['items'] = [];
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('promotion item ITEM1 is missing');
        (new BusinessCentralBonusResolver())->resolve($setup, 'ITEM1', 'WHL', 5, '2026-12-16');
    }

    public function test_invalid_sale_date_is_rejected(): void
    {
        $this->expectException(BusinessCentralConfigurationException::class);
        $this->expectExceptionMessage('valid sale date');
        (new BusinessCentralBonusResolver())->resolve($this->promotionSetup(), 'ITEM1', 'WHL', 5, '2026-02-30');
    }

    private function promotionSetup(): array
    {
        return [
            'items' => [['number' => 'ITEM1', 'allowBonus' => true]],
            'bonusRules' => [[
                'itemNumber' => 'ITEM1', 'entryNumber' => 2,
                'minimumQuantity' => 5, 'maximumQuantity' => 10, 'bonusQuantity' => 2,
            ]],
        ];
    }
}
