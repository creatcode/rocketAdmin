<?php

namespace app\admin\controller\auth;

use app\admin\model\AuthGroup;
use app\admin\model\AuthGroupAccess;
use app\admin\model\AuthRule;
use app\common\controller\Backend;
use app\common\library\traits\RoleRules;
use Exception;
use think\facade\Db;
use util\Tree;

/**
 * 角色组
 *
 * @icon   fa fa-group
 * @remark 角色组可以有多个,角色有上下级层级关系,如果子角色有角色组和管理员的权限则可以派生属于自己组别下级的角色组或管理员
 */
class Group extends Backend
{
    use RoleRules;

    /**
     * @var \app\admin\model\AuthGroup
     */
    protected $model = null;
    //当前登录管理员所有子组别
    protected $childrenGroupIds = [];
    //当前组别列表数据
    protected $grouplist = [];
    protected $groupdata = [];
    //无需要权限判断的方法
    protected $noNeedRight = ['roletree'];

    public function initialize()
    {
        parent::initialize();
        $this->model = new AuthGroup;

        $this->childrenGroupIds = $this->auth->getChildrenGroupIds(true);

        $groupList = collect($this->model::where('id', 'in', $this->childrenGroupIds)->select())->toArray();

        Tree::instance()->init($groupList);
        $groupList = [];
        if ($this->auth->isSuperAdmin()) {
            $groupList = Tree::instance()->getTreeList(Tree::instance()->getTreeArray(0));
        } else {
            $groups = $this->auth->getGroups();
            $groupIds = [];
            foreach ($groups as $m => $n) {
                if (in_array($n['id'], $groupIds) || in_array($n['pid'], $groupIds)) {
                    continue;
                }
                $groupList = array_merge($groupList, Tree::instance()->getTreeList(Tree::instance()->getTreeArray($n['pid'])));
                foreach ($groupList as $index => $item) {
                    $groupIds[] = $item['id'];
                }
            }
        }
        $groupName = [];
        foreach ($groupList as $k => $v) {
            $groupName[$v['id']] = $v['name'];
        }

        $this->grouplist = $groupList;
        $this->groupdata = $groupName;
        $this->assignconfig("admin", ['id' => $this->auth->id, 'group_ids' => $this->auth->getGroupIds()]);

        $this->view->assign('groupdata', $this->groupdata);
    }

    /**
     * 查看
     */
    public function index()
    {
        if ($this->request->isAjax()) {
            $list = $this->grouplist;
            $total = count($list);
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
            $params = $this->request->post("row/a", [], 'strip_tags');
            unset($params['id'], $params['createtime'], $params['updatetime']);
            $rules = $this->submittedRules($params);
            $params['rules'] = implode(',', $rules);
            if ($params) {
                $this->model->create($params);
                $this->success();
            }
            $this->error(__('Operation failed'));
        }
        return $this->view->fetch();
    }

