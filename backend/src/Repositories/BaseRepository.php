<?php
declare(strict_types=1);

namespace EBH\Repositories;

use PDO;
use Database;
use Rbac;
use Response;
use Validator;

/**
 * Shared helpers for resource repositories.
 */
abstract class BaseRepository
{
    protected PDO $pdo;

    public function __construct()
    {
        $this->pdo = Database::pdo();
    }

    /** @return array{0:int,1:int,2:int} page, per_page, offset */
    protected function pagination(array $q): array
    {
        $page = max(1, (int) ($q['page'] ?? 1));
        $perPage = (int) ($q['per_page'] ?? 50);
        $perPage = max(1, min(200, $perPage));
        return [$page, $perPage, ($page - 1) * $perPage];
    }

    protected function val(array $data, array $keys, mixed $default = null): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== '') {
                return $data[$key];
            }
        }
        return $default;
    }

    protected function nullableDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $d = \DateTime::createFromFormat('Y-m-d', (string) $value);
        return ($d && $d->format('Y-m-d') === (string) $value) ? (string) $value : null;
    }

    protected function dateRange(array $q): array
    {
        $period = (string) ($q['period'] ?? 'all');
        $start = null;
        $end = null;

        if ($period === 'current_month') {
            $start = date('Y-m-01');
            $end = date('Y-m-t');
        } elseif ($period === 'previous_month') {
            $start = date('Y-m-01', strtotime('first day of previous month'));
            $end = date('Y-m-t', strtotime('last day of previous month'));
        } elseif ($period === 'current_quarter') {
            $month = ((int) date('n') - 1) - ((int) date('n') - 1) % 3 + 1;
            $start = date('Y-' . str_pad((string) $month, 2, '0', STR_PAD_LEFT) . '-01');
            $end = date('Y-m-d', strtotime($start . ' +3 months -1 day'));
        } elseif ($period === 'current_year') {
            $start = date('Y-01-01');
            $end = date('Y-12-31');
        } elseif ($period === 'custom') {
            $start = $this->nullableDate($q['start_date'] ?? null);
            $end = $this->nullableDate($q['end_date'] ?? null);
            if ($start === null || $end === null) {
                Response::validation(['date_range' => 'Both start and end dates must be valid dates for a custom range.']);
            }
            if ($start > $end) {
                Response::validation(['date_range' => 'Start date must not be after end date.']);
            }
        }

        return [$start, $end];
    }

    protected function dateRangePredicate(string $column, ?string $start, ?string $end): array
    {
        if ($start === null || $end === null) {
            return ['', []];
        }

        return ["$column BETWEEN ? AND ?", [$start, $end]];
    }

    protected function requireValidDate(array $data, array $keys, string $field): void
    {
        $value = $this->val($data, $keys);
        if ($value !== null && $value !== '' && $this->nullableDate($value) === null) {
            Response::validation([$field => 'Must be a valid date (YYYY-MM-DD).']);
        }
    }

    protected function requireValidRange(array $data, array $keys, string $field, float $min, float $max): void
    {
        $value = $this->val($data, $keys);
        if ($value !== null && $value !== '' && (!is_numeric($value) || (float) $value < $min || (float) $value > $max)) {
            Response::validation([$field => "$field is out of range."]);
        }
    }

    protected function nullableNumber(mixed $value): mixed
    {
        return ($value === null || $value === '') ? null : $value;
    }

    protected function bool(mixed $value): int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        return in_array($value, [1, '1', 'true', 'on', 'yes'], true) ? 1 : 0;
    }

    protected function requirePurok(int $purokId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM puroks WHERE id = ? LIMIT 1');
        $stmt->execute([$purokId]);
        $purok = $stmt->fetch();
        if (!$purok) {
            Response::validation(['purok_id' => 'The selected purok does not exist.']);
        }
        return $purok;
    }

    protected function nextCode(string $prefix): string
    {
        $stmt = $this->pdo->prepare(
            "SELECT patient_code FROM patients WHERE patient_code LIKE ? ORDER BY patient_code DESC LIMIT 1"
        );
        $stmt->execute([$prefix . '%']);
        $last = $stmt->fetchColumn();
        $n = 1;
        if ($last && preg_match('/(\d+)$/', (string) $last, $m)) {
            $n = (int) $m[1] + 1;
        }
        do {
            $code = $prefix . str_pad((string) $n, 3, '0', STR_PAD_LEFT);
            $check = $this->pdo->prepare('SELECT COUNT(*) FROM patients WHERE patient_code = ?');
            $check->execute([$code]);
            $n++;
        } while ((int) $check->fetchColumn() > 0);
        return $code;
    }

    protected function createPatient(array $data, int $purokId, string $type): int
    {
        $code = (string) $this->val($data, ['patient_code', 'code'], '');
        if ($code === '') {
            $prefix = match ($type) {
                'Child' => 'POB-C-',
                'Mother' => 'POB-M-',
                'AnimalBite' => 'POB-AB-',
                'Referral' => 'POB-R-',
                default => 'POB-P-',
            };
            $code = $this->nextCode($prefix);
        }
        $fullName = trim((string) $this->val($data, ['full_name', 'name'], ''));
        if ($fullName === '') {
            Response::validation(['name' => 'Patient name is required.']);
        }
        $this->requireValidDate($data, ['birth_date', 'birthDate'], 'birth_date');
        $sex = (string) $this->val($data, ['sex'], 'Unknown');
        if (!in_array($sex, ['Male', 'Female', 'Unknown'], true)) {
            Response::validation(['sex' => 'Sex must be Male, Female, or Unknown.']);
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO patients (patient_code, full_name, sex, patient_type, birth_date, contact, address, purok_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $code,
            $fullName,
            $this->sex($sex),
            $type,
            $this->nullableDate($this->val($data, ['birth_date', 'birthDate'])),
            $this->val($data, ['contact']),
            $this->val($data, ['address']),
            $purokId,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    protected function updatePatient(int $patientId, array $data, ?int $purokId = null): void
    {
        $fields = [];
        $params = [];
        $map = [
            'full_name' => ['full_name', 'name'],
            'sex' => ['sex'],
            'birth_date' => ['birth_date', 'birthDate'],
            'contact' => ['contact'],
            'address' => ['address'],
        ];
        foreach ($map as $column => $keys) {
            $v = $this->val($data, $keys, '__missing__');
            if ($v !== '__missing__') {
                $fields[] = "$column = ?";
                $params[] = $column === 'birth_date' ? $this->nullableDate($v) : ($column === 'sex' ? $this->sex($v) : $v);
            }
        }
        if ($purokId !== null) {
            $fields[] = 'purok_id = ?';
            $params[] = $purokId;
        }
        if ($fields === []) {
            return;
        }
        $params[] = $patientId;
        $stmt = $this->pdo->prepare('UPDATE patients SET ' . implode(', ', $fields) . ' WHERE id = ?');
        $stmt->execute($params);
    }

    protected function sex(mixed $value): string
    {
        return in_array($value, ['Male', 'Female'], true) ? $value : 'Unknown';
    }

    protected function findPatient(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM patients WHERE id = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    protected function findGuardianByName(string $name): ?int
    {
        $stmt = $this->pdo->prepare(
            "SELECT id FROM patients WHERE full_name = ? AND patient_type = 'Mother' AND deleted_at IS NULL LIMIT 1"
        );
        $stmt->execute([$name]);
        $id = $stmt->fetchColumn();
        return $id ? (int) $id : null;
    }

    protected function purokIdFromPayload(array $data, array $user): int
    {
        $purokId = (int) $this->val($data, ['purok_id'], 0);
        if ($purokId === 0) {
            $key = (string) $this->val($data, ['purokKey', 'purok_key'], '');
            if ($key !== '') {
                $stmt = $this->pdo->prepare('SELECT id FROM puroks WHERE purok_key = ? LIMIT 1');
                $stmt->execute([$key]);
                $purokId = (int) ($stmt->fetchColumn() ?: 0);
            }
        }
        if ($purokId === 0) {
            Response::validation(['purok_id' => 'A purok is required.']);
        }
        $this->requirePurok($purokId);
        Rbac::assertPurok($user, $purokId);
        return $purokId;
    }

    protected function assertScoped(array $user, int $purokId): void
    {
        Rbac::assertPurok($user, $purokId);
    }

    protected function meta(int $total, int $page, int $perPage): array
    {
        return ['page' => $page, 'per_page' => $perPage, 'total' => $total];
    }

    protected function deleted(): never
    {
        Response::notFound();
    }
}
