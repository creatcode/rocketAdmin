<?php

namespace app\admin\controller\user;

use app\common\model\UserRule;
use app\common\controller\Backend;
use util\Tree;

/**
 * 会员规则管理
 *
 * @icon fa fa-circle-o
 */
class Rule extends Backend
{

    /**
     * @var \app\common\model\UserRule
     */
    protected $model = null;
    protected $rulelist = [];
    protected $multiFields = 'ismenu,status';

    public function initialize()
    {
        parent::initialize();
        $this->model = new UserRule();
        $this->view->assign("statusList", $this->model->getStatusList());
        // 必须将结果集转换为数组
        $ruleList = collect($this->model->order('weigh', 'desc')->select())->toArray();
        foreach ($ruleList as $k => &$v) {
            $v['title'] = __($v['title']);
            $v['remark'] = __($v['remark']);
        }
        unset($v);
        Tree::instance()->init($ruleList)->icon = ['&nbsp;&nbsp;&nbsp;&nbsp;', '&nbsp;&nbsp;&nbsp;&nbsp;', '&nbsp;&nbsp;&nbsp;&nbsp;'];
        $this->rulelist = Tree::instance()->getTreeList(Tree::instance()->getTreeArray(0), 'title');
        $ruledata = [0 => __('None')];
        foreach ($this->rulelist as $k => &$v) {
            if (!$v['ismenu']) {
                continue;
            }
            $ruledata[$v['id']] = $v['title'];
        }
        $this->view->assign('ruledata', $ruledata);
    }

    /**
     * 查看
     */
    public function index()
    {
        if ($this->request->isAjax()) {
            $list = $this->rulelist;
            $total = count($this->rulelist);

            $result = array("total" => $total, "rows" => $list);

            return json($result);
        }
        return $this->view->fetch();
    }

    /**
     * 添加
     */
    public function add()
    {
        if ($this->request->isPost()) {
            $this->token();
            $rawParams = $this->request->post("row/a", [], null);
            $params = $this->request->post("row/a", [], 'strip_tags');
            if ($params) {
                $params = $this->validateRuleParams($params, null, is_array($rawParams) ? $rawParams : []);
                $this->request->withPost(array_merge($this->request->post(false), ['row' => $params]));
            }
        }
        return parent::add();
    }

    /**
     * 编辑
     */
    public function edit($ids = null)
    {
        if ($this->request->isPost()) {
            $this->token();
            $row = $this->model->find($ids);
            if (!$row) {
                $this->error(__('No Results were found'));
            }
            $rawParams = $this->request->post("row/a", [], null);
            $params = $this->request->post("row/a", [], 'strip_tags');
            if ($params) {
                $params = $this->validateRuleParams($params, $row, is_array($rawParams) ? $rawParams : []);
                $this->request->withPost(array_merge($this->request->post(false), ['row' => $params]));
            }
        }
        return parent::edit($ids);
    }

    /**
     * 校验并规范化会员规则提交参数
     * @param array $params 过滤后的提交参数
     * @param mixed $row 编辑时的原记录
     * @param array $rawParams 未过滤的原始提交参数
     * @return array 与校验结果一致的待写入参数
     */
    protected function validateRuleParams(array $params, $row = null, array $rawParams = [])
    {
        $rawSource = !empty($rawParams) ? $rawParams : $params;
        $rawPid = array_key_exists('pid', $rawSource) ? $rawSource['pid'] : (array_key_exists('pid', $params) ? $params['pid'] : ($row ? $row['pid'] : 0));
        $rawIsmenu = array_key_exists('ismenu', $rawSource) ? $rawSource['ismenu'] : (array_key_exists('ismenu', $params) ? $params['ismenu'] : ($row ? $row['ismenu'] : 0));
        if ($rawPid === '' || $rawPid === null) {
            $rawPid = 0;
        }
        $pid = $this->normalizeNonNegativeInt($rawPid);
        if ($pid === null) {
            $this->error(__('Invalid parameters'));
        }
        $ismenu = $this->normalizeMenuFlag($rawIsmenu);
        if ($ismenu === null) {
            $this->error(__('Invalid parameters'));
        }
        if ($ismenu === 0 && $pid === 0) {
            $this->error(__('The non-menu rule must have parent'));
        }
        if ($row && $pid === (int)$row['id']) {
            $this->error(__('Can not change the parent to self'));
        }
        if ($row && $pid !== (int)$row['pid']) {
            $childrenIds = Tree::instance()->init(collect(UserRule::select())->toArray())->getChildrenIds($row['id']);
            if (in_array($pid, array_map('intval', $childrenIds), true)) {
                $this->error(__('Can not change the parent to child'));
            }
        }
        if ($pid > 0 && !$this->model->find($pid)) {
            $this->error(__('The parent rule can not found'));
        }
        $name = array_key_exists('name', $params) ? $params['name'] : ($row ? $row['name'] : null);
        if (empty($name) || !is_scalar($name) || !preg_match('/^[a-zA-Z0-9_\/]+$/', (string)$name)) {
            $this->error(__('Invalid parameters'));
        }
        $title = array_key_exists('title', $params) ? $params['title'] : ($row ? $row['title'] : null);
        if (empty($title) || !is_scalar($title)) {
            $this->error(__('Parameter %s can not be empty', __('Title')));
        }
        if (!$row || $name !== $row['name']) {
            $query = $this->model->where('name', $name);
            if ($row) {
                $query->where('id', '<>', $row['id']);
            }
            if ($query->find()) {
                $this->error(__('Name already exist'));
            }
        }
        $params['pid'] = $pid;
        $params['ismenu'] = $ismenu;
        return $params;
    }

