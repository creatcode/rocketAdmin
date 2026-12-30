<?php

/**
 * 租户列表 CSRF 测试公共引导：隔离运行时加载真实框架与控制器，不读取实际 .env、不连接数据库。
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require_once $root . '/vendor/topthink/framework/src/helper.php';
require_once __DIR__ . '/stubs.php';

// 运行时目录仅存在于测试目录内，用后即清理
$runtime = __DIR__ . '/runtime-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!mkdir($runtime, 0777, true) && !is_dir($runtime)) {
    fwrite(STDERR, "Failed to create runtime directory\n");
    exit(1);
}
register_shutdown_function(static function () use ($runtime) {
    if (!is_dir($runtime)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($runtime, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($runtime);
});

$app = new \think\App($runtime);
$app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $runtime . '/cache/']]], 'cache');
$app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $runtime . '/log/']]], 'log');
$app->initialize();
set_exception_handler(function ($e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL);
    exit(1);
});
require_once $root . '/app/common.php';
$app->instance('lang', new \TenantListTestLang());
$app->instance('event', new \TenantListTestEvent($app));
$app->instance('request', new \app\Request());
// Db/Cache 门面在删除链路中的业务校验与缓存清理使用替身
$app->instance('think\DbManager', new \TenantListFakeDbManager());
$app->instance('cache', new \TenantListFakeCache());

require_once $root . '/app/admin/library/traits/Backend.php';
require_once $root . '/app/common/controller/BackendBase.php';
require_once $root . '/app/common/controller/Backend.php';
require_once $root . '/app/admin/controller/tenant/Category.php';
require_once $root . '/app/admin/controller/tenant/Rule.php';
require_once $root . '/app/admin/controller/tenant/Package.php';
require_once $root . '/app/admin/controller/tenant/Grant.php';

// 四个列表页独立令牌字段名（与控制器常量保持一致）
define('TL_TOKEN_CATEGORY', '__token_tenant_category_index__');
define('TL_TOKEN_RULE', '__token_tenant_rule_index__');
define('TL_TOKEN_PACKAGE', '__token_tenant_package_index__');
define('TL_TOKEN_GRANT', '__token_tenant_grant_index__');

/**
 * 向内存表写入一条记录
 */
function tl_seed($table, array $row)
{
    $rows = &\TenantListCsrfState::$records[$table];
    $id = (int)($row['id'] ?? 0);
    $rows[$id] = $row + ['id' => $id];
    return $id;
}
