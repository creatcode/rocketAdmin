<?php

namespace app\admin\controller\tenant;

use app\admin\model\TenantAuthRule;
use app\admin\model\TenantRuleGrant;
use app\admin\model\TenantShop;
use app\common\controller\Backend;
use app\common\service\TenantPermissionService;
use think\facade\Db;
use util\Tree;

/**
 * 租户增值授权
 *
 * @icon   fa fa-key
 * @remark 给单个租户额外开通套餐外功能，可设置独立有效期
 */
class Grant extends Backend
{
    /** 菜单仅收录本控制器支持的业务操作。 */
    protected const ALLOWED_ACTIONS = ['index', 'add', 'edit', 'del', 'multi'];

    /**
     * @var TenantRuleGrant
     */
    protected $model = null;
    protected $searchFields = 'id,shop_id,rule_id';
    protected $multiFields = 'status';
    protected $excludeFields = ['id', 'createtime', 'updatetime'];

    /** 列表页独立令牌字段，避免弹窗表单刷新会话令牌导致删除失败 */
    public const INDEX_TOKEN = '__token_tenant_grant_index__';

    /**
     * 初始化
     *
     * @return void
     */
    public function initialize()
    {
        parent::initialize();
        $this->model = new TenantRuleGrant();

        $shopMap = TenantShop::order('id', 'asc')->column('name', 'id');
        $ruleMap = $this->getRuleMap();
        $this->view->assign('shopdata', $shopMap);
        $this->view->assign('ruledata', $ruleMap);
        $this->view->assign('statusList', $this->model->getStatusList());
        $this->assignconfig('shopdata', $shopMap);
        $this->assignconfig('ruledata', $ruleMap);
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

            // 列表展示只需要当前页涉及的店铺和规则名称，不需要重新生成完整规则树
            $rows = $list->toArray();
            $shopIds = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'shop_id')))));
            $ruleIds = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'rule_id')))));

            $shopMap = $shopIds ? TenantShop::where('id', 'in', $shopIds)->column('name', 'id') : [];
            $ruleMap = $ruleIds ? TenantAuthRule::where('id', 'in', $ruleIds)->column('title', 'id') : [];

            foreach ($list as &$row) {
                $row['shop_text'] = $shopMap[$row['shop_id']] ?? '';
                $row['rule_text'] = isset($ruleMap[$row['rule_id']]) ? __($ruleMap[$row['rule_id']]) : '';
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
            $params = $this->request->post('row/a', [], 'strip_tags');
            if ($params) {
                $params['expiretime'] = $this->formatExpiretime($params['expiretime'] ?? 0);
                $ruleIds = $this->formatRuleIds($params['rule_ids'] ?? ($params['rule_id'] ?? []));
                if (!$ruleIds) {
                    $this->error('请选择授权菜单');
                }
                Db::startTrans();
                try {
                    $this->lockGrantTargets($params['shop_id'] ?? null, $ruleIds);
                    foreach ($ruleIds as $ruleId) {
                        $this->saveGrantRule([
                            'shop_id'    => (int)$params['shop_id'],
                            'rule_id'    => $ruleId,
                            'expiretime' => $params['expiretime'],
                            'remark'     => $params['remark'] ?? '',
                            'status'     => $params['status'] ?? 'normal',
                        ]);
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
            $params = $this->request->post('row/a', [], 'strip_tags');
            if ($params) {
                $ruleIds = $this->formatRuleIds([$params['rule_id'] ?? null]);
                if (count($ruleIds) !== 1) {
                    $this->error('请选择授权菜单');
                }
                $params['rule_id'] = $ruleIds[0];
                $params['expiretime'] = $this->formatExpiretime($params['expiretime'] ?? 0);
                $params['status'] = $params['status'] ?? 'normal';

                Db::startTrans();
                try {
                    $this->lockGrantTargets($params['shop_id'] ?? null, $ruleIds);
                    $saved = $row->save([
                        'shop_id'    => $params['shop_id'],
                        'rule_id'    => $params['rule_id'],
                        'expiretime' => $params['expiretime'],
                        'remark'     => $params['remark'] ?? '',
                        'status'     => $params['status'],
                    ]);
                    if (!$saved) {
                        throw new \think\Exception('授权保存失败');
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

        // 失效规则不在下拉列表内，禁止浏览器静默选中另一条授权。
        $rules = $this->getRuleMap();
        if (!isset($rules[$row['rule_id']])) {
            $rules[$row['rule_id']] = '#' . $row['rule_id'] . '（不可用，请重新选择）';
            $this->view->assign('ruledata', $rules);
        }
        $this->view->assign('row', $row);
        return $this->view->fetch();
    }

    /**
     * 删除前校验列表页独立令牌，复用公共删除流程。
     *
     * @param mixed $ids 授权ID
     * @return void
     */
    public function del($ids = null)
    {
        //仅接受原始POST：isPost()可被 X-HTTP-Method-Override 或 _method 伪装绕过，method(true)取原始方法兜底
        if (!$this->request->isPost() || $this->request->method(true) !== 'POST') {
            $this->error(__('Invalid parameters'));
        }
        $this->checkListPostToken(self::INDEX_TOKEN);
        return parent::del($ids);
    }

    /**
     * 批量更新前校验列表页独立令牌，复用公共批量更新流程。
     *
     * @param mixed $ids 授权ID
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
     * 生成菜单规则下拉数据
     *
     * @param bool $spacer
     * @return array
     */
    protected function getRuleMap(bool $spacer = true): array
    {
        $ruleList = collect(TenantAuthRule::where('status', 'normal')->order('weigh', 'desc')->order('id', 'asc')->select())->toArray();
        $ruleList = array_values(array_filter($ruleList, function ($rule) {
            return !TenantPermissionService::isRuleHardDeniedForNormalShop((string)($rule['name'] ?? ''));
        }));
        $tree = Tree::instance();
        $tree->init($ruleList);
        $treeList = $tree->getTreeList($tree->getTreeArray(0), 'title');
        $ruleMap = [];
        foreach ($treeList as $row) {
            $title = ($spacer ? ($row['spacer'] ?? '') : '') . __($row['title']);
            $ruleMap[$row['id']] = $title;
        }

        return $ruleMap;
    }

    /**
     * 格式化过期时间
     *
     * @param mixed $value
     * @return int
     */
    protected function formatExpiretime($value): int
    {
        if (in_array($value, [null, '', 0, '0'], true)) {
            return 0;
        }
        if (!is_int($value) && !is_string($value)) {
            $this->error('授权到期时间无效');
        }
        if (is_numeric($value)) {
            if (!ctype_digit((string)$value) || (int)$value > 4294967295) {
                $this->error('授权到期时间无效');
            }
            return (int)$value;
        }

        $expiretime = strtotime((string)$value);
        if ($expiretime === false || $expiretime < 0 || $expiretime > 4294967295) {
            $this->error('授权到期时间无效');
        }
        return $expiretime;
    }

    /** 在授权事务内锁定店铺及规则，避免检查后菜单被同时删除。 */
    protected function lockGrantTargets($shopId, array $ruleIds): void
    {
        if ((!is_string($shopId) && !is_int($shopId)) || !ctype_digit((string)$shopId)
            || (int)$shopId <= 0 || !TenantShop::where('id', $shopId)->lock(true)->find()) {
            throw new \think\Exception('租户或授权菜单不存在');
        }
        $names = TenantAuthRule::whereIn('id', $ruleIds)->where('status', 'normal')->lock(true)->column('name', 'id');
        if (count($names) !== count($ruleIds)) {
            throw new \think\Exception('租户或授权菜单不存在');
        }
        foreach ($names as $name) {
            if (TenantPermissionService::isRuleHardDeniedForNormalShop((string)$name)) {
                throw new \think\Exception('授权菜单包含普通店铺禁用的入口');
            }
        }
    }

    /**
     * 保存租户增值授权
     *
     * @param array $data
     * @return void
     */
    protected function saveGrantRule(array $data): void
    {
        $row = TenantRuleGrant::where('shop_id', $data['shop_id'])->where('rule_id', $data['rule_id'])->find();
        if ($row) {
            if (!$row->save($data)) {
                throw new \think\Exception('授权保存失败');
            }
        } elseif (!(new TenantRuleGrant())->save($data)) {
            throw new \think\Exception('授权保存失败');
        }
    }

    /**
     * 格式化授权菜单ID
     *
     * @param mixed $rules
     * @return array
     */
    protected function formatRuleIds($rules): array
    {
        if (!is_array($rules)) {
            $rules = explode(',', (string)$rules);
        }
        foreach ($rules as $ruleId) {
            if (!is_scalar($ruleId) || !ctype_digit((string)$ruleId) || $ruleId <= 0) {
                $this->error('授权菜单ID无效');
            }
        }

        return array_values(array_unique(array_filter(array_map('intval', $rules))));
    }
}
