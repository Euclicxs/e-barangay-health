<?php
declare(strict_types=1);

namespace EBH\Repositories;

use Rbac;
use Auth;

/**
 * Read-only projections: bootstrap hydration + parity analytics/reports.
 */
final class AnalyticsRepository extends BaseRepository
{
    private function filterContext(array $user, array $q): array
    {
        [$start, $end] = $this->dateRange($q);
        $allowed = Rbac::allowedPurokIds($user);
        $ids = $allowed;
        if (!empty($q['purok_id'])) {
            $requested = (int) $q['purok_id'];
            Rbac::assertPurok($user, $requested);
            $ids = [$requested];
        }
        if ($ids === []) {
            return ['ids' => [], 'in' => '0', 'params' => [], 'start' => $start, 'end' => $end];
        }
        [$in, $params] = $this->inClause($ids);

        return ['ids' => $ids, 'in' => $in, 'params' => $params, 'start' => $start, 'end' => $end];
    }

    private function inClause(array $ids): array
    {
        if ($ids === []) {
            return ['1 = 0', []];
        }
        return [implode(',', array_fill(0, count($ids), '?')), $ids];
    }

    public function bootstrap(array $user): array
    {
        $purokIds = Rbac::allowedPurokIds($user);
        [$in, $params] = $this->inClause($purokIds);

        $puroks = [];
        $pStmt = $this->pdo->prepare("SELECT * FROM puroks WHERE id IN ($in) ORDER BY name ASC");
        $pStmt->execute($params);
        foreach ($pStmt->fetchAll() as $purok) {
            $puroks[$purok['purok_key']] = [
                'id' => (int) $purok['id'],
                'name' => $purok['name'],
                'households' => (int) $purok['households'],
                'bhws' => '',
                'bhwCount' => 0,
                'records' => [],
            ];
        }

        // Assigned BHW display names per purok.
        $bStmt = $this->pdo->prepare(
            "SELECT bp.purok_id, u.first_name, u.middle_initial, u.last_name
             FROM bhw_puroks bp JOIN users u ON u.id = bp.bhw_id
             WHERE bp.purok_id IN ($in) AND u.deleted_at IS NULL AND u.status = 'active'
             ORDER BY u.last_name"
        );
        $bStmt->execute($params);
        $purokKeyById = [];
        foreach ($puroks as $key => $p) {
            $purokKeyById[$p['name']] = $key;
        }
        $names = [];
        foreach ($bStmt->fetchAll() as $u) {
            $names[(int) $u['purok_id']][] = trim(
                $u['first_name'] . ' ' . ($u['middle_initial'] ? $u['middle_initial'] . '. ' : '') . $u['last_name']
            );
        }
        $keyById = [];
        $idStmt = $this->pdo->prepare("SELECT id, purok_key FROM puroks WHERE id IN ($in)");
        $idStmt->execute($params);
        foreach ($idStmt->fetchAll() as $row) {
            $keyById[(int) $row['id']] = $row['purok_key'];
        }
        foreach ($names as $purokId => $list) {
            $key = $keyById[$purokId] ?? null;
            if ($key !== null && isset($puroks[$key])) {
                $puroks[$key]['bhws'] = implode(' & ', $list);
                $puroks[$key]['bhwCount'] = count($list);
            }
        }

        $this->hydrateChildren($puroks, $in, $params);
        $this->hydrateMothers($puroks, $in, $params);
        $this->hydrateBites($puroks, $in, $params);
        $this->hydrateReferrals($puroks, $in, $params);

        // Keep the legacy fixture ordering (insertion/patient order) inside each purok.
        foreach ($puroks as &$purok) {
            usort($purok['records'], static fn ($a, $b) => ($a['_sort'] ?? 0) <=> ($b['_sort'] ?? 0));
            foreach ($purok['records'] as &$rec) {
                unset($rec['_sort']);
            }
            unset($rec);
        }
        unset($purok);

        return [
            'user' => $this->publicUser($user),
            'csrf' => Auth::csrfToken(),
            'puroks' => $puroks,
            'users' => $this->legacyUsers(),
            'admin' => [
                'username' => 'admin',
                'firstName' => 'System',
                'lastName' => 'Administrator',
            ],
            'meta' => ['generated_at' => date('c'), 'purok_count' => count($puroks)],
        ];
    }

