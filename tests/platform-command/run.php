<?php
/**
 * 在线命令隔离测试（内存 SQLite，执行菜单删除和受控失败用例，不连接业务库）
 * 运行：
 *   TP6: E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/platform-command/run.php
 *   TP8: E:\phpstudy_pro\Extensions\php\php8.0.2nts\php.exe tests/platform-command/run.php
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$runtime = __DIR__ . '/runtime-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!mkdir($runtime, 0777, true) && !is_dir($runtime)) {
    fwrite(STDERR, "Failed to create runtime directory\n");
    exit(1);
}
register_shutdown_function(function () use ($runtime) {
    if (!is_dir($runtime)) {
        return;
    }
    $items = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($runtime, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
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

ob_start();

$app = new \think\App($runtime);
$app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $runtime . '/cache/']]], 'cache');
$app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $runtime . '/log/']]], 'log');
$app->initialize();
$app->debug(true);
// 覆盖框架异常处理器，确保测试异常以非零状态退出
set_exception_handler(function ($e) {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    exit(1);
});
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
$db->execute('DROP TABLE IF EXISTS im_command');
$db->execute('CREATE TABLE im_command (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    admin_id INTEGER NOT NULL DEFAULT 0,
    type TEXT,
    params TEXT,
    command TEXT,
    executetime INTEGER DEFAULT 0,
    content TEXT,
    createtime INTEGER DEFAULT 0,
    updatetime INTEGER DEFAULT 0,
    status TEXT DEFAULT \'normal\'
)');
$db->execute("ATTACH DATABASE ':memory:' AS information_schema");
$db->execute('CREATE TABLE information_schema.columns (TABLE_SCHEMA TEXT, table_name TEXT, COLUMN_NAME TEXT, ORDINAL_POSITION INTEGER)');
$schemaName = (string)\think\facade\Db::connect()->getConfig('database');
$db->execute("INSERT INTO information_schema.columns (TABLE_SCHEMA, table_name, COLUMN_NAME, ORDINAL_POSITION) VALUES (?, 'im_command', 'id', 1)", [$schemaName]);
$db->execute("INSERT INTO information_schema.columns (TABLE_SCHEMA, table_name, COLUMN_NAME, ORDINAL_POSITION) VALUES (?, 'im_command', 'type', 2)", [$schemaName]);
// 为 SQLite 注册 FIELD 兼容函数，支撑下拉初始化传值的 MySQL FIELD 排序路径
$db->getPdo()->sqliteCreateFunction('field', function (...$args) {
    $value = array_shift($args);
    foreach ($args as $index => $candidate) {
        if ((string)$candidate === (string)$value) {
            return $index + 1;
        }
    }
    return 0;
});

class TestHalt extends \Exception
{
    public $kind;
    public $data;
    public $header;

    public function __construct($kind, $msg, $data = null, array $header = [])
    {
        parent::__construct((string)$msg);
        $this->kind = $kind;
        $this->data = $data;
        $this->header = $header;
    }
}

class TestSession extends \think\Session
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

class TestAuth
{
    public $id = 17;
    public $rules = [];

    /** 模拟当前管理员可管理的子账号范围。 */
    public function getChildrenAdminIds($withself = false)
    {
        return $withself ? [17, 18] : [18];
    }
    public $super = false;
    public $checkCalls = [];

    public function __construct(array $rules = [], $super = false)
    {
        $this->rules = array_map('strtolower', $rules);
        $this->super = (bool)$super;
    }

    public function check($name, $uid = '', $relation = 'or', $mode = 'url')
    {
        $this->checkCalls[] = $name;
        if ($this->super) {
            return true;
        }
        $names = is_array($name) ? $name : (strpos((string)$name, ',') !== false ? explode(',', (string)$name) : [$name]);
        $names = array_map('strtolower', $names);
        return (bool)array_intersect($names, $this->rules);
    }

    public function isSuperAdmin()
    {
        return $this->super;
    }
}

class TestView extends \think\View
{
    public $assigned = [];

    public function __construct()
    {
    }

    public function assign($name, $value = null)
    {
        $this->assigned[$name] = $value;
        return $this;
    }

    public function fetch($template = '', $vars = []): string
    {
        return '';
    }
}

class TestCommandController extends \app\admin\controller\Command
{
    public $captured = [];
    public $fakeResult = 'simulated-result';
    public $useRealExecute = false;

    public function initialize()
    {
    }

    public function setModel($model)
    {
        $this->model = $model;
    }

    public function setAuth($auth)
    {
        $this->auth = $auth;
    }

    public function setView($view)
    {
        $this->view = $view;
    }

    public function setRequest($request)
    {
        $this->request = $request;
    }

    public function setApp($app)
    {
        $this->app = $app;
    }

    public function exposeCommandPostParams()
    {
        return $this->commandPostParams();
    }

    public function callDoexecute($commandtype, $argv)
    {
        return parent::doexecute($commandtype, $argv);
    }

    protected function doexecute($commandtype, $argv)
    {
        if ($this->useRealExecute) {
            return parent::doexecute($commandtype, $argv);
        }
        $this->captured[] = [
            'type'   => $commandtype,
            'argv'   => $argv,
            'params' => $this->commandPostParams(),
        ];
        return $this->fakeResult;
    }

    protected function error($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new TestHalt(0, (string)$msg, $data, $header);
    }

    protected function success($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new TestHalt(1, (string)$msg, $data, $header);
    }
}

$results = ['pass' => 0, 'fail' => 0, 'messages' => []];

function check($condition, $label)
{
    global $results;
    if ($condition) {
        $results['pass']++;
    } else {
        $results['fail']++;
        $results['messages'][] = "FAIL: {$label}";
    }
}

function makeRequest($session, array $post = [], array $get = [], $method = 'POST', array $server = [])
{
    $request = new \app\Request();
    $server = array_merge(['REQUEST_METHOD' => $method, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], $server);
    $request->withSession($session)
        ->withServer($server)
        ->withHeader([])
        ->withCookie([])
        ->withGet($get)
        ->withPost($post);
    // 模拟真实 $_REQUEST（GET+POST 合并），供 request() 读取
    $requestVar = new \ReflectionProperty(\think\Request::class, 'request');
    $requestVar->setAccessible(true);
    $requestVar->setValue($request, array_merge($get, $post));
    $request->setMethod($method);
    \think\Container::getInstance()->instance('request', $request);
    return $request;
}

function makeFormRequest(array $post)
{
    $session = new TestSession();
    $token = 'form-' . bin2hex(random_bytes(8));
    $session->set('__token__', $token);
    $post['__token__'] = $token;
    return makeRequest($session, $post);
}

function makeController($app, $request, $auth, $useRealExecute = false, $view = null)
{
    $controller = new TestCommandController($app);
    $controller->setRequest($request);
    $controller->setApp($app);
    $controller->setModel(new \app\admin\model\Command());
    $controller->setAuth($auth);
    $controller->setView($view ?: new TestView());
    $controller->useRealExecute = $useRealExecute;
    return $controller;
}

function invokeController($controller, $method, ...$args)
{
    try {
        $value = $controller->$method(...$args);
        return ['kind' => 'return', 'msg' => '', 'data' => null, 'value' => $value, 'controller' => $controller];
    } catch (TestHalt $e) {
        return ['kind' => $e->kind, 'msg' => $e->getMessage(), 'data' => $e->data, 'value' => null, 'controller' => $controller];
    }
}

function expectError($result, $expectedMsg, $label)
{
    check(
        $result['kind'] === 0 && $result['msg'] === $expectedMsg,
        $label . ' [kind=' . var_export($result['kind'], true) . ', msg=' . $result['msg'] . ', expected=' . $expectedMsg . ']'
    );
}

