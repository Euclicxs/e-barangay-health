<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only analytics projections used by the Reports module.
 *
 * The legacy PHP API exposed these projections through MySQL-specific SQL.
 * This service keeps the same response shapes while using the Laravel query
 * builder and PHP-side month grouping so the feature suite can run on SQLite.
 */
final class AnalyticsService
{
    /** @var list<string> */
    private const VACCINE_ORDER = ['BCG', 'OPV', 'IPV', 'PENTA', 'PCV', 'MCV1', 'MCV2'];

    public function overview(array $context): array
    {
        $ids = $context['ids'];

        if ($ids === []) {
            return [
                'totals' => [
                    'patients' => 0,
                    'children' => 0,
                    'maternal_records' => 0,
                    'immunization_records' => 0,
                    'bp_records' => 0,
                    'animal_bite_cases' => 0,
                    'referrals' => 0,
                    'overdue_records' => 0,
                ],
                'filters' => $this->filterSummary($context),
            ];
        }

        $patients = $this->applyDateRange(
            DB::table('patients')->whereNull('deleted_at')->whereIn('purok_id', $ids),
            'DATE(created_at)',
            $context,
        )->count();

        $children = $this->applyDateRange(
            DB::table('children')->whereNull('deleted_at')->whereIn('purok_id', $ids),
            'DATE(created_at)',
            $context,
        )->count();

        $mothers = $this->applyDateRange(
            DB::table('maternal_records')->whereNull('deleted_at')->whereIn('purok_id', $ids),
            'DATE(created_at)',
            $context,
        )->count();

        $immunizations = $this->applyDateRange(
            DB::table('immunization_records as i')
                ->join('children as c', 'c.id', '=', 'i.child_id')
                ->whereNull('c.deleted_at')
                ->whereIn('c.purok_id', $ids),
            'COALESCE(i.administered_date, i.scheduled_date, DATE(i.created_at))',
            $context,
        )->count();

        $bpRecords = $this->applyDateRange(
            DB::table('bp_records as b')
                ->join('patients as p', 'p.id', '=', 'b.patient_id')
                ->whereNull('p.deleted_at')
                ->whereIn('p.purok_id', $ids),
            'b.reading_date',
            $context,
        )->count();

        $bites = $this->applyDateRange(
            DB::table('animal_bite_cases')->whereNull('deleted_at')->whereIn('purok_id', $ids),
            'bite_date',
            $context,
        )->count();

        $referrals = $this->applyDateRange(
            DB::table('referrals')->whereNull('deleted_at')->whereIn('purok_id', $ids),
            'refer_date',
            $context,
        )->count();

        return [
            'totals' => [
                'patients' => $patients,
                'children' => $children,
                'maternal_records' => $mothers,
                'immunization_records' => $immunizations,
                'bp_records' => $bpRecords,
                'animal_bite_cases' => $bites,
                'referrals' => $referrals,
                'overdue_records' => $this->overdueCount($ids),
            ],
            'filters' => $this->filterSummary($context),
        ];
    }

    public function puroks(array $context): array
    {
        $ids = $context['ids'];

        if ($ids === []) {
            return ['puroks' => []];
        }

        $rows = [];

        foreach ($this->purokRows($ids) as $purok) {
            $purokId = (int) $purok->id;
            $rows[] = [
                'id' => $purokId,
                'purok_key' => $purok->purok_key,
                'name' => $purok->name,
                'households' => (int) $purok->households,
                'patients' => $this->applyDateRange(
                    DB::table('patients')->whereNull('deleted_at')->where('purok_id', $purokId),
                    'DATE(created_at)',
                    $context,
                )->count(),
                'children' => $this->applyDateRange(
                    DB::table('children')->whereNull('deleted_at')->where('purok_id', $purokId),
                    'DATE(created_at)',
                    $context,
                )->count(),
                'maternal' => $this->applyDateRange(
                    DB::table('maternal_records')->whereNull('deleted_at')->where('purok_id', $purokId),
                    'DATE(created_at)',
                    $context,
                )->count(),
                'bp' => $this->applyDateRange(
                    DB::table('bp_records as b')
                        ->join('patients as p', 'p.id', '=', 'b.patient_id')
                        ->whereNull('p.deleted_at')
                        ->where('p.purok_id', $purokId),
                    'b.reading_date',
                    $context,
                )->count(),
                'bites' => $this->applyDateRange(
                    DB::table('animal_bite_cases')->whereNull('deleted_at')->where('purok_id', $purokId),
                    'bite_date',
                    $context,
                )->count(),
                'referrals' => $this->applyDateRange(
                    DB::table('referrals')->whereNull('deleted_at')->where('purok_id', $purokId),
                    'refer_date',
                    $context,
                )->count(),
                'overdue' => $this->overdueCount([$purokId]),
            ];
        }

        return ['puroks' => $rows];
    }

