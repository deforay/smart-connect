<?php

namespace Application\Model;

use Application\Service\CommonService;
use Application\Session\Container;
use Laminas\Db\Sql\Expression;
use Laminas\Db\Sql\Select;
use Laminas\Db\Sql\Sql;

/**
 * Server-side DataTables grid over one table, with an edit button per row
 * for roles allowed to edit. Each listed column is shown as an escaped
 * cell, so the table needs $adapter, $table and $commonService.
 */
trait EditableGridTrait
{
    /**
     * @param array|\ArrayAccess $parameters DataTables request: paging, sorting and search
     * @param string[] $columns columns to show, sort and search, in grid order
     */
    private function fetchEditableGrid($parameters, $acl, array $columns, string $controller, string $idColumn): array
    {
        $sql = new Sql($this->adapter);
        $select = $sql->select($this->table);
        $this->applyGridSearch($select, $parameters, $columns);

        $filteredCount = $this->countGridRows($sql, clone $select);
        $totalCount = $this->countGridRows($sql, $sql->select($this->table));

        $sortClauses = [];
        for ($i = 0; $i < (int) ($parameters['iSortingCols'] ?? 0); $i++) {
            $sortColumn = (int) ($parameters['iSortCol_' . $i] ?? 0);
            if (isset($columns[$sortColumn]) && ($parameters['bSortable_' . $sortColumn] ?? '') == 'true') {
                $direction = strtolower((string) ($parameters['sSortDir_' . $i] ?? '')) === 'desc' ? 'DESC' : 'ASC';
                $sortClauses[] = $columns[$sortColumn] . ' ' . $direction;
            }
        }
        if ($sortClauses !== []) {
            $select->order(implode(',', $sortClauses));
        }

        if (isset($parameters['iDisplayStart']) && $parameters['iDisplayLength'] != '-1') {
            $select->limit((int) $parameters['iDisplayLength'])->offset((int) $parameters['iDisplayStart']);
        }

        $editLabel = $this->commonService->translate('Edit');
        $canEdit = (bool) $acl->isAllowed((new Container('credo'))->roleCode, $controller, 'edit');

        $cells = [];
        foreach ($this->adapter->query($sql->buildSqlString($select), $this->adapter::QUERY_MODE_EXECUTE) as $record) {
            $cells[] = $this->editableGridRow($record, $columns, $canEdit ? $editLabel : null, $idColumn);
        }

        return [
            'sEcho' => (int) $parameters['sEcho'],
            'iTotalRecords' => $totalCount,
            'iTotalDisplayRecords' => $filteredCount,
            'aaData' => $cells,
        ];
    }

    /**
     * Every word of the global search must match at least one column, and
     * each per-column search must match its own column.
     */
    private function applyGridSearch(Select $select, $parameters, array $columns): void
    {
        $platform = $this->adapter->getPlatform();
        $contains = static fn(string $column, string $term): string
            => $column . ' LIKE ' . $platform->quoteValue('%' . $term . '%');

        $conditions = [];
        $globalSearch = (string) ($parameters['sSearch'] ?? '');
        if ($globalSearch !== '') {
            foreach (explode(' ', $globalSearch) as $word) {
                $anyColumn = array_map(static fn(string $column): string => $contains($column, $word), $columns);
                $conditions[] = '(' . implode(' OR ', $anyColumn) . ')';
            }
        }
        foreach ($columns as $position => $column) {
            $columnSearch = (string) ($parameters['sSearch_' . $position] ?? '');
            if (($parameters['bSearchable_' . $position] ?? '') == 'true' && $columnSearch !== '') {
                $conditions[] = $contains($column, $columnSearch);
            }
        }
        if ($conditions !== []) {
            $select->where(implode(' AND ', $conditions));
        }
    }

    private function countGridRows(Sql $sql, Select $select): int
    {
        $select->columns(['total' => new Expression('COUNT(*)')]);
        $result = $this->adapter->query($sql->buildSqlString($select), $this->adapter::QUERY_MODE_EXECUTE)->current();
        return (int) $result['total'];
    }

    private function editableGridRow($record, array $columns, ?string $editLabel, string $idColumn): array
    {
        $row = array_map(static fn(string $column): string => CommonService::escapeTitleCase($record[$column]), $columns);
        if ($editLabel !== null) {
            $row[] = '<a href="edit/' . base64_encode((string) $record[$idColumn]) . '" class="btn green" style="margin-right: 2px;" title="' . $editLabel . '"><i class="fa fa-pencil"> ' . $editLabel . '</i></a>';
        }
        return $row;
    }
}
