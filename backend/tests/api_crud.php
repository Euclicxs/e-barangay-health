<?php
declare(strict_types=1);

require __DIR__ . '/ApiClient.php';

$t = new TestRunner();
$base = testBase();

// Unauthenticated access.
$anon = new ApiClient($base);
[$status] = $anon->request('GET', '/children');
$t->check('unauthenticated list returns 401', $status === 401, "status=$status");

$c = new ApiClient($base);
$c->login('bhw001', bhwPasswords('bhw001', 'prelin'));
$c->ensureReady('Bhw001@12345');

[$status, $puroks] = $c->request('GET', '/puroks');
$purokId = null;
foreach ($puroks['data'] ?? [] as $p) {
    if ($p['purok_key'] === 'panaghiusa') {
        $purokId = (int) $p['id'];
    }
}
$t->check('bhw can read scoped puroks', $status === 200 && $purokId !== null, "status=$status");

// ---- Patient CRUD -------------------------------------------------------
$patientName = 'Phase3 Patient ' . random_int(1000, 9999);
[$status, $patient] = $c->request('POST', '/patients', [
    'name' => $patientName,
    'purok_id' => $purokId,
    'sex' => 'Female',
    'birthDate' => '1988-04-12',
    'contact' => '09170000099',
    'address' => 'Phase 3 Test Address',
    'type' => 'General',
], true);
$patientId = (int) ($patient['data']['id'] ?? 0);
$t->check('patient create persists', $status === 201 && $patientId > 0, "status=$status");

[$status, $patientUpdated] = $c->request('PUT', "/patients/$patientId", [
    'address' => 'Updated Phase 3 Address',
], true);
$t->check('patient update persists', $status === 200 && ($patientUpdated['data']['address'] ?? '') === 'Updated Phase 3 Address');

[$status, $patientSearch] = $c->request('GET', '/patients?q=' . urlencode($patientName) . '&purok_id=' . $purokId);
$t->check('patient search and Purok filter work', $status === 200 && count($patientSearch['data'] ?? []) === 1);

[$status] = $c->request('DELETE', "/patients/$patientId", null, true);
$t->check('patient delete persists', $status === 200, "status=$status");

// ---- Child CRUD ---------------------------------------------------------
$name = 'Phase1 Test Child ' . random_int(1000, 9999);
[$status, $created] = $c->request('POST', '/children', [
    'name' => $name,
    'purok_id' => $purokId,
    'sex' => 'Female',
    'birthDate' => '2026-01-02',
    'address' => 'Phase 1 Test Address',
    'contact' => '09170000001',
    'lastVisitDate' => '2026-10-01',
    'nextVisitDate' => '2026-11-01',
    'weight' => 9.4,
    'height' => 74,
    'temp' => 36.5,
    'rr' => 28,
    'muac' => 14.1,
    'motherGuardian' => 'Tereza Mae Ballesteros',
    'vaccines' => ['BCG', 'OPV'],
], true);
$t->check('create child returns 201', $status === 201, "status=$status");
$childId = (int) ($created['data']['id'] ?? 0);
$t->check('created child has code + vaccines', $childId > 0 && count($created['data']['vaccines'] ?? []) === 2);

[$status, $got] = $c->request('GET', "/children/$childId");
$t->check('get child returns record', $status === 200 && ($got['data']['full_name'] ?? '') === $name);

[$status, $updated] = $c->request('PUT', "/children/$childId", [
    'weight' => 10.2,
    'nextVisitDate' => '2026-12-15',
    'vaccines' => ['BCG', 'OPV', 'PCV'],
], true);
$t->check('update child persists weight', $status === 200 && (float) ($updated['data']['weight_kg'] ?? 0) === 10.2);
$t->check('update child persists next visit', ($updated['data']['next_visit_date'] ?? '') === '2026-12-15');

