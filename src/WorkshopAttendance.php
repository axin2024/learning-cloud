<?php
declare(strict_types=1);

namespace LearningCloud;

final readonly class WorkshopAttendance
{
    private WorkshopParticipants $people;
    public function __construct(private Store $store,private Audit $audit)
    {
        $this->people=new WorkshopParticipants($store,$audit);
    }

    private function open(array $row):void
    {
        if ($row['session_state']!=='scheduled' || !in_array($row['enrollment_state'],['enrolled','studying','completed'],true)) {
            throw new Problem(409,'workshop_attendance_unavailable');
        }
    }

    public function ticket(Actor $actor,int $person,array $input):array
    {
        $direction=Input::choice($input,'direction',['in','out']);
        return $this->store->transaction(function () use ($actor,$person,$direction) {
            $row=$this->people->subject($actor,$person,'own',true);
            $this->open($row);
            $scope=[$actor->tenantId,$person,$direction];
            $ticket=$this->store->one('SELECT token,session_revision FROM workshop_tickets WHERE tenant_id=? AND participant_id=? AND direction=?',$scope);
            if ($ticket && $ticket['session_revision']===$row['revision']) {return $ticket+['direction'=>$direction];}
            $value=bin2hex(random_bytes(32));
            $this->store->execute('INSERT INTO workshop_tickets(tenant_id,participant_id,direction,session_revision,token) VALUES(?,?,?,?,?) AS t
                ON DUPLICATE KEY UPDATE session_revision=t.session_revision,token=t.token',[...$scope,$row['revision'],$value]);
            return ['token'=>$value,'direction'=>$direction,'session_revision'=>$row['revision']];
        });
    }

    public function mark(Actor $actor,int $person,array $input):array
    {
        $direction=Input::choice($input,'direction',['in','out']);
        $token=Input::string($input,'token',64,64);
        return $this->store->transaction(function () use ($actor,$person,$direction,$token) {
            $row=$this->people->subject($actor,$person,'own',true);
            $this->open($row);
            $scope=[$actor->tenantId,$person,$direction];
            $ticket=$this->store->one('SELECT token,session_revision FROM workshop_tickets WHERE tenant_id=? AND participant_id=? AND direction=?',$scope);
            if (!$ticket || $ticket['session_revision']!==$row['revision'] || !hash_equals($ticket['token'],$token)) {throw new Problem(409,'invalid_workshop_ticket');}
            $prior=$this->store->one('SELECT direction,marked_at FROM workshop_marks WHERE tenant_id=? AND participant_id=? AND direction=?',$scope);
            if ($prior) {return $prior;}
            $prefix=$direction==='in'?'checkin':'checkout';
            if ($row['now_at']<$row[$prefix.'_opens'] || $row['now_at']>$row[$prefix.'_closes']) {throw new Problem(409,'outside_attendance_window');}
            $this->store->execute('INSERT INTO workshop_marks(tenant_id,participant_id,direction,marked_at) VALUES (?,?,?,?)',[...$scope,$row['now_at']]);
            return ['direction'=>$direction,'marked_at'=>$row['now_at']];
        });
    }

    public function note(Actor $actor,int $person,string $kind,array $input):array
    {
        if ($kind==='correction') {$actor->requireManagement();}
        $ref=Input::slug($input,'reference');
        $reason=Input::string($input,'reason',600);
        $evidence=Input::string($input,'evidence_ref',255);
        $in=$kind==='correction'?Input::utcDateTime($input,'corrected_in'):null;
        $out=$kind==='correction'?Input::utcDateTime($input,'corrected_out'):null;
        return $this->store->transaction(function () use ($actor,$person,$kind,$ref,$reason,$evidence,$in,$out) {
            $row=$this->people->subject($actor,$person,$kind==='correction'?'manage':'own',true);
            $scope=[$actor->tenantId,$person,$actor->accountId,$ref];
            $prior=$this->store->one('SELECT id,kind,reason,evidence_ref,corrected_in,corrected_out FROM workshop_attendance_notes WHERE tenant_id=? AND participant_id=? AND actor_id=? AND reference=?',$scope);
            if ($prior) {
                if ([$kind,$reason,$evidence,$in,$out]!==[$prior['kind'],$prior['reason'],$prior['evidence_ref'],$prior['corrected_in'],$prior['corrected_out']]) {throw new Problem(409,'note_reference_reused');}
                return ['note_id'=>$prior['id'],'kind'=>$kind];
            }
            if ($kind==='correction') {
                $this->open($row);
                if ($in>=$out || $in<$row['checkin_opens'] || $in>$row['checkin_closes'] || $out<$row['checkout_opens'] ||
                    $out>$row['checkout_closes'] || $out>$row['now_at']) {throw new Problem(422,'correction_outside_session');}
            }
            $id=$this->store->insert('INSERT INTO workshop_attendance_notes(tenant_id,participant_id,actor_id,reference,kind,reason,evidence_ref,corrected_in,corrected_out)
                VALUES (?,?,?,?,?,?,?,?,?)',[...$scope,$kind,$reason,$evidence,$in,$out]);
            $this->audit->record($actor,'enrollment',$row['enrollment_id'],'workshop_attendance_'.$kind,['session_id'=>$row['session_id'],'note_id'=>$id]);
            return ['note_id'=>$id,'kind'=>$kind];
        });
    }

    public function observe(Actor $actor,int $person,array $input):array
    {
        $step=Input::slug($input,'step_code');
        $note=Input::string($input,'observation',600);
        $score=Input::integer($input,'score',0,100);
        $evidence=Input::string($input,'evidence_ref',255);
        $digest=PracticumWrites::digest(compact('step','note','score','evidence','person')+['mentor'=>$actor->accountId]);
        return $this->store->transaction(function () use ($actor,$person,$step,$note,$score,$evidence,$digest) {
            $row=$this->people->subject($actor,$person,'mentor',true);
            $scope=[$actor->tenantId,$person];
            $prior=$this->store->one('SELECT id,digest FROM workshop_observations WHERE tenant_id=? AND participant_id=? AND step_code=?',[...$scope,$step]);
            if ($prior) {
                if ($prior['digest']!==$digest) {throw new Problem(409,'observation_already_recorded');}
                return $prior;
            }
            $this->open($row);
            if ($row['now_at']<$row['starts_at'] || $row['now_at']>$row['ends_at']) {throw new Problem(409,'outside_observation_window');}
            $checklist=json_decode($row['checklist']??'{}',true,flags:JSON_THROW_ON_ERROR);
            if (!array_key_exists($step,$checklist)) {throw new Problem(422,'unknown_checklist_item');}
            $id=$this->store->insert('INSERT INTO workshop_observations(tenant_id,participant_id,mentor_id,step_code,score,observation,evidence_ref,digest)
                VALUES(?,?,?,?,?,?,?,?)',[...$scope,$actor->accountId,$step,$score,$note,$evidence,$digest]);
            return ['id'=>$id,'digest'=>$digest];
        });
    }

    public function detail(Actor $actor,int $person):array
    {
        $row=$this->people->subject($actor,$person,'read');
        $scope=[$actor->tenantId,$person];
        $row['checklist']=json_decode($row['checklist']??'{}',true,flags:JSON_THROW_ON_ERROR);
        $row['marks']=$this->store->all('SELECT direction,marked_at FROM workshop_marks WHERE tenant_id=? AND participant_id=? ORDER BY marked_at',$scope);
        $row['notes']=$this->store->all('SELECT id,kind,reason,evidence_ref,corrected_in,corrected_out,actor_id,created_at FROM workshop_attendance_notes WHERE tenant_id=? AND participant_id=? ORDER BY id',$scope);
        $row['observations']=$this->store->all('SELECT id,step_code,score,observation,evidence_ref,digest,observed_at FROM workshop_observations WHERE tenant_id=? AND participant_id=? ORDER BY id',$scope);
        return $row;
    }
}
