<?php
declare(strict_types=1);

/**
 * Seeds MariaDB from the exported legacy health-record fixture.
 * Seeding is allowed only when all application tables are empty.
 *
 * Set EBH_INITIAL_ADMIN_PASSWORD to a strong one-time password before running.
 */

require dirname(__DIR__) . '/src/bootstrap.php';

$dataDir = dirname(__DIR__) . '/data';
$fixtureFile = $dataDir . '/purok_data.json';

if (!is_file($fixtureFile)) {
    fwrite(STDERR, "Missing health-record fixture. Run: node scripts/export-fixture.js\n");
    exit(1);
}

$fixture = json_decode(file_get_contents($fixtureFile), true);
$puroks = $fixture['puroks'] ?? [];
$fallbackPuroks = [
    'panaghiusa' => ['name' => 'Panaghiusa', 'households' => 0],
    'mauswagon' => ['name' => 'Mauswagon', 'households' => 0],
    'countryhomes' => ['name' => 'Country Homes', 'households' => 0],
    'sanisidro' => ['name' => 'San Isido', 'households' => 0],
    'santonino' => ['name' => 'Santo Niño', 'households' => 0],
    'tahimik' => ['name' => 'Tahimik', 'households' => 0],
    'bayanihan' => ['name' => 'Bayanihan', 'households' => 0],
    'pagasa' => ['name' => 'Pag-Asa', 'households' => 0],
    'pagibig' => ['name' => 'Pag-Ibig', 'households' => 0],
    'acacia' => ['name' => 'Acacia', 'households' => 0],
    'pobmatanao' => ['name' => 'Pob Matanao', 'households' => 0],
    'malinawon' => ['name' => 'Maliwanon', 'households' => 0],
    'mahayahay' => ['name' => 'Mahayahay', 'households' => 0],
    'santoninovillage' => ['name' => 'Santo Niño Village', 'households' => 0],
    'sampaguita' => ['name' => 'Sampaguita', 'households' => 0],
];
if ($puroks === []) {
    $puroks = $fallbackPuroks;
}

$pdo = Database::pdo();

$tables = [
    'pep_doses', 'immunization_records', 'prenatal_visits', 'bp_records',
    'follow_up_records',
    'children', 'maternal_records', 'animal_bite_cases', 'referrals', 'patients',
    'bhw_puroks', 'user_sessions', 'login_attempts', 'audit_logs', 'users', 'puroks',
];
$adminPassword = getenv('EBH_INITIAL_ADMIN_PASSWORD');
if ($adminPassword === false || strlen($adminPassword) < 12) {
    fwrite(STDERR, "Set EBH_INITIAL_ADMIN_PASSWORD to a one-time password with at least 12 characters.\n");
    exit(1);
}
$adminUsername = getenv('EBH_INITIAL_ADMIN_USERNAME') ?: 'admin';
if (!preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $adminUsername)) {
    fwrite(STDERR, "EBH_INITIAL_ADMIN_USERNAME must be 3-64 letters, numbers, dots, underscores, or hyphens.\n");
    exit(1);
}

$pdo->beginTransaction();

