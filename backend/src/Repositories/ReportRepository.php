<?php
declare(strict_types=1);

namespace EBH\Repositories;

use Rbac;

final class ReportRepository extends BaseRepository
{
    private function context(array $user, array $q): array
    {
        $ids = Rbac::allowedPurokIds($user);
        if (!empty($q['purok_id'])) {
            $requested = (int) $q['purok_id'];
            Rbac::assertPurok($user, $requested);
            $ids = [$requested];
        }
        [$start, $end] = $this->dateRange($q);
        if ($ids === []) return ['in' => '0', 'params' => [], 'start' => $start, 'end' => $end];
        $in = implode(',', array_fill(0, count($ids), '?'));
        return ['in' => $in, 'params' => $ids, 'start' => $start, 'end' => $end];
    }

    private function scopedRows(array $user, array $q, string $sql, array $sqlParams = [], ?string $dateColumn = null): array
    {
        $ctx = $this->context($user, $q);
        $sql = str_replace(':scope', $ctx['in'], $sql);
        $dateParams = [];
        if ($dateColumn !== null) {
            [$dateFilter, $dateParams] = $this->dateRangePredicate($dateColumn, $ctx['start'], $ctx['end']);
            if ($dateFilter !== '') {
                $orderPosition = stripos($sql, ' ORDER BY ');
                if ($orderPosition === false) {
                    throw new \LogicException('Date-filtered report query must include an ORDER BY clause.');
                }
                $sql = substr($sql, 0, $orderPosition) . ' AND ' . $dateFilter . substr($sql, $orderPosition);
            }
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge($ctx['params'], $dateParams, $sqlParams));
        return $stmt->fetchAll();
    }

    public function patients(array $user, array $q): array
    {
        $rows = $this->scopedRows($user, $q,
            "SELECT p.patient_code,p.full_name,p.sex,p.birth_date,p.contact,p.address,p.patient_type,
                    pk.purok_key,pk.name purok_name,p.created_at
             FROM patients p LEFT JOIN puroks pk ON pk.id=p.purok_id
             WHERE p.deleted_at IS NULL AND p.purok_id IN (:scope) ORDER BY p.full_name",
            [],
            'DATE(p.created_at)');
        return ['title'=>'Patient Report','columns'=>['patient_code','full_name','sex','birth_date','contact','address','patient_type','purok_name','created_at'],'rows'=>$rows];
    }

    public function maternal(array $user, array $q): array
    {
        $rows = $this->scopedRows($user, $q,
            "SELECT m.maternal_code,p.full_name,p.birth_date,m.status,m.last_visit_date,m.next_visit_date,
                    pk.name purok_name,pv.visit_date,pv.weight_kg,pv.bp_systolic,pv.bp_diastolic,pv.pulse_rate,pv.temperature_c,pv.tt_dose,pv.iron
             FROM maternal_records m JOIN patients p ON p.id=m.patient_id JOIN puroks pk ON pk.id=m.purok_id
             LEFT JOIN prenatal_visits pv ON pv.id=(SELECT MAX(pv2.id) FROM prenatal_visits pv2 WHERE pv2.maternal_record_id=m.id)
             WHERE m.deleted_at IS NULL AND m.purok_id IN (:scope) ORDER BY p.full_name",
            [],
            'DATE(m.created_at)');
        return ['title'=>'Maternal Report','columns'=>['maternal_code','full_name','birth_date','status','last_visit_date','next_visit_date','purok_name','visit_date','weight_kg','bp_systolic','bp_diastolic','pulse_rate','temperature_c','tt_dose','iron'],'rows'=>$rows];
    }

    public function immunization(array $user, array $q): array
    {
        $rows = $this->scopedRows($user, $q,
            "SELECT p.patient_code,p.full_name,c.birth_date,c.sex,i.vaccine,i.dose,i.scheduled_date,i.administered_date,i.status,i.notes,pk.name purok_name
             FROM immunization_records i JOIN children c ON c.id=i.child_id JOIN patients p ON p.id=c.patient_id JOIN puroks pk ON pk.id=c.purok_id
             WHERE c.deleted_at IS NULL AND c.purok_id IN (:scope) ORDER BY i.scheduled_date DESC,p.full_name",
            [],
            'COALESCE(i.administered_date, i.scheduled_date, DATE(i.created_at))');
        return ['title'=>'Immunization Report','columns'=>['patient_code','full_name','birth_date','sex','vaccine','dose','scheduled_date','administered_date','status','notes','purok_name'],'rows'=>$rows];
    }

