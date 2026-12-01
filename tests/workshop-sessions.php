<?php
declare(strict_types=1);

use LearningCloud\Accounts;
use LearningCloud\Admissions;
use LearningCloud\Audit;
use LearningCloud\Catalog;
use LearningCloud\Problem;
use LearningCloud\Schema;
use LearningCloud\Store;
use LearningCloud\TeachingStaff;
use LearningCloud\WorkshopCalendar;
use LearningCloud\WorkshopSeats;

require dirname(__DIR__).'/src/bootstrap.php';
$store=Store::connect();
if (!str_starts_with($store->one('SELECT DATABASE() AS db')['db'],'learning_test_')) {throw new RuntimeException('Use an isolated learning_test_ database');}
if (($argv[1]??'')==='claim') {
    $store->execute("SET timestamp=UNIX_TIMESTAMP('2027-03-02 00:01:00')");
    $audit=new Audit($store);
    $actor=(new Accounts($store,$audit))->find((int)$argv[2],(int)$argv[3]);
    echo "ready\n";
    fflush(STDOUT);
    if (trim((string)fgets(STDIN))!=='claim') {exit(2);}
    echo json_encode((new WorkshopSeats($store,$audit))->respond($actor,(int)$argv[4]),JSON_THROW_ON_ERROR),"\n";
    exit;
}
(new Schema($store))->migrate();
$store->execute("SET timestamp=UNIX_TIMESTAMP('2027-03-01 00:00:00')");
$audit=new Audit($store);
$accounts=new Accounts($store,$audit);
$catalog=new Catalog($store,$audit);
$classes=new Admissions($store,$catalog,$accounts,$audit);
$staff=new TeachingStaff($store,$accounts,$audit);
$calendar=new WorkshopCalendar($store,$audit);
$seats=new WorkshopSeats($store,$audit);
$tenant='workshop-'.bin2hex(random_bytes(5));
$password=bin2hex(random_bytes(20));
$admin=$accounts->provision(['tenant'=>$tenant,'tenant_name'=>'实训中心','email'=>'admin@example.test','name'=>'教务','password'=>$password]);
$person=fn($role,$name)=>$accounts->create($admin,['email'=>$name.'@example.test','name'=>$name,'password'=>$password,'roles'=>[$role]]);
$teacher=$person('instructor','mentor');
$course=$catalog->create($admin,['slug'=>'instrument-inspection']);
$revision=$catalog->draft($admin,$course['id'],['title'=>'仪表检查','summary'=>'合成实训','pass_score'=>60,'minimum_study_seconds'=>0,'retake_mode'=>'highest',
    'chapters'=>[['title'=>'读数练习','kind'=>'text','content'=>'练习记录','duration_seconds'=>600,'required_seconds'=>0,'rights_basis'=>'original','rights_reference'=>'合成样例']]]);
$catalog->publish($admin,$course['id'],$revision['id'],['edit_version'=>1]);
$terms=[];
foreach (['march-a','march-b'] as $code) {
    $term=$classes->createCohort($admin,['course_id'=>$course['id'],'code'=>$code,'name'=>$code,'starts_on'=>'2027-03-01','ends_on'=>'2027-03-31','capacity'=>12,'registration_open'=>true])['id'];
    $staff->set($admin,$term,$teacher->accountId,['duty'=>'instructor']);
    $terms[]=$term;
}
[$first,$second]=$terms;
$count=0;
$same=function($expected,$actual,$message)use(&$count) {
    if ($expected!==$actual) {throw new RuntimeException($message.' '.json_encode([$expected,$actual],JSON_THROW_ON_ERROR));}
    $count++;
};
$room=$calendar->room($admin,['code'=>'lab-a','name'=>'一号实训室','stations'=>8]);
$other=$calendar->room($admin,['code'=>'lab-b','name'=>'二号实训室','stations'=>12]);
$slot=['room_id'=>$room['id'],'instructor_id'=>$teacher->accountId,'reference'=>'morning','item_code'=>'gauge','title'=>'仪表实操',
    'starts_at'=>'2027-03-06T09:00:00Z','ends_at'=>'2027-03-06T11:00:00Z','checkin_opens'=>'2027-03-06T08:45:00Z','checkin_closes'=>'2027-03-06T09:15:00Z',
    'checkout_opens'=>'2027-03-06T10:45:00Z','checkout_closes'=>'2027-03-06T11:15:00Z','seats'=>12];
