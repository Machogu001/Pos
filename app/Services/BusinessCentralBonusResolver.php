<?php

namespace App\Services;

use App\Exceptions\BusinessCentralConfigurationException;

class BusinessCentralBonusResolver
{
    /**
     * Return free quantity in the selected unit, without increasing the charged quantity.
     */
    public function resolve(array $promotions, string $itemNumber, string $unit, float $quantity, string $date): float
    {
        if (trim($itemNumber) === '' || trim($unit) === '' || ! is_finite($quantity) || $quantity <= 0) {
            throw new BusinessCentralConfigurationException('BC bonus calculation requires an item and a positive finite quantity.');
        }
        if (! isset($promotions['bonusRules'], $promotions['items'])
            || ! is_array($promotions['bonusRules']) || ! is_array($promotions['items'])) {
            throw new BusinessCentralConfigurationException('BC promotion snapshot is invalid. Synchronize BC prices again.');
        }
        if (! $this->isValidDate($date)) {
            throw new BusinessCentralConfigurationException('BC bonus calculation requires a valid sale date.');
        }

        $number = mb_strtoupper(trim($itemNumber));
        $selectedUnit = mb_strtoupper(trim($unit));
        $applicable = [];
        foreach ($promotions['bonusRules'] as $rule) {
            if (! is_array($rule) || ! is_string($rule['itemNumber'] ?? null)
                || ! is_numeric($rule['minimumQuantity'] ?? null)
                || ! is_numeric($rule['maximumQuantity'] ?? null)
                || ! is_numeric($rule['bonusQuantity'] ?? null)
                || ! is_int($rule['entryNumber'] ?? null)) {
                throw new BusinessCentralConfigurationException('BC bonus rule is invalid. Synchronize BC prices again.');
            }
            if (mb_strtoupper(trim($rule['itemNumber'])) !== $number) {
                continue;
            }

            $ruleUnit = mb_strtoupper(trim((string) ($rule['unitOfMeasureCode'] ?? '')));
            if ($ruleUnit === '' && $selectedUnit !== 'WHL') {
                continue;
            }
            if ($ruleUnit !== '' && $ruleUnit !== $selectedUnit) {
                continue;
            }

            $startsOn = $this->ruleDate($rule['startingDate'] ?? null);
            $endsOn = $this->ruleDate($rule['endingDate'] ?? null);
            if (($startsOn !== null && $date < $startsOn) || ($endsOn !== null && $date > $endsOn)) {
                continue;
            }
            $maximumQuantity = (float) $rule['maximumQuantity'];
            if ((float) $rule['minimumQuantity'] <= $quantity
                && ($maximumQuantity === 0.0 || $maximumQuantity >= $quantity)) {
                $applicable[] = $rule;
            }
        }
        if (! $applicable) {
            return 0.0;
        }

        foreach ($promotions['items'] as $item) {
            if (mb_strtoupper(trim($item['number'])) === $number) {
                if (! $item['allowBonus']) {
                    return 0.0;
                }
                usort($applicable, fn ($left, $right) => $left['entryNumber'] <=> $right['entryNumber']);

                return (float) $applicable[0]['bonusQuantity'];
            }
        }

        throw new BusinessCentralConfigurationException('BC promotion item '.$itemNumber.' is missing. Synchronize BC prices again.');
    }

    private function ruleDate($date): ?string
    {
        if ($date === null || $date === '' || $date === '0001-01-01') {
            return null;
        }
        if (! is_string($date) || ! $this->isValidDate($date)) {
            throw new BusinessCentralConfigurationException('BC bonus rule contains an invalid date. Synchronize BC prices again.');
        }

        return $date;
    }

    private function isValidDate(string $date): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
            return false;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $date));

        return $year >= 1 && checkdate($month, $day, $year);
    }
}