    public function immunization(array $context): array
    {
        $ids = $context['ids'];

        if ($ids === []) {
            return $this->emptyImmunization();
        }

        $today = Carbon::today()->toDateString();

        $statusRow = $this->applyDateRange(
            DB::table('immunization_records as i')
                ->join('children as c', 'c.id', '=', 'i.child_id')
                ->whereNull('c.deleted_at')
                ->whereIn('c.purok_id', $ids),
            'COALESCE(i.administered_date, i.scheduled_date, DATE(i.created_at))',
            $context,
        )->selectRaw(
            'SUM(CASE WHEN i.status = ? OR i.administered_date IS NOT NULL THEN 1 ELSE 0 END) as completed, '
            .'SUM(CASE WHEN i.status = ? AND i.scheduled_date IS NOT NULL AND i.scheduled_date = ? THEN 1 ELSE 0 END) as due, '
            .'SUM(CASE WHEN i.status = ? AND i.scheduled_date IS NOT NULL AND i.scheduled_date < ? THEN 1 ELSE 0 END) as overdue, '
            .'SUM(CASE WHEN i.status = ? AND i.scheduled_date IS NOT NULL AND i.scheduled_date > ? THEN 1 ELSE 0 END) as scheduled',
            ['administered', 'scheduled', $today, 'scheduled', $today, 'scheduled', $today],
        )->first();

        $administeredDates = $this->applyDateRange(
            DB::table('immunization_records as i')
                ->join('children as c', 'c.id', '=', 'i.child_id')
                ->whereNull('c.deleted_at')
                ->whereIn('c.purok_id', $ids)
                ->whereNotNull('i.administered_date'),
            'i.administered_date',
            $context,
        )->pluck('i.administered_date')->all();

        return [
            'status' => [
                'completed' => (int) ($statusRow->completed ?? 0),
                'due' => (int) ($statusRow->due ?? 0),
                'overdue' => (int) ($statusRow->overdue ?? 0),
                'scheduled' => (int) ($statusRow->scheduled ?? 0),
            ],
            'activity' => $this->monthBuckets($administeredDates),
            'coverage' => $this->immunizationCoverage($ids, $context),
            'definition' => [
                'metric' => 'Share of children registered in the selected scope with at least one administered immunization record',
                'numerator' => 'Distinct registered children with one or more administered immunization records',
                'denominator' => 'Distinct child records in the selected Purok and date scope',
                'formula' => 'children with at least one administered record / registered children * 100',
                'limitation' => 'The coverage percentage is not completion of the age-appropriate vaccine schedule. The full-coverage column requires all seven routine vaccine types.',
            ],
        ];
    }

    public function maternal(array $context): array
    {
        $ids = $context['ids'];

        if ($ids === []) {
            return ['status' => $this->emptyStatus(), 'activity' => [], 'coverage' => []];
        }

        $today = Carbon::today()->toDateString();

        $statusRow = $this->applyDateRange(
            DB::table('maternal_records as m')
                ->whereNull('m.deleted_at')
                ->whereIn('m.purok_id', $ids),
            'DATE(m.created_at)',
            $context,
        )->selectRaw(
            "SUM(CASE WHEN m.status IN ('completed','Completed','Complete') THEN 1 ELSE 0 END) as completed, "
            ."SUM(CASE WHEN m.status NOT IN ('completed','Completed','Complete') AND m.next_visit_date = ? THEN 1 ELSE 0 END) as due, "
            ."SUM(CASE WHEN m.status NOT IN ('completed','Completed','Complete') AND m.next_visit_date < ? THEN 1 ELSE 0 END) as overdue, "
            ."SUM(CASE WHEN m.status NOT IN ('completed','Completed','Complete') AND (m.next_visit_date IS NULL OR m.next_visit_date > ?) THEN 1 ELSE 0 END) as scheduled",
            [$today, $today, $today],
        )->first();

        $visitDates = $this->applyDateRange(
            DB::table('prenatal_visits as pv')
                ->join('maternal_records as m', 'm.id', '=', 'pv.maternal_record_id')
                ->whereNull('m.deleted_at')
                ->whereIn('m.purok_id', $ids),
            'pv.visit_date',
            $context,
        )->pluck('pv.visit_date')->all();

        return [
            'status' => [
                'completed' => (int) ($statusRow->completed ?? 0),
                'due' => (int) ($statusRow->due ?? 0),
                'overdue' => (int) ($statusRow->overdue ?? 0),
                'scheduled' => (int) ($statusRow->scheduled ?? 0),
            ],
            'activity' => $this->monthBuckets($visitDates),
            'coverage' => $this->maternalCoverage($ids, $context),
        ];
    }

    public function bloodPressure(array $context): array
    {
        $ids = $context['ids'];

        if ($ids === []) {
            return ['monthly' => [], 'by_purok' => [], 'attention' => ['attention' => 0, 'total' => 0]];
        }

        $readingDates = $this->applyDateRange(
            DB::table('bp_records as b')
                ->join('patients as p', 'p.id', '=', 'b.patient_id')
                ->whereNull('p.deleted_at')
                ->whereIn('p.purok_id', $ids),
            'b.reading_date',
            $context,
        )->pluck('b.reading_date')->all();

        $byPurok = [];

        foreach ($this->purokRows($ids) as $purok) {
            $byPurok[] = [
                'purok_id' => (int) $purok->id,
                'name' => $purok->name,
                'count' => $this->applyDateRange(
                    DB::table('bp_records as b')
                        ->join('patients as p', 'p.id', '=', 'b.patient_id')
                        ->whereNull('p.deleted_at')
                        ->where('p.purok_id', (int) $purok->id),
                    'b.reading_date',
                    $context,
                )->count(),
            ];
        }

        $attentionRow = $this->applyDateRange(
            DB::table('bp_records as b')
                ->join('patients as p', 'p.id', '=', 'b.patient_id')
                ->whereNull('p.deleted_at')
                ->whereIn('p.purok_id', $ids),
            'b.reading_date',
            $context,
        )->selectRaw(
            'SUM(CASE WHEN b.systolic >= 140 OR b.diastolic >= 90 THEN 1 ELSE 0 END) as attention, COUNT(*) as total',
        )->first();

        return [
            'monthly' => $this->monthBuckets($readingDates),
            'by_purok' => $byPurok,
            'attention' => [
                'attention' => (int) ($attentionRow->attention ?? 0),
                'total' => (int) ($attentionRow->total ?? 0),
            ],
        ];
    }

