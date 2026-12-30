<?php

namespace app\admin\controller\tenant;

use app\admin\model\TenantAuthRule;
use app\common\controller\Backend;
use think\facade\Cache;
use app\common\service\TenantPermissionService;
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

    /** 列表页独立令牌字段，避免弹窗表单刷新会话令牌导致删除失败 */
    public const INDEX_TOKEN = '__token_tenant_rule_index__';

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
        //仅接受原始POST：isPost()可被 X-HTTP-Method-Override 或 _method 伪装绕过，method(true)取原始方法兜底
        if (!$this->request->isPost() || $this->request->method(true) !== 'POST') {
            $this->error(__("Invalid parameters"));
        }
        $this->checkListPostToken(self::INDEX_TOKEN);
        $ids = $ids ?: $this->request->post("ids");
        if ($ids) {
            $delIds = [];
            foreach (array_filter(explode(',', $ids)) as $id) {
                $delIds = array_merge($delIds, Tree::instance()->getChildrenIds($id, true));
            }
            $delIds = array_unique($delIds);
            try {
                $count = TenantPermissionService::deleteUnusedRules($delIds);
            } catch (\Throwable $e) {
                $this->error($e->getMessage());
            }
            if ($count) {
                Cache::delete('__tenant_menu__');
                $this->success();
            }
        }
        $this->error();
    }

    /**
     * 批量更新前校验列表页独立令牌，复用公共批量更新流程。
     *
     * @param mixed $ids 规则ID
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
}