    private function publicUser(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'username' => $user['username'],
            'role' => $user['role'],
            'firstName' => $user['first_name'],
            'middleInitial' => $user['middle_initial'],
            'lastName' => $user['last_name'],
            'fullName' => trim($user['first_name'] . ' ' . ($user['middle_initial'] ? $user['middle_initial'] . '. ' : '') . $user['last_name']),
            'assignedPuroks' => Rbac::allowedPurokKeys($user),
            'mustChangePassword' => (bool) $user['must_change_password'],
        ];
    }

    private function legacyUsers(): array
    {
        $stmt = $this->pdo->query(
            "SELECT id, username, first_name, middle_initial, last_name, contact, dob, status, last_login_at, created_at
             FROM users WHERE role = 'bhw' AND deleted_at IS NULL ORDER BY username ASC"
        );
        $users = $stmt->fetchAll();
        if ($users === []) {
            return [];
        }
        $ids = array_map(static fn ($u) => (int) $u['id'], $users);
        [$in, $params] = $this->inClause($ids);
        $aStmt = $this->pdo->prepare(
            "SELECT bp.bhw_id, p.purok_key FROM bhw_puroks bp JOIN puroks p ON p.id = bp.purok_id
             WHERE bp.bhw_id IN ($in) ORDER BY p.name"
        );
        $aStmt->execute($params);
        $assign = [];
        foreach ($aStmt->fetchAll() as $row) {
            $assign[(int) $row['bhw_id']][] = $row['purok_key'];
        }
        return array_map(static fn ($u) => [
            'id' => $u['username'],
            'db_id' => (int) $u['id'],
            'firstName' => $u['first_name'],
            'lastName' => $u['last_name'],
            'middleInitial' => $u['middle_initial'],
            'contact' => $u['contact'],
            'dob' => $u['dob'],
            'status' => $u['status'],
            'assignedPuroks' => $assign[(int) $u['id']] ?? [],
            'lastLogin' => $u['last_login_at'],
            'createdAt' => $u['created_at'],
        ], $users);
    }

    private function hydrateChildren(array &$puroks, string $in, array $params): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT c.id, c.patient_id, c.guardian_patient_id, c.purok_id, c.birth_date, c.sex, c.address,
                    c.contact, c.last_visit_date, c.next_visit_date, c.weight_kg, c.height_cm, c.temperature_c,
                    c.respiratory_rate, c.muac_cm,
                    p.patient_code, p.full_name, p.contact AS patient_contact,
                    gp.full_name AS guardian_name, pk.purok_key
             FROM children c
             JOIN patients p ON p.id = c.patient_id
             LEFT JOIN patients gp ON gp.id = c.guardian_patient_id
             JOIN puroks pk ON pk.id = c.purok_id
             WHERE c.deleted_at IS NULL AND c.purok_id IN ($in)
             ORDER BY c.patient_id ASC"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        if ($rows === []) {
            return;
        }
        $childIds = array_map(static fn ($r) => (int) $r['id'], $rows);
        [$cin, $cparams] = $this->inClause($childIds);
        $iStmt = $this->pdo->prepare("SELECT child_id, vaccine FROM immunization_records WHERE child_id IN ($cin) ORDER BY vaccine");
        $iStmt->execute($cparams);
        $vaccines = [];
        foreach ($iStmt->fetchAll() as $imm) {
            $vaccines[(int) $imm['child_id']][] = $imm['vaccine'];
        }
        foreach ($rows as $r) {
            $key = $r['purok_key'];
            if (!isset($puroks[$key])) {
                continue;
            }
            $puroks[$key]['records'][] = [
                'id' => (int) $r['id'],
                'patient_id' => (int) $r['patient_id'],
                'code' => $r['patient_code'],
                'name' => $r['full_name'],
                'type' => 'Child',
                'sex' => $r['sex'],
                'address' => $r['address'],
                'birthDate' => $r['birth_date'],
                'lastVisitDate' => $r['last_visit_date'],
                'nextVisitDate' => $r['next_visit_date'],
                'weight' => $r['weight_kg'] !== null ? (float) $r['weight_kg'] : null,
                'height' => $r['height_cm'] !== null ? (float) $r['height_cm'] : null,
                'temp' => $r['temperature_c'] !== null ? (float) $r['temperature_c'] : null,
                'rr' => $r['respiratory_rate'] !== null ? (int) $r['respiratory_rate'] : null,
                'muac' => $r['muac_cm'] !== null ? (float) $r['muac_cm'] : null,
                'motherGuardian' => $r['guardian_name'],
                'guardian_patient_id' => $r['guardian_patient_id'] !== null ? (int) $r['guardian_patient_id'] : null,
                'contact' => $r['contact'] ?: $r['patient_contact'],
                'vaccines' => $vaccines[(int) $r['id']] ?? [],
                'purokKey' => $key,
                'purok' => $puroks[$key]['name'],
                '_sort' => (int) $r['patient_id'],
            ];
        }
    }

    private function hydrateMothers(array &$puroks, string $in, array $params): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT m.id, m.patient_id, m.maternal_code, m.purok_id, m.last_visit_date, m.next_visit_date,
                    m.weight_kg, m.status,
                    p.patient_code, p.full_name, p.birth_date, p.address, p.contact,
                    pk.purok_key, pk.name AS purok_name,
                    pv.id AS visit_id, pv.visit_date, pv.bp_systolic, pv.bp_diastolic, pv.pulse_rate,
                    pv.temperature_c, pv.tt_dose, pv.iron
             FROM maternal_records m
             JOIN patients p ON p.id = m.patient_id
             JOIN puroks pk ON pk.id = m.purok_id
             LEFT JOIN prenatal_visits pv ON pv.id = (
                 SELECT MAX(pv2.id) FROM prenatal_visits pv2 WHERE pv2.maternal_record_id = m.id
             )
             WHERE m.deleted_at IS NULL AND m.purok_id IN ($in)
             ORDER BY m.patient_id ASC"
        );
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $r) {
            $key = $r['purok_key'];
            if (!isset($puroks[$key])) {
                continue;
            }
            $puroks[$key]['records'][] = [
                'id' => (int) $r['id'],
                'patient_id' => (int) $r['patient_id'],
                'visit_id' => $r['visit_id'] !== null ? (int) $r['visit_id'] : null,
                'code' => $r['patient_code'],
                'name' => $r['full_name'],
                'type' => 'Mother',
                'address' => $r['address'],
                'birthDate' => $r['birth_date'],
                'lastVisitDate' => $r['last_visit_date'],
                'nextVisitDate' => $r['next_visit_date'],
                'weight' => $r['weight_kg'] !== null ? (float) $r['weight_kg'] : null,
                'bp' => ($r['bp_systolic'] !== null && $r['bp_diastolic'] !== null)
                    ? $r['bp_systolic'] . '/' . $r['bp_diastolic']
                    : null,
                'bp_systolic' => $r['bp_systolic'] !== null ? (int) $r['bp_systolic'] : null,
                'bp_diastolic' => $r['bp_diastolic'] !== null ? (int) $r['bp_diastolic'] : null,
                'pr' => $r['pulse_rate'] !== null ? (int) $r['pulse_rate'] : null,
                'temp' => $r['temperature_c'] !== null ? (float) $r['temperature_c'] : null,
                'ttDose' => $r['tt_dose'] !== null ? 'TT ' . $r['tt_dose'] : null,
                'iron' => (bool) ($r['iron'] ?? false),
                'contact' => $r['contact'],
                'purokKey' => $key,
                'purok' => $puroks[$key]['name'],
                '_sort' => (int) $r['patient_id'],
            ];
        }
    }

    private function hydrateBites(array &$puroks, string $in, array $params): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT b.*, p.patient_code, p.full_name, p.contact, p.address, p.sex,
                    pk.purok_key, pk.name AS purok_name,
                    u.first_name AS ref_first, u.middle_initial AS ref_mi, u.last_name AS ref_last
             FROM animal_bite_cases b
             JOIN patients p ON p.id = b.patient_id
             JOIN puroks pk ON pk.id = b.purok_id
             LEFT JOIN users u ON u.id = b.referred_by_user_id
             WHERE b.deleted_at IS NULL AND b.purok_id IN ($in)
             ORDER BY b.patient_id ASC"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        if ($rows === []) {
            return;
        }
        $biteIds = array_map(static fn ($r) => (int) $r['id'], $rows);
        [$bin, $bparams] = $this->inClause($biteIds);
        $dStmt = $this->pdo->prepare(
            "SELECT animal_bite_id, dose_code FROM pep_doses WHERE animal_bite_id IN ($bin)
             ORDER BY FIELD(dose_code,'D0','D3','D7','D28')"
        );
        $dStmt->execute($bparams);
        $doses = [];
        foreach ($dStmt->fetchAll() as $d) {
            $doses[(int) $d['animal_bite_id']][] = $d['dose_code'];
        }
        foreach ($rows as $r) {
            $key = $r['purok_key'];
            if (!isset($puroks[$key])) {
                continue;
            }
            $puroks[$key]['records'][] = [
                'id' => (int) $r['id'],
                'patient_id' => (int) $r['patient_id'],
                'code' => $r['patient_code'],
                'name' => $r['full_name'],
                'type' => 'AnimalBite',
                'sex' => $r['sex'],
                'age' => $r['age_years'] !== null ? (int) $r['age_years'] : null,
                'address' => $r['address'],
                'contact' => $r['contact'],
                'biteDate' => $r['bite_date'],
                'animal' => $r['animal_type'],
                'animalStatus' => $r['animal_status'],
                'animalVaccinated' => (bool) $r['animal_vaccinated'],
                'category' => $r['exposure_category'],
                'woundCare' => $r['wound_care'],
                'rig' => (bool) $r['rig_administered'],
                'doses' => $doses[(int) $r['id']] ?? [],
                'nextPepDate' => $r['next_pep_date'],
                'pepStatus' => $r['case_status'],
                'referredTo' => $r['referred_to'],
                'reasonForReferral' => $r['reason_for_referral'],
                'referredBy' => $r['ref_first']
                    ? trim($r['ref_first'] . ' ' . ($r['ref_mi'] ? $r['ref_mi'] . '. ' : '') . $r['ref_last'])
                    : null,
                'purokKey' => $key,
                'purok' => $puroks[$key]['name'],
                '_sort' => (int) $r['patient_id'],
            ];
        }
    }

    private function hydrateReferrals(array &$puroks, string $in, array $params): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT r.*, p.patient_code, p.full_name, p.address, p.contact,
                    pk.purok_key, pk.name AS purok_name,
                    u.first_name AS ref_first, u.middle_initial AS ref_mi, u.last_name AS ref_last
             FROM referrals r
             JOIN patients p ON p.id = r.patient_id
             JOIN puroks pk ON pk.id = r.purok_id
             LEFT JOIN users u ON u.id = r.referred_by_user_id
             WHERE r.deleted_at IS NULL AND r.purok_id IN ($in)
             ORDER BY r.patient_id ASC"
        );
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $r) {
            $key = $r['purok_key'];
            if (!isset($puroks[$key])) {
                continue;
            }
            $puroks[$key]['records'][] = [
                'id' => (int) $r['id'],
                'patient_id' => (int) $r['patient_id'],
                'code' => $r['patient_code'],
                'name' => $r['full_name'],
                'type' => 'Referral',
                'patientType' => $r['patient_type'],
                'address' => $r['address'],
                'contact' => $r['contact'],
                'referredBy' => $r['ref_first']
                    ? trim($r['ref_first'] . ' ' . ($r['ref_mi'] ? $r['ref_mi'] . '. ' : '') . $r['ref_last'])
                    : null,
                'referDate' => $r['refer_date'],
                'referredTo' => $r['facility'],
                'reason' => $r['reason'],
                'referralStatus' => $r['referral_status'],
                'receivedDate' => $r['received_date'],
                'completedDate' => $r['completed_date'],
                'purokKey' => $key,
                'purok' => $puroks[$key]['name'],
                '_sort' => (int) $r['patient_id'],
            ];
        }
    }

    public function overviewFiltered(array $user, array $q): array
    {
        $ctx = $this->filterContext($user, $q);
        $in = $ctx['in'];
        $params = $ctx['params'];
        $start = $ctx['start'];
        $end = $ctx['end'];

        $count = function (string $sql, ?string $dateColumn = null) use ($params, $start, $end): int {
            $dateParams = [];
            if ($dateColumn !== null) {
                [$dateFilter, $dateParams] = $this->dateRangePredicate($dateColumn, $start, $end);
                if ($dateFilter !== '') {
                    $sql .= ' AND ' . $dateFilter;
                }
            }
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_merge($params, $dateParams));
            return (int) $stmt->fetchColumn();
        };

        $patients = $count(
            "SELECT COUNT(*) FROM patients WHERE deleted_at IS NULL AND purok_id IN ($in)",
            'DATE(created_at)'
        );
        $children = $count(
            "SELECT COUNT(*) FROM children WHERE deleted_at IS NULL AND purok_id IN ($in)",
            'DATE(created_at)'
        );
        $mothers = $count(
            "SELECT COUNT(*) FROM maternal_records WHERE deleted_at IS NULL AND purok_id IN ($in)",
            'DATE(created_at)'
        );
        $immunizations = $count(
            "SELECT COUNT(*) FROM immunization_records i JOIN children c ON c.id=i.child_id WHERE c.deleted_at IS NULL AND c.purok_id IN ($in)",
            'COALESCE(i.administered_date, i.scheduled_date, DATE(i.created_at))'
        );
        $bp = $count(
            "SELECT COUNT(*) FROM bp_records b JOIN patients p ON p.id=b.patient_id WHERE p.deleted_at IS NULL AND p.purok_id IN ($in)",
            'b.reading_date'
        );
        $bites = $count(
            "SELECT COUNT(*) FROM animal_bite_cases WHERE deleted_at IS NULL AND purok_id IN ($in)",
            'bite_date'
        );
        $referrals = $count(
            "SELECT COUNT(*) FROM referrals WHERE deleted_at IS NULL AND purok_id IN ($in)",
            'refer_date'
        );
        $today = date('Y-m-d');
        $overdueStmt = $this->pdo->prepare("SELECT
            (SELECT COUNT(*) FROM immunization_records i JOIN children c ON c.id=i.child_id
             WHERE c.deleted_at IS NULL AND c.purok_id IN ($in) AND i.status='scheduled' AND i.scheduled_date IS NOT NULL AND i.scheduled_date < '$today')
            + (SELECT COUNT(*) FROM maternal_records m WHERE m.deleted_at IS NULL AND m.purok_id IN ($in) AND m.next_visit_date IS NOT NULL AND m.next_visit_date < '$today')
            + (SELECT COUNT(*) FROM animal_bite_cases b WHERE b.deleted_at IS NULL AND b.purok_id IN ($in) AND b.case_status <> 'Complete' AND b.next_pep_date IS NOT NULL AND b.next_pep_date < '$today')
            + (SELECT COUNT(*) FROM referrals r WHERE r.deleted_at IS NULL AND r.purok_id IN ($in) AND r.referral_status='Pending')");
        $overdueStmt->execute(array_merge($params, $params, $params, $params));
        $overdue = (int) $overdueStmt->fetchColumn();

        return [
            'totals' => [
                'patients' => $patients, 'children' => $children, 'maternal_records' => $mothers,
                'immunization_records' => $immunizations, 'bp_records' => $bp,
                'animal_bite_cases' => $bites, 'referrals' => $referrals, 'overdue_records' => $overdue,
            ],
            'filters' => ['period' => $q['period'] ?? 'all', 'purok_id' => $q['purok_id'] ?? null, 'start_date' => $start, 'end_date' => $end],
        ];
    }

    public function puroksFiltered(array $user, array $q): array
    {
        $ctx = $this->filterContext($user, $q);
        $in = $ctx['in'];
        $params = $ctx['params'];
        [$patientsDate, $patientsDateParams] = $this->dateRangePredicate('DATE(p.created_at)', $ctx['start'], $ctx['end']);
        [$childrenDate, $childrenDateParams] = $this->dateRangePredicate('DATE(c.created_at)', $ctx['start'], $ctx['end']);
        [$maternalDate, $maternalDateParams] = $this->dateRangePredicate('DATE(m.created_at)', $ctx['start'], $ctx['end']);
        [$bpDate, $bpDateParams] = $this->dateRangePredicate('b.reading_date', $ctx['start'], $ctx['end']);
        [$bitesDate, $bitesDateParams] = $this->dateRangePredicate('b.bite_date', $ctx['start'], $ctx['end']);
        [$referralsDate, $referralsDateParams] = $this->dateRangePredicate('r.refer_date', $ctx['start'], $ctx['end']);
        $withDateFilter = static fn (string $filter): string => $filter === '' ? '' : ' AND ' . $filter;
        $stmt = $this->pdo->prepare(
            "SELECT pk.id, pk.purok_key, pk.name, pk.households,
              (SELECT COUNT(*) FROM patients p WHERE p.deleted_at IS NULL AND p.purok_id=pk.id{$withDateFilter($patientsDate)}) patients,
              (SELECT COUNT(*) FROM children c WHERE c.deleted_at IS NULL AND c.purok_id=pk.id{$withDateFilter($childrenDate)}) children,
              (SELECT COUNT(*) FROM maternal_records m WHERE m.deleted_at IS NULL AND m.purok_id=pk.id{$withDateFilter($maternalDate)}) maternal,
              (SELECT COUNT(*) FROM bp_records b JOIN patients p ON p.id=b.patient_id WHERE p.deleted_at IS NULL AND p.purok_id=pk.id{$withDateFilter($bpDate)}) bp,
              (SELECT COUNT(*) FROM animal_bite_cases b WHERE b.deleted_at IS NULL AND b.purok_id=pk.id{$withDateFilter($bitesDate)}) bites,
              (SELECT COUNT(*) FROM referrals r WHERE r.deleted_at IS NULL AND r.purok_id=pk.id{$withDateFilter($referralsDate)}) referrals
            FROM puroks pk WHERE pk.id IN ($in) ORDER BY pk.name"
        );
        $stmt->execute(array_merge(
            $patientsDateParams,
            $childrenDateParams,
            $maternalDateParams,
            $bpDateParams,
            $bitesDateParams,
            $referralsDateParams,
            $params
        ));
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $pid = (int) $row['id'];
            $today = date('Y-m-d');
            $s = $this->pdo->prepare(
                "SELECT
                 (SELECT COUNT(*) FROM immunization_records i JOIN children c ON c.id=i.child_id
                  WHERE c.deleted_at IS NULL AND c.purok_id=? AND i.status='scheduled' AND i.scheduled_date < '$today')
               +(SELECT COUNT(*) FROM maternal_records m WHERE m.deleted_at IS NULL AND m.purok_id=? AND m.next_visit_date IS NOT NULL AND m.next_visit_date < '$today')
               +(SELECT COUNT(*) FROM animal_bite_cases b WHERE b.deleted_at IS NULL AND b.purok_id=? AND b.case_status<> 'Complete' AND b.next_pep_date IS NOT NULL AND b.next_pep_date < '$today')
               +(SELECT COUNT(*) FROM referrals r WHERE r.deleted_at IS NULL AND r.purok_id=? AND r.referral_status='Pending')"
            );
            $s->execute([$pid, $pid, $pid, $pid]);
            $row['overdue'] = (int) $s->fetchColumn();
        }
        unset($row);
        return ['puroks' => $rows];
    }

    public function immunizationFiltered(array $user, array $q): array
    {
        $ctx = $this->filterContext($user, $q);
        $in = $ctx['in'];
        $params = $ctx['params'];
        $today = date('Y-m-d');
        [$statusDateFilter, $statusDateParams] = $this->dateRangePredicate(
            'COALESCE(i.administered_date, i.scheduled_date, DATE(i.created_at))',
            $ctx['start'],
            $ctx['end']
        );
        $statusSql = "SELECT
            SUM(CASE WHEN i.status='administered' OR i.administered_date IS NOT NULL THEN 1 ELSE 0 END) completed,
            SUM(CASE WHEN i.status='scheduled' AND i.scheduled_date IS NOT NULL AND i.scheduled_date='$today' THEN 1 ELSE 0 END) due,
            SUM(CASE WHEN i.status='scheduled' AND i.scheduled_date IS NOT NULL AND i.scheduled_date<'$today' THEN 1 ELSE 0 END) overdue,
            SUM(CASE WHEN i.status='scheduled' AND i.scheduled_date IS NOT NULL AND i.scheduled_date>'$today' THEN 1 ELSE 0 END) scheduled
          FROM immunization_records i JOIN children c ON c.id=i.child_id
          WHERE c.deleted_at IS NULL AND c.purok_id IN ($in)"
            . ($statusDateFilter === '' ? '' : ' AND ' . $statusDateFilter);
        $s = $this->pdo->prepare($statusSql);
        $s->execute(array_merge($params, $statusDateParams));
        $status = $s->fetch();

        $activitySql = "SELECT DATE_FORMAT(i.administered_date,'%Y-%m') month, COUNT(*) count
          FROM immunization_records i JOIN children c ON c.id=i.child_id
          WHERE c.deleted_at IS NULL AND c.purok_id IN ($in) AND i.administered_date IS NOT NULL";
        $activityParams = $params;
        if ($ctx['start'] !== null && $ctx['end'] !== null) {
            $activitySql .= ' AND i.administered_date BETWEEN ? AND ?';
            $activityParams[] = $ctx['start'];
            $activityParams[] = $ctx['end'];
        }
        $activitySql .= ' GROUP BY DATE_FORMAT(i.administered_date,"%Y-%m") ORDER BY month';
        $a = $this->pdo->prepare($activitySql);
        $a->execute($activityParams);

        $coverageSql = "SELECT pk.name,
          COUNT(DISTINCT c.id) eligible,
          COUNT(DISTINCT CASE WHEN i.status='administered' OR i.administered_date IS NOT NULL THEN c.id END) completed
          FROM puroks pk LEFT JOIN children c ON c.purok_id=pk.id AND c.deleted_at IS NULL"
            . ($ctx['start'] !== null && $ctx['end'] !== null
                ? ' AND DATE(c.created_at) BETWEEN ? AND ?'
                : '')
            . "
          LEFT JOIN immunization_records i ON i.child_id=c.id
          WHERE pk.id IN ($in) GROUP BY pk.id, pk.name ORDER BY pk.name";
        $c = $this->pdo->prepare($coverageSql);
        $c->execute(array_merge($ctx['start'] !== null && $ctx['end'] !== null
            ? [$ctx['start'], $ctx['end']]
            : [], $params));
        $coverage = [];
        foreach ($c->fetchAll() as $row) {
            $eligible = (int) $row['eligible'];
            $completed = (int) $row['completed'];
            $coverage[] = ['purok' => $row['name'], 'eligible_children' => $eligible,
                'completed_children' => $completed, 'coverage_pct' => $eligible ? round($completed / $eligible * 100, 1) : 0];
        }
        return [
            'status' => array_map('intval', $status ?: []),
            'activity' => $a->fetchAll(),
            'coverage' => $coverage,
            'definition' => [
                'metric' => 'Share of children registered in the selected scope with at least one administered immunization record',
                'numerator' => 'Distinct registered children with one or more administered immunization records',
                'denominator' => 'Distinct child records in the selected Purok and date scope',
                'formula' => 'children with at least one administered record / registered children * 100',
                'limitation' => 'This is not completion of the age-appropriate vaccine schedule.',
            ],
        ];
    }

    public function maternalFiltered(array $user, array $q): array
    {
        $ctx = $this->filterContext($user, $q);
        $in = $ctx['in'];
        $params = $ctx['params'];
        $today = date('Y-m-d');
        [$statusDateFilter, $statusDateParams] = $this->dateRangePredicate(
            'DATE(m.created_at)',
            $ctx['start'],
            $ctx['end']
        );
        $statusStmt = $this->pdo->prepare(
            "SELECT SUM(CASE WHEN m.status IN ('completed','Completed','Complete') THEN 1 ELSE 0 END) completed,
                    SUM(CASE WHEN m.status NOT IN ('completed','Completed','Complete') AND m.next_visit_date='$today' THEN 1 ELSE 0 END) due,
                    SUM(CASE WHEN m.status NOT IN ('completed','Completed','Complete') AND m.next_visit_date<'$today' THEN 1 ELSE 0 END) overdue,
                    SUM(CASE WHEN m.status NOT IN ('completed','Completed','Complete') AND (m.next_visit_date IS NULL OR m.next_visit_date>'$today') THEN 1 ELSE 0 END) scheduled
             FROM maternal_records m WHERE m.deleted_at IS NULL AND m.purok_id IN ($in)"
                . ($statusDateFilter === '' ? '' : ' AND ' . $statusDateFilter)
        );
        $statusStmt->execute(array_merge($params, $statusDateParams));
        $visitsSql = "SELECT DATE_FORMAT(pv.visit_date,'%Y-%m') month, COUNT(*) count
                      FROM prenatal_visits pv JOIN maternal_records m ON m.id=pv.maternal_record_id
                      WHERE m.deleted_at IS NULL AND m.purok_id IN ($in)";
        $visitParams = $params;
        if ($ctx['start'] !== null && $ctx['end'] !== null) {
            $visitsSql .= ' AND pv.visit_date BETWEEN ? AND ?';
            $visitParams[] = $ctx['start'];
            $visitParams[] = $ctx['end'];
        }
        $visitsSql .= ' GROUP BY DATE_FORMAT(pv.visit_date,"%Y-%m") ORDER BY month';
        $v = $this->pdo->prepare($visitsSql);
        $v->execute($visitParams);
        $coverageStmt = $this->pdo->prepare(
            "SELECT pk.name,
             COUNT(DISTINCT m.id) maternal_records,
             COUNT(DISTINCT pv.maternal_record_id) monitored_records
             FROM puroks pk LEFT JOIN maternal_records m ON m.purok_id=pk.id AND m.deleted_at IS NULL"
                . ($ctx['start'] !== null && $ctx['end'] !== null
                    ? ' AND DATE(m.created_at) BETWEEN ? AND ?'
                    : '')
                . "
             LEFT JOIN prenatal_visits pv ON pv.maternal_record_id=m.id
             WHERE pk.id IN ($in) GROUP BY pk.id,pk.name ORDER BY pk.name"
        );
        $coverageStmt->execute(array_merge($ctx['start'] !== null && $ctx['end'] !== null
            ? [$ctx['start'], $ctx['end']]
            : [], $params));
        $coverage = [];
        foreach ($coverageStmt->fetchAll() as $row) {
            $total = (int) $row['maternal_records'];
            $monitored = (int) $row['monitored_records'];
            $coverage[] = ['purok' => $row['name'], 'maternal_records' => $total,
                'monitored_records' => $monitored, 'coverage_pct' => $total ? round($monitored / $total * 100, 1) : 0];
        }
        return ['status' => array_map('intval', $statusStmt->fetch()), 'activity' => $v->fetchAll(), 'coverage' => $coverage];
    }

    public function bloodPressureFiltered(array $user, array $q): array
    {
        $ctx = $this->filterContext($user, $q);
        $in = $ctx['in'];
        $params = $ctx['params'];
        $monthlySql = "SELECT DATE_FORMAT(b.reading_date,'%Y-%m') month, COUNT(*) count
                       FROM bp_records b JOIN patients p ON p.id=b.patient_id
                       WHERE p.deleted_at IS NULL AND p.purok_id IN ($in)";
        $monthlyParams = $params;
        if ($ctx['start'] !== null && $ctx['end'] !== null) {
            $monthlySql .= ' AND b.reading_date BETWEEN ? AND ?';
            $monthlyParams[] = $ctx['start'];
            $monthlyParams[] = $ctx['end'];
        }
        $monthlySql .= ' GROUP BY DATE_FORMAT(b.reading_date,"%Y-%m") ORDER BY month';
        $m = $this->pdo->prepare($monthlySql);
        $m->execute($monthlyParams);
        $purokDateFilter = '';
        $purokDateParams = [];
        if ($ctx['start'] !== null && $ctx['end'] !== null) {
            $purokDateFilter = ' AND b.reading_date BETWEEN ? AND ?';
            $purokDateParams = [$ctx['start'], $ctx['end']];
        }
        $p = $this->pdo->prepare(
            "SELECT pk.name, COUNT(b.id) count FROM puroks pk
             LEFT JOIN patients p ON p.purok_id=pk.id AND p.deleted_at IS NULL
             LEFT JOIN bp_records b ON b.patient_id=p.id$purokDateFilter
             WHERE pk.id IN ($in) GROUP BY pk.id,pk.name ORDER BY pk.name"
        );
        $p->execute(array_merge($purokDateParams, $params));
        $attentionDateFilter = '';
        $attentionDateParams = [];
        if ($ctx['start'] !== null && $ctx['end'] !== null) {
            $attentionDateFilter = ' AND b.reading_date BETWEEN ? AND ?';
            $attentionDateParams = [$ctx['start'], $ctx['end']];
        }
        $attention = $this->pdo->prepare(
            "SELECT SUM(CASE WHEN b.systolic>=140 OR b.diastolic>=90 THEN 1 ELSE 0 END) attention,
                    COUNT(*) total
             FROM bp_records b JOIN patients p ON p.id=b.patient_id
             WHERE p.deleted_at IS NULL AND p.purok_id IN ($in)$attentionDateFilter"
        );
        $attention->execute(array_merge($params, $attentionDateParams));
        return ['monthly' => $m->fetchAll(), 'by_purok' => $p->fetchAll(),
            'attention' => array_map('intval', $attention->fetch())];
    }

    public function animalBiteFiltered(array $user, array $q): array
    {
        $ctx = $this->filterContext($user, $q);
        $in = $ctx['in'];
        $params = $ctx['params'];
        $casesSql = "SELECT DATE_FORMAT(bite_date,'%Y-%m') month, COUNT(*) count
                     FROM animal_bite_cases WHERE deleted_at IS NULL AND purok_id IN ($in)";
        $caseParams = $params;
        if ($ctx['start'] !== null && $ctx['end'] !== null) {
            $casesSql .= ' AND bite_date BETWEEN ? AND ?';
            $caseParams[] = $ctx['start'];
            $caseParams[] = $ctx['end'];
        }
        $casesSql .= ' GROUP BY DATE_FORMAT(bite_date,"%Y-%m") ORDER BY month';
        $monthly = $this->pdo->prepare($casesSql);
        $monthly->execute($caseParams);
        $purokDateFilter = '';
        $purokDateParams = [];
        if ($ctx['start'] !== null && $ctx['end'] !== null) {
            $purokDateFilter = ' AND b.bite_date BETWEEN ? AND ?';
            $purokDateParams = [$ctx['start'], $ctx['end']];
        }
        $purok = $this->pdo->prepare(
            "SELECT pk.name, COUNT(b.id) count FROM puroks pk
             LEFT JOIN animal_bite_cases b ON b.purok_id=pk.id AND b.deleted_at IS NULL$purokDateFilter
             WHERE pk.id IN ($in) GROUP BY pk.id,pk.name ORDER BY pk.name"
        );
        $purok->execute(array_merge($purokDateParams, $params));
        $referralDateFilter = '';
        $referralDateParams = [];
        if ($ctx['start'] !== null && $ctx['end'] !== null) {
            $referralDateFilter = ' AND refer_date BETWEEN ? AND ?';
            $referralDateParams = [$ctx['start'], $ctx['end']];
        }
        $referral = $this->pdo->prepare(
            "SELECT COALESCE(NULLIF(TRIM(referral_status), ''), 'Unspecified') status, COUNT(*) count FROM referrals
             WHERE deleted_at IS NULL AND purok_id IN ($in)$referralDateFilter
             GROUP BY COALESCE(NULLIF(TRIM(referral_status), ''), 'Unspecified')"
        );
        $referral->execute(array_merge($params, $referralDateParams));
        $today = date('Y-m-d');
        $pepDateFilter = '';
        $pepDateParams = [];
        if ($ctx['start'] !== null && $ctx['end'] !== null) {
            $pepDateFilter = ' AND bite_date BETWEEN ? AND ?';
            $pepDateParams = [$ctx['start'], $ctx['end']];
        }
        $pep = $this->pdo->prepare(
            "SELECT SUM(CASE WHEN case_status='Complete' THEN 1 ELSE 0 END) completed,
                    SUM(CASE WHEN case_status<> 'Complete' AND next_pep_date='$today' THEN 1 ELSE 0 END) due,
                    SUM(CASE WHEN case_status<> 'Complete' AND next_pep_date<'$today' THEN 1 ELSE 0 END) overdue,
                    SUM(CASE WHEN case_status<> 'Complete' AND (next_pep_date IS NULL OR next_pep_date>'$today') THEN 1 ELSE 0 END) pending
             FROM animal_bite_cases WHERE deleted_at IS NULL AND purok_id IN ($in)$pepDateFilter"
        );
        $pep->execute(array_merge($params, $pepDateParams));
        return ['monthly' => $monthly->fetchAll(), 'by_purok' => $purok->fetchAll(),
            'referral_status' => $referral->fetchAll(), 'pep_status' => array_map('intval', $pep->fetch())];
    }

    public function bhwWorkloadFiltered(array $user, array $q): array
    {
        $ctx = $this->filterContext($user, $q);
        $ids = $ctx['ids'];
        if ($ids === []) return ['workload' => []];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $today = date('Y-m-d');
        $sql = "SELECT u.id,u.username,u.first_name,u.middle_initial,u.last_name,
          COUNT(DISTINCT bp.purok_id) assigned_puroks,
          (SELECT COUNT(*) FROM children c JOIN bhw_puroks ab ON ab.purok_id=c.purok_id
           WHERE ab.bhw_id=u.id AND ab.purok_id IN ($in) AND c.deleted_at IS NULL AND c.next_visit_date<'$today') overdue_children,
          (SELECT COUNT(*) FROM maternal_records m JOIN bhw_puroks ab ON ab.purok_id=m.purok_id
           WHERE ab.bhw_id=u.id AND ab.purok_id IN ($in) AND m.deleted_at IS NULL AND m.next_visit_date<'$today') overdue_maternal,
          (SELECT COUNT(*) FROM referrals r JOIN bhw_puroks ab ON ab.purok_id=r.purok_id
           WHERE ab.bhw_id=u.id AND ab.purok_id IN ($in) AND r.deleted_at IS NULL AND r.referral_status IN ('Created','Pending')) pending_referrals
          FROM users u JOIN bhw_puroks bp ON bp.bhw_id=u.id
          WHERE u.deleted_at IS NULL AND u.status='active' AND u.role='bhw' AND bp.purok_id IN ($in)
          GROUP BY u.id,u.username,u.first_name,u.middle_initial,u.last_name ORDER BY u.last_name,u.first_name";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge($ids, $ids, $ids, $ids));
        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $overdue = (int) $row['overdue_children'] + (int) $row['overdue_maternal'];
            $pending = (int) $row['pending_referrals'];
            $rows[] = [
                'name' => trim($row['first_name'].' '.($row['middle_initial'] ? $row['middle_initial'].'. ' : '').$row['last_name']),
                'assigned_puroks' => (int) $row['assigned_puroks'],
                'overdue_children' => (int) $row['overdue_children'],
                'overdue_maternal' => (int) $row['overdue_maternal'],
                'pending_referrals' => $pending,
                'workload_score' => $overdue + $pending,
            ];
        }
        return ['workload' => $rows,
            'definition' => 'Workload score = overdue child/maternal follow-ups + pending referrals. It excludes completed historical records.'];
    }

    public function prescriptiveFiltered(array $user, array $q): array
    {
        $ctx = $this->filterContext($user, $q);
        $immunization = $this->immunizationFiltered($user, $q);
        $maternal = $this->maternalFiltered($user, $q);
        $bite = $this->animalBiteFiltered($user, $q);
        $bhw = $this->bhwWorkloadFiltered($user, $q);
        $recommendations = [];
        $overdueImm = (int) ($immunization['status']['overdue'] ?? 0);
        if ($overdueImm >= 5) {
            $recommendations[] = ['condition' => 'Overdue immunization count reached 5 or more',
                'metric' => $overdueImm, 'action' => 'Prioritize immunization follow-up in the selected Purok scope.'];
        }
        $overdueMaternal = (int) ($maternal['status']['overdue'] ?? 0);
        if ($overdueMaternal >= 3) {
            $recommendations[] = ['condition' => 'Overdue maternal follow-ups reached 3 or more',
                'metric' => $overdueMaternal, 'action' => 'Schedule maternal monitoring follow-up visits.'];
        }
        $pendingReferrals = 0;
        foreach ($bite['referral_status'] as $row) {
            if (in_array(strtolower((string) $row['status']), ['created', 'pending'], true)) {
                $pendingReferrals += (int) $row['count'];
            }
        }
        if ($pendingReferrals >= 1) {
            $recommendations[] = ['condition' => 'One or more referrals remain pending',
                'metric' => $pendingReferrals, 'action' => 'Review and follow up on pending referrals.'];
        }
        $scores = array_column($bhw['workload'], 'workload_score');
        if ($scores !== []) {
            $highest = max($scores);
            $average = array_sum($scores) / count($scores);
            if ($highest >= 10 && $highest > $average * 1.5) {
                $recommendations[] = ['condition' => 'A BHW workload score is at least 10 and over 1.5 times the BHW average',
                    'metric' => ['highest' => $highest, 'average' => round($average, 1)],
                    'action' => 'Review workload distribution and assign operational support.'];
            }
        }
        return ['recommendations' => $recommendations];
    }

    public function overview(array $user): array
    {
        $purokIds = Rbac::allowedPurokIds($user);
        [$in, $params] = $this->inClause($purokIds);

        $one = function (string $sql) use ($in, $params): int {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return (int) $stmt->fetchColumn();
        };

        $children = $one("SELECT COUNT(*) FROM children WHERE deleted_at IS NULL AND purok_id IN ($in)");
        $mothers = $one("SELECT COUNT(*) FROM maternal_records WHERE deleted_at IS NULL AND purok_id IN ($in)");
        $bites = $one("SELECT COUNT(*) FROM animal_bite_cases WHERE deleted_at IS NULL AND purok_id IN ($in)");
        $referrals = $one("SELECT COUNT(*) FROM referrals WHERE deleted_at IS NULL AND purok_id IN ($in)");
        $immunizations = $one(
            "SELECT COUNT(*) FROM immunization_records i JOIN children c ON c.id = i.child_id
             WHERE c.deleted_at IS NULL AND c.purok_id IN ($in)"
        );

        $vaccines = [];
        $vStmt = $this->pdo->prepare(
            "SELECT i.vaccine, COUNT(*) AS doses, COUNT(DISTINCT i.child_id) AS children
             FROM immunization_records i JOIN children c ON c.id = i.child_id
             WHERE c.deleted_at IS NULL AND c.purok_id IN ($in)
             GROUP BY i.vaccine ORDER BY i.vaccine"
        );
        $vStmt->execute($params);
        foreach ($vStmt->fetchAll() as $row) {
            $vaccines[$row['vaccine']] = [
                'doses' => (int) $row['doses'],
                'children' => (int) $row['children'],
                'coverage_pct' => $children > 0 ? round(((int) $row['children'] / $children) * 100, 1) : 0,
            ];
        }

        $biteStatus = $this->groupCount(
            "SELECT case_status AS k, COUNT(*) AS c FROM animal_bite_cases
             WHERE deleted_at IS NULL AND purok_id IN ($in) GROUP BY case_status",
            $params
        );
        $referralStatus = $this->groupCount(
            "SELECT referral_status AS k, COUNT(*) AS c FROM referrals
             WHERE deleted_at IS NULL AND purok_id IN ($in) GROUP BY referral_status",
            $params
        );

        return [
            'totals' => [
                'children' => $children,
                'mothers' => $mothers,
                'animal_bites' => $bites,
                'referrals' => $referrals,
                'immunizations' => $immunizations,
                'puroks' => count($purokIds),
            ],
            'vaccines' => $vaccines,
            'bite_status' => $biteStatus,
            'referral_status' => $referralStatus,
        ];
    }

    private function groupCount(string $sql, array $params): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[$row['k']] = (int) $row['c'];
        }
        return $out;
    }

    public function reportsSummary(array $user): array
    {
        $overview = $this->overview($user);
        $purokIds = Rbac::allowedPurokIds($user);
        [$in, $params] = $this->inClause($purokIds);
        $stmt = $this->pdo->prepare(
            "SELECT pk.purok_key, pk.name,
                    (SELECT COUNT(*) FROM children c WHERE c.purok_id = pk.id AND c.deleted_at IS NULL) AS children,
                    (SELECT COUNT(*) FROM maternal_records m WHERE m.purok_id = pk.id AND m.deleted_at IS NULL) AS mothers,
                    (SELECT COUNT(*) FROM animal_bite_cases b WHERE b.purok_id = pk.id AND b.deleted_at IS NULL) AS animal_bites,
                    (SELECT COUNT(*) FROM referrals r WHERE r.purok_id = pk.id AND r.deleted_at IS NULL) AS referrals
             FROM puroks pk WHERE pk.id IN ($in) ORDER BY pk.name"
        );
        $stmt->execute($params);
        return ['overview' => $overview, 'puroks' => $stmt->fetchAll()];
    }

    public function reportsVaccines(array $user): array
    {
        return $this->overview($user)['vaccines'];
    }

    public function reportsMaternal(array $user): array
    {
        $purokIds = Rbac::allowedPurokIds($user);
        [$in, $params] = $this->inClause($purokIds);
        $stmt = $this->pdo->prepare(
            "SELECT m.status, COUNT(*) AS c FROM maternal_records m
             WHERE m.deleted_at IS NULL AND m.purok_id IN ($in) GROUP BY m.status"
        );
        $stmt->execute($params);
        $statuses = [];
        foreach ($stmt->fetchAll() as $row) {
            $statuses[$row['status'] ?? 'Unknown'] = (int) $row['c'];
        }
        $bpStmt = $this->pdo->prepare(
            "SELECT b.systolic, b.diastolic FROM bp_records b JOIN patients p ON p.id = b.patient_id
             WHERE p.purok_id IN ($in)"
        );
        $bpStmt->execute($params);
        $bp = ['Normal' => 0, 'Elevated' => 0, 'Stage 1' => 0, 'Stage 2' => 0];
        foreach ($bpStmt->fetchAll() as $r) {
            $sys = (int) $r['systolic'];
            $dia = (int) $r['diastolic'];
            if ($sys >= 140 || $dia >= 90) {
                $bp['Stage 2']++;
            } elseif ($sys >= 130 || $dia >= 80) {
                $bp['Stage 1']++;
            } elseif ($sys >= 120) {
                $bp['Elevated']++;
            } else {
                $bp['Normal']++;
            }
        }
        return ['statuses' => $statuses, 'bp_classification' => $bp];
    }

    public function reportsBitesReferrals(array $user): array
    {
        $overview = $this->overview($user);
        return [
            'bite_status' => $overview['bite_status'],
            'referral_status' => $overview['referral_status'],
        ];
    }
}
