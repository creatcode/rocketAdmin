<?php
/**
 * 总后台全局清缓存隔离测试（ThinkPHP 6/8 通用）
 * 使用临时目录及内存替身，不加载实际 .env，不清真实缓存、不写配置、不访问数据库。
 * 运行：
 *   TP6: E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/admin-wipecache/run.php
 *   TP8: E:\phpstudy_pro\Extensions\php\php8.0.2nts\php.exe tests/admin-wipecache/run.php
 */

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
require_once $root . '/app/common.php';

class WipecacheTestSession extends \think\Session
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

class WipecacheFakeCache
{
    public $clearCalls = 0;

    public function clear()
    {
        $this->clearCalls++;
        return true;
    }
}

class WipecacheFakeEvent
{
    public $events = [];

    public function trigger($event, $params = null, $once = false)
    {
        $this->events[] = $event;
        return null;
    }
}

class WipecacheFakeLang
{
    public function get($name, $vars = [], $lang = '')
    {
        return $name;
    }
}

class WipecacheFakeEnv
{
    public $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function get($name = null, $default = null)
    {
        if ($name === null) {
            return $this->data;
        }
        return array_key_exists($name, $this->data) ? $this->data[$name] : $default;
    }
}

class WipecacheFakeAuth
{
    public $superAdmin;
    public $allowed;
    public $checks = [];

    public function __construct($superAdmin, $allowed)
    {
        $this->superAdmin = $superAdmin;
        $this->allowed = $allowed;
    }

    public function isSuperAdmin()
    {
        return $this->superAdmin;
    }

    public function check($name, ...$rest)
    {
        $this->checks[] = $name;
        if ($this->superAdmin) {
            return true;
        }
        return $this->allowed && $name === 'ajax/wipecache';
    }
}

$results = [];
$assert = static function ($condition, $name) use (&$results) {
    $results[] = [$name, (bool)$condition];
    return (bool)$condition;
};

function wipecacheResetGlobals(): void
{
    $GLOBALS['wipecache_test_rmdirs'] = [];
    $GLOBALS['wipecache_test_service_refresh'] = 0;
}

function wipecacheBindDoubles(
    \think\App $app,
    WipecacheTestSession $session,
    WipecacheFakeCache $cache,
    WipecacheFakeEvent $event,
    WipecacheFakeLang $lang,
    WipecacheFakeEnv $env
): void {
    $app->instance('session', $session);
    $app->instance('cache', $cache);
    $app->instance('event', $event);
    $app->instance('lang', $lang);
    $app->instance('env', $env);
}

function wipecacheRequest(
    WipecacheTestSession $session,
    string $rawMethod,
    array $post = [],
    array $get = [],
    array $server = [],
    array $header = []
): \app\Request {
    $request = new \app\Request();
    $request->withSession($session)
        ->withServer(array_merge([
            'REQUEST_METHOD' => $rawMethod,
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'REQUEST_TIME_FLOAT' => microtime(true),
        ], $server))
        ->withPost($post)
        ->withGet($get)
        ->withHeader($header)
        ->withCookie([]);
    return $request;
}

function wipecacheController(string $class, $request, $auth)
{
    $reflection = new \ReflectionClass($class);
    $controller = $reflection->newInstanceWithoutConstructor();
    foreach (['request' => $request, 'auth' => $auth, 'app' => \think\Container::getInstance()] as $name => $value) {
        $property = $reflection->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    }
    return $controller;
}

function wipecacheIssueToken($request, $auth): array
{
    $index = wipecacheController(\app\admin\controller\Index::class, $request, $auth);
    $method = new \ReflectionMethod($index, 'wipecacheConfig');
    $method->setAccessible(true);
    $config = $method->invoke($index);
    return is_array($config) ? $config : [];
}

