<?php
declare(strict_types=1);

namespace LearningCloud;

final readonly class WorkshopQualifications
{
    private WorkshopParticipants $people;
    public function __construct(private Store $store,private Audit $audit)
    {
        $this->people=new WorkshopParticipants($store,$audit);
    }

    private function evaluate(int $tenant,int $cohort,int $enrollment):array
    {
        $required=$this->store->all('SELECT item_code,MIN(id) AS first_session FROM workshop_sessions WHERE tenant_id=? AND cohort_id=? AND is_makeup=0
            GROUP BY item_code ORDER BY first_session',[$tenant,$cohort]);
        $attended=$this->people->completedItems($tenant,$enrollment);
        $items=[];$present=0;$verified=0;
        foreach ($required as $item) {
            $source=$attended[$item['item_code']]??null;
            if (!$source) {$items[]=$item+['source'=>null];continue;}
            $present++;
            $scope=[$tenant,$source['participant_id']];
            $p=$this->store->one('SELECT mentor_id,group_code,station,checklist FROM workshop_participants WHERE tenant_id=? AND id=?',$scope);
            $checklist=json_decode($p['checklist']??'{}',true,flags:JSON_THROW_ON_ERROR);
            $observations=$this->store->all('SELECT id,step_code,score,digest FROM workshop_observations WHERE tenant_id=? AND participant_id=? ORDER BY step_code',$scope);
            $marks=$this->store->all('SELECT direction,marked_at FROM workshop_marks WHERE tenant_id=? AND participant_id=? ORDER BY marked_at,direction',$scope);
            $correction=$this->store->one("SELECT id,actor_id,evidence_ref,corrected_in,corrected_out FROM workshop_attendance_notes WHERE tenant_id=? AND participant_id=? AND kind='correction' ORDER BY id DESC LIMIT 1",$scope);
            if ($checklist && !array_diff(array_keys($checklist),array_column($observations,'step_code'))) {$verified++;}
            $items[]=$item+['source'=>$source,'group'=>$p['group_code'],'mentor_id'=>$p['mentor_id'],'station'=>$p['station'],'checklist'=>$checklist,
                'observations'=>$observations,'marks'=>$marks,'correction'=>$correction];
        }
        return ['required'=>count($required),'attended'=>$present,'observed'=>$verified,'items'=>$items];
    }

    public function progress(Actor $actor,int $enrollment):array
    {
        $record=$this->people->enrollment($actor,$enrollment);
        $scope=[$actor->tenantId,$enrollment];
        $done=$this->store->one('SELECT id,digest,completed_at FROM workshop_completions WHERE tenant_id=? AND enrollment_id=?',$scope);
        $proof=$this->evaluate($actor->tenantId,$record['cohort_id'],$enrollment);
        $absent=array_column(array_filter($proof['items'],static fn($item)=>$item['source']===null),'item_code');
        $available=[];
        if ($absent && in_array($record['state'],['enrolled','studying'],true)) {
            $candidates=$this->store->all("SELECT s.id,s.title,s.item_code,s.cohort_id,c.name AS cohort_name,s.starts_at,s.ends_at,
                s.seats-(SELECT COUNT(*) FROM workshop_participants p JOIN enrollments e ON e.tenant_id=p.tenant_id AND e.id=p.enrollment_id
                WHERE p.tenant_id=s.tenant_id AND p.session_id=s.id AND e.state IN ('enrolled','studying','completed')) AS remaining
                FROM workshop_sessions s JOIN cohorts c ON c.tenant_id=s.tenant_id AND c.id=s.cohort_id
                WHERE s.tenant_id=? AND c.revision_id=? AND s.is_makeup=1 AND s.state='scheduled' AND s.checkout_closes>=UTC_TIMESTAMP(6)
                AND EXISTS(SELECT 1 FROM workshop_sessions orig WHERE orig.tenant_id=s.tenant_id AND orig.cohort_id=? AND orig.item_code=s.item_code
                AND orig.is_makeup=0 AND (orig.ends_at<UTC_TIMESTAMP(6) OR orig.state='cancelled'))
                AND NOT EXISTS(SELECT 1 FROM workshop_participants p JOIN workshop_sessions booked ON booked.tenant_id=p.tenant_id AND booked.id=p.session_id
                WHERE p.tenant_id=s.tenant_id AND p.enrollment_id=? AND booked.is_makeup=1 AND booked.item_code=s.item_code AND booked.state='scheduled'
                AND booked.checkout_closes>=UTC_TIMESTAMP(6)) HAVING remaining>0 ORDER BY s.starts_at,s.id",
                [$actor->tenantId,$record['revision_id'],$record['cohort_id'],$enrollment]);
            $available=array_values(array_filter($candidates,static fn($session)=>in_array($session['item_code'],$absent,true)));
        }
        return $proof+['enrollment_id'=>$enrollment,'completion'=>$done,'available_makeups'=>$available,
            'bookings'=>$this->store->all('SELECT p.id,p.session_id,s.title,s.cohort_id,s.item_code,s.is_makeup,s.starts_at,s.ends_at,s.state,s.cancel_reason
                FROM workshop_participants p JOIN workshop_sessions s ON s.tenant_id=p.tenant_id AND s.id=p.session_id
                WHERE p.tenant_id=? AND p.enrollment_id=? ORDER BY s.starts_at,s.id',$scope)];
    }

    public function complete(Actor $actor,int $enrollment,array $input):array
    {
        $actor->requireManagement();
        $ref=Input::slug($input,'reference');
        $reason=Input::string($input,'reason',600);
        return $this->store->transaction(function () use ($actor,$enrollment,$ref,$reason) {
            $record=$this->people->enrollment($actor,$enrollment);
            $this->store->one('SELECT id FROM cohorts WHERE tenant_id=? AND id=? FOR UPDATE',[$actor->tenantId,$record['cohort_id']]);
            $record=$this->people->enrollment($actor,$enrollment,true);
            $scope=[$actor->tenantId,$enrollment];
            $prior=$this->store->one('SELECT id,reviewer_id,reference,reason,digest FROM workshop_completions WHERE tenant_id=? AND enrollment_id=?',$scope);
            if ($prior) {
                if ($prior['reviewer_id']!==$actor->accountId || $prior['reference']!==$ref || $prior['reason']!==$reason) {throw new Problem(409,'completion_already_reviewed');}
                return ['completion_id'=>$prior['id'],'digest'=>$prior['digest']];
            }
            if (!in_array($record['state'],['enrolled','studying','completed'],true)) {throw new Problem(409,'active_enrollment_required');}
            $this->store->all('SELECT s.id FROM workshop_participants p JOIN workshop_sessions s ON s.tenant_id=p.tenant_id AND s.id=p.session_id
                WHERE p.tenant_id=? AND p.enrollment_id=? ORDER BY s.id FOR UPDATE',$scope);
            $proof=$this->evaluate($actor->tenantId,$record['cohort_id'],$enrollment);
            if (!$proof['required'] || $proof['attended']!==$proof['required']) {throw new Problem(409,'required_sessions_missing',['required'=>$proof['required'],'attended'=>$proof['attended']]);}
            if ($proof['observed']!==$proof['required']) {throw new Problem(409,'checklist_observations_missing');}
            if ($record['learner_id']===$actor->accountId || in_array($actor->accountId,array_column($proof['items'],'mentor_id'),true)) {throw new Problem(403,'independent_completion_review_required');}
            $digest=PracticumWrites::digest($proof);
            $id=$this->store->insert('INSERT INTO workshop_completions(tenant_id,enrollment_id,reviewer_id,reference,reason,evidence,digest) VALUES (?,?,?,?,?,?,?)',
                [...$scope,$actor->accountId,$ref,$reason,json_encode($proof,JSON_THROW_ON_ERROR),$digest]);
            foreach ($proof['items'] as $item) {
                $this->store->execute('INSERT INTO workshop_completion_sessions(tenant_id,completion_id,session_id) VALUES(?,?,?)',
                    [$actor->tenantId,$id,$item['source']['session_id']]);
            }
            $this->audit->record($actor,'enrollment',$enrollment,'workshop_completed',['completion_id'=>$id,'digest'=>$digest]);
            return ['completion_id'=>$id,'digest'=>$digest];
        });
    }

    /** Called in the original practicum credential issuance transaction. */
    public function credentialSource(int $tenant,int $practicum,int $learner):?int
    {
        $term=$this->store->one('SELECT cohort_id FROM practicums WHERE tenant_id=? AND id=?',[$tenant,$practicum]);
        if (!$term || (new WorkshopSeats($this->store,$this->audit))->stationLimit($tenant,$term['cohort_id'])===null) {return null;}
        $source=$this->store->one("SELECT c.id FROM workshop_completions c JOIN enrollments e ON e.tenant_id=c.tenant_id AND e.id=c.enrollment_id
            WHERE e.tenant_id=? AND e.cohort_id=? AND e.learner_id=? AND e.state IN ('enrolled','studying','completed')",[$tenant,$term['cohort_id'],$learner]);
        if (!$source) {throw new Problem(409,'approved_workshop_completion_required');}
        return $source['id'];
    }

    public function report(Actor $actor,int $cohort):array
    {
        $actor->requireManagement();
        if (!$this->store->one('SELECT id FROM cohorts WHERE tenant_id=? AND id=?',[$actor->tenantId,$cohort])) {throw new Problem(404,'cohort_not_found');}
        $scope=[$actor->tenantId,$cohort];
        $registered=$this->store->one('SELECT COUNT(DISTINCT learner_id) AS n FROM enrollments WHERE tenant_id=? AND cohort_id=?',$scope)['n'];
        $attended=$this->store->one("SELECT COUNT(DISTINCT e.learner_id) AS n FROM enrollments e JOIN workshop_participants p ON p.tenant_id=e.tenant_id AND p.enrollment_id=e.id
            JOIN workshop_sessions s ON s.tenant_id=p.tenant_id AND s.id=p.session_id WHERE e.tenant_id=? AND e.cohort_id=? AND s.state='scheduled' AND
            (EXISTS(SELECT 1 FROM workshop_marks m WHERE m.tenant_id=p.tenant_id AND m.participant_id=p.id AND m.direction='in')
            OR EXISTS(SELECT 1 FROM workshop_attendance_notes n WHERE n.tenant_id=p.tenant_id AND n.participant_id=p.id AND n.kind='correction'))",$scope)['n'];
        $completed=$this->store->one('SELECT COUNT(DISTINCT e.learner_id) AS n FROM workshop_completions c JOIN enrollments e ON e.tenant_id=c.tenant_id AND e.id=c.enrollment_id
            WHERE e.tenant_id=? AND e.cohort_id=?',$scope)['n'];
        $awards=$this->store->all('SELECT e.learner_id,a.name,k.id AS credential_id,k.serial,c.id AS completion_id FROM enrollments e
            JOIN accounts a ON a.tenant_id=e.tenant_id AND a.id=e.learner_id JOIN workshop_completions c ON c.tenant_id=e.tenant_id AND c.enrollment_id=e.id
            JOIN workshop_credential_sources s ON s.tenant_id=c.tenant_id AND s.completion_id=c.id
            JOIN competency_credentials k ON k.tenant_id=s.tenant_id AND k.id=s.credential_id
            WHERE e.tenant_id=? AND e.cohort_id=? AND k.revoked_at IS NULL AND NOT EXISTS (SELECT 1 FROM competency_credentials next WHERE next.replaces_id=k.id)
            ORDER BY e.learner_id,k.id',$scope);
        return ['registered'=>$registered,'attended'=>$attended,'completed'=>$completed,'issued'=>count(array_unique(array_column($awards,'learner_id'))),
            'completion_percent'=>$registered?round(100*$completed/$registered,2):0,'credentials'=>$awards];
    }

    public static function source(Store $store,int $tenant,int $credential):?array
    {
        $row=$store->one('SELECT c.id,c.enrollment_id,c.digest,c.evidence,c.completed_at FROM workshop_credential_sources s
            JOIN workshop_completions c ON c.tenant_id=s.tenant_id AND c.id=s.completion_id WHERE s.tenant_id=? AND s.credential_id=?',[$tenant,$credential]);
        if (!$row) {return null;}
        $proof=json_decode($row['evidence'],true,flags:JSON_THROW_ON_ERROR);
        return ['completion_id'=>$row['id'],'enrollment_id'=>$row['enrollment_id'],'digest'=>$row['digest'],'completed_at'=>$row['completed_at'],
            'sessions'=>array_map(static fn($item)=>['item_code'=>$item['item_code'],'session_id'=>$item['source']['session_id'],'cohort_id'=>$item['source']['cohort_id']],$proof['items'])];
    }
}