[$status, $immunization] = $c->request('POST', "/children/$childId/immunizations", [
    'vaccine' => 'MR',
    'dose' => 1,
    'scheduled_date' => '2026-12-20',
    'administered_date' => '2026-12-20',
    'status' => 'administered',
], true);
$t->check('immunization history create persists', $status === 201, "status=$status");

[$status, $boot] = $c->request('GET', '/bootstrap');
$found = null;
foreach ($boot['data']['puroks'] ?? [] as $purok) {
    foreach ($purok['records'] as $rec) {
        if (($rec['name'] ?? '') === $name) {
            $found = $rec;
        }
    }
}
$t->check('bootstrap reflects created child', $found !== null && (float) $found['weight'] === 10.2);

[$status] = $c->request('DELETE', "/children/$childId", null, true);
$t->check('delete child returns ok', $status === 200, "status=$status");
[$status, $boot] = $c->request('GET', '/bootstrap');
$stillThere = false;
foreach ($boot['data']['puroks'] ?? [] as $purok) {
    foreach ($purok['records'] as $rec) {
        if (($rec['name'] ?? '') === $name) {
            $stillThere = true;
        }
    }
}
$t->check('deleted child disappears after refresh', !$stillThere);

// ---- Duplicate / invalid / missing -------------------------------------
[$status, $dup] = $c->request('POST', '/children', [
    'code' => 'POB-C-001',
    'name' => 'Duplicate Code Child',
    'purok_id' => $purokId,
], true);
$t->check('duplicate patient code returns 409', $status === 409, "status=$status");

[$status, $invalid] = $c->request('POST', '/children', ['name' => 'No Purok'], true);
$t->check('missing purok returns 422', $status === 422, "status=$status");

[$status] = $c->request('GET', '/children/999999');
$t->check('missing child returns 404', $status === 404, "status=$status");

// ---- Animal bite + PEP --------------------------------------------------
$biteName = 'Phase1 Bite ' . random_int(1000, 9999);
[$status, $bite] = $c->request('POST', '/animal-bite-cases', [
    'name' => $biteName,
    'purok_id' => $purokId,
    'sex' => 'Male',
    'age' => 30,
    'biteDate' => '2026-10-02',
    'animal' => 'Dog',
    'animalStatus' => 'Stray',
    'animalVaccinated' => false,
    'category' => 'Category II',
    'woundCare' => 'Washed with soap and water',
    'rig' => false,
    'doses' => ['D0', 'D3'],
    'nextPepDate' => '2026-10-05',
    'pepStatus' => 'On-going',
    'referredBy' => 'Prelin L. Veriño',
], true);
$biteId = (int) ($bite['data']['id'] ?? 0);
$t->check('create bite returns 201 with 2 doses', $status === 201 && count($bite['data']['doses'] ?? []) === 2, "status=$status");
[$status, $biteUpd] = $c->request('PUT', "/animal-bite-cases/$biteId", ['pepStatus' => 'Due', 'doses' => ['D0', 'D3', 'D7']], true);
$t->check('update bite status + dose', $status === 200 && ($biteUpd['data']['case_status'] ?? '') === 'Due' && count($biteUpd['data']['doses'] ?? []) === 3);
[$status] = $c->request('DELETE', "/animal-bite-cases/$biteId", null, true);
$t->check('delete bite returns ok', $status === 200, "status=$status");

// ---- Referral -----------------------------------------------------------
$refName = 'Phase1 Referral ' . random_int(1000, 9999);
[$status, $ref] = $c->request('POST', '/referrals', [
    'name' => $refName,
    'purok_id' => $purokId,
    'patientType' => 'General',
    'referDate' => '2026-10-03',
    'referredTo' => 'RHU Matanao',
    'reason' => 'Test referral',
    'referralStatus' => 'Pending',
    'referredBy' => 'Prelin L. Veriño',
], true);
$refId = (int) ($ref['data']['id'] ?? 0);
$t->check('create referral returns 201', $status === 201 && $refId > 0, "status=$status");
[$status, $refUpd] = $c->request('PUT', "/referrals/$refId", ['reason' => 'Updated test referral'], true);
$t->check('update referral details', $status === 200 && ($refUpd['data']['reason'] ?? '') !== '');
[$status] = $c->request('DELETE', "/referrals/$refId", null, true);
$t->check('delete referral returns ok', $status === 200, "status=$status");

