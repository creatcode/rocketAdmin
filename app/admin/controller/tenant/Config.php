<?php

namespace app\admin\controller\tenant;

use app\admin\model\TenantConfig as TenantConfigModel;
use app\common\controller\Backend;
use app\common\service\TenantConfigService;
use think\facade\Db;

/**
 * 租户配置项
 *
 * @icon   fa fa-circle-o
 * @remark 维护租户配置公共定义、选项、默认值与验证规则，不直接修改租户配置值
 */
class Config extends Backend
{
    /** 菜单仅收录本控制器支持的业务操作。 */
    protected const ALLOWED_ACTIONS = ['index', 'add', 'edit', 'del'];

    /**
     * @var TenantConfigModel
     */
    protected $model = null;
    protected $searchFields = 'id,name,title';
    protected $excludeFields = ['id'];

    /** 列表页独立令牌字段，避免弹窗表单刷新会话令牌导致删除失败 */
    public const INDEX_TOKEN = '__token_tenant_config_index__';

    /**
     * 允许写入的配置定义字段。
     */
    protected const EDITABLE_FIELDS = [
        'name', 'group', 'title', 'tip', 'type', 'content', 'rule', 'extend', 'setting', 'default',
    ];

    /**
     * 初始化模型与渲染选项
     */
    public function initialize()
    {
        parent::initialize();
        $this->model = new TenantConfigModel();
        $groupList = Db::name('tenant_config_group')->order('id', 'asc')->column('name', 'identifier');
        $typeList = TenantConfigService::getSafeTypeList();
        $ruleList = TenantConfigService::getRuleNameList();
        $this->view->assign('groupdata', $groupList);
        $this->view->assign('typeList', $typeList);
        $this->view->assign('ruleList', $ruleList);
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
            $groupList = Db::name('tenant_config_group')->column('name', 'identifier');
            foreach ($list as &$row) {
                $row['group_text'] = $groupList[$row['group']] ?? $row['group'];
            }
            unset($row);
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
        $params = $this->filterParams($this->request->post('row/a', []));
        try {
            Db::transaction(function () use ($params) {
                $group = $params['group'] ?? '';
                if (!is_string($group) || !Db::name('tenant_config_group')->where('identifier', trim($group))->lock(true)->find()) {
                    throw new \think\Exception('请选择有效的配置分组');
                }
                $data = TenantConfigService::validateDefinition($params);
                if (!(new TenantConfigModel())->save($data)) {
                    throw new \think\Exception('配置项保存失败');
                }
            });
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->success();
    }

    /**
     * 编辑
     *
     * @param mixed $ids 配置ID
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
        $params = $this->filterParams($this->request->post('row/a', []));
        try {
            Db::transaction(function () use ($params, $ids) {
                $group = $params['group'] ?? '';
                if (!is_string($group) || !Db::name('tenant_config_group')->where('identifier', trim($group))->lock(true)->find()) {
                    throw new \think\Exception('请选择有效的配置分组');
                }
                $row = $this->model->lock(true)->find($ids);
                if (!$row) {
                    throw new \think\Exception(__('No Results were found'));
                }
                $data = TenantConfigService::validateDefinition($params, (int)$row['id']);
                if ($row->save($data) === false) {
                    throw new \think\Exception('配置项保存失败');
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
     * @param mixed $ids 配置ID
     */
    public function del($ids = null)
    {
        if (!$this->request->isPost()) {
            $this->error(__('Invalid parameters'));
        }
        $this->tokenAny(self::INDEX_TOKEN);
        $configIds = $this->normalizeIds($ids ?: $this->request->post('ids'));
        if (!$configIds) {
            $this->error(__('Invalid parameters'));
        }
        foreach ($configIds as $configId) {
            if (!is_scalar($configId) || !preg_match('/^\d+$/D', (string)$configId) || (int)$configId <= 0) {
                $this->error(__('Invalid parameters'));
            }
        }
        $configIds = array_map('intval', $configIds);
        try {
            Db::transaction(function () use ($configIds) {
                $rows = $this->model->whereIn('id', $configIds)->order('id')->lock(true)->select();
                if (!$rows || count($rows) !== count($configIds)) {
                    throw new \think\Exception(__('No Results were found'));
                }
                if (Db::name('tenant_value')->whereIn('config_id', $configIds)->lock(true)->find()) {
                    throw new \think\Exception('配置项仍被租户配置值引用，不能删除');
                }
                foreach ($rows as $row) {
                    if ($row->delete() === false) {
                        throw new \think\Exception('配置项删除失败');
                    }
                }
            });
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->success();
    }

    /**
     * 仅保留配置定义字段。
     *
     * @param mixed $params 提交数据
     * @return array
     */
    protected function filterParams($params): array
    {
        if (!is_array($params)) {
            return [];
        }
        return array_intersect_key($params, array_flip(self::EDITABLE_FIELDS));
    }

    /**
     * 禁止通过批量动作绕过配置校验。
     */
    public function multi($ids = null)
    {
        $this->error(__('Invalid parameters'));
    }

    /**
     * 禁止通用排序改写配置。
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
