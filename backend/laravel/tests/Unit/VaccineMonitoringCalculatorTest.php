<?php

namespace Tests\Unit;

use App\Support\VaccineMonitoringCalculator;
use PHPUnit\Framework\TestCase;

class VaccineMonitoringCalculatorTest extends TestCase
{
    public function test_monthly_projection_separates_unique_children_from_dose_vial_and_stock_counts(): void
    {
        $calculator = new VaccineMonitoringCalculator;
        $report = $calculator->calculate(
            '2026-01',
            [[
                'id' => 7,
                'item_code' => 'VAX-A',
                'name' => 'Vaccine A',
                'units_per_package' => 10,
                'low_stock_threshold_units' => 5,
                'safety_stock_units' => 2,
                'wastage_allowance_pct' => 20,
                'status' => 'active',
            ]],
            [7 => [[
                'dose_number' => 1,
                'minimum_age_days' => 300,
                'target_age_days' => 365,
                'interval_after_previous_days' => null,
                'effective_from' => '2020-01-01',
                'effective_to' => null,
            ]]],
            [
                ['id' => 1, 'birth_date' => '2025-01-15'],
                ['id' => 2, 'birth_date' => '2025-01-20'],
            ],
            [
                [
                    'id' => 101,
                    'child_id' => 1,
                    'vaccine' => 'VAX-A',
                    'dose' => 1,
                    'scheduled_date' => '2026-01-15',
                    'administered_date' => '2026-01-15',
                    'status' => 'administered',
                ],
                [
                    'id' => 102,
                    'child_id' => 2,
                    'vaccine' => 'VAX-A',
                    'dose' => 1,
                    'scheduled_date' => '2026-01-20',
                    'administered_date' => null,
                    'status' => 'scheduled',
                ],
            ],
            [
                ['item_id' => 7, 'movement_type' => 'received', 'quantity_delta' => 10, 'package_quantity' => 1, 'immunization_record_id' => null],
                ['item_id' => 7, 'movement_type' => 'administered', 'quantity_delta' => -1, 'package_quantity' => null, 'immunization_record_id' => 101],
                ['item_id' => 7, 'movement_type' => 'wasted', 'quantity_delta' => -2, 'package_quantity' => null, 'immunization_record_id' => null],
                ['item_id' => 7, 'movement_type' => 'expired', 'quantity_delta' => -1, 'package_quantity' => null, 'immunization_record_id' => null],
            ],
            [['item_id' => 7, 'status' => 'active', 'expiry_date' => '2026-12-31', 'on_hand_units' => 5]],
            '2026-01-31',
        );

        $row = $report['vaccines'][0];
        self::assertSame(2, $row['eligible_children']);
        self::assertSame(1, $row['scheduled_children']);
        self::assertSame(1, $row['vaccinated_children']);
        self::assertSame(1, $row['remaining_children']);
        self::assertSame(10.0, $row['doses_received']);
        self::assertSame(1.0, $row['vials_received']);
        self::assertSame(1, $row['doses_administered']);
        self::assertSame(2.0, $row['doses_wasted']);
        self::assertSame(1.0, $row['doses_expired']);
        self::assertSame(5.0, $row['usable_doses_now']);
        self::assertSame(2, $row['projected_doses_including_wastage']);
        self::assertSame(0, $row['projected_additional_doses']);
        self::assertTrue($row['low_stock']);
    }

    public function test_later_dose_uses_the_previous_dose_interval_and_unconfigured_records_remain_visible(): void
    {
        $report = (new VaccineMonitoringCalculator)->calculate(
            '2026-03',
            [['id' => 4, 'item_code' => 'VAX-B', 'name' => 'Vaccine B', 'units_per_package' => 5, 'status' => 'active']],
            [4 => [[
                'dose_number' => 2,
                'minimum_age_days' => 60,
                'target_age_days' => 90,
                'interval_after_previous_days' => 30,
                'effective_from' => '2020-01-01',
                'effective_to' => null,
            ]]],
            [['id' => 1, 'birth_date' => '2025-12-01']],
            [
                [
                    'id' => 10,
                    'child_id' => 1,
                    'vaccine' => 'VAX-B',
                    'dose' => 1,
                    'scheduled_date' => null,
                    'administered_date' => '2026-02-01',
                    'status' => 'administered',
                ],
                [
                    'id' => 11,
                    'child_id' => 1,
                    'vaccine' => 'OLD-CODE',
                    'dose' => 1,
                    'scheduled_date' => '2026-03-03',
                    'administered_date' => '2026-03-03',
                    'status' => 'administered',
                ],
            ],
            [],
            [],
            '2026-03-31',
        );
        $rows = array_column($report['vaccines'], null, 'vaccine_code');

        self::assertSame(1, $rows['VAX-B']['eligible_children']);
        self::assertSame(1, $rows['VAX-B']['remaining_dose_requirements']);
        self::assertArrayHasKey('OLD-CODE', $rows);
        self::assertFalse($rows['OLD-CODE']['configured']);
        self::assertSame(1, $rows['OLD-CODE']['doses_administered']);
        self::assertSame(1, $rows['OLD-CODE']['untracked_administered_doses']);
    }
}
