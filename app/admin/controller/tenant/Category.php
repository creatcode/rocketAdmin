<?php

namespace app\admin\controller\tenant;

use app\admin\model\TenantCategory;
use app\admin\model\TenantPackage;
use app\admin\model\TenantShop;
use app\common\controller\Backend;

/**
 * 租户类别
 *
 * @icon   fa fa-tags
 * @remark 租户类别只用于行业、业务类型、统计筛选和默认套餐推荐，不参与最终菜单权限计算
 */
class Category extends Backend
{
    /**
     * @var TenantCategory
     */
    protected $model = null;
    protected $searchFields = 'id,name,code';
    protected $multiFields = 'status';
    protected $excludeFields = ['id', 'createtime', 'updatetime'];

    /** 列表页独立令牌字段，避免弹窗表单刷新会话令牌导致删除失败 */
    public const INDEX_TOKEN = '__token_tenant_category_index__';

    /**
     * 列表页渲染时生成独立令牌，AJAX数据请求不轮换以免页面令牌失效。
     *
     * @return mixed
     */
    public function index()
    {
        if (!$this->request->isAjax()) {
            $this->view->assign('indexToken', $this->rotateListToken(self::INDEX_TOKEN));
        }
        return parent::index();
    }

    /**
     * 初始化
     *
     * @return void
     */
    public function initialize()
    {
        parent::initialize();
        $this->model = new TenantCategory();
        $packageMap = TenantPackage::where('status', 'normal')->order('id', 'asc')->column('name', 'id');
        $this->view->assign('statusList', $this->model->getStatusList());
        $this->view->assign('packagedata', [0 => '未选择'] + $packageMap);
        $this->assignconfig('statusList', $this->model->getStatusList());
        $this->assignconfig('packagedata', [0 => '未选择'] + TenantPackage::column('name', 'id'));
    }

    /** 保留当前类别已绑定的停用套餐，避免编辑其他字段时被重置。 */
    public function edit($ids = null)
    {
        if (!$this->request->isPost()) {
            $current = (int)TenantCategory::where('id', $ids)->value('default_package_id');
            if ($current > 0) {
                $packages = TenantPackage::where('status', 'normal')->order('id', 'asc')->column('name', 'id');
                if (!isset($packages[$current])) {
                    $name = TenantPackage::where('id', $current)->value('name');
                    $packages[$current] = ($name ?: '#' . $current) . '（已停用或不存在）';
                    $this->view->assign('packagedata', [0 => '未选择'] + $packages);
                }
            }
        }
        return parent::edit($ids);
    }

    /**
     * 删除
     *
     * @param mixed $ids 类别ID
     * @return void
     */
    public function del($ids = null)
    {
        //仅接受原始POST：isPost()可被 X-HTTP-Method-Override 或 _method 伪装绕过，method(true)取原始方法兜底
        if (!$this->request->isPost() || $this->request->method(true) !== 'POST') {
            $this->error(__('Invalid parameters'));
        }
        $this->checkListPostToken(self::INDEX_TOKEN);
        $categoryIds = $this->normalizeIds($ids ?: $this->request->post('ids'));
        if (!$categoryIds) {
            $this->error(__('Invalid parameters'));
        }
        if (TenantShop::where('cate_id', 'in', $categoryIds)->count()) {
            $this->error('类别已被租户使用，请先调整租户类别');
        }
        return parent::del($ids);
    }

    /**
     * 批量更新前校验列表页独立令牌，复用公共批量更新流程。
     *
     * @param mixed $ids 类别ID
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
