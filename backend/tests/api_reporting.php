<?php
declare(strict_types=1);

require __DIR__ . '/ApiClient.php';

$t = new TestRunner();
$base = testBase();

$anon = new ApiClient($base);
[$status] = $anon->request('GET', '/reports/patients');
$t->check('reports require authentication', $status === 401, "status=$status");

$bhw = new ApiClient($base);
$bhw->login('bhw001', bhwPasswords('bhw001', 'prelin'));
$bhw->ensureReady('Bhw001@12345');

$types = [
    'patients', 'maternal', 'immunization', 'blood-pressure',
    'animal-bites', 'referrals', 'puroks', 'follow-ups', 'bhw-workload',
];
foreach ($types as $type) {
    [$status, $body] = $bhw->request('GET', '/reports/' . $type);
    $t->check("$type report uses real database rows", $status === 200
        && isset($body['data']['title'])
        && isset($body['data']['columns'])
        && isset($body['data']['rows']), "status=$status");
}

$analyticsWorkload = $bhw->request('GET', '/analytics/bhw-workload');
$reportWorkload = $bhw->request('GET', '/reports/bhw-workload');
$analyticsScores = [];
foreach ($analyticsWorkload[1]['data']['workload'] ?? [] as $row) {
    $name = strtolower((string) preg_replace('/[^a-z0-9]/i', '', (string) $row['name']));
    $analyticsScores[$name] = (int) $row['workload_score'];
}
$reportScores = [];
foreach ($reportWorkload[1]['data']['rows'] ?? [] as $row) {
    $name = strtolower((string) preg_replace('/[^a-z0-9]/i', '', (string) $row['bhw_name']));
    $reportScores[$name] = (int) $row['workload_score'];
}
$workloadConsistent = $analyticsWorkload[0] === 200 && $reportWorkload[0] === 200;
$matchedWorkloadRows = 0;
foreach ($analyticsScores as $name => $score) {
    if (array_key_exists($name, $reportScores)) {
        $matchedWorkloadRows++;
        if ($reportScores[$name] !== $score) {
            $workloadConsistent = false;
        }
    }
}
$t->check('analytics and report use the same scoped workload score', $workloadConsistent && $matchedWorkloadRows > 0);

[$purokStatus, $puroks] = $bhw->request('GET', '/puroks');
$purokId = (int) ($puroks['data'][0]['id'] ?? 0);
if ($purokStatus === 200 && $purokId > 0) {
    [$createStatus, $createdPatient] = $bhw->request('POST', '/patients', [
        'name' => 'Report date filter test ' . random_int(1000, 9999),
        'purok_id' => $purokId,
        'sex' => 'Unknown',
        'type' => 'General',
    ], true);
    $patientId = (int) ($createdPatient['data']['id'] ?? 0);
    $patientCode = (string) ($createdPatient['data']['patient_code'] ?? '');
    $createdDate = substr((string) ($createdPatient['data']['created_at'] ?? ''), 0, 10);
    $t->check('date-filter test patient is created', $createStatus === 201 && $patientId > 0
        && $patientCode !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $createdDate) === 1,
        "status=$createStatus");

    if ($patientId > 0 && $createdDate !== '') {
        $rangeQuery = http_build_query([
            'period' => 'custom',
            'purok_id' => $purokId,
            'start_date' => $createdDate,
            'end_date' => $createdDate,
        ]);
        [$status, $report] = $bhw->request('GET', '/reports/patients?' . $rangeQuery);
        $reportHasPatient = false;
        foreach ($report['data']['rows'] ?? [] as $row) {
            if (($row['patient_code'] ?? '') === $patientCode) $reportHasPatient = true;
        }
        $t->check('patient report includes records inside the selected event-date range',
            $status === 200 && $reportHasPatient, "status=$status");

        [$status, $overview] = $bhw->request(
            'GET',
            '/analytics/overview?' . http_build_query([
                'period' => 'custom',
                'purok_id' => $purokId,
                'start_date' => '2999-01-01',
                'end_date' => '2999-01-31',
            ])
        );
        $t->check('analytics overview applies the selected event-date range',
            $status === 200 && (int) ($overview['data']['totals']['patients'] ?? -1) === 0,
            "status=$status");

        [$status] = $bhw->request('GET', '/reports/patients?period=custom&start_date=' . $createdDate);
        $t->check('custom report range requires both dates', $status === 422, "status=$status");

        [$deleteStatus] = $bhw->request('DELETE', '/patients/' . $patientId, null, true);
        $t->check('date-filter test patient is cleaned up', $deleteStatus === 200, "status=$deleteStatus");
    }
}

[$status] = $bhw->request('GET', '/audit-logs');
$t->check('BHW cannot read audit trail', $status === 403, "status=$status");

$admin = new ApiClient($base);
$admin->login('admin', adminPasswords());
$admin->ensureReady('Admin@12345');

[$status, $audit] = $admin->request('GET', '/audit-logs?per_page=100');
$rows = $audit['data'] ?? [];
$t->check('admin reads real audit rows', $status === 200 && count($rows) > 0, "status=$status");
$hasRole = false;
foreach ($rows as $row) {
    if (!empty($row['actor_role']) && array_key_exists('record_identifier', $row)) {
        $hasRole = true;
        break;
    }
}
$t->check('audit rows include actor role and record context', $hasRole);

[$status, $filtered] = $admin->request('GET', '/audit-logs?action=login&role=admin');
$t->check('audit supports action and role filters', $status === 200);

$t->finish('api_reporting');
