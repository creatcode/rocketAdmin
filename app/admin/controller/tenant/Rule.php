<?php

namespace app\admin\controller\tenant;

use app\admin\model\TenantAuthRule;
use app\common\controller\Backend;
use think\facade\Cache;
use think\facade\Db;
use util\Tree;

/**
 * 租户菜单规则
 *
 * @icon   fa fa-list
 * @remark 用于在总后台统一管理租户子平台的菜单与权限节点
 */
class Rule extends Backend
{
    /**
     * @var app\admin\model\TenantAuthRule 租户规则模型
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
        if (!$this->auth->isSuperAdmin()) {
            $this->error(__('Access is allowed only to the super management group'));
        }
        $this->model = new TenantAuthRule();
        $ruleList = $this->model->withoutField('type,condition,remark,createtime,updatetime')->order('weigh DESC,id ASC')->select();
        foreach ($ruleList as &$row) {
            $row['title'] = __($row['title']);
        }
        unset($row);
        Tree::instance()->init($ruleList)->icon = ['&nbsp;&nbsp;&nbsp;&nbsp;', '&nbsp;&nbsp;&nbsp;&nbsp;', '&nbsp;&nbsp;&nbsp;&nbsp;'];
        $this->rulelist = Tree::instance()->getTreeList(Tree::instance()->getTreeArray(0), 'title');
        $ruledata = [0 => __('None')];
        foreach ($this->rulelist as &$row) {
            if (!$row['ismenu']) {
                continue;
            }
            $ruledata[$row['id']] = $row['title'];
            unset($row['spacer']);
        }
        unset($row);
        $this->view->assign('ruledata', $ruledata);
    }

    /**
     * 查看
     */
    public function index()
    {
        if ($this->request->isAjax()) {
            return json(['total' => count($this->rulelist), 'rows' => $this->rulelist]);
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
                if ($params['pid'] && !$this->model->where('id', $params['pid'])->where('ismenu', 1)->find()) {
                    $this->error('父级菜单不存在');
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
                    if ($params['pid'] && !$this->model->where('id', $params['pid'])->where('ismenu', 1)->find()) {
                        $this->error('父级菜单不存在');
                    }
                    $childrenIds = Tree::instance()->init(collect(TenantAuthRule::select())->toArray())->getChildrenIds($row['id']);
                    if (in_array($params['pid'], $childrenIds)) {
                        $this->error(__('Can not change the parent to child'));
                    }
                }
                $ruleValidate = validate(\app\admin\validate\AuthRule::class);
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
        $ids = $ids ?: $this->request->post("ids");
        if ($ids) {
            $delIds = [];
            foreach (array_filter(explode(',', $ids)) as $id) {
                $delIds = array_merge($delIds, Tree::instance()->getChildrenIds($id, true));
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
