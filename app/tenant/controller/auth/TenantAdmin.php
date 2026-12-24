<?php

namespace app\tenant\controller\auth;

use app\tenant\model\TenantAdmin as TenantAdminModel;
use app\tenant\model\TenantAuthGroup;
use app\tenant\model\TenantAuthGroupAccess;
use app\tenant\validate\TenantAdmin as TenantAdminValidate;
use app\common\controller\TenantBackend;
use think\facade\Db;
use think\facade\Validate;
use app\common\library\Password;
use util\Tree;

/**
 * 管理员管理
 *
 * @icon   fa fa-users
 * @remark 一个管理员可以有多个角色组,左侧的菜单根据管理员所拥有的权限进行生成
 */
class TenantAdmin extends TenantBackend
{

    /**
     * @var app\tenant\model\TenantAdmin 管理员模型
     */
    protected $model = null;
    /**
     * @var app\tenant\model\TenantAuthGroup 角色组模型
     */
    protected $AuthGroupModel = null;
    /**
     * @var app\tenant\model\TenantAuthGroupAccess 角色组访问模型
     */
    protected $AuthGroupAccessModel = null;
    protected $selectpageFields = 'id,username,nickname,avatar';
    protected $searchFields = 'id,username,nickname';
    protected $childrenGroupIds = [];
    protected $childrenAdminIds = [];
    protected $excludeFields = ['id', 'createtime', 'updatetime', 'token', 'salt', 'loginfailure', 'logintime', 'loginip'];

    /**
     * 获取当前管理员可见的管理员查询对象
     *
     * @return \think\Model
     */
    protected function getAdminQuery()
    {
        return $this->model->where('id', 'in', $this->childrenAdminIds)->where('is_main', 0);
    }

    /**
     * 解析并规范化提交的管理员ID列表。
     *
     * @param mixed $ids 请求中的ID列表
     * @return array
     */
    protected function parseAdminIds($ids): array
    {
        $parts = is_array($ids) ? $ids : explode(',', (string)$ids);
        $result = [];
        foreach ($parts as $id) {
            $id = is_string($id) ? trim($id) : $id;
            if (!is_scalar($id) || !preg_match('/^\d+$/', (string)$id) || (int)$id <= 0) {
                throw new \think\Exception(__('Invalid parameters'));
            }
            $result[] = (int)$id;
        }
        return array_values(array_unique($result));
    }

    /**
     * 校验提交的角色组均存在且属于当前租户可管理范围。
     *
     * @param array $groups 提交的角色组ID
     * @return array
     */
    protected function normalizeManageableGroupIds(array $groups): array
    {
        $groupIds = [];
        foreach ($groups as $groupId) {
            if (!is_scalar($groupId) || !preg_match('/^\d+$/', (string)$groupId) || (int)$groupId <= 0) {
                throw new \think\Exception(__('The parent group exceeds permission limit'));
            }
            $groupIds[] = (int)$groupId;
        }
        $groupIds = array_values(array_unique($groupIds));
        $manageable = array_map('intval', $this->childrenGroupIds);
        if (!$groupIds || array_diff($groupIds, $manageable)) {
            throw new \think\Exception(__('The parent group exceeds permission limit'));
        }
        $groupQuery = Db::name('tenant_auth_group')->where('id', 'in', $groupIds);
        $groupTable = Db::name('tenant_auth_group')->getTable();
        if ($this->auth->tableHasField($groupTable, 'shop_id')) {
            $groupQuery->where('shop_id', $this->auth->getShopId());
        }
        if ((int)$groupQuery->count() !== count($groupIds)) {
            throw new \think\Exception(__('The parent group exceeds permission limit'));
        }
        return $groupIds;
    }

    /**
     * 在事务内锁定同店目标账号并复核其完整已有角色集合均可管理。
     *
     * @param int $adminId 目标账号ID
     * @param int $shopId 当前租户ID
     * @param bool $forbidSelf 是否禁止操作自身
     * @return array
     */
    protected function lockAndAssertManageableAdmin(int $adminId, int $shopId, bool $forbidSelf = true): array
    {
        $target = Db::name('tenant')->where('id', $adminId)->where('shop_id', $shopId)->lock(true)->find();
        if (!$target) {
            throw new \think\Exception(__('No Results were found'));
        }
        if ((int)$target['is_main'] === 1) {
            throw new \think\Exception('主账号请在个人资料中修改');
        }
        if ($forbidSelf && (int)$target['id'] === (int)$this->auth->id) {
            throw new \think\Exception(__('You have no permission'));
        }
        $groupIds = Db::name('tenant_auth_group_access')->where('uid', $adminId)->lock(true)->column('group_id');
        $groupIds = array_values(array_unique(array_map('intval', $groupIds)));
        $manageable = array_map('intval', $this->childrenGroupIds);
        if (!$groupIds || array_diff($groupIds, $manageable)) {
            throw new \think\Exception(__('You have no permission'));
        }
        return $target;
    }

