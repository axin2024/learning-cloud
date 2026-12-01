<?php
declare(strict_types=1);

namespace LearningCloud;

final readonly class WorkshopParticipants
{
    public function __construct(private Store $store,private Audit $audit) {}

    public function session(Actor $actor,int $id,bool $lock=false):array
    {
        return $this->store->one('SELECT s.*,UTC_TIMESTAMP(6) AS now_at FROM workshop_sessions s WHERE tenant_id=? AND id=?'.($lock?' FOR UPDATE':''),
            [$actor->tenantId,$id])??throw new Problem(404,'workshop_session_not_found');
    }

    public function enrollment(Actor $actor,int $id,bool $lock=false):array
    {
        $record=$this->store->one('SELECT e.id,e.cohort_id,e.learner_id,e.state,c.revision_id FROM enrollments e
            JOIN cohorts c ON c.tenant_id=e.tenant_id AND c.id=e.cohort_id WHERE e.tenant_id=? AND e.id=?'.($lock?' FOR UPDATE':''),[$actor->tenantId,$id]);
        if (!$record || (!$actor->managesCatalog() && $record['learner_id']!==$actor->accountId)) {throw new Problem(404,'enrollment_not_found');}
        return $record;
    }

    public function book(Actor $actor,int $id,int $enrollment):array
    {
        return $this->store->transaction(function () use ($actor,$id,$enrollment) {
            $term=$this->enrollment($actor,$enrollment,true);
            $event=$this->session($actor,$id,true);
            $scope=[$actor->tenantId,$id,$enrollment];
            if ($event['state']!=='scheduled' || !in_array($term['state'],['enrolled','studying','completed'],true)) {throw new Problem(409,'workshop_attendance_unavailable');}
            $prior=$this->store->one('SELECT id FROM workshop_participants WHERE tenant_id=? AND session_id=? AND enrollment_id=?',$scope);
            if ($prior) {return ['participant_id'=>$prior['id'],'session_id'=>$id,'enrollment_id'=>$enrollment];}
            if ($event['checkout_closes']<$event['now_at']) {throw new Problem(409,'workshop_session_ended');}
            if (!$event['is_makeup'] && $event['cohort_id']!==$term['cohort_id']) {throw new Problem(409,'session_outside_enrollment');}
            if ($event['is_makeup']) {
                $original=$this->store->one("SELECT s.id FROM workshop_sessions s JOIN cohorts dest ON dest.tenant_id=s.tenant_id AND dest.id=?
                    WHERE s.tenant_id=? AND s.cohort_id=? AND s.item_code=? AND s.is_makeup=0 AND dest.revision_id=?
                    AND (s.ends_at<UTC_TIMESTAMP(6) OR s.state='cancelled') LIMIT 1",[$event['cohort_id'],$actor->tenantId,$term['cohort_id'],$event['item_code'],$term['revision_id']]);
                if (!$original) {throw new Problem(409,'no_missing_training_item');}
                if (isset($this->completedItems($actor->tenantId,$enrollment)[$event['item_code']])) {throw new Problem(409,'training_item_already_completed');}
                if ($this->store->one("SELECT p.id FROM workshop_participants p JOIN workshop_sessions s ON s.tenant_id=p.tenant_id AND s.id=p.session_id WHERE p.tenant_id=?
                    AND p.enrollment_id=? AND s.item_code=? AND s.is_makeup=1 AND s.state='scheduled' AND s.checkout_closes>=UTC_TIMESTAMP(6) LIMIT 1",
                    [$actor->tenantId,$enrollment,$event['item_code']])) {throw new Problem(409,'makeup_seat_already_reserved');}
            }
            if ($this->store->one("SELECT COUNT(*) AS n FROM workshop_participants p JOIN enrollments e ON e.tenant_id=p.tenant_id AND e.id=p.enrollment_id
                WHERE p.tenant_id=? AND p.session_id=? AND e.state IN ('enrolled','studying','completed')",[$actor->tenantId,$id])['n']>=$event['seats']) {
                throw new Problem(409,'workshop_session_full');
            }
            $record=$this->store->insert('INSERT INTO workshop_participants (tenant_id,session_id,enrollment_id,assigned_by) VALUES (?,?,?,?)',[...$scope,$actor->accountId]);
            $this->audit->record($actor,'enrollment',$enrollment,'practice_session_booked',['session_id'=>$id,'participant_id'=>$record]);
            return ['participant_id'=>$record,'session_id'=>$id,'enrollment_id'=>$enrollment];
        });
    }

    public function completedItems(int $tenant,int $enrollment):array
    {
        $rows=$this->store->all("SELECT s.item_code,p.id AS participant_id,s.id AS session_id,s.cohort_id FROM workshop_participants p
            JOIN workshop_sessions s ON s.tenant_id=p.tenant_id AND s.id=p.session_id WHERE p.tenant_id=? AND p.enrollment_id=? AND s.state='scheduled' AND (
                (SELECT COUNT(*) FROM workshop_marks m WHERE m.tenant_id=p.tenant_id AND m.participant_id=p.id)=2 OR EXISTS
                (SELECT 1 FROM workshop_attendance_notes n WHERE n.tenant_id=p.tenant_id AND n.participant_id=p.id AND n.kind='correction'))
            ORDER BY s.starts_at,s.id",[$tenant,$enrollment]);
        $items=[];
        foreach ($rows as $row) {$items[$row['item_code']]??=$row;}
        return $items;
    }

    public function subject(Actor $actor,int $participant,string $role,bool $lock=false):array
    {
        $row=$this->store->one('SELECT p.*,e.learner_id,e.state AS enrollment_state,s.state AS session_state,s.revision,s.cohort_id,s.starts_at,s.ends_at,
            s.checkin_opens,s.checkin_closes,s.checkout_opens,s.checkout_closes,UTC_TIMESTAMP(6) AS now_at
            FROM workshop_participants p JOIN workshop_sessions s ON s.tenant_id=p.tenant_id AND s.id=p.session_id
            JOIN enrollments e ON e.tenant_id=p.tenant_id AND e.id=p.enrollment_id WHERE p.tenant_id=? AND p.id=?'.($lock?' FOR UPDATE':''),[$actor->tenantId,$participant]);
        if (!$row) {throw new Problem(404,'workshop_participant_not_found');}
        $own=$row['learner_id']===$actor->accountId;
        $mentor=$row['mentor_id']===$actor->accountId && $actor->has('instructor') &&
            $this->store->one("SELECT account_id FROM cohort_staff WHERE tenant_id=? AND cohort_id=? AND account_id=? AND duty='instructor'",[$actor->tenantId,$row['cohort_id'],$actor->accountId]);
        $allowed=match($role) {'own'=>$own,'mentor'=>$mentor,'manage'=>$actor->managesCatalog(),'read'=>$own||$mentor||$actor->managesCatalog()};
        if (!$allowed) {throw new Problem(404,'workshop_participant_not_found');}
        return $row;
    }

    public function assign(Actor $actor,int $participant,array $input):array
    {
        $mentor=Input::integer($input,'mentor_id',1);
        $group=Input::slug($input,'group_code');
        $station=Input::string($input,'station',100);
        $checklist=[];
        foreach (Input::list($input,'checklist',1,30) as $step) {
            if (!is_array($step)) {throw new Problem(422,'invalid_checklist');}
            $code=Input::slug($step,'code');
            if (isset($checklist[$code])) {throw new Problem(422,'duplicate_checklist_item');}
            $checklist[$code]=Input::string($step,'title',120);
        }
        return $this->store->transaction(function () use ($actor,$participant,$mentor,$group,$station,$checklist) {
            $manage=$actor->managesCatalog();
            $row=$this->subject($actor,$participant,$manage?'manage':'mentor',true);
            if (!$manage && ($mentor!==$actor->accountId || $group!==$row['group_code'])) {
                throw new Problem(403,'assigned_group_required');
            }
            if ($row['session_state']!=='scheduled' || $row['now_at']>$row['ends_at']) {throw new Problem(409,'session_assignments_closed');}
            if (!$this->store->one("SELECT account_id FROM cohort_staff WHERE tenant_id=? AND cohort_id=? AND account_id=? AND duty='instructor' FOR SHARE",[$actor->tenantId,$row['cohort_id'],$mentor])) {
                throw new Problem(422,'cohort_instructor_required');
            }
            $scope=[$actor->tenantId,$participant];
            if ($this->store->one('SELECT id FROM workshop_observations WHERE tenant_id=? AND participant_id=? LIMIT 1',$scope)) {throw new Problem(409,'observed_assignment_locked');}
            $this->store->execute('UPDATE workshop_participants SET mentor_id=?,group_code=?,station=?,checklist=? WHERE tenant_id=? AND id=?',
                [$mentor,$group,$station,json_encode($checklist,JSON_THROW_ON_ERROR),...$scope]);
            return ['participant_id'=>$participant,'mentor_id'=>$mentor,'group_code'=>$group,'station'=>$station,'checklist'=>$checklist];
        });
    }

    public function listing(Actor $actor,int $session):array
    {
        $event=$this->session($actor,$session);
        $scoped='';
        $params=[$actor->tenantId,$session];
        if (!$actor->managesCatalog()) {
            if (!$actor->has('instructor') || !$this->store->one("SELECT account_id FROM cohort_staff WHERE tenant_id=? AND cohort_id=? AND account_id=? AND duty='instructor'",[$actor->tenantId,$event['cohort_id'],$actor->accountId])) {
                throw new Problem(404,'training_roster_not_found');
            }
            $scoped=' AND p.mentor_id=?';
            $params[]=$actor->accountId;
        }
        return ['items'=>$this->store->all('SELECT p.id,p.enrollment_id,p.group_code,p.mentor_id,p.station,a.name FROM workshop_participants p
            JOIN enrollments e ON e.tenant_id=p.tenant_id AND e.id=p.enrollment_id JOIN accounts a ON a.tenant_id=e.tenant_id AND a.id=e.learner_id
            WHERE p.tenant_id=? AND p.session_id=?'.$scoped.' ORDER BY p.group_code,a.name,p.id',$params)];
    }
}