function expectSuccess($result, $label)
{
    check($result['kind'] === 1, $label . ' [kind=' . var_export($result['kind'], true) . ', msg=' . $result['msg'] . ']');
}

function jsonData($response)
{
    if (is_object($response) && method_exists($response, 'getData')) {
        return $response->getData();
    }
    return $response;
}

function seedCommand($db, array $row)
{
    $db->name('command')->insert(array_merge([
        'type'        => 'min',
        'params'      => '{}',
        'command'     => '',
        'executetime' => 0,
        'content'     => '',
        'createtime'  => 0,
        'updatetime'  => 0,
        'status'      => 'successed',
    ], $row));
    return (int)$db->name('command')->getLastInsID();
}

function resetCommands($db)
{
    $db->execute('DELETE FROM im_command');
}

$indexToken = \app\admin\controller\Command::INDEX_TOKEN;
$formToken = '__token__';

// 1. 列表令牌：非Ajax渲染由 index 生成、独立存储、刷新后旧令牌失效
$renderIndexToken = function ($session) use ($app) {
    // 模拟浏览器打开列表页：GET 且不携带 Ajax 标头
    $request = makeRequest($session, [], [], 'GET', ['HTTP_X_REQUESTED_WITH' => '']);
    $view = new TestView();
    $controller = makeController($app, $request, new TestAuth([], true), false, $view);
    $result = invokeController($controller, 'index');
    check($result['kind'] === 'return', '列表页非Ajax渲染成功');
    return (string)($view->assigned['indexToken'] ?? '');
};
$session = new TestSession();
$tokenA = $renderIndexToken($session);
check(strlen($tokenA) === 64 && ctype_xdigit($tokenA), '列表令牌为64位十六进制随机值');
check($session->get($indexToken) === $tokenA, '列表令牌写入会话');
$tokenB = $renderIndexToken($session);
check($tokenB !== '' && $tokenB !== $tokenA, '两次渲染生成不同列表令牌');
check($session->get($indexToken) === $tokenB, '最新列表令牌覆盖会话');
check(!(new \ReflectionClass(\app\admin\controller\Command::class))->hasMethod('token_field'), '控制器不再暴露 token_field 可路由动作');
check(!(new \ReflectionClass(\app\admin\controller\tenant\Shop::class))->hasMethod('token_field'), '租户控制器不再暴露 token_field 可路由动作');

// 2. 成功重跑：校验独立列表令牌、刷新令牌、历史参数移除旧令牌
resetCommands($db);
$id = seedCommand($db, [
    'params' => json_encode([
        'commandtype' => 'min',
        'module'      => 'all',
        'resource'    => 'js',
        'optimize'    => 'uglify',
        '__token__'   => 'legacy-form-token',
        $indexToken   => 'legacy-index-token',
    ]),
    'command' => 'php think min --module=all --resource=js --optimize=uglify',
]);
$session = new TestSession();
$session->set($indexToken, 'list-token-success');
$request = makeRequest($session, [$indexToken => 'list-token-success']);
$auth = new TestAuth([], true);
$controller = makeController($app, $request, $auth);
$result = invokeController($controller, 'execute', (string)$id);
expectSuccess($result, '有效列表令牌重跑成功');
check(isset($result['data']['result']) && $result['data']['result'] === 'simulated-result', '重跑返回模拟结果');
check(count($controller->captured) === 1, '重跑仅触发一次模拟执行');
check(!isset($controller->captured[0]['params']['__token__']), '重跑参数不包含旧表单令牌');
check(!isset($controller->captured[0]['params'][$indexToken]), '重跑参数不包含旧列表令牌');
check($controller->captured[0]['params']['commandtype'] === 'min', '重跑保留合法命令类型');
check($controller->captured[0]['argv'] === ['--module=all', '--resource=js', '--optimize=uglify'], '重跑生成白名单参数');
$refreshed = $session->get($indexToken);
check($refreshed && $refreshed !== 'list-token-success' && strlen($refreshed) === 64, '重跑成功后刷新列表令牌');

// 3. 旧令牌复用、缺失与错误令牌均拒绝并刷新令牌
$oldTokenResult = invokeController(makeController($app, makeRequest($session, [$indexToken => 'list-token-success']), $auth), 'execute', (string)$id);
expectError($oldTokenResult, __('Token verification error'), '复用旧列表令牌被拒绝');
check(isset($oldTokenResult['data']['__token__']) && $oldTokenResult['data']['__token__'] === $session->get($indexToken), '拒绝后响应携带刷新令牌');
check($oldTokenResult['data']['__token__'] !== 'list-token-success', '拒绝后令牌已刷新');
check(count($oldTokenResult['controller']->captured) === 0, '旧令牌拒绝时不执行命令');

$missingResult = invokeController(makeController($app, makeRequest($session, []), $auth), 'execute', (string)$id);
expectError($missingResult, __('Token verification error'), '缺失列表令牌被拒绝');
check(isset($missingResult['data']['__token__']) && $missingResult['data']['__token__'] === $session->get($indexToken), '缺失令牌拒绝后刷新令牌');
check(count($missingResult['controller']->captured) === 0, '缺失令牌拒绝时不执行命令');

$wrongResult = invokeController(makeController($app, makeRequest($session, [$indexToken => 'wrong-token']), $auth), 'execute', (string)$id);
expectError($wrongResult, __('Token verification error'), '错误列表令牌被拒绝');
check(isset($wrongResult['data']['__token__']) && $wrongResult['data']['__token__'] === $session->get($indexToken), '错误令牌拒绝后刷新令牌');
check(count($wrongResult['controller']->captured) === 0, '错误令牌拒绝时不执行命令');

$getResult = invokeController(makeController($app, makeRequest($session, [], [], 'GET'), $auth), 'execute', (string)$id);
expectError($getResult, __('请求方式不正确'), '非 POST 重跑被拒绝');

// 4. 普通表单令牌与列表令牌隔离
$session = new TestSession();
$session->set($formToken, 'form-token-a');
$session->set($indexToken, 'index-token-isolated');
$request = makeRequest($session, [
    $formToken   => 'form-token-a',
    'commandtype' => 'min',
    'module'      => 'all',
    'resource'    => 'js',
    'optimize'    => 'uglify',
]);
$controller = makeController($app, $request, $auth);
$preview = invokeController($controller, 'command', '');
expectSuccess($preview, '表单令牌生成命令成功');
check(isset($preview['data']['command']) && strpos($preview['data']['command'], 'php think min') === 0, '生成命令文本正确');
check($session->get($formToken) !== 'form-token-a' && strlen($session->get($formToken)) === 64, '表单操作后刷新普通表单令牌');
check($session->get($indexToken) === 'index-token-isolated', '表单刷新不影响列表独立令牌');
check(count($controller->captured) === 0, '仅生成命令不执行');

$listAfterForm = invokeController(makeController($app, makeRequest($session, [$indexToken => 'index-token-isolated']), $auth), 'execute', (string)$id);
expectSuccess($listAfterForm, '表单刷新后列表令牌仍可重跑');
check(!isset($listAfterForm['controller']->captured[0]['params']['__token__']), '重跑参数不包含当前表单令牌');

$wrongForm = new TestSession();
$wrongForm->set($formToken, 'form-token-real');
$wrongForm->set($indexToken, 'index-token-other');
$wrongFormRequest = makeRequest($wrongForm, [
    $formToken    => 'index-token-other',
    $indexToken   => 'index-token-other',
    'commandtype' => 'min',
]);
$wrongFormResult = invokeController(makeController($app, $wrongFormRequest, $auth), 'command', '');
expectError($wrongFormResult, __('Token verification error'), '列表令牌不能替代普通表单令牌');