try {
    foreach ($tables as $table) {
        $count = (int) $pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
        if ($count > 0) {
            throw new RuntimeException(
                "Refusing to seed a non-empty database. No data was changed. Existing rows found in `$table`."
            );
        }
    }

    // ---- Puroks -----------------------------------------------------------
    $purokIds = [];
    $insPurok = $pdo->prepare(
        'INSERT INTO puroks (purok_key, name, households, status) VALUES (?, ?, ?, ?)'
    );
    foreach ($puroks as $key => $purok) {
        $insPurok->execute([$key, $purok['name'], (int) ($purok['households'] ?? 0), 'active']);
        $purokIds[$key] = (int) $pdo->lastInsertId();
    }

    // ---- Users ------------------------------------------------------------
    $insUser = $pdo->prepare(
        'INSERT INTO users (username, password_hash, role, first_name, middle_initial, last_name,
                            contact, dob, status, must_change_password)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insUser->execute([
        $adminUsername,
        password_hash($adminPassword, PASSWORD_ARGON2ID),
        'admin',
        'System',
        null,
        'Administrator',
        null,
        null,
        'active',
        0,
    ]);
    $adminId = (int) $pdo->lastInsertId();

    $userIdsByName = [];

    // ---- Patient + clinical records --------------------------------------
    $insPatient = $pdo->prepare(
        'INSERT INTO patients (patient_code, full_name, sex, patient_type, birth_date, contact, address, purok_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insChild = $pdo->prepare(
        'INSERT INTO children (patient_id, guardian_patient_id, purok_id, birth_date, sex, address, contact,
                               last_visit_date, next_visit_date, weight_kg, height_cm, temperature_c,
                               respiratory_rate, muac_cm, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insImmunization = $pdo->prepare(
        'INSERT INTO immunization_records (child_id, vaccine, dose, scheduled_date, administered_date, status, created_by)
         VALUES (?, ?, 1, ?, ?, ?, ?)'
    );
    $insMaternal = $pdo->prepare(
        'INSERT INTO maternal_records (patient_id, maternal_code, purok_id, last_visit_date, next_visit_date,
                                       weight_kg, status, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insPrenatal = $pdo->prepare(
        'INSERT INTO prenatal_visits (maternal_record_id, visit_date, weight_kg, bp_systolic, bp_diastolic,
                                      pulse_rate, temperature_c, tt_dose, iron, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insBp = $pdo->prepare(
        'INSERT INTO bp_records (patient_id, maternal_record_id, reading_date, systolic, diastolic, pulse, measured_by)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $insBite = $pdo->prepare(
        'INSERT INTO animal_bite_cases (patient_id, purok_id, bite_date, age_years, animal_type, animal_status,
                                        animal_vaccinated, exposure_category, wound_care, rig_administered,
                                        next_pep_date, case_status, referred_to, reason_for_referral,
                                        referred_by_user_id, created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $insPep = $pdo->prepare(
        'INSERT INTO pep_doses (animal_bite_id, dose_code, administered_date, administered_by)
         VALUES (?, ?, ?, ?)'
    );
    $insReferral = $pdo->prepare(
        'INSERT INTO referrals (patient_id, purok_id, animal_bite_id, referral_code, qr_token, patient_type, refer_date, facility, reason,
                                referral_status, received_date, completed_date, referred_by_user_id,
                                created_by, updated_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    // Pass 1: create every patient and remember codes/names.
    $motherIdByName = [];
    $patientByCode = [];
    foreach ($puroks as $purokKey => $purok) {
        $purokId = $purokIds[$purokKey];
        foreach ($purok['records'] ?? [] as $rec) {
            $type = $rec['type'];
            $sex = $rec['sex'] ?? ($type === 'Mother' ? 'Female' : 'Unknown');
            $insPatient->execute([
                $rec['code'],
                $rec['name'],
                $sex,
                $type,
                $rec['birthDate'] ?? null,
                $rec['contact'] ?? null,
                $rec['address'] ?? null,
                $purokId,
            ]);
            $pid = (int) $pdo->lastInsertId();
            $patientByCode[$rec['code']] = $pid;
            if ($type === 'Mother') {
                $motherIdByName[$rec['name']] = $pid;
            }
        }
    }

    $guardianLinks = 0;
    $purokMismatches = 0;

    // Pass 2: insert the type-specific rows.
    foreach ($puroks as $purokKey => $purok) {
        $purokId = $purokIds[$purokKey];
        foreach ($purok['records'] ?? [] as $rec) {
            $type = $rec['type'];
            $pid = $patientByCode[$rec['code']];
            $createdBy = $userIdsByName[$rec['referredBy'] ?? ''] ?? $adminId;

            if ($type === 'Child') {
                $guardianId = $motherIdByName[$rec['motherGuardian'] ?? ''] ?? null;
                if ($guardianId !== null) {
                    $guardianLinks++;
                    // Preserve (and report) legacy child/guardian purok mismatches.
                    $gStmt = $pdo->prepare('SELECT purok_id FROM patients WHERE id = ?');
                    $gStmt->execute([$guardianId]);
                    if ((int) $gStmt->fetchColumn() !== $purokId) {
                        $purokMismatches++;
                    }
                }
                $insChild->execute([
                    $pid,
                    $guardianId,
                    $purokId,
                    $rec['birthDate'] ?? null,
                    $rec['sex'] ?? 'Unknown',
                    $rec['address'] ?? null,
                    $rec['contact'] ?? null,
                    $rec['lastVisitDate'] ?? null,
                    $rec['nextVisitDate'] ?? null,
                    $rec['weight'] ?? null,
                    $rec['height'] ?? null,
                    $rec['temp'] ?? null,
                    $rec['rr'] ?? null,
                    $rec['muac'] ?? null,
                    $createdBy,
                    $createdBy,
                ]);
                $childId = (int) $pdo->lastInsertId();
                foreach ($rec['vaccines'] ?? [] as $vaccine) {
                    $insImmunization->execute([
                        $childId,
                        $vaccine,
                        $rec['lastVisitDate'] ?? null,
                        $rec['lastVisitDate'] ?? null,
                        'administered',
                        $createdBy,
                    ]);
                }
            } elseif ($type === 'Mother') {
                $insMaternal->execute([
                    $pid,
                    $rec['code'],
                    $purokId,
                    $rec['lastVisitDate'] ?? null,
                    $rec['nextVisitDate'] ?? null,
                    $rec['weight'] ?? null,
                    computeStatus($rec['nextVisitDate'] ?? null, $rec['lastVisitDate'] ?? null),
                    $createdBy,
                    $createdBy,
                ]);
                $maternalId = (int) $pdo->lastInsertId();

                [$sys, $dia] = parseBp($rec['bp'] ?? null);
                $insPrenatal->execute([
                    $maternalId,
                    $rec['lastVisitDate'] ?? null,
                    $rec['weight'] ?? null,
                    $sys,
                    $dia,
                    $rec['pr'] ?? null,
                    $rec['temp'] ?? null,
                    parseTtDose($rec['ttDose'] ?? null),
                    !empty($rec['iron']) ? 1 : 0,
                    $createdBy,
                ]);
                if ($sys !== null && $dia !== null) {
                    $insBp->execute([
                        $pid,
                        $maternalId,
                        $rec['lastVisitDate'] ?? null,
                        $sys,
                        $dia,
                        $rec['pr'] ?? null,
                        $createdBy,
                    ]);
                }
            } elseif ($type === 'AnimalBite') {
                $referredBy = $userIdsByName[$rec['referredBy'] ?? ''] ?? null;
                $insBite->execute([
                    $pid,
                    $purokId,
                    $rec['biteDate'] ?? null,
                    $rec['age'] ?? null,
                    $rec['animal'] ?? null,
                    $rec['animalStatus'] ?? null,
                    !empty($rec['animalVaccinated']) ? 1 : 0,
                    $rec['category'] ?? null,
                    $rec['woundCare'] ?? null,
                    !empty($rec['rig']) ? 1 : 0,
                    $rec['nextPepDate'] ?? null,
                    $rec['pepStatus'] ?? 'On-going',
                    $rec['referredTo'] ?? null,
                    $rec['reasonForReferral'] ?? null,
                    $referredBy,
                    $createdBy,
                    $createdBy,
                ]);
                $biteId = (int) $pdo->lastInsertId();
                foreach ($rec['doses'] ?? [] as $dose) {
                    $insPep->execute([$biteId, $dose, null, null]);
                }
            } elseif ($type === 'Referral') {
                $referredBy = $userIdsByName[$rec['referredBy'] ?? ''] ?? null;
                $insReferral->execute([
                    $pid,
                    $purokId,
                    null,
                    $rec['code'],
                    bin2hex(random_bytes(32)),
                    $rec['patientType'] ?? null,
                    $rec['referDate'] ?? null,
                    $rec['referredTo'] ?? null,
                    $rec['reason'] ?? null,
                    $rec['referralStatus'] ?? 'Pending',
                    null,
                    null,
                    $referredBy,
                    $createdBy,
                    $createdBy,
                ]);
            }
        }
    }

    $pdo->commit();

    echo "Seed complete.\n";
    echo "  puroks:        " . count($purokIds) . "\n";
    echo "  users:         1 (initial admin; create BHW accounts in the admin dashboard)\n";
    echo "  patients:      " . count($patientByCode) . "\n";
    echo "  guardian links: $guardianLinks (purok mismatches: $purokMismatches)\n";
} catch (Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, 'Seed failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

function parseBp(?string $bp): array
{
    if (!$bp || !preg_match('#^\s*(\d{2,3})\s*/\s*(\d{2,3})\s*$#', $bp, $m)) {
        return [null, null];
    }
    return [(int) $m[1], (int) $m[2]];
}

function parseTtDose(?string $tt): ?int
{
    if (!$tt) {
        return null;
    }
    return preg_match('/(\d+)/', $tt, $m) ? (int) $m[1] : null;
}

function computeStatus(?string $nextVisitDate, ?string $lastVisitDate): string
{
    $today = new DateTimeImmutable('today');
    if ($lastVisitDate && $nextVisitDate) {
        $next = new DateTimeImmutable($nextVisitDate);
        if ($next < $today) {
            return 'Overdue';
        }
        if ($next->format('Y-m') === $today->format('Y-m')) {
            return 'Due This Month';
        }
        return 'Completed';
    }
    if (!$nextVisitDate && $lastVisitDate) {
        return 'Completed';
    }
    return 'Due This Month';
}
