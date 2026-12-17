<?php

declare(strict_types=1);

/*
 * A VL or EID upload where one record cannot be stored.
 *
 * A batch holds up to 5,000 records. One duplicate key used to fail the whole
 * request with HTTP 500, so the sender resent the same batch on every run and
 * no EID result after it ever arrived.
 *
 * Run: php tests/result-upload.php
 */

namespace Eid\Service {
    // CLI fixtures are not HTTP uploads. Keep the production parser and cleanup path.
    function move_uploaded_file(string $from, string $to): bool
    {
        return rename($from, $to);
    }
}

namespace Application\Service {
    function move_uploaded_file(string $from, string $to): bool
    {
        return rename($from, $to);
    }
}

namespace {
    require dirname(__DIR__) . '/vendor/autoload.php';
    // The Eid module is loaded by the module manager, not by Composer.
    require_once dirname(__DIR__) . '/module/Eid/src/Eid/Service/EidSampleService.php';

    use Eid\Service\EidSampleService;

    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'eid-upload-' . bin2hex(random_bytes(4));
    mkdir($root . DIRECTORY_SEPARATOR . 'logs', 0700, true);
    define('VAR_PATH', $root);
    define('LOG_PATH', $root . DIRECTORY_SEPARATOR . 'logs');

    final class EidUploadTrace
    {
        /** @var list<string> */
        public array $stored = [];
        /** @var list<array<string, mixed>> */
        public array $stats = [];
        /** @var list<string> */
        public array $failOn = [];
        /** @var list<string> */
        public array $lockOn = [];
        public bool $heartbeatFails = false;
    }

    // SampleService types its collaborators, so the fakes extend the real classes.
    final class EidUploadCommon extends \Application\Service\CommonService
    {
        public function __construct() {}
        public function getTableFieldsAsArray(string $tableName, array $unwantedColumns = []): array
        {
            return array_fill_keys(['sample_code', 'remote_sample_code', 'lab_id', 'facility_id', 'vlsm_instance_id'], null);
        }
    }

    final class EidUploadStats extends \Application\Model\DashApiReceiverStatsTable
    {
        public function __construct(private EidUploadTrace $trace) {}
        public function insert($set)
        {
            $this->trace->stats[] = $set;
            return 1;
        }
        public function updateFacilityAttributes($facilityId, $currentDateTime = null, $lastUpdateSource = null)
        {
            if ($this->trace->heartbeatFails) {
                throw new \RuntimeException('Lock wait timeout exceeded');
            }
        }
    }

    final class EidUploadServices
    {
        public function __construct(private EidUploadTrace $trace) {}

        public function get(string $name): object|array
        {
            $trace = $this->trace;
            return match ($name) {
                'Config' => [],
                'CommonService' => new EidUploadCommon(),
                'EidSampleTableWithoutCache', 'SampleTableWithoutCache' => new class($trace) {
                    public function __construct(private EidUploadTrace $trace) {}
                    public function insertOrUpdate(array $data): int
                    {
                        // Thrown as laminas-db throws them, with the PDOException behind.
                        $fail = static function (string $state, int $code, string $text): never {
                            $pdo = new \PDOException($text);
                            $pdo->errorInfo = [$state, $code, $text];
                            throw new \Laminas\Db\Adapter\Exception\InvalidQueryException(
                                "Statement could not be executed ($state - $code - $text)",
                                0,
                                $pdo
                            );
                        };
                        if (in_array($data['sample_code'], $this->trace->failOn, true)) {
                            $fail('23000', 1062, "Duplicate entry '{$data['sample_code']}-40' for key 'uniq_dash_form_eid_sample_code_lab_id'");
                        }
                        if (in_array($data['sample_code'], $this->trace->lockOn, true)) {
                            $fail('HY000', 1205, 'Lock wait timeout exceeded; try restarting transaction');
                        }
                        $this->trace->stored[] = $data['sample_code'] . '@' . $data['lab_id'];
                        return count($this->trace->stored);
                    }
                },
                'DashApiReceiverStatsTable' => new EidUploadStats($trace),
                'DashTrackApiRequestsTable' => new class {
                    public function addApiTracking(...$args): void {}
                },
            };
        }
    }