// 5. 表单执行流程：成功、刷新令牌、复用旧令牌失败、存储参数排除令牌
$session = new TestSession();
$session->set($formToken, 'form-exec-a');
$request = makeRequest($session, [
    $formToken    => 'form-exec-a',
    'commandtype' => 'min',
    'module'      => 'all',
    'resource'    => 'js',
    'optimize'    => 'uglify',
]);
$controller = makeController($app, $request, $auth);
$formExec = invokeController($controller, 'command', 'execute');
expectSuccess($formExec, '表单执行命令成功');
check(isset($formExec['data']['result']) && $formExec['data']['result'] === 'simulated-result', '表单执行返回模拟结果');
check(count($controller->captured) === 1, '表单执行触发一次模拟执行');
check(!isset($controller->captured[0]['params'][$formToken]) && !isset($controller->captured[0]['params'][$indexToken]), '表单执行参数不包含令牌');
check($session->get($formToken) !== 'form-exec-a', '表单执行后刷新表单令牌');
$replayForm = invokeController(makeController($app, makeRequest($session, [
    $formToken    => 'form-exec-a',
    'commandtype' => 'min',
]), $auth), 'command', 'execute');
expectError($replayForm, __('Token verification error'), '表单旧令牌复用被拒绝');

// 6. 权限审核：get_field_list/get_controller_list 拒绝无权限角色，保留命令配置角色
$request = makeRequest(new TestSession(), ['table' => 'im_command']);
$deniedAuth = new TestAuth([]);
$fieldDenied = invokeController(makeController($app, $request, $deniedAuth), 'get_field_list');
expectError($fieldDenied, __('You have no permission'), '无权限角色访问 get_field_list 被拒绝');
check(count($deniedAuth->checkCalls) === 1 && strpos($deniedAuth->checkCalls[0], 'command/get_field_list') !== false, 'get_field_list 显式校验专用权限');
check(strpos($deniedAuth->checkCalls[0], 'command/add') !== false && strpos($deniedAuth->checkCalls[0], 'command/command') !== false, 'get_field_list 保留命令配置权限');

$controllerDeniedAuth = new TestAuth([]);
$controllerDenied = invokeController(makeController($app, makeRequest(new TestSession(), ['q_word' => ['']]), $controllerDeniedAuth), 'get_controller_list');
expectError($controllerDenied, __('You have no permission'), '无权限角色访问 get_controller_list 被拒绝');

$indexOnlyAuth = new TestAuth(['command/index']);
$indexOnly = invokeController(makeController($app, makeRequest(new TestSession(), ['q_word' => ['']]), $indexOnlyAuth), 'get_controller_list');
expectError($indexOnly, __('You have no permission'), '仅有查看权限角色访问控制器列表被拒绝');

$addAuth = new TestAuth(['command/add']);
$addAllowed = invokeController(makeController($app, makeRequest(new TestSession(), [], [], 'GET'), $addAuth), 'get_field_list');
expectError($addAllowed, __('请求方式不正确'), '具备新增权限角色通过 get_field_list 鉴权');

$commandAuth = new TestAuth(['command/command']);
$commandAllowed = invokeController(makeController($app, makeRequest(new TestSession(), [], [], 'GET'), $commandAuth), 'get_controller_list');
expectError($commandAllowed, __('请求方式不正确'), '具备命令生成权限角色通过 get_controller_list 鉴权');

$dedicatedAuth = new TestAuth(['command/get_field_list']);
$dedicatedAllowed = invokeController(makeController($app, makeRequest(new TestSession(), [], [], 'GET'), $dedicatedAuth), 'get_field_list');
expectError($dedicatedAllowed, __('请求方式不正确'), '专用字段列表权限角色通过鉴权');

$fieldAllowed = invokeController(makeController($app, makeRequest(new TestSession(), ['table' => 'im_command']), new TestAuth(['command/add'])), 'get_field_list');
expectSuccess($fieldAllowed, '具备新增权限角色可正常获取字段列表');
check(($fieldAllowed['data']['fieldlist'] ?? []) === ['id', 'type'], '字段列表返回数据表字段');

$listRequest = makeRequest(new TestSession(), ['q_word' => ['command'], 'pageNumber' => 1, 'pageSize' => 100]);
$listController = invokeController(makeController($app, $listRequest, new TestAuth(['command/add'])), 'get_controller_list');
$listData = jsonData($listController['value']);
check(isset($listData['list']) && count($listData['list']) > 0, '合法角色可正常读取控制器列表');
$names = [];
if (isset($listData['list'])) {
    foreach ($listData['list'] as $item) {
        $names[] = $item['name'];
    }
}
check(in_array('Command.php', $names, true), '控制器列表包含合法命令控制器');

// 7. 特殊字符与旧历史：展示/重放排除令牌，非法参数拒绝，旧版本提示
resetCommands($db);
$specialId = seedCommand($db, [
    'type'    => 'min',
    'params'  => json_encode([
        'commandtype' => 'min',
        'module'      => 'all',
        'note'        => '<script>alert("x")</script>',
        '__token__'   => 'hidden-form-token',
        $indexToken   => 'hidden-index-token',
    ], JSON_UNESCAPED_UNICODE),
    'command' => 'php think min --module=all <img src=x onerror=alert(1)>',
    'content' => "</textarea><script>alert(2)</script>",
    'status'  => 'successed',
]);
$view = new TestView();
$detail = invokeController(makeController($app, makeRequest(new TestSession(), [], ['ids' => $specialId], 'GET'), $auth, false, $view), 'detail', (string)$specialId);
check($detail['kind'] === 'return', '详情读取成功');
$assignedRow = $view->assigned['row'] ?? null;
check(is_array($assignedRow) || is_object($assignedRow), '详情传递记录给模板');
if ($assignedRow) {
    $params = $assignedRow['params'];
    check(!isset($params['__token__']) && !isset($params[$indexToken]), '详情参数排除令牌');
    check(($params['note'] ?? '') === '<script>alert("x")</script>', '详情保留特殊字符原始值交由模板转义');
    check($assignedRow['command'] === 'php think min --module=all <img src=x onerror=alert(1)>', '详情保留命令特殊字符交由模板转义');
}

$badSpecial = seedCommand($db, [
    'params' => json_encode([
        'commandtype' => 'min',
        'module'      => 'all',
        'resource'    => 'js',
        'optimize'    => '<script>alert(1)</script>',
    ]),
]);
$session = new TestSession();
$session->set($indexToken, 'list-token-special');
$specialResult = invokeController(makeController($app, makeRequest($session, [$indexToken => 'list-token-special']), $auth), 'execute', (string)$badSpecial);
expectError($specialResult, __('参数 %s 的值不正确', 'optimize'), '特殊字符参数重放被白名单拒绝');
check(count($specialResult['controller']->captured) === 0, '非法特殊字符参数不执行命令');

$oldId = seedCommand($db, ['params' => json_encode(['__token__' => 'very-old-token'])]);
$session = new TestSession();
$session->set($indexToken, 'list-token-old');
$oldResult = invokeController(makeController($app, makeRequest($session, [$indexToken => 'list-token-old']), $auth), 'execute', (string)$oldId);
expectError($oldResult, '不支持1.1.3之前版本的旧命令', '缺少命令类型的旧历史被拒绝');

$brokenId = seedCommand($db, ['params' => 'not-json']);
$session = new TestSession();
$session->set($indexToken, 'list-token-broken');
$brokenResult = invokeController(makeController($app, makeRequest($session, [$indexToken => 'list-token-broken']), $auth), 'execute', (string)$brokenId);
expectError($brokenResult, '不支持1.1.3之前版本的旧命令', '损坏参数旧历史被拒绝');

