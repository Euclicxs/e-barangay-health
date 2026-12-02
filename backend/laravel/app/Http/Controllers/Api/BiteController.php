<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\AuditLogger;
use App\Support\HealthRecordSupport;
use App\Support\PurokAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class BiteController extends Controller
{
    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly HealthRecordSupport $records,
        private readonly PurokAccess $purokAccess,
    ) {}

    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $query = $this->baseQuery()
            ->whereNull('b.deleted_at')
            ->whereIn('b.purok_id', $this->purokAccess->idsFor($user));

        if ($request->query->has('purok_id')) {
            $purokId = filter_var($request->query('purok_id'), FILTER_VALIDATE_INT);
            if (! $purokId || ! $this->purokAccess->contains($user, (int) $purokId)) {
                return ApiResponse::error('FORBIDDEN', 'You do not have access to this Purok.', 403);
            }
            $query->where('b.purok_id', $purokId);
        }
        if ($request->filled('status')) {
            $query->where('b.case_status', $request->query('status'));
        }
        if ($request->filled('q')) {
            $search = '%'.$request->query('q').'%';
            $query->where(function ($subquery) use ($search): void {
                $subquery->where('p.full_name', 'like', $search)
                    ->orWhere('p.patient_code', 'like', $search);
            });
        }

        [$page, $perPage, $offset] = $this->records->pagination($request->query());
        $total = (clone $query)->count('b.id');
        $rows = $query->orderByDesc('b.bite_date')->orderByDesc('b.id')
            ->offset($offset)->limit($perPage)->get();

        return ApiResponse::success($this->decorateMany($rows->all()), [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $purokId = $this->records->resolvePurokId($request->all(), $user);
        if ($purokId instanceof JsonResponse) {
            return $purokId;
        }
        $validation = $this->validateCase($request->all(), true);
        if ($validation !== null) {
            return $validation;
        }

        try {
            $id = DB::transaction(function () use ($request, $purokId, $user): int|JsonResponse {
                $patientId = $this->records->createPatient($request->all(), $purokId, 'AnimalBite');
                if ($patientId instanceof JsonResponse) {
                    return $patientId;
                }

                $now = now();
                $id = (int) DB::table('animal_bite_cases')->insertGetId([
                    'patient_id' => $patientId,
                    'purok_id' => $purokId,
                    'bite_date' => $request->input('bite_date', $request->input('biteDate')),
                    'age_years' => $request->input('age_years', $request->input('age')),
                    'animal_type' => $request->input('animal_type', $request->input('animal')),
                    'animal_status' => $request->input('animal_status', $request->input('animalStatus')),
                    'animal_vaccinated' => $this->booleanValue($request->input('animal_vaccinated', $request->input('animalVaccinated', false))),
                    'exposure_category' => $request->input('exposure_category', $request->input('category')),
                    'wound_care' => $request->input('wound_care', $request->input('woundCare')),
                    'rig_administered' => $this->booleanValue($request->input('rig_administered', $request->input('rig', false))),
                    'next_pep_date' => $request->input('next_pep_date', $request->input('nextPepDate')),
                    'case_status' => $request->input('case_status', $request->input('pepStatus', 'On-going')),
                    'referred_to' => $request->input('referred_to', $request->input('referredTo')),
                    'reason_for_referral' => $request->input('reason_for_referral', $request->input('reasonForReferral')),
                    'referred_by_user_id' => $this->resolveReferrer($request->all()),
                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->syncDoses($id, $request->input('doses', []), $user);
                $this->auditLogger->write($user, 'create', 'animal_bite_cases', $id, null, $request->all(), $request);

                return $id;
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'An animal-bite dose already exists for this case.', 409);
        }
        if ($id instanceof JsonResponse) {
            return $id;
        }

        return ApiResponse::success($this->findPresented($id))->setStatusCode(201);
    }

    public function show(int $id): JsonResponse
    {
        $record = $this->findRecord($id);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Animal-bite case not found.', 404);
        }
        $access = $this->assertScope($record);
        if ($access !== null) {
            return $access;
        }

        return ApiResponse::success($this->decorate($record));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $record = $this->findRecord($id);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Animal-bite case not found.', 404);
        }
        $access = $this->assertScope($record);
        if ($access !== null) {
            return $access;
        }
        $validation = $this->validateCase($request->all(), false);
        if ($validation !== null) {
            return $validation;
        }
        if ($request->exists('doses')) {
            $validation = $this->validateDoses($request->input('doses'));
            if ($validation !== null) {
                return $validation;
            }
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        $purokId = null;
        if ($request->exists('purok_id') || $request->exists('purok_key') || $request->exists('purokKey')) {
            $purokId = $this->records->resolvePurokId($request->all(), $user);
            if ($purokId instanceof JsonResponse) {
                return $purokId;
            }
        }

        DB::transaction(function () use ($request, $record, $id, $purokId, $user): void {
            $patientError = $this->records->updatePatient((int) $record->patient_id, $request->all(), $purokId);
            if ($patientError !== null) {
                throw new \LogicException('Patient validation changed after request validation.');
            }
            $changes = [];
            $map = [
                'bite_date' => ['bite_date', 'biteDate'],
                'age_years' => ['age_years', 'age'],
                'animal_type' => ['animal_type', 'animal'],
                'animal_status' => ['animal_status', 'animalStatus'],
                'animal_vaccinated' => ['animal_vaccinated', 'animalVaccinated'],
                'exposure_category' => ['exposure_category', 'category'],
                'wound_care' => ['wound_care', 'woundCare'],
                'rig_administered' => ['rig_administered', 'rig'],
                'next_pep_date' => ['next_pep_date', 'nextPepDate'],
                'case_status' => ['case_status', 'pepStatus'],
                'referred_to' => ['referred_to', 'referredTo'],
                'reason_for_referral' => ['reason_for_referral', 'reasonForReferral'],
            ];
            foreach ($map as $column => $aliases) {
                foreach ($aliases as $alias) {
                    if ($request->exists($alias)) {
                        $value = $request->input($alias);
                        $changes[$column] = in_array($column, ['animal_vaccinated', 'rig_administered'], true)
                            ? $this->booleanValue($value)
                            : ($value === '' ? null : $value);
                        break;
                    }
                }
            }
            if ($purokId !== null) {
                $changes['purok_id'] = $purokId;
            }
            if ($changes !== []) {
                $changes['updated_by'] = $user->id;
                $changes['updated_at'] = now();
                DB::table('animal_bite_cases')->where('id', $id)->update($changes);
            }
            if ($request->exists('doses')) {
                $this->syncDoses($id, $request->input('doses'), $user);
            }
            $this->auditLogger->write($user, 'update', 'animal_bite_cases', $id, (array) $record, $request->all(), $request);
        });

        return ApiResponse::success($this->findPresented($id));
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $record = $this->findRecord($id);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Animal-bite case not found.', 404);
        }
        $access = $this->assertScope($record);
        if ($access !== null) {
            return $access;
        }
        /** @var User $user */
        $user = auth()->guard('web')->user();
        DB::table('animal_bite_cases')->where('id', $id)->update([
            'deleted_at' => now(),
            'updated_by' => $user->id,
            'updated_at' => now(),
        ]);
        $this->auditLogger->write($user, 'delete', 'animal_bite_cases', $id, (array) $record, null, $request);

        return ApiResponse::success(['deleted' => true]);
    }

    public function doses(int $id): JsonResponse
    {
        $record = $this->findRecord($id);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Animal-bite case not found.', 404);
        }
        $access = $this->assertScope($record);
        if ($access !== null) {
            return $access;
        }

        return ApiResponse::success($this->doseRows([$id])[$id] ?? []);
    }

    public function addDose(Request $request, int $id): JsonResponse
    {
        $record = $this->findRecord($id);
        if (! $record) {
            return ApiResponse::error('NOT_FOUND', 'Animal-bite case not found.', 404);
        }
        $access = $this->assertScope($record);
        if ($access !== null) {
            return $access;
        }
        $validation = $this->validateSingleDose($request->all());
        if ($validation !== null) {
            return $validation;
        }

        /** @var User $user */
        $user = auth()->guard('web')->user();
        $code = $request->input('dose_code', $request->input('code'));
        $date = $request->input('administered_date', $request->input('date'));
        $exists = DB::table('pep_doses')->where('animal_bite_id', $id)->where('dose_code', $code)->exists();
        DB::table('pep_doses')->updateOrInsert(
            ['animal_bite_id' => $id, 'dose_code' => $code],
            [
                'administered_date' => $date,
                'administered_by' => $date ? $user->id : null,
                'created_at' => now(),
            ],
        );
        $this->auditLogger->write(
            $user,
            $exists ? 'update' : 'create',
            'pep_doses',
            null,
            null,
            $request->all(),
            $request,
        );

        return ApiResponse::success($this->findPresented($id))->setStatusCode(201);
    }

    public function updateDose(Request $request, int $id): JsonResponse
    {
        $dose = $this->findDose($id);
        if (! $dose) {
            return ApiResponse::error('NOT_FOUND', 'PEP dose not found.', 404);
        }
        $access = $this->assertScope($dose);
        if ($access !== null) {
            return $access;
        }
        $validation = $this->validateSingleDose($request->all(), false);
        if ($validation !== null) {
            return $validation;
        }

        $changes = [];
        if ($request->exists('dose_code') || $request->exists('code')) {
            $changes['dose_code'] = $request->input('dose_code', $request->input('code'));
        }
        if ($request->exists('administered_date') || $request->exists('date')) {
            $changes['administered_date'] = $request->input('administered_date', $request->input('date')) ?: null;
            $changes['administered_by'] = $changes['administered_date'] ? auth()->id() : null;
        }
        try {
            if ($changes !== []) {
                DB::table('pep_doses')->where('id', $id)->update($changes);
            }
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::error('DUPLICATE', 'This PEP dose already exists for the case.', 409);
        }
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $this->auditLogger->write($user, 'update', 'pep_doses', $id, (array) $dose, $changes, $request);

        return ApiResponse::success(['updated' => true]);
    }

    public function deleteDose(Request $request, int $id): JsonResponse
    {
        $dose = $this->findDose($id);
        if (! $dose) {
            return ApiResponse::error('NOT_FOUND', 'PEP dose not found.', 404);
        }
        $access = $this->assertScope($dose);
        if ($access !== null) {
            return $access;
        }
        DB::table('pep_doses')->where('id', $id)->delete();
        /** @var User $user */
        $user = auth()->guard('web')->user();
        $this->auditLogger->write($user, 'delete', 'pep_doses', $id, (array) $dose, null, $request);

        return ApiResponse::success(['deleted' => true]);
    }

    private function baseQuery(): Builder
    {
        return DB::table('animal_bite_cases as b')
            ->join('patients as p', 'p.id', '=', 'b.patient_id')
            ->join('puroks as pk', 'pk.id', '=', 'b.purok_id')
            ->leftJoin('users as u', 'u.id', '=', 'b.referred_by_user_id')
            ->select([
                'b.*',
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
    }

    private function findRecord(int $id): ?object
    {
        $record = $this->baseQuery()->where('b.id', $id)->whereNull('b.deleted_at')->first();
        if (! $record) {
            return null;
        }
        $record->referred_by_name = $record->ref_first
            ? trim($record->ref_first.' '.($record->ref_mi ? $record->ref_mi.'. ' : '').$record->ref_last)
            : null;
        unset($record->ref_first, $record->ref_mi, $record->ref_last);

        return $record;
    }

    private function findPresented(int $id): array
    {
        $record = $this->findRecord($id);

        return $record ? $this->decorate($record) : [];
    }

    private function decorateMany(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $doses = $this->doseRows(array_map(static fn (object $row): int => (int) $row->id, $rows));

        return array_map(function (object $row) use ($doses): array {
            $row->referred_by_name = $row->ref_first
                ? trim($row->ref_first.' '.($row->ref_mi ? $row->ref_mi.'. ' : '').$row->ref_last)
                : null;
            unset($row->ref_first, $row->ref_mi, $row->ref_last);

            return $this->decorate($row, $doses[(int) $row->id] ?? []);
        }, $rows);
    }

    private function decorate(object $record, ?array $doses = null): array
    {
        $doses ??= $this->doseRows([(int) $record->id])[(int) $record->id] ?? [];
        $administeredCount = count(array_filter($doses, static fn (array $dose): bool => $dose['administered_date'] !== null));
        $today = now()->toDateString();
        $status = 'pending follow-up';
        if (in_array($record->case_status, ['Complete', 'Completed'], true) || $administeredCount >= 4) {
            $status = 'completed';
        } elseif ($record->next_pep_date !== null && $record->next_pep_date < $today) {
            $status = 'overdue follow-up';
        } elseif ($record->next_pep_date === $today) {
            $status = 'due follow-up';
        }
        $data = (array) $record;
        $data['doses'] = array_column($doses, 'dose_code');
        $data['pep_doses'] = $doses;
        $data['pep_follow_up_status'] = $status;

        return $data;
    }

    private function doseRows(array $ids): array
    {
        $rows = DB::table('pep_doses')->whereIn('animal_bite_id', $ids)
            ->orderByRaw("CASE dose_code WHEN 'D0' THEN 0 WHEN 'D3' THEN 1 WHEN 'D7' THEN 2 WHEN 'D28' THEN 3 ELSE 4 END")
            ->get();
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row->animal_bite_id][] = (array) $row;
        }

        return $grouped;
    }

    private function findDose(int $id): ?object
    {
        return DB::table('pep_doses as pd')
            ->join('animal_bite_cases as b', 'b.id', '=', 'pd.animal_bite_id')
            ->where('pd.id', $id)
            ->whereNull('b.deleted_at')
            ->first(['pd.*', 'b.purok_id']);
    }

    private function assertScope(object $record): ?JsonResponse
    {
        /** @var User $user */
        $user = auth()->guard('web')->user();
        if (! $this->purokAccess->contains($user, (int) $record->purok_id)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this health record.', 403);
        }

        return null;
    }

    private function validateCase(array $data, bool $creating): ?JsonResponse
    {
        $rules = [
            'name' => ['sometimes', 'required', 'string', 'max:191'],
            'full_name' => ['sometimes', 'required', 'string', 'max:191'],
            'sex' => ['sometimes', 'in:Male,Female,Unknown'],
            'birth_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'birthDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'bite_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'biteDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'next_pep_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'nextPepDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'age_years' => ['sometimes', 'nullable', 'integer', 'between:0,150'],
            'age' => ['sometimes', 'nullable', 'integer', 'between:0,150'],
            'animal_type' => ['sometimes', 'nullable', 'string', 'max:40'],
            'animal' => ['sometimes', 'nullable', 'string', 'max:40'],
            'animal_status' => ['sometimes', 'nullable', 'string', 'max:40'],
            'animalStatus' => ['sometimes', 'nullable', 'string', 'max:40'],
            'animal_vaccinated' => ['sometimes', 'boolean'],
            'animalVaccinated' => ['sometimes', 'boolean'],
            'exposure_category' => ['sometimes', 'nullable', 'string', 'max:40'],
            'category' => ['sometimes', 'nullable', 'string', 'max:40'],
            'wound_care' => ['sometimes', 'nullable', 'string', 'max:255'],
            'woundCare' => ['sometimes', 'nullable', 'string', 'max:255'],
            'rig_administered' => ['sometimes', 'boolean'],
            'rig' => ['sometimes', 'boolean'],
            'case_status' => ['sometimes', 'in:Referred,Due,On-going,Complete'],
            'pepStatus' => ['sometimes', 'in:Referred,Due,On-going,Complete'],
            'referred_to' => ['sometimes', 'nullable', 'string', 'max:255'],
            'referredTo' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reason_for_referral' => ['sometimes', 'nullable', 'string', 'max:255'],
            'reasonForReferral' => ['sometimes', 'nullable', 'string', 'max:255'],
            'doses' => ['sometimes', 'array'],
        ];
        if ($creating) {
            $rules['name'] = ['required_without:full_name', 'string', 'max:191'];
            $rules['full_name'] = ['required_without:name', 'string', 'max:191'];
        }
        $validator = Validator::make($data, $rules);
        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        return array_key_exists('doses', $data) ? $this->validateDoses($data['doses']) : null;
    }

    private function validateDoses(mixed $doses): ?JsonResponse
    {
        if (! is_array($doses)) {
            return ApiResponse::validation(['doses' => ['Doses must be an array.']]);
        }
        foreach ($doses as $index => $dose) {
            if (is_string($dose)) {
                if (! in_array($dose, ['D0', 'D3', 'D7', 'D28'], true)) {
                    return ApiResponse::validation(["doses.$index" => ['Dose must be one of D0, D3, D7, or D28.']]);
                }

                continue;
            }
            if (! is_array($dose) || ! in_array($dose['dose_code'] ?? $dose['code'] ?? null, ['D0', 'D3', 'D7', 'D28'], true)) {
                return ApiResponse::validation(["doses.$index.dose_code" => ['Dose must be one of D0, D3, D7, or D28.']]);
            }
            $date = $dose['administered_date'] ?? $dose['date'] ?? null;
            if ($date !== null && $date !== '' && ! $this->records->isDate($date)) {
                return ApiResponse::validation(["doses.$index.administered_date" => ['Must be a valid date (YYYY-MM-DD).']]);
            }
        }

        return null;
    }

    private function validateSingleDose(array $data, bool $creating = true): ?JsonResponse
    {
        $validator = Validator::make($data, [
            'dose_code' => [$creating ? 'required_without:code' : 'sometimes', 'in:D0,D3,D7,D28'],
            'code' => [$creating ? 'required_without:dose_code' : 'sometimes', 'in:D0,D3,D7,D28'],
            'administered_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        return $validator->fails() ? ApiResponse::validation($validator->errors()->messages()) : null;
    }

    private function syncDoses(int $biteId, array $doses, User $user): void
    {
        foreach ($doses as $dose) {
            $code = is_array($dose) ? ($dose['dose_code'] ?? $dose['code']) : $dose;
            $existing = DB::table('pep_doses')
                ->where('animal_bite_id', $biteId)
                ->where('dose_code', $code)
                ->first();
            if (is_string($dose) && $existing) {
                continue;
            }
            $date = is_array($dose) ? ($dose['administered_date'] ?? $dose['date'] ?? null) : null;
            DB::table('pep_doses')->updateOrInsert(
                ['animal_bite_id' => $biteId, 'dose_code' => $code],
                [
                    'administered_date' => $date ?: null,
                    'administered_by' => $date ? $user->id : null,
                    'created_at' => $existing->created_at ?? now(),
                ],
            );
        }
    }

    private function resolveReferrer(array $data): ?int
    {
        $id = (int) ($data['referred_by_user_id'] ?? 0);
        if ($id > 0) {
            return DB::table('users')->where('id', $id)->whereNull('deleted_at')->exists() ? $id : null;
        }
        $name = trim((string) ($data['referredBy'] ?? $data['referred_by'] ?? ''));
        if ($name === '') {
            return null;
        }
        foreach (DB::table('users')->whereNull('deleted_at')->get(['id', 'first_name', 'middle_initial', 'last_name']) as $row) {
            $fullName = trim($row->first_name.' '.($row->middle_initial ? $row->middle_initial.'. ' : '').$row->last_name);
            if ($fullName === $name) {
                return (int) $row->id;
            }
        }

        return null;
    }

    private function booleanValue(mixed $value): int
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    }
}