    public function animalBite(array $context): array
    {
        $ids = $context['ids'];

        if ($ids === []) {
            return [
                'monthly' => [],
                'by_purok' => [],
                'referral_status' => [],
                'pep_status' => ['completed' => 0, 'due' => 0, 'overdue' => 0, 'pending' => 0],
            ];
        }

        $biteDates = $this->applyDateRange(
            DB::table('animal_bite_cases')->whereNull('deleted_at')->whereIn('purok_id', $ids),
            'bite_date',
            $context,
        )->pluck('bite_date')->all();

        $byPurok = [];

        foreach ($this->purokRows($ids) as $purok) {
            $byPurok[] = [
                'purok_id' => (int) $purok->id,
                'name' => $purok->name,
                'count' => $this->applyDateRange(
                    DB::table('animal_bite_cases')->whereNull('deleted_at')->where('purok_id', (int) $purok->id),
                    'bite_date',
                    $context,
                )->count(),
            ];
        }

        $referralStatuses = $this->applyDateRange(
            DB::table('referrals')->whereNull('deleted_at')->whereIn('purok_id', $ids),
            'refer_date',
            $context,
        )->pluck('referral_status')->all();

        $statusCounts = [];

        foreach ($referralStatuses as $status) {
            $label = trim((string) $status);
            $label = $label === '' ? 'Unspecified' : $label;
            $statusCounts[$label] = ($statusCounts[$label] ?? 0) + 1;
        }

        ksort($statusCounts);

        $today = Carbon::today()->toDateString();

        $pepRow = $this->applyDateRange(
            DB::table('animal_bite_cases')->whereNull('deleted_at')->whereIn('purok_id', $ids),
            'bite_date',
            $context,
        )->selectRaw(
            "SUM(CASE WHEN case_status = 'Complete' THEN 1 ELSE 0 END) as completed, "
            ."SUM(CASE WHEN case_status <> 'Complete' AND next_pep_date = ? THEN 1 ELSE 0 END) as due, "
            ."SUM(CASE WHEN case_status <> 'Complete' AND next_pep_date < ? THEN 1 ELSE 0 END) as overdue, "
            ."SUM(CASE WHEN case_status <> 'Complete' AND (next_pep_date IS NULL OR next_pep_date > ?) THEN 1 ELSE 0 END) as pending",
            [$today, $today, $today],
        )->first();

        return [
            'monthly' => $this->monthBuckets($biteDates),
            'by_purok' => $byPurok,
            'referral_status' => collect($statusCounts)
                ->map(static fn (int $count, string $status): array => ['status' => $status, 'count' => $count])
                ->values()
                ->all(),
            'pep_status' => [
                'completed' => (int) ($pepRow->completed ?? 0),
                'due' => (int) ($pepRow->due ?? 0),
                'overdue' => (int) ($pepRow->overdue ?? 0),
                'pending' => (int) ($pepRow->pending ?? 0),
            ],
        ];
    }

    public function bhwWorkload(array $context): array
    {
        $ids = $context['ids'];

        if ($ids === []) {
            return ['workload' => [], 'definition' => $this->workloadDefinition()];
        }

        $users = DB::table('users as u')
            ->join('bhw_puroks as bp', 'bp.bhw_id', '=', 'u.id')
            ->whereIn('bp.purok_id', $ids)
            ->whereNull('u.deleted_at')
            ->where('u.status', 'active')
            ->where('u.role', 'bhw')
            ->groupBy('u.id', 'u.username', 'u.first_name', 'u.middle_initial', 'u.last_name')
            ->orderBy('u.last_name')
            ->orderBy('u.first_name')
            ->get(['u.id', 'u.username', 'u.first_name', 'u.middle_initial', 'u.last_name']);

        $workload = [];

        foreach ($users as $user) {
            $assignedPuroks = DB::table('bhw_puroks')
                ->where('bhw_id', (int) $user->id)
                ->whereIn('purok_id', $ids)
                ->pluck('purok_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            if ($assignedPuroks === []) {
                continue;
            }

            $today = Carbon::today()->toDateString();
            $overdueChildren = DB::table('children')
                ->whereNull('deleted_at')
                ->whereIn('purok_id', $assignedPuroks)
                ->whereNotNull('next_visit_date')
                ->where('next_visit_date', '<', $today)
                ->count();

            $overdueMaternal = DB::table('maternal_records')
                ->whereNull('deleted_at')
                ->whereIn('purok_id', $assignedPuroks)
                ->whereNotNull('next_visit_date')
                ->where('next_visit_date', '<', $today)
                ->count();

            $pendingReferrals = DB::table('referrals')
                ->whereNull('deleted_at')
                ->whereIn('purok_id', $assignedPuroks)
                ->whereIn('referral_status', ['Created', 'Pending'])
                ->count();

            $workload[] = [
                'id' => (int) $user->id,
                'username' => $user->username,
                'name' => $this->fullName($user->first_name, $user->middle_initial, $user->last_name),
                'assigned_puroks' => count($assignedPuroks),
                'overdue_children' => $overdueChildren,
                'overdue_maternal' => $overdueMaternal,
                'pending_referrals' => $pendingReferrals,
                'workload_score' => $overdueChildren + $overdueMaternal + $pendingReferrals,
            ];
        }

        return ['workload' => $workload, 'definition' => $this->workloadDefinition()];
    }

