<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class BootstrapController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = Auth::guard('web')->user();
        $allowedPurokIds = $this->allowedPurokIds($user);
        $puroks = $this->buildPuroks($allowedPurokIds);

        $this->hydrateChildren($puroks, $allowedPurokIds);
        $this->hydrateMothers($puroks, $allowedPurokIds);
        $this->hydrateBites($puroks, $allowedPurokIds);
        $this->hydrateReferrals($puroks, $allowedPurokIds);

        foreach ($puroks as &$purok) {
            usort($purok['records'], static fn (array $left, array $right): int => $left['_sort'] <=> $right['_sort']);
            foreach ($purok['records'] as &$record) {
                unset($record['_sort']);
            }
            unset($record);
        }
        unset($purok);

        return ApiResponse::success([
            'user' => $this->publicUser($user),
            'csrf' => $request->session()->get('csrf'),
            'puroks' => $puroks,
            'users' => $this->legacyUsers(),
            'admin' => $user->role === 'admin' ? [
                'username' => 'admin',
                'firstName' => 'System',
                'lastName' => 'Administrator',
            ] : null,
            'meta' => [
                'generated_at' => date('c'),
                'purok_count' => count($puroks),
            ],
        ]);
    }

    private function allowedPurokIds(User $user): array
    {
        $ids = $user->role === 'admin'
            ? DB::table('puroks')->pluck('id')->all()
            : DB::table('bhw_puroks')->where('bhw_id', $user->id)->pluck('purok_id')->all();

        return array_map('intval', $ids);
    }

    private function allowedPurokKeys(User $user): array
    {
        if ($user->role === 'admin') {
            return DB::table('puroks')->orderBy('name')->pluck('purok_key')->all();
        }

        return DB::table('bhw_puroks')
            ->join('puroks', 'puroks.id', '=', 'bhw_puroks.purok_id')
            ->where('bhw_puroks.bhw_id', $user->id)
            ->orderBy('puroks.name')
            ->pluck('puroks.purok_key')
            ->all();
    }

    private function buildPuroks(array $allowedPurokIds): array
    {
        $puroks = [];
        $rows = DB::table('puroks')
            ->whereIn('id', $allowedPurokIds)
            ->orderBy('name')
            ->get(['id', 'purok_key', 'name', 'households']);

        $keyById = [];
        foreach ($rows as $row) {
            $key = $row->purok_key;
            $keyById[(int) $row->id] = $key;
            $puroks[$key] = [
                'id' => (int) $row->id,
                'name' => $row->name,
                'households' => (int) $row->households,
                'bhws' => '',
                'bhwCount' => 0,
                'records' => [],
            ];
        }

        $bhwRows = DB::table('bhw_puroks as bp')
            ->join('users as u', 'u.id', '=', 'bp.bhw_id')
            ->whereIn('bp.purok_id', $allowedPurokIds)
            ->whereNull('u.deleted_at')
            ->where('u.status', 'active')
            ->orderBy('u.last_name')
            ->get(['bp.purok_id', 'u.first_name', 'u.middle_initial', 'u.last_name']);

        $namesByPurok = [];
        foreach ($bhwRows as $row) {
            $namesByPurok[(int) $row->purok_id][] = trim(
                $row->first_name . ' ' . ($row->middle_initial ? $row->middle_initial . '. ' : '') . $row->last_name,
            );
        }

        foreach ($namesByPurok as $purokId => $names) {
            $key = $keyById[$purokId] ?? null;
            if ($key !== null) {
                $puroks[$key]['bhws'] = implode(' & ', $names);
                $puroks[$key]['bhwCount'] = count($names);
            }
        }

        return $puroks;
    }

    private function hydrateChildren(array &$puroks, array $allowedPurokIds): void
    {
        $rows = DB::table('children as c')
            ->join('patients as p', 'p.id', '=', 'c.patient_id')
            ->leftJoin('patients as gp', 'gp.id', '=', 'c.guardian_patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'c.purok_id')
            ->whereNull('c.deleted_at')
            ->whereIn('c.purok_id', $allowedPurokIds)
            ->orderBy('c.patient_id')
            ->get([
                'c.id',
                'c.patient_id',
                'c.guardian_patient_id',
                'c.purok_id',
                'c.birth_date',
                'c.sex',
                'c.address',
                'c.contact',
                'c.last_visit_date',
                'c.next_visit_date',
                'c.weight_kg',
                'c.height_cm',
                'c.temperature_c',
                'c.respiratory_rate',
                'c.muac_cm',
                'p.patient_code',
                'p.full_name',
                'p.contact as patient_contact',
                'gp.full_name as guardian_name',
                'pk.purok_key',
                'pk.name as purok_name',
            ]);

        if ($rows->isEmpty()) {
            return;
        }

        $childIds = $rows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $vaccinesByChild = [];
        foreach (
            DB::table('immunization_records')
                ->whereIn('child_id', $childIds)
                ->orderBy('vaccine')
                ->get(['child_id', 'vaccine']) as $immunization
        ) {
            $vaccinesByChild[(int) $immunization->child_id][] = $immunization->vaccine;
        }

        foreach ($rows as $row) {
            $key = $row->purok_key;
            if (!isset($puroks[$key])) {
                continue;
            }

            $puroks[$key]['records'][] = [
                'id' => (int) $row->id,
                'patient_id' => (int) $row->patient_id,
                'code' => $row->patient_code,
                'name' => $row->full_name,
                'type' => 'Child',
                'sex' => $row->sex,
                'address' => $row->address,
                'birthDate' => $row->birth_date,
                'lastVisitDate' => $row->last_visit_date,
                'nextVisitDate' => $row->next_visit_date,
                'weight' => $row->weight_kg !== null ? (float) $row->weight_kg : null,
                'height' => $row->height_cm !== null ? (float) $row->height_cm : null,
                'temp' => $row->temperature_c !== null ? (float) $row->temperature_c : null,
                'rr' => $row->respiratory_rate !== null ? (int) $row->respiratory_rate : null,
                'muac' => $row->muac_cm !== null ? (float) $row->muac_cm : null,
                'motherGuardian' => $row->guardian_name,
                'guardian_patient_id' => $row->guardian_patient_id !== null ? (int) $row->guardian_patient_id : null,
                'contact' => $row->contact ?: $row->patient_contact,
                'vaccines' => $vaccinesByChild[(int) $row->id] ?? [],
                'purokKey' => $key,
                'purok' => $puroks[$key]['name'],
                '_sort' => (int) $row->patient_id,
            ];
        }
    }

    private function hydrateMothers(array &$puroks, array $allowedPurokIds): void
    {
        $rows = DB::table('maternal_records as m')
            ->join('patients as p', 'p.id', '=', 'm.patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'm.purok_id')
            ->leftJoin('prenatal_visits as pv', function ($join): void {
                $join->on('pv.maternal_record_id', '=', 'm.id')
                    ->whereRaw(
                        'pv.id = (SELECT MAX(pv2.id) FROM prenatal_visits pv2 WHERE pv2.maternal_record_id = m.id)',
                    );
            })
            ->whereNull('m.deleted_at')
            ->whereIn('m.purok_id', $allowedPurokIds)
            ->orderBy('m.patient_id')
            ->get([
                'm.id',
                'm.patient_id',
                'm.last_visit_date',
                'm.next_visit_date',
                'm.weight_kg',
                'p.patient_code',
                'p.full_name',
                'p.birth_date',
                'p.address',
                'p.contact',
                'pk.purok_key',
                'pk.name as purok_name',
                'pv.id as visit_id',
                'pv.bp_systolic',
                'pv.bp_diastolic',
                'pv.pulse_rate',
                'pv.temperature_c',
                'pv.tt_dose',
                'pv.iron',
            ]);

        foreach ($rows as $row) {
            $key = $row->purok_key;
            if (!isset($puroks[$key])) {
                continue;
            }

            $puroks[$key]['records'][] = [
                'id' => (int) $row->id,
                'patient_id' => (int) $row->patient_id,
                'visit_id' => $row->visit_id !== null ? (int) $row->visit_id : null,
                'code' => $row->patient_code,
                'name' => $row->full_name,
                'type' => 'Mother',
                'address' => $row->address,
                'birthDate' => $row->birth_date,
                'lastVisitDate' => $row->last_visit_date,
                'nextVisitDate' => $row->next_visit_date,
                'weight' => $row->weight_kg !== null ? (float) $row->weight_kg : null,
                'bp' => $row->bp_systolic !== null && $row->bp_diastolic !== null
                    ? $row->bp_systolic . '/' . $row->bp_diastolic
                    : null,
                'bp_systolic' => $row->bp_systolic !== null ? (int) $row->bp_systolic : null,
                'bp_diastolic' => $row->bp_diastolic !== null ? (int) $row->bp_diastolic : null,
                'pr' => $row->pulse_rate !== null ? (int) $row->pulse_rate : null,
                'temp' => $row->temperature_c !== null ? (float) $row->temperature_c : null,
                'ttDose' => $row->tt_dose !== null ? 'TT ' . $row->tt_dose : null,
                'iron' => (bool) ($row->iron ?? false),
                'contact' => $row->contact,
                'purokKey' => $key,
                'purok' => $puroks[$key]['name'],
                '_sort' => (int) $row->patient_id,
            ];
        }
    }

    private function hydrateBites(array &$puroks, array $allowedPurokIds): void
    {
        $rows = DB::table('animal_bite_cases as b')
            ->join('patients as p', 'p.id', '=', 'b.patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'b.purok_id')
            ->leftJoin('users as u', 'u.id', '=', 'b.referred_by_user_id')
            ->whereNull('b.deleted_at')
            ->whereIn('b.purok_id', $allowedPurokIds)
            ->orderBy('b.patient_id')
            ->get([
                'b.id',
                'b.patient_id',
                'b.age_years',
                'b.bite_date',
                'b.animal_type',
                'b.animal_status',
                'b.animal_vaccinated',
                'b.exposure_category',
                'b.wound_care',
                'b.rig_administered',
                'b.next_pep_date',
                'b.case_status',
                'b.referred_to',
                'b.reason_for_referral',
                'p.patient_code',
                'p.full_name',
                'p.contact',
                'p.address',
                'p.sex',
                'pk.purok_key',
                'pk.name as purok_name',
                'u.first_name as ref_first',
                'u.middle_initial as ref_mi',
                'u.last_name as ref_last',
            ]);

        if ($rows->isEmpty()) {
            return;
        }

        $biteIds = $rows->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $dosesByBite = [];
        foreach (
            DB::table('pep_doses')
                ->whereIn('animal_bite_id', $biteIds)
                ->orderByRaw("CASE dose_code WHEN 'D0' THEN 0 WHEN 'D3' THEN 1 WHEN 'D7' THEN 2 WHEN 'D28' THEN 3 ELSE 4 END")
                ->get(['animal_bite_id', 'dose_code']) as $dose
        ) {
            $dosesByBite[(int) $dose->animal_bite_id][] = $dose->dose_code;
        }

        foreach ($rows as $row) {
            $key = $row->purok_key;
            if (!isset($puroks[$key])) {
                continue;
            }

            $puroks[$key]['records'][] = [
                'id' => (int) $row->id,
                'patient_id' => (int) $row->patient_id,
                'code' => $row->patient_code,
                'name' => $row->full_name,
                'type' => 'AnimalBite',
                'sex' => $row->sex,
                'age' => $row->age_years !== null ? (int) $row->age_years : null,
                'address' => $row->address,
                'contact' => $row->contact,
                'biteDate' => $row->bite_date,
                'animal' => $row->animal_type,
                'animalStatus' => $row->animal_status,
                'animalVaccinated' => (bool) $row->animal_vaccinated,
                'category' => $row->exposure_category,
                'woundCare' => $row->wound_care,
                'rig' => (bool) $row->rig_administered,
                'doses' => $dosesByBite[(int) $row->id] ?? [],
                'nextPepDate' => $row->next_pep_date,
                'pepStatus' => $row->case_status,
                'referredTo' => $row->referred_to,
                'reasonForReferral' => $row->reason_for_referral,
                'referredBy' => $row->ref_first
                    ? trim($row->ref_first . ' ' . ($row->ref_mi ? $row->ref_mi . '. ' : '') . $row->ref_last)
                    : null,
                'purokKey' => $key,
                'purok' => $puroks[$key]['name'],
                '_sort' => (int) $row->patient_id,
            ];
        }
    }

    private function hydrateReferrals(array &$puroks, array $allowedPurokIds): void
    {
        $rows = DB::table('referrals as r')
            ->join('patients as p', 'p.id', '=', 'r.patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'r.purok_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.referred_by_user_id')
            ->whereNull('r.deleted_at')
            ->whereIn('r.purok_id', $allowedPurokIds)
            ->orderBy('r.patient_id')
            ->get([
                'r.id',
                'r.patient_id',
                'r.patient_type',
                'r.refer_date',
                'r.facility',
                'r.reason',
                'r.referral_status',
                'r.received_date',
                'r.completed_date',
                'p.patient_code',
                'p.full_name',
                'p.address',
                'p.contact',
                'pk.purok_key',
                'pk.name as purok_name',
                'u.first_name as ref_first',
                'u.middle_initial as ref_mi',
                'u.last_name as ref_last',
            ]);

        foreach ($rows as $row) {
            $key = $row->purok_key;
            if (!isset($puroks[$key])) {
                continue;
            }

            $puroks[$key]['records'][] = [
                'id' => (int) $row->id,
                'patient_id' => (int) $row->patient_id,
                'code' => $row->patient_code,
                'name' => $row->full_name,
                'type' => 'Referral',
                'patientType' => $row->patient_type,
                'address' => $row->address,
                'contact' => $row->contact,
                'referredBy' => $row->ref_first
                    ? trim($row->ref_first . ' ' . ($row->ref_mi ? $row->ref_mi . '. ' : '') . $row->ref_last)
                    : null,
                'referDate' => $row->refer_date,
                'referredTo' => $row->facility,
                'reason' => $row->reason,
                'referralStatus' => $row->referral_status,
                'receivedDate' => $row->received_date,
                'completedDate' => $row->completed_date,
                'purokKey' => $key,
                'purok' => $puroks[$key]['name'],
                '_sort' => (int) $row->patient_id,
            ];
        }
    }

    private function legacyUsers(): array
    {
        $users = DB::table('users')
            ->where('role', 'bhw')
            ->whereNull('deleted_at')
            ->orderBy('username')
            ->get([
                'id',
                'username',
                'first_name',
                'middle_initial',
                'last_name',
                'contact',
                'dob',
                'status',
                'last_login_at',
                'created_at',
            ]);

        if ($users->isEmpty()) {
            return [];
        }

        $assignments = [];
        foreach (
            DB::table('bhw_puroks as bp')
                ->join('puroks as p', 'p.id', '=', 'bp.purok_id')
                ->whereIn('bp.bhw_id', $users->pluck('id')->all())
                ->orderBy('p.name')
                ->get(['bp.bhw_id', 'p.purok_key']) as $assignment
        ) {
            $assignments[(int) $assignment->bhw_id][] = $assignment->purok_key;
        }

        return $users->map(static fn ($user): array => [
            'id' => $user->username,
            'db_id' => (int) $user->id,
            'firstName' => $user->first_name,
            'lastName' => $user->last_name,
            'middleInitial' => $user->middle_initial,
            'contact' => $user->contact,
            'dob' => $user->dob,
            'status' => $user->status,
            'assignedPuroks' => $assignments[(int) $user->id] ?? [],
            'lastLogin' => $user->last_login_at,
            'createdAt' => $user->created_at,
        ])->all();
    }

    private function publicUser(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'username' => $user->username,
            'role' => $user->role,
            'firstName' => $user->first_name,
            'middleInitial' => $user->middle_initial,
            'lastName' => $user->last_name,
            'fullName' => trim(
                $user->first_name . ' ' . ($user->middle_initial ? $user->middle_initial . '. ' : '') . $user->last_name,
            ),
            'assignedPuroks' => $this->allowedPurokKeys($user),
            'mustChangePassword' => (bool) $user->must_change_password,
        ];
    }
}