// ---- Maternal + prenatal visit -----------------------------------------
$momName = 'Phase1 Mother ' . random_int(1000, 9999);
[$status, $mom] = $c->request('POST', '/maternal-records', [
    'name' => $momName,
    'purok_id' => $purokId,
    'birthDate' => '1995-05-05',
    'lastVisitDate' => '2026-10-05',
    'nextVisitDate' => '2026-11-05',
    'weight' => 60.5,
    'bp' => '118/76',
    'pr' => 80,
    'temp' => 36.6,
    'ttDose' => 'TT 2',
    'iron' => true,
], true);
$momId = (int) ($mom['data']['id'] ?? 0);
$t->check('create maternal record with visit', $status === 201 && ($mom['data']['blood_pressure'] ?? '') === '118/76', "status=$status");
[$status, $momVisit] = $c->request('POST', "/maternal-records/$momId/visits", [
    'visit_date' => '2026-10-12',
    'weight_kg' => 60.8,
    'bp_systolic' => 120,
    'bp_diastolic' => 78,
    'pulse_rate' => 79,
    'temperature_c' => 36.4,
    'tt_dose' => 3,
    'iron' => true,
], true);
$t->check('prenatal visit history create persists', $status === 201, "status=$status");
[$status, $momUpd] = $c->request('PUT', "/maternal-records/$momId", ['weight' => 61.2, 'bp' => '122/80', 'pr' => 82], true);
$t->check('update maternal visit persists BP', $status === 200 && ($momUpd['data']['blood_pressure'] ?? '') === '122/80');

$momPatientId = (int) ($mom['data']['patient_id'] ?? 0);
[$status, $bp] = $c->request('POST', '/bp-records', [
    'patient_id' => $momPatientId,
    'maternal_record_id' => $momId,
    'reading_date' => '2026-10-13',
    'systolic' => 118,
    'diastolic' => 76,
    'pulse' => 78,
    'notes' => 'Routine monitoring reading',
], true);
$bpId = (int) ($bp['data']['id'] ?? 0);
$t->check('BP reading create persists', $status === 201 && $bpId > 0, "status=$status");
[$status, $bpUpdated] = $c->request('PUT', "/bp-records/$bpId", [
    'reading_date' => '2026-10-14',
    'systolic' => 142,
    'diastolic' => 92,
    'pulse' => 80,
], true);
$t->check('BP history update persists and sets monitoring indicator',
    $status === 200 && ($bpUpdated['data']['monitoring_indicator'] ?? '') === 'requires monitoring');
[$status, $bpHistory] = $c->request('GET', '/bp-records?patient_id=' . $momPatientId);
$t->check('BP history retrieval works', $status === 200 && count($bpHistory['data'] ?? []) >= 1);
[$status] = $c->request('DELETE', "/bp-records/$bpId", null, true);
$t->check('BP reading delete persists', $status === 200, "status=$status");

[$status] = $c->request('DELETE', "/maternal-records/$momId", null, true);
$t->check('delete maternal record returns ok', $status === 200, "status=$status");

// ---- Audit trail --------------------------------------------------------
$admin = new ApiClient($base);
$admin->login('admin', adminPasswords());
$admin->ensureReady('Admin@12345');
[$status, $audit] = $admin->request('GET', '/audit-logs?per_page=50');
$actions = array_column($audit['data'] ?? [], 'action');
$t->check('admin can read audit logs', $status === 200 && ($audit['meta']['total'] ?? 0) > 0, "status=$status");

$t->finish('api_crud');