    public function prescriptive(array $context): array
    {
        $immunization = $this->immunization($context);
        $maternal = $this->maternal($context);
        $bites = $this->animalBite($context);
        $workload = $this->bhwWorkload($context);

        $recommendations = [];

        $overdueImmunizations = (int) ($immunization['status']['overdue'] ?? 0);

        if ($overdueImmunizations >= 5) {
            $recommendations[] = [
                'condition' => 'Overdue immunization count reached 5 or more',
                'metric' => $overdueImmunizations,
                'action' => 'Prioritize immunization follow-up in the selected Purok scope.',
            ];
        }

        $overdueMaternal = (int) ($maternal['status']['overdue'] ?? 0);

        if ($overdueMaternal >= 3) {
            $recommendations[] = [
                'condition' => 'Overdue maternal follow-ups reached 3 or more',
                'metric' => $overdueMaternal,
                'action' => 'Schedule maternal monitoring follow-up visits.',
            ];
        }

        $pendingReferrals = 0;

        foreach ($bites['referral_status'] as $row) {
            if (in_array(strtolower((string) $row['status']), ['created', 'pending'], true)) {
                $pendingReferrals += (int) $row['count'];
            }
        }

        if ($pendingReferrals >= 1) {
            $recommendations[] = [
                'condition' => 'One or more referrals remain pending',
                'metric' => $pendingReferrals,
                'action' => 'Review and follow up on pending referrals.',
            ];
        }

        $scores = array_column($workload['workload'], 'workload_score');

        if ($scores !== []) {
            $highest = max($scores);
            $average = array_sum($scores) / count($scores);

            if ($highest >= 10 && $highest > $average * 1.5) {
                $recommendations[] = [
                    'condition' => 'A BHW workload score is at least 10 and over 1.5 times the BHW average',
                    'metric' => ['highest' => $highest, 'average' => round($average, 1)],
                    'action' => 'Review workload distribution and assign operational support.',
                ];
            }
        }

        return ['recommendations' => $recommendations];
    }

    public function drilldown(array $context, string $dimension, ?string $key, ?string $month): ?array
    {
        $ids = $context['ids'];

        if ($ids === []) {
            return $this->emptyDrilldown($dimension);
        }

        $today = Carbon::today()->toDateString();

        return match ($dimension) {
            'purok_patients' => $this->drilldownPurokPatients($context, $key),
            'immunization_coverage' => $this->drilldownImmunizationCoverage($context, $key),
            'immunization_status' => $this->drilldownImmunizationStatus($context, $key, $today),
            'maternal_status' => $this->drilldownMaternalStatus($context, $key, $today),
            'maternal_activity' => $this->drilldownMaternalActivity($context, $month),
            'bp_monthly' => $this->drilldownBpMonthly($context, $month),
            'bp_purok' => $this->drilldownBpPurok($context, $key),
            'bite_monthly' => $this->drilldownBiteMonthly($context, $month),
            'referral_status' => $this->drilldownReferralStatus($context, $key),
            'bhw_workload' => $this->drilldownBhwWorkload($context, $key, $today),
            default => null,
        };
    }

