<?php

namespace Application\Model;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Sql\Sql;
use Laminas\Db\TableGateway\AbstractTableGateway;
use Application\Service\CommonService;


class RolesTable extends AbstractTableGateway
{
    use EditableGridTrait;

    protected $table = 'dash_user_roles';
    public $sm = null;
    public $adapter;
    public CommonService $commonService;

    public function __construct(Adapter $adapter, $commonService, $sm = null)
    {
        $this->adapter = $adapter;
        $this->commonService = $commonService;
        $this->sm = $sm;
    }

    public function addRolesDetails($params)
    {
        if (trim($params['roleName'] != '')) {
            $rolesdata = array(
                'role_name' => $params['roleName'],
                'role_code' => $params['roleCode'],
                'status' => $params['status'],
            );

            $this->insert($rolesdata);
            return $this->lastInsertValue;
        }

    }

    public function updateRolesDetails($params)
    {
        if (trim($params['roleName']) != "" && trim($params['roleId']) != "") {
            $roleId = base64_decode($params['roleId']);
            $rolesdata = array(
                'role_name' => $params['roleName'],
                'role_code' => $params['roleCode'],
                'status' => $params['status']
            );
            $this->update($rolesdata, ['role_id' => (int) $roleId]);
            return $roleId;
        }
    }

    public function fetchAllRoles()
    {
        $dbAdapter = $this->adapter;
        $sql = new Sql($this->adapter);
        $resourceQuery = $sql->select()->from('dash_resources')->order('display_name');
        $resourceQueryStr = $sql->buildSqlString($resourceQuery); // Get the string of the Sql, instead of the Select-instance
        $resourceResult = $dbAdapter->query($resourceQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
        $n = count($resourceResult);
        for ($i = 0; $i < $n; $i++) {
            $privilageQuery = $sql->select()->from('dash_privileges')->where(array('resource_id' => $resourceResult[$i]['resource_id']))->order('display_name');
            $privilageQueryStr = $sql->buildSqlString($privilageQuery); // Get the string of the Sql, instead of the Select-instance
            $resourceResult[$i]['privileges'] = $dbAdapter->query($privilageQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
        }
        return $resourceResult;
    }

    public function fetchRoles()
    {
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $sQuery = $sql->select()->from(array('r' => 'dash_user_roles'));
        $sQueryStr = $sql->buildSqlString($sQuery);
        return $dbAdapter->query($sQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
    }

    public function fetchAllRoleDetails($parameters, $acl)
    {
        return $this->fetchEditableGrid(
            $parameters,
            $acl,
            ['role_name', 'role_code', 'status'],
            'Application\Controller\RolesController',
            'role_id'
        );
    }

    public function getRolesDetails($id)
    {
        $dbAdapter = $this->adapter;
        $sql = new Sql($dbAdapter);
        $sQuery = $sql->select()->from('dash_user_roles')->where(array('role_id' => $id));
        $sQueryStr = $sql->buildSqlString($sQuery);
        return $dbAdapter->query($sQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->current();
    }

    public function mapRolesPrivileges($params)
    {
        try {
            $roleCode = $params['roleCode'];
            $sql = new Sql($this->adapter);
            $dbAdapter = $this->adapter;

            // Get or insert role
            $query = $sql->select()->from('dash_user_roles')->where(array('role_code' => $roleCode));
            $roleQueryStr = $sql->buildSqlString($query); // Get the string of the Sql, instead of the Select-instance
            $role = $dbAdapter->query($roleQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
            $roleId = $role[0]['role_id'];

            $mapQuery = $sql->select()->from('dash_roles_privileges_map')->where(array('role_id' => $roleId));
            $roleMapCheckQueryStr = $sql->buildSqlString($mapQuery);
            $roleMapCheck = $dbAdapter->query($roleMapCheckQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();

            if (!empty($roleMapCheck)) {
                //  delete records before insert
                $delete = $sql->delete('dash_roles_privileges_map');
                $delete->where(array('role_id' => $roleId));
                // Execute the delete statement
                $statement = $sql->prepareStatementForSqlObject($delete);
                $statement->execute();
            }

            foreach ($params['resource'] as $resourceName => $privileges) {
                foreach ($privileges as $key => $privilege) {
                    if ($privilege === 'allow') {
                        $query = $sql->select()->from('dash_privileges')->where(array('resource_id' => $resourceName, 'privilege_name' => $key));
                        $privilegeQueryStr = $sql->buildSqlString($query); // Get the string of the Sql, instead of the Select-instance
                        $privilegeRes = $dbAdapter->query($privilegeQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
                        $privilegeId = $privilegeRes[0]['privilege_id'];

                        $sql = new Sql($dbAdapter);

                        $insert = $sql->insert('dash_roles_privileges_map');
                        $data = array(
                            'role_id' => $roleId,
                            'privilege_id' => $privilegeId
                        );
                        $insert->values($data);
                        $statement = $sql->prepareStatementForSqlObject($insert);
                        $result = $statement->execute();
                    }
                }
            }
        } catch (\Exception $exc) {

            error_log($exc->getMessage());
            error_log($exc->getTraceAsString());
        }
    }

    public function fetchPrivilegesMapByRoleId($roleId) {
        $sql = new Sql($this->adapter);
        $dbAdapter = $this->adapter;
        $rolePrivmaps = [];
        if($roleId != '') {
            $query = $sql->select()->from('dash_roles_privileges_map')->where(array('role_id' => $roleId));
            $privMapQueryStr = $sql->buildSqlString($query); // Get the string of the Sql, instead of the Select-instance
            $rolePrivmaps = $dbAdapter->query($privMapQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
        }
        return $rolePrivmaps;
    }

    public function fecthAllActiveRoles()
    {
        $dbAdapter = $this->adapter;
        $sql = new Sql($this->adapter);
        $query = $sql->select()->from('dash_user_roles')->order('role_name')->where(array('status' => 'active'));
        $roleQueryStr = $sql->buildSqlString($query); // Get the string of the Sql, instead of the Select-instance
        return $dbAdapter->query($roleQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
    }

    public function getAllPrivilegesMap(){
        $sql = new Sql($this->adapter);
        $dbAdapter = $this->adapter;

        $selectRolePrivileges = $sql->select()->from('dash_roles_privileges_map')->columns(['role_id', 'privilege_id']);
        $rolePrivilegesQueryStr = $sql->buildSqlString($selectRolePrivileges);
        $rolePrivileges = $dbAdapter->query($rolePrivilegesQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
        return $rolePrivileges;
    }

    public function getAllPrivileges(){
        $sql = new Sql($this->adapter);
        $dbAdapter = $this->adapter;

        $selectPrivileges = $sql->select()->from('dash_privileges')->columns(['privilege_id', 'resource_id', 'privilege_name']);
        $privilegesQueryStr = $sql->buildSqlString($selectPrivileges);
        $privileges = $dbAdapter->query($privilegesQueryStr, $dbAdapter::QUERY_MODE_EXECUTE)->toArray();
        return $privileges;
    }
}