    $failures = 0;
    function check(bool $ok, string $what): void
    {
        global $failures;
        echo ($ok ? 'ok   ' : 'FAIL ') . $what . PHP_EOL;
        if (!$ok) {
            $failures++;
        }
    }

    /** @param list<array<string, mixed>> $rows */
    function upload(EidUploadTrace $trace, array $rows, array $credential): array
    {
        $file = tempnam(sys_get_temp_dir(), 'eid-batch-');
        file_put_contents($file, json_encode(['timestamp' => 1, 'data' => $rows]));
        $_FILES = ['eidFile' => ['name' => 'batch.json', 'tmp_name' => $file]];
        $_POST = ['source' => 'STS'];
        $service = new EidSampleService(new EidUploadServices($trace), null);
        $response = $service->saveFileFromVlsmAPIV2($credential);
        return [$response, $service->lastRecordCounts()];
    }

    function logText(): string
    {
        $text = '';
        foreach (glob(LOG_PATH . DIRECTORY_SEPARATOR . '*.log') ?: [] as $log) {
            $text .= (string) file_get_contents($log);
        }
        return $text;
    }

    $aggregator = ['lab_id' => null, 'instance_uuid' => 'sts-instance'];
    $row = static fn(string $code, int $lab): array => [
        'sample_code' => $code, 'remote_sample_code' => 'R' . $code, 'lab_id' => $lab,
        'facility_id' => 7, 'vlsm_instance_id' => 'sts-instance',
    ];

    // One record of three cannot be stored.
    $trace = new EidUploadTrace();
    $trace->failOn = ['EID-2'];
    [$response, $counts] = upload($trace, [$row('EID-1', 39), $row('EID-2', 39), $row('EID-3', 40)], $aggregator);
    check($response['status'] === 'partial', 'the batch answers partial, which v2 sends as success, so the sender moves on');
    check($trace->stored === ['EID-1@39', 'EID-3@40'], 'the records around the bad one are stored');
    check($counts === ['received' => 3, 'processed' => 2], 'the counts show one record not stored');
    check(($trace->stats[0]['status'] ?? null) === 'partial', 'the receipt says partial');
    $log = logText();
    check(substr_count($log, 'EID records not stored') === 1, 'one error line for the batch');
    check(str_contains($log, 'EID-2') && str_contains($log, 'Duplicate entry'), 'the error names the record and the reason');

    // Nothing in the batch can ever be stored.
    $trace = new EidUploadTrace();
    $trace->failOn = ['EID-1', 'EID-2'];
    [$response, $counts] = upload($trace, [$row('EID-1', 39), $row('EID-2', 39)], $aggregator);
    check($response['status'] === 'partial', 'records that can never store do not hold the sender back');
    check(($trace->stats[0]['status'] ?? null) === 'failed', 'the receipt says failed');

    // A v1 sender reads the status alone.
    $trace = new EidUploadTrace();
    $trace->failOn = ['EID-2'];
    $file = tempnam(sys_get_temp_dir(), 'eid-batch-');
    file_put_contents($file, json_encode(['timestamp' => 1, 'data' => [$row('EID-1', 39), $row('EID-2', 39)]]));
    $_FILES = ['eidFile' => ['name' => 'batch.json', 'tmp_name' => $file]];
    $_SERVER['REQUEST_URI'] = '/api/vlsm-eid';
    $v1 = (new EidSampleService(new EidUploadServices($trace), null))->saveFileFromVlsmAPIV2(null);
    check($v1['status'] === 'success', 'a v1 sender still reads success');

