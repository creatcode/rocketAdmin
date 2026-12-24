<?php

namespace app\tenant\controller\user;

use app\common\controller\TenantBackend;
use app\common\library\Auth;
use think\facade\Db;

/**
 * 会员管理
 *
 * @icon fa fa-user
 * @remark 会员由平台统一管理，租户后台入口已关闭。
 */
class TenantUser extends TenantBackend
{

    protected $relationSearch = true;
    protected $searchFields = 'id,username,nickname';

    /**
     * @var \app\tenant\model\TenantUser
     */
    protected $model = null;

    public function initialize()
    {
        parent::initialize();
        // 会员由平台统一管理，租户后台不再开放该入口。
        $this->error(__('You have no permission'));
        $this->model = new \app\tenant\model\TenantUser;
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
            list($where, $sort, $order, $offset, $limit, $page) = $this->buildparams();
            $list = $this->model
                ->alias('user')
                ->withJoin('group')
                ->where($where)
                ->order($sort, $order)
                ->paginate(['list_rows' => $limit, 'page' => $page]);
            foreach ($list as $k => $v) {
                $v->avatar = $v->avatar ? cdnurl($v->avatar, true) : letter_avatar($v->nickname);
                $v->hidden(['password', 'salt']);
            }
            $result = array("total" => $list->total(), "rows" => $list->items());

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
        if ($this->request->isPost()) {
            $this->token();
            $params = $this->request->post('row/a', []);
            $original = $this->request->post('original/a', []);
            try {
                Db::transaction(function () use ($ids, $params, $original) {
                    $row = $this->model->where($this->getDataLimitWhere())->lock(true)->find($ids);
                    if (!$row) {
                        throw new \think\Exception(__('No Results were found'));
                    }
                    // 锁定最新记录后校验表单快照，旧表单不得覆盖期间发生的余额或积分变更。
                    foreach (['money', 'score'] as $field) {
                        if (array_key_exists($field, $params)
                            && (!is_numeric($params[$field]) || !isset($original[$field])
                                || !is_numeric($original[$field]) || $row[$field] != $original[$field])) {
                            throw new \think\Exception('余额或积分已变更，请刷新页面后重试');
                        }
                    }
                    $params = $this->preExcludeEditFields($this->preExcludeFields($params));
                    $params['id'] = $row->id;
                    $this->modelValidate = true;
                    $this->validateModel($params, 'edit');
                    if ($row->save($params) === false) {
                        throw new \think\Exception(__('No rows were updated'));
                    }
                });
            } catch (\Throwable $e) {
                $this->error($e->getMessage());
            }
            $this->success();
        }
        $row = $this->model->find($ids);
        $this->modelValidate = true;
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        $this->view->assign('groupList', build_select('row[group_id]', \app\tenant\model\TenantUserGroup::column('name', 'id'), $row['group_id'], ['class' => 'form-control selectpicker']));
        return parent::edit($ids);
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
        $ids = $this->normalizeIds($ids);
        if (!$ids) {
            $this->error(__('Parameter %s can not be empty', 'ids'));
        }
        $this->modelValidate = true;
        $list = $this->model->where('id', 'in', $ids)->select();
        if ($list->isEmpty()) {
            $this->error(__('No Results were found'));
        }
        $count = 0;
        foreach ($list as $row) {
            if (!Auth::instance()->delete($row['id'])) {
                $this->error(Auth::instance()->getError() ?: __('No rows were deleted'));
            }
            $count++;
        }
        if (!$count) {
            $this->error(__('No rows were deleted'));
        }
        $this->success();
    }

}