$session=$calendar->schedule($admin,$first,$slot);
$same(8,$session['seats'],'8 workstations cap 12 requested seats');
$same($session['id'],$calendar->schedule($admin,$first,$slot)['id'],'Scheduling replay');
try {$calendar->schedule($admin,$second,array_replace($slot,['room_id'=>$other['id']]));throw new RuntimeException('Double booked teacher');}
catch (Problem $problem) {
    $same('workshop_resource_conflict',$problem->reason,'Teacher collision rejected');
    $same($session['id'],$problem->details['session_id'],'Clash links the existing session');
}
$students=[];$enrollments=[];
for ($n=0;$n<10;$n++) {
    $students[$n]=$person('learner','learner-'.$n);
    $enrollments[$n]=$classes->enroll($students[$n],$first,[],'register');
}
$same([...array_fill(0,8,'enrolled'),'waitlisted','waitlisted'],array_column($enrollments,'state'),'Existing enrollment entry enforces workshop seats');
$classes->withdraw($students[0],$enrollments[0]['id']);
$classes->withdraw($students[0],$enrollments[0]['id']);
$offer=$classes->detail($students[8],$enrollments[8]['id']);
$same(['reserved','pending'],[$offer['state'],$offer['workshop_invitation']['state']],'First waiting learner receives the time-limited offer');
$same('waitlisted',$classes->detail($students[9],$enrollments[9]['id'])['state'],'Repeated withdrawal did not release a second seat');
$store->execute("SET timestamp=UNIX_TIMESTAMP('2027-03-01 23:59:59')");
$same([],$seats->advance($admin,$first)['invited'],'Still reserved immediately before expiry');
$store->execute("SET timestamp=UNIX_TIMESTAMP('2027-03-02 00:00:00')");
$same([$enrollments[9]['id']],$seats->sweep(100)['invited'],'Scheduled sweep offers next learner the seat exactly at expiry');
$same([],$seats->advance($admin,$first)['invited'],'Concurrent operator retry did not send a second invitation');
$same('expired',$seats->respond($students[8],$enrollments[8]['id'])['state'],'Expired seat cannot be claimed');
$claimants=[];
for ($i=0;$i<2;$i++) {
    $child=proc_open([PHP_BINARY,__FILE__,'claim',(string)$admin->tenantId,(string)$students[9]->accountId,(string)$enrollments[9]['id']],
        [['pipe','r'],['pipe','w'],STDERR],$streams);
    if (!$child || trim((string)fgets($streams[1]))!=='ready') {throw new RuntimeException('Claim worker unavailable');}
    $claimants[]=[$child,$streams[0],$streams[1]];
}
foreach ($claimants as [$child,$input,$output]) {fwrite($input,"claim\n");fclose($input);}
$responses=[];
foreach ($claimants as [$child,$input,$output]) {
    $responses[]=json_decode(stream_get_contents($output),true,flags:JSON_THROW_ON_ERROR);
    fclose($output);
    $same(0,proc_close($child),'Independent confirmation process exits successfully');
}
[$confirmed,$replayed]=$responses;
$same($confirmed,$replayed,'Two concurrent confirmation processes agree after invitation recovery');
$same('confirmed',$confirmed['state'],'Restarted claim confirmed');
$same($confirmed,$seats->respond($students[9],$enrollments[9]['id']),'Lost response replay returns the same accepted seat');
$same(8,$classes->cohort($admin,$first)['occupied'],'Eight enrolled after expiry, promotion and confirmation');
$people=new LearningCloud\WorkshopParticipants($store,$audit);
$attendance=new LearningCloud\WorkshopAttendance($store,$audit);
$qual=new LearningCloud\WorkshopQualifications($store,$audit);
$decision=['reference'=>'graduation','reason'=>'教务复核出勤与操作记录'];
$worker=$students[9];$enrollment=$enrollments[9]['id'];
$registration=$people->book($worker,$session['id'],$enrollment);
$participant=$registration['participant_id'];
$steps=[['code'=>'inspect','title'=>'检查仪器'],['code'=>'read','title'=>'读取仪表'],['code'=>'record','title'=>'记录结果']];
$people->assign($admin,$participant,['mentor_id'=>$teacher->accountId,'group_code'=>'team-a','station'=>'工位二','checklist'=>$steps]);
$blind=$person('instructor','blind-marker');
$staff->set($admin,$first,$blind->accountId,['duty'=>'assistant']);
$deny=function($reason,$fn)use($same) {
    try {$fn();} catch (Problem $e) {$same($reason,$e->reason,'Rejected action');return;}
    throw new RuntimeException('Unexpectedly accepted '.$reason);
};
$deny('training_roster_not_found',fn()=>$people->listing($blind,$session['id']));
$deny('workshop_participant_not_found',fn()=>$attendance->detail($blind,$participant));
$assignment=['mentor_id'=>$teacher->accountId,'group_code'=>'team-a','station'=>'工位三','checklist'=>$steps];
$deny('workshop_participant_not_found',fn()=>$people->assign($blind,$participant,$assignment));
$deny('assigned_group_required',fn()=>$people->assign($teacher,$participant,array_replace($assignment,['group_code'=>'team-b'])));
$same('工位三',$people->assign($teacher,$participant,$assignment)['station'],'Mentor allocates own group workstation');
$same([$participant],array_column($people->listing($teacher,$session['id'])['items'],'id'),'Mentor receives only own group');
$move=function($record,string $from,string $to) {
    foreach (['starts_at','ends_at','checkin_opens','checkin_closes','checkout_opens','checkout_closes'] as $field) {$record[$field]=str_replace($from,$to,$record[$field]);}
    return $record;
};
$next=$calendar->schedule($admin,$first,$move(array_replace($slot,['reference'=>'second','item_code'=>'calibration']),'03-06','03-07'));
$makeup=$calendar->schedule($admin,$second,$move(array_replace($slot,['reference'=>'makeup','item_code'=>'calibration','is_makeup'=>true]),'03-06','03-10'));
$in=$attendance->ticket($worker,$participant,['direction'=>'in']);
$deny('outside_attendance_window',fn()=>$attendance->mark($worker,$participant,$in));
$clock=fn($value)=>$store->execute('SET timestamp='.(int)strtotime($value.' UTC'));
$clock('2027-03-06 09:00:00');
$mark=$attendance->mark($worker,$participant,$in);
$same($mark,$attendance->mark($worker,$participant,$in),'Ticket replay yields original raw mark');
foreach ($steps as $step) {
    $attendance->observe($teacher,$participant,['step_code'=>$step['code'],'score'=>85,'observation'=>'操作过程符合清单','evidence_ref'=>'fixture-'.$step['code']]);
}
$observed=array_column($attendance->detail($worker,$participant)['observations'],'digest');
$same(3,count(array_unique($observed)),'Three observations carry independent digests');
$clock('2027-03-06 11:00:00');
$attendance->mark($worker,$participant,$attendance->ticket($worker,$participant,['direction'=>'out']));
$same(['gauge'],array_keys($people->completedItems($admin->tenantId,$enrollment)),'One of two required items attended');
$clock('2027-03-08 10:00:00');
$progress=$qual->progress($worker,$enrollment);
$same([2,1],[$progress['required'],$progress['attended']],'One of two sessions on learner record');
$same([$makeup['id']],array_column($progress['available_makeups'],'id'),'Only available cross-cohort makeup for the missing item');
$deny('required_sessions_missing',fn()=>$qual->complete($admin,$enrollment,$decision));
$remedial=$people->book($worker,$makeup['id'],$enrollment)['participant_id'];
$people->assign($admin,$remedial,$assignment);
$clock('2027-03-10 09:15:00');
foreach ($steps as $step) {
    $attendance->observe($teacher,$remedial,['step_code'=>$step['code'],'score'=>90,'observation'=>'补课实操合格','evidence_ref'=>'makeup-'.$step['code']]);
}
$clock('2027-03-10 11:00:00');
$attendance->mark($worker,$remedial,$attendance->ticket($worker,$remedial,['direction'=>'out']));
$note=['reference'=>'lost-in','reason'=>'上班扫码漏记','evidence_ref'=>'纸质签到表行八'];
$attendance->note($worker,$remedial,'dispute',$note);
$attested=$attendance->note($admin,$remedial,'correction',$note+['corrected_in'=>'2027-03-10T09:00:00Z','corrected_out'=>'2027-03-10T11:00:00Z']);
$facts=$attendance->detail($worker,$remedial);
$same([1,2],[count($facts['marks']),count($facts['notes'])],'Correction retains raw check-out and employee dispute');
$same(['gauge','calibration'],array_keys($people->completedItems($admin->tenantId,$enrollment)),'Remedial attendance counts under original cohort');
$same($observed,array_column($attendance->detail($worker,$participant)['observations'],'digest'),'Makeup retains initial evidence');
$cancelled=$calendar->schedule($admin,$second,$move(array_replace($slot,['reference'=>'replacement-lab','item_code'=>'gauge','is_makeup'=>true]),'03-06','03-11'));
$alternate=$students[1];$alternateId=$enrollments[1]['id'];
$cancelPart=$people->book($alternate,$cancelled['id'],$alternateId)['participant_id'];
$token=$attendance->ticket($alternate,$cancelPart,['direction'=>'in']);
$attendance->note($alternate,$cancelPart,'dispute',$note);
$calendar->cancel($admin,$cancelled['id'],['reason'=>'场地检修']);
$deny('workshop_attendance_unavailable',fn()=>$attendance->mark($alternate,$cancelPart,$token));
$same('dispute',$attendance->detail($alternate,$cancelPart)['notes'][0]['kind'],'Cancellation keeps dispute');
$frozen=$qual->complete($admin,$enrollment,$decision);
$same($frozen,$qual->complete($admin,$enrollment,$decision),'Lost response to review does not duplicate credits');
$same(2,$qual->progress($worker,$enrollment)['attended'],'Two distinct items after makeup');
$deny('session_already_credited',fn()=>$calendar->cancel($admin,$makeup['id'],['reason'=>'不得撤销已认可的补训']));

