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

    /**
     * 删除
     *
     * @param mixed $ids 类别ID
     * @return void
     */
    public function del($ids = null)
    {
        if (!$this->request->isPost()) {
            $this->error(__('Invalid parameters'));
        }
        $categoryIds = $this->normalizeIds($ids ?: $this->request->post('ids'));
        if (!$categoryIds) {
            $this->error(__('Invalid parameters'));
        }
        if (TenantShop::where('cate_id', 'in', $categoryIds)->count()) {
            $this->error('类别已被租户使用，请先调整租户类别');
        }
        return parent::del($ids);
    }
}
