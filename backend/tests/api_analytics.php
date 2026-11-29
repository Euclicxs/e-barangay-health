<?php
declare(strict_types=1);

require __DIR__ . '/ApiClient.php';

$t = new TestRunner();
$base = testBase();
$anon = new ApiClient($base);
[$status] = $anon->request('GET', '/analytics/overview');
$t->check('analytics requires authentication', $status === 401, "status=$status");

$bhw = new ApiClient($base);
$bhw->login('bhw001', bhwPasswords('bhw001', 'prelin'));
$bhw->ensureReady('Bhw001@12345');

[$status, $overview] = $bhw->request('GET', '/analytics/overview');
$t->check('overview returns database KPIs', $status === 200 && isset($overview['data']['totals']['patients']), "status=$status");

[$status, $puroks] = $bhw->request('GET', '/analytics/puroks');
$count = count($puroks['data']['puroks'] ?? []);
$t->check('Purok analytics respects BHW scope', $status === 200 && $count === 2, "count=$count");

[$status, $immunization] = $bhw->request('GET', '/analytics/immunization');
$t->check('immunization analytics has status and coverage', $status === 200
    && isset($immunization['data']['status'])
    && isset($immunization['data']['coverage'])
    && isset($immunization['data']['definition']['formula']));

[$status, $maternal] = $bhw->request('GET', '/analytics/maternal');
$t->check('maternal analytics has monitoring datasets', $status === 200
    && isset($maternal['data']['status'])
    && isset($maternal['data']['activity'])
    && isset($maternal['data']['coverage']));

[$status, $bp] = $bhw->request('GET', '/analytics/blood-pressure');
$t->check('BP analytics uses monitoring-only indicators', $status === 200
    && isset($bp['data']['monthly'])
    && isset($bp['data']['attention']['attention']));

[$status, $bites] = $bhw->request('GET', '/analytics/animal-bite');
$t->check('animal-bite analytics contains trend and referral data', $status === 200
    && isset($bites['data']['monthly'])
    && isset($bites['data']['referral_status'])
    && isset($bites['data']['pep_status']));

[$status, $workload] = $bhw->request('GET', '/analytics/bhw-workload');
$t->check('BHW workload analytics is returned', $status === 200 && isset($workload['data']['workload']));

[$status, $rules] = $bhw->request('GET', '/analytics/prescriptive');
$t->check('prescriptive analytics returns rule explanations', $status === 200 && isset($rules['data']['recommendations']));

[$status] = $bhw->request('GET', '/analytics/overview?period=current_month&purok_id=999999');
$t->check('analytics rejects unauthorized Purok', $status === 403, "status=$status");

[$status, $invalidRange] = $bhw->request('GET', '/analytics/overview?period=custom&start_date=2026-12-31&end_date=2026-01-01');
$t->check('analytics rejects invalid custom range', $status === 422, "status=$status");

$t->finish('api_analytics');