    // A lock wait on one record is not a fault in the record.
    $trace = new EidUploadTrace();
    $trace->lockOn = ['EID-2'];
    $thrown = null;
    try {
        upload($trace, [$row('EID-1', 39), $row('EID-2', 39), $row('EID-3', 39)], $aggregator);
    } catch (\Throwable $e) {
        $thrown = $e;
    }
    check($thrown !== null && str_contains($thrown->getMessage(), 'Lock wait'), 'a lock wait fails the request, so the batch is sent again');
    check($trace->stats === [], 'no receipt claims the batch arrived');

    // The facility last-seen time fails after the record is stored.
    $trace = new EidUploadTrace();
    $trace->heartbeatFails = true;
    [$response, $counts] = upload($trace, [$row('EID-1', 39)], $aggregator);
    check($response['status'] === 'success' && $counts === ['received' => 1, 'processed' => 1], 'a stored record counts as stored');

    // A sender whose credential names one laboratory sends many records for another.
    $before = substr_count(logText(), 'claimed an identity');
    $trace = new EidUploadTrace();
    [$response] = upload($trace, [$row('EID-1', 39), $row('EID-2', 39), $row('EID-3', 39)], ['lab_id' => 40, 'instance_uuid' => 'sts-instance']);
    check($trace->stored === ['EID-1@40', 'EID-2@40', 'EID-3@40'], 'the credential laboratory is still applied');
    check(substr_count(logText(), 'claimed an identity') - $before === 1, 'the mismatch is logged once, not once per record');

    // The same rules for VL.
    /** @param list<array<string, mixed>> $rows */
    function uploadVl(EidUploadTrace $trace, array $rows, ?array $credential): array
    {
        $file = tempnam(sys_get_temp_dir(), 'vl-batch-');
        file_put_contents($file, json_encode(['timestamp' => 1, 'data' => $rows]));
        $_FILES = ['vlFile' => ['name' => 'batch.json', 'tmp_name' => $file]];
        $_POST = ['source' => 'STS'];
        $services = new EidUploadServices($trace);
        $service = (new \ReflectionClass(\Application\Service\SampleService::class))->newInstanceWithoutConstructor();
        $service->sm = $services;
        $service->commonService = $services->get('CommonService');
        $service->apiTrackerTable = $services->get('DashApiReceiverStatsTable');
        return [$service->saveFileFromVlsmAPIV2($credential), $service->lastRecordCounts()];
    }

    $trace = new EidUploadTrace();
    $trace->failOn = ['VL-2'];
    [$response, $counts] = uploadVl($trace, [$row('VL-1', 39), $row('VL-2', 39), $row('VL-3', 39)], $aggregator);
    check($response['status'] === 'partial' && $trace->stored === ['VL-1@39', 'VL-3@39'], 'VL: a duplicate costs only its own record');
    check(($trace->stats[0]['status'] ?? null) === 'partial', 'VL: the receipt says partial');
    check(substr_count(logText(), 'VL records not stored') === 1, 'VL: one error line for the batch');

    $trace = new EidUploadTrace();
    $trace->failOn = ['VL-1'];
    [$response] = uploadVl($trace, [$row('VL-1', 39)], null);
    check($response['status'] === 'success', 'VL: a v1 sender still reads success');

    $trace = new EidUploadTrace();
    $trace->lockOn = ['VL-2'];
    [$response] = uploadVl($trace, [$row('VL-1', 39), $row('VL-2', 39)], $aggregator);
    check($response['status'] === 'failed' && $trace->stats === [], 'VL: a lock wait fails the request, so the batch is sent again');

    $trace = new EidUploadTrace();
    $trace->heartbeatFails = true;
    [$response, $counts] = uploadVl($trace, [$row('VL-1', 39)], $aggregator);
    check($response['status'] === 'success' && $counts === ['received' => 1, 'processed' => 1], 'VL: a stored record counts as stored');

    foreach (glob(LOG_PATH . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        unlink($f);
    }
    rmdir(LOG_PATH);
    foreach (glob($root . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
        unlink($f);
    }
    array_map('rmdir', glob($root . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: []);
    rmdir($root);

    echo $failures === 0 ? "all passed\n" : "$failures failed\n";
    exit($failures === 0 ? 0 : 1);
}
