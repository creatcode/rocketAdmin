<?php

namespace app\tenant\controller;

use app\common\controller\TenantBackend;
use app\tenant\model\TenantCategory as TenantCategoryModel;
use util\Tree;

/**
 * 分类管理
 *
 * @icon   fa fa-list
 * @remark 分类由平台后台统一维护，租户后台入口已关闭。
 */
class TenantCategory extends TenantBackend
{

    /**
     * @var \app\tenant\model\TenantCategory
     */
    protected $model = null;
    protected $categorylist = [];
    protected $noNeedRight = ['selectpage'];

    public function initialize()
    {
        parent::initialize();
        // 分类由平台后台统一维护，租户后台不再开放该入口。
        $this->error(__('You have no permission'));
        $this->model = new TenantCategoryModel;

        $tree = Tree::instance();
        $tree->init(collect($this->model->order('weigh desc,id desc')->select())->toArray(), 'pid');
        $this->categorylist = $tree->getTreeList($tree->getTreeArray(0), 'name');
        $categorydata = [0 => ['type' => 'all', 'name' => __('None')]];
        foreach ($this->categorylist as $k => $v) {
            $categorydata[$v['id']] = $v;
        }
        $typeList = TenantCategoryModel::getTypeList();
        $this->view->assign("flagList", $this->model->getFlagList());
        $this->view->assign("typeList", $typeList);
        $this->view->assign("parentList", $categorydata);
        $this->assignconfig('typeList', $typeList);
    }

    /**
     * 查看
     */
    public function index()
    {
        //设置过滤方法
        $this->request->filter(['strip_tags']);
        if ($this->request->isAjax()) {
            $search = $this->request->request("search");
            $type = $this->request->request("type");

            //构造父类select列表选项数据
            $list = [];

            foreach ($this->categorylist as $k => $v) {
                if ($search) {
                    $matchesType = $type == "all" || $type == null || $v['type'] == $type;
                    $matchesKeyword = stripos($v['name'], $search) !== false || stripos($v['nickname'], $search) !== false;
                    if ($matchesType && $matchesKeyword) {
                        if ($type == "all" || $type == null) {
                            $list = $this->categorylist;
                        } else {
                            $list[] = $v;
                        }
                    }
                } else {
                    if ($type == "all" || $type == null) {
                        $list = $this->categorylist;
                    } elseif ($v['type'] == $type) {
                        $list[] = $v;
                    }
                }
            }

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
        }
        return parent::add();
    }

    /**
     * 编辑
     */
    public function edit($ids = null)
    {
        $query = new TenantCategoryModel;
        foreach ($this->getDataLimitWhere() as $item) {
            $query = $query->where($item[0], $item[1], $item[2]);
        }
        $row = $query->find($ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        if ($this->request->isPost()) {
            $this->token();
            $params = $this->request->post("row/a");
            if ($params) {
                $params = $this->preExcludeFields($params);
                $params = $this->bindTrustedPrimaryKey($params, $row);

                if ($params['pid'] != $row['pid']) {
                    $childrenIds = Tree::instance()->init(collect(TenantCategoryModel::select())->toArray())->getChildrenIds($row['id'], true);
                    if (in_array($params['pid'], $childrenIds)) {
                        $this->error(__('Can not change the parent to child or itself'));
                    }
                }

                try {
                    //是否采用模型验证
                    if ($this->modelValidate) {
                        $name = str_replace("\\model\\", "\\validate\\", get_class($this->model));
                        $validate = is_bool($this->modelValidate) ? ($this->modelSceneValidate ? $name . '.edit' : $name) : $this->modelValidate;
                        validate($validate)->scene($this->modelSceneValidate ? 'edit' : $name)->check($params);
                    }
                    $result = $row->save($params);
                    if ($result !== false) {
                        $this->success();
                    } else {
                        $this->error($row->getError());
                    }
                } catch (\think\db\exception\PDOException $e) {
                    $this->error($e->getMessage());
                } catch (\think\Exception $e) {
                    $this->error($e->getMessage());
                }
            }
            $this->error(__('Parameter %s can not be empty', ''));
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
        $ids = array_values(array_unique(array_filter(explode(',', (string)$ids))));
        if (!$ids) {
            $this->error(__('Parameter %s can not be empty', 'ids'));
        }

        $tree = Tree::instance();
        $tree->init(collect(TenantCategoryModel::select())->toArray(), 'pid');
        $delIds = [];
        foreach ($ids as $id) {
            $delIds = array_merge($delIds, $tree->getChildrenIds($id, true));
        }
        $delIds = array_values(array_unique($delIds));
        $count = $delIds ? $this->model->where('id', 'in', $delIds)->delete() : 0;
        if ($count) {
            $this->success();
        }
        $this->error(__('No rows were deleted'));
    }


    /**
     * 下拉搜索
     *
     * @internal
     */
    public function selectpage()
    {
        return parent::selectpage();
    }
}