function wipecacheCall($request, $auth): array
{
    \think\Container::getInstance()->instance('request', $request);
    $ajax = wipecacheController(\app\admin\controller\Ajax::class, $request, $auth);
    try {
        $ajax->wipecache();
        return ['thrown' => false, 'code' => null, 'msg' => '', 'data' => null, 'response' => null];
    } catch (\think\exception\HttpResponseException $e) {
        $response = $e->getResponse();
        $data = $response->getData();
        return [
            'thrown' => true,
            'code' => is_array($data) ? ($data['code'] ?? null) : null,
            'msg' => is_array($data) ? ($data['msg'] ?? '') : '',
            'data' => is_array($data) ? ($data['data'] ?? null) : null,
            'response' => $response,
        ];
    }
}

function wipecacheRunCase(
    \think\App $app,
    WipecacheTestSession $session,
    string $rawMethod,
    array $post,
    array $get,
    $auth,
    array $server = [],
    array $header = []
): array {
    wipecacheResetGlobals();
    $cache = new WipecacheFakeCache();
    $event = new WipecacheFakeEvent();
    $lang = new WipecacheFakeLang();
    $env = new WipecacheFakeEnv(['app_debug' => true]);
    wipecacheBindDoubles($app, $session, $cache, $event, $lang, $env);
    $request = wipecacheRequest($session, $rawMethod, $post, $get, $server, $header);
    $fixtures = ['temp' => [], 'cache' => [], 'keep' => []];
    $base = $app->getRuntimePath();
    foreach (['', 'admin/', 'index/', 'api/', 'tenant/'] as $module) {
        foreach (['temp', 'cache/ab'] as $dir) {
            $folder = $base . $module . $dir;
            if (!is_dir($folder)) {
                mkdir($folder, 0700, true);
            }
            $template = $dir === 'temp';
            $file = $folder . '/' . str_repeat('a', $template ? 32 : 30) . '.php';
            file_put_contents($file, $template ? '<?php /*a:0:{}*/ ?>' : "<?php\n//000000000000\n exit();?>\ndata");
            $fixtures[$template ? 'temp' : 'cache'][] = $file;
            $keep = $folder . '/' . str_repeat('b', $template ? 32 : 30) . '.php';
            file_put_contents($keep, 'business');
            $fixtures['keep'][] = $keep;
        }
    }
    foreach (['session', 'session-locks', 'other/temp'] as $folder) {
        if (!is_dir($base . $folder)) {
            mkdir($base . $folder, 0700, true);
        }
        $keep = $base . $folder . '/' . str_repeat('a', 32) . '.php';
        file_put_contents($keep, '<?php /*a:0:{}*/ ?>');
        $fixtures['keep'][] = $keep;
    }
    $result = wipecacheCall($request, $auth);
    foreach ($fixtures as $kind => $files) {
        $result[$kind] = array_values(array_filter($files, function ($file) {
            return !is_file($file);
        }));
    }
    if ($result['keep'] || $cache->clearCalls || $GLOBALS['wipecache_test_rmdirs']) {
        throw new RuntimeException('误清非缓存文件或调用全局清空');
    }
    $result['service_refresh'] = $GLOBALS['wipecache_test_service_refresh'];
    $result['events'] = $event->events;
    return $result;
}

function wipecacheNoSideEffects(array $result): bool
{
    return $result['temp'] === []
        && $result['cache'] === []
        && $result['service_refresh'] === 0
        && $result['events'] === [];
}

function wipecacheTokenPattern(string $name): bool
{
    return (bool)preg_match('/^__token_wipecache_[a-f0-9]{32}__$/D', $name);
}

function wipecacheTokenValue(string $value): bool
{
    return strlen($value) === 64 && ctype_xdigit($value);
}

