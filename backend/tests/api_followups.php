<?php
declare(strict_types=1);

require __DIR__ . '/ApiClient.php';

$t = new TestRunner();
$base = testBase();

$anon = new ApiClient($base);
[$status] = $anon->request('GET', '/follow-ups/queue');
$t->check('follow-up queue requires authentication', $status === 401, "status=$status");

$bhw = new ApiClient($base);
$bhw->login('bhw001', bhwPasswords('bhw001', 'prelin'));
$bhw->ensureReady('Bhw001@12345');

[$status, $queue] = $bhw->request('GET', '/follow-ups/queue');
$items = $queue['data']['items'] ?? [];
$summary = $queue['data']['summary'] ?? [];
$t->check('unified follow-up queue returns database items',
    $status === 200 && isset($summary['due_today']) && isset($summary['overdue'])
    && isset($summary['upcoming']) && isset($summary['pending_referrals']) && isset($summary['completed']),
    "status=$status");

$puroks = $bhw->request('GET', '/puroks');
foreach (($puroks[1]['data'] ?? []) as $purok) {
    if (($purok['purok_key'] ?? '') === 'countryhomes') {
        $otherPurokId = (int) $purok['id'];
    }
}
[$status] = $bhw->request('GET', '/follow-ups/queue?purok_id=' . ($otherPurokId ?? 999999));
$t->check('BHW cannot generate another Purok masterlist', $status === 403, "status=$status");

if ($items !== []) {
    $item = $items[0];
    [$status, $record] = $bhw->request('POST', '/follow-ups/records', [
        'patient_id' => $item['patient_id'],
        'purok_id' => $item['purok_id'],
        'category' => $item['category'],
        'source_entity_type' => strtolower(str_replace(' ', '_', $item['category'])),
        'source_entity_id' => $item['entity_id'],
        'reason' => $item['reason'],
        'follow_up_date' => $item['due_date'] ?: date('Y-m-d'),
        'action_taken' => 'Follow-up visit recorded',
        'outcome' => 'Attention action documented',
        'notes' => 'Phase 6 API test',
        'status' => 'Completed',
    ], true);
    $recordId = (int) ($record['data']['id'] ?? 0);
    $t->check('follow-up activity is recorded only after persistence',
        $status === 201 && $recordId > 0, "status=$status");

    [$status, $records] = $bhw->request('GET', '/follow-ups/records');
    $found = false;
    foreach ($records['data'] ?? [] as $row) {
        if ((int) ($row['id'] ?? 0) === $recordId) $found = true;
    }
    $t->check('recorded follow-up is visible in history', $status === 200 && $found);
}

$t->finish('api_followups');