    public function bloodPressure(array $user, array $q): array
    {
        $rows = $this->scopedRows($user, $q,
            "SELECT p.patient_code,p.full_name,b.reading_date,b.systolic,b.diastolic,b.pulse,b.notes,pk.name purok_name,
                    CASE WHEN b.systolic>=140 OR b.diastolic>=90 THEN 'Requires monitoring' ELSE 'No elevated range recorded' END monitoring_indicator
             FROM bp_records b JOIN patients p ON p.id=b.patient_id JOIN puroks pk ON pk.id=p.purok_id
             WHERE p.deleted_at IS NULL AND p.purok_id IN (:scope) ORDER BY b.reading_date DESC,p.full_name",
            [],
            'b.reading_date');
        return ['title'=>'BP Monitoring Report','columns'=>['patient_code','full_name','reading_date','systolic','diastolic','pulse','notes','purok_name','monitoring_indicator'],'rows'=>$rows];
    }

    public function animalBites(array $user, array $q): array
    {
        $rows = $this->scopedRows($user, $q,
            "SELECT b.id,p.patient_code,p.full_name,b.bite_date,b.age_years,b.animal_type,b.animal_status,b.exposure_category,b.next_pep_date,b.case_status,b.referred_to,pk.name purok_name
             FROM animal_bite_cases b JOIN patients p ON p.id=b.patient_id JOIN puroks pk ON pk.id=b.purok_id
             WHERE b.deleted_at IS NULL AND b.purok_id IN (:scope) ORDER BY b.bite_date DESC,p.full_name",
            [],
            'b.bite_date');
        return ['title'=>'Animal Bite Report','columns'=>['id','patient_code','full_name','bite_date','age_years','animal_type','animal_status','exposure_category','next_pep_date','case_status','referred_to','purok_name'],'rows'=>$rows];
    }

    public function referrals(array $user, array $q): array
    {
        $rows = $this->scopedRows($user, $q,
            "SELECT r.referral_code,r.patient_type,r.refer_date,r.facility,r.reason,r.referral_status,r.received_date,r.completed_date,p.full_name,pk.name purok_name
             FROM referrals r JOIN patients p ON p.id=r.patient_id JOIN puroks pk ON pk.id=r.purok_id
             WHERE r.deleted_at IS NULL AND r.purok_id IN (:scope) ORDER BY r.refer_date DESC,p.full_name",
            [],
            'r.refer_date');
        return ['title'=>'Referral Report','columns'=>['referral_code','patient_type','refer_date','facility','reason','referral_status','received_date','completed_date','full_name','purok_name'],'rows'=>$rows];
    }

    public function puroks(array $user, array $q): array
    {
        $ctx = $this->context($user, $q);
        [$patientsDate, $patientsDateParams] = $this->dateRangePredicate('DATE(p.created_at)', $ctx['start'], $ctx['end']);
        [$childrenDate, $childrenDateParams] = $this->dateRangePredicate('DATE(c.created_at)', $ctx['start'], $ctx['end']);
        [$maternalDate, $maternalDateParams] = $this->dateRangePredicate('DATE(m.created_at)', $ctx['start'], $ctx['end']);
        [$bitesDate, $bitesDateParams] = $this->dateRangePredicate('b.bite_date', $ctx['start'], $ctx['end']);
        $filter = static fn (string $condition): string => $condition === '' ? '' : ' AND ' . $condition;
        $stmt = $this->pdo->prepare(
            "SELECT pk.purok_key,pk.name,pk.households,pk.status,
             (SELECT COUNT(*) FROM patients p WHERE p.deleted_at IS NULL AND p.purok_id=pk.id{$filter($patientsDate)}) patient_count,
             (SELECT COUNT(*) FROM children c WHERE c.deleted_at IS NULL AND c.purok_id=pk.id{$filter($childrenDate)}) child_count,
             (SELECT COUNT(*) FROM maternal_records m WHERE m.deleted_at IS NULL AND m.purok_id=pk.id{$filter($maternalDate)}) maternal_count,
             (SELECT COUNT(*) FROM animal_bite_cases b WHERE b.deleted_at IS NULL AND b.purok_id=pk.id{$filter($bitesDate)}) bite_count
             FROM puroks pk WHERE pk.id IN ({$ctx['in']}) ORDER BY pk.name"
        );
        $stmt->execute(array_merge(
            $patientsDateParams,
            $childrenDateParams,
            $maternalDateParams,
            $bitesDateParams,
            $ctx['params']
        ));
        $rows = $stmt->fetchAll();
        return ['title'=>'Purok Report','columns'=>['purok_key','name','households','status','patient_count','child_count','maternal_count','bite_count'],'rows'=>$rows];
    }