// 1. 未配置 ajax/wipecache 规则的普通角色：首页不下发令牌，清缓存拒绝且无副作用
$session = new WipecacheTestSession();
$authDenied = new WipecacheFakeAuth(false, false);
wipecacheResetGlobals();
wipecacheBindDoubles($app, $session, new WipecacheFakeCache(), new WipecacheFakeEvent(), new WipecacheFakeLang(), new WipecacheFakeEnv(['app_debug' => true]));
$deniedConfig = wipecacheIssueToken(wipecacheRequest($session, 'GET'), $authDenied);
$assert($deniedConfig === [], '未配置规则普通角色首页不下发清缓存令牌');
$assert(!$session->has('wipecache_token_name'), '未配置规则普通角色首页不写入令牌名');
$assert(in_array('ajax/wipecache', $authDenied->checks, true), '首页令牌判断查询独立 ajax/wipecache 权限');

// 2. 超级管理员与已配置规则的普通角色：首页生成随机命名令牌并刷新
$session = new WipecacheTestSession();
$authSuper = new WipecacheFakeAuth(true, false);
wipecacheBindDoubles($app, $session, new WipecacheFakeCache(), new WipecacheFakeEvent(), new WipecacheFakeLang(), new WipecacheFakeEnv(['app_debug' => true]));
$config1 = wipecacheIssueToken(wipecacheRequest($session, 'GET'), $authSuper);
$tokenName = $config1['tokenName'] ?? '';
$token1 = $config1['token'] ?? '';
$assert(wipecacheTokenPattern($tokenName), '首页令牌字段名为独立随机命名');
$assert(wipecacheTokenValue($token1), '首页令牌值为安全随机值');
$assert($session->get('wipecache_token_name') === $tokenName, '首页将随机令牌名保存到会话');
$assert($session->get($tokenName) === $token1, '首页将令牌值保存到会话对应字段');
$config2 = wipecacheIssueToken(wipecacheRequest($session, 'GET'), $authSuper);
$assert(($config2['tokenName'] ?? '') === $tokenName, '同一会话复用随机令牌字段名');
$assert(($config2['token'] ?? '') !== $token1 && wipecacheTokenValue($config2['token'] ?? ''), '再次渲染首页刷新令牌值');

$authAllowed = new WipecacheFakeAuth(false, true);
$sessionAllowed = new WipecacheTestSession();
wipecacheBindDoubles($app, $sessionAllowed, new WipecacheFakeCache(), new WipecacheFakeEvent(), new WipecacheFakeLang(), new WipecacheFakeEnv(['app_debug' => true]));
$allowedConfig = wipecacheIssueToken(wipecacheRequest($sessionAllowed, 'GET'), $authAllowed);
$assert(wipecacheTokenPattern($allowedConfig['tokenName'] ?? '') && wipecacheTokenValue($allowedConfig['token'] ?? ''), '已配置规则的普通角色首页下发清缓存令牌');

// 3. GET 请求及伪造 POST（方法覆盖）全部拒绝，且不消耗令牌、无业务副作用
$session = new WipecacheTestSession();
$auth = new WipecacheFakeAuth(true, false);
wipecacheBindDoubles($app, $session, new WipecacheFakeCache(), new WipecacheFakeEvent(), new WipecacheFakeLang(), new WipecacheFakeEnv(['app_debug' => true]));
$issued = wipecacheIssueToken(wipecacheRequest($session, 'GET'), $auth);
$name = $issued['tokenName'];
$value = $issued['token'];
$getResult = wipecacheRunCase($app, $session, 'GET', [], ['type' => 'template', $name => $value], $auth);
$assert($getResult['code'] === 0 && $getResult['msg'] === 'Invalid request', 'GET 请求被拒绝');
$assert(wipecacheNoSideEffects($getResult), 'GET 请求无清缓存副作用');
$assert($session->get($name) === $value, 'GET 请求不消耗清缓存令牌');

