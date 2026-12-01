<?php
declare(strict_types=1);

use LearningCloud\Accounts;
use LearningCloud\Admissions;
use LearningCloud\Audit;
use LearningCloud\Catalog;
use LearningCloud\Store;

// Run from the checkout whose database behavior is being exercised.
require getcwd().'/src/bootstrap.php';
$store=Store::connect();
if (!str_starts_with($store->one('SELECT DATABASE() AS db')['db'],'learning_test_')) {throw new RuntimeException('Use an isolated learning_test_ schema');}
$audit=new Audit($store);
$accounts=new Accounts($store,$audit);
$admissions=new Admissions($store,new Catalog($store,$audit),$accounts,$audit);
$mode=$argv[1]??'';
if ($mode==='seed') {
    $fixture=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR);
    $actor=$accounts->find($fixture['tenant'],$fixture['actor']);
    foreach (array_slice($fixture['contenders'],0,6) as $learner) {
        $last=$admissions->enroll($actor,$fixture['cohort'],['learner_id'=>$learner],"upgrade-$learner");
    }
    if ($last['state']!=='waitlisted') {throw new RuntimeException('Missing unfinished admission');}
    $result=['pending'=>$last['id'],'cohort'=>$fixture['cohort'],'tenant'=>$fixture['tenant'],'actor'=>$fixture['actor']];
} elseif ($mode==='facts') {
    $result=[];
    foreach (['accounts','account_roles','enrollments','cohorts','course_revisions','competency_credentials','qualification_role_events','practicum_submissions'] as $table) {
        $order=$store->all("SELECT COLUMN_NAME AS col FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX",[$table]);
        if (!$order) {throw new RuntimeException("Unknown table or missing primary key: $table");}
        $rows=$store->all("SELECT * FROM $table ORDER BY ".implode(',',array_column($order,'col')));
        $result[$table]=[count($rows),hash('sha256',serialize($rows))];
    }
    if (!$result['competency_credentials'][0] || !$result['qualification_role_events'][0]) {throw new RuntimeException('Missing V4 qualification records');}
} elseif ($mode==='resume') {
    $fixture=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR);
    $actor=$accounts->find($fixture['tenant'],$fixture['actor']);
    $id=$fixture['pending'];
    $before=$admissions->detail($actor,$id);
    $first=$store->one("SELECT id FROM enrollments WHERE tenant_id=? AND cohort_id=? AND state='enrolled' ORDER BY id LIMIT 1",[$actor->tenantId,$fixture['cohort']]);
    $admissions->withdraw($actor,$first['id']);
    $after=$admissions->detail($actor,$id);
    if ($before['state']!=='waitlisted' || $after['state']!=='enrolled' || $after['workshop_invitation']!==null) {throw new RuntimeException('V4 FIFO admission failed');}
    $result=['pending'=>$id,'from'=>$before['state'],'to'=>$after['state'],'occupied'=>$admissions->cohort($actor,$fixture['cohort'])['occupied']];
} else {throw new RuntimeException('Expected seed, facts or resume');}
echo json_encode($result,JSON_THROW_ON_ERROR),PHP_EOL;
