<?php

namespace app\tenant\controller\auth;

use app\tenant\model\TenantAuthRule as TenantAuthRuleModel;
use app\common\controller\TenantBackend;
use think\facade\Cache;
use think\facade\Db;
use util\Tree;

/**
 * 规则管理
 *
 * @icon   fa fa-list
 * @remark 租户菜单规则由平台后台维护，租户后台入口已关闭。
 */
class TenantAuthRule extends TenantBackend
{
    /**
     * @var \app\tenant\model\TenantAuthRule
     */
    protected $model = null;
    protected $rulelist = [];
    protected $multiFields = 'ismenu,status';
    protected $excludeFields = ['id', 'createtime', 'updatetime'];

    /**
     * 初始化
     *
     * @return void
     */
    public function initialize()
    {
        parent::initialize();
        // 租户菜单由平台后台维护，租户后台不再开放规则管理入口。
        $this->error(__('You have no permission'));
        $this->model = new TenantAuthRuleModel;
        // 必须将结果集转换为数组
        $ruleList = $this->model->withoutField('type,condition,remark,createtime,updatetime')->order('weigh DESC,id ASC')->select();
        foreach ($ruleList as $k => &$v) {
            $v['title'] = __($v['title']);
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
            unset($v['spacer']);
        }
        unset($v);
        $this->view->assign('ruledata', $ruledata);
        $this->view->assign("menutypeList", $this->model->getMenutypeList());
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
            $params = $this->preExcludeFields($this->request->post("row/a", [], 'strip_tags'));
            if ($params) {
                $params['ismenu'] = $params['ismenu'] ?? 0;
                $params['pid'] = $params['pid'] ?? 0;
                if (!$params['ismenu'] && !$params['pid']) {
                    $this->error(__('The non-menu rule must have parent'));
                }
                $ruleValidate = validate(\app\tenant\validate\TenantAuthRule::class);
                if (!$ruleValidate->check($params)) {
                    $this->error($ruleValidate->getError());
                }
                $result = $this->model->save($params);
                if ($result === false) {
                    $this->error('菜单规则保存失败');
                }
                Cache::delete('__tenant_menu__');
                $this->success();
            }
            $this->error();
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
            $params = $this->preExcludeFields($this->request->post("row/a", [], 'strip_tags'));
            if ($params) {
                $params = $this->bindTrustedPrimaryKey($params, $row);
                $params['ismenu'] = $params['ismenu'] ?? 0;
                $params['pid'] = $params['pid'] ?? 0;
                if (!$params['ismenu'] && !$params['pid']) {
                    $this->error(__('The non-menu rule must have parent'));
                }
                if ($params['pid'] == $row['id']) {
                    $this->error(__('Can not change the parent to self'));
                }
                if ($params['pid'] != $row['pid']) {
                    $childrenIds = Tree::instance()->init(collect(TenantAuthRuleModel::select())->toArray())->getChildrenIds($row['id']);
                    if (in_array($params['pid'], $childrenIds)) {
                        $this->error(__('Can not change the parent to child'));
                    }
                }
                //这里需要针对name做唯一验证
                $ruleValidate = validate(\app\tenant\validate\TenantAuthRule::class);
                $ruleValidate->rule([
                    'name' => 'require|format|unique:tenant_auth_rule,name,' . $row->id,
                ]);
                if (!$ruleValidate->check($params)) {
                    $this->error($ruleValidate->getError());
                }
                $result = $row->save($params);
                if ($result === false) {
                    $this->error('菜单规则保存失败');
                }
                Cache::delete('__tenant_menu__');
                $this->success();
            }
            $this->error();
        }
        $this->view->assign("row", $row);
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
        $ids = $ids ? $ids : $this->request->post("ids");
        if ($ids) {
            $delIds = [];
            foreach (array_filter(explode(',', $ids)) as $k => $v) {
                $delIds = array_merge($delIds, Tree::instance()->getChildrenIds($v, true));
            }
            $delIds = array_unique($delIds);
            if (Db::name('tenant_package_rule')->whereIn('rule_id', $delIds)->count()
                || Db::name('tenant_rule_grant')->whereIn('rule_id', $delIds)->count()) {
                $this->error('菜单仍被套餐或增值授权使用，请先解除关联');
            }
            $count = $delIds ? $this->model->where('id', 'in', $delIds)->delete() : 0;
            if ($count) {
                Cache::delete('__tenant_menu__');
                $this->success();
            }
        }
        $this->error();
    }
}
