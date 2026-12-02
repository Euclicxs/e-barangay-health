<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class HealthRecordSupport
{
    public function __construct(private readonly PurokAccess $purokAccess) {}

    public function resolvePurokId(array $data, User $user): int|JsonResponse
    {
        $purokId = filter_var($data['purok_id'] ?? null, FILTER_VALIDATE_INT);
        if (! $purokId && ! empty($data['purokKey'] ?? $data['purok_key'] ?? null)) {
            $purokId = DB::table('puroks')
                ->where('purok_key', $data['purokKey'] ?? $data['purok_key'])
                ->value('id');
        }

        if (! $purokId || ! DB::table('puroks')->where('id', $purokId)->exists()) {
            return ApiResponse::validation(['purok_id' => ['A valid Purok is required.']]);
        }
        if (! $this->purokAccess->contains($user, (int) $purokId)) {
            return ApiResponse::error('FORBIDDEN', 'You do not have access to this Purok.', 403);
        }

        return (int) $purokId;
    }

    public function createPatient(array $data, int $purokId, string $type): int|JsonResponse
    {
        $nameValue = $data['full_name'] ?? $data['name'] ?? null;
        if (! is_string($nameValue) || trim($nameValue) === '' || mb_strlen(trim($nameValue)) > 191) {
            return ApiResponse::validation(['name' => ['Patient name is required and must be at most 191 characters.']]);
        }
        $name = trim($nameValue);

        $birthDate = $data['birth_date'] ?? $data['birthDate'] ?? null;
        if ($birthDate !== null && $birthDate !== '' && ! $this->isDate($birthDate)) {
            return ApiResponse::validation(['birth_date' => ['Must be a valid date (YYYY-MM-DD).']]);
        }

        $sexValue = $data['sex'] ?? 'Unknown';
        $sex = is_string($sexValue) ? $sexValue : '';
        if (! in_array($sex, ['Male', 'Female', 'Unknown'], true)) {
            return ApiResponse::validation(['sex' => ['Sex must be Male, Female, or Unknown.']]);
        }

        foreach (['contact' => 30, 'address' => 255] as $field => $maxLength) {
            $value = $data[$field] ?? null;
            if ($value !== null && (! is_string($value) || mb_strlen($value) > $maxLength)) {
                return ApiResponse::validation([$field => ["Must be text no longer than $maxLength characters."]]);
            }
        }

        $codeValue = $data['patient_code'] ?? $data['code'] ?? '';
        if (! is_string($codeValue)) {
            return ApiResponse::validation(['patient_code' => ['Patient code must be text.']]);
        }
        $code = trim($codeValue);
        if (mb_strlen($code) > 32) {
            return ApiResponse::validation(['patient_code' => ['Patient code must be at most 32 characters.']]);
        }
        if ($code === '') {
            $prefix = match ($type) {
                'Child' => 'POB-C-',
                'Mother' => 'POB-M-',
                'AnimalBite' => 'POB-AB-',
                'Referral' => 'POB-R-',
                default => 'POB-P-',
            };
            $code = $this->nextPatientCode($prefix);
        }
        if (DB::table('patients')->where('patient_code', $code)->exists()) {
            return ApiResponse::error('DUPLICATE', 'A patient with this code already exists.', 409);
        }

        $now = now();

        return (int) DB::table('patients')->insertGetId([
            'patient_code' => $code,
            'full_name' => $name,
            'sex' => $sex,
            'patient_type' => $type,
            'birth_date' => $birthDate ?: null,
            'contact' => $data['contact'] ?? null,
            'address' => $data['address'] ?? null,
            'purok_id' => $purokId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function updatePatient(int $patientId, array $data, ?int $purokId = null): ?JsonResponse
    {
        $changes = [];
        $aliases = [
            'full_name' => ['full_name', 'name'],
            'sex' => ['sex'],
            'birth_date' => ['birth_date', 'birthDate'],
            'contact' => ['contact'],
            'address' => ['address'],
        ];

        foreach ($aliases as $column => $keys) {
            foreach ($keys as $key) {
                if (! array_key_exists($key, $data)) {
                    continue;
                }

                $value = $data[$key];
                if ($column === 'full_name') {
                    if (! is_string($value) || trim($value) === '' || mb_strlen(trim($value)) > 191) {
                        return ApiResponse::validation(['name' => ['Patient name is required and must be at most 191 characters.']]);
                    }
                }
                if ($column === 'sex' && ! in_array($value, ['Male', 'Female', 'Unknown'], true)) {
                    return ApiResponse::validation(['sex' => ['Sex must be Male, Female, or Unknown.']]);
                }
                if ($column === 'birth_date' && $value !== null && $value !== '' && ! $this->isDate($value)) {
                    return ApiResponse::validation(['birth_date' => ['Must be a valid date (YYYY-MM-DD).']]);
                }
                if (
                    in_array($column, ['contact', 'address'], true)
                    && $value !== null
                    && (! is_string($value) || mb_strlen($value) > ($column === 'contact' ? 30 : 255))
                ) {
                    $maxLength = $column === 'contact' ? 30 : 255;

                    return ApiResponse::validation([$column => ["Must be text no longer than $maxLength characters."]]);
                }

                $changes[$column] = $column === 'full_name' ? trim($value) : ($value ?: null);
                break;
            }
        }

        if ($purokId !== null) {
            $changes['purok_id'] = $purokId;
        }
        if ($changes !== []) {
            $changes['updated_at'] = now();
            DB::table('patients')->where('id', $patientId)->update($changes);
        }

        return null;
    }

    public function isDate(mixed $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $date = \DateTime::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value;
    }

    public function pagination(array $query): array
    {
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, min(200, (int) ($query['per_page'] ?? 50)));

        return [$page, $perPage, ($page - 1) * $perPage];
    }

    public function patient(int $id): ?object
    {
        return DB::table('patients')->where('id', $id)->whereNull('deleted_at')->first();
    }

    private function nextPatientCode(string $prefix): string
    {
        $lastCode = DB::table('patients')
            ->where('patient_code', 'like', $prefix.'%')
            ->orderByDesc('patient_code')
            ->value('patient_code');
        $number = 1;
        if ($lastCode && preg_match('/(\d+)$/', (string) $lastCode, $matches)) {
            $number = (int) $matches[1] + 1;
        }

        do {
            $code = $prefix.str_pad((string) $number++, 3, '0', STR_PAD_LEFT);
        } while (DB::table('patients')->where('patient_code', $code)->exists());

        return $code;
    }
}