$overrideResult = wipecacheRunCase($app, $session, 'GET', ['type' => 'template', $name => $value], [], $auth, ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST']);
$assert($overrideResult['code'] === 0 && $overrideResult['msg'] === 'Invalid request', '原始 GET + 方法覆盖 POST 被拒绝');
$assert(wipecacheNoSideEffects($overrideResult), '原始 GET 方法覆盖无副作用');
$assert($session->get($name) === $value, '原始 GET 方法覆盖不消耗令牌');

$methodOverrideGet = wipecacheRunCase($app, $session, 'POST', ['_method' => 'GET', 'type' => 'template', $name => $value], [], $auth);
$assert($methodOverrideGet['code'] === 0 && $methodOverrideGet['msg'] === 'Invalid request', 'POST 伪造 _method=GET 被拒绝');
$assert(wipecacheNoSideEffects($methodOverrideGet), 'POST 伪造 GET 无副作用');
$assert($session->get($name) === $value, 'POST 伪造 GET 不消耗令牌');

// 4. 普通角色无权限：显式拒绝且不验证/刷新令牌、无业务副作用
$sessionDenied = new WipecacheTestSession();
$deniedName = '__token_wipecache_' . bin2hex(random_bytes(16)) . '__';
$deniedToken = bin2hex(random_bytes(32));
$sessionDenied->set('wipecache_token_name', $deniedName);
$sessionDenied->set($deniedName, $deniedToken);
$noPermResult = wipecacheRunCase($app, $sessionDenied, 'POST', ['type' => 'template', $deniedName => $deniedToken], [], $authDenied);
$assert($noPermResult['code'] === 0 && $noPermResult['msg'] === 'You have no permission', '未配置规则普通角色调用被拒绝');
$assert(wipecacheNoSideEffects($noPermResult), '无权限调用无清缓存副作用');
$assert($sessionDenied->get($deniedName) === $deniedToken, '无权限调用不触碰清缓存令牌');

// 5. 无效令牌（错误值、仅 GET 携带、错误字段）均拒绝并刷新令牌，无业务副作用
$session = new WipecacheTestSession();
$auth = new WipecacheFakeAuth(true, false);
wipecacheBindDoubles($app, $session, new WipecacheFakeCache(), new WipecacheFakeEvent(), new WipecacheFakeLang(), new WipecacheFakeEnv(['app_debug' => true]));
$issued = wipecacheIssueToken(wipecacheRequest($session, 'GET'), $auth);
$name = $issued['tokenName'];
$value = $issued['token'];
$badToken = wipecacheRunCase($app, $session, 'POST', ['type' => 'template', $name => 'invalid-token'], [], $auth);
$assert($badToken['code'] === 0 && $badToken['msg'] === 'Token verification error', '错误令牌被拒绝');
$assert(wipecacheNoSideEffects($badToken), '错误令牌无清缓存副作用');
$refreshed = $session->get($name);
$assert(wipecacheTokenValue((string)$refreshed) && $refreshed !== $value, '错误令牌后刷新为新的随机令牌');
$assert(($badToken['data']['__token__'] ?? null) === $refreshed, '错误令牌响应返回新令牌供前端刷新');

$getOnlyToken = wipecacheRunCase($app, $session, 'POST', ['type' => 'template'], [$name => $refreshed], $auth);
$assert($getOnlyToken['code'] === 0 && $getOnlyToken['msg'] === 'Token verification error', '仅 GET 携带令牌被拒绝');
$assert(wipecacheNoSideEffects($getOnlyToken), '仅 GET 令牌无清缓存副作用');
$refreshed2 = $session->get($name);
$assert(wipecacheTokenValue((string)$refreshed2) && $refreshed2 !== $refreshed, '仅 GET 令牌被拒绝后刷新令牌');

$wrongField = wipecacheRunCase($app, $session, 'POST', ['type' => 'template', '__token__' => $refreshed2], [], $auth);
$assert($wrongField['code'] === 0 && $wrongField['msg'] === 'Token verification error', '令牌字段名不匹配被拒绝');
$assert(wipecacheNoSideEffects($wrongField), '令牌字段名不匹配无清缓存副作用');

// 6. 严格校验 type：缺失、GET 取值、数组、未知值均拒绝且无副作用
$session = new WipecacheTestSession();
$auth = new WipecacheFakeAuth(true, false);
wipecacheBindDoubles($app, $session, new WipecacheFakeCache(), new WipecacheFakeEvent(), new WipecacheFakeLang(), new WipecacheFakeEnv(['app_debug' => true]));
$issued = wipecacheIssueToken(wipecacheRequest($session, 'GET'), $auth);
$name = $issued['tokenName'];
$value = $issued['token'];
$invalidTypes = [
    '缺失' => [['type' => null], [], null],
    'GET 取值' => [['type' => ''], ['type' => 'template'], null],
    '数组' => [['type' => ['template']], [], null],
    '未知值' => [['type' => 'evil'], [], null],
    '大小写' => [['type' => 'ALL'], [], null],
];
foreach ($invalidTypes as $label => $case) {
    $post = $case[0];
    if (array_key_exists('type', $post) && $post['type'] === null) {
        unset($post['type']);
    }
    $post[$name] = $value;
    $res = wipecacheRunCase($app, $session, 'POST', $post, $case[1], $auth);
    $assert($res['code'] === 0 && $res['msg'] === 'Invalid parameters', '非法 type（' . $label . '）被拒绝');
    $assert(wipecacheNoSideEffects($res), '非法 type（' . $label . '）无清缓存副作用');
    $value = $session->get($name);
    $assert(wipecacheTokenValue((string)$value), '非法 type（' . $label . '）后令牌已刷新');
}

// 7. 各类型只清理对应缓存，检查所有五个运行目录。
$expected = [
    'template' => ['temp' => 5, 'cache' => 0, 'service' => 0],
    'content' => ['temp' => 0, 'cache' => 5, 'service' => 0],
    'addons' => ['temp' => 0, 'cache' => 0, 'service' => 1],
    'browser' => ['temp' => 0, 'cache' => 0, 'service' => 0],
    'all' => ['temp' => 5, 'cache' => 5, 'service' => 1],
];
foreach ($expected as $type => $counts) {
    $session = new WipecacheTestSession();
    $auth = new WipecacheFakeAuth(true, false);
    wipecacheBindDoubles($app, $session, new WipecacheFakeCache(), new WipecacheFakeEvent(), new WipecacheFakeLang(), new WipecacheFakeEnv(['app_debug' => true]));
    $issued = wipecacheIssueToken(wipecacheRequest($session, 'GET'), $auth);
    $name = $issued['tokenName'];
    $oldToken = $issued['token'];
    $res = wipecacheRunCase($app, $session, 'POST', ['type' => $type, $name => $oldToken], [], $auth);
    $assert($res['code'] === 1, '授权正常 type=' . $type . ' 成功');
    $assert(count($res['temp']) === $counts['temp'] && count($res['cache']) === $counts['cache'] && $res['service_refresh'] === $counts['service'], '授权正常 type=' . $type . ' 保持原分支调用');
    if ($counts['temp'] > 0) {
        $assert($res['temp'][0] === $app->getRuntimePath() . 'temp/' . str_repeat('a', 32) . '.php', 'type=' . $type . ' 仅清理隔离运行时 temp');
    }
    $assert($res['events'] === ['wipecache_after'], '授权正常 type=' . $type . ' 触发 wipecache_after');
    $newToken = $session->get($name);
    $assert(wipecacheTokenValue((string)$newToken) && $newToken !== $oldToken, '授权正常 type=' . $type . ' 刷新令牌');
}

// 8. 连续调用：旧令牌不可重放，刷新后的新令牌可继续成功
$session = new WipecacheTestSession();
$auth = new WipecacheFakeAuth(false, true);
wipecacheBindDoubles($app, $session, new WipecacheFakeCache(), new WipecacheFakeEvent(), new WipecacheFakeLang(), new WipecacheFakeEnv(['app_debug' => true]));
$issued = wipecacheIssueToken(wipecacheRequest($session, 'GET'), $auth);
$name = $issued['tokenName'];
$token = $issued['token'];
$first = wipecacheRunCase($app, $session, 'POST', ['type' => 'template', $name => $token], [], $auth);
$assert($first['code'] === 1, '连续刷新：首次授权成功');
$newToken = $session->get($name);
$assert($newToken !== $token, '连续刷新：成功后令牌更新');
$replay = wipecacheRunCase($app, $session, 'POST', ['type' => 'template', $name => $token], [], $auth);
$assert($replay['code'] === 0 && $replay['msg'] === 'Token verification error', '连续刷新：旧令牌重放被拒绝');
$tokenAfterReplay = $session->get($name);
$second = wipecacheRunCase($app, $session, 'POST', ['type' => 'template', $name => $tokenAfterReplay], [], $auth);
$assert($second['code'] === 1 && $session->get($name) !== $tokenAfterReplay, '连续刷新：使用最新令牌再次成功并继续刷新');

// 9. 超级管理员无需配置规则即可调用；Ajax 全动作豁免保留；无公开令牌动作
$session = new WipecacheTestSession();
$auth = new WipecacheFakeAuth(true, false);
wipecacheBindDoubles($app, $session, new WipecacheFakeCache(), new WipecacheFakeEvent(), new WipecacheFakeLang(), new WipecacheFakeEnv(['app_debug' => true]));
$issued = wipecacheIssueToken(wipecacheRequest($session, 'GET'), $auth);
$superResult = wipecacheRunCase($app, $session, 'POST', ['type' => 'template', $issued['tokenName'] => $issued['token']], [], $auth);
$assert($superResult['code'] === 1, '超级管理员无配置规则仍可清缓存');

$ajaxReflection = new \ReflectionClass(\app\admin\controller\Ajax::class);
$noNeedRight = $ajaxReflection->getProperty('noNeedRight');
$noNeedRight->setAccessible(true);
$assert($noNeedRight->getValue($ajaxReflection->newInstanceWithoutConstructor()) === ['*'], 'Ajax 全动作豁免保持不变');
foreach (['lang', 'upload', 'weigh', 'wipecache', 'category', 'area', 'icon'] as $action) {
    $assert($ajaxReflection->hasMethod($action) && $ajaxReflection->getMethod($action)->isPublic(), 'Ajax 原动作保留：' . $action);
}
foreach (['Ajax', 'Index'] as $classShort) {
    $class = '\\app\\admin\\controller\\' . $classShort;
    $ref = new \ReflectionClass($class);
    foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->getDeclaringClass()->getName() === $class || strpos($method->getName(), 'token') !== false) {
            $assert(stripos($method->getName(), 'token') === false, $classShort . ' 无公开令牌动作：' . $method->getName());
        }
    }
    foreach (['buildCsrfToken', 'token', 'tokenNamed', 'tokenAny'] as $protectedTokenMethod) {
        if ($ref->hasMethod($protectedTokenMethod)) {
            $assert(!$ref->getMethod($protectedTokenMethod)->isPublic(), $classShort . ' 令牌方法保持受保护：' . $protectedTokenMethod);
        }
    }
}
$assert(!(new \ReflectionClass(\app\admin\controller\Ajax::class))->getMethod('requireWipecachePermission')->isPublic(), '清缓存权限校验方法保持受保护');
$assert(!(new \ReflectionClass(\app\admin\controller\Ajax::class))->getMethod('verifyWipecacheToken')->isPublic(), '清缓存令牌校验方法保持受保护');
$assert(!(new \ReflectionClass(\app\admin\controller\Index::class))->getMethod('wipecacheConfig')->isPublic(), '首页令牌配置方法保持受保护');

