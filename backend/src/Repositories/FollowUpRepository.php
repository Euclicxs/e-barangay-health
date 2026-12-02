<?php
declare(strict_types=1);

namespace EBH\Repositories;

use Rbac;
use Response;
use Audit;

final class FollowUpRepository extends BaseRepository
{
    private function scope(array $user): array
    {
        return Rbac::scopeClause($user, 'purok_id');
    }

    public function queue(array $user, array $q): array
    {
        $date = $this->nullableDate($q['date'] ?? null) ?: date('Y-m-d');
        $purokId = (int) ($q['purok_id'] ?? 0);
        if ($purokId > 0) Rbac::assertPurok($user, $purokId);

        $allowed = Rbac::allowedPurokIds($user);
        if ($purokId > 0) $allowed = [$purokId];
        if ($allowed === []) return ['items' => [], 'summary' => $this->emptySummary()];

        $in = implode(',', array_fill(0, count($allowed), '?'));
        $items = [];

        $stmt = $this->pdo->prepare(
            "SELECT m.id,m.patient_id,m.purok_id,m.next_visit_date,p.full_name,
                    pk.name purok_name,u.first_name,u.middle_initial,u.last_name
             FROM maternal_records m JOIN patients p ON p.id=m.patient_id
             JOIN puroks pk ON pk.id=m.purok_id
             LEFT JOIN bhw_puroks bp ON bp.purok_id=m.purok_id
             LEFT JOIN users u ON u.id=bp.bhw_id
             WHERE m.deleted_at IS NULL AND m.purok_id IN ($in)
               AND m.next_visit_date IS NOT NULL
               AND m.next_visit_date <= DATE_ADD(?, INTERVAL 30 DAY)"
        );
        $stmt->execute(array_merge($allowed, [$date]));
        foreach ($stmt->fetchAll() as $r) {
            $due = (string) $r['next_visit_date'];
            $status = $due < $date ? 'Overdue' : ($due === $date ? 'Due Today' : 'Upcoming');
            $items[] = $this->item((int)$r['patient_id'],(int)$r['id'],'Maternal',(int)$r['purok_id'],$r['purok_name'],$r['full_name'],
                'Prenatal follow-up',$due,$status,$status==='Overdue'?'High':($status==='Due Today'?'High':'Medium'),
                $this->assignedName($r));
        }

        $stmt = $this->pdo->prepare(
            "SELECT i.id,i.child_id,i.scheduled_date,i.vaccine,i.status,c.patient_id,c.purok_id,p.full_name,
                    pk.name purok_name,u.first_name,u.middle_initial,u.last_name
             FROM immunization_records i JOIN children c ON c.id=i.child_id
             JOIN patients p ON p.id=c.patient_id JOIN puroks pk ON pk.id=c.purok_id
             LEFT JOIN bhw_puroks bp ON bp.purok_id=c.purok_id LEFT JOIN users u ON u.id=bp.bhw_id
             WHERE c.deleted_at IS NULL AND c.purok_id IN ($in)
               AND i.status='scheduled' AND i.scheduled_date IS NOT NULL
               AND i.scheduled_date <= DATE_ADD(?, INTERVAL 30 DAY)"
        );
        $stmt->execute(array_merge($allowed, [$date]));
        foreach ($stmt->fetchAll() as $r) {
            $due=(string)$r['scheduled_date'];
            $status=$due<$date?'Overdue':($due=== $date?'Due Today':'Upcoming');
            $items[]=$this->item((int)$r['patient_id'],(int)$r['id'],'Immunization',(int)$r['purok_id'],$r['purok_name'],$r['full_name'],
                $r['vaccine'].' vaccine follow-up',$due,$status,$status==='Overdue'?'High':($status==='Due Today'?'High':'Medium'),
                $this->assignedName($r));
        }

        $stmt=$this->pdo->prepare(
            "SELECT b.id,b.patient_id,b.reading_date,b.systolic,b.diastolic,p.full_name,p.purok_id,
                    pk.name purok_name,u.first_name,u.middle_initial,u.last_name
             FROM bp_records b JOIN patients p ON p.id=b.patient_id JOIN puroks pk ON pk.id=p.purok_id
             LEFT JOIN bhw_puroks bp ON bp.purok_id=p.purok_id LEFT JOIN users u ON u.id=bp.bhw_id
             WHERE p.deleted_at IS NULL AND p.purok_id IN ($in)
               AND (b.systolic>=140 OR b.diastolic>=90)
               AND NOT EXISTS (
                 SELECT 1 FROM follow_up_records fr
                 WHERE fr.category='BP' AND fr.source_entity_type='bp'
                   AND fr.source_entity_id=b.id AND fr.patient_id=b.patient_id
                   AND fr.status='Completed'
               )"
        );
        $stmt->execute($allowed);
        foreach($stmt->fetchAll() as $r){
            $items[]=$this->item((int)$r['patient_id'],(int)$r['id'],'BP',(int)$r['purok_id'],$r['purok_name'],$r['full_name'],
                'BP reading requires operational monitoring',(string)$r['reading_date'],'Monitoring','High',$this->assignedName($r));
        }

        $stmt=$this->pdo->prepare(
            "SELECT b.id,b.patient_id,b.purok_id,b.next_pep_date,p.full_name,pk.name purok_name,
                    u.first_name,u.middle_initial,u.last_name
             FROM animal_bite_cases b JOIN patients p ON p.id=b.patient_id JOIN puroks pk ON pk.id=b.purok_id
             LEFT JOIN bhw_puroks bp ON bp.purok_id=b.purok_id LEFT JOIN users u ON u.id=bp.bhw_id
             WHERE b.deleted_at IS NULL AND b.purok_id IN ($in)
               AND b.case_status<> 'Complete'"
        );
        $stmt->execute($allowed);
        foreach($stmt->fetchAll() as $r){
            $due=$r['next_pep_date']?(string)$r['next_pep_date']:null;
            $status=$due===null?'Pending PEP':($due<$date?'Overdue':($due=== $date?'Due Today':'Upcoming'));
            $items[]=$this->item((int)$r['patient_id'],(int)$r['id'],'Animal Bite',(int)$r['purok_id'],$r['purok_name'],$r['full_name'],
                'Pending PEP/follow-up',$due,$status,$status==='Overdue'||$status==='Due Today'?'High':'Medium',$this->assignedName($r));
        }

        $stmt=$this->pdo->prepare(
            "SELECT r.id,r.patient_id,r.purok_id,r.refer_date,p.full_name,pk.name purok_name,
                    u.first_name,u.middle_initial,u.last_name
             FROM referrals r JOIN patients p ON p.id=r.patient_id JOIN puroks pk ON pk.id=r.purok_id
             LEFT JOIN bhw_puroks bp ON bp.purok_id=r.purok_id LEFT JOIN users u ON u.id=bp.bhw_id
             WHERE r.deleted_at IS NULL AND r.purok_id IN ($in)
               AND r.referral_status IN ('Created','Pending')"
        );
        $stmt->execute($allowed);
        foreach($stmt->fetchAll() as $r){
            $items[]=$this->item((int)$r['patient_id'],(int)$r['id'],'Referral',(int)$r['purok_id'],$r['purok_name'],$r['full_name'],
                'Pending referral',(string)$r['refer_date'],'Pending','High',$this->assignedName($r));
        }

        usort($items,fn($a,$b)=>[$this->priorityRank($a['priority']),$a['due_date']??'9999']<=>[$this->priorityRank($b['priority']),$b['due_date']??'9999']);
        return ['items'=>$items,'summary'=>$this->summary($items,$date,$allowed)];
    }

