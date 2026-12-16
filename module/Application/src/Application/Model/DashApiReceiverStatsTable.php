<?php

namespace Application\Model;


use Laminas\Db\Sql\Sql;
use Application\Session\Container;
use Laminas\Db\Adapter\Adapter;
use \Application\Service\CommonService;
use Laminas\Db\Sql\Predicate\Expression;
use Laminas\Db\TableGateway\AbstractTableGateway;

class DashApiReceiverStatsTable extends AbstractTableGateway
{

    public $table = 'dash_api_receiver_stats';
    public $adapter;

    public function __construct(Adapter $adapter)
    {
        $this->adapter = $adapter;
    }

    public function add($params)
    {
        return $this->insert($params);
    }

    public function fetchLabSyncStatus($params)
    {
        $queryContainer = new Container('query');
        $dbAdapter = $this->adapter;

        $sql = "SELECT
        fd.facility_id,
        fd.facility_name AS labName,
        MAX(ds.received_on) AS latest,
        (
            SELECT
                JSON_ARRAYAGG(
                    JSON_OBJECT(
                        'received_on', received_on,
                        'number_of_records_processed', number_of_records_processed,
                        'source', source
                    )
                )
            FROM (
                SELECT
                    received_on,
                    number_of_records_processed,
                    source
                FROM
                    dash_api_receiver_stats
                WHERE
                    lab_id = fd.facility_id AND
                    source = ds.source
                ORDER BY
                    received_on DESC
                LIMIT 5
            ) AS subquery
        ) AS last_5_syncs,
        ds.source AS source_from,
        ds.test_type AS test_type
    FROM
        facility_details AS fd
    INNER JOIN
        dash_api_receiver_stats AS ds
    ON
        fd.facility_id = ds.lab_id
    WHERE
        fd.facility_type = 2 AND
        fd.status LIKE 'active'
    GROUP BY
        fd.facility_id,
        ds.source
    ORDER BY
        latest DESC;
    ";

        $queryContainer->syncStatus = $sql;
        return $dbAdapter->query($sql, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
    }

    public function updateFacilityAttributes($facilityId, $currentDateTime = null, $lastUpdateSource = null)
    {
        $currentDateTime = $currentDateTime ?? CommonService::getDateTime();
        return $this->adapter->query(
            "UPDATE facility_details SET facility_attributes = JSON_SET(COALESCE(facility_attributes, '{}'), '$.lastDashboardHeartBeat', ?, '$.lastUpdateSource', ?)
                WHERE facility_id IN (?)",
            [$currentDateTime, $lastUpdateSource, $facilityId]
        );
    }
}