// 10. 桌面与移动菜单均使用同一权限条件包裹
$header = (string)file_get_contents($root . '/app/admin/view/common/header.html');
$condition = '{if condition="$auth->isSuperAdmin() || $auth->check(\'ajax/wipecache\')"}';
$conditionCount = substr_count($header, $condition);
$assert($conditionCount === 2, '桌面与移动菜单均使用同一清缓存权限条件');
$firstCond = strpos($header, $condition);
$desktopPos = strpos($header, 'dropdown-menu wipecache');
$secondCond = $firstCond === false ? false : strpos($header, $condition, $firstCond + strlen($condition));
$mobilePos = strpos($header, 'class="wipecache"');
$assert($firstCond !== false && $desktopPos !== false && $firstCond < $desktopPos, '桌面清缓存菜单位于权限条件内');
$assert($secondCond !== false && $mobilePos !== false && $secondCond < $mobilePos, '移动清缓存菜单位于权限条件内');
$desktopClose = strpos($header, '{/if}', $desktopPos);
$mobileClose = strpos($header, '{/if}', $mobilePos);
$assert($desktopClose !== false && $desktopClose > $desktopPos && ($secondCond === false || $desktopClose < $secondCond), '桌面清缓存权限条件正确闭合');
$assert($mobileClose !== false && $mobileClose > $mobilePos, '移动清缓存权限条件正确闭合');