$oldTokenRow = seedCommand($db, [
    'params' => json_encode([
        'commandtype' => 'min',
        'module'      => 'all',
        'resource'    => 'js',
        'optimize'    => 'uglify',
        '__token__'   => 'old-token-only',
    ]),
]);
$session = new TestSession();
$session->set($indexToken, 'list-token-legacy');
$legacyController = makeController($app, makeRequest($session, [$indexToken => 'list-token-legacy']), $auth);
$legacyResult = invokeController($legacyController, 'execute', (string)$oldTokenRow);
expectSuccess($legacyResult, '含旧令牌的历史命令可按当前列表令牌重跑');
check(!isset($legacyController->captured[0]['params']['__token__']), '旧历史中的令牌不会被复用');

// 8. 列表接口展示历史时也排除令牌
$listRequest = makeRequest(new TestSession(), [], ['page' => 1, 'limit' => 20], 'GET');
$indexController = makeController($app, $listRequest, $auth);
$indexResult = invokeController($indexController, 'index');
$indexData = jsonData($indexResult['value']);
check(isset($indexData['rows']) && count($indexData['rows']) > 0, '列表接口返回历史记录');
$leaked = false;
foreach ($indexData['rows'] ?? [] as $row) {
    $params = (string)$row['params'];
    if (strpos($params, 'legacy-form-token') !== false || strpos($params, 'old-token-only') !== false
        || strpos($params, 'hidden-form-token') !== false || strpos($params, $indexToken) !== false) {
        $leaked = true;
    }
}
check(!$leaked, '列表接口历史参数不暴露令牌');

// 8.2 损坏或截断的历史 JSON 仅返回空参数，不回显原文与残留令牌
$corruptedCases = [
    '截断 JSON' => '{"commandtype":"min","__token__":"corrupted-token-1',
    '标量 JSON' => '"corrupted-token-2"',
    '损坏文本'  => 'not-json corrupted-token-3 <script>alert(9)</script>',
];
$corruptedIds = [];
foreach ($corruptedCases as $label => $corruptedParams) {
    $corruptedIds[$label] = seedCommand($db, [
        'params'  => $corruptedParams,
        'command' => 'php think min --module=all',
        'status'  => 'failured',
    ]);
    $view = new TestView();
    $corruptedDetail = invokeController(makeController($app, makeRequest(new TestSession(), [], ['ids' => $corruptedIds[$label]], 'GET'), $auth, false, $view), 'detail', (string)$corruptedIds[$label]);
    check($corruptedDetail['kind'] === 'return', $label . '仍可查看详情');
    $corruptedRow = $view->assigned['row'] ?? [];
    check(($corruptedRow['params'] ?? null) === [], $label . '详情仅显示空参数');
    check(($corruptedRow['status'] ?? '') === 'failured', $label . '详情保留状态');
    check(strpos(json_encode($corruptedRow, JSON_UNESCAPED_UNICODE), 'corrupted-token') === false, $label . '详情不回显残留令牌');
}
$corruptedList = invokeController(makeController($app, makeRequest(new TestSession(), [], ['page' => 1, 'limit' => 50], 'GET'), $auth), 'index');
$corruptedListData = jsonData($corruptedList['value']);
$corruptedRows = [];
foreach ($corruptedListData['rows'] ?? [] as $row) {
    $corruptedRows[(int)$row['id']] = $row;
}
foreach ($corruptedIds as $label => $corruptedId) {
    $row = $corruptedRows[$corruptedId] ?? null;
    check($row !== null && ($row['params'] === '[]' || $row['params'] === []), $label . '列表仅返回空参数');
    check($row !== null && ($row['status'] ?? '') === 'failured', $label . '列表保留状态');
}
check(strpos(json_encode($corruptedListData, JSON_UNESCAPED_UNICODE), 'corrupted-token') === false, '列表不回显损坏参数中的令牌');
check(strpos(json_encode($corruptedListData, JSON_UNESCAPED_UNICODE), '<script>alert(9)</script>') === false, '列表不回显损坏参数中的脚本内容');

// 8.5 命令历史下拉搜索：合法安全字段可用，params/content 等敏感字段拒绝
$selectOk = invokeController(makeController($app, makeRequest(new TestSession(), [], ['keyField' => 'id', 'showField' => 'type', 'q_word' => ['min']], 'GET'), $auth), 'index');
$selectData = jsonData($selectOk['value']);
check($selectOk['kind'] === 'return' && isset($selectData['list']) && count($selectData['list']) > 0, '下拉搜索合法字段正常返回');
check(isset($selectData['list'][0]['id'], $selectData['list'][0]['type']) && !isset($selectData['list'][0]['params']) && !isset($selectData['list'][0]['content']), '下拉搜索仅输出安全字段');

foreach (['type|command', 'type | command'] as $fields) {
    $query = ['keyField' => 'id', 'showField' => 'type', 'searchField' => [$fields], 'q_word' => ['min']];
    $combined = invokeController(makeController($app, makeRequest(new TestSession(), [], $query, 'GET'), $auth), 'index');
    check($combined['kind'] === 'return' && !empty(jsonData($combined['value'])['list']), '组合搜索返回结果 ' . $fields);
}
$query['searchField'] = ['type | params'];
$unsafe = invokeController(makeController($app, makeRequest(new TestSession(), [], $query, 'GET'), $auth), 'index');
expectError($unsafe, __('Invalid parameters'), '带空格的组合搜索仍拒绝敏感字段');

$keyValueOk = invokeController(makeController($app, makeRequest(new TestSession(), [], ['keyField' => 'id', 'showField' => 'type', 'keyValue' => (string)$specialId], 'GET'), $auth), 'index');
$keyValueData = jsonData($keyValueOk['value']);
check(isset($keyValueData['list'][0]['id']) && (int)$keyValueData['list'][0]['id'] === $specialId, '下拉初始化传值正常返回指定记录');

$leakyFields = ['params', 'content', 'PARAMS', 'type_text'];
foreach ($leakyFields as $field) {
    $denied = invokeController(makeController($app, makeRequest(new TestSession(), [], ['keyField' => 'id', 'showField' => $field], 'GET'), $auth), 'index');
    expectError($denied, __('Invalid parameters'), '下拉字段选择敏感字段 ' . $field . ' 被拒绝');
}

$searchFieldDenied = invokeController(makeController($app, makeRequest(new TestSession(), [], ['keyField' => 'id', 'showField' => 'type', 'searchField' => 'params'], 'GET'), $auth), 'index');
expectError($searchFieldDenied, __('Invalid parameters'), '下拉搜索字段 params 被拒绝');

$customDenied = invokeController(makeController($app, makeRequest(new TestSession(), [], ['keyField' => 'id', 'showField' => 'type', 'custom' => ['params' => 'x']], 'GET'), $auth), 'index');
expectError($customDenied, __('Invalid parameters'), '下拉自定义条件字段 params 被拒绝');

$orderDenied = invokeController(makeController($app, makeRequest(new TestSession(), [], ['keyField' => 'id', 'showField' => 'type', 'orderBy' => [['params', 'DESC']]], 'GET'), $auth), 'index');
expectError($orderDenied, __('Invalid parameters'), '下拉排序字段 params 被拒绝');

// 9. 真实执行保护：仅超管、开发环境、命令注入字符拦截、参数白名单
resetCommands($db);
$nonSuperSession = new TestSession();
$nonSuperSession->set($formToken, 'form-non-super');
$nonSuperRequest = makeRequest($nonSuperSession, [
    $formToken    => 'form-non-super',
    'commandtype' => 'min',
    'module'      => 'all',
    'resource'    => 'js',
    'optimize'    => 'uglify',
]);
$nonSuper = invokeController(makeController($app, $nonSuperRequest, new TestAuth([], false), true), 'command', 'execute');
expectError($nonSuper, '仅允许超级管理员执行命令', '非超管真实执行被拒绝');
check((int)$db->name('command')->count() === 0, '非超管拒绝后未写入执行记录');

