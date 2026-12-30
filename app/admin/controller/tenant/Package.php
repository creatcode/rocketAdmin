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

    /** 列表页独立令牌字段，避免弹窗表单刷新会话令牌导致删除失败 */
    public const INDEX_TOKEN = '__token_tenant_package_index__';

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

        //列表页渲染时生成独立令牌，AJAX数据请求不轮换以免页面令牌失效
        $this->view->assign('indexToken', $this->rotateListToken(self::INDEX_TOKEN));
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
                if (!isset($params['rules'])) {
                    $this->error('套餐权限未加载，请刷新后重试');
                }
                $ruleIds = $this->formatRuleIds($params['rules']);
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
                if (!isset($params['rules'])) {
                    $this->error('套餐权限未加载，请刷新后重试');
                }
                $ruleIds = $this->formatRuleIds($params['rules']);
                unset($params['rules']);

                Db::startTrans();
                try {
                    $row = $this->model->where('id', $row->id)->lock(true)->find();
                    if (!$row) {
                        throw new \think\Exception(__('No Results were found'));
                    }
                    if (!$row->save($params)) {
                        throw new \think\Exception('套餐保存失败');
                    }
                    // 未改动树时不重建关系，保留界面没有展示的历史节点。
                    if ($this->request->post('rules_unchanged') !== '1') {
                        $this->savePackageRules((int)$row->id, $ruleIds);
                    }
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
        //仅接受原始POST：isPost()可被 X-HTTP-Method-Override 或 _method 伪装绕过，method(true)取原始方法兜底
        if (!$this->request->isPost() || $this->request->method(true) !== 'POST') {
            $this->error(__("Invalid parameters"));
        }
        $this->checkListPostToken(self::INDEX_TOKEN);

        $ids = $ids ?: $this->request->post('ids');
        if (!is_scalar($ids) || !preg_match('/^[1-9]\d*(?:,[1-9]\d*)*$/D', (string)$ids)) {
            $this->error(__("Invalid parameters"));
        }
        $deleteIds = array_values(array_unique(explode(',', (string)$ids)));
        Db::startTrans();
        try {
            // 先锁定套餐，再核对引用，开户和变更套餐使用同一行锁。
            $locked = $this->model->where('id', 'in', $deleteIds)->order('id')->lock(true)->column('id');
            if (count($locked) !== count($deleteIds) || array_diff($deleteIds, $locked)) {
                throw new \think\Exception(__('No Results were found'));
            }
            if (TenantShop::where('package_id', 'in', $deleteIds)->lock(true)->find()) {
                throw new \think\Exception('套餐已被租户使用，请先调整租户套餐或将套餐状态改为隐藏');
            }
            if (TenantCategory::where('default_package_id', 'in', $deleteIds)->lock(true)->find()) {
                throw new \think\Exception('套餐仍是租户类别的默认套餐，请先调整类别');
            }
            if (!$this->model->destroy(array_map('intval', $locked))) {
                throw new \think\Exception('套餐删除失败');
            }
            TenantPackageRule::where('package_id', 'in', $deleteIds)->delete();
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }

        $this->success();
    }

    /**
     * 批量更新前校验列表页独立令牌，复用公共批量更新流程。
     *
     * @param mixed $ids 套餐ID
     * @return void
     */
    public function multi($ids = null)
    {
        //仅接受原始POST：isPost()可被方法伪装绕过，method(true)取原始方法兜底
        if (!$this->request->isPost() || $this->request->method(true) !== 'POST') {
            $this->error(__('Invalid parameters'));
        }
        $this->checkListPostToken(self::INDEX_TOKEN);
        return parent::multi($ids);
    }

    /**
     * 读取套餐权限树
     *
     * @internal
     */
    public function roletree()
    {
        $id = $this->request->post('id', 0);
        if ((!is_int($id) && !is_string($id)) || !preg_match('/^(0|[1-9]\d*)$/D', (string)$id)) {
            $this->error(__('Invalid parameters'));
        }
        if (!$this->auth->check($id ? 'tenant.package/edit' : 'tenant.package/add')) {
            $this->error(__('You have no permission'));
        }
        if ($id && !$this->model->find($id)) {
            $this->error(__('No Results were found'));
        }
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
        $ruleNames = $ruleIds ? TenantAuthRule::whereIn('id', $ruleIds)->where('status', 'normal')->lock(true)->column('name', 'id') : [];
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