    /**
     * @return array{title: string, columns: list<string>, rows: list<array<string, mixed>>, summary: list<array{label: string, value: mixed}>}
     */
    private function drilldownPurokPatients(array $context, ?string $key): array
    {
        $purokId = $this->requirePurokKey($context, $key);
        $purok = $this->purokRows([$purokId])->first();

        $rows = $this->applyDateRange(
            DB::table('patients as p')
                ->leftJoin('puroks as pk', 'pk.id', '=', 'p.purok_id')
                ->whereNull('p.deleted_at')
                ->where('p.purok_id', $purokId),
            'DATE(p.created_at)',
            $context,
        )->orderBy('p.full_name')
            ->get(['p.patient_code', 'p.full_name', 'p.patient_type', 'p.sex', 'p.birth_date', 'p.contact', 'p.address', 'p.created_at'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        return [
            'title' => 'Patients in '.($purok->name ?? 'Purok'),
            'columns' => ['patient_code', 'full_name', 'patient_type', 'sex', 'birth_date', 'contact', 'address', 'created_at'],
            'rows' => $rows,
            'summary' => [
                ['label' => 'Registered patients', 'value' => count($rows)],
            ],
        ];
    }

    private function drilldownImmunizationCoverage(array $context, ?string $key): array
    {
        $purokId = $this->requirePurokKey($context, $key);
        $purok = $this->purokRows([$purokId])->first();

        $children = $this->applyDateRange(
            DB::table('children as c')
                ->join('patients as p', 'p.id', '=', 'c.patient_id')
                ->whereNull('c.deleted_at')
                ->where('c.purok_id', $purokId),
            'DATE(c.created_at)',
            $context,
        )->orderBy('p.full_name')
            ->get(['c.id', 'p.patient_code', 'p.full_name', 'c.sex', 'c.birth_date'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        $vaccinesByChild = $this->administeredVaccinesByChild(array_map(static fn (array $row): int => (int) $row['id'], $children));

        $rows = [];
        $fullyCovered = 0;
        $partiallyCovered = 0;
        $notStarted = 0;

        foreach ($children as $child) {
            $received = $vaccinesByChild[(int) $child['id']] ?? [];
            $missing = array_values(array_diff(self::VACCINE_ORDER, $received));
            $status = $received === [] ? 'No vaccines' : ($missing === [] ? 'Fully covered' : 'Partially covered');

            if ($status === 'Fully covered') {
                $fullyCovered++;
            } elseif ($status === 'Partially covered') {
                $partiallyCovered++;
            } else {
                $notStarted++;
            }

            $rows[] = [
                'patient_code' => $child['patient_code'],
                'full_name' => $child['full_name'],
                'sex' => $child['sex'],
                'birth_date' => $child['birth_date'],
                'vaccines_received' => $received === [] ? 'None' : implode(', ', $received),
                'missing_vaccines' => $missing === [] ? 'None' : implode(', ', $missing),
                'coverage_status' => $status,
            ];
        }

        return [
            'title' => 'Vaccination coverage in '.($purok->name ?? 'Purok'),
            'columns' => ['patient_code', 'full_name', 'sex', 'birth_date', 'vaccines_received', 'missing_vaccines', 'coverage_status'],
            'rows' => $rows,
            'summary' => [
                ['label' => 'Registered children', 'value' => count($rows)],
                ['label' => 'Fully covered', 'value' => $fullyCovered],
                ['label' => 'Partially covered', 'value' => $partiallyCovered],
                ['label' => 'No vaccines', 'value' => $notStarted],
            ],
        ];
    }

    private function drilldownImmunizationStatus(array $context, ?string $key, string $today): array
    {
        $status = strtolower((string) $key);
        $query = $this->applyDateRange(
            DB::table('immunization_records as i')
                ->join('children as c', 'c.id', '=', 'i.child_id')
                ->join('patients as p', 'p.id', '=', 'c.patient_id')
                ->join('puroks as pk', 'pk.id', '=', 'c.purok_id')
                ->whereNull('c.deleted_at')
                ->whereIn('c.purok_id', $context['ids']),
            'COALESCE(i.administered_date, i.scheduled_date, DATE(i.created_at))',
            $context,
        );

        match ($status) {
            'completed' => $query->where(function (Builder $builder): void {
                $builder->where('i.status', 'administered')->orWhereNotNull('i.administered_date');
            }),
            'due' => $query->where('i.status', 'scheduled')->where('i.scheduled_date', $today),
            'overdue' => $query->where('i.status', 'scheduled')->whereNotNull('i.scheduled_date')->where('i.scheduled_date', '<', $today),
            'scheduled' => $query->where('i.status', 'scheduled')->whereNotNull('i.scheduled_date')->where('i.scheduled_date', '>', $today),
            default => null,
        };

        $rows = $query->orderByDesc('i.scheduled_date')
            ->orderBy('p.full_name')
            ->get([
                'p.patient_code',
                'p.full_name',
                'pk.name as purok_name',
                'i.vaccine',
                'i.dose',
                'i.scheduled_date',
                'i.administered_date',
                'i.status',
                'i.notes',
            ])->map(static fn (object $row): array => (array) $row)->all();

        return [
            'title' => 'Immunization records — '.$this->label($key),
            'columns' => ['patient_code', 'full_name', 'purok_name', 'vaccine', 'dose', 'scheduled_date', 'administered_date', 'status', 'notes'],
            'rows' => $rows,
            'summary' => [['label' => 'Matching records', 'value' => count($rows)]],
        ];
    }

    private function drilldownMaternalStatus(array $context, ?string $key, string $today): array
    {
        $status = strtolower((string) $key);
        $query = $this->applyDateRange(
            DB::table('maternal_records as m')
                ->join('patients as p', 'p.id', '=', 'm.patient_id')
                ->join('puroks as pk', 'pk.id', '=', 'm.purok_id')
                ->whereNull('m.deleted_at')
                ->whereIn('m.purok_id', $context['ids']),
            'DATE(m.created_at)',
            $context,
        );

        match ($status) {
            'completed' => $query->whereIn('m.status', ['completed', 'Completed', 'Complete']),
            'due' => $query->whereNotIn('m.status', ['completed', 'Completed', 'Complete'])->where('m.next_visit_date', $today),
            'overdue' => $query->whereNotIn('m.status', ['completed', 'Completed', 'Complete'])->whereNotNull('m.next_visit_date')->where('m.next_visit_date', '<', $today),
            'scheduled' => $query->whereNotIn('m.status', ['completed', 'Completed', 'Complete'])
                ->where(function (Builder $builder): void {
                    $builder->whereNull('m.next_visit_date')->orWhere('m.next_visit_date', '>', Carbon::today()->toDateString());
                }),
            default => null,
        };

        $rows = $query->orderBy('m.next_visit_date')
            ->orderBy('p.full_name')
            ->get(['m.maternal_code', 'p.full_name', 'pk.name as purok_name', 'm.status', 'm.last_visit_date', 'm.next_visit_date'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        return [
            'title' => 'Maternal records — '.$this->label($key),
            'columns' => ['maternal_code', 'full_name', 'purok_name', 'status', 'last_visit_date', 'next_visit_date'],
            'rows' => $rows,
            'summary' => [['label' => 'Matching records', 'value' => count($rows)]],
        ];
    }

    private function drilldownMaternalActivity(array $context, ?string $month): array
    {
        $bounds = $this->monthBounds($month);
        $query = DB::table('prenatal_visits as pv')
            ->join('maternal_records as m', 'm.id', '=', 'pv.maternal_record_id')
            ->join('patients as p', 'p.id', '=', 'm.patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'm.purok_id')
            ->whereNull('m.deleted_at')
            ->whereIn('m.purok_id', $context['ids']);

        if ($bounds !== null) {
            $query->whereBetween('pv.visit_date', $bounds);
        }

        $rows = $query->orderBy('pv.visit_date')
            ->get(['pv.visit_date', 'm.maternal_code', 'p.full_name', 'pk.name as purok_name', 'pv.tt_dose', 'pv.iron', 'pv.bp_systolic', 'pv.bp_diastolic'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        return [
            'title' => 'Prenatal visits'.($month ? ' — '.$month : ''),
            'columns' => ['visit_date', 'maternal_code', 'full_name', 'purok_name', 'tt_dose', 'iron', 'bp_systolic', 'bp_diastolic'],
            'rows' => $rows,
            'summary' => [['label' => 'Visits', 'value' => count($rows)]],
        ];
    }

    private function drilldownBpMonthly(array $context, ?string $month): array
    {
        $bounds = $this->monthBounds($month);

        return $this->bpRows($context, $bounds);
    }

    private function drilldownBpPurok(array $context, ?string $key): array
    {
        $purokId = $this->requirePurokKey($context, $key);
        $purok = $this->purokRows([$purokId])->first();

        return $this->bpRows($context, null, $purokId, 'BP readings in '.($purok->name ?? 'Purok'));
    }

    private function bpRows(array $context, ?array $bounds, ?int $purokId = null, ?string $title = null): array
    {
        $query = $this->applyDateRange(
            DB::table('bp_records as b')
                ->join('patients as p', 'p.id', '=', 'b.patient_id')
                ->join('puroks as pk', 'pk.id', '=', 'p.purok_id')
                ->whereNull('p.deleted_at')
                ->whereIn('p.purok_id', $context['ids']),
            'b.reading_date',
            $context,
        );

        if ($purokId !== null) {
            $query->where('p.purok_id', $purokId);
        }

        if ($bounds !== null) {
            $query->whereBetween('b.reading_date', $bounds);
        }

        $rows = $query->orderByDesc('b.reading_date')
            ->get(['b.reading_date', 'p.patient_code', 'p.full_name', 'pk.name as purok_name', 'b.systolic', 'b.diastolic', 'b.pulse', 'b.notes'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        return [
            'title' => $title ?? 'BP readings',
            'columns' => ['reading_date', 'patient_code', 'full_name', 'purok_name', 'systolic', 'diastolic', 'pulse', 'notes'],
            'rows' => $rows,
            'summary' => [['label' => 'Readings', 'value' => count($rows)]],
        ];
    }

    private function drilldownBiteMonthly(array $context, ?string $month): array
    {
        $bounds = $this->monthBounds($month);
        $query = $this->applyDateRange(
            DB::table('animal_bite_cases as b')
                ->join('patients as p', 'p.id', '=', 'b.patient_id')
                ->join('puroks as pk', 'pk.id', '=', 'b.purok_id')
                ->whereNull('b.deleted_at')
                ->whereIn('b.purok_id', $context['ids']),
            'b.bite_date',
            $context,
        );

        if ($bounds !== null) {
            $query->whereBetween('b.bite_date', $bounds);
        }

        $rows = $query->orderByDesc('b.bite_date')
            ->get(['b.bite_date', 'p.patient_code', 'p.full_name', 'pk.name as purok_name', 'b.animal_type', 'b.exposure_category', 'b.case_status', 'b.next_pep_date'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        return [
            'title' => 'Animal bite cases'.($month ? ' — '.$month : ''),
            'columns' => ['bite_date', 'patient_code', 'full_name', 'purok_name', 'animal_type', 'exposure_category', 'case_status', 'next_pep_date'],
            'rows' => $rows,
            'summary' => [['label' => 'Cases', 'value' => count($rows)]],
        ];
    }

    private function drilldownReferralStatus(array $context, ?string $key): array
    {
        $query = $this->applyDateRange(
            DB::table('referrals as r')
                ->join('patients as p', 'p.id', '=', 'r.patient_id')
                ->join('puroks as pk', 'pk.id', '=', 'r.purok_id')
                ->whereNull('r.deleted_at')
                ->whereIn('r.purok_id', $context['ids']),
            'r.refer_date',
            $context,
        );

        $status = trim((string) $key);

        if ($status === '' || strcasecmp($status, 'Unspecified') === 0) {
            $query->where(function (Builder $builder): void {
                $builder->whereNull('r.referral_status')->orWhereRaw("TRIM(r.referral_status) = ''");
            });
        } else {
            $query->where('r.referral_status', $status);
        }

        $rows = $query->orderByDesc('r.refer_date')
            ->get(['r.refer_date', 'r.referral_code', 'p.full_name', 'r.patient_type', 'r.facility', 'r.reason', 'r.referral_status', 'r.received_date', 'r.completed_date', 'pk.name as purok_name'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        return [
            'title' => 'Referrals — '.$this->label($key),
            'columns' => ['refer_date', 'referral_code', 'full_name', 'patient_type', 'facility', 'reason', 'referral_status', 'received_date', 'completed_date', 'purok_name'],
            'rows' => $rows,
            'summary' => [['label' => 'Matching referrals', 'value' => count($rows)]],
        ];
    }

    private function drilldownBhwWorkload(array $context, ?string $key, string $today): array
    {
        $userId = (int) $key;
        $user = DB::table('users')
            ->where('id', $userId)
            ->whereNull('deleted_at')
            ->where('role', 'bhw')
            ->first(['id', 'first_name', 'middle_initial', 'last_name']);

        if ($user === null) {
            return $this->emptyDrilldown('bhw_workload');
        }

        $assignedPuroks = DB::table('bhw_puroks')
            ->where('bhw_id', $userId)
            ->whereIn('purok_id', $context['ids'])
            ->pluck('purok_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($assignedPuroks === []) {
            return $this->emptyDrilldown('bhw_workload');
        }

        $rows = [];

        $children = DB::table('children as c')
            ->join('patients as p', 'p.id', '=', 'c.patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'c.purok_id')
            ->whereNull('c.deleted_at')
            ->whereIn('c.purok_id', $assignedPuroks)
            ->whereNotNull('c.next_visit_date')
            ->where('c.next_visit_date', '<', $today)
            ->orderBy('c.next_visit_date')
            ->get(['p.patient_code', 'p.full_name', 'pk.name as purok_name', 'c.next_visit_date'])
            ->map(static fn (object $row): array => [
                'category' => 'Overdue child follow-up',
                'patient_code' => $row->patient_code,
                'full_name' => $row->full_name,
                'purok_name' => $row->purok_name,
                'detail' => $row->next_visit_date,
            ])->all();

        $mothers = DB::table('maternal_records as m')
            ->join('patients as p', 'p.id', '=', 'm.patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'm.purok_id')
            ->whereNull('m.deleted_at')
            ->whereIn('m.purok_id', $assignedPuroks)
            ->whereNotNull('m.next_visit_date')
            ->where('m.next_visit_date', '<', $today)
            ->orderBy('m.next_visit_date')
            ->get(['m.maternal_code', 'p.full_name', 'pk.name as purok_name', 'm.next_visit_date'])
            ->map(static fn (object $row): array => [
                'category' => 'Overdue maternal follow-up',
                'patient_code' => $row->maternal_code,
                'full_name' => $row->full_name,
                'purok_name' => $row->purok_name,
                'detail' => $row->next_visit_date,
            ])->all();

        $referrals = DB::table('referrals as r')
            ->join('patients as p', 'p.id', '=', 'r.patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'r.purok_id')
            ->whereNull('r.deleted_at')
            ->whereIn('r.purok_id', $assignedPuroks)
            ->whereIn('r.referral_status', ['Created', 'Pending'])
            ->orderBy('r.refer_date')
            ->get(['r.referral_code', 'p.full_name', 'pk.name as purok_name', 'r.refer_date', 'r.referral_status'])
            ->map(static fn (object $row): array => [
                'category' => 'Pending referral',
                'patient_code' => $row->referral_code,
                'full_name' => $row->full_name,
                'purok_name' => $row->purok_name,
                'detail' => $row->refer_date.' ('.$row->referral_status.')',
            ])->all();

        $rows = array_merge($children, $mothers, $referrals);

        return [
            'title' => 'Workload detail — '.$this->fullName($user->first_name, $user->middle_initial, $user->last_name),
            'columns' => ['category', 'patient_code', 'full_name', 'purok_name', 'detail'],
            'rows' => $rows,
            'summary' => [
                ['label' => 'Overdue children', 'value' => count($children)],
                ['label' => 'Overdue maternal', 'value' => count($mothers)],
                ['label' => 'Pending referrals', 'value' => count($referrals)],
            ],
        ];
    }

    private function emptyDrilldown(string $dimension): array
    {
        return [
            'title' => 'No matching records',
            'columns' => [],
            'rows' => [],
            'summary' => [['label' => 'Dimension', 'value' => $dimension]],
        ];
    }

    private function emptyImmunization(): array
    {
        return [
            'status' => $this->emptyStatus(),
            'activity' => [],
            'coverage' => [],
            'definition' => [],
        ];
    }

    /**
     * @return array{completed: int, due: int, overdue: int, scheduled: int}
     */
    private function emptyStatus(): array
    {
        return ['completed' => 0, 'due' => 0, 'overdue' => 0, 'scheduled' => 0];
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function immunizationCoverage(array $ids, array $context): array
    {
        $children = $this->applyDateRange(
            DB::table('children as c')
                ->whereNull('c.deleted_at')
                ->whereIn('c.purok_id', $ids),
            'DATE(c.created_at)',
            $context,
        )->get(['c.id', 'c.purok_id']);

        $vaccinesByChild = $this->administeredVaccinesByChild(
            $children->map(static fn (object $row): int => (int) $row->id)->all(),
        );

        $byPurok = [];

        foreach ($children as $child) {
            $purokId = (int) $child->purok_id;
            $received = $vaccinesByChild[(int) $child->id] ?? [];
            $byPurok[$purokId]['eligible'] = ($byPurok[$purokId]['eligible'] ?? 0) + 1;

            if ($received !== []) {
                $byPurok[$purokId]['completed'] = ($byPurok[$purokId]['completed'] ?? 0) + 1;
            }

            if (array_diff(self::VACCINE_ORDER, $received) === []) {
                $byPurok[$purokId]['fully'] = ($byPurok[$purokId]['fully'] ?? 0) + 1;
            }
        }

        $coverage = [];

        foreach ($this->purokRows($ids) as $purok) {
            $purokId = (int) $purok->id;
            $eligible = (int) ($byPurok[$purokId]['eligible'] ?? 0);
            $completed = (int) ($byPurok[$purokId]['completed'] ?? 0);
            $fully = (int) ($byPurok[$purokId]['fully'] ?? 0);

            $coverage[] = [
                'purok_id' => $purokId,
                'purok' => $purok->name,
                'eligible_children' => $eligible,
                'completed_children' => $completed,
                'coverage_pct' => $eligible > 0 ? round(($completed / $eligible) * 100, 1) : 0,
                'fully_covered_children' => $fully,
                'fully_coverage_pct' => $eligible > 0 ? round(($fully / $eligible) * 100, 1) : 0,
            ];
        }

        return $coverage;
    }

    /**
     * @param  list<int>  $childIds
     * @return array<int, list<string>>
     */
    private function administeredVaccinesByChild(array $childIds): array
    {
        if ($childIds === []) {
            return [];
        }

        $records = DB::table('immunization_records')
            ->whereIn('child_id', $childIds)
            ->where(function (Builder $builder): void {
                $builder->where('status', 'administered')->orWhereNotNull('administered_date');
            })
            ->orderBy('vaccine')
            ->get(['child_id', 'vaccine']);

        $vaccines = [];

        foreach ($records as $record) {
            $vaccines[(int) $record->child_id][] = $record->vaccine;
        }

        foreach ($vaccines as $childId => $list) {
            $vaccines[$childId] = array_values(array_unique($list));
        }

        return $vaccines;
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function maternalCoverage(array $ids, array $context): array
    {
        $coverage = [];

        foreach ($this->purokRows($ids) as $purok) {
            $purokId = (int) $purok->id;
            $total = $this->applyDateRange(
                DB::table('maternal_records')
                    ->whereNull('deleted_at')
                    ->where('purok_id', $purokId),
                'DATE(created_at)',
                $context,
            )->count();

            $monitored = DB::table('prenatal_visits as pv')
                ->join('maternal_records as m', 'm.id', '=', 'pv.maternal_record_id')
                ->whereNull('m.deleted_at')
                ->where('m.purok_id', $purokId)
                ->distinct()
                ->count('pv.maternal_record_id');

            $coverage[] = [
                'purok_id' => $purokId,
                'purok' => $purok->name,
                'maternal_records' => $total,
                'monitored_records' => $monitored,
                'coverage_pct' => $total > 0 ? round(($monitored / $total) * 100, 1) : 0,
            ];
        }

        return $coverage;
    }

    /**
     * @param  list<int>  $ids
     */
    private function overdueCount(array $ids): int
    {
        $today = Carbon::today()->toDateString();

        return DB::table('immunization_records as i')
            ->join('children as c', 'c.id', '=', 'i.child_id')
            ->whereNull('c.deleted_at')
            ->whereIn('c.purok_id', $ids)
            ->where('i.status', 'scheduled')
            ->whereNotNull('i.scheduled_date')
            ->where('i.scheduled_date', '<', $today)
            ->count()
            + DB::table('maternal_records')
                ->whereNull('deleted_at')
                ->whereIn('purok_id', $ids)
                ->whereNotNull('next_visit_date')
                ->where('next_visit_date', '<', $today)
                ->count()
            + DB::table('animal_bite_cases')
                ->whereNull('deleted_at')
                ->whereIn('purok_id', $ids)
                ->where('case_status', '<>', 'Complete')
                ->whereNotNull('next_pep_date')
                ->where('next_pep_date', '<', $today)
                ->count()
            + DB::table('referrals')
                ->whereNull('deleted_at')
                ->whereIn('purok_id', $ids)
                ->where('referral_status', 'Pending')
                ->count();
    }

    private function applyDateRange(Builder $query, string $column, array $context): Builder
    {
        if ($context['start'] !== null && $context['end'] !== null) {
            $query->whereRaw($column.' BETWEEN ? AND ?', [$context['start'], $context['end']]);
        }

        return $query;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, object>
     */
    private function purokRows(array $ids): Collection
    {
        return DB::table('puroks')
            ->whereIn('id', $ids)
            ->orderBy('name')
            ->get(['id', 'purok_key', 'name', 'households']);
    }

    /**
     * @param  list<string|null>  $dates
     * @return list<array{month: string, count: int}>
     */
    private function monthBuckets(array $dates): array
    {
        $counts = [];

        foreach ($dates as $date) {
            $value = trim((string) $date);

            if ($value === '') {
                continue;
            }

            $month = substr($value, 0, 7);
            $counts[$month] = ($counts[$month] ?? 0) + 1;
        }

        ksort($counts);

        $rows = [];

        foreach ($counts as $month => $count) {
            $rows[] = ['month' => $month, 'count' => $count];
        }

        return $rows;
    }

    private function requirePurokKey(array $context, ?string $key): int
    {
        $purokId = (int) $key;

        abort_unless(in_array($purokId, $context['ids'], true), 403, 'You do not have access to this Purok.');

        return $purokId;
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function monthBounds(?string $month): ?array
    {
        if ($month === null || ! preg_match('/^\d{4}-\d{2}$/', $month)) {
            return null;
        }

        $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();

        return [$start->toDateString(), $start->copy()->endOfMonth()->toDateString()];
    }

    private function label(?string $value): string
    {
        $value = trim((string) $value);

        return $value === '' ? 'Unspecified' : ucfirst($value);
    }

    private function fullName(?string $first, ?string $middleInitial, ?string $last): string
    {
        return trim(
            (string) $first.' '.($middleInitial ? $middleInitial.'. ' : '').(string) $last,
        );
    }

    private function filterSummary(array $context): array
    {
        return [
            'period' => $context['period'],
            'purok_id' => $context['purok_id'],
            'start_date' => $context['start'],
            'end_date' => $context['end'],
        ];
    }

    private function workloadDefinition(): string
    {
        return 'Workload score = overdue child/maternal follow-ups + pending referrals. It excludes completed historical records.';
    }
}
