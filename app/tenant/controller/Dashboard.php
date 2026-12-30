<?php

namespace app\tenant\controller;

use app\common\controller\TenantBackend;
use app\common\service\TenantPermissionService;
use think\facade\Db;

/**
 * 控制台
 *
 * @icon   fa fa-dashboard
 * @remark 用于展示当前系统中的统计数据、统计报表及重要实时数据
 */
class Dashboard extends TenantBackend
{
    /** 菜单仅收录本控制器支持的业务操作。 */
    protected const ALLOWED_ACTIONS = ['permissions', 'index'];

    protected $noNeedRight = ['index', 'permissions'];

    public function permissions()
    {
        $shopId = $this->auth->getShopId();
        if ($shopId <= 0 || !TenantPermissionService::isEffectiveShopMainAdmin($this->auth)) {
            $this->error(__('You have no permission'));
        }
        if ($this->request->isAjax()) {
            $rows = TenantPermissionService::getRuleOverview($shopId);
            $search = trim((string)$this->request->get('search', ''));
            if ($search !== '') {
                $rows = array_values(array_filter($rows, fn($row) => stripos($row['name'] . ' ' . $row['title'], $search) !== false));
            }
            $accountRules = $this->auth->getRuleIds();
            foreach ($rows as &$row) {
                $row['account_status'] = in_array($row['id'], $accountRules) ? '可用' : '未分配或授权已失效';
            }
            unset($row);
            $offset = max(0, (int)$this->request->get('offset', 0));
            $limit = min(100, max(1, (int)$this->request->get('limit', 20)));
            return json(['total' => count($rows), 'rows' => array_slice($rows, $offset, $limit)]);
        }
        return $this->view->fetch();
    }

    /**
     * 查看
     */
    public function index()
    {
        $shopId = $this->auth->getShopId();
        if ($shopId <= 0) {
            $this->error('租户不存在，请重新登录');
        }
        $shop = Db::name('tenant_shop')->where('id', $shopId)->find();
        if (!$shop) {
            $this->error('租户不存在，请重新登录');
        }
        $package = Db::name('tenant_package')->where('id', $shop['package_id'])->find();
        $usage = TenantPermissionService::getUsage($shopId);
        $expiretime = $shop['package_expiretime'] ?? 0;
        if (!$package) {
            $packageState = '未配置';
        } elseif ($package['status'] != 'normal') {
            $packageState = '已停用';
        } elseif ($expiretime > 0 && $expiretime <= time()) {
            $packageState = '已到期';
        } else {
            $packageState = '有效';
        }
        // 租户首页只统计当前店铺数据，公共会员及数据库总览不具备租户归属。
        $this->view->assign([
            'totaladmin' => $usage['admins'],
            'tenantUsage' => $usage,
            'attachmentnums' => $usage['attachments'],
            'attachmentsize' => $usage['storage_bytes'],
            'tenantShop' => $shop,
            'tenantPackageName' => $package['name'] ?? '未配置套餐',
            'tenantPackageState' => $packageState,
            'tenantPackageExpire' => $expiretime ? date('Y-m-d H:i:s', $expiretime) : '长期有效',
            'tenantAvailableRuleCount' => count(TenantPermissionService::getAvailableRuleIds($shopId)),
            'tenantCurrentRuleCount' => count($this->auth->getRuleIds()),
            'isMainAdmin' => TenantPermissionService::isEffectiveShopMainAdmin($this->auth),
        ]);
        return $this->view->fetch();
    }
}