$superSession = new TestSession();
$superSession->set($formToken, 'form-super');
$superRequest = makeRequest($superSession, [
    $formToken    => 'form-super',
    'commandtype' => 'min',
    'module'      => 'all',
    'resource'    => 'js',
    'optimize'    => 'uglify',
]);
$shellController = makeController($app, $superRequest, new TestAuth([], true), true);
$shellResult = invokeController($shellController, 'callDoexecute', 'min', ['--module=all;id']);
expectError($shellResult, '不支持的命令参数', '命令注入字符在真实执行前被拦截');
check((int)$db->name('command')->count() === 0, '命令注入拦截后未写入执行记录');

$app->debug(false);
$debugOffSession = new TestSession();
$debugOffSession->set($formToken, 'form-debug-off');
$debugOffRequest = makeRequest($debugOffSession, [
    $formToken    => 'form-debug-off',
    'commandtype' => 'min',
    'module'      => 'all',
    'resource'    => 'js',
    'optimize'    => 'uglify',
]);
$debugOff = invokeController(makeController($app, $debugOffRequest, new TestAuth([], true), true), 'command', 'execute');
expectError($debugOff, '只允许在开发环境下执行命令', '非开发环境真实执行被拒绝');
$app->debug(true);
check((int)$db->name('command')->count() === 0, '非开发环境拒绝后未写入执行记录');

$invalidType = invokeController(makeController($app, makeRequest(new TestSession(), [
    'commandtype' => 'bad',
]), $auth), 'command', '');
expectError($invalidType, __('Token verification error'), '无效令牌在参数校验前被拒绝');

$invalidType = invokeController(makeController($app, makeFormRequest([
    'commandtype' => 'bad',
]), $auth), 'command', '');
expectError($invalidType, __('不支持的命令类型'), '非法命令类型被拒绝');

$invalidMenu = invokeController(makeController($app, makeFormRequest([
    'commandtype'  => 'menu',
    'controllerfile' => '../../evil.php',
]), $auth), 'command', '');
expectError($invalidMenu, '请输入正确的控制器名称', '非法控制器路径被拒绝');

$allController = invokeController(makeController($app, makeFormRequest([
    'commandtype'  => 'menu',
    'allcontroller' => '1',
]), $auth), 'command', 'execute');
expectError($allController, '只允许在命令行执行该命令，执行前请做好菜单规则备份！！！', '全部控制器菜单命令禁止在线执行');

$invalidTable = invokeController(makeController($app, makeFormRequest([
    'commandtype' => 'crud',
    'table'       => 'im_command;drop',
]), $auth), 'command', '');
expectError($invalidTable, __('参数 %s 的值不正确', 'table'), '非法表名在查询前被拒绝');

$paramsController = makeController($app, makeRequest(new TestSession(), [
    $formToken   => 'form-token-a',
    $indexToken  => 'index-token-a',
    'commandtype' => 'min',
    'module'      => 'all',
]), $auth);
$stripped = $paramsController->exposeCommandPostParams();
check(!isset($stripped[$formToken]) && !isset($stripped[$indexToken]) && ($stripped['commandtype'] ?? '') === 'min', '命令参数读取统一移除两类令牌');

// 10. 详情模板真实渲染：特殊字符可见文本一致且安全（普通变量默认过滤单次转义，表达式保留必要转义）
$template = new \think\Template([
    'cache_path' => $runtime . '/tpl/',
    'tpl_cache'  => false,
]);
ob_start();
$template->fetch($root . '/app/admin/view/command/detail.html', ['row' => [
    'id'          => 1,
    'type'        => 'min',
    'type_text'   => '一键压缩打包',
    'params'      => ['note' => '<script>alert("x")</script>'],
    'command'     => 'php think min --module=all <img src=x onerror=alert(1)>',
    'content'     => "</textarea><script>alert(2)</script>",
    'executetime' => 1700000000,
    'status'      => 'successed',
    'status_text' => '成功',
]]);
$detailRendered = ob_get_clean();
check(strpos($detailRendered, '&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;') !== false, '详情参数特殊字符转义后可见文本与原值一致');
check(strpos($detailRendered, 'php think min --module=all &lt;img src=x onerror=alert(1)&gt;') !== false, '详情命令字段转义后可见文本与原值一致');
check(strpos($detailRendered, '&lt;/textarea&gt;&lt;script&gt;alert(2)&lt;/script&gt;') !== false, '详情结果文本域内容安全转义');
check(strpos($detailRendered, '&amp;lt;') === false && strpos($detailRendered, '&amp;quot;') === false && strpos($detailRendered, '&amp;gt;') === false, '详情渲染未叠加二次转义');
check(strpos($detailRendered, '<script>alert') === false && strpos($detailRendered, '<img src=x') === false && strpos($detailRendered, '</textarea><script>') === false, '详情渲染不含未转义活动标签');

// 11. 前端与模板静态安全核验
$js = (string)file_get_contents($root . '/public/assets/js/backend/command.js');
$indexHtml = (string)file_get_contents($root . '/app/admin/view/command/index.html');
$detailHtml = (string)file_get_contents($root . '/app/admin/view/command/detail.html');
$controllerSource = (string)file_get_contents($root . '/app/admin/controller/Command.php');

check(strpos($indexHtml, 'name="__token_command_index__" value="{$indexToken}"') !== false, '列表模板输出固定名称独立随机令牌隐藏域');
check(strpos($indexHtml, 'token_field') === false, '列表模板不再调用控制器静态令牌方法');
check(strpos($js, "var indexTokenName = '__token_command_index__';") !== false, '前端使用独立列表令牌名');
check(strpos($js, "name: 'detail'") !== false, '详情按钮使用 detail 权限名');
check(strpos($js, "classname: 'btn btn-info btn-xs btn-dialog'") !== false, '详情按钮使用独立 dialog 类');
check(strpos($js, "classname: 'btn btn-info btn-xs btn-execute btn-dialog'") === false, '详情按钮不再复用执行类');
check(strpos($js, "name: 'execute'") !== false, '再次执行按钮保留 execute 权限名');
check(strpos($js, "data[indexTokenName] = indexTokenInput.val()") !== false, '再次执行请求携带列表令牌');
check(strpos($js, "getResponseHeader('__token__')") !== false, '前端响应后读取刷新令牌');
check(strpos($js, "input.attr('value', value == null ? '' : String(value))") !== false, '命令列属性值安全写入');
check(strpos($js, "'<input type=\"text\" class=\"form-control\" value=\"' + value") === false, '命令列不再拼接属性值');
check(strpos($js, ".text(message + data.result)") !== false, '结果弹窗按文本安全呈现');
check(strpos($js, 'Layer.alert("<textarea') === false, '结果弹窗不再拼接 HTML');
check(strpos($js, 'var reexecuteBusy = false') !== false, '前端维护页面级忙碌状态');
check(strpos($js, 'if (reexecuteBusy)') !== false && strpos($js, 'reexecuteBusy = true') !== false, '确认回调发送前检查并设置忙碌状态');
check(strpos($js, 'reexecuteBusy = false') !== false, '请求完成或异常后释放忙碌状态');
$reexecuteStart = (int)strpos($js, 'click.commandReexecute');
$reexecuteEnd = (int)strpos($js, 'Table.api.bindevent(table);', $reexecuteStart);
$reexecuteBlock = $reexecuteEnd > $reexecuteStart ? substr($js, $reexecuteStart, $reexecuteEnd - $reexecuteStart) : '';
check($reexecuteBlock !== '' && strpos($reexecuteBlock, "data('executing'") === false, '再次执行不再使用按钮级重复提交标记');
check(strpos($detailHtml, '{$row.type}') !== false && strpos($detailHtml, '{$row.type_text}') !== false, '详情类型字段依赖默认过滤单次转义');
check(strpos($detailHtml, '{$row.command}') !== false && strpos($detailHtml, '{$row.content}') !== false, '详情命令与结果依赖默认过滤单次转义');
check(strpos($detailHtml, '{$row.status_text}') !== false, '详情状态字段依赖默认过滤单次转义');
check(strpos($detailHtml, 'htmlentities(json_encode($item, JSON_UNESCAPED_UNICODE))') !== false, '详情参数表达式保留必要转义');
check(strpos($detailHtml, '|htmlentities}') === false, '详情普通变量不再叠加默认过滤');
check(strpos($controllerSource, 'public static function token_field') === false, '控制器不再声明静态令牌方法');
check(strpos($controllerSource, 'json_encode($this->commandPostParams(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)') !== false, '历史存储参数移除令牌');

