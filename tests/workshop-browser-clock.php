<?php
declare(strict_types=1);

use LearningCloud\Store;

require dirname(__DIR__).'/src/bootstrap.php';
$store=Store::connect();
$date=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$argv[1]??'',new DateTimeZone('UTC'));
if (!$date || $date->format('Y-m-d H:i:s')!==$argv[1] || !str_starts_with($store->one('SELECT DATABASE() AS db')['db'],'learning_test_')) {
    throw new RuntimeException('Expected a UTC test clock and a learning_test_ database');
}
$store->execute('UPDATE workshop_test_clock SET tick=? WHERE id=1',[$date->getTimestamp()]);
if (Store::connect()->one('SELECT UNIX_TIMESTAMP() AS clock')['clock']!==$date->getTimestamp()) {
    throw new RuntimeException('Configure the dedicated test MySQL user to initialize each connection from workshop_test_clock');
}
