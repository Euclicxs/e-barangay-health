<?php

namespace App\Support;

use DateTimeImmutable;

final class SupplyForecastCalculator
{
    public function calculate(
        string $month,
        array $items,
        array $lots,
        array $movements,
        array $rules,
        array $children,
        array $immunizationRecords,
        string $today,
        int $lookbackDays = 90,
    ): array {
        $lookbackDays = max(1, min(365, $lookbackDays));
        $periodStart = new DateTimeImmutable($month.'-01');
        $periodEndDate = $periodStart->modify('last day of this month');
        $periodStartStr = $periodStart->format('Y-m-d');
        $periodEndStr = $periodEndDate->format('Y-m-d');
        $daysInPeriod = (int) $periodStart->format('t');
        $latestCountedDate = min($periodEndStr, $today);

        $todayDate = new DateTimeImmutable($today);
        $lookbackStartStr = $todayDate->modify('-'.($lookbackDays - 1).' days')->format('Y-m-d');

        $reversedMovementIds = [];
        foreach ($movements as $movement) {
            $ref = (string) ($movement['reference_code'] ?? '');
            if (str_starts_with($ref, 'REV-')) {
                $reversedId = (int) substr($ref, 4);
                if ($reversedId > 0) {
                    $reversedMovementIds[$reversedId] = true;
                }
            }
        }

        $vaccineProjectionByCode = [];
        $vaccineItems = array_values(array_filter(
            $items,
            static fn (array $item): bool => ($item['category'] ?? '') === 'vaccine'
        ));
        if ($vaccineItems !== [] && $rules !== []) {
            $vaccineReport = (new VaccineMonitoringCalculator)->calculate(
                $month,
                $vaccineItems,
                $rules,
                $children,
                $immunizationRecords,
                $movements,
                $lots,
                $today,
            );
            foreach ($vaccineReport['vaccines'] as $vRow) {
                $vaccineProjectionByCode[strtoupper((string) $vRow['vaccine_code'])] = $vRow;
            }
        }

        $movementsByItem = [];
        foreach ($movements as $movement) {
            $itemId = (int) ($movement['item_id'] ?? 0);
            if ($itemId > 0) {
                $movementsByItem[$itemId][] = $movement;
            }
        }

        $lotsByItem = [];
        foreach ($lots as $lot) {
            $itemId = (int) ($lot['item_id'] ?? 0);
            if ($itemId > 0) {
                $lotsByItem[$itemId][] = $lot;
            }
        }

        $rows = [];
        $totalUsableStock = 0.0;
        $totalForecastIntake = 0.0;
        $totalProjectedLeft = 0.0;
        $totalRestockUnits = 0.0;
        $lowStockCount = 0;

        foreach ($items as $item) {
            $itemId = (int) $item['id'];
            $itemCode = strtoupper((string) $item['item_code']);
            $category = (string) $item['category'];
            $itemMovements = $movementsByItem[$itemId] ?? [];
            $itemLots = $lotsByItem[$itemId] ?? [];

            $receivedPeriod = 0.0;
            $actualIntakePeriod = 0.0;
            $lossPeriod = 0.0;
            $lookbackIntake = 0.0;
            $earliestMovementDate = null;

            foreach ($itemMovements as $movement) {
                $movId = (int) ($movement['id'] ?? 0);
                if ($movId > 0 && isset($reversedMovementIds[$movId])) {
                    continue;
                }
                $ref = (string) ($movement['reference_code'] ?? '');
                if (str_starts_with($ref, 'REV-')) {
                    continue;
                }

                $movedDate = substr((string) ($movement['moved_at'] ?? ''), 0, 10);
                if ($movedDate === '') {
                    continue;
                }
                if ($earliestMovementDate === null || $movedDate < $earliestMovementDate) {
                    $earliestMovementDate = $movedDate;
                }

                $type = (string) $movement['movement_type'];
                $qty = abs((float) ($movement['quantity_delta'] ?? 0));

                if ($movedDate >= $periodStartStr && $movedDate <= $latestCountedDate) {
                    if ($type === 'received') {
                        $receivedPeriod += $qty;
                    } elseif ($type === 'distributed' || $type === 'administered') {
                        $actualIntakePeriod += $qty;
                    } elseif ($type === 'wasted' || $type === 'expired') {
                        $lossPeriod += $qty;
                    }
                }

                if ($movedDate >= $lookbackStartStr && $movedDate <= $today
                    && ($type === 'distributed' || $type === 'administered')) {
                    $lookbackIntake += $qty;
                }
            }

            $activeLookbackDays = $lookbackDays;
            if ($earliestMovementDate !== null && $earliestMovementDate <= $today) {
                $effectiveStart = max($lookbackStartStr, $earliestMovementDate);
                $daysSinceStart = (int) (new DateTimeImmutable($effectiveStart))->diff($todayDate)->format('%a') + 1;
                $activeLookbackDays = max(1, min($lookbackDays, $daysSinceStart));
            }

            $avgDailyIntake = round($lookbackIntake / $activeLookbackDays, 4);
            $historicalPeriodForecast = round($avgDailyIntake * $daysInPeriod, 2);

            $vaccineSummary = $vaccineProjectionByCode[$itemCode] ?? null;
            $scheduledRemaining = $vaccineSummary ? (float) ($vaccineSummary['remaining_dose_requirements'] ?? 0) : 0.0;
            $scheduledSlots = $vaccineSummary ? (float) ($vaccineSummary['scheduled_dose_slots'] ?? 0) : 0.0;
            $untrackedAdministered = $vaccineSummary ? (int) ($vaccineSummary['untracked_administered_doses'] ?? 0) : 0;
            if ($category === 'vaccine' && $untrackedAdministered > 0) {
                $actualIntakePeriod += $untrackedAdministered;
            }

            $basePeriodForecast = $category === 'vaccine' && ($vaccineSummary['schedule_configured'] ?? false)
                ? max($scheduledSlots, $historicalPeriodForecast)
                : $historicalPeriodForecast;

            $wastagePct = (float) ($item['wastage_allowance_pct'] ?? 0);
            $forecastWithWastage = $wastagePct > 0 && $wastagePct < 100
                ? (float) ceil($basePeriodForecast / (1 - ($wastagePct / 100)))
                : (float) ceil($basePeriodForecast);

            if ($periodEndStr < $today) {
                $remainingForecastIntake = 0.0;
            } elseif ($periodStartStr <= $today && $today <= $periodEndStr) {
                $remainingByRate = max(0.0, $forecastWithWastage - $actualIntakePeriod);
                if ($category === 'vaccine' && ($vaccineSummary['schedule_configured'] ?? false)) {
                    $schedWithWastage = $wastagePct > 0 && $wastagePct < 100
                        ? (float) ceil($scheduledRemaining / (1 - ($wastagePct / 100)))
                        : $scheduledRemaining;
                    $remainingForecastIntake = max($schedWithWastage, $remainingByRate);
                } else {
                    $remainingForecastIntake = $remainingByRate;
                }
            } else {
                $remainingForecastIntake = $forecastWithWastage;
            }

            $usableStockNow = 0.0;
            $expiredOrQuarantined = 0.0;
            $activeLotCount = 0;
            $earliestExpiry = null;
            foreach ($itemLots as $lot) {
                $onHand = (float) ($lot['on_hand_units'] ?? 0);
                if ($onHand <= 0) {
                    continue;
                }
                $expiry = $lot['expiry_date'] ?? null;
                $isExpired = ! empty($expiry) && $expiry < $today;
                if (($item['status'] ?? 'active') !== 'active' || ($lot['status'] ?? 'active') !== 'active' || $isExpired) {
                    $expiredOrQuarantined += $onHand;

                    continue;
                }
                $usableStockNow += $onHand;
                $activeLotCount++;
                if (! empty($expiry) && ($earliestExpiry === null || $expiry < $earliestExpiry)) {
                    $earliestExpiry = $expiry;
                }
            }

            $usableStockNow = round($usableStockNow, 2);
            $projectedStockLeft = round(max(0.0, $usableStockNow - $remainingForecastIntake), 2);
            $projectedShortfall = round(max(0.0, $remainingForecastIntake - $usableStockNow), 2);

            $safetyStock = (float) ($item['safety_stock_units'] ?? 0);
            $threshold = (float) ($item['low_stock_threshold_units'] ?? 0);

            $restockUnitsNeeded = (int) max(0, ceil($remainingForecastIntake + $safetyStock - $usableStockNow));
            if ($usableStockNow <= $threshold && $threshold > 0 && $restockUnitsNeeded === 0) {
                $restockUnitsNeeded = (int) max(0, ceil($threshold + $safetyStock - $usableStockNow));
            }

            $unitsPerPackage = (float) ($item['units_per_package'] ?? 0);
            $restockPackagesNeeded = $unitsPerPackage > 0
                ? (int) ceil($restockUnitsNeeded / $unitsPerPackage)
                : null;

            $daysOfSupply = $avgDailyIntake > 0
                ? round($usableStockNow / $avgDailyIntake, 1)
                : null;

            $needsRestock = $restockUnitsNeeded > 0 || ($threshold > 0 && $usableStockNow <= $threshold);
            $stockStatus = $usableStockNow <= 0
                ? 'out_of_stock'
                : ($needsRestock ? 'restock_needed' : 'adequate');

            if (($item['status'] ?? 'active') === 'active') {
                $totalUsableStock += $usableStockNow;
                $totalForecastIntake += $forecastWithWastage;
                $totalProjectedLeft += $projectedStockLeft;
                $totalRestockUnits += $restockUnitsNeeded;
                if ($needsRestock || $usableStockNow <= 0) {
                    $lowStockCount++;
                }
            }

            $rows[] = [
                'inventory_item_id' => $itemId,
                'item_code' => (string) $item['item_code'],
                'name' => (string) $item['name'],
                'category' => $category,
                'stock_unit' => (string) $item['stock_unit'],
                'package_unit' => (string) $item['package_unit'],
                'units_per_package' => $unitsPerPackage,
                'low_stock_threshold_units' => $threshold,
                'safety_stock_units' => $safetyStock,
                'wastage_allowance_pct' => $wastagePct,
                'requires_expiry' => (bool) ($item['requires_expiry'] ?? true),
                'status' => (string) ($item['status'] ?? 'active'),
                'active_lots' => $activeLotCount,
                'earliest_expiry' => $earliestExpiry,
                'expired_or_quarantined_units' => round($expiredOrQuarantined, 2),
                'received_period' => round($receivedPeriod, 2),
                'actual_intake_period' => round($actualIntakePeriod, 2),
                'wasted_expired_period' => round($lossPeriod, 2),
                'lookback_intake' => round($lookbackIntake, 2),
                'lookback_days_used' => $activeLookbackDays,
                'avg_daily_intake' => $avgDailyIntake,
                'forecasted_intake' => round($basePeriodForecast, 2),
                'forecasted_intake_with_wastage' => $forecastWithWastage,
                'remaining_forecast_intake' => round($remainingForecastIntake, 2),
                'usable_stock_now' => $usableStockNow,
                'projected_stock_left' => $projectedStockLeft,
                'projected_shortfall' => $projectedShortfall,
                'restock_units_needed' => $restockUnitsNeeded,
                'restock_packages_needed' => $restockPackagesNeeded,
                'days_of_supply' => $daysOfSupply,
                'needs_restock' => $needsRestock,
                'stock_status' => $stockStatus,
                'forecast_method' => ($category === 'vaccine' && ($vaccineSummary['schedule_configured'] ?? false))
                    ? 'schedule_and_intake'
                    : 'historical_intake',
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $order = ['out_of_stock' => 0, 'restock_needed' => 1, 'adequate' => 2];
            $cmp = ($order[$a['stock_status']] ?? 9) <=> ($order[$b['stock_status']] ?? 9);

            return $cmp !== 0 ? $cmp : strcasecmp($a['name'], $b['name']);
        });

        return [
            'month' => $month,
            'period_start' => $periodStartStr,
            'period_end' => $periodEndStr,
            'stock_as_of' => $today,
            'lookback_days' => $lookbackDays,
            'summary' => [
                'total_items' => count($rows),
                'medicine_items' => count(array_filter($rows, static fn (array $r): bool => $r['category'] === 'medicine')),
                'vaccine_items' => count(array_filter($rows, static fn (array $r): bool => $r['category'] === 'vaccine')),
                'low_stock_items' => $lowStockCount,
                'total_usable_stock' => round($totalUsableStock, 2),
                'total_forecasted_intake' => round($totalForecastIntake, 2),
                'total_projected_stock_left' => round($totalProjectedLeft, 2),
                'total_restock_units' => round($totalRestockUnits, 2),
            ],
            'items' => $rows,
        ];
    }
}