foreach ([[$session,'06'],[$next,'07']] as [$event,$day]) {
    $clock("2027-03-$day 09:00:00");
    $present=[];
    foreach (range(1,$day==='06'?7:5) as $index) {
        $part=$people->book($students[$index],$event['id'],$enrollments[$index]['id'])['participant_id'];
        $people->assign($admin,$part,array_replace($assignment,['station'=>'工位'.($index+1)]));
        $attendance->mark($students[$index],$part,$attendance->ticket($students[$index],$part,['direction'=>'in']));
        if ($index>5) {continue;}
        foreach ($steps as $step) {
            $attendance->observe($teacher,$part,['step_code'=>$step['code'],'score'=>84,'observation'=>'独立完成操作','evidence_ref'=>"station-$part-".$step['code']]);
        }
        $present[$index]=$part;
    }
    $clock("2027-03-$day 11:00:00");
    foreach ($present as $index=>$part) {
        $attendance->mark($students[$index],$part,$attendance->ticket($students[$index],$part,['direction'=>'out']));
    }
}
$clock('2027-03-11 12:00:00');
foreach (range(1,5) as $index) {$qual->complete($admin,$enrollments[$index]['id'],$decision);}
$rubrics=new LearningCloud\CompetencyRubrics($store,$audit);
$rubric=$rubrics->publish($admin,'initial',['code'=>'instrument','title'=>'仪表操作','level'=>'一级','previous_revision'=>0,'passing_score'=>60,'arbitration_gap'=>15,
    'dimensions'=>[['code'=>'operate','name'=>'实操','weight_pct'=>100,'minimum_score'=>60,'mandatory'=>true,'evidence_kind'=>'document','evidence_scope'=>'personal','evidence_requirement'=>'提交读数记录']]]);
