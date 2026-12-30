<?php
/**
 * 使用真实 AdminAuth/AuthService 与内存 SQLite 验证独立 ajax/wipecache 权限语义。
 * 不连接真实数据库、不加载实际 .env。
 * TP6: E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/admin-wipecache/auth-check.php
 * TP8: E:\phpstudy_pro\Extensions\php\php8.0.2nts\php.exe -d extension=php_pdo_sqlite.dll -d extension=php_sqlite3.dll tests/admin-wipecache/auth-check.php
 */
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require_once $root . '/vendor/topthink/framework/src/helper.php';

$runtime = __DIR__ . '/runtime-auth-' . getmypid() . '-' . bin2hex(random_bytes(4));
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
require_once $root . '/app/common.php';

$database = $app->config->get('database');
$database['default'] = 'sqlite';
$database['connections'] = [
    'sqlite' => [
        'type'          => 'sqlite',
        'database'      => ':memory:',
        'prefix'        => 'im_',
        'charset'       => 'utf8',
        'params'        => [],
        'fields_strict' => false,
        'fields_cache'  => false,
    ],
];
$app->config->set($database, 'database');
$db = $app->db->connect();
$db->execute('CREATE TABLE im_auth_group (id INTEGER PRIMARY KEY, pid INTEGER NOT NULL DEFAULT 0, name TEXT, rules TEXT, status TEXT)');
$db->execute('CREATE TABLE im_auth_group_access (uid INTEGER, group_id INTEGER)');
$db->execute('CREATE TABLE im_auth_rule (id INTEGER PRIMARY KEY, pid INTEGER DEFAULT 0, condition TEXT DEFAULT \'\', icon TEXT DEFAULT \'\', name TEXT, title TEXT, ismenu INTEGER DEFAULT 0, status TEXT DEFAULT \'normal\')');
$db->execute("INSERT INTO im_auth_rule (id, name, title, ismenu, status) VALUES (1, 'dashboard/index', 'View', 0, 'normal'), (2, 'ajax/wipecache', 'Wipe cache', 0, 'normal')");
$db->execute("INSERT INTO im_auth_group (id, pid, name, rules, status) VALUES
    (1, 0, 'DefaultRole', '1', 'normal'),
    (2, 0, 'WipeRole', '1,2', 'normal'),
    (3, 0, 'Root', '*', 'normal')");
$db->execute('INSERT INTO im_auth_group_access (uid, group_id) VALUES (10, 1), (11, 2), (12, 3)');

class WipecacheAuthSession extends \think\Session
{
    public $data = [];

    public function __construct()
    {
    }

    public function get($name = '', $default = null)
    {
        if ($name === '') {
            return $this->data;
        }
        return array_key_exists($name, $this->data) ? $this->data[$name] : $default;
    }

    public function set($name, $value)
    {
        $this->data[$name] = $value;
    }

    public function has($name)
    {
        return array_key_exists($name, $this->data);
    }

    public function delete($name)
    {
        unset($this->data[$name]);
    }

    public function all()
    {
        return $this->data;
    }
}

function wipecacheAuthFor(int $uid): \app\admin\library\AdminAuth
{
    $session = new WipecacheAuthSession();
    $session->set('admin.id', $uid);
    $request = new \app\Request();
    $request->withSession($session)
        ->withServer(['REQUEST_METHOD' => 'GET', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])
        ->withPost([])->withGet([])->withHeader([])->withCookie([]);
    \think\Container::getInstance()->instance('session', $session);
    \think\Container::getInstance()->instance('request', $request);
    return \app\admin\library\AdminAuth::instance();
}

$results = [];
$assert = static function ($condition, $name) use (&$results) {
    $results[] = [$name, (bool)$condition];
    return (bool)$condition;
};

$defaultRole = wipecacheAuthFor(10);
$assert(!$defaultRole->isSuperAdmin(), '未配置规则普通角色不是超级管理员');
$assert($defaultRole->check('ajax/wipecache') === false, '未配置 ajax/wipecache 规则时普通角色默认拒绝');
$assert($defaultRole->check('dashboard/index') === true, '普通角色其他已有权限不受影响');

$wipeRole = wipecacheAuthFor(11);
$assert($wipeRole->isSuperAdmin() === false, '已配置规则普通角色不是超级管理员');
$assert($wipeRole->check('ajax/wipecache') === true, '已配置 ajax/wipecache 规则并授权后普通角色允许');

$rootRole = wipecacheAuthFor(12);
$assert($rootRole->isSuperAdmin() === true, '超级管理员保留');
$assert($rootRole->check('ajax/wipecache') === true, '超级管理员无需配置独立规则即可通过权限检查');

$failed = 0;
foreach ($results as [$name, $ok]) {
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}
echo sprintf('TOTAL: %d, FAILED: %d', count($results), $failed) . PHP_EOL;
exit($failed > 0 ? 1 : 0);
