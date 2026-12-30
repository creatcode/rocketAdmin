<?php

namespace app\tenant\controller;

use app\common\controller\TenantBackend;
use creatcode\easyaddons\addons\Service;

/**
 * 插件中心
 *
 * @icon   fa fa-cube
 * @remark 租户后台不开放插件管理，插件生命周期与配置统一在总后台处理。
 * @internal
 */
class Addon extends TenantBackend
{
    protected $model = null;

    public function initialize()
    {
        parent::initialize();
        $this->tenantAddonDenied();
    }

    /**
     * 插件列表
     */
    public function index()
    {
        $addons = get_addon_list();
        foreach ($addons as &$v) {
            $config = get_addon_config($v['name']);
            $v['config'] = $config ? 1 : 0;
            $v['url'] = str_replace($this->request->server('SCRIPT_NAME'), '', $v['url']);
        }
        unset($v);

        $this->assignconfig([
            'addons'    => $addons,
            'faversion' => Service::systemVersion(),
        ]);
        return $this->view->fetch();
    }

    /**
     * 查看插件配置
     */
    public function config($name = null)
    {
        $name = $name ? $name : $this->request->get("name");
        if (!$name) {
            $this->error(__('Parameter %s can not be empty', 'name'));
        }
        if (!preg_match("/^[a-zA-Z0-9]+$/", $name)) {
            $this->error(__('Addon name incorrect'));
        }
        if ($this->request->isPost()) {
            $this->tenantAddonDenied();
        }

        $info = get_addon_info($name);
        $config = get_addon_fullconfig($name);
        if (!$info) {
            $this->error(__('Addon not exists'));
        }

        $tips = [];
        $groupList = [];
        $ungroupList = [];
        foreach ($config as $index => &$item) {
            // 如果有设置分组
            if (isset($item['group']) && $item['group']) {
                if (!in_array($item['group'], $groupList)) {
                    $groupList["custom" . (count($groupList) + 1)] = $item['group'];
                }
            } elseif ($item['name'] != '__tips__') {
                $ungroupList[] = $item['name'];
            }
            if ($item['name'] == '__tips__') {
                $tips = $item;
                unset($config[$index]);
            }
        }
        unset($item);
        if ($ungroupList) {
            $groupList['other'] = '其它';
        }

        $this->view->assign("groupList", $groupList);
        $this->view->assign("addon", ['info' => $info, 'config' => $config, 'tips' => $tips]);
        $configFile = ADDON_PATH . $name . DIRECTORY_SEPARATOR . 'config.html';
        $viewFile = is_file($configFile) ? $configFile : '';
        return $this->view->fetch($viewFile);
    }

    /**
     * 已安装插件
     */
    public function downloaded()
    {
        $offset = (int)$this->request->get("offset");
        $limit = (int)$this->request->get("limit");
        $filter = $this->request->get("filter", '');
        $search = $this->request->get("search", '', 'strip_tags,htmlspecialchars');
        $filter = (array)json_decode($filter, true);
        $addons = get_addon_list();
        $list = [];
        foreach ($addons as $v) {
            if ($search && stripos($v['name'], $search) === false && stripos($v['title'], $search) === false && stripos($v['intro'], $search) === false) {
                continue;
            }

            $v['category_id'] = 0;
            $v['flag'] = '';
            $v['banner'] = '';
            $v['image'] = '';
            $v['demourl'] = '';
            $v['price'] = __('None');
            $v['screenshots'] = [];
            $v['releaselist'] = [];
            $v['url'] = addon_url($v['name']);
            $v['url'] = str_replace($this->request->server('SCRIPT_NAME'), '', $v['url']);
            $v['createtime'] = filemtime(ADDON_PATH . $v['name']);
            if ($filter && isset($filter['category_id']) && is_numeric($filter['category_id']) && $filter['category_id'] != $v['category_id']) {
                continue;
            }
            $list[] = $v;
        }
        $total = count($list);
        if ($limit) {
            $list = array_slice($list, $offset, $limit);
        }
        $result = ["total" => $total, "rows" => $list];

        $callback = $this->request->get('callback') ? "jsonp" : "json";
        return $callback($result);
    }

    /**
     * 安装插件
     */
    public function install()
    {
        $this->tenantAddonDenied();
    }

    /**
     * 卸载插件
     */
    public function uninstall()
    {
        $this->tenantAddonDenied();
    }

    /**
     * 禁用启用插件
     */
    public function state()
    {
        $this->tenantAddonDenied();
    }

    /**
     * 本地上传插件
     */
    public function local()
    {
        $this->tenantAddonDenied();
    }

    /**
     * 更新插件
     */
    public function upgrade()
    {
        $this->tenantAddonDenied();
    }

    /**
     * 导入测试数据
     */
    public function testdata()
    {
        $this->tenantAddonDenied();
    }

    /**
     * 获取插件相关表
     */
    public function get_table_list()
    {
        $this->tenantAddonDenied();
    }

    /**
     * 租户后台不允许操作插件生命周期
     */
    protected function tenantAddonDenied()
    {
        $this->error('租户后台不允许操作插件安装、卸载、升级、启停或全局配置，请在总后台处理');
    }
}
