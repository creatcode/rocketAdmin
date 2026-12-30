<?php

namespace app\admin\controller\tenant;

use app\admin\model\TenantConfigGroup as TenantConfigGroupModel;
use app\common\controller\Backend;
use app\common\service\TenantConfigService;
use think\facade\Db;

/**
 * 租户配置分组
 *
 * @icon   fa fa-circle-o
 * @remark 维护租户配置的公共分组定义，不直接读写租户配置值
 */
class ConfigGroup extends Backend
{
    /** 菜单仅收录本控制器支持的业务操作。 */
    protected const ALLOWED_ACTIONS = ['index', 'add', 'edit', 'del'];

    /**
     * @var TenantConfigGroupModel
     */
    protected $model = null;
    protected $searchFields = 'id,identifier,name';
    protected $excludeFields = ['id'];

    /** 列表页独立令牌字段，避免弹窗表单刷新会话令牌导致删除失败 */
    public const INDEX_TOKEN = '__token_tenant_config_group_index__';

    /**
     * 初始化模型
     */
    public function initialize()
    {
        parent::initialize();
        $this->model = new TenantConfigGroupModel();
    }

    /**
     * 查看
     */
    public function index()
    {
        $this->request->filter(['strip_tags', 'trim']);
        if ($this->request->isAjax()) {
            list($where, $sort, $order, $offset, $limit) = $this->buildparams();
            $total = $this->model->where($where)->count();
            $list = $this->model->where($where)->order($sort, $order)->limit($offset, $limit)->select();
            return json(['total' => $total, 'rows' => $list]);
        }
        return $this->view->fetch();
    }

    /**
     * 添加
     */
    public function add()
    {
        if (!$this->request->isPost()) {
            return $this->view->fetch();
        }
        $this->token();
        $params = $this->preExcludeFields($this->request->post('row/a', [], 'trim,strip_tags'));
        try {
            $data = TenantConfigService::validateGroup(is_array($params) ? $params : []);
            if (!(new TenantConfigGroupModel())->save($data)) {
                throw new \think\Exception('配置分组保存失败');
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->success();
    }

    /**
     * 编辑
     *
     * @param mixed $ids 分组ID
     */
    public function edit($ids = null)
    {
        $row = $this->model->find($ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        if (!$this->request->isPost()) {
            $this->view->assign('row', $row);
            return $this->view->fetch();
        }
        $this->token();
        $params = $this->preExcludeFields($this->request->post('row/a', [], 'trim,strip_tags'));
        try {
            Db::transaction(function () use ($ids, $params) {
                $row = $this->model->lock(true)->find($ids);
                if (!$row) {
                    throw new \think\Exception(__('No Results were found'));
                }
                $data = TenantConfigService::validateGroup(is_array($params) ? $params : [], (int)$row['id']);
                $oldIdentifier = (string)$row['identifier'];
                if ($oldIdentifier !== $data['identifier']) {
                    Db::name('tenant_config')->where('group', $oldIdentifier)->update(['group' => $data['identifier']]);
                }
                if ($row->save($data) === false) {
                    throw new \think\Exception('配置分组保存失败');
                }
            });
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->success();
    }

    /**
     * 删除
     *
     * @param mixed $ids 分组ID
     */
    public function del($ids = null)
    {
        if (!$this->request->isPost()) {
            $this->error(__('Invalid parameters'));
        }
        $this->tokenAny(self::INDEX_TOKEN);
        $groupIds = $this->normalizeIds($ids ?: $this->request->post('ids'));
        if (!$groupIds) {
            $this->error(__('Invalid parameters'));
        }
        foreach ($groupIds as $groupId) {
            if (!is_scalar($groupId) || !preg_match('/^\d+$/D', (string)$groupId) || (int)$groupId <= 0) {
                $this->error(__('Invalid parameters'));
            }
        }
        try {
            Db::transaction(function () use ($groupIds) {
                $rows = $this->model->whereIn('id', array_map('intval', $groupIds))->order('id')->lock(true)->select();
                if (!$rows || count($rows) !== count($groupIds)) {
                    throw new \think\Exception(__('No Results were found'));
                }
                $identifiers = array_map('strval', array_column($rows->toArray(), 'identifier'));
                if (Db::name('tenant_config')->whereIn('group', $identifiers)->lock(true)->find()) {
                    throw new \think\Exception('配置分组仍被配置项使用，请先调整配置项');
                }
                foreach ($rows as $row) {
                    if ($row->delete() === false) {
                        throw new \think\Exception('配置分组删除失败');
                    }
                }
            });
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->success();
    }

    /**
     * 禁止通过批量动作绕过配置校验。
     */
    public function multi($ids = null)
    {
        $this->error(__('Invalid parameters'));
    }

    /**
     * 禁止通用排序改写分组。
     */
    public function weigh()
    {
        $this->error(__('Invalid parameters'));
    }

    /**
     * 禁止通用真实删除入口。
     */
    public function destroy($ids = null)
    {
        $this->error(__('Invalid parameters'));
    }

    /**
     * 禁止通用还原入口。
     */
    public function restore($ids = null)
    {
        $this->error(__('Invalid parameters'));
    }

    /**
     * 禁止回收站入口。
     */
    public function recyclebin()
    {
        $this->error(__('Invalid parameters'));
    }
}
