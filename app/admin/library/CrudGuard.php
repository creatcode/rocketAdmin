<?php

namespace app\admin\library;

use think\helper\Str;

/** 平台和租户生成器共用的系统表清单，以及平台内置文件保护。 */
final class CrudGuard
{
    private const SYSTEM_TABLES = [
        'admin',
        'admin_log',
        'addon',
        'area',
        'attachment',
        'auth_group',
        'auth_group_access',
        'auth_rule',
        'category',
        'command',
        'config',
        'ems',
        'region_list',
        'sms',
        'system_group',
        'system_group_data',
        'tenant_command',
        'tenant',
        'tenant_auth_group',
        'tenant_auth_group_access',
        'tenant_auth_rule',
        'tenant_attachment',
        'tenant_category',
        'tenant_config',
        'tenant_config_group',
        'tenant_log',
        'tenant_package',
        'tenant_package_rule',
        'tenant_rule_grant',
        'tenant_service_log',
        'tenant_shop',
        'tenant_value',
        'user',
        'user_group',
        'user_rule',
        'user_money_log',
        'user_score_log',
        'user_token',
        'version',
    ];

    private const CONTROLLERS = [
        'addon', 'ajax', 'category', 'command', 'dashboard', 'index',
        'auth/admin', 'auth/adminlog', 'auth/group', 'auth/rule',
        'general/attachment', 'general/config', 'general/profile',
        'system/about', 'system/systemgroup', 'system/systemgroupdata', 'system/upgrade',
        'tenant/category', 'tenant/command', 'tenant/config', 'tenant/configgroup',
        'tenant/grant', 'tenant/package', 'tenant/rule', 'tenant/shop',
        'user/group', 'user/rule', 'user/user',
    ];

    // 包含同目录目标对应的验证器，避免跨模块同名模型互相误拦。
    private const ADMIN_MODELS = [
        'admin', 'adminlog', 'authgroup', 'authgroupaccess', 'authrule', 'category', 'command',
        'systemgroup', 'systemgroupdata', 'tenantauthgroup', 'tenantauthgroupaccess', 'tenantauthrule',
        'tenantcategory', 'tenantcommand', 'tenantconfig', 'tenantconfiggroup', 'tenantpackage',
        'tenantpackagerule', 'tenantrulegrant', 'tenantshop', 'user', 'usergroup', 'userrule',
    ];

    private const COMMON_MODELS = [
        'area', 'attachment', 'category', 'config', 'ems', 'moneylog', 'scorelog', 'sms',
        'systemgroup', 'systemgroupdata', 'traits/useridentity', 'user', 'userbill', 'usergroup',
        'userrule', 'version',
    ];

    /** 判断已去掉数据库前缀的表名是否属于系统。 */
    public static function isSystemTable(string $name): bool
    {
        return in_array(strtolower($name), self::SYSTEM_TABLES, true);
    }

    /** 同时检查主表和自定义目标，强制生成和删除也不得覆盖内置文件。 */
    public static function isProtected(string $table, string $prefix, string $controller = '', string $model = '', bool $local = true): bool
    {
        $base = self::baseTable($table, $prefix);
        $default = str_replace('_', '/', $base);
        $controllerPath = self::target($controller ?: $default, true);
        $modelPath = self::target($model ?: ($controller ?: $default));

        return self::isSystemTable($base)
            || in_array($controllerPath, self::CONTROLLERS, true)
            || in_array($modelPath, $local ? self::ADMIN_MODELS : self::COMMON_MODELS, true);
    }

    /** 统一目录分隔符，按生成器的类名规则比较最后一段。 */
    private static function target(string $name, bool $controller = false): string
    {
        $parts = explode('/', str_replace(['.', '\\'], '/', $name));
        $class = array_pop($parts);
        if ($controller) {
            $parts = array_map([Str::class, 'snake'], $parts);
        }
        $parts[] = Str::studly($class);
        return strtolower(implode('/', $parts));
    }

    /** 只移除表名开头的一次连接前缀。 */
    public static function baseTable(string $table, string $prefix): string
    {
        return $prefix !== '' && stripos($table, $prefix) === 0 ? substr($table, strlen($prefix)) : $table;
    }

    /** 显式带前缀时只查指定物理表，旧版裸表名仍允许回退到配置前缀。 */
    public static function resolveTable(string $input, string $prefix, callable $lookup): array
    {
        $prefixed = $prefix !== '' && stripos($input, $prefix) === 0;
        $base = self::baseTable($input, $prefix);
        $physical = $input;
        $rows = $lookup($physical);
        if (!$rows && !$prefixed && $prefix !== '') {
            $physical = $prefix . $base;
            $prefixed = true;
            $rows = $lookup($physical);
        }
        if (!$rows) {
            throw new \think\Exception('table not found: ' . $input);
        }
        // 大小写不同的前缀不能交给 ORM 重新拼接。
        $useName = $prefixed && $physical === $prefix . $base;
        return [$physical, $useName ? 'name' : 'table', $useName ? $base : $physical, $rows[0]];
    }
}
