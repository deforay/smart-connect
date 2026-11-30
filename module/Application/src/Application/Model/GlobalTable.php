<?php

namespace Application\Model;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\TableGateway\AbstractTableGateway;
use Laminas\Db\Sql\Sql;
use Application\Service\CommonService;


class GlobalTable extends AbstractTableGateway
{

    protected $table = 'dash_global_config';
    public $sm = null;
    public $adapter;
    public CommonService $commonService;

    public function __construct(Adapter $adapter, $commonService, $sm = null)
    {
        $this->adapter = $adapter;
        $this->sm = $sm;
        $this->commonService = $commonService;
    }

    public function getGlobalValue($globalName)
    {
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $sQuery = $sql->select()->from('dash_global_config')->where(array('name' => $globalName));
        $sQueryStr = $sql->buildSqlString($sQuery);
        $configValues = $dbAdapter->query($sQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
        return $configValues[0]['value'];
    }

    public function fetchAllConfig($parameters)
    {

        $aColumns = array('display_name', 'value');

        $sLimit = "";
        if (isset($parameters['iDisplayStart']) && $parameters['iDisplayLength'] != '-1') {
            $sOffset = $parameters['iDisplayStart'];
            $sLimit = $parameters['iDisplayLength'];
        }



        $sOrder = "";
        if (isset($parameters['iSortCol_0'])) {
            for ($i = 0; $i < (int) $parameters['iSortingCols']; $i++) {
                if ($parameters['bSortable_' . (int) $parameters['iSortCol_' . $i]] == "true") {
                    $sOrder .= $aColumns[(int) $parameters['iSortCol_' . $i]] . " " . (strtolower($parameters['sSortDir_' . $i]) === 'desc' ? 'DESC' : 'ASC') . ",";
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


        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $sQuery = $sql->select()->from('dash_global_config')
            ->where(array('status' => 'active'));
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

        $sQueryStr = $sql->buildSqlString($sQuery); // Get the string of the Sql, instead of the Select-instance
        //echo $sQueryStr;die;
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
            "iTotalRecords" => $iFilteredTotal,
            "iTotalDisplayRecords" => $iFilteredTotal,
            "aaData" => array()
        );
        $escape = static fn($value): string => htmlspecialchars(
            ucwords((string) $value),
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
        foreach ($rResult as $aRow) {
            $currentVal = $aRow['value'];
            if ($aRow['display_name'] == 'Language') {
                $currentVal = $this->fetchLocaleDetailsById('display_name', $aRow['value']);
            }
            $row = [];
            $row[] = $escape($this->commonService->translate($aRow['display_name']));
            $row[] = $escape($currentVal);
            $output['aaData'][] = $row;
        }
        return $output;
    }

    public function fetchAllGlobalConfig()
    {
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $sQuery = $sql->select()->from('dash_global_config');
        $sQueryStr = $sql->buildSqlString($sQuery);
        $configValues = $dbAdapter->query($sQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
        $size = count($configValues);
        $arr = [];
        // now we create an associative array so that we can easily create view variables
        for ($i = 0; $i < $size; $i++) {
            $arr[$configValues[$i]['name']] = $configValues[$i]['value'];
        }

        // using assign to automatically create view variables
        // the column names will now become view variables
        return $arr;
    }

    public function updateConfigDetails($params)
    {
        $updateRes = 0;
        //for logo deletion
        if (isset($params['removedLogoImage']) && trim($params['removedLogoImage']) != "" && file_exists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo" . DIRECTORY_SEPARATOR . basename($params['removedLogoImage']))) {
            unlink(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo" . DIRECTORY_SEPARATOR . basename($params['removedLogoImage']));
            $this->update(array('value' => ''), array('name' => 'logo'));
        }
        if (isset($params['removedLogoImageTop']) && trim($params['removedLogoImageTop']) != "" && file_exists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo" . DIRECTORY_SEPARATOR . basename($params['removedLogoImageTop']))) {
            unlink(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo" . DIRECTORY_SEPARATOR . basename($params['removedLogoImageTop']));
            $this->update(array('value' => ''), array('name' => 'left_top_logo'));
        }
        //for logo updation
        $extension = CommonService::imageUploadExtension($_FILES['logo']['name'] ?? null);
        if ($extension !== null) {
            if (!file_exists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo") && !is_dir(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo")) {
                mkdir(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo");
            }
            $string = CommonService::generateRandomString(6) . ".";
            $imageName = "logo-" . $string . $extension;
            if (move_uploaded_file($_FILES["logo"]["tmp_name"], UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo" . DIRECTORY_SEPARATOR . $imageName)) {
                $this->update(array('value' => $imageName), array('name' => 'logo'));
            }
        }
        $extension = CommonService::imageUploadExtension($_FILES['leftTopLogo']['name'] ?? null);
        if ($extension !== null) {
            if (!file_exists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo") && !is_dir(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo")) {
                mkdir(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo");
            }
            $string = CommonService::generateRandomString(6) . ".";
            $imageName = "logo-" . $string . $extension;
            if (move_uploaded_file($_FILES["leftTopLogo"]["tmp_name"], UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo" . DIRECTORY_SEPARATOR . $imageName)) {
                $this->update(array('value' => $imageName), array('name' => 'left_top_logo'));
            }
        }
        //for non-logo field updation
        foreach ($params as $fieldName => $fieldValue) {
            if ($fieldName != 'removedLogoImage') {
                $updateRes = $this->update(array('value' => $fieldValue), array('name' => $fieldName));
            }
        }
        return $updateRes;
    }

    public function fetchActiveLocales()
    {
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $localeQuery = $sql->select()->from(array('locale' => 'dash_locale_details'));
        $loclaeQueryStr = $sql->buildSqlString($localeQuery);
        return $dbAdapter->query($loclaeQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
    }

    public function fetchLocaleDetailsById($column, $localeId)
    {
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $localeQuery = $sql->select()->from('dash_locale_details')
            ->columns(array($column))
            ->where(array('locale_id' => $localeId));
        $loclaeQueryStr = $sql->buildSqlString($localeQuery);
        $localeResult = $dbAdapter->query($loclaeQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->current();
        return !empty($localeResult->$column) ? $localeResult->$column : null;
    }
}