    /**
     * 编辑
     */
    public function edit($ids = null)
    {
        if (!in_array($ids, $this->childrenGroupIds)) {
            $this->error(__('You have no permission'));
        }
        $row = $this->model->find($ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        if ($this->request->isPost()) {
            $this->token();
            $params = $this->request->post("row/a", [], 'strip_tags');
            $params = $this->bindTrustedPrimaryKey($params, $row);
            $rules = $this->submittedRules($params, $row);
            $params['rules'] = implode(',', $rules);
            if ($params) {
                try {
                    Db::transaction(function () use ($row, $params, $rules) {
                        if (!$row->save($params)) {
                            throw new Exception(__('Operation failed'));
                        }
                        $this->restrictChildRules((int)$row->id, $rules);
                    });
                } catch (\Throwable $e) {
                    $this->error($e->getMessage());
                }
                $this->success();
            }
            $this->error(__('Operation failed'));
            return;
        }
        $this->view->assign("row", $row);
        return $this->view->fetch();
    }

    /**
     * 解析批量删除ID参数，仅保留有效正整数
     * @param mixed $ids 原始ID参数
     * @return array 去重后的正整数ID
     */
    protected function parsePositiveIds($ids)
    {
        if (is_array($ids)) {
            $rawIds = $ids;
        } elseif (is_string($ids) || is_int($ids)) {
            $rawIds = explode(',', (string)$ids);
        } else {
            return [];
        }
        $validIds = [];
        foreach ($rawIds as $rawId) {
            $id = $this->normalizePositiveInt($rawId);
            if ($id !== null) {
                $validIds[$id] = $id;
            }
        }
        return array_values($validIds);
    }

    /**
     * 删除
     */
    public function del($ids = "")
    {
        if (!$this->request->isPost()) {
            $this->error(__("Invalid parameters"));
        }
        $ids = ($ids === '' || $ids === null || $ids === false || $ids === []) ? $this->request->post("ids", null, null) : $ids;
        if ($ids) {
            $ids = $this->parsePositiveIds($ids);
            $allowedIds = [];
            foreach ($this->childrenGroupIds as $groupId) {
                $normalized = $this->normalizePositiveInt($groupId);
                if ($normalized !== null) {
                    $allowedIds[$normalized] = $normalized;
                }
            }
            $allowedIds = array_values($allowedIds);
            $ids = array_values(array_filter($ids, function ($id) use ($allowedIds) {
                return in_array($id, $allowedIds, true);
            }));
            if (!$ids) {
                $this->error(__('You can not delete group that contain child group and administrators'));
            }
            $grouplist = $this->auth->getGroups();
            $group_ids = array_map(function ($group) {
                return (int)$group['id'];
            }, $grouplist);
            // 移除掉当前管理员所在组别
            $ids = array_values(array_diff($ids, $group_ids));
            if (!$ids) {
                $this->error(__('You can not delete group that contain child group and administrators'));
            }

            // 循环判断每一个组别是否可删除
            $grouplist = $this->model->where('id', 'in', $ids)->select();
            $groupaccessmodel = new AuthGroupAccess();
            foreach ($grouplist as $k => $v) {
                // 当前组别下有管理员
                $groupone = $groupaccessmodel->where(['group_id' => $v['id']])->find();
                if ($groupone) {
                    $ids = array_diff($ids, [$v['id']]);
                    continue;
                }
                // 当前组别下有子组别
                $groupone = $this->model->where(['pid' => $v['id']])->find();
                if ($groupone) {
                    $ids = array_diff($ids, [$v['id']]);
                    continue;
                }
            }
            if (!$ids) {
                $this->error(__('You can not delete group that contain child group and administrators'));
            }
            $count = $this->model->where('id', 'in', $ids)->delete();
            if ($count) {
                $this->success();
            }
        }
        $this->error(__('Operation failed'));
    }

    /**
     * 批量更新
     * @internal
     */
    public function multi($ids = "")
    {
        // 组别禁止批量操作
        $this->error(__('Operation failed'));
    }

    /**
     * 读取角色权限树
     *
     * @internal
     */
    public function roletree()
    {
        $this->loadlang('auth/group');

        $id = $this->request->post("id");
        $pid = $this->requireGroupId($this->request->post("pid"));
        $id = in_array($id, [null, '', 0, '0'], true) ? null : $this->requireGroupId($id);
        if (!$this->auth->check('auth.group/' . ($id ? 'edit' : 'add'))) {
            $this->error(__('You have no permission'));
        }
        $parentGroupModel = $this->model->find($pid);
        $currentGroupModel = null;
        if ($id) {
            $currentGroupModel = $this->model->find($id);
        }
        if ($parentGroupModel && (!$id || $currentGroupModel)) {
            $ruleList = collect((new AuthRule())->order('weigh', 'desc')->order('id', 'asc')->select())->toArray();
            //读取父类角色所有节点列表
            $parentRuleList = [];
            if (in_array('*', explode(',', $parentGroupModel->rules))) {
                $parentRuleList = $ruleList;
            } else {
                $parentRuleIds = explode(',', $parentGroupModel->rules);
                foreach ($ruleList as $k => $v) {
                    if (in_array($v['id'], $parentRuleIds)) {
                        $parentRuleList[] = $v;
                    }
                }
            }

            $ruleTree = new Tree();
            $groupTree = new Tree();
            //当前所有正常规则列表
            $ruleTree->init($parentRuleList);
            //角色组列表
            $groupTree->init(collect((new AuthGroup())->where('id', 'in', $this->childrenGroupIds)->select())->toArray());

            //读取当前角色下规则ID集合
            $adminRuleIds = $this->auth->getRuleIds();
            //是否是超级管理员
            $superadmin = $this->auth->isSuperAdmin();
            //当前拥有的规则ID集合
            $currentRuleIds = $id ? explode(',', $currentGroupModel->rules) : [];

            if (!$id || !in_array($pid, $groupTree->getChildrenIds($id, true))) {
                $parentRuleList = $ruleTree->getTreeList($ruleTree->getTreeArray(0), 'name');
                $hasChildrens = [];
                foreach ($parentRuleList as $k => $v) {
                    if ($v['haschild']) {
                        $hasChildrens[] = $v['id'];
                    }
                }
                $parentRuleIds = array_map(function ($item) {
                    return $item['id'];
                }, $parentRuleList);
                $nodeList = [];
                foreach ($parentRuleList as $k => $v) {
                    if (!$superadmin && !in_array($v['id'], $adminRuleIds)) {
                        continue;
                    }
                    if ($v['pid'] && !in_array($v['pid'], $parentRuleIds)) {
                        continue;
                    }
                    $state = array('selected' => in_array($v['id'], $currentRuleIds) && !in_array($v['id'], $hasChildrens));
                    $nodeList[] = array('id' => $v['id'], 'parent' => $v['pid'] ? $v['pid'] : '#', 'text' => __($v['title']), 'type' => 'menu', 'state' => $state);
                }
                $this->success('', null, $nodeList);
            } else {
                $this->error(__('Can not change the parent to child'));
            }
        } else {
            $this->error(__('Group not found'));
        }
    }
}