    public function followUps(array $user, array $q): array
    {
        $rows = $this->scopedRows($user, $q,
            "SELECT fr.follow_up_date,p.full_name,pk.name purok_name,fr.category,fr.reason,fr.action_taken,fr.outcome,fr.notes,fr.status,
                    CONCAT_WS(' ',u.first_name,u.middle_initial,u.last_name) bhw_name
             FROM follow_up_records fr JOIN patients p ON p.id=fr.patient_id JOIN puroks pk ON pk.id=fr.purok_id
             LEFT JOIN users u ON u.id=fr.bhw_id
             WHERE fr.purok_id IN (:scope) ORDER BY fr.follow_up_date DESC,p.full_name",
            [],
            'fr.follow_up_date');
        return ['title'=>'Follow-up Report','columns'=>['follow_up_date','full_name','purok_name','category','reason','action_taken','outcome','notes','status','bhw_name'],'rows'=>$rows];
    }

    public function bhwWorkload(array $user, array $q): array
    {
        $ctx = $this->context($user, $q);
        $today = date('Y-m-d');
        $sql = "SELECT u.username,CONCAT_WS(' ',u.first_name,u.middle_initial,u.last_name) bhw_name,
                COUNT(DISTINCT bp.purok_id) assigned_puroks,
                (SELECT COUNT(*) FROM children c JOIN bhw_puroks ab ON ab.purok_id=c.purok_id WHERE ab.bhw_id=u.id AND ab.purok_id IN ({$ctx['in']}) AND c.deleted_at IS NULL AND c.next_visit_date<'$today') overdue_children,
                (SELECT COUNT(*) FROM maternal_records m JOIN bhw_puroks ab ON ab.purok_id=m.purok_id WHERE ab.bhw_id=u.id AND ab.purok_id IN ({$ctx['in']}) AND m.deleted_at IS NULL AND m.next_visit_date<'$today') overdue_maternal,
                (SELECT COUNT(*) FROM children c JOIN bhw_puroks ab ON ab.purok_id=c.purok_id WHERE ab.bhw_id=u.id AND ab.purok_id IN ({$ctx['in']}) AND c.deleted_at IS NULL) active_children,
                (SELECT COUNT(*) FROM referrals r JOIN bhw_puroks ab ON ab.purok_id=r.purok_id WHERE ab.bhw_id=u.id AND ab.purok_id IN ({$ctx['in']}) AND r.deleted_at IS NULL AND r.referral_status IN ('Created','Pending')) pending_referrals
                FROM users u JOIN bhw_puroks bp ON bp.bhw_id=u.id
                WHERE u.role='bhw' AND u.deleted_at IS NULL AND u.status='active' AND bp.purok_id IN ({$ctx['in']})
                GROUP BY u.id,u.username,u.first_name,u.middle_initial,u.last_name ORDER BY u.last_name";
        $params = array_merge($ctx['params'], $ctx['params'], $ctx['params'], $ctx['params'], $ctx['params']);
        $stmt=$this->pdo->prepare($sql);$stmt->execute($params);
        $rows=$stmt->fetchAll();
        foreach($rows as &$r){$r['workload_score']=(int)$r['overdue_children']+(int)$r['overdue_maternal']+(int)$r['pending_referrals'];}
        unset($r);
        return ['title'=>'BHW Workload Report','columns'=>['username','bhw_name','assigned_puroks','overdue_children','overdue_maternal','active_children','pending_referrals','workload_score'],'rows'=>$rows];
    }
}