// 12. 内置模块拒绝生成、删除及重跑。普通业务表和关联表仍然可用。
$admin = new TestAuth([], true);
foreach (['command', 'tenant_command', 'tenant_category', 'tenant_config', 'tenant_package', 'tenant_shop', 'region_list', 'area', 'user_money_log', 'version'] as $name) {
    foreach (['', 'im_', 'CUSTOM_'] as $prefix) {
        check(\app\admin\library\CrudGuard::isProtected($prefix . $name, $prefix), '保护系统表 ' . $prefix . $name);
    }
}
check(!\app\admin\library\CrudGuard::isProtected('im_orders', 'im_', 'sales/Orders', 'Order'), '普通业务表可自定义控制器和模型');
foreach ([
    ['table' => 'im_command'],
    ['table' => 'im_orders', 'controller' => 'tenant/Command'],
    ['table' => 'im_orders', 'model' => 'TenantCommand'],
] as $target) {
    $post = $target + ['commandtype' => 'crud', 'force' => '1', 'delete' => '1'];
    foreach (['command', 'execute'] as $action) {
        $controller = makeController($app, makeFormRequest($post), $admin);
        $blocked = invokeController($controller, 'command', $action);
        expectError($blocked, __('不允许生成或删除系统表及内置模块文件'), '内置目标在查询与执行前拒绝 ' . $action);
        check(!$controller->captured, '拒绝时未调用执行器');
    }
}

$db->execute('CREATE TABLE im_tenant_rule_grant (id INTEGER PRIMARY KEY, rule_id INTEGER)');
$db->execute('CREATE TABLE im_tenant_package_rule (id INTEGER PRIMARY KEY, rule_id INTEGER)');
// 13. 在内存库中验证菜单删除边界，覆盖平台和租户两个实际入口。
foreach (['auth_rule' => \app\admin\command\Menu::class, 'tenant_auth_rule' => \app\admin\tenantcommand\Menu::class] as $table => $class) {
    $db->execute("CREATE TABLE im_{$table} (id INTEGER PRIMARY KEY, name TEXT)");
    $names = ['auth.admin', 'auth.admin/index', 'auth.adminlog', 'auth.adminlog/del', 'auth.group', 'auth.group/edit'];
    foreach ($names as $index => $name) {
        $db->name($table)->insert(['id' => $index + 1, 'name' => $name]);
    }
    $args = ['--controller=auth/Admin', '--delete=1', '--force=1'];
    [$ok, $log] = \app\admin\library\CommandRunner::run($class, array_merge($args, ['--equal=1']));
    check($ok && $db->name($table)->order('id')->column('name') === array_slice($names, 1), $table . ' 精确模式保留操作和相邻控制器 ' . $log);
    [$ok, $log] = \app\admin\library\CommandRunner::run($class, array_merge($args, ['--controller=auth/Group']));
    check($ok && $db->name($table)->order('id')->column('name') === ['auth.adminlog', 'auth.adminlog/del'], $table . ' 多选仅删除指定控制器及操作 ' . $log);
}

// 14. 执行失败必须写回失败记录，且保留网页能够呈现的错误输出。
resetCommands($db);
$controller = makeController($app, makeFormRequest(['commandtype' => 'menu', 'controllerfile' => 'MissingController.php']), $admin, true);
$failure = invokeController($controller, 'command', 'execute');
expectError($failure, __('命令执行失败'), '控制器不存在时接口返回失败');
$history = $db->name('command')->order('id', 'desc')->find();
check($history && $history['status'] === 'failured' && strpos($history['content'], 'controller not found') !== false, '失败记录包含真实命令错误');
check($history && ($failure['data']['result'] ?? '') === $history['content'], '错误输出与失败记录一致');
check(!class_exists(\addons\command\library\Output::class, false), '执行不加载在线命令插件输出类');

class NonZeroCommand extends \think\console\Command
{
    /** 注册测试用命令。 */
    protected function configure()
    {
        $this->setName('test:nonzero');
    }

    /** 模拟输出部分结果后以非零状态结束。 */
    protected function execute(\think\console\Input $input, \think\console\Output $output)
    {
        $output->warning('partial');
        return 7;
    }
}
[$ok, $log] = \app\admin\library\CommandRunner::run(NonZeroCommand::class, []);
check(!$ok && $log === "partial\n命令退出码：7", '非零退出码保留输出并标记失败');

