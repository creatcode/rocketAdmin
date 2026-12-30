<?php
// php tests/admin-wipecache/publish.php，TP8 加载 pdo_sqlite 扩展。
namespace app\admin\library;

use app\common\model\Config;
use app\common\service\RuntimeCache;
use RuntimeException;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use FilesystemIterator;

class AdminAuth
{
    public static $allow = true;
    public static $rights = ['ajax/wipecache', 'general.config/edit'];

    /** 创建配置权限替身。 */
    public static function instance()
    {
        return new self();
    }

    /** 模拟普通管理员。 */
    public function isSuperAdmin()
    {
        return false;
    }

    /** 限制为当前用例授予的操作。 */
    public function check($action)
    {
        return self::$allow && in_array($action, self::$rights, true);
    }
}

$root = dirname(__DIR__, 2);
require_once __DIR__ . '/stubs.php';
require $root . '/vendor/autoload.php';
require_once $root . '/vendor/topthink/framework/src/helper.php';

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
$app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => '']]], 'cache');
$app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $runtime . '/log/']]], 'log');
$app->initialize();
// 框架在 CLI 下可能将未捕获异常转换为正常退出，测试必须明确失败。
set_exception_handler(static function (\Throwable $error) {
    fwrite(STDERR, sprintf("FAIL %s in %s line %d\n", get_class($error), basename($error->getFile()), $error->getLine()));
    exit(1);
});
require_once $root . '/app/common.php';