$rubrics->bind($admin,$first,'bind-instrument',['rubric_id'=>$rubric['rubric_id']]);
$tasks=new LearningCloud\Practicums($store,$staff,$audit);
$evidence=new LearningCloud\PracticumEvidence($store,$tasks,$audit);
$review=new LearningCloud\PracticumReviews($store,$audit);
$certs=new LearningCloud\CompetencyCertification($store,$audit);
$judges=['first'=>$person('instructor','judge-one'),'second'=>$person('instructor','judge-two')];
$task=$tasks->publish($teacher,$first,['title'=>'仪表资格考核','instructions'=>'记录现场读数','sample'=>'记录表','due_at'=>'2027-03-25T10:00:00Z'])['practicum_id'];
foreach ([9,1,2,3,4,6] as $index) {
    $member=$students[$index];
    $team=$tasks->assign($teacher,$task,['name'=>'考核组'.$index,'members'=>[['learner_id'=>$member->accountId,'responsibility'=>'操作仪器','material'=>'校准记录']]]);
    $teamId=$team['team_id'];
    $tasks->contribution($member,$task,$teamId,['previous_revision'=>0,'body'=>'完成复测并提交个人记录']);
    $file=$evidence->upload($member,$task,$teamId,['dimension_code'=>'operate','content_base64'=>base64_encode('复测记录'.$index),'anchor'=>['page'=>1]]);
    $submission=$evidence->submit($member,$task,['team_id'=>$teamId,'attempt'=>1,'rubric_rev'=>1,'artifact_hashes'=>[$file['digest']]]);
    $case=$review->prepare($admin,$submission['submission_id'],['assignment_id'=>$team['assignment_ids'][0],
        'excerpts'=>[['artifact_id'=>$file['artifact_id'],'anonymous_text'=>'观察到读数符合公差']]])['case_id'];
    foreach ($judges as $seat=>$judge) {
        $review->assign($admin,$case,['seat'=>$seat,'reviewer_id'=>$judge->accountId]);
        $review->score($judge,$case,['scores'=>[['code'=>'operate','score'=>85,'reason'=>'复测结果符合量规']]]);
    }
    if ($index===6) {
        $deny('approved_workshop_completion_required',fn()=>$store->transaction(fn()=>$certs->issue($admin,$case)));
        continue;
    }
    $award=$store->transaction(fn()=>$certs->issue($admin,$case));
    $source=LearningCloud\WorkshopQualifications::source($store,$admin->tenantId,$award['credential_id']);
    $same([$session['id'],$index===9?$makeup['id']:$next['id']],array_column($source['sessions'],'session_id'),'Issued credential resolves its actual attended sessions');
    if ($index===9) {$same($frozen['digest'],$source['digest'],'Signed evidence digest retained in native credential');}
}
$report=$qual->report($admin,$first);
$same([10,8,6,5,60.0,5],[$report['registered'],$report['attended'],$report['completed'],$report['issued'],$report['completion_percent'],count($report['credentials'])],'Distinct enrolled cohort funnel with five signed credential records');
echo "Workshop scheduling, seat recovery, mentoring, graduation and native certification: $count assertions passed.\n";