// 15. 验证参数预检和多关联字段位置，不生成真实文件。
foreach ([
    ['commandtype' => 'menu', 'controllerfile' => ''],
    ['commandtype' => 'min', 'module' => 'backend'],
    ['commandtype' => 'min', 'resource' => 'js'],
    ['commandtype' => 'crud'],
] as $invalid) {
    $controller = makeController($app, makeFormRequest($invalid), $admin);
    $preview = invokeController($controller, 'command', 'command');
    check($preview['kind'] === 0 && !$controller->captured, '预览拒绝缺少必要参数的 ' . $invalid['commandtype']);
}
$db->execute('CREATE TABLE im_orders (id INTEGER PRIMARY KEY, store_id INTEGER, buyer_id INTEGER)');
$db->execute('CREATE TABLE im_store (id INTEGER PRIMARY KEY, title TEXT)');
$db->execute('CREATE TABLE im_buyer (id INTEGER PRIMARY KEY, nickname TEXT)');
$relations = [
    ['relation' => 'im_store', 'relationmode' => 'belongsto', 'relationforeignkey' => 'store_id', 'relationprimarykey' => 'id'],
    ['relation' => 'im_buyer', 'relationmode' => 'belongsto', 'relationforeignkey' => 'buyer_id', 'relationprimarykey' => 'id', 'relationfields' => ['nickname']],
];
check(\app\admin\library\CrudGuard::isProtected('im_orders', 'im_', 'Auth.Admin_Log'), '控制器类名及目录与生成器归一化一致');
check(\app\admin\library\CrudGuard::isProtected('im_orders', 'im_', 'sales/Item', 'traits/UserIdentity', false), '公共模型目录保留内置 trait');
check(!\app\admin\library\CrudGuard::isProtected('im_orders', 'im_', 'sales/Item', 'MoneyLog', true), '同名公共模型不拦截后台本地业务模型');
check(\app\admin\library\CrudGuard::isProtected('im_orders', 'im_', 'sales/Item', 'MoneyLog', false), '仍然保护公共模型');
$lookup = static function ($name) use ($db) {
    return $db->query("SELECT name AS Name FROM sqlite_master WHERE type = 'table' AND name = ?", [$name]);
};
foreach (['orders', 'store'] as $base) {
    $db->execute("CREATE TABLE {$base} (legacy_id INTEGER PRIMARY KEY)");
    $found = \app\admin\library\CrudGuard::resolveTable('im_' . $base, 'im_', $lookup);
    check(array_slice($found, 0, 3) === ['im_' . $base, 'name', $base] && $found[3]['Name'] === 'im_' . $base, '显式前缀锁定物理表 ' . $base);
    $found = \app\admin\library\CrudGuard::resolveTable($base, 'im_', $lookup);
    check(array_slice($found, 0, 3) === [$base, 'table', $base], '裸表名优先使用实际存在的原表 ' . $base);
}
$found = \app\admin\library\CrudGuard::resolveTable('buyer', 'im_', $lookup);
check(array_slice($found, 0, 3) === ['im_buyer', 'name', 'buyer'], '兼容省略前缀的历史表名');
$db->execute('CREATE TABLE legacy (id INTEGER PRIMARY KEY)');
try {
    \app\admin\library\CrudGuard::resolveTable('im_legacy', 'im_', $lookup);
    check(false, '显式前缀缺表不能回退');
} catch (\think\Exception $e) {
    check(strpos($e->getMessage(), 'im_legacy') !== false, '显式前缀缺表拒绝改查裸表');
}
foreach (['im_orders', 'im_store', 'im_buyer'] as $name) {
    $db->execute("ALTER TABLE {$name} ADD COLUMN shop_id INTEGER");
}
$tenantParams = ['table' => 'orders', 'model' => 'sales\\Order', 'isrelation' => 1, 'relation' => $relations];
$tenantParams['relation'][0]['relation'] = 'store';
$built = \app\admin\library\TenantCommandService::buildCommand('crud', $tenantParams);
check(in_array('--table=im_orders', $built['argv'], true) && in_array('--relation=im_store', $built['argv'], true), '租户主表与关联表使用通过归属检查的物理表');
check(in_array('--model=sales/Order', $built['argv'], true), '租户历史多层模型路径归一化');
$parsed = new \think\console\Input($built['argv']);
$parsed->bind((new \app\admin\tenantcommand\Crud())->getDefinition());
check($parsed->getOption('relationfields') === ['', 'nickname'], '租户关联字段保留空位');
foreach (['sales/Order', 'sales.Order', 'sales\\Order', '../Order', 'sales//Order'] as $model) {
    $post = ['commandtype' => 'crud', 'table' => 'im_orders', 'model' => $model];
    $controller = makeController($app, makeFormRequest($post), $admin);
    $response = invokeController($controller, 'command', 'execute');
    if ($model === '../Order' || $model === 'sales//Order') {
        check($response['kind'] === 0 && !$controller->captured, '拒绝无效模型路径 ' . $model);
    } else {
        check(in_array('--model=sales/Order', $controller->captured[0]['argv'], true), '规范化历史模型路径 ' . $model);
    }
}
$unsupported = ['commandtype' => 'min', 'module' => 'backend', 'resource' => 'js', 'optimize' => 'closure'];
$controller = makeController($app, makeFormRequest($unsupported), $admin);
$preview = invokeController($controller, 'command', 'command');
check($preview['kind'] === 0 && !$controller->captured, '平台预览拒绝不支持的 Closure');
$unsupported['module'] = 'tenant';
try {
    \app\admin\library\TenantCommandService::normalizeHistory('min', json_encode($unsupported));
    check(false, '租户旧压缩记录不能直接重跑');
} catch (\InvalidArgumentException $e) {
    check(strpos($e->getMessage(), 'Closure') !== false, '租户旧压缩记录提示改用支持的模式');
}
foreach (['', 'title'] as $first) {
    if ($first !== '') {
        $relations[0]['relationfields'] = [$first];
    }
    $post = ['commandtype' => 'crud', 'table' => 'im_orders', 'isrelation' => '1', 'relation' => $relations, 'fixedcolumns' => '0'];
    $controller = makeController($app, makeFormRequest($post), $admin);
    expectSuccess(invokeController($controller, 'command', 'execute'), '正常关联配置可提交');
    $input = new \think\console\Input($controller->captured[0]['argv']);
    $input->bind((new \app\admin\command\Crud())->getDefinition());
    check($input->getOption('relationfields') === [$first, 'nickname'], '两个关联的显示字段与表顺序一致');
    check($input->getOption('fixedcolumns') === '0', '保留显式关闭固定列参数');
}
$post['relation'][0]['relationfields'] = 'not-an-array';
$controller = makeController($app, makeFormRequest($post), $admin);
expectError(invokeController($controller, 'command', 'execute'), '关联字段不正确(code:2005)', '拒绝错误的字段列表类型');

$blockedId = seedCommand($db, ['type' => 'crud', 'params' => json_encode(['commandtype' => 'crud', 'table' => 'im_command', 'delete' => '1', 'force' => '1'])]);
$session = new TestSession();
$session->set($indexToken, 'protected-replay');
$controller = makeController($app, makeRequest($session, [$indexToken => 'protected-replay']), $admin);
expectError(invokeController($controller, 'execute', (string)$blockedId), __('不允许生成或删除系统表及内置模块文件'), '历史重跑也拒绝内置表');
check(!$controller->captured, '被拒绝的历史命令没有执行');

// 16. 使用真实控制器保存成功记录，菜单数据仅写入内存库。
$db->name('auth_rule')->insert(['id' => 10, 'name' => 'sales']);
$controller = makeController($app, makeFormRequest(['commandtype' => 'menu', 'controllerfile' => 'Sales.php', 'delete' => '1', 'force' => '1']), $admin, true);
$done = invokeController($controller, 'command', 'execute');
expectSuccess($done, '菜单执行成功时返回成功');
$history = $db->name('command')->order('id', 'desc')->find();
check($history['status'] === 'successed' && $history['content'] === $done['data']['result'], '成功记录与页面返回结果相同');
check(strpos($history['content'], 'Delete Successed') !== false, '成功输出保留控制台消息');

// 17. 仅执行到系统表拦截，不提供任何可操作的业务表。
[$ok, $log] = \app\admin\library\CommandRunner::run(\app\admin\command\Crud::class, ['--table=im_command']);
check(!$ok && $log === '不允许生成或删除系统表及内置模块文件', '命令行直接调用也会检查内置表');

// 18. 租户命令使用实际表单令牌、独立历史和同一套命令运行逻辑。
class TestTenantCommandController extends \app\admin\controller\tenant\Command
{
    /** 仅注入测试身份和模型，保留实际动作校验。 */
    public function initialize()
    {
        $this->auth = new TestAuth(['tenant.command/execute', 'tenant.command/reexecute']);
        $this->model = new \app\admin\model\TenantCommand();
    }

    /** 使用指定的隔离请求。 */
    public function setRequest($request)
    {
        $this->request = $request;
    }

    /** 记录租户错误响应。 */
    protected function error($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new TestHalt(0, (string)$msg, $data, $header);
    }

