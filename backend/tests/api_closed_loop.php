<?php
declare(strict_types=1);

require __DIR__ . '/ApiClient.php';

$t = new TestRunner();
$base = testBase();

$admin = new ApiClient($base);
$admin->login('admin', adminPasswords());
$admin->ensureReady(testNewPassword());

[$status, $puroks] = $admin->request('GET', '/puroks');
$purokId = null;
foreach ($puroks['data'] ?? [] as $purok) {
    if ($purok['purok_key'] === 'panaghiusa') {
        $purokId = (int) $purok['id'];
    }
}
$facility = 'RHU Phase 5 Test';
$username = 'receiver' . random_int(1000, 9999);
$receiverPassword = testRandomPassword();
[$status, $createdReceiver] = $admin->request('POST', '/users', [
    'username' => $username,
    'password' => $receiverPassword,
    'role' => 'receiving',
    'firstName' => 'Receiving',
    'lastName' => 'User',
    'receivingFacility' => $facility,
], true);
$receiverId = (int) ($createdReceiver['data']['id'] ?? 0);
$t->check('receiving user is created with limited facility', $status === 201 && $receiverId > 0, "status=$status");

$receiver = new ApiClient($base);
$receiver->login($username, [$receiverPassword]);
$receiver->ensureReady(testRandomPassword());

$bhw = new ApiClient($base);
$bhw->login('bhw001', bhwPasswords('bhw001'));
$bhw->ensureReady(testNewPassword());

$biteName = 'Closed Loop Bite ' . random_int(1000, 9999);
[$status, $bite] = $bhw->request('POST', '/animal-bite-cases', [
    'name' => $biteName,
    'purok_id' => $purokId,
    'sex' => 'Female',
    'age' => 28,
    'biteDate' => '2026-11-24',
    'animal' => 'Dog',
    'animalStatus' => 'Stray',
    'category' => 'Category III',
    'woundCare' => 'Cleaned & disinfected',
    'rig' => true,
    'doses' => ['D0'],
    'pepStatus' => 'Due',
], true);
$biteId = (int) ($bite['data']['id'] ?? 0);
$t->check('BHW creates animal-bite case', $status === 201 && $biteId > 0, "status=$status");

$referralName = 'Closed Loop Patient ' . random_int(1000, 9999);
[$status, $referral] = $bhw->request('POST', '/referrals', [
    'name' => $referralName,
    'purok_id' => $purokId,
    'animal_bite_id' => $biteId,
    'patientType' => 'AnimalBite',
    'referDate' => '2026-11-24',
    'referredTo' => $facility,
    'reason' => 'Phase 5 closed-loop test',
    'referralStatus' => 'Created',
], true);
$referralId = (int) ($referral['data']['id'] ?? 0);
$token = (string) ($referral['data']['qr_token'] ?? '');
$t->check('referral is created with unique ID and QR token',
    $status === 201 && $referralId > 0 && preg_match('/^[a-f0-9]{64}$/', $token) === 1,
    "status=$status token_length=" . strlen($token));

[$status] = $bhw->request('POST', "/referrals/$referralId/receive", [], true);
$t->check('BHW cannot receive referral', $status === 403, "status=$status");

[$status, $verified] = $receiver->request('GET', "/referrals/verify/$token");
$t->check('receiving user verifies safe QR token', $status === 200 && ($verified['data']['id'] ?? 0) === $referralId);

[$status, $received] = $receiver->request('POST', "/referrals/$referralId/receive", ['notes' => 'Received at facility'], true);
$t->check('receiving facility marks referral received',
    $status === 200 && ($received['data']['referral_status'] ?? '') === 'Received');

[$status, $receivedAgain] = $receiver->request('POST', "/referrals/$referralId/receive", [], true);
$t->check('invalid repeated receive transition is rejected', $status === 409, "status=$status");

[$status, $followUp] = $bhw->request('POST', "/referrals/$referralId/follow-up", ['notes' => 'BHW follow-up started'], true);
$t->check('BHW starts follow-up', $status === 200 && ($followUp['data']['referral_status'] ?? '') === 'Under Follow-up');

[$status, $pep] = $bhw->request('POST', "/animal-bite-cases/$biteId/pep-doses", [
    'dose_code' => 'D3',
    'administered_date' => '2026-11-27',
], true);
$t->check('PEP information is recorded during follow-up', $status === 201, "status=$status");

[$status, $completed] = $bhw->request('POST', "/referrals/$referralId/complete", ['notes' => 'Follow-up completed'], true);
$t->check('BHW completes referral', $status === 200 && ($completed['data']['referral_status'] ?? '') === 'Completed');

[$status] = $receiver->request('POST', "/referrals/$referralId/complete", [], true);
$t->check('receiving user cannot close referral', $status === 403, "status=$status");

$otherFacility = 'RHU Different Facility';
$otherUsername = 'receiverother' . random_int(1000, 9999);
$otherPassword = testRandomPassword();
[$status, $otherCreated] = $admin->request('POST', '/users', [
    'username' => $otherUsername,
    'password' => $otherPassword,
    'role' => 'receiving',
    'firstName' => 'Other',
    'lastName' => 'Receiver',
    'receivingFacility' => $otherFacility,
], true);
$otherId = (int) ($otherCreated['data']['id'] ?? 0);
$other = new ApiClient($base);
$other->login($otherUsername, [$otherPassword]);
$other->ensureReady(testRandomPassword());
[$status] = $other->request('GET', "/referrals/verify/$token");
$t->check('receiving user cannot verify another facility referral', $status === 403, "status=$status");

[$status, $audit] = $admin->request('GET', '/audit-logs?per_page=100');
$actions = array_column($audit['data'] ?? [], 'action');
$t->check('referral lifecycle actions are audited',
    $status === 200
    && in_array('create', $actions, true)
    && in_array('referral_verification', $actions, true)
    && in_array('referral_status_change', $actions, true));

// Cleanup temporary records and users.
if ($referralId > 0) {
    $admin->request('DELETE', "/referrals/$referralId", null, true);
}
if ($biteId > 0) {
    $admin->request('DELETE', "/animal-bite-cases/$biteId", null, true);
}
if ($receiverId > 0) {
    $admin->request('DELETE', "/users/$receiverId", null, true);
}
if ($otherId > 0) {
    $admin->request('DELETE', "/users/$otherId", null, true);
}

$t->finish('api_closed_loop');
