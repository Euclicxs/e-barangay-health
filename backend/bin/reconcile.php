<?php
declare(strict_types=1);

/**
 * Verifies seeded row counts against the locked Phase 1 targets.
 * Exit code 0 = all pass, 1 = mismatch.
 *
 * Usage: C:\xampp\php\php.exe backend\bin\reconcile.php
 */

require dirname(__DIR__) . '/src/bootstrap.php';

$expected = [
    'puroks' => 14,
    'households' => 91,
    'users' => 9,
    'bhw_puroks' => 14,
    'patients' => 92,
    'children' => 35,
    'maternal_records' => 35,
    'prenatal_visits' => 35,
    'bp_records' => 35,
    'immunization_records' => 194,
    'animal_bite_cases' => 12,
    'pep_doses' => 28,
    'referrals' => 10,
];

$pdo = Database::pdo();
$actual = [];
$actual['puroks'] = (int) $pdo->query('SELECT COUNT(*) FROM puroks')->fetchColumn();
$actual['households'] = (int) $pdo->query('SELECT COALESCE(SUM(households),0) FROM puroks')->fetchColumn();
$actual['users'] = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$actual['bhw_puroks'] = (int) $pdo->query('SELECT COUNT(*) FROM bhw_puroks')->fetchColumn();
$actual['patients'] = (int) $pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn();
$actual['children'] = (int) $pdo->query('SELECT COUNT(*) FROM children')->fetchColumn();
$actual['maternal_records'] = (int) $pdo->query('SELECT COUNT(*) FROM maternal_records')->fetchColumn();
$actual['prenatal_visits'] = (int) $pdo->query('SELECT COUNT(*) FROM prenatal_visits')->fetchColumn();
$actual['bp_records'] = (int) $pdo->query('SELECT COUNT(*) FROM bp_records')->fetchColumn();
$actual['immunization_records'] = (int) $pdo->query('SELECT COUNT(*) FROM immunization_records')->fetchColumn();
$actual['animal_bite_cases'] = (int) $pdo->query('SELECT COUNT(*) FROM animal_bite_cases')->fetchColumn();
$actual['pep_doses'] = (int) $pdo->query('SELECT COUNT(*) FROM pep_doses')->fetchColumn();
$actual['referrals'] = (int) $pdo->query('SELECT COUNT(*) FROM referrals')->fetchColumn();

$failed = false;
printf("%-24s %8s %8s %s\n", 'table/metric', 'expected', 'actual', 'result');
foreach ($expected as $key => $want) {
    $got = $actual[$key];
    $ok = $got === $want;
    $failed = $failed || !$ok;
    printf("%-24s %8d %8d %s\n", $key, $want, $got, $ok ? 'PASS' : 'FAIL');
}

// Data-quality flags that must be preserved and reported (not silently fixed).
$guardianLinks = (int) $pdo->query('SELECT COUNT(*) FROM children WHERE guardian_patient_id IS NOT NULL')->fetchColumn();
$guardianMismatch = (int) $pdo->query(
    'SELECT COUNT(*) FROM children c
     JOIN patients cp ON cp.id = c.patient_id
     JOIN patients gp ON gp.id = c.guardian_patient_id
     WHERE c.purok_id <> gp.purok_id'
)->fetchColumn();
$emptyReferredTo = (int) $pdo->query(
    "SELECT COUNT(*) FROM animal_bite_cases WHERE referred_to IS NULL OR referred_to = ''"
)->fetchColumn();

echo "\nData-quality flags (preserved, reported):\n";
echo "  guardian links:                 $guardianLinks\n";
echo "  child/guardian purok mismatch:  $guardianMismatch\n";
echo "  bites with empty referred_to:   $emptyReferredTo\n";

exit($failed ? 1 : 0);
