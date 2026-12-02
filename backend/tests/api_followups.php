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
$allowedPuroks = $puroks[1]['data'] ?? [];
foreach (($puroks[1]['data'] ?? []) as $purok) {
    if (($purok['purok_key'] ?? '') === 'countryhomes') {
        $otherPurokId = (int) $purok['id'];
    }
}
[$status] = $bhw->request('GET', '/follow-ups/queue?purok_id=' . ($otherPurokId ?? 999999));
$t->check('BHW cannot generate another Purok masterlist', $status === 403, "status=$status");

if (count($allowedPuroks) >= 2) {
    $patientPurok = $allowedPuroks[0];
    $differentPurok = $allowedPuroks[1];
    [$status, $patient] = $bhw->request('POST', '/patients', [
        'name' => 'Follow-up scope test ' . random_int(1000, 9999),
        'purok_id' => (int) $patientPurok['id'],
        'sex' => 'Unknown',
        'type' => 'General',
    ], true);
    $patientId = (int) ($patient['data']['id'] ?? 0);
    $t->check('follow-up scope test patient is created', $status === 201 && $patientId > 0, "status=$status");
    if ($patientId > 0) {
        [$status] = $bhw->request('POST', '/follow-ups/records', [
            'patient_id' => $patientId,
            'purok_id' => (int) $differentPurok['id'],
            'category' => 'BP',
            'reason' => 'Scope validation test',
            'follow_up_date' => date('Y-m-d'),
            'status' => 'Completed',
        ], true);
        $t->check('follow-up patient must belong to selected Purok', $status === 422, "status=$status");
        [$deleteStatus] = $bhw->request('DELETE', '/patients/' . $patientId, null, true);
        $t->check('follow-up scope test patient is cleaned up', $deleteStatus === 200, "status=$deleteStatus");
    }
}

if ($allowedPuroks !== []) {
    $testPurokId = (int) $allowedPuroks[0]['id'];
    [$patientStatus, $patient] = $bhw->request('POST', '/patients', [
        'name' => 'BP queue completion test ' . random_int(1000, 9999),
        'purok_id' => $testPurokId,
        'sex' => 'Unknown',
        'type' => 'General',
    ], true);
    $patientId = (int) ($patient['data']['id'] ?? 0);
    $t->check('BP queue test patient is created', $patientStatus === 201 && $patientId > 0, "status=$patientStatus");

    if ($patientId > 0) {
        [$bpStatus, $bp] = $bhw->request('POST', '/bp-records', [
            'patient_id' => $patientId,
            'reading_date' => date('Y-m-d'),
            'systolic' => 150,
            'diastolic' => 95,
        ], true);
        $bpId = (int) ($bp['data']['id'] ?? 0);
        $t->check('elevated BP reading is created', $bpStatus === 201 && $bpId > 0, "status=$bpStatus");

        if ($bpId > 0) {
            [$queueStatus, $queueBefore] = $bhw->request('GET', '/follow-ups/queue');
            $readingQueued = false;
            foreach ($queueBefore['data']['items'] ?? [] as $queuedItem) {
                if (($queuedItem['category'] ?? '') === 'BP' && (int) ($queuedItem['entity_id'] ?? 0) === $bpId) {
                    $readingQueued = true;
                    break;
                }
            }
            $t->check('unresolved elevated BP reading appears in the queue',
                $queueStatus === 200 && $readingQueued, "status=$queueStatus");

            [$followUpStatus] = $bhw->request('POST', '/follow-ups/records', [
                'patient_id' => $patientId,
                'purok_id' => $testPurokId,
                'category' => 'BP',
                'source_entity_type' => 'bp',
                'source_entity_id' => $bpId,
                'reason' => 'BP queue completion regression test',
                'follow_up_date' => date('Y-m-d'),
                'action_taken' => 'Completed monitoring follow-up',
                'status' => 'Completed',
            ], true);
            $t->check('linked BP follow-up is persisted', $followUpStatus === 201, "status=$followUpStatus");

            if ($followUpStatus === 201) {
                [$queueStatus, $queueAfter] = $bhw->request('GET', '/follow-ups/queue');
                $readingStillQueued = false;
                foreach ($queueAfter['data']['items'] ?? [] as $queuedItem) {
                    if (($queuedItem['category'] ?? '') === 'BP' && (int) ($queuedItem['entity_id'] ?? 0) === $bpId) {
                        $readingStillQueued = true;
                        break;
                    }
                }
                $t->check('completed linked BP follow-up clears the attention item',
                    $queueStatus === 200 && !$readingStillQueued, "status=$queueStatus");
            }

            [$deleteBpStatus] = $bhw->request('DELETE', '/bp-records/' . $bpId, null, true);
            $t->check('BP queue test reading is cleaned up', $deleteBpStatus === 200, "status=$deleteBpStatus");
        }

        [$deletePatientStatus] = $bhw->request('DELETE', '/patients/' . $patientId, null, true);
        $t->check('BP queue test patient is cleaned up', $deletePatientStatus === 200, "status=$deletePatientStatus");
    }
}

if ($items !== []) {
    $item = $items[0];
    foreach ($items as $candidate) {
        if (($candidate['category'] ?? '') === 'BP') {
            $item = $candidate;
            break;
        }
    }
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

    if (($item['category'] ?? '') === 'BP' && $recordId > 0) {
        [$queueStatus, $updatedQueue] = $bhw->request('GET', '/follow-ups/queue');
        $readingStillQueued = false;
        foreach ($updatedQueue['data']['items'] ?? [] as $queuedItem) {
            if (($queuedItem['category'] ?? '') === 'BP'
                && (int) ($queuedItem['entity_id'] ?? 0) === (int) $item['entity_id']) {
                $readingStillQueued = true;
                break;
            }
        }
        $t->check('completed linked BP follow-up clears the attention item',
            $queueStatus === 200 && !$readingStillQueued, "status=$queueStatus");
    }

    [$status, $records] = $bhw->request('GET', '/follow-ups/records');
    $found = false;
    foreach ($records['data'] ?? [] as $row) {
        if ((int) ($row['id'] ?? 0) === $recordId) $found = true;
    }
    $t->check('recorded follow-up is visible in history', $status === 200 && $found);
}

$t->finish('api_followups');
