<?php
declare(strict_types=1);

use LearningCloud\Accounts;
use LearningCloud\Actor;
use LearningCloud\Audit;
use LearningCloud\Companies;
use LearningCloud\CompetencyCertification;
use LearningCloud\RoleQualifications;
use LearningCloud\Store;

require dirname(__DIR__) . '/src/bootstrap.php';

$store = Store::connect();
if (!str_starts_with($store->one('SELECT DATABASE() AS db')['db'] ?? '', 'learning_test_')) {
    throw new RuntimeException('An isolated test database is required.');
}
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$instant = new DateTimeImmutable($input['at'], new DateTimeZone('UTC'));
$store->execute('SET timestamp = ' . $instant->getTimestamp());
$actor = new Actor($input['tenant'], $input['account'], 'Fixture administrator', ['admin']);
$audit = new Audit($store);
$service = new RoleQualifications($store, new Companies($store, new Accounts($store, $audit), $audit), $audit);
$company = $input['company'];
$result = match ($input['action']) {
    'issue' => $store->transaction(fn () => (new CompetencyCertification($store, $audit))->issue($actor, $input['case'], ['valid_days' => 30])),
    'policy' => $store->transaction(fn () => $service->publish($actor, $company, $input['policy'])),
    'team' => $service->team($actor, $company, 0, []),
    'scan' => $service->scan($actor, $company, 0),
};
echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
