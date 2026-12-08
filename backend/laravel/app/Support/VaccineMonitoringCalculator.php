<?php

namespace App\Support;

use DateTimeImmutable;

final class VaccineMonitoringCalculator
{
    public function calculate(
        string $month,
        array $items,
        array $rules,
        array $children,
        array $records,
        array $movements,
        array $lots,
        string $today,
    ): array {
        $periodStart = new DateTimeImmutable($month.'-01');
        $periodEnd = $periodStart->modify('last day of this month')->format('Y-m-d');
        $latestCountedDate = min($periodEnd, $today);
        $recordsByCode = [];
        $movementRecordIds = [];
        foreach ($movements as $movement) {
            if (! empty($movement['immunization_record_id'])) {
                $movementRecordIds[(int) $movement['immunization_record_id']] = true;
            }
        }
        foreach ($records as $record) {
            $recordsByCode[strtoupper((string) $record['vaccine'])][] = $record;
        }

        $itemsByCode = [];
        foreach ($items as $item) {
            $itemsByCode[strtoupper((string) $item['item_code'])] = $item;
        }
        foreach (array_keys($recordsByCode) as $code) {
            if (! isset($itemsByCode[$code])) {
                $itemsByCode[$code] = [
                    'id' => null,
                    'item_code' => $code,
                    'name' => $code,
                    'units_per_package' => 0,
                    'low_stock_threshold_units' => 0,
                    'safety_stock_units' => 0,
                    'wastage_allowance_pct' => 0,
                    'configured' => false,
                ];
            }
        }

        $childrenById = [];
        foreach ($children as $child) {
            $childrenById[(int) $child['id']] = $child;
        }
        $rows = [];
        $alerts = [];
        foreach ($itemsByCode as $code => $item) {
            $itemId = isset($item['id']) ? (int) $item['id'] : null;
            $itemRules = $itemId === null ? [] : ($rules[$itemId] ?? []);
            $itemRecords = $recordsByCode[$code] ?? [];
            $eligibleChildren = [];
            $remainingChildren = [];
            $remainingDoseSlots = 0;
            $scheduleDoseSlots = 0;
            $recordByDose = [];
            foreach ($itemRecords as $record) {
                $recordByDose[(int) $record['child_id'].':'.(int) $record['dose']] = $record;
            }

            foreach ($childrenById as $childId => $child) {
                if (empty($child['birth_date'])) {
                    continue;
                }
                $birthDate = new DateTimeImmutable((string) $child['birth_date']);
                foreach ($itemRules as $rule) {
                    $doseNumber = (int) $rule['dose_number'];
                    $dueDate = $birthDate->modify('+'.(int) $rule['target_age_days'].' days');
                    if ($doseNumber > 1 && (int) ($rule['interval_after_previous_days'] ?? 0) > 0) {
                        $previous = $recordByDose[$childId.':'.($doseNumber - 1)] ?? null;
                        $previousDate = $previous['administered_date'] ?? null;
                        if ($previous === null
                            || $previous['status'] !== 'administered'
                            || $previousDate === null
                            || $previousDate > $today) {
                            continue;
                        }
                        $intervalDueDate = (new DateTimeImmutable($previousDate))
                            ->modify('+'.(int) $rule['interval_after_previous_days'].' days');
                        if ($intervalDueDate > $dueDate) {
                            $dueDate = $intervalDueDate;
                        }
                    }
                    $ageAtDueDate = (int) $birthDate->diff($dueDate)->format('%a');
                    if ($ageAtDueDate < (int) $rule['minimum_age_days']) {
                        continue;
                    }
                    $dueDate = $dueDate->format('Y-m-d');
                    if ($dueDate < $periodStart->format('Y-m-d') || $dueDate > $periodEnd) {
                        continue;
                    }
                    if ($dueDate < $rule['effective_from']
                        || (! empty($rule['effective_to']) && $dueDate > $rule['effective_to'])) {
                        continue;
                    }
                    $eligibleChildren[$childId] = true;
                    $scheduleDoseSlots++;
                    $record = $recordByDose[$childId.':'.(int) $rule['dose_number']] ?? null;
                    $administeredDate = $record['administered_date'] ?? null;
                    $isAdministered = $record !== null
                        && $record['status'] === 'administered'
                        && $administeredDate !== null
                        && $administeredDate <= $latestCountedDate
                        && $administeredDate >= $birthDate->format('Y-m-d');
                    if (! $isAdministered) {
                        $remainingDoseSlots++;
                        $remainingChildren[$childId] = true;
                    }
                }
            }

            $scheduledChildren = [];
            $vaccinatedChildren = [];
            $administeredDoses = 0;
            $untrackedAdministeredDoses = 0;
            foreach ($itemRecords as $record) {
                $scheduledDate = $record['scheduled_date'] ?? null;
                if ($record['status'] === 'scheduled'
                    && $scheduledDate !== null
                    && $scheduledDate >= $periodStart->format('Y-m-d')
                    && $scheduledDate <= $periodEnd) {
                    $scheduledChildren[(int) $record['child_id']] = true;
                }
                $administeredDate = $record['administered_date'] ?? null;
                if ($record['status'] !== 'administered'
                    || $administeredDate === null
                    || $administeredDate < $periodStart->format('Y-m-d')
                    || $administeredDate > $latestCountedDate) {
                    continue;
                }
                $administeredDoses++;
                $vaccinatedChildren[(int) $record['child_id']] = true;
                if (! isset($movementRecordIds[(int) $record['id']])) {
                    $untrackedAdministeredDoses++;
                }
            }

            $receivedDoses = 0.0;
            $receivedPackages = 0.0;
            $wastedDoses = 0.0;
            $expiredDoses = 0.0;
            foreach ($movements as $movement) {
                if ($itemId === null || (int) $movement['item_id'] !== $itemId) {
                    continue;
                }
                $delta = abs((float) $movement['quantity_delta']);
                if ($movement['movement_type'] === 'received') {
                    $receivedDoses += $delta;
                    $receivedPackages += (float) ($movement['package_quantity'] ?? 0);
                } elseif ($movement['movement_type'] === 'wasted') {
                    $wastedDoses += $delta;
                } elseif ($movement['movement_type'] === 'expired') {
                    $expiredDoses += $delta;
                }
            }

            $usableDoses = 0.0;
            foreach ($lots as $lot) {
                if ($itemId === null
                    || (int) $lot['item_id'] !== $itemId
                    || ($item['status'] ?? 'active') !== 'active'
                    || $lot['status'] !== 'active'
                    || (! empty($lot['expiry_date']) && $lot['expiry_date'] < $today)) {
                    continue;
                }
                $usableDoses += (float) $lot['on_hand_units'];
            }

            $wastagePct = (float) ($item['wastage_allowance_pct'] ?? 0);
            $safetyStock = (float) ($item['safety_stock_units'] ?? 0);
            $demandWithWastage = $wastagePct > 0
                ? (int) ceil($remainingDoseSlots / (1 - ($wastagePct / 100)))
                : $remainingDoseSlots;
            $additionalDoses = max(0, (int) ceil($demandWithWastage + $safetyStock - $usableDoses));
            $unitsPerPackage = (float) ($item['units_per_package'] ?? 0);
            $estimatedPackages = $unitsPerPackage > 0
                ? (int) ceil($additionalDoses / $unitsPerPackage)
                : null;
            $threshold = (float) ($item['low_stock_threshold_units'] ?? 0);
            $scheduleConfigured = $itemRules !== [];
            $lowStock = ($scheduleConfigured && $additionalDoses > 0)
                || ($threshold > 0 && $usableDoses <= $threshold);

            $row = [
                'inventory_item_id' => $itemId,
                'vaccine_code' => $code,
                'vaccine_name' => (string) $item['name'],
                'configured' => (bool) ($item['configured'] ?? true),
                'schedule_configured' => $scheduleConfigured,
                'eligible_children' => count($eligibleChildren),
                'scheduled_children' => count($scheduledChildren),
                'vaccinated_children' => count($vaccinatedChildren),
                'remaining_children' => count($remainingChildren),
                'scheduled_dose_slots' => $scheduleDoseSlots,
                'remaining_dose_requirements' => $remainingDoseSlots,
                'doses_received' => $receivedDoses,
                'vials_received' => $receivedPackages,
                'doses_administered' => $administeredDoses,
                'doses_wasted' => $wastedDoses,
                'doses_expired' => $expiredDoses,
                'usable_doses_now' => $usableDoses,
                'projected_doses_including_wastage' => $demandWithWastage,
                'safety_stock_doses' => $safetyStock,
                'projected_additional_doses' => $additionalDoses,
                'estimated_vials_to_order' => $estimatedPackages,
                'standard_doses_per_vial' => $unitsPerPackage,
                'wastage_allowance_pct' => $wastagePct,
                'low_stock' => $lowStock,
                'untracked_administered_doses' => $untrackedAdministeredDoses,
            ];
            $rows[] = $row;
            if ($lowStock) {
                $alerts[] = [
                    'vaccine_code' => $code,
                    'vaccine_name' => $row['vaccine_name'],
                    'usable_doses_now' => $usableDoses,
                    'low_stock_threshold_doses' => $threshold,
                    'projected_additional_doses' => $additionalDoses,
                ];
            }
        }

        usort($rows, static fn (array $left, array $right): int => strcasecmp($left['vaccine_name'], $right['vaccine_name']));
        usort($alerts, static fn (array $left, array $right): int => strcasecmp($left['vaccine_name'], $right['vaccine_name']));

        return [
            'month' => $month,
            'period_start' => $periodStart->format('Y-m-d'),
            'period_end' => $periodEnd,
            'stock_as_of' => $today,
            'unit_notice' => 'Child metrics are distinct children; vaccine quantities are doses unless explicitly labeled vials.',
            'vaccines' => $rows,
            'low_stock_alerts' => $alerts,
        ];
    }
}