// 11. X-CSRF-TOKEN 请求头回归：仅按 POST 体命名字段与会话值安全比较，请求头不得绕过或覆盖
$session = new WipecacheTestSession();
$auth = new WipecacheFakeAuth(true, false);
wipecacheBindDoubles($app, $session, new WipecacheFakeCache(), new WipecacheFakeEvent(), new WipecacheFakeLang(), new WipecacheFakeEnv(['app_debug' => true]));
$issued = wipecacheIssueToken(wipecacheRequest($session, 'GET'), $auth);
$name = $issued['tokenName'];
$value = $issued['token'];

$headerOnly = wipecacheRunCase($app, $session, 'POST', ['type' => 'template'], [], $auth, [], ['X-CSRF-TOKEN' => $value]);
$assert($headerOnly['code'] === 0 && $headerOnly['msg'] === 'Token verification error', '仅请求头正确但 POST 体缺失令牌被拒绝');
$assert(wipecacheNoSideEffects($headerOnly), '仅请求头正确被拒绝无清缓存副作用');
$refreshed = $session->get($name);
$assert(wipecacheTokenValue((string)$refreshed) && $refreshed !== $value, '仅请求头正确被拒绝后刷新令牌');
$assert(($headerOnly['data']['__token__'] ?? null) === $refreshed, '仅请求头正确被拒绝响应返回新令牌');

