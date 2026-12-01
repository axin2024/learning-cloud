<?php
declare(strict_types=1);

namespace LearningCloud;

final readonly class WorkshopCalendar
{
    public function __construct(private Store $store, private Audit $audit) {}

    public function rooms(Actor $actor):array
    {
        $actor->requireManagement();
        return ['items'=>$this->store->all('SELECT id,code,name,stations FROM workshop_rooms WHERE tenant_id=? ORDER BY code',[$actor->tenantId])];
    }

    public function sessions(Actor $actor,int $cohort):array
    {
        if (!$this->store->one('SELECT id FROM cohorts WHERE tenant_id=? AND id=?',[$actor->tenantId,$cohort])) {throw new Problem(404,'cohort_not_found');}
        return ['now_at'=>$this->store->one('SELECT UTC_TIMESTAMP(6) AS now_at')['now_at'],'items'=>$this->store->all('SELECT s.id,s.reference,s.item_code,s.title,s.starts_at,s.ends_at,s.checkin_opens,s.checkin_closes,
            s.checkout_opens,s.checkout_closes,s.seats,s.is_makeup,s.state,s.revision,s.cancel_reason,r.name AS room,a.name AS instructor
            FROM workshop_sessions s JOIN workshop_rooms r ON r.tenant_id=s.tenant_id AND r.id=s.room_id
            JOIN accounts a ON a.tenant_id=s.tenant_id AND a.id=s.instructor_id WHERE s.tenant_id=? AND s.cohort_id=? ORDER BY s.starts_at,s.id',[$actor->tenantId,$cohort])];
    }

    public function room(Actor $actor,array $input):array
    {
        $actor->requireManagement();
        $code=Input::slug($input,'code');
        $name=Input::string($input,'name',160);
        $stations=Input::integer($input,'stations',1,10000);
        return $this->store->transaction(function () use ($actor,$code,$name,$stations) {
            $this->store->execute('INSERT INTO workshop_rooms (tenant_id,code,name,stations) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE code=workshop_rooms.code',
                [$actor->tenantId,$code,$name,$stations]);
            $room=$this->store->one('SELECT id,code,name,stations FROM workshop_rooms WHERE tenant_id=? AND code=?',[$actor->tenantId,$code]);
            if ($room['name']!==$name || $room['stations']!==$stations) {throw new Problem(409,'room_code_already_used');}
            return $room;
        });
    }

    public function schedule(Actor $actor,int $cohort,array $input):array
    {
        $actor->requireManagement();
        $room=Input::integer($input,'room_id',1);
        $teacher=Input::integer($input,'instructor_id',1);
        $reference=Input::slug($input,'reference');
        $item=Input::slug($input,'item_code');
        $title=Input::string($input,'title',160);
        $times=[];
        foreach (['starts_at','ends_at','checkin_opens','checkin_closes','checkout_opens','checkout_closes'] as $name) {
            $times[$name]=Input::utcDateTime($input,$name);
        }
        if ($times['starts_at']>=$times['ends_at'] || $times['checkin_opens']>$times['starts_at'] || $times['checkin_closes']<$times['starts_at']
            || $times['checkin_closes']>=$times['checkout_opens'] || $times['checkout_opens']>$times['ends_at'] || $times['checkout_closes']<$times['ends_at']) {
            throw new Problem(422,'invalid_training_windows');
        }
        $requested=Input::integer($input,'seats',1,10000);
        $makeup=Input::boolean($input+['is_makeup'=>false],'is_makeup');
        $digest=PracticumWrites::digest(compact('room','teacher','reference','item','title','times','requested','makeup'));
        return $this->store->transaction(function () use ($actor,$cohort,$room,$teacher,$reference,$item,$title,$times,$requested,$makeup,$digest) {
            $scope=[$actor->tenantId,$cohort];
            $term=$this->store->one('SELECT id,starts_on,ends_on,capacity FROM cohorts WHERE tenant_id=? AND id=? FOR UPDATE',$scope);
            if (!$term) {throw new Problem(404,'cohort_not_found');}
            $prior=$this->store->one('SELECT id,digest,seats,revision,state FROM workshop_sessions WHERE tenant_id=? AND cohort_id=? AND reference=?',[...$scope,$reference]);
            if ($prior) {
                if ($prior['digest']!==$digest) {throw new Problem(409,'session_reference_reused');}
                unset($prior['digest']);
                return $prior;
            }
            if (substr($times['starts_at'],0,10)<$term['starts_on'] || substr($times['ends_at'],0,10)>$term['ends_on']) {throw new Problem(422,'session_outside_cohort');}
            $space=$this->store->one('SELECT stations FROM workshop_rooms WHERE tenant_id=? AND id=? FOR UPDATE',[$actor->tenantId,$room]);
            if (!$space) {throw new Problem(404,'training_room_not_found');}
            $this->store->one('SELECT id FROM accounts WHERE tenant_id=? AND id=? FOR UPDATE',[$actor->tenantId,$teacher]);
            if (!$this->store->one("SELECT account_id FROM cohort_staff WHERE tenant_id=? AND cohort_id=? AND account_id=? AND duty='instructor' FOR SHARE",[...$scope,$teacher])) {
                throw new Problem(422,'cohort_instructor_required');
            }
            $conflict=$this->store->one("SELECT id,room_id,instructor_id FROM workshop_sessions WHERE tenant_id=? AND state='scheduled' AND (room_id=? OR instructor_id=?)
                AND starts_at<? AND ends_at>? ORDER BY id LIMIT 1",[$actor->tenantId,$room,$teacher,$times['ends_at'],$times['starts_at']]);
            if ($conflict) {throw new Problem(409,'workshop_resource_conflict',['session_id'=>$conflict['id'],'teacher'=>$conflict['instructor_id']===$teacher,'room'=>$conflict['room_id']===$room]);}
            $seats=min($requested,$space['stations'],$term['capacity']);
            if (!$makeup) {
                if ($this->store->one('SELECT c.id FROM workshop_completions c JOIN enrollments e ON e.tenant_id=c.tenant_id AND e.id=c.enrollment_id WHERE e.tenant_id=? AND e.cohort_id=? LIMIT 1',$scope)) {
                    throw new Problem(409,'cohort_requirements_already_reviewed');
                }
                if ($this->store->one("SELECT id FROM workshop_sessions WHERE tenant_id=? AND cohort_id=? AND item_code=? AND is_makeup=0 AND state='scheduled'",[...$scope,$item])) {
                    throw new Problem(409,'required_item_already_scheduled');
                }
                $occupied=$this->store->one("SELECT COUNT(*) AS n FROM enrollments WHERE tenant_id=? AND cohort_id=? AND state IN ('enrolled','studying','completed','reserved')",$scope)['n'];
                if ($occupied>$seats) {throw new Problem(409,'capacity_below_occupancy',['occupied'=>$occupied]);}
            }
            $id=$this->store->insert('INSERT INTO workshop_sessions(tenant_id,cohort_id,room_id,instructor_id,reference,item_code,title,starts_at,ends_at,checkin_opens,checkin_closes,
                checkout_opens,checkout_closes,seats,is_makeup,digest) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                [...$scope,$room,$teacher,$reference,$item,$title,...array_values($times),$seats,$makeup,$digest]);
            $this->audit->record($actor,'cohort',$cohort,'workshop_scheduled',['session_id'=>$id,'item_code'=>$item,'seats'=>$seats]);
            return ['id'=>$id,'seats'=>$seats,'state'=>'scheduled','revision'=>1];
        });
    }

    public function cancel(Actor $actor,int $id,array $input):array
    {
        $actor->requireManagement();
        $reason=Input::string($input,'reason',600);
        return $this->store->transaction(function () use ($actor,$id,$reason) {
            $scope=[$actor->tenantId,$id];
            $event=$this->store->one('SELECT cohort_id FROM workshop_sessions WHERE tenant_id=? AND id=?',$scope);
            if (!$event) {throw new Problem(404,'workshop_session_not_found');}
            $this->store->one('SELECT id FROM cohorts WHERE tenant_id=? AND id=? FOR UPDATE',[$actor->tenantId,$event['cohort_id']]);
            $row=(new WorkshopParticipants($this->store,$this->audit))->session($actor,$id,true);
            if ($row['state']==='cancelled') {
                if ($reason!==$row['cancel_reason']) {throw new Problem(409,'session_already_cancelled');}
            } else {
                if ($this->store->one('SELECT completion_id FROM workshop_completion_sessions WHERE tenant_id=? AND session_id=? LIMIT 1',$scope)) {
                    throw new Problem(409,'session_already_credited');
                }
                $this->store->execute("UPDATE workshop_sessions SET state='cancelled',revision=revision+1,cancel_reason=?,cancelled_by=? WHERE tenant_id=? AND id=?",[$reason,$actor->accountId,...$scope]);
                $row['revision']++;
                $this->audit->record($actor,'cohort',$row['cohort_id'],'workshop_cancelled',['session_id'=>$id,'reason'=>$reason]);
            }
            return ['id'=>$id,'state'=>'cancelled','revision'=>$row['revision'],'cancel_reason'=>$reason];
        });
    }
}
