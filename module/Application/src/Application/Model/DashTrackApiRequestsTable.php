<?php

namespace Application\Model;

use Exception;
use Throwable;
use Laminas\Db\Sql\Sql;
use Laminas\Db\Sql\Predicate\Expression as WhereExpression;
use Application\Session\Container;
use Laminas\Db\Adapter\Adapter;
use Application\Service\CommonService;
use Application\Model\BaseTableGateway;

class DashTrackApiRequestsTable extends BaseTableGateway
{

    public $table = 'dash_track_api_requests';
    public $adapter;

    public function __construct(Adapter $adapter)
    {
        $this->adapter = $adapter;
    }

    public function fetchSyncHistoryType()
    {
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $sQuery = $sql->select()->from(array('a' => "dash_track_api_requests"))->columns(array('request_type'))->group('request_type');
        $sQueryStr = $sql->buildSqlString($sQuery);
        return $dbAdapter->query($sQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
    }
    public function fetchAllDashTrackApiRequestsByGrid($parameters, $acl)
    {


        $aColumns = array('transaction_id', 'number_of_records', 'request_type', 'test_type', 'outcome', "api_url", "DATE_FORMAT(requested_on,'%d-%b-%Y')");
        $orderColumns = array('transaction_id', 'number_of_records', 'request_type', 'test_type', 'outcome', 'api_url', 'requested_on');


        $sLimit = "";
        if (isset($parameters['iDisplayStart']) && $parameters['iDisplayLength'] != '-1') {
            $sOffset = $parameters['iDisplayStart'];
            $sLimit = $parameters['iDisplayLength'];
        }



        $sOrder = "";
        if (isset($parameters['iSortCol_0'])) {
            for ($i = 0; $i < (int) $parameters['iSortingCols']; $i++) {
                if ($parameters['bSortable_' . (int) $parameters['iSortCol_' . $i]] == "true") {
                    $sOrder .= $orderColumns[(int) $parameters['iSortCol_' . $i]] . " " . (strtolower($parameters['sSortDir_' . $i]) === 'desc' ? 'DESC' : 'ASC') . ",";
                }
            }
            $sOrder = substr_replace($sOrder, "", -1);
        }



        $sWhere = "";
        if (isset($parameters['sSearch']) && $parameters['sSearch'] != "") {
            $searchArray = explode(" ", $parameters['sSearch']);
            $sWhereSub = "";
            foreach ($searchArray as $search) {
                if ($sWhereSub == "") {
                    $sWhereSub .= "(";
                } else {
                    $sWhereSub .= " AND (";
                }
                $colSize = count($aColumns);

                for ($i = 0; $i < $colSize; $i++) {
                    if ($i < $colSize - 1) {
                        $sWhereSub .= $aColumns[$i] . " LIKE " . $this->adapter->getPlatform()->quoteValue('%' . $search . '%') . " OR ";
                    } else {
                        $sWhereSub .= $aColumns[$i] . " LIKE " . $this->adapter->getPlatform()->quoteValue('%' . $search . '%') . " ";
                    }
                }
                $sWhereSub .= ")";
            }
            $sWhere .= $sWhereSub;
        }
        /* Individual column filtering */
        $counter = count($aColumns);

        /* Individual column filtering */
        for ($i = 0; $i < $counter; $i++) {
            if (isset($parameters['bSearchable_' . $i]) && $parameters['bSearchable_' . $i] == "true" && $parameters['sSearch_' . $i] != '') {
                if ($sWhere == "") {
                    $sWhere .= $aColumns[$i] . " LIKE " . $this->adapter->getPlatform()->quoteValue('%' . $parameters['sSearch_' . $i] . '%') . " ";
                } else {
                    $sWhere .= " AND " . $aColumns[$i] . " LIKE " . $this->adapter->getPlatform()->quoteValue('%' . $parameters['sSearch_' . $i] . '%') . " ";
                }
            }
        }


        $common = new CommonService();
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $sQuery = $sql->select()->from(array('a' => "dash_track_api_requests"));

        [$startDate, $endDate] = $common->convertDateRange($parameters['daterange'] ?? '');

        if (!empty($startDate) && !empty($endDate)) {
            $sQuery->where(new WhereExpression('a.requested_on BETWEEN ? AND ?', [$startDate . ' 00:00:00', $endDate . ' 23:59:59']));
        }

        if (isset($parameters['syncedType']) && trim($parameters['syncedType']) != '') {
            $sQuery->where(['a.request_type' => $parameters['syncedType']]);
        }
        if (isset($parameters['testType']) && trim($parameters['testType']) != '') {
            $sQuery->where(['a.test_type' => $parameters['testType']]);
        }

        $outcome = trim((string) ($parameters['outcome'] ?? ''));
        if ($outcome === 'failures') {
            $sQuery->where(['a.outcome' => ['failed', 'partial']]);
        } elseif (in_array($outcome, ['success', 'partial', 'failed'], true)) {
            $sQuery->where(['a.outcome' => $outcome]);
        }
        if (isset($sWhere) && $sWhere != "") {
            $sQuery->where($sWhere);
        }

        if (isset($sOrder) && $sOrder != "") {
            $sQuery->order($sOrder);
        }

        if (isset($sLimit) && isset($sOffset)) {
            $sQuery->limit($sLimit);
            $sQuery->offset($sOffset);
        }

        // Get the string of the Sql, instead of the Select-instance
        $sQueryStr = $sql->buildSqlString($sQuery);
        // echo $sQueryStr;die;
        $rResult = $dbAdapter->query($sQueryStr, $dbAdapter::QUERY_MODE_EXECUTE);

        /* Data set length after filtering */
        $sQuery->reset('limit');
        $sQuery->reset('offset');
        $fQuery = $sql->buildSqlString($sQuery);
        $aResultFilterTotal = $dbAdapter->query($fQuery, $dbAdapter::QUERY_MODE_EXECUTE);
        $iFilteredTotal = count($aResultFilterTotal);

        /* Total data set length */
        $iTotal = $this->select()->count();
        $output = array(
            "sEcho" => (int) $parameters['sEcho'],
            "iTotalRecords" => $iTotal,
            "iTotalDisplayRecords" => $iFilteredTotal,
            "aaData" => array()
        );
        $xdays = 10;
        $loginContainer = new Container('credo');
        $role = $loginContainer->roleCode;
        $view = (bool) $acl->isAllowed($role, 'Application\Controller\ApiSyncHistoryController', 'show-params');
        // Remote instances send these values and DataTables writes them
        // through innerHTML, so each one is escaped before it reaches the grid.
        $escape = static fn($value): string => htmlspecialchars(
            (string) $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
        foreach ($rResult as $key => $aRow) {
            $row = [];
            $row[] = $escape($aRow['transaction_id']);
            $row[] = $escape($aRow['number_of_records']);
            $row[] = $escape(str_replace("-", " ", ($aRow['request_type'])));
            $row[] = $escape(strtoupper($aRow['test_type']));
            $row[] = $this->outcomeLabel($aRow);
            $row[] = $escape($aRow['api_url']);
            $row[] = $escape($common->humanReadableDateFormat($aRow['requested_on'], true));
            if ($view) {
                $row[] = '<a href="javascript:void(0);" class="btn btn-success btn-xs" style="margin-right: 2px;" title="Result" onclick="showModal(\'/api-sync-history/show-params/' . base64_encode($aRow['api_track_id']) . '\',1200,720);"> Show Params</a>';
            }
            $output['aaData'][] = $row;
        }
        return $output;
    }

    /**
     * The outcome column, as a coloured label carrying the HTTP status.
     *
     * Rows written before 3.2.0 have no outcome, and calling those a failure
     * would be a lie, so they read as unknown.
     *
     * @param array|\ArrayAccess $row A row as the result set yields it, which
     *                                is an ArrayObject rather than an array.
     */
    private function outcomeLabel($row)
    {
        $outcome = $row['outcome'] ?? null;
        $httpStatus = $row['http_status'] ?? null;

        if (empty($outcome)) {
            return '<span class="text-muted" title="Recorded before outcomes were tracked">&mdash;</span>';
        }

        $class = match ($outcome) {
            'failed' => 'label-danger',
            'partial' => 'label-warning',
            'success' => 'label-success',
            default => 'label-default',
        };

        $label = '<span class="label ' . $class . '">' . htmlspecialchars(strtoupper((string) $outcome), ENT_QUOTES) . '</span>';

        if (!empty($httpStatus)) {
            $label .= ' <small>' . htmlspecialchars((string) $httpStatus, ENT_QUOTES) . '</small>';
        }

        if (!empty($row['error_message'])) {
            $label = '<span title="' . htmlspecialchars((string) $row['error_message'], ENT_QUOTES) . '">' . $label . '</span>';
        }

        return $label;
    }

    /**
     * @param array $outcome Optional. Any of http_status, outcome,
     *                       error_message, error_id, failed_records,
     *                       duration_ms. Trailing and optional so the legacy
     *                       call sites keep working unchanged.
     */
    public function addApiTracking($transactionId, $user, $numberOfRecords, $requestType, $testType, $url = null, $requestData = null, $responseData = null, $format = null, $labId = null, array $outcome = [])
    {
        try {
            $common = new CommonService();
            $requestData = $common->toJSON($requestData);
            $responseData = $common->toJSON($responseData);

            $folderPath = VAR_PATH . DIRECTORY_SEPARATOR . 'api-payloads';
            if ($requestData !== null && $requestData !== '' && $requestData != '[]') {
                $common->makeDirectory($folderPath . DIRECTORY_SEPARATOR . 'requests');
                $common->zipJson($requestData, "$folderPath/requests/$transactionId.json");
            }
            if ($responseData !== null && $responseData !== '' && $responseData != '[]') {
                $common->makeDirectory($folderPath . DIRECTORY_SEPARATOR . 'responses');
                $common->zipJson($responseData, "$folderPath/responses/$transactionId.json");
            }

            $data = [
                'transaction_id' => $transactionId ?? null,
                'requested_by' => $user ?? 'system',
                'requested_on' => $common->getDateTime(),
                'number_of_records' => $numberOfRecords ?? 0,
                'request_type' => $requestType ?? null,
                'test_type' => $testType ?? null,
                'api_url' => $url ?? null,
                'facility_id' => $labId ?? null,
                'data_format' => $format ?? null
            ];
            if ($requestData !== null && $requestData !== '' && $requestData != '[]') {
                // $data['api_params'] = '/uploads/requests/' . $transactionId . '.json';
                $data['request_data'] = 'var/api-payloads/requests/' . $transactionId . '.json';
            }
            if ($responseData !== null && $responseData !== '' && $responseData != '[]') {
                $data['response_data'] = 'var/api-payloads/responses/' . $transactionId . '.json';
            }

            // Whitelisted rather than merged wholesale, so a caller passing a
            // stray key cannot turn the insert into a column error.
            foreach (['http_status', 'outcome', 'error_message', 'error_id', 'failed_records', 'duration_ms'] as $column) {
                if (isset($outcome[$column])) {
                    $data[$column] = $outcome[$column];
                }
            }

            return $this->insert($data);
        } catch (Throwable $exc) {
            // $this->db does not exist on a TableGateway, so the old
            // $this->db->getLastError() call threw from inside the handler and
            // replaced the real DB error with "Invalid magic property access".
            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
            return 0;
        }
    }

    public function fetchSyncHistoryById($id)
    {
        return $this->selectOne(array('api_track_id' => $id));
    }
}
