<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only CSV report projections for the Reports & Exports tab.
 */
final class ReportExportService
{
    /** @var array<string, string> */
    private const TITLES = [
        'patients' => 'Patient Report',
        'maternal' => 'Maternal Report',
        'immunization' => 'Immunization Report',
        'blood-pressure' => 'BP Monitoring Report',
        'animal-bites' => 'Animal Bite Report',
        'referrals' => 'Referral Report',
        'puroks' => 'Purok Report',
        'follow-ups' => 'Follow-up Report',
        'bhw-workload' => 'BHW Workload Report',
    ];

    public function supports(string $type): bool
    {
        return isset(self::TITLES[$type]);
    }

    public function generate(string $type, array $context): ?array
    {
        if (! $this->supports($type)) {
            return null;
        }

        return match ($type) {
            'patients' => $this->patients($context),
            'maternal' => $this->maternal($context),
            'immunization' => $this->immunization($context),
            'blood-pressure' => $this->bloodPressure($context),
            'animal-bites' => $this->animalBites($context),
            'referrals' => $this->referrals($context),
            'puroks' => $this->puroks($context),
            'follow-ups' => $this->followUps($context),
            'bhw-workload' => $this->bhwWorkload($context),
        };
    }

    private function patients(array $context): array
    {
        if ($context['ids'] === []) {
            return $this->emptyReport('patients', ['patient_code', 'full_name', 'sex', 'birth_date', 'contact', 'address', 'patient_type', 'purok_name', 'created_at']);
        }

        $rows = $this->applyDateRange(
            DB::table('patients as p')
                ->leftJoin('puroks as pk', 'pk.id', '=', 'p.purok_id')
                ->whereNull('p.deleted_at')
                ->whereIn('p.purok_id', $context['ids']),
            'DATE(p.created_at)',
            $context,
        )->orderBy('p.full_name')
            ->get(['p.patient_code', 'p.full_name', 'p.sex', 'p.birth_date', 'p.contact', 'p.address', 'p.patient_type', 'pk.name as purok_name', 'p.created_at'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        return $this->report('patients', ['patient_code', 'full_name', 'sex', 'birth_date', 'contact', 'address', 'patient_type', 'purok_name', 'created_at'], $rows);
    }

    private function maternal(array $context): array
    {
        $columns = ['maternal_code', 'full_name', 'birth_date', 'status', 'last_visit_date', 'next_visit_date', 'purok_name', 'visit_date', 'weight_kg', 'bp_systolic', 'bp_diastolic', 'pulse_rate', 'temperature_c', 'tt_dose', 'iron'];

        if ($context['ids'] === []) {
            return $this->emptyReport('maternal', $columns);
        }

        $records = $this->applyDateRange(
            DB::table('maternal_records as m')
                ->join('patients as p', 'p.id', '=', 'm.patient_id')
                ->join('puroks as pk', 'pk.id', '=', 'm.purok_id')
                ->whereNull('m.deleted_at')
                ->whereIn('m.purok_id', $context['ids']),
            'DATE(m.created_at)',
            $context,
        )->orderBy('p.full_name')
            ->get(['m.id', 'm.maternal_code', 'p.full_name', 'p.birth_date', 'm.status', 'm.last_visit_date', 'm.next_visit_date', 'pk.name as purok_name'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        $visits = [];

        if ($records !== []) {
            $ids = array_map(static fn (array $row): int => (int) $row['id'], $records);

            foreach (
                DB::table('prenatal_visits')
                    ->whereIn('maternal_record_id', $ids)
                    ->orderBy('id')
                    ->get(['maternal_record_id', 'visit_date', 'weight_kg', 'bp_systolic', 'bp_diastolic', 'pulse_rate', 'temperature_c', 'tt_dose', 'iron']) as $visit
            ) {
                $visits[(int) $visit->maternal_record_id] = $visit;
            }
        }

        $rows = [];

        foreach ($records as $record) {
            $visit = $visits[(int) $record['id']] ?? null;

            $rows[] = [
                'maternal_code' => $record['maternal_code'],
                'full_name' => $record['full_name'],
                'birth_date' => $record['birth_date'],
                'status' => $record['status'],
                'last_visit_date' => $record['last_visit_date'],
                'next_visit_date' => $record['next_visit_date'],
                'purok_name' => $record['purok_name'],
                'visit_date' => $visit->visit_date ?? null,
                'weight_kg' => $visit->weight_kg ?? null,
                'bp_systolic' => $visit->bp_systolic ?? null,
                'bp_diastolic' => $visit->bp_diastolic ?? null,
                'pulse_rate' => $visit->pulse_rate ?? null,
                'temperature_c' => $visit->temperature_c ?? null,
                'tt_dose' => $visit->tt_dose ?? null,
                'iron' => $visit->iron ?? null,
            ];
        }

        return $this->report('maternal', $columns, $rows);
    }

    private function immunization(array $context): array
    {
        $columns = ['patient_code', 'full_name', 'birth_date', 'sex', 'vaccine', 'dose', 'scheduled_date', 'administered_date', 'status', 'notes', 'purok_name'];

        if ($context['ids'] === []) {
            return $this->emptyReport('immunization', $columns);
        }

        $rows = $this->applyDateRange(
            DB::table('immunization_records as i')
                ->join('children as c', 'c.id', '=', 'i.child_id')
                ->join('patients as p', 'p.id', '=', 'c.patient_id')
                ->join('puroks as pk', 'pk.id', '=', 'c.purok_id')
                ->whereNull('c.deleted_at')
                ->whereIn('c.purok_id', $context['ids']),
            'COALESCE(i.administered_date, i.scheduled_date, DATE(i.created_at))',
            $context,
        )->orderByDesc('i.scheduled_date')
            ->orderBy('p.full_name')
            ->get(['p.patient_code', 'p.full_name', 'c.birth_date', 'c.sex', 'i.vaccine', 'i.dose', 'i.scheduled_date', 'i.administered_date', 'i.status', 'i.notes', 'pk.name as purok_name'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        return $this->report('immunization', $columns, $rows);
    }

    private function bloodPressure(array $context): array
    {
        $columns = ['patient_code', 'full_name', 'reading_date', 'systolic', 'diastolic', 'pulse', 'notes', 'purok_name', 'monitoring_indicator'];

        if ($context['ids'] === []) {
            return $this->emptyReport('blood-pressure', $columns);
        }

        $rows = $this->applyDateRange(
            DB::table('bp_records as b')
                ->join('patients as p', 'p.id', '=', 'b.patient_id')
                ->join('puroks as pk', 'pk.id', '=', 'p.purok_id')
                ->whereNull('p.deleted_at')
                ->whereIn('p.purok_id', $context['ids']),
            'b.reading_date',
            $context,
        )->orderByDesc('b.reading_date')
            ->orderBy('p.full_name')
            ->get(['p.patient_code', 'p.full_name', 'b.reading_date', 'b.systolic', 'b.diastolic', 'b.pulse', 'b.notes', 'pk.name as purok_name'])
            ->map(static fn (object $row): array => [
                'patient_code' => $row->patient_code,
                'full_name' => $row->full_name,
                'reading_date' => $row->reading_date,
                'systolic' => $row->systolic,
                'diastolic' => $row->diastolic,
                'pulse' => $row->pulse,
                'notes' => $row->notes,
                'purok_name' => $row->purok_name,
                'monitoring_indicator' => (int) $row->systolic >= 140 || (int) $row->diastolic >= 90
                    ? 'Requires monitoring'
                    : 'No elevated range recorded',
            ])->all();

        return $this->report('blood-pressure', $columns, $rows);
    }

    private function animalBites(array $context): array
    {
        $columns = ['id', 'patient_code', 'full_name', 'bite_date', 'age_years', 'animal_type', 'animal_status', 'exposure_category', 'next_pep_date', 'case_status', 'referred_to', 'purok_name'];

        if ($context['ids'] === []) {
            return $this->emptyReport('animal-bites', $columns);
        }

        $rows = $this->applyDateRange(
            DB::table('animal_bite_cases as b')
                ->join('patients as p', 'p.id', '=', 'b.patient_id')
                ->join('puroks as pk', 'pk.id', '=', 'b.purok_id')
                ->whereNull('b.deleted_at')
                ->whereIn('b.purok_id', $context['ids']),
            'b.bite_date',
            $context,
        )->orderByDesc('b.bite_date')
            ->orderBy('p.full_name')
            ->get(['b.id', 'p.patient_code', 'p.full_name', 'b.bite_date', 'b.age_years', 'b.animal_type', 'b.animal_status', 'b.exposure_category', 'b.next_pep_date', 'b.case_status', 'b.referred_to', 'pk.name as purok_name'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        return $this->report('animal-bites', $columns, $rows);
    }

    private function referrals(array $context): array
    {
        $columns = ['referral_code', 'patient_type', 'refer_date', 'facility', 'reason', 'referral_status', 'received_date', 'completed_date', 'full_name', 'purok_name'];

        if ($context['ids'] === []) {
            return $this->emptyReport('referrals', $columns);
        }

        $rows = $this->applyDateRange(
            DB::table('referrals as r')
                ->join('patients as p', 'p.id', '=', 'r.patient_id')
                ->join('puroks as pk', 'pk.id', '=', 'r.purok_id')
                ->whereNull('r.deleted_at')
                ->whereIn('r.purok_id', $context['ids']),
            'r.refer_date',
            $context,
        )->orderByDesc('r.refer_date')
            ->orderBy('p.full_name')
            ->get(['r.referral_code', 'r.patient_type', 'r.refer_date', 'r.facility', 'r.reason', 'r.referral_status', 'r.received_date', 'r.completed_date', 'p.full_name', 'pk.name as purok_name'])
            ->map(static fn (object $row): array => (array) $row)
            ->all();

        return $this->report('referrals', $columns, $rows);
    }

    private function puroks(array $context): array
    {
        $columns = ['purok_key', 'name', 'households', 'status', 'patient_count', 'child_count', 'maternal_count', 'bite_count'];

        if ($context['ids'] === []) {
            return $this->emptyReport('puroks', $columns);
        }

        $rows = [];

        foreach (
            DB::table('puroks')
                ->whereIn('id', $context['ids'])
                ->orderBy('name')
                ->get(['id', 'purok_key', 'name', 'households', 'status']) as $purok
        ) {
            $rows[] = [
                'purok_key' => $purok->purok_key,
                'name' => $purok->name,
                'households' => (int) $purok->households,
                'status' => $purok->status,
                'patient_count' => $this->applyDateRange(
                    DB::table('patients')->whereNull('deleted_at')->where('purok_id', (int) $purok->id),
                    'DATE(created_at)',
                    $context,
                )->count(),
                'child_count' => $this->applyDateRange(
                    DB::table('children')->whereNull('deleted_at')->where('purok_id', (int) $purok->id),
                    'DATE(created_at)',
                    $context,
                )->count(),
                'maternal_count' => $this->applyDateRange(
                    DB::table('maternal_records')->whereNull('deleted_at')->where('purok_id', (int) $purok->id),
                    'DATE(created_at)',
                    $context,
                )->count(),
                'bite_count' => $this->applyDateRange(
                    DB::table('animal_bite_cases')->whereNull('deleted_at')->where('purok_id', (int) $purok->id),
                    'bite_date',
                    $context,
                )->count(),
            ];
        }

        return $this->report('puroks', $columns, $rows);
    }

    private function followUps(array $context): array
    {
        $columns = ['follow_up_date', 'full_name', 'purok_name', 'category', 'reason', 'action_taken', 'outcome', 'notes', 'status', 'bhw_name'];

        if ($context['ids'] === []) {
            return $this->emptyReport('follow-ups', $columns);
        }

        $rows = $this->applyDateRange(
            DB::table('follow_up_records as fr')
                ->join('patients as p', 'p.id', '=', 'fr.patient_id')
                ->join('puroks as pk', 'pk.id', '=', 'fr.purok_id')
                ->leftJoin('users as u', 'u.id', '=', 'fr.bhw_id')
                ->whereIn('fr.purok_id', $context['ids']),
            'fr.follow_up_date',
            $context,
        )->orderByDesc('fr.follow_up_date')
            ->orderBy('p.full_name')
            ->get(['fr.follow_up_date', 'p.full_name', 'pk.name as purok_name', 'fr.category', 'fr.reason', 'fr.action_taken', 'fr.outcome', 'fr.notes', 'fr.status', 'u.first_name', 'u.middle_initial', 'u.last_name'])
            ->map(static fn (object $row): array => [
                'follow_up_date' => $row->follow_up_date,
                'full_name' => $row->full_name,
                'purok_name' => $row->purok_name,
                'category' => $row->category,
                'reason' => $row->reason,
                'action_taken' => $row->action_taken,
                'outcome' => $row->outcome,
                'notes' => $row->notes,
                'status' => $row->status,
                'bhw_name' => trim((string) $row->first_name.' '.($row->middle_initial ? $row->middle_initial.'. ' : '').(string) $row->last_name),
            ])->all();

        return $this->report('follow-ups', $columns, $rows);
    }

    private function bhwWorkload(array $context): array
    {
        $columns = ['username', 'bhw_name', 'assigned_puroks', 'overdue_children', 'overdue_maternal', 'active_children', 'pending_referrals', 'workload_score'];

        if ($context['ids'] === []) {
            return $this->emptyReport('bhw-workload', $columns);
        }

        $today = date('Y-m-d');

        $users = DB::table('users as u')
            ->join('bhw_puroks as bp', 'bp.bhw_id', '=', 'u.id')
            ->whereIn('bp.purok_id', $context['ids'])
            ->whereNull('u.deleted_at')
            ->where('u.status', 'active')
            ->where('u.role', 'bhw')
            ->groupBy('u.id', 'u.username', 'u.first_name', 'u.middle_initial', 'u.last_name')
            ->orderBy('u.last_name')
            ->get(['u.id', 'u.username', 'u.first_name', 'u.middle_initial', 'u.last_name']);

        $rows = [];

        foreach ($users as $user) {
            $assignedPuroks = DB::table('bhw_puroks')
                ->where('bhw_id', (int) $user->id)
                ->whereIn('purok_id', $context['ids'])
                ->pluck('purok_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            if ($assignedPuroks === []) {
                continue;
            }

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

            $activeChildren = DB::table('children')
                ->whereNull('deleted_at')
                ->whereIn('purok_id', $assignedPuroks)
                ->count();

            $pendingReferrals = DB::table('referrals')
                ->whereNull('deleted_at')
                ->whereIn('purok_id', $assignedPuroks)
                ->whereIn('referral_status', ['Created', 'Pending'])
                ->count();

            $rows[] = [
                'username' => $user->username,
                'bhw_name' => trim((string) $user->first_name.' '.($user->middle_initial ? $user->middle_initial.'. ' : '').(string) $user->last_name),
                'assigned_puroks' => count($assignedPuroks),
                'overdue_children' => $overdueChildren,
                'overdue_maternal' => $overdueMaternal,
                'active_children' => $activeChildren,
                'pending_referrals' => $pendingReferrals,
                'workload_score' => $overdueChildren + $overdueMaternal + $pendingReferrals,
            ];
        }

        return $this->report('bhw-workload', $columns, $rows);
    }

    private function emptyReport(string $type, array $columns): array
    {
        return $this->report($type, $columns, []);
    }

    private function report(string $type, array $columns, array $rows): array
    {
        return [
            'title' => self::TITLES[$type],
            'columns' => $columns,
            'rows' => $rows,
        ];
    }

    private function applyDateRange(Builder $query, string $column, array $context): Builder
    {
        if ($context['start'] !== null && $context['end'] !== null) {
            $query->whereRaw($column.' BETWEEN ? AND ?', [$context['start'], $context['end']]);
        }

        return $query;
    }
}
