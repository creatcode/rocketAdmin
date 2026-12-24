<?php

namespace app\tenant\controller\user;

use app\common\controller\TenantBackend;
use app\tenant\model\TenantUserGroup as TenantUserGroupModel;

/**
 * 会员组管理
 *
 * @icon fa fa-users
 */
class TenantUserGroup extends TenantBackend
{

    /**
     * @var \app\tenant\model\TenantUserGroup
     */
    protected $model = null;

    public function initialize()
    {
        parent::initialize();
        // 会员组由平台统一管理，租户后台不再开放该入口。
        $this->error(__('You have no permission'));
        $this->model = new TenantUserGroupModel;
        $this->view->assign("statusList", $this->model->getStatusList());
    }

    public function add()
    {
        if ($this->request->isPost()) {
            $this->token();
        }
        $nodeList = \app\tenant\model\TenantUserRule::getTreeList();
        $this->view->assign("nodeList", $nodeList);
        return parent::add();
    }

    public function edit($ids = null)
    {
        if ($this->request->isPost()) {
            $this->token();
        }
        $row = $this->model->find($ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        $rules = explode(',', $row['rules']);
        $nodeList = \app\tenant\model\TenantUserRule::getTreeList($rules);
        $this->view->assign("nodeList", $nodeList);
        return parent::edit($ids);
    }
}

