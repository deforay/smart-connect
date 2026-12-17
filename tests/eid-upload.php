<?php

declare(strict_types=1);

/*
 * An EID upload where one record cannot be stored.
 *
 * A batch holds up to 5,000 records. One duplicate key used to fail the whole
 * request with HTTP 500, so the sender resent the same batch on every run and
 * no EID result after it ever arrived.
 *
 * Run: php tests/eid-upload.php
 */

namespace Eid\Service {
    // CLI fixtures are not HTTP uploads. Keep the production parser and cleanup path.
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
    }

    final class EidUploadServices
    {
        public function __construct(private EidUploadTrace $trace) {}

        public function get(string $name): object|array
        {
            $trace = $this->trace;
            return match ($name) {
                'Config' => [],
                'CommonService' => new class {
                    public function getTableFieldsAsArray(string $table, array $unwanted = []): array
                    {
                        return array_fill_keys(['sample_code', 'remote_sample_code', 'lab_id', 'facility_id', 'vlsm_instance_id'], null);
                    }
                },
                'EidSampleTableWithoutCache' => new class($trace) {
                    public function __construct(private EidUploadTrace $trace) {}
                    public function insertOrUpdate(array $data): int
                    {
                        if (in_array($data['sample_code'], $this->trace->failOn, true)) {
                            throw new \Laminas\Db\Adapter\Exception\InvalidQueryException(
                                "Duplicate entry '{$data['sample_code']}-40' for key 'uniq_dash_form_eid_sample_code_lab_id'"
                            );
                        }
                        $this->trace->stored[] = $data['sample_code'] . '@' . $data['lab_id'];
                        return count($this->trace->stored);
                    }
                },
                'DashApiReceiverStatsTable' => new class($trace) {
                    public function __construct(private EidUploadTrace $trace) {}
                    public function insert(array $row): void
                    {
                        $this->trace->stats[] = $row;
                    }
                    public function updateFacilityAttributes(...$args): void {}
                },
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
    check($response['status'] === 'success', 'the batch still succeeds, so the sender moves on');
    check($trace->stored === ['EID-1@39', 'EID-3@40'], 'the records around the bad one are stored');
    check($counts === ['received' => 3, 'processed' => 2], 'the counts show one record not stored');
    check(($trace->stats[0]['status'] ?? null) === 'partial', 'the receipt says partial');
    $log = logText();
    check(substr_count($log, 'EID records not stored') === 1, 'one error line for the batch');
    check(str_contains($log, 'EID-2') && str_contains($log, 'Duplicate entry'), 'the error names the record and the reason');

    // Nothing in the batch can be stored.
    $trace = new EidUploadTrace();
    $trace->failOn = ['EID-1', 'EID-2'];
    [$response, $counts] = upload($trace, [$row('EID-1', 39), $row('EID-2', 39)], $aggregator);
    check($response['status'] === 'failed', 'a batch with nothing stored fails, so it is sent again');
    check(($trace->stats[0]['status'] ?? null) === 'failed', 'the receipt says failed');

    // A sender whose credential names one laboratory sends many records for another.
    $before = substr_count(logText(), 'claimed an identity');
    $trace = new EidUploadTrace();
    [$response] = upload($trace, [$row('EID-1', 39), $row('EID-2', 39), $row('EID-3', 39)], ['lab_id' => 40, 'instance_uuid' => 'sts-instance']);
    check($trace->stored === ['EID-1@40', 'EID-2@40', 'EID-3@40'], 'the credential laboratory is still applied');
    check(substr_count(logText(), 'claimed an identity') - $before === 1, 'the mismatch is logged once, not once per record');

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
