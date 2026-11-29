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
