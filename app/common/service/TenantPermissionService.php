<?php

namespace app\common\service;

use app\admin\model\TenantAuthRule;
use think\facade\Db;

/**
 * 租户权限服务
 */
class TenantPermissionService
{
    public const UPLOAD_MODE_ATTACHMENT = 'attachment';
    public const UPLOAD_MODE_AVATAR = 'avatar';
    public const UPLOAD_MODE_CONFIG_IMAGE = 'config_image';

    protected static $tableExistsCache = [];
    protected static $tableFieldCache = [];

    /** 锁定待删菜单并检查套餐和增值授权，后台和命令行共用。 */
    public static function deleteUnusedRules(array $ids): int
    {
        $ids = array_unique($ids);
        if (!$ids) {
            return 0;
        }
        Db::startTrans();
        try {
            $model = new TenantAuthRule();
            $found = $model->where('id', 'in', $ids)->lock(true)->column('id');
            if (count($found) !== count($ids)) {
                throw new \RuntimeException('菜单已变化，请刷新后重试');
            }
            if (Db::name('tenant_package_rule')->whereIn('rule_id', $ids)->count()
                || Db::name('tenant_rule_grant')->whereIn('rule_id', $ids)->count()) {
                throw new \RuntimeException('菜单仍被套餐或增值授权使用，请先解除关联');
            }
            $count = $model->where('id', 'in', $ids)->delete();
            if ($count !== count($ids)) {
                throw new \RuntimeException('菜单删除失败');
            }
            Db::commit();
            return $count;
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /**
     * 返回当前租户的实际用量及套餐上限；缺失套餐时上限为 null。
     */
    public static function getUsage(int $shopId): array
    {
        $shop = Db::name('tenant_shop')->where('id', $shopId)->find();
        if (!$shop || $shopId <= 0) {
            throw new \think\Exception('租户不存在');
        }
        $package = Db::name('tenant_package')->where('id', $shop['package_id'])->find();
        return [
            'admins' => Db::name('tenant')->where('shop_id', $shopId)->count(),
            'max_admins' => $package ? (int)$package['max_admins'] : null,
            'attachments' => Db::name('tenant_attachment')->where('shop_id', $shopId)->count(),
            'storage_bytes' => (int)Db::name('tenant_attachment')->where('shop_id', $shopId)->sum('filesize'),
            'max_storage_bytes' => $package ? (int)$package['max_storage_mb'] * 1048576 : null,
        ];
    }

    /**
     * 调用方须在事务中检查并写入，店铺行锁用于串行计算同一租户的配额。
     */
    public static function assertResourceLimit(int $shopId, string $resource, int $amount = 1): void
    {
        $shop = Db::name('tenant_shop')->where('id', $shopId)->lock(true)->find();
        if (!$shop) {
            throw new \think\Exception('租户不存在');
        }
        if (($shop['service_status'] ?? 'normal') !== 'normal') {
            throw new \think\Exception('租户服务已停用');
        }
        $package = Db::name('tenant_package')->where('id', $shop['package_id'])->find();
        if (!$package) {
            throw new \think\Exception('租户套餐不存在');
        }
        if ($resource === 'admins') {
            $limit = (int)$package['max_admins'];
            $used = Db::name('tenant')->where('shop_id', $shopId)->lock(true)->count();
        } elseif ($resource === 'storage') {
            $limit = (int)$package['max_storage_mb'] * 1048576;
            $used = Db::name('tenant_attachment')->where('shop_id', $shopId)->lock(true)->sum('filesize');
        } else {
            throw new \InvalidArgumentException('不支持的租户配额');
        }
        if ($amount < 0 || ($limit > 0 && $used + $amount > $limit)) {
            throw new \think\Exception($resource === 'admins' ? '租户管理员数量已达套餐上限' : '租户存储空间不足');
        }
    }

    /**
     * 判断当前账号是否为有效店铺的主管理员（is_main=1）。
     *
     * @param mixed $auth 可选租户鉴权实例
     * @return bool
     */
    public static function isEffectiveShopMainAdmin($auth = null): bool
    {
        $auth = $auth ?: \app\tenant\library\AdminAuth::instance();
        if (!$auth || !$auth->isLogin()) {
            return false;
        }
        $adminId = (int)($auth->id ?? 0);
        $shopId = (int)$auth->getShopId();
        if ($adminId <= 0 || $shopId <= 0) {
            return false;
        }
        $admin = Db::name('tenant')->where('id', $adminId)->where('shop_id', $shopId)->find();
        if (!$admin || (int)($admin['is_main'] ?? 0) !== 1 || ($admin['status'] ?? 'normal') === 'hidden') {
            return false;
        }
        $shop = Db::name('tenant_shop')->where('id', $shopId)->find();
        if (!$shop) {
            return false;
        }
        if (($shop['service_status'] ?? 'normal') !== 'normal') {
            return false;
        }
        return in_array($shop['status'] ?? null, [2, '2', 'approved', 'normal'], true);
    }

    /**
     * 判断规则名称是否属于租户后台被服务端硬拒绝的平台入口（覆盖新旧别名及动作节点）。
     */
    public static function isRuleHardDeniedForNormalShop(string $name): bool
    {
        $normalized = strtolower(trim(str_replace('.', '/', trim($name))));
        $normalized = trim($normalized, '/');
        if ($normalized === '') {
            return false;
        }
        $deniedControllers = [
            'user',
            'tenant_category',
            'category',
            'auth/tenant_auth_rule',
            'auth/rule',
            'addon',
            'command',
        ];
        foreach ($deniedControllers as $controller) {
            if ($normalized === $controller || strpos($normalized, $controller . '/') === 0) {
                return true;
            }
        }
        foreach (['general/tenant_config', 'general/config'] as $controller) {
            if ($normalized === $controller) {
                return false;
            }
            if (strpos($normalized, $controller . '/') === 0) {
                $action = substr($normalized, strlen($controller) + 1);
                return !in_array($action, ['index', 'edit'], true);
            }
        }
        // 仅保留控制器实际声明的动作，避免菜单反射继承方法生成冗余节点。
        $allowedActions = [
            'dashboard' => ['index', 'permissions'],
            'general/profile' => ['index', 'update', 'shop_update'],
        ];
        foreach ($allowedActions as $controller => $actions) {
            if ($normalized === $controller) {
                return false;
            }
            if (strpos($normalized, $controller . '/') === 0) {
                $action = substr($normalized, strlen($controller) + 1);
                return !in_array($action, $actions, true);
            }
        }
        return false;
    }

    /**
     * 在租户上传产生副作用前校验当前有效角色、套餐/增值授权及店铺状态，并返回允许的上传模式。
     */
    public static function assertUploadAllowed(?string $purpose = null, ?bool $chunk = null): string
    {
        $auth = \app\tenant\library\AdminAuth::instance();
        if (!$auth->isLogin() || $auth->getShopId() <= 0) {
            throw new \think\Exception('请登录有效的租户账号');
        }
        $shopId = $auth->getShopId();
        $shop = Db::name('tenant_shop')->where('id', $shopId)->find();
        if (!$shop) {
            throw new \think\Exception('租户不存在');
        }
        if (($shop['service_status'] ?? 'normal') !== 'normal') {
            throw new \think\Exception('租户服务已停用');
        }
        if (!in_array($shop['status'] ?? null, [2, '2', 'approved', 'normal'], true)) {
            throw new \think\Exception('租户服务未审核通过');
        }
        if ($purpose === null) {
            $purpose = request()->post('purpose', '');
        }
        $purpose = is_scalar($purpose) ? strtolower(trim((string)$purpose)) : '';
        if ($chunk === null) {
            $chunkId = request()->post('chunkid');
            $action = request()->post('action', '');
            $method = request()->method(true);
            $chunk = ($chunkId !== null && $chunkId !== '')
                || (is_scalar($action) && strtolower((string)$action) === 'merge')
                || (is_scalar($method) && strtolower((string)$method) === 'clean');
        }
        if ($auth->check('general.tenant_attachment/add')) {
            return self::UPLOAD_MODE_ATTACHMENT;
        }
        if ($chunk) {
            throw new \think\Exception('没有上传权限');
        }
        if ($purpose === self::UPLOAD_MODE_AVATAR && $auth->check('general.profile/update')) {
            return self::UPLOAD_MODE_AVATAR;
        }
        if ($purpose === self::UPLOAD_MODE_CONFIG_IMAGE && $auth->check('general.tenant_config/edit')) {
            return self::UPLOAD_MODE_CONFIG_IMAGE;
        }
        throw new \think\Exception('没有上传权限');
    }

    /**
     * 获取租户最终可用的菜单规则ID
     *
     * 权限来源只看套餐和单租户增值授权，租户类别只做分类辅助，不参与最终权限计算。
     *
     * @param int $shopId
     * @return array
     */
    public static function getAvailableRuleIds(int $shopId): array
    {
        $rules = Db::name('tenant_auth_rule')->where('status', 'normal')->field('id,name')->select()->toArray();
        $allRuleIds = [];
        foreach ($rules as $rule) {
            if (!self::isRuleHardDeniedForNormalShop((string)($rule['name'] ?? ''))) {
                $allRuleIds[] = (int)$rule['id'];
            }
        }
        if (!$shopId) {
            return $allRuleIds;
        }

        $shop = Db::name('tenant_shop')->where('id', $shopId)->find();
        if (!$shop || ($shop['service_status'] ?? 'normal') !== 'normal') {
            return [];
        }

        $packageId = (int)($shop['package_id'] ?? 0);
        $packageExpiretime = (int)($shop['package_expiretime'] ?? 0);
        $packageRuleIds = array_values(array_intersect(self::getPackageRuleIds($packageId, $packageExpiretime), $allRuleIds));
        $grantRuleIds = array_values(array_intersect(self::getGrantRuleIds($shopId), $allRuleIds));

        $ruleIds = self::appendParentRuleIds(array_merge($packageRuleIds, $grantRuleIds));
        return array_values(array_intersect($allRuleIds, $ruleIds));
    }

    /**
     * 平台可检查完整规则目录；租户只查看本套餐、增值授权及其父节点。
     */
    public static function getRuleOverview(int $shopId, bool $includeUnassigned = false): array
    {
        $shop = Db::name('tenant_shop')->where('id', $shopId)->find();
        if (!$shop || $shopId <= 0) {
            throw new \think\Exception('租户不存在');
        }
        $package = Db::name('tenant_package')->where('id', $shop['package_id'])->find();
        $allRules = Db::name('tenant_auth_rule')->order('weigh', 'desc')->order('id')->field('id,pid,name,title,status')->select()->toArray();
        $deniedIds = [];
        foreach ($allRules as $rule) {
            if (self::isRuleHardDeniedForNormalShop((string)($rule['name'] ?? ''))) {
                $deniedIds[(int)$rule['id']] = true;
            }
        }
        $packageIds = array_map('intval', Db::name('tenant_package_rule')->where('package_id', $shop['package_id'])->column('rule_id'));
        $packageIds = array_values(array_filter($packageIds, fn($id) => !isset($deniedIds[$id])));
        $grants = Db::name('tenant_rule_grant')->where('shop_id', $shopId)->column('*', 'rule_id');
        $grants = array_filter($grants, fn($grant, $ruleId) => !isset($deniedIds[(int)$ruleId]), ARRAY_FILTER_USE_BOTH);
        $candidateIds = self::appendParentRuleIds(array_merge($packageIds, array_map('intval', array_keys($grants))));
        $available = self::getAvailableRuleIds($shopId);
        $rules = array_values(array_filter($allRules, fn($rule) => !isset($deniedIds[(int)$rule['id']])));
        $rows = [];
        foreach ($rules as $rule) {
            if (!$includeUnassigned && !in_array($rule['id'], $candidateIds)) {
                continue;
            }
            $hasPackage = in_array($rule['id'], $packageIds);
            $grant = $grants[$rule['id']] ?? null;
            $reasons = [];
            $validity = [];
            if ($hasPackage) {
                $validity[] = '套餐：' . ($shop['package_expiretime'] ? date('Y-m-d H:i:s', $shop['package_expiretime']) : '长期有效');
                if (!$package || $package['status'] !== 'normal') {
                    $reasons[] = '套餐不可用';
                } elseif ($shop['package_expiretime'] > 0 && $shop['package_expiretime'] <= time()) {
                    $reasons[] = '套餐已到期';
                }
            }
            if ($grant) {
                $validity[] = '额外：' . ($grant['expiretime'] ? date('Y-m-d H:i:s', $grant['expiretime']) : '长期有效');
                if ($grant['status'] !== 'normal') {
                    $reasons[] = '额外授权已停用';
                } elseif ($grant['starttime'] > time()) {
                    $reasons[] = '额外授权尚未生效';
                } elseif ($grant['expiretime'] > 0 && $grant['expiretime'] <= time()) {
                    $reasons[] = '额外授权已到期';
                }
            }
            $allowed = in_array($rule['id'], $available);
            $reason = $allowed ? '可用' : (implode('；', $reasons) ?: '未授权或子节点授权已失效');
            if ($rule['status'] !== 'normal') {
                $reason = '规则已停用';
            }
            if (($shop['service_status'] ?? 'normal') !== 'normal') {
                $reason = '租户服务已停用';
            }
            $rows[] = $rule + [
                'source' => $hasPackage ? ($grant ? '套餐、额外授权' : '套餐') : ($grant ? '额外授权' : (in_array($rule['id'], $candidateIds) ? '父级补齐' : '未授权')),
                'validity' => implode('；', $validity) ?: ($allowed ? '随子节点授权' : '—'),
                'available' => $allowed, 'reason' => $reason,
            ];
        }
        return $rows;
    }

    /**
     * 获取租户授权缓存签名
     *
     * 套餐、租户套餐、增值授权、公共菜单变化后签名会变化，避免继续读取旧菜单缓存。
     *
     * @param int $shopId
     * @param array|null $ruleIds 本次鉴权已计算的有效规则，包含角色和自然到期限制
     * @return string
     */
    public static function getPermissionSignature(int $shopId, ?array $ruleIds = null): string
    {
        if ($shopId <= 0) {
            return $ruleIds === null ? 'platform' : hash('sha256', serialize($ruleIds));
        }

        $shop = Db::name('tenant_shop')->where('id', $shopId)->find();
        if (!$shop) {
            return 'missing';
        }

        $packageId = (int)($shop['package_id'] ?? 0);
        $parts = [
            $shopId,
            $packageId,
            (int)($shop['package_expiretime'] ?? 0),
            (int)($shop['update_time'] ?? 0),
            self::tableSignature('tenant_auth_rule', []),
            self::tableSignature('tenant_rule_grant', [['shop_id', '=', $shopId]]),
            // 自然到期不会更新数据库，必须将当前有效权限也纳入缓存签名。
            serialize($ruleIds ?? self::getAvailableRuleIds($shopId)),
        ];
        if ($packageId > 0) {
            $parts[] = self::tableSignature('tenant_package', [['id', '=', $packageId]]);
            $parts[] = self::tableSignature('tenant_package_rule', [['package_id', '=', $packageId]]);
        }

        return hash('sha256', implode('|', $parts));
    }

    /**
     * 获取套餐包含的菜单规则ID
     *
     * @param int $packageId
     * @param int $packageExpiretime
     * @return array
     */
    protected static function getPackageRuleIds(int $packageId, int $packageExpiretime = 0): array
    {
        if ($packageId <= 0 || !self::tableExists('tenant_package') || !self::tableExists('tenant_package_rule')) {
            return [];
        }
        if ($packageExpiretime > 0 && $packageExpiretime <= time()) {
            return [];
        }

        $package = Db::name('tenant_package')->where('id', $packageId)->find();
        if (!$package || (($package['status'] ?? 'normal') !== 'normal')) {
            return [];
        }

        return array_map('intval', Db::name('tenant_package_rule')->where('package_id', $packageId)->column('rule_id'));
    }

    /**
     * 获取单租户增值授权规则ID
     *
     * @param int $shopId
     * @return array
     */
    protected static function getGrantRuleIds(int $shopId): array
    {
        if ($shopId <= 0 || !self::tableExists('tenant_rule_grant')) {
            return [];
        }

        $query = Db::name('tenant_rule_grant')->where('shop_id', $shopId);
        $table = Db::name('tenant_rule_grant')->getTable();
        if (self::tableHasField($table, 'status')) {
            $query->where('status', 'normal');
        }
        if (self::tableHasField($table, 'starttime')) {
            $query->where('starttime', '<=', time());
        }
        if (self::tableHasField($table, 'expiretime')) {
            $query->where(function ($query) {
                $query->where('expiretime', 0)->whereOr('expiretime', '>', time());
            });
        }

        return array_map('intval', $query->column('rule_id'));
    }

    /**
     * 补齐菜单父级节点，避免只授权子节点时左侧菜单缺少父菜单
     *
     * @param array $ruleIds
     * @return array
     */
    protected static function appendParentRuleIds(array $ruleIds): array
    {
        $ruleIds = array_values(array_unique(array_filter(array_map('intval', $ruleIds))));
        if (!$ruleIds) {
            return [];
        }

        $rules = Db::name('tenant_auth_rule')->column('pid', 'id');
        foreach ($ruleIds as $ruleId) {
            $visited = [$ruleId => true];
            $pid = (int)($rules[$ruleId] ?? 0);
            while ($pid > 0) {
                if (isset($visited[$pid])) {
                    throw new \think\Exception('租户菜单存在循环父级，请在总后台修正菜单结构');
                }
                $visited[$pid] = true;
                $ruleIds[] = $pid;
                $pid = (int)($rules[$pid] ?? 0);
            }
        }

        return array_values(array_unique($ruleIds));
    }

    /**
     * 判断数据表是否存在
     *
     * @param string $table
     * @return bool
     */
    protected static function tableExists(string $table): bool
    {
        if (!array_key_exists($table, self::$tableExistsCache)) {
            try {
                Db::connect()->getTableFields(Db::name($table)->getTable());
                self::$tableExistsCache[$table] = true;
            } catch (\Throwable $e) {
                self::$tableExistsCache[$table] = false;
            }
        }

        return self::$tableExistsCache[$table];
    }

    /**
     * 判断数据表字段是否存在
     *
     * @param string $table
     * @param string $field
     * @return bool
     */
    protected static function tableHasField(string $table, string $field): bool
    {
        $key = strtolower($table . ':' . $field);
        if (!array_key_exists($key, self::$tableFieldCache)) {
            self::$tableFieldCache[$key] = in_array($field, Db::connect()->getTableFields($table));
        }

        return self::$tableFieldCache[$key];
    }

    /**
     * 获取表统计签名，删除、新增、更新都会影响签名
     *
     * @param string $table
     * @param array $where
     * @return string
     */
    protected static function tableSignature(string $table, array $where = []): string
    {
        if (!self::tableExists($table)) {
            return '0:0:0';
        }

        $query = Db::name($table);
        foreach ($where as $condition) {
            $query->where(...$condition);
        }
        // ponytail: 按授权配置内容计算签名，配置量很大时再引入事务内维护的版本号。
        return hash('sha256', serialize($query->order('id')->select()->toArray()));
    }
}