    /**
     * 初始化
     *
     * @return void
     */
    public function initialize()
    {
        parent::initialize();
        $this->model = new TenantAdminModel();
        $this->AuthGroupModel = new TenantAuthGroup();
        $this->AuthGroupAccessModel = new TenantAuthGroupAccess();

        $this->childrenAdminIds = $this->auth->getChildrenAdminIds($this->auth->isSuperAdmin());
        $this->childrenGroupIds = $this->auth->getChildrenGroupIds($this->auth->isSuperAdmin());

        $groupList = collect(TenantAuthGroup::where('id', 'in', $this->childrenGroupIds)->select())->toArray();

        Tree::instance()->init($groupList);
        $groupdata = [];
        if ($this->auth->isSuperAdmin()) {
            $result = Tree::instance()->getTreeList(Tree::instance()->getTreeArray(0));
            foreach ($result as $k => $v) {
                $groupdata[$v['id']] = $v['name'];
            }
        } else {
            $result = [];
            $groups = $this->auth->getGroups();
            foreach ($groups as $m => $n) {
                $childlist = Tree::instance()->getTreeList(Tree::instance()->getTreeArray($n['id']));
                $temp = [];
                foreach ($childlist as $k => $v) {
                    $temp[$v['id']] = $v['name'];
                }
                $result[__($n['name'])] = $temp;
            }
            $groupdata = $result;
        }

        $this->view->assign('groupdata', $groupdata);
        $this->assignconfig("tenant", ['id' => $this->auth->id]);
    }

