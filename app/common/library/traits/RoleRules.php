<?php

namespace app\common\library\traits;

use util\Tree;

/** 平台和租户角色编辑共用的范围检查与下级权限联动。 */
trait RoleRules
{
    /**
     * 解析严格正整数ID，拒绝根、布尔、浮点、前导零及溢出
     * @param mixed $value 原始ID
     * @return int|null 正整数或null
     */
    protected function normalizePositiveInt($value)
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || !preg_match('/^[1-9]\d*$/D', $value)) {
            return null;
        }
        $intValue = filter_var($value, FILTER_VALIDATE_INT);
        return ($intValue === false || $intValue <= 0) ? null : $intValue;
    }

    /** 仅允许查询或提交当前可管理的角色。 */
    protected function requireGroupId($value): int
    {
        $id = $this->normalizePositiveInt($value);
        if ($id === null || !in_array($id, $this->childrenGroupIds)) {
            $this->error(__('The parent group exceeds permission limit'));
        }
        return $id;
    }

    /** 缺失权限树数据时拒绝保存，保留主动清空权限的语义。 */
    protected function submittedRules(array $params, $row = null): array
    {
        $pid = $this->requireGroupId($params['pid'] ?? null);
        if ($row && in_array($pid, Tree::instance()->getChildrenIds($row->id, true))) {
            $this->error(__('The parent group can not be its own child or itself'));
        }
        $raw = $params['rules'] ?? null;
        if (!is_string($raw) || ($raw !== '' && $raw !== '*' && !preg_match('/^[1-9]\d*(?:,[1-9]\d*)*$/D', $raw))) {
            $this->error(__('Invalid parameters'));
        }
        $parent = $this->model->find($pid);
        if (!$parent) {
            $this->error(__('The parent group can not found'));
        }
        $rules = $raw === '' ? [] : array_unique(explode(',', $raw));
        foreach ([explode(',', $parent->rules), $this->auth->getRuleIds()] as $allowed) {
            if (!in_array('*', $allowed, true)) {
                $rules = array_intersect($allowed, $rules);
            }
        }
        return $rules;
    }

    /** 在父角色事务内收紧下级权限，任一更新失败时整体回滚。 */
    protected function restrictChildRules(int $id, array $rules): void
    {
        $childIds = Tree::instance()->getChildrenIds($id);
        if (!$childIds || in_array('*', $rules, true)) {
            return;
        }
        foreach ($this->model->whereIn('id', $childIds)->select() as $child) {
            $childRules = explode(',', $child->rules);
            $filtered = in_array('*', $childRules, true) ? $rules : array_intersect($childRules, $rules);
            if (!$child->save(['rules' => implode(',', $filtered)])) {
                throw new \RuntimeException(__('Operation failed'));
            }
        }
    }
}
