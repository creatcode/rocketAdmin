<?php

namespace app\tenant\controller\general;

use app\common\controller\TenantBackend;
use app\common\service\TenantConfigService;
use app\tenant\model\TenantConfig as TenantConfigModel;

/**
 * 系统配置
 *
 * @icon   fa fa-cogs
 * @remark 租户只能查看和维护当前店铺的配置值。
 */
class TenantConfig extends TenantBackend
{
    /** 菜单仅收录本控制器支持的业务操作。 */
    protected const ALLOWED_ACTIONS = ['index', 'edit'];


    /**
     * @var \app\tenant\model\TenantConfig
     */
    protected $model = null;

    public function initialize()
    {
        parent::initialize();
        // 租户只读写自己的配置值，定义和数据库元信息不向租户开放。
        if ($this->auth->getShopId() <= 0 || !in_array(strtolower($this->request->action()), ['index', 'edit'])) {
            $this->error(__('You have no permission'));
        }
        $this->model = new TenantConfigModel;
    }

    /**
     * 查看
     */
    public function index()
    {
        $values = TenantConfigModel::getValues($this->auth->getShopId());
        $siteList = [];
        $groupList = TenantConfigModel::getGroupList();
        foreach ($groupList as $k => $v) {
            $siteList[$k]['name'] = $k;
            $siteList[$k]['title'] = $v;
            $siteList[$k]['list'] = [];
        }

        foreach ($this->model->select()->append(['extend_html']) as $k => $v) {
            if (!isset($siteList[$v['group']]) || !in_array($v['type'], TenantConfigService::SAFE_TYPES, true)
                || !preg_match('/^[a-z][a-z0-9_]{0,29}$/D', (string)$v['name'])) {
                continue;
            }
            $value = $v->toArray();
            $value['value'] = $values[$v['name']] ?? $v['default'];
            $value['title'] = __($value['title']);
            if (in_array($value['type'], ['select', 'selects', 'checkbox', 'radio'])) {
                $value['value'] = (string)$value['value'] === '' ? [] : explode(',', (string)$value['value']);
            }
            $value['content'] = json_decode((string)$value['content'], true) ?: [];
            if (in_array($value['name'], ['categorytype', 'configgroup', 'attachmentcategory'])) {
                $dictValue = (array)json_decode($value['value'], true);
                foreach ($dictValue as $index => &$item) {
                    $item = __($item);
                }
                unset($item);
                $value['value'] = json_encode($dictValue, JSON_UNESCAPED_UNICODE);
            }
            $value['tip'] = htmlspecialchars((string)$value['tip']);
            $siteList[$v['group']]['list'][] = $value;
        }
        $siteList = array_filter($siteList, fn($group) => !empty($group['list']));
        $firstGroup = array_key_first($siteList);
        foreach ($siteList as $key => $group) {
            $siteList[$key]['active'] = $key === $firstGroup;
        }
        $this->view->assign('siteList', $siteList);
        return $this->view->fetch();
    }

    /**
     * 编辑
     * @param null $ids
     */
    public function edit($ids = null)
    {
        if (!$this->request->isPost()) {
            $this->error(__('Invalid parameters'));
        }
        $this->token();
        $values = $this->request->post('row/a', []);
        if (!$values) {
            $this->error(__('Parameter %s can not be empty', ''));
        }
        try {
            TenantConfigModel::saveValues($this->auth->getShopId(), (int)$this->auth->id, $values);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->success();
    }
}