    /**
     * 查看
     */
    public function index()
    {
        //设置过滤方法
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            //如果发送的来源是Selectpage，则转发到Selectpage
            if ($this->request->request('keyField')) {
                return $this->selectpage();
            }
            $childrenGroupIds = $this->childrenGroupIds;
            $groupName = TenantAuthGroup::where('id', 'in', $childrenGroupIds)
                ->column('name', 'id');
            $authGroupList = TenantAuthGroupAccess::where('group_id', 'in', $childrenGroupIds)
                ->field('uid,group_id')
                ->select();

            $adminGroupName = [];
            foreach ($authGroupList as $k => $v) {
                if (isset($groupName[$v['group_id']])) {
                    $adminGroupName[$v['uid']][$v['group_id']] = $groupName[$v['group_id']];
                }
            }
            $groups = $this->auth->getGroups();
            foreach ($groups as $m => $n) {
                $adminGroupName[$this->auth->id][$n['id']] = $n['name'];
            }
            list($where, $sort, $order, $offset, $limit) = $this->buildparams();
            $total = $this->getAdminQuery()->where($where)->count();
            $list = $this->getAdminQuery()
                ->where($where)
                ->withoutField(['password', 'salt', 'token'])
                ->order($sort, $order)
                ->limit($offset, $limit)
                ->select();

            foreach ($list as $k => &$v) {
                $groups = isset($adminGroupName[$v['id']]) ? $adminGroupName[$v['id']] : [];
                $v['groups'] = implode(',', array_keys($groups));
                $v['groups_text'] = implode(',', array_values($groups));
            }

            unset($v);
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
            $params = $this->preExcludeFields($this->request->post("row/a", []));
            if ($params) {
                Db::startTrans();
                try {
                    if (!Validate::is($params['password'] ?? '', '/^\S{6,30}$/')) {
                        throw new \think\Exception(__("Please input correct password"));
                    }
                    $params['shop_id'] = $this->auth->getShopId();
                    $params['is_main'] = 0;
                    $params['avatar'] = '/assets/img/avatar.png'; //设置新管理员默认头像。
                    validate(TenantAdminValidate::class)->scene('add')->failException()->check($params);
                    $params['salt'] = '';
                    $params['password'] = Password::hash($params['password']);
                    \app\common\service\TenantPermissionService::assertResourceLimit($params['shop_id'], 'admins');
                    $group = $this->normalizeManageableGroupIds($this->request->post("group/a", []));
                    $result = $this->model->save($params);
                    if ($result === false) {
                        throw new \think\Exception('管理员保存失败');
                    }
                    $dataset = [];
                    foreach ($group as $value) {
                        $dataset[] = ['uid' => $this->model->id, 'group_id' => $value];
                    }
                    $this->AuthGroupAccessModel->saveAll($dataset, false);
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
        if (!in_array($row->id, $this->childrenAdminIds)) {
            $this->error(__('You have no permission'));
        }
        if ($row['is_main']) {
            $this->error('主账号请在个人资料中修改');
        }
        if ($this->request->isPost()) {
            $this->token();
            $params = $this->preExcludeFields($this->request->post("row/a", []));
            if ($params) {
                unset($params['shop_id'], $params['is_main']);
                $params = $this->bindTrustedPrimaryKey($params, $row);
                Db::startTrans();
                try {
                    $target = $this->lockAndAssertManageableAdmin((int)$row->id, (int)$this->auth->getShopId(), false);
                    $row = $this->model->where('id', (int)$target['id'])->find();
                    if (!$row) {
                        throw new \think\Exception(__('No Results were found'));
                    }
                    if (!empty($params['password'])) {
                        if (!Validate::is($params['password'], '/^\S{6,30}$/')) {
                            throw new \think\Exception(__("Please input correct password"));
                        }
                    } else {
                        unset($params['password'], $params['salt']);
                    }
                    //这里需要针对username和email做唯一验证
                    $adminValidate = validate(TenantAdminValidate::class, [], false, false);
                    $adminValidate->scene(isset($params['password']) ? 'edit' : 'edit_no_password');
                    $adminValidate->rule([
                        'username' => 'require|regex:/^\w{3,12}$/|unique:tenant,username,' . $row->id,
                        'email'    => 'require|email|max:100|unique:tenant,email,' . $row->id,
                    ]);
                    $rs = $adminValidate->check($params);
                    if (!$rs) {
                        throw new \think\Exception($adminValidate->getError());
                    }
                    if (isset($params['password'])) {
                        $params['salt'] = '';
                        $params['password'] = Password::hash($params['password']);
                    }
                    $group = $this->normalizeManageableGroupIds($this->request->post("group/a", []));
                    $result = $row->save($params);
                    if ($result === false) {
                        throw new \think\Exception('管理员保存失败');
                    }

                    // 先移除所有权限
                    $this->AuthGroupAccessModel->where('uid', $row->id)->delete();

                    $dataset = [];
                    foreach ($group as $value) {
                        $dataset[] = ['uid' => $row->id, 'group_id' => $value];
                    }
                    $this->AuthGroupAccessModel->saveAll($dataset, false);
                    Db::commit();
                } catch (\Throwable $e) {
                    Db::rollback();
                    $this->error($e->getMessage());
                }
                $this->success();
            }
            $this->error(__('Parameter %s can not be empty', ''));
        }
        $grouplist = $this->auth->getGroups($row['id']);
        $groupids = [];
        foreach ($grouplist as $k => $v) {
            $groupids[] = $v['id'];
        }
        $this->view->assign("row", $row);
        $this->view->assign("groupids", $groupids);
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
        try {
            $requestedIds = $this->parseAdminIds($ids);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        if (!$requestedIds) {
            $this->error(__('You have no permission'));
        }
        sort($requestedIds);
        Db::startTrans();
        try {
            $deleteIds = [];
            foreach ($requestedIds as $id) {
                $target = $this->lockAndAssertManageableAdmin((int)$id, (int)$this->auth->getShopId());
                $deleteIds[] = (int)$target['id'];
            }
            $this->model->destroy($deleteIds);
            $this->AuthGroupAccessModel->where('uid', 'in', $deleteIds)->delete();
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            $this->error($e->getMessage());
        }
        $this->success();
    }

    /**
     * 批量更新
     * @internal
     */
    public function multi($ids = "")
    {
        // 管理员禁止批量操作
        $this->error();
    }

    /**
     * 下拉搜索
     */
    public function selectpage()
    {
        $this->dataLimit = 'auth';
        $this->dataLimitField = 'id';
        return parent::selectpage();
    }
}
