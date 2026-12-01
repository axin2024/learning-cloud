<?php
declare(strict_types=1);

namespace LearningCloud;

final readonly class WorkshopSeats
{
    public function __construct(private Store $store,private Audit $audit) {}

    public function stationLimit(int $tenant,int $cohort):?int
    {
        $row=$this->store->one("SELECT COUNT(*) AS sessions,MIN(CASE WHEN state='scheduled' THEN seats END) AS smallest
            FROM workshop_sessions WHERE tenant_id=? AND cohort_id=? AND is_makeup=0",[$tenant,$cohort]);
        return $row['sessions']===0?null:($row['smallest']??0);
    }

    /** The caller holds the cohort row until all expiry and FIFO transitions commit. */
    public function refresh(Actor $actor,int $cohort,int $capacity):array
    {
        return $this->offerSeats($actor->tenantId,$cohort,$capacity,$actor);
    }

    private function offerSeats(int $tenant,int $cohort,int $capacity,?Actor $actor):array
    {
        $scope=[$tenant,$cohort];
        $expired=$this->store->all("SELECT i.enrollment_id FROM workshop_invitations i JOIN enrollments e ON e.tenant_id=i.tenant_id AND e.id=i.enrollment_id
            WHERE e.tenant_id=? AND e.cohort_id=? AND e.state='reserved' AND i.state='pending' AND i.expires_at<=UTC_TIMESTAMP(6) ORDER BY i.enrollment_id",$scope);
        foreach ($expired as $row) {
            $params=[$tenant,$row['enrollment_id']];
            $this->store->execute("UPDATE workshop_invitations SET state='expired',responded_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND enrollment_id=?",$params);
            $this->store->execute("UPDATE enrollments SET state='withdrawn',version=version+1,closed_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND id=?",$params);
            if ($actor) {$this->audit->record($actor,'enrollment',$row['enrollment_id'],'workshop_invitation_expired',['cohort_id'=>$cohort]);}
        }
        $occupied=$this->store->one("SELECT COUNT(*) AS n FROM enrollments WHERE tenant_id=? AND cohort_id=? AND state IN ('reserved','enrolled','studying','completed')",$scope)['n'];
        $available=max(0,$capacity-$occupied);
        if (!$available) {return [];}
        $queue=$this->store->all("SELECT id FROM enrollments WHERE tenant_id=? AND cohort_id=? AND state='waitlisted' ORDER BY id LIMIT ?",[...$scope,$available]);
        foreach ($queue as $row) {
            $params=[$tenant,$row['id']];
            $this->store->execute("INSERT INTO workshop_invitations (tenant_id,enrollment_id,expires_at) VALUES (?,?,DATE_ADD(UTC_TIMESTAMP(6),INTERVAL 24 HOUR))",$params);
            $this->store->execute("UPDATE enrollments SET state='reserved',version=version+1 WHERE tenant_id=? AND id=?",$params);
            if ($actor) {$this->audit->record($actor,'enrollment',$row['id'],'workshop_seat_offered',['cohort_id'=>$cohort]);}
        }
        return array_column($queue,'id');
    }

    public function sweep(int $limit):array
    {
        $due=$this->store->all("SELECT DISTINCT i.tenant_id,e.cohort_id FROM workshop_invitations i
            JOIN enrollments e ON e.tenant_id=i.tenant_id AND e.id=i.enrollment_id WHERE i.state='pending'
            AND i.expires_at<=UTC_TIMESTAMP(6) ORDER BY i.tenant_id,e.cohort_id LIMIT ?",[$limit]);
        $invited=[];
        foreach ($due as ['tenant_id'=>$tenant,'cohort_id'=>$cohort]) {
            $new=$this->store->transaction(function () use ($tenant,$cohort) {
                $term=$this->store->one('SELECT capacity FROM cohorts WHERE tenant_id=? AND id=? FOR UPDATE',[$tenant,$cohort]);
                return $this->offerSeats($tenant,$cohort,min($term['capacity'],$this->stationLimit($tenant,$cohort)??0),null);
            });
            array_push($invited,...$new);
        }
        return ['cohorts'=>count($due),'invited'=>$invited];
    }

    public function respond(Actor $actor,int $enrollment):array
    {
        return $this->store->transaction(function () use ($actor,$enrollment) {
            $scope=[$actor->tenantId,$enrollment];
            $person=$this->store->one('SELECT cohort_id,learner_id FROM enrollments WHERE tenant_id=? AND id=?',$scope);
            if (!$person || $person['learner_id']!==$actor->accountId || !$actor->has('learner')) {throw new Problem(404,'enrollment_not_found');}
            $cohort=$person['cohort_id'];
            $term=$this->store->one('SELECT capacity FROM cohorts WHERE tenant_id=? AND id=? FOR UPDATE',[$actor->tenantId,$cohort]);
            $limit=$this->stationLimit($actor->tenantId,$cohort);
            if ($limit===null) {throw new Problem(404,'workshop_invitation_not_found');}
            $this->refresh($actor,$cohort,min($term['capacity'],$limit));
            $invite=$this->store->one('SELECT state,expires_at FROM workshop_invitations WHERE tenant_id=? AND enrollment_id=?',$scope);
            if (!$invite) {throw new Problem(404,'workshop_invitation_not_found');}
            if ($invite['state']==='pending') {
                $this->store->execute("UPDATE enrollments SET state='enrolled',version=version+1,enrolled_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND id=? AND state='reserved'",$scope);
                $this->store->execute("UPDATE workshop_invitations SET state='confirmed',responded_at=UTC_TIMESTAMP(6) WHERE tenant_id=? AND enrollment_id=?",$scope);
                $this->audit->record($actor,'enrollment',$enrollment,'workshop_seat_confirmed',['cohort_id'=>$cohort]);
                $invite['state']='confirmed';
            }
            return ['enrollment_id'=>$enrollment]+$invite;
        });
    }

    public function advance(Actor $actor,int $cohort):array
    {
        $actor->requireManagement();
        return $this->store->transaction(function () use ($actor,$cohort) {
            $term=$this->store->one('SELECT capacity FROM cohorts WHERE tenant_id=? AND id=? FOR UPDATE',[$actor->tenantId,$cohort]);
            $limit=$this->stationLimit($actor->tenantId,$cohort);
            if (!$term || $limit===null) {throw new Problem(404,'workshop_cohort_not_found');}
            return ['invited'=>$this->refresh($actor,$cohort,min($term['capacity'],$limit))];
        });
    }
}