    private function assignedName(array $r): ?string
    {
        if(empty($r['first_name'])) return null;
        return trim($r['first_name'].' '.(!empty($r['middle_initial'])?$r['middle_initial'].'. ':'').$r['last_name']);
    }

    private function item(int $patientId,int $entityId,string $category,int $purokId,string $purok,string $patient,string $reason,?string $due,string $status,string $priority,?string $bhw): array
    {
        return ['patient_id'=>$patientId,'entity_id'=>$entityId,'category'=>$category,'purok_id'=>$purokId,'purok'=>$purok,'patient'=>$patient,
            'reason'=>$reason,'due_date'=>$due,'status'=>$status,'priority'=>$priority,'assigned_bhw'=>$bhw];
    }

    private function priorityRank(string $p): int { return $p==='High'?0:($p==='Medium'?1:2); }
    private function emptySummary(): array { return ['due_today'=>0,'overdue'=>0,'upcoming'=>0,'pending_referrals'=>0,'completed'=>0]; }
    private function summary(array $items,string $date,array $allowed): array
    {
        $out=$this->emptySummary();
        foreach($items as $i){
            if($i['status']==='Due Today')$out['due_today']++;
            if($i['status']==='Overdue')$out['overdue']++;
            if($i['status']==='Upcoming')$out['upcoming']++;
            if($i['category']==='Referral'&&$i['status']==='Pending')$out['pending_referrals']++;
        }
        $in=implode(',',array_fill(0,count($allowed),'?'));
        $stmt=$this->pdo->prepare("SELECT COUNT(*) FROM follow_up_records WHERE status='Completed' AND purok_id IN ($in)");
        $stmt->execute($allowed);
        $out['completed']=(int)$stmt->fetchColumn();
        return $out;
    }

