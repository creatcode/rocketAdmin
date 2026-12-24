<?php

namespace app\admin\controller\tenant;

use app\admin\model\TenantAuthRule;
use app\admin\model\TenantCategory;
use app\admin\model\TenantPackage;
use app\admin\model\TenantPackageRule;
use app\admin\model\TenantShop;
use app\common\controller\Backend;
use app\common\service\TenantPermissionService;
use think\facade\Db;
use util\Tree;

/**
 * 租户套餐
 *
 * @icon   fa fa-diamond
 * @remark 套餐是租户菜单和功能授权的主线，租户类别不直接参与权限计算
 */
class Package extends Backend
{
    /**
     * @var TenantPackage
     */
    protected $model = null;
    protected $searchFields = 'id,name,code';
    protected $multiFields = 'status';
    protected $noNeedRight = ['roletree'];
    protected $excludeFields = ['id', 'createtime', 'updatetime'];

    /**
     * 初始化
     *
     * @return void
     */
    public function initialize()
    {
        parent::initialize();
        $this->model = new TenantPackage();
        $this->view->assign('durationTypeList', $this->model->getDurationTypeList());
        $this->view->assign('statusList', $this->model->getStatusList());
        $this->assignconfig('durationTypeList', $this->model->getDurationTypeList());
        $this->assignconfig('statusList', $this->model->getStatusList());
    }

    /**
     * 查看
     */
    public function index()
    {
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            list($where, $sort, $order, $offset, $limit) = $this->buildparams();
            $total = $this->model->where($where)->count();
            $list = $this->model->where($where)->order($sort, $order)->limit($offset, $limit)->select();

            // 只统计当前页套餐的规则数量，避免每次列表请求都聚合整张关联表
            $packageIds = array_values(array_filter(array_map('intval', array_column($list->toArray(), 'id'))));
            $ruleCounts = $packageIds
                ? TenantPackageRule::where('package_id', 'in', $packageIds)->group('package_id')->column('count(*)', 'package_id')
                : [];

            foreach ($list as &$row) {
                $row['rules_count'] = (int)($ruleCounts[$row['id']] ?? 0);
            }
            unset($row);

            return json(['total' => $total, 'rows' => $list]);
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
            $params = $this->preExcludeFields($this->request->post('row/a', [], 'strip_tags'));
            if ($params) {
                $ruleIds = $this->formatRuleIds($params['rules'] ?? '');
                unset($params['rules']);

                Db::startTrans();
                try {
                    if (!$this->model->save($params)) {
                        throw new \think\Exception('套餐保存失败');
                    }
                    $this->savePackageRules((int)$this->model->id, $ruleIds);
                    Db::commit();
                } catch (\Throwable $e) {
                    Db::rollback();
                    $this->error($e->getMessage());
                }
                $this->success();
            }
            $this->error(__('Parameter %s can not be empty', ''));
        }