    /** 记录租户成功响应。 */
    protected function success($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new TestHalt(1, (string)$msg, $data, $header);
    }
}
$db->execute('CREATE TABLE im_tenant_command (
    id INTEGER PRIMARY KEY AUTOINCREMENT, admin_id INTEGER NOT NULL DEFAULT 0, type TEXT, params TEXT, command TEXT, executetime INTEGER,
    content TEXT, createtime INTEGER, updatetime INTEGER, status TEXT
)');
$tenantController = new TestTenantCommandController($app);
$tenantController->setRequest(makeFormRequest(['commandtype' => 'menu', 'controllerfile' => 'Sales.php', 'delete' => '1', 'force' => '1']));
$tenantFailure = invokeController($tenantController, 'execute');
expectError($tenantFailure, __('命令执行失败'), '租户菜单不存在时明确报错');
$row = $db->name('tenant_command')->order('id', 'desc')->find();
check($row && $row['status'] === 'failured' && $row['content'] === 'There is no menu to delete', '租户失败状态及输出写入独立表');
check($row && $row['content'] === ($tenantFailure['data']['result'] ?? ''), '租户失败响应与记录一致');
$db->name('tenant_auth_rule')->insert(['id' => 10, 'name' => 'sales']);
$tenantToken = \app\admin\controller\tenant\Command::INDEX_TOKEN;
$session = new TestSession();
$session->set($tenantToken, 'tenant-test');
$tenantController->setRequest(makeRequest($session, [$tenantToken => 'tenant-test']));
$retry = invokeController($tenantController, 'reexecute', (string)$row['id']);
expectSuccess($retry, '补齐菜单后租户重跑成功');
$last = $db->name('tenant_command')->order('id', 'desc')->find();
check($last['id'] !== $row['id'] && $last['status'] === 'successed' && $last['content'] === $retry['data']['result'], '重跑产生独立成功记录');
check($db->name('tenant_command')->where('id', $row['id'])->value('status') === 'failured', '不改写原失败历史');

// 追加预览、删除与授权回归，不对实际文件执行 CRUD。
$crudPost = ['commandtype' => 'crud', 'table' => 'im_orders', 'model' => 'billing/Document', 'controller' => 'sales/ItemList', 'local' => '0', 'menu' => '1'];
$preview = invokeController(makeController($app, makeFormRequest($crudPost), $admin), 'command');
expectSuccess($preview, '平台 CRUD 预览解析实际目标');
$impact = implode("\n", $preview['data']['impact'] ?? []);
foreach (['app/admin/controller/sales/ItemList.php', 'app/common/model/billing/Document.php', 'app/common/validate/billing/Document.php', 'public/assets/js/backend/sales/item_list.js', 'sales.item_list'] as $target) {
    check(strpos($impact, $target) !== false, '预览含实际目标 ' . $target);
}
$impact = implode("\n", \app\admin\library\CommandRunner::preview('crud', $built['argv'], true));
check(strpos($impact, 'app/tenant/model/sales/Order.php') !== false && strpos($impact, 'tenant/model/Store.php') !== false, '租户预览包含独立模型和关联模型');
foreach (['command', 'execute'] as $action) {
    $request = makeFormRequest(['commandtype' => 'menu', 'controllerfile' => 'Sales.php', 'delete' => '1']);
    $result = invokeController(makeController($app, $request, $admin), 'command', $action);
    expectError($result, __('网页删除无法交互确认，请核对影响范围后勾选强制模式'), '网页非强制删除不能进入 STDIN ' . $action);
}
$db->name('tenant_auth_rule')->insert(['id' => 51, 'name' => 'billing']);
$db->name('tenant_auth_rule')->insert(['id' => 52, 'name' => 'billing/edit']);
foreach (['tenant_package_rule', 'tenant_rule_grant'] as $reference) {
    $db->name($reference)->insert(['rule_id' => 52]);
    [$ok, $log] = \app\admin\library\CommandRunner::run(\app\admin\tenantcommand\Menu::class, ['--controller=Billing', '--delete=1', '--force=1']);
    check(!$ok && strpos($log, '菜单仍被套餐或增值授权使用') !== false, $reference . ' 强制命令也不能删除引用菜单');
    check($db->name('tenant_auth_rule')->whereIn('id', [51, 52])->count() === 2, '拒绝后保留控制器与动作');
    $db->name($reference)->where('rule_id', 52)->delete();
}

// 19. 执行人从登录身份写入。未知归属历史仅超级管理员可以查看。
check((int)$row['admin_id'] === 17 && (int)$last['admin_id'] === 17, '租户执行与重跑均写入平台管理员');
$db->name('tenant_command')->where('id', $row['id'])->update(['admin_id' => 91]);
$session = new TestSession();
$session->set($tenantToken, 'tenant-scope');
$tenantController->setRequest(makeRequest($session, [$tenantToken => 'tenant-scope']));
expectError(invokeController($tenantController, 'reexecute', $row['id']), __('No Results were found'), '租户重跑拒绝非下属历史');
resetCommands($db);
$viewer = new TestAuth(['command/index', 'command/detail']);
foreach ([0, 17, 18, 91] as $owner) {
    $id = seedCommand($db, ['admin_id' => $owner]);
    $detail = invokeController(makeController($app, makeRequest(new TestSession()), $viewer), 'detail', $id);
    if ($owner === 17 || $owner === 18) {
        check($detail['kind'] === 'return', '本人或下属历史详情可读 ' . $owner);
    } else {
        expectError($detail, __('No Results were found'), '非下属或未知归属记录不可读 ' . $owner);
        $session = new TestSession();
        $session->set($indexToken, 'scope');
        $request = makeRequest($session, [$indexToken => 'scope']);
        expectError(invokeController(makeController($app, $request, $viewer), 'execute', $id), __('No Results were found'), '重跑不得读取范围外记录 ' . $owner);
    }
}
foreach ([[$viewer, 2], [$admin, 4]] as [$identity, $count]) {
    $request = makeRequest(new TestSession(), [], ['page' => 1, 'limit' => 20], 'GET');
    $list = invokeController(makeController($app, $request, $identity), 'index');
    $data = jsonData($list['value']);
    check((int)$data['total'] === $count && count($data['rows']) === $count, '列表和总数使用相同归属范围 ' . $count);
}

// 20. 验证超过旧列长度的命令可完整预览、保存和重新解析。
$names = [];
for ($i = 1; $i <= 35; $i++) {
    $names[] = 'Sales/' . str_repeat('Item', 12) . $i . '.php';
}
$large = ['commandtype' => 'menu', 'controllerfile' => implode(',', $names)];
$tenantBuilt = \app\admin\library\TenantCommandService::normalizeRequest($large);
check(strlen($tenantBuilt['command']) > 1500 && strlen($tenantBuilt['params_json']) > 1500, '租户历史支持长命令');
$again = \app\admin\library\TenantCommandService::normalizeHistory('menu', $tenantBuilt['params_json']);
check($again === $tenantBuilt, '租户长命令重跑保持参数不变');
$preview = invokeController(makeController($app, makeFormRequest($large), $admin), 'command');
expectSuccess($preview, '平台长命令预览');
$execution = invokeController(makeController($app, makeFormRequest($large + ['admin_id' => 91]), $admin, true), 'command', 'execute');
expectError($execution, __('命令执行失败'), '不存在的控制器只保留失败历史');
$stored = $db->name('command')->order('id', 'desc')->find();
check((int)$stored['admin_id'] === 17 && json_decode($stored['params'], true) === $large, '平台命令拒绝伪造执行人且历史不含令牌');
check($stored['command'] === $preview['data']['command'] && strlen($stored['command']) > 1500, '长命令与预览逐字一致');
$before = $db->name('command')->count();
foreach (['command', 'execute'] as $action) {
    $request = makeFormRequest($large + ['note' => str_repeat('测', 22000)]);
    $result = invokeController(makeController($app, $request, $admin, true), 'command', $action);
    expectError($result, '命令或参数超过 65535 字节', '按编码后字节数拒绝超限参数 ' . $action);
}
check($db->name('command')->count() === $before, '参数超限时不执行或写历史');

ob_end_clean();
foreach ($results['messages'] as $message) {
    echo $message . "\n";
}
echo "PASS: {$results['pass']}, FAIL: {$results['fail']}\n";
exit($results['fail'] > 0 ? 1 : 0);