    public function create(array $user,array $data): array
    {
        $patientId=(int)$this->val($data,['patient_id'],0);
        $purokId=(int)$this->val($data,['purok_id'],0);
        $date=$this->nullableDate($this->val($data,['follow_up_date','date']));
        $reason=trim((string)$this->val($data,['reason'],''));
        if($patientId<=0||$purokId<=0||$date===null||$reason===''){
            Response::validation(['follow_up'=>'patient, Purok, date, and reason are required']);
        }
        Rbac::assertPurok($user,$purokId);
        $patientStmt=$this->pdo->prepare(
            'SELECT purok_id FROM patients WHERE id = ? AND deleted_at IS NULL LIMIT 1'
        );
        $patientStmt->execute([$patientId]);
        $patientPurokId=$patientStmt->fetchColumn();
        if($patientPurokId===false){
            Response::validation(['patient_id'=>'The selected patient does not exist.']);
        }
        if((int)$patientPurokId!==$purokId){
            Response::validation(['patient_id'=>'The selected patient does not belong to the selected Purok.']);
        }
        $category=(string)$this->val($data,['category'],'');
        if(!in_array($category,['Maternal','Immunization','BP','Animal Bite','Referral'],true)){
            Response::validation(['category'=>'Invalid follow-up category']);
        }
        $action=trim((string)$this->val($data,['action_taken','action'],''));
        $outcome=trim((string)$this->val($data,['outcome'],''));
        $status=(string)$this->val($data,['status'],'Completed');
        if(!in_array($status,['Scheduled','Completed','Cancelled'],true))Response::validation(['status'=>'Invalid follow-up status']);
        $stmt=$this->pdo->prepare(
            'INSERT INTO follow_up_records(patient_id,purok_id,bhw_id,category,source_entity_type,source_entity_id,reason,follow_up_date,action_taken,outcome,notes,status,created_by)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([$patientId,$purokId,(int)$user['id'],$category,$this->val($data,['source_entity_type']),$this->val($data,['source_entity_id'])?:null,$reason,$date,$action,$outcome,$this->val($data,['notes']),$status,(int)$user['id']]);
        $id=(int)$this->pdo->lastInsertId();
        Audit::log((int)$user['id'],'follow_up_record','follow_up_records',$id,null,$data);
        $stmt=$this->pdo->prepare('SELECT fr.*,p.full_name,pk.name purok_name,u.first_name,u.last_name FROM follow_up_records fr JOIN patients p ON p.id=fr.patient_id JOIN puroks pk ON pk.id=fr.purok_id LEFT JOIN users u ON u.id=fr.bhw_id WHERE fr.id=?');
        $stmt->execute([$id]);
        return $stmt->fetch();
    }

    public function listRecords(array $user,array $q): array
    {
        [$scope,$params]=Rbac::scopeClause($user,'fr.purok_id');
        $where=['1=1',$scope];
        if(!empty($q['purok_id'])){
            $purokId=(int)$q['purok_id'];
            Rbac::assertPurok($user,$purokId);
            $where[]='fr.purok_id=?';$params[]=$purokId;
        }
        if(!empty($q['status'])){$where[]='fr.status=?';$params[]=$q['status'];}
        $stmt=$this->pdo->prepare("SELECT fr.*,p.full_name,pk.name purok_name,u.first_name,u.middle_initial,u.last_name FROM follow_up_records fr JOIN patients p ON p.id=fr.patient_id JOIN puroks pk ON pk.id=fr.purok_id LEFT JOIN users u ON u.id=fr.bhw_id WHERE ".implode(' AND ',$where)." ORDER BY fr.follow_up_date DESC,fr.id DESC LIMIT 200");
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
}