$app->config->set(['default' => 'sqlite', 'connections' => ['sqlite' => [
    'type' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'fields_cache' => false,
]]], 'database');
$db = $app->db->connect();
$db->execute("CREATE TABLE config (id INTEGER PRIMARY KEY, name TEXT UNIQUE, type TEXT, value TEXT, extend TEXT DEFAULT '')");
$db->execute("INSERT INTO config (name,type,value) VALUES ('version','string','1.0.9'),('options','checkbox',''),('zero','selects','0')");
mkdir($app->getConfigPath());
$site = $app->getConfigPath() . 'site.php';
$total = 0;
$expect = function ($ok, $name) use (&$total) {
    if (!$ok) {
        throw new RuntimeException($name);
    }
    $total++;
};
AdminAuth::$rights = ['ajax/wipecache'];
$expect(Config::refreshFile() === false && !is_file($site), '清缓存权限不能直接编辑发布');
Config::advanceVersion();
$contents = require $site;
$expect($contents['version'] === '1.0.10', '版本递增');
$expect($contents['options'] === [] && $contents['zero'] === ['0'], '空数组与零值');
Config::advanceVersion();
$expect((require $site)['version'] === '1.0.11', '再次更新');
$before = $db->name('config')->order('id')->select()->toArray();
AdminAuth::$allow = false;
foreach ([
    function () { Config::advanceVersion(); },
    function () { Config::changeAndPublish(function () { Config::create(['name' => 'new', 'type' => 'string', 'value' => 'a']); }); },
    function () { Config::changeAndPublish(function ($rows) { $rows[1]->save(['value' => 'changed']); }); },
    function () { Config::changeAndPublish(function ($rows) { $rows[1]->delete(); }); },
] as $operation) {
    $failed = false;
    try {
        $operation();
    } catch (RuntimeException $e) {
        $failed = strpos($e->getMessage(), '发布配置文件失败') !== false;
    }
    $expect($failed, '操作权限不足时必须拒绝发布');
    $expect($before === $db->name('config')->order('id')->select()->toArray(), '拒绝后数据库不变');
    $expect((require $site)['version'] === '1.0.11', '文件不变');
}
AdminAuth::$allow = true;
AdminAuth::$rights = ['general.config/edit'];
Config::changeAndPublish(function ($rows) {
    $rows[1]->delete();
    $rows[2]->save(['value' => '0,1']);
    Config::create(['name' => 'added', 'type' => 'string', 'value' => 'ok']);
});
$contents = require $site;
$expect(!isset($contents['options']) && $contents['zero'] === ['0','1'] && $contents['added'] === 'ok', '增删改同步');
// SQLite 延迟外键约束在提交时失败，此时配置已发布，必须在回滚后重新生成。
$db->execute('PRAGMA foreign_keys=ON');
$db->execute('CREATE TABLE commit_check (ref INTEGER REFERENCES config(id) DEFERRABLE INITIALLY DEFERRED)');
$commitFailed = false;
try {
    Config::changeAndPublish(function ($rows) use ($db) {
        $rows[0]->save(['value' => '9.9.9']);
        $db->execute('INSERT INTO commit_check VALUES (9999)');
    });
} catch (\Throwable $e) {
    $commitFailed = stripos($e->getMessage(), 'foreign key constraint failed') !== false;
}
$expect($commitFailed, '触发提交期外键拒绝');
$expect($db->name('config')->where('id', 1)->value('value') === '1.0.11' && !$db->name('commit_check')->count(), '提交失败回滚配置与关联记录');
$expect((require $site) === $contents, '提交异常后按回滚状态重新发布配置');
$driver = new \think\cache\driver\File($app);
$expect($driver->set('sample', 'cached') && $driver->get('sample') === 'cached', '真实文件驱动');
RuntimeCache::clear(true, false);
$expect(!$driver->has('sample'), '清理真实文件缓存');
$compiled = [];
foreach (['admin', 'tenant', 'api', 'index'] as $module) {
    $dir = $app->getRuntimePath() . $module . DIRECTORY_SEPARATOR . 'temp' . DIRECTORY_SEPARATOR;
    $template = new \think\Template(['cache_path' => $dir]);
    ob_start();
    try {
        $template->display('sample-{$module}', ['module' => $module]);
        $output = ob_get_contents();
    } finally {
        ob_end_clean();
    }
    $files = glob($dir . '*.php');
    $expect($output === 'sample-' . $module && count($files) === 1, $module . ' 真实模板编译');
    $compiled[] = $files[0];
}
RuntimeCache::clear(false, true);
$expect(!array_filter($compiled, 'is_file'), '四个应用真实模板清理');
foreach ([['type' => 'redis'], ['type' => 'file', 'path' => $runtime . '/session']] as $store) {
    $app->config->set(['default' => 'custom', 'stores' => ['custom' => $store]], 'cache');
    $refused = false;
    try {
        RuntimeCache::clear(true, true);
    } catch (RuntimeException $e) {
        $refused = true;
    }
    $expect($refused, '禁止全局清理共享或自定义缓存');
}
foreach (['admin', 'tenant'] as $appName) {
    $template = file_get_contents($root . '/app/' . $appName . '/view/common/meta.html');
    $expect(substr_count($template, '.css?v={$site.version|htmlentities}') === 2, '样式和皮肤使用视图版本');
}
$app->env->set('app_debug', true);
$app->config->set(['type' => 'file', 'name' => 'FA_TEST', 'path' => $runtime . '/session/'], 'session');
$app->session->init();
$call = function ($action, array $post, $valid = true) use ($app) {
    $request = new \app\Request();
    $request->withSession($app->session)->withServer(['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])
        ->withHeader(['x-requested-with' => 'XMLHttpRequest']);
    $key = $action === 'del' ? '__token_config_delete__' : '__token__';
    if ($valid) {
        $post[$key] = $request->buildToken($key);
    }
    $request->withPost($post);
    $app->instance('request', $request);
    $class = new \ReflectionClass(\app\admin\controller\general\Config::class);
    $controller = $class->newInstanceWithoutConstructor();
    foreach (['request' => $request, 'app' => $app, 'model' => new Config()] as $name => $value) {
        $property = $class->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }
    try {
        $controller->$action();
    } catch (\think\exception\HttpResponseException $e) {
        return $e->getResponse()->getData()['code'];
    }
    return null;
};
$expect($call('edit', ['row' => ['zero' => '']]) === 1 && (require $site)['zero'] === [], '控制器清空多选');
$expect($call('edit', ['row' => ['zero' => ['0', '2']]]) === 1 && (require $site)['zero'] === ['0', '2'], '多选保留零');
$expect($call('del', ['name' => 'version']) === 0 && isset((require $site)['version']), '保留系统项');
$db->execute("INSERT INTO config (id,name,type,value) VALUES (19,'item19','string','old')");
AdminAuth::$rights = ['general.config/add'];
$expect($call('edit', ['row' => ['zero' => '9']]) === 0 && (require $site)['zero'] === ['0','2'], '仅新增权限不能覆盖已有配置');
$expect($call('add', ['row' => ['name' => 'added20', 'type' => 'string', 'value' => 'new']]) === 1 && (require $site)['added20'] === 'new', '新增配置');
$expect($call('del', ['name' => 'added20']) === 0 && isset((require $site)['added20']), '仅新增权限无法删除');
AdminAuth::$rights = ['general.config/del'];
$expect($call('del', ['name' => 'added20'], false) === 0 && isset((require $site)['added20']), '删除要求独立令牌');
$expect($call('del', ['name' => 'added20']) === 1 && !isset((require $site)['added20']), '删除配置');
$app->env->set('app_debug', false);
$app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => '']]], 'cache');
$wipe = static function ($type) use ($app) {
    $key = '__token_wipecache_' . bin2hex(random_bytes(16)) . '__';
    $app->session->set('wipecache_token_name', $key);
    $request = (new \app\Request())->withSession($app->session)
        ->withServer(['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])
        ->withHeader(['x-requested-with' => 'XMLHttpRequest']);
    $request->withPost(['type' => $type, $key => $request->buildToken($key)]);
    $app->instance('request', $request);
    $reflection = new \ReflectionClass(\app\admin\controller\Ajax::class);
    $controller = $reflection->newInstanceWithoutConstructor();
    foreach (['request' => $request, 'app' => $app, 'auth' => AdminAuth::instance()] as $name => $value) {
        $property = $reflection->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }
    try {
        $controller->wipecache();
    } catch (\think\exception\HttpResponseException $e) {
        return $e->getResponse()->getData()['code'];
    }
    return null;
};
AdminAuth::$rights = ['general.config/edit'];
$expect($wipe('browser') === 0 && (require $site)['version'] === '1.0.11', '编辑权限不能代替清缓存权限');
AdminAuth::$rights = ['ajax/wipecache'];
$expect($wipe('browser') === 1 && (require $site)['version'] === '1.0.12', '生产环境仅清缓存权限可更新浏览器版本');
$expect($wipe('all') === 1 && (require $site)['version'] === '1.0.13'
    && ($GLOBALS['wipecache_test_service_refresh'] ?? 0) === 1, '生产环境一键清缓存只执行一次插件刷新及版本更新');
$expect($call('edit', ['row' => ['version' => '8.8.8']]) === 0
    && $db->name('config')->where('id', 1)->value('value') === '1.0.13', '清缓存权限不能任意编辑版本');
echo "PASS: $total\n";
