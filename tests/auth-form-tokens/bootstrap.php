<?php

/**
 * 认证表单令牌测试公共引导：真实框架 Request/Session 令牌、真实模板与验证器，
 * 不读取实际 .env、不连接数据库、不写入真实会话。
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require_once $root . '/vendor/topthink/framework/src/helper.php';
require_once __DIR__ . '/stubs.php';

$runtime = __DIR__ . '/runtime-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!mkdir($runtime . '/view', 0777, true) && !is_dir($runtime . '/view')) {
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
$app->config->set(['name' => 'Test', 'cdnurl' => '', 'version' => '1.0.0'], 'site');
$app->config->set(['app_debug' => false, 'dispatch_error_tmpl' => '', 'dispatch_success_tmpl' => ''], 'app');
$app->config->set([
    'login_captcha'    => false,
    'login_background' => '',
    'auto_logout'      => 0,
    'usercenter'       => true,
    'adminskin'        => '',
    'tenantskin'       => '',
], 'rocket');
$app->config->set(['length' => 4], 'captcha');
$app->initialize();
set_exception_handler(function ($e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL);
    exit(1);
});
require_once $root . '/app/common.php';

$GLOBALS['AuthFormRoot'] = $root;
$GLOBALS['AuthFormRuntime'] = $runtime;
$GLOBALS['AuthFormSession'] = new \AuthFormTestSession();
\AuthFormTestView::$root = $root;
\AuthFormTestView::$runtime = $runtime;

\think\Container::getInstance()->instance('session', $GLOBALS['AuthFormSession']);
\think\Container::getInstance()->instance('lang', new \AuthFormTestLang());
\think\Container::getInstance()->instance('event', new \AuthFormTestEvent($app));
\think\Container::getInstance()->instance('request', new \app\Request());

require_once $root . '/app/admin/controller/Index.php';
require_once $root . '/app/tenant/controller/Index.php';
require_once $root . '/app/index/controller/User.php';
require_once $root . '/app/index/validate/User.php';
require_once __DIR__ . '/helpers.php';
