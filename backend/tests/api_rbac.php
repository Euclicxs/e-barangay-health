<?php
declare(strict_types=1);

require __DIR__ . '/ApiClient.php';

$t = new TestRunner();
$base = testBase();

$admin = new ApiClient($base);
$admin->login('admin', adminPasswords());
$admin->ensureReady('Admin@12345');
[$status, $puroks] = $admin->request('GET', '/puroks');
$byKey = [];
foreach ($puroks['data'] ?? [] as $p) {
    $byKey[$p['purok_key']] = (int) $p['id'];
}
$t->check('admin sees all 14 puroks', count($byKey) === 14, 'count=' . count($byKey));

$bhw1 = new ApiClient($base);
$bhw1->login('bhw001', bhwPasswords('bhw001', 'prelin'));
$bhw1->ensureReady('Bhw001@12345');
$bhw2 = new ApiClient($base);
$bhw2->login('bhw002', bhwPasswords('bhw002', 'flora'));
$bhw2->ensureReady('Bhw002@12345');

// BHW 1 assigned to panaghiusa + mauswagon.
[$status, $boot1] = $bhw1->request('GET', '/bootstrap');
$keys1 = array_keys($boot1['data']['puroks'] ?? []);
sort($keys1);
$t->check('bhw001 bootstrap is scoped to 2 puroks', $keys1 === ['mauswagon', 'panaghiusa'], implode(',', $keys1));

// BHW 2 assigned to countryhomes + sanisidro.
[$status, $boot2] = $bhw2->request('GET', '/bootstrap');
$keys2 = array_keys($boot2['data']['puroks'] ?? []);
sort($keys2);
$t->check('bhw002 bootstrap is scoped to 2 puroks', $keys2 === ['countryhomes', 'sanisidro'], implode(',', $keys2));

// Cross-purok reads are rejected.
[$status] = $bhw1->request('GET', '/children?purok_id=' . $byKey['countryhomes']);
$t->check('bhw001 cannot read bhw002 purok', $status === 403, "status=$status");
[$status] = $bhw2->request('GET', '/children?purok_id=' . $byKey['panaghiusa']);
$t->check('bhw002 cannot read bhw001 purok', $status === 403, "status=$status");

// Cross-purok writes are rejected.
[$status, $body] = $bhw1->request('POST', '/children', [
    'name' => 'Cross Purok Child',
    'purok_id' => $byKey['countryhomes'],
], true);
$t->check('bhw001 cannot write bhw002 purok', $status === 403, "status=$status");

// BHWs cannot manage users.
[$status] = $bhw1->request('GET', '/users');
$t->check('bhw cannot list users', $status === 403, "status=$status");
[$status] = $bhw1->request('POST', '/puroks', [
    'name' => 'Unauthorized Purok',
    'purok_key' => 'unauthorized',
], true);
$t->check('bhw cannot create puroks', $status === 403, "status=$status");

// Admin sees the full dataset; BHWs see only their own slice.
[$status, $bootAdmin] = $admin->request('GET', '/bootstrap');
$adminRecords = 0;
foreach ($bootAdmin['data']['puroks'] ?? [] as $purok) {
    $adminRecords += count($purok['records']);
}
$t->check('admin bootstrap sees all 92 records', $adminRecords === 92, "records=$adminRecords");

$bhw1Records = 0;
foreach ($boot1['data']['puroks'] ?? [] as $purok) {
    $bhw1Records += count($purok['records']);
}
$t->check('bhw001 sees only its own records', $bhw1Records > 0 && $bhw1Records < $adminRecords, "records=$bhw1Records");

// Admin-only audit endpoints.
[$status] = $bhw1->request('GET', '/audit-logs');
$t->check('bhw cannot read audit logs', $status === 403, "status=$status");

$t->finish('api_rbac');
