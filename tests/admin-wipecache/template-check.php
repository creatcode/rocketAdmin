<?php
/**
 * 渲染 header.html 验证桌面与移动清缓存菜单按同一权限隐藏（仅隔离临时目录）。
 */
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require_once $root . '/vendor/topthink/framework/src/helper.php';

$runtime = __DIR__ . '/runtime-tpl-' . getmypid() . '-' . bin2hex(random_bytes(4));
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
$app->config->set([
    'default' => 'file',
    'stores' => ['file' => ['type' => 'File', 'path' => $runtime . '/cache/']],
], 'cache');
$app->config->set([
    'default' => 'file',
    'channels' => ['file' => ['type' => 'File', 'path' => $runtime . '/log/']],
], 'log');
$app->config->set(['site' => ['name' => 'Test', 'cdnurl' => '', 'version' => '1.0.0']], 'site');
$app->config->set(['app_debug' => false], 'app');
$app->config->set(['lang_switch' => false, 'multiplenav' => false], 'rocket');
$app->initialize();
require_once $root . '/app/common.php';

class WipecacheTemplateAuth
{
    public $superAdmin;
    public $allowed;

    public function __construct($superAdmin, $allowed)
    {
        $this->superAdmin = $superAdmin;
        $this->allowed = $allowed;
    }

    public function isSuperAdmin()
    {
        return $this->superAdmin;
    }

    public function check($name)
    {
        return $this->superAdmin || ($this->allowed && $name === 'ajax/wipecache');
    }
}

function renderWipecacheHeader($root, $runtime, $auth)
{
    $template = new \think\Template([
        'view_path' => $root . '/app/admin/view/',
        'view_suffix' => 'html',
        'cache_path' => $runtime . '/view/',
    ]);
    $template->assign([
        'site' => ['name' => 'Test', 'cdnurl' => '', 'version' => '1.0.0'],
        'config' => ['language' => 'zh-cn'],
        'Think' => ['config' => [
            'rocket' => ['lang_switch' => false, 'multiplenav' => false],
            'app' => ['app_debug' => false],
            'site' => ['version' => '1.0.0'],
        ]],
        'auth' => $auth,
        'admin' => ['avatar' => '', 'nickname' => 'Admin', 'logintime' => 0],
        'navlist' => '',
        'fixedmenu' => null,
        'referermenu' => null,
    ]);
    ob_start();
    try {
        $template->fetch('common/header', []);
    } finally {
        $html = ob_get_clean();
    }
    return $html;
}

$results = [];
$assert = static function ($condition, $name) use (&$results) {
    $results[] = [$name, (bool)$condition];
    return (bool)$condition;
};

$denied = renderWipecacheHeader($root, $runtime, new WipecacheTemplateAuth(false, false));
$assert(strpos($denied, 'dropdown-menu wipecache') === false, '无权限时不渲染桌面清缓存菜单');
$assert(strpos($denied, 'class="wipecache"') === false, '无权限时不渲染移动清缓存菜单');

$allowed = renderWipecacheHeader($root, $runtime, new WipecacheTemplateAuth(false, true));
$assert(strpos($allowed, 'dropdown-menu wipecache') !== false, '配置权限后渲染桌面清缓存菜单');
$assert(strpos($allowed, 'class="wipecache"') !== false, '配置权限后渲染移动清缓存菜单');

$super = renderWipecacheHeader($root, $runtime, new WipecacheTemplateAuth(true, false));
$assert(strpos($super, 'dropdown-menu wipecache') !== false, '超级管理员渲染桌面清缓存菜单');
$assert(strpos($super, 'class="wipecache"') !== false, '超级管理员渲染移动清缓存菜单');

$failed = 0;
foreach ($results as [$name, $ok]) {
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}
echo sprintf('TOTAL: %d, FAILED: %d', count($results), $failed) . PHP_EOL;
exit($failed > 0 ? 1 : 0);