$wrongBodyHeader = wipecacheRunCase($app, $session, 'POST', ['type' => 'template', $name => 'invalid-token'], [], $auth, [], ['X-CSRF-TOKEN' => $refreshed]);
$assert($wrongBodyHeader['code'] === 0 && $wrongBodyHeader['msg'] === 'Token verification error', '错误体+正确请求头被拒绝');
$assert(wipecacheNoSideEffects($wrongBodyHeader), '错误体+正确请求头无清缓存副作用');
$refreshed2 = $session->get($name);
$assert(wipecacheTokenValue((string)$refreshed2) && $refreshed2 !== $refreshed, '错误体+正确请求头后刷新令牌');

$arrayBodyHeader = wipecacheRunCase($app, $session, 'POST', ['type' => 'template', $name => [$refreshed2]], [], $auth, [], ['X-CSRF-TOKEN' => $refreshed2]);
$assert($arrayBodyHeader['code'] === 0 && $arrayBodyHeader['msg'] === 'Token verification error', '数组体+正确请求头被拒绝');
$assert(wipecacheNoSideEffects($arrayBodyHeader), '数组体+正确请求头无清缓存副作用');
$refreshed3 = $session->get($name);
$assert(wipecacheTokenValue((string)$refreshed3) && $refreshed3 !== $refreshed2, '数组体+正确请求头后刷新令牌');