    /**
     * 规范化非负整数参数，拒绝布尔、浮点及溢出值
     * @param mixed $value 原始值
     * @return int|null 非负整数或null
     */
    protected function normalizeNonNegativeInt($value)
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (!is_string($value) || !preg_match('/^\d+$/D', $value)) {
            return null;
        }
        $normalized = ltrim($value, '0');
        if ($normalized === '') {
            $normalized = '0';
        }
        $intValue = filter_var($normalized, FILTER_VALIDATE_INT);
        return $intValue === false ? null : $intValue;
    }

    /**
     * 严格校验菜单标记，仅接受0或1
     * @param mixed $value 原始值
     * @return int|null 规范化后的菜单标记或null
     */
    protected function normalizeMenuFlag($value)
    {
        if ($value === 0 || $value === '0') {
            return 0;
        }
        if ($value === 1 || $value === '1') {
            return 1;
        }
        return null;
    }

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

    /**
     * 解析批量删除ID参数，仅保留有效正整数
     * @param mixed $ids 原始ID参数
     * @return array 去重后的正整数ID
     */
    protected function parsePositiveIds($ids)
    {
        if (is_array($ids)) {
            $rawIds = $ids;
        } elseif (is_string($ids) || is_int($ids)) {
            $rawIds = explode(',', (string)$ids);
        } else {
            return [];
        }
        $validIds = [];
        foreach ($rawIds as $rawId) {
            $id = $this->normalizePositiveInt($rawId);
            if ($id !== null) {
                $validIds[$id] = $id;
            }
        }
        return array_values($validIds);
    }

    /**
     * 解析批量更新目标ID，拒绝异常类型避免绕过父级约束校验
     * @param mixed $ids 原始ID参数
     * @return array 去重后的正整数ID
     */
    protected function parseMultiTargetIds($ids)
    {
        if (is_array($ids)) {
            $rawIds = $ids;
        } elseif (is_string($ids) || is_int($ids)) {
            $rawIds = explode(',', (string)$ids);
        } else {
            return [];
        }
        $validIds = [];
        foreach ($rawIds as $rawId) {
            if ($rawId === '') {
                continue;
            }
            $id = $this->normalizePositiveInt($rawId);
            if ($id === null) {
                $this->error(__('Invalid parameters'));
            }
            $validIds[$id] = $id;
        }
        return array_values($validIds);
    }

    /**
     * 批量更新，保持非菜单规则必须有父级的约束
     * @internal
     * @param string $ids 主键
     */
    public function multi($ids = "")
    {
        if (!$this->request->isPost()) {
            $this->error(__('Invalid parameters'));
        }
        $rawIds = $ids ?: $this->request->post('ids', null, null);
        if (empty($rawIds)) {
            $this->error(__('Parameter %s can not be empty', 'ids'));
        }
        $rawParams = $this->request->post('params', null, null);
        if (!is_string($rawParams)) {
            $this->error(__('No rows were updated'));
        }
        parse_str($rawParams, $values);
        // 批量入口仅允许切换菜单和状态，结构与名称统一走单条编辑校验。
        if (!$values || array_diff_key($values, array_flip(explode(',', $this->multiFields)))) {
            $this->error(__('Invalid parameters'));
        }
        if (isset($values['status']) && !in_array($values['status'], ['normal', 'hidden'], true)) {
            $this->error(__('Invalid parameters'));
        }
        if (isset($values['ismenu'])) {
            $values['ismenu'] = $this->normalizeMenuFlag($values['ismenu']);
            if ($values['ismenu'] === null) {
                $this->error(__('Invalid parameters'));
            }
        }
        $targetIds = $this->parseMultiTargetIds($rawIds);
        if (!$targetIds) {
            $this->error(__('Invalid parameters'));
        }
        $where = $this->getDataLimitWhere();
        $where[] = [$this->model->getPk(), 'in', $targetIds];
        try {
            $count = $this->model->db()->getConnection()->transaction(function () use ($where, $values) {
                $rows = $this->model->where($where)->order('id')->lock(true)->select();
                foreach ($rows as $rule) {
                    if (($values['ismenu'] ?? (int)$rule['ismenu']) === 0 && !(int)$rule['pid']) {
                        throw new \RuntimeException(__('The non-menu rule must have parent'));
                    }
                }
                foreach ($rows as $rule) {
                    if (!$rule->save($values)) {
                        throw new \RuntimeException(__('Operation failed'));
                    }
                }
                return count($rows);
            });
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        if ($count > 0) {
            $this->success();
        }
        $this->error(__('No rows were updated'));
    }

    /**
     * 删除
     */
    public function del($ids = "")
    {
        if (!$this->request->isPost()) {
            $this->error(__("Invalid parameters"));
        }
        $ids = ($ids === '' || $ids === null || $ids === false || $ids === []) ? $this->request->post("ids", null, null) : $ids;
        if ($ids) {
            $ids = $this->parsePositiveIds($ids);
            if ($ids) {
                $existingIds = array_values(array_unique(array_map('intval', $this->model->where('id', 'in', $ids)->column('id'))));
                $delIds = [];
                foreach ($ids as $id) {
                    if (!in_array($id, $existingIds, true)) {
                        continue;
                    }
                    $delIds = array_merge($delIds, Tree::instance()->getChildrenIds($id, true));
                }
                $delIds = array_values(array_unique(array_map('intval', $delIds)));
                if ($delIds) {
                    $count = $this->model->where('id', 'in', $delIds)->delete();
                    if ($count) {
                        $this->success();
                    }
                }
            }
        }
        $this->error(__('Operation failed'));
    }
}