        return $this->view->fetch();
    }

    /**
     * 编辑
     */
    public function edit($ids = null)
    {
        $row = $this->model->find($ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        if ($this->request->isPost()) {
            $this->token();
            $params = $this->preExcludeFields($this->request->post('row/a', [], 'strip_tags'));
            if ($params) {
                $params = $this->bindTrustedPrimaryKey($params, $row);
                $ruleIds = $this->formatRuleIds($params['rules'] ?? '');
                unset($params['rules']);

                Db::startTrans();
                try {
                    if (!$row->save($params)) {
                        throw new \think\Exception('套餐保存失败');
                    }
                    $this->savePackageRules((int)$row->id, $ruleIds);
                    Db::commit();
                } catch (\Throwable $e) {
                    Db::rollback();
                    $this->error($e->getMessage());
                }
                $this->success();
            }
            $this->error(__('Parameter %s can not be empty', ''));
        }

        $this->view->assign('row', $row);
        return $this->view->fetch();
    }

    /**
     * 删除
     */
    public function del($ids = "")
    {
        if (!$this->request->isPost()) {
            $this->error(__("Invalid parameters"));
        }

        $ids = $ids ?: $this->request->post('ids');
        $deleteIds = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)$ids)))));
        if (!$deleteIds) {
            $this->error(__("Invalid parameters"));
        }

        $usedCount = TenantShop::where('package_id', 'in', $deleteIds)->count();
        if ($usedCount > 0) {
            $this->error('套餐已被租户使用，请先调整租户套餐或将套餐状态改为隐藏');
        }
        if (TenantCategory::where('default_package_id', 'in', $deleteIds)->count()) {
            $this->error('套餐仍是租户类别的默认套餐，请先调整类别');
        }

        Db::startTrans();
        try {
            $this->model->destroy($deleteIds);
            TenantPackageRule::where('package_id', 'in', $deleteIds)->delete();
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }

        $this->success();
    }

    /**
     * 读取套餐权限树
     *
     * @internal
     */
    public function roletree()
    {
        if (!$this->auth->check('tenant.package/add') && !$this->auth->check('tenant.package/edit')) {
            $this->error(__('You have no permission'));
        }
        $id = (int)$this->request->post('id');
        $currentRuleIds = $id ? TenantPackageRule::where('package_id', $id)->column('rule_id') : [];
        $ruleList = collect((new TenantAuthRule())->where('status', 'normal')->order('weigh', 'desc')->order('id', 'asc')->select())->toArray();
        $ruleList = array_values(array_filter($ruleList, function ($rule) {
            return !TenantPermissionService::isRuleHardDeniedForNormalShop((string)($rule['name'] ?? ''));
        }));

        $ruleTree = new Tree();
        $ruleTree->init($ruleList);
        $treeList = $ruleTree->getTreeList($ruleTree->getTreeArray(0), 'name');
        $hasChildrens = [];
        foreach ($treeList as $item) {
            if ($item['haschild']) {
                $hasChildrens[] = $item['id'];
            }
        }

        $nodeList = [];
        foreach ($treeList as $item) {
            $state = ['selected' => in_array($item['id'], $currentRuleIds) && !in_array($item['id'], $hasChildrens)];
            $nodeList[] = ['id' => $item['id'], 'parent' => $item['pid'] ? $item['pid'] : '#', 'text' => __($item['title']), 'type' => 'menu', 'state' => $state];
        }
        $this->success('', null, $nodeList);
    }

    /**
     * 保存套餐权限节点
     *
     * @param int $packageId
     * @param array $ruleIds
     * @return void
     */
    protected function savePackageRules(int $packageId, array $ruleIds): void
    {
        $ruleNames = $ruleIds ? TenantAuthRule::whereIn('id', $ruleIds)->where('status', 'normal')->column('name', 'id') : [];
        if ($ruleIds && count($ruleNames) != count($ruleIds)) {
            throw new \think\Exception('套餐包含不存在或已停用的菜单规则');
        }
        foreach ($ruleNames as $ruleName) {
            if (TenantPermissionService::isRuleHardDeniedForNormalShop((string)$ruleName)) {
                throw new \think\Exception('套餐包含普通店铺禁用的菜单规则');
            }
        }
        TenantPackageRule::where('package_id', $packageId)->delete();
        $dataset = [];
        foreach ($ruleIds as $ruleId) {
            $dataset[] = ['package_id' => $packageId, 'rule_id' => $ruleId];
        }
        if ($dataset) {
            (new TenantPackageRule())->saveAll($dataset);
        }
    }

    /**
     * 格式化权限节点ID
     *
     * @param mixed $rules
     * @return array
     */
    protected function formatRuleIds($rules): array
    {
        $ruleIds = $rules === '' ? [] : (is_array($rules) ? $rules : explode(',', (string)$rules));
        foreach ($ruleIds as $ruleId) {
            if (!is_scalar($ruleId) || !ctype_digit((string)$ruleId) || $ruleId <= 0) {
                $this->error('菜单规则ID无效');
            }
        }
        return array_values(array_unique(array_filter(array_map('intval', $ruleIds))));
    }
}