$emptyBodyHeader = wipecacheRunCase($app, $session, 'POST', ['type' => 'template', $name => ''], [], $auth, [], ['X-CSRF-TOKEN' => $refreshed3]);
$assert($emptyBodyHeader['code'] === 0 && $emptyBodyHeader['msg'] === 'Token verification error', '空字符串体+正确请求头被拒绝');
$assert(wipecacheNoSideEffects($emptyBodyHeader), '空字符串体+正确请求头无清缓存副作用');
$refreshed4 = $session->get($name);
$assert(wipecacheTokenValue((string)$refreshed4) && $refreshed4 !== $refreshed3, '空字符串体+正确请求头后刷新令牌');

$getWithHeader = wipecacheRunCase($app, $session, 'GET', [], ['type' => 'template', $name => $refreshed4], $auth, [], ['X-CSRF-TOKEN' => $refreshed4]);
$assert($getWithHeader['code'] === 0 && $getWithHeader['msg'] === 'Invalid request', '仅 GET（携带令牌与正确请求头）被拒绝');
$assert(wipecacheNoSideEffects($getWithHeader), '仅 GET（携带令牌与正确请求头）无清缓存副作用');
$assert($session->get($name) === $refreshed4, '仅 GET（携带令牌与正确请求头）不消耗令牌');

$getTokenPostHeader = wipecacheRunCase($app, $session, 'POST', ['type' => 'template'], [$name => $refreshed4], $auth, [], ['X-CSRF-TOKEN' => $refreshed4]);
$assert($getTokenPostHeader['code'] === 0 && $getTokenPostHeader['msg'] === 'Token verification error', 'POST 仅 GET 携带令牌+正确请求头被拒绝');
$assert(wipecacheNoSideEffects($getTokenPostHeader), 'POST 仅 GET 携带令牌+正确请求头无清缓存副作用');
$refreshed5 = $session->get($name);
$assert(wipecacheTokenValue((string)$refreshed5) && $refreshed5 !== $refreshed4, 'POST 仅 GET 携带令牌+正确请求头后刷新令牌');

$validBodyOtherHeader = wipecacheRunCase($app, $session, 'POST', ['type' => 'template', $name => $refreshed5], [], $auth, [], ['X-CSRF-TOKEN' => 'unrelated-header-token']);
$assert($validBodyOtherHeader['code'] === 1, '正确体+不相关请求头成功');
$assert(count($validBodyOtherHeader['temp']) === 5 && $validBodyOtherHeader['events'] === ['wipecache_after'], '正确体+不相关请求头保持原业务分支');
$refreshed6 = $session->get($name);
$assert(wipecacheTokenValue((string)$refreshed6) && $refreshed6 !== $refreshed5, '正确体+不相关请求头成功后刷新令牌');

$replayWithOldHeader = wipecacheRunCase($app, $session, 'POST', ['type' => 'template', $name => $refreshed5], [], $auth, [], ['X-CSRF-TOKEN' => $refreshed5]);
$assert($replayWithOldHeader['code'] === 0 && $replayWithOldHeader['msg'] === 'Token verification error', '成功后旧令牌即使配合旧请求头仍不可重放');
$assert(wipecacheNoSideEffects($replayWithOldHeader), '旧令牌重放无清缓存副作用');
$refreshed7 = $session->get($name);
$assert(wipecacheTokenValue((string)$refreshed7) && $refreshed7 !== $refreshed6, '旧令牌重放后继续刷新令牌');

$nextWithNewToken = wipecacheRunCase($app, $session, 'POST', ['type' => 'template', $name => $refreshed7], [], $auth, [], ['X-CSRF-TOKEN' => 'unrelated-header-token']);
$assert($nextWithNewToken['code'] === 1, '刷新后的新令牌可继续成功');
$assert(count($nextWithNewToken['temp']) === 5, '刷新后的新令牌保持原业务分支');

$failed = 0;
foreach ($results as [$name, $ok]) {
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}
echo sprintf('TOTAL: %d, FAILED: %d', count($results), $failed) . PHP_EOL;
exit($failed > 0 ? 1 : 0);
