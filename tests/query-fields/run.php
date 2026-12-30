<?php
/**
 * SelectPage / BackendBase 排序 / Config 字段校验与查询隔离测试
 * 仅使用内存 SQLite 与请求/控制器替身，不连接真实数据库、不修改业务数据。
 * 运行：
 *   TP6: E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/query-fields/run.php
 *   TP8: E:\phpstudy_pro\Extensions\php\php8.0.2nts\php.exe -d extension=php_pdo_sqlite.dll tests/query-fields/run.php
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

$db->execute('CREATE TABLE im_item (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code TEXT,
    name TEXT,
    nickname TEXT,
    status TEXT DEFAULT \'normal\',
    weigh INTEGER DEFAULT 0,
    pid INTEGER DEFAULT 0,
    admin_id INTEGER DEFAULT 0,
    password TEXT DEFAULT \'\',
    salt TEXT DEFAULT \'\'
)');
$itemRows = [
    [1, 'A1', 'Alpha', 'Ali', 'normal', 10, 0, 1, 'p1', 's1'],
    [2, 'B2', 'Beta', 'Al', 'normal', 30, 0, 1, 'p2', 's2'],
    [3, 'C3', 'Gamma', 'BetaNick', 'hidden', 20, 1, 2, 'p3', 's3'],
    [4, 'D4', "O'Reilly", 'Quote', 'normal', 5, 1, 1, 'p4', 's4'],
    [5, '中文5', '中文', '中文昵', 'normal', 15, 2, 2, 'p5', 's5'],
];
foreach ($itemRows as $row) {
    $db->execute(
        'INSERT INTO im_item (id, code, name, nickname, status, weigh, pid, admin_id, password, salt) VALUES (?,?,?,?,?,?,?,?,?,?)',
        $row
    );
}

$db->execute('CREATE TABLE im_admin_select (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT,
    nickname TEXT,
    avatar TEXT
)');
foreach ([
    [1, 'admin', 'Administrator', '/admin.png'],
    [2, 'tenant', 'Tenant Admin', '/tenant.png'],
] as $row) {
    $db->execute('INSERT INTO im_admin_select (id, username, nickname, avatar) VALUES (?,?,?,?)', $row);
}

$db->execute('CREATE TABLE im_config (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT,
    "group" TEXT,
    title TEXT,
    tip TEXT,
    type TEXT,
    visible TEXT,
    value TEXT,
    content TEXT,
    rule TEXT,
    extend TEXT,
    setting TEXT
)');
$configRows = [
    [1, 'valid_item', json_encode(['table' => 'im_item', 'field' => 'name', 'primarykey' => 'id'])],
    [2, 'bad_table', json_encode(['table' => 'im_item$bad', 'field' => 'name', 'primarykey' => 'id'])],
    [3, 'bad_field', json_encode(['table' => 'im_item', 'field' => 'name.bad', 'primarykey' => 'id'])],
    [4, 'bad_pk', json_encode(['table' => 'im_item', 'field' => 'name', 'primarykey' => 'id.bad'])],
    [5, 'empty_setting', ''],
    [6, 'alt_item', json_encode(['table' => 'im_item', 'field' => 'nickname', 'primarykey' => 'code'])],
    [7, 'space_table', json_encode(['table' => 'im_item it', 'field' => 'name', 'primarykey' => 'id'])],
];
foreach ($configRows as $row) {
    $db->execute(
        'INSERT INTO im_config (id, name, "group", title, tip, type, visible, value, content, rule, extend, setting) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
        [$row[0], $row[1], 'test', $row[1], '', 'selectpage', '', '', '', '', '', $row[2]]
    );
}

$db->execute("ATTACH DATABASE ':memory:' AS information_schema");
$db->execute('CREATE TABLE information_schema.TABLES (TABLE_NAME TEXT, TABLE_COMMENT TEXT, TABLE_SCHEMA TEXT)');
$db->execute('CREATE TABLE information_schema.columns (TABLE_SCHEMA TEXT, TABLE_NAME TEXT, COLUMN_NAME TEXT, COLUMN_COMMENT TEXT, DATA_TYPE TEXT, ORDINAL_POSITION INTEGER)');
$schemaName = (string)\think\facade\Db::connect()->getConfig('database');
$db->execute('INSERT INTO information_schema.TABLES (TABLE_NAME, TABLE_COMMENT, TABLE_SCHEMA) VALUES (?,?,?)', ['im_item', 'Item table', $schemaName]);
$db->execute('INSERT INTO information_schema.TABLES (TABLE_NAME, TABLE_COMMENT, TABLE_SCHEMA) VALUES (?,?,?)', ['im_config', 'Config table', $schemaName]);
$infoColumns = [
    ['id', 'ID', 'INTEGER', 1],
    ['code', 'Code', 'TEXT', 2],
    ['name', 'Name', 'TEXT', 3],
    ['nickname', 'Nickname', 'TEXT', 4],
];
foreach ($infoColumns as $column) {
    $db->execute(
        'INSERT INTO information_schema.columns (TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, COLUMN_COMMENT, DATA_TYPE, ORDINAL_POSITION) VALUES (?,?,?,?,?,?)',
        array_merge([$schemaName, 'im_item'], $column)
    );
}

// SQLite 注册 FIELD 函数，支撑初始化传值的 MySQL FIELD 排序路径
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

class ItemModel extends \think\Model
{
    protected $name = 'item';
    protected $pk = 'id';
}

class Item extends \think\Model
{
    protected $name = 'item';
    protected $pk = 'id';
}

class CodeItemModel extends \think\Model
{
    protected $name = 'item';
    protected $pk = 'code';
}

class VirtualItemModel extends \think\Model
{
    protected $name = 'item';
    protected $append = ['label'];

    // 返回虚拟显示字段值
    public function getLabelAttr($value, $data)
    {
        return 'V:' . ($data['name'] ?? '');
    }
}

class AdminSelectModel extends \think\Model
{
    protected $name = 'admin_select';
    protected $pk = 'id';
}

class TestBackendController extends \app\common\controller\BackendBase
{
    // 跳过真实初始化
    public function initialize()
    {
    }

    // 注入请求对象
    public function setRequest($request)
    {
        $this->request = $request;
    }

    // 注入应用对象
    public function setApp($app)
    {
        $this->app = $app;
    }

    // 注入模型对象
    public function setModel($model)
    {
        $this->model = $model;
    }

    // 暴露 buildparams 供测试调用
    public function exposeBuildparams($searchfields = null, $relationSearch = null)
    {
        return $this->buildparams($searchfields, $relationSearch);
    }

    // 捕获错误响应
    protected function error($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new TestHalt(0, (string)$msg, $data, $header);
    }
}

class TestConfigController extends \app\admin\controller\general\Config
{
    // 跳过真实初始化
    public function initialize()
    {
    }

    // 注入请求对象
    public function setRequest($request)
    {
        $this->request = $request;
    }

    // 注入应用对象
    public function setApp($app)
    {
        $this->app = $app;
    }

    // 注入模型对象
    public function setModel($model)
    {
        $this->model = $model;
    }

    // 捕获错误响应
    protected function error($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new TestHalt(0, (string)$msg, $data, $header);
    }

    // 捕获成功响应
    protected function success($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new TestHalt(1, (string)$msg, $data, $header);
    }
}

class TestHistoryCommand extends \app\admin\controller\Command
{
    // 跳过真实初始化
    public function initialize()
    {
    }

    // 注入请求对象
    public function setRequest($request)
    {
        $this->request = $request;
    }

    // 暴露命令历史字段白名单校验
    public function exposeVerify()
    {
        $this->verifyHistorySelectPageFields();
    }

    // 捕获错误响应
    protected function error($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new TestHalt(0, (string)$msg, $data, $header);
    }
}

$results = ['pass' => 0, 'fail' => 0, 'messages' => []];

// 记录断言结果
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

// 构造隔离请求对象
function makeRequest(array $get = [], array $post = [], $method = 'GET')
{
    $request = new \app\Request();
    $request->withSession(new class extends \think\Session {
        public $data = [];

        public function __construct()
        {
        }

        public function get($name = '', $default = null)
        {
            return $name === '' ? $this->data : ($this->data[$name] ?? $default);
        }

        public function set($name, $value)
        {
            $this->data[$name] = $value;
        }
    });
    $request->withServer(['REQUEST_METHOD' => $method, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])
        ->withHeader([])
        ->withCookie([])
        ->withGet($get)
        ->withPost($post);
    $requestVar = new \ReflectionProperty(\think\Request::class, 'request');
    $requestVar->setAccessible(true);
    $requestVar->setValue($request, array_merge($get, $post));
    $request->setMethod($method);
    \think\Container::getInstance()->instance('request', $request);
    return $request;
}

// 执行回调并统一捕获控制器终止或异常
function invoke(callable $callback)
{
    try {
        $value = $callback();
        return ['kind' => 'return', 'msg' => '', 'data' => null, 'value' => $value];
    } catch (TestHalt $e) {
        return ['kind' => $e->kind, 'msg' => $e->getMessage(), 'data' => $e->data, 'value' => null];
    } catch (\Throwable $e) {
        return ['kind' => 'exception', 'msg' => get_class($e) . ': ' . $e->getMessage(), 'data' => null, 'value' => null];
    }
}

// 断言 SelectPage 抛出参数非法异常
function expectInvalidParameters(callable $callback, $label)
{
    try {
        $callback();
        check(false, $label . '（未抛出异常）');
    } catch (\Throwable $e) {
        check($e instanceof \think\Exception && $e->getMessage() === 'Invalid parameters', $label . '（实际：' . get_class($e) . ': ' . $e->getMessage() . '）');
    }
}

// 断言控制器错误响应为参数非法
function expectControllerInvalid($result, $label)
{
    $expected = __('Invalid parameters');
    check(
        $result['kind'] === 0 && $result['msg'] === $expected,
        $label . ' [kind=' . var_export($result['kind'], true) . ', msg=' . $result['msg'] . ', expected=' . $expected . ']'
    );
}

// 创建测试用 SelectPage 实例
function makeSelectPage($model, $fields = '*')
{
    return new \app\common\library\SelectPage($model, $fields);
}

// 执行查询并捕获异常以便汇总失败项
function runExecute($selectPage, array $params)
{
    try {
        return $selectPage->execute($params);
    } catch (\Throwable $e) {
        return ['total' => null, 'list' => [], 'error' => get_class($e) . ': ' . $e->getMessage()];
    }
}

// 构造 Config 控制器替身
function makeConfigController($app, $request)
{
    $controller = new TestConfigController($app);
    $controller->setRequest($request);
    $controller->setApp($app);
    $controller->setModel(new \app\common\model\Config());
    return $controller;
}

// 构造后台基类控制器替身
function makeBackendController($app, $request, $model)
{
    $controller = new TestBackendController($app);
    $controller->setRequest($request);
    $controller->setApp($app);
    $controller->setModel($model);
    return $controller;
}

// 提取 SelectPage 结果中的显示字段列表
function resultValues($result, $field)
{
    return array_map(function ($row) use ($field) {
        return $row[$field] ?? null;
    }, $result['list']);
}

// 1. SelectPage 正常搜索、组合字段空白与排序
$selectPage = makeSelectPage(new ItemModel(), 'id,name,nickname,code');
$db->execute("UPDATE im_item SET code = 'A0' WHERE id = 1");
$zero = runExecute($selectPage, ['q_word' => ['', '0', '0'], 'searchField' => ['code'], 'showField' => 'name', 'keyField' => 'id']);
check($zero['total'] === 1 && resultValues($zero, 'name') === ['Alpha'], '关键词字符串 0 不得丢失');
$db->execute("UPDATE im_item SET code = 'A1' WHERE id = 1");
$result = runExecute($selectPage, [
    'q_word'      => ['Al'],
    'searchField' => ['name', 'nickname'],
    'showField'   => 'name',
    'keyField'    => 'id',
    'andOr'       => 'OR',
    'orderBy'     => [['weigh', 'DESC']],
]);
check($result['total'] === 2, '正常组合字段 OR 搜索总数正确');
check(resultValues($result, 'name') === ['Beta', 'Alpha'], '正常组合字段 OR 搜索按 weigh 降序返回');

$result = runExecute($selectPage, [
    'q_word'      => ['Beta'],
    'searchField' => [' name , nickname '],
    'showField'   => 'name',
    'keyField'    => 'id',
    'andOr'       => 'OR',
    'orderBy'     => [['weigh', 'DESC']],
]);
check($result['total'] === 2 && resultValues($result, 'name') === ['Beta', 'Gamma'], '组合字段空白与逗号分隔正确裁剪');

$result = runExecute($selectPage, [
    'q_word'      => ['Beta'],
    'searchField' => [' name | nickname '],
    'showField'   => 'name',
    'keyField'    => 'id',
    'andOr'       => 'OR',
    'orderBy'     => [['weigh', 'DESC']],
]);
check($result['total'] === 2 && resultValues($result, 'name') === ['Beta', 'Gamma'], '组合字段空白与竖线分隔正确裁剪');

// 2. SelectPage 未知字段与显式声明字段限制
expectInvalidParameters(function () {
    makeSelectPage(new ItemModel(), 'id,name')->execute([
        'showField' => 'unknown_field',
        'keyField'  => 'id',
    ]);
}, 'showField 未知字段被拒绝');

expectInvalidParameters(function () {
    makeSelectPage(new ItemModel(), 'id,name')->execute([
        'showField'   => 'name',
        'keyField'    => 'id',
        'searchField' => ['unknown_field'],
    ]);
}, 'searchField 未知字段被拒绝');

expectInvalidParameters(function () {
    makeSelectPage(new ItemModel(), 'id,name')->execute([
        'showField' => 'other.name',
        'keyField'  => 'id',
    ]);
}, '未声明的关联字段 showField 被拒绝');

expectInvalidParameters(function () {
    makeSelectPage(new ItemModel(), 'id,name')->execute([
        'showField'   => 'name',
        'keyField'    => 'id',
        'searchField' => ['other.name'],
    ]);
}, '未声明的关联字段 searchField 被拒绝');

expectInvalidParameters(function () {
    makeSelectPage(new ItemModel(), 'id,name')->execute([
        'showField' => 'name',
        'keyField'  => 'id',
        'custom'    => ['unknown_field' => 'x'],
    ]);
}, 'custom 未知字段被拒绝');

$result = runExecute(makeSelectPage(new ItemModel(), 'id,name'), [
    'showField' => 'name',
    'keyField'  => 'id',
    'orderBy'   => [['unknown_field', 'ASC']],
]);
check($result['total'] === 5, 'orderBy 未知字段静默忽略且查询正常');

$result = runExecute(makeSelectPage(new ItemModel(), 'id,name'), [
    'showField' => 'name',
    'keyField'  => 'id',
    'orderBy'   => [['other.name', 'ASC']],
]);
check($result['total'] === 5, 'orderBy 未声明关联字段静默忽略且查询正常');

$result = runExecute(makeSelectPage(new VirtualItemModel(), 'id,name,label'), [
    'showField' => 'label',
    'keyField'  => 'id',
]);
check($result['total'] === 5 && resultValues($result, 'label')[0] === 'V:Alpha', '显式声明虚拟字段可用于显示');

expectInvalidParameters(function () {
    makeSelectPage(new VirtualItemModel(), 'id,name')->execute([
        'showField' => 'label',
        'keyField'  => 'id',
    ]);
}, '未声明虚拟字段被拒绝');

$result = runExecute(makeSelectPage(new ItemModel(), 'id,name,other.name'), [
    'showField' => 'other.name',
    'keyField'  => 'id',
]);
check($result['total'] === 5, '显式声明关联字段可用于显示');

// 追加显示字段（含 TP8 旧合法模型追加属性）在通配模式下可作为显示字段并输出真实追加值
$result = runExecute(makeSelectPage(new VirtualItemModel()), [
    'showField' => 'label',
    'keyField'  => 'id',
]);
check(
    $result['total'] === 5 && resultValues($result, 'label')[0] === 'V:Alpha',
    '通配字段模式兼容模型追加显示字段并输出真实追加值'
);

// 追加/声明显示字段仅允许输出，不得进入查询、排序与搜索条件
expectInvalidParameters(function () {
    makeSelectPage(new VirtualItemModel(), 'id,name,label')->execute([
        'showField'   => 'label',
        'keyField'    => 'id',
        'searchField' => ['label'],
    ]);
}, '已声明追加显示字段不能用于 searchField 搜索');

expectInvalidParameters(function () {
    makeSelectPage(new VirtualItemModel(), 'id,name,label')->execute([
        'showField' => 'label',
        'keyField'  => 'id',
        'custom'    => ['label' => 'x'],
    ]);
}, '已声明追加显示字段不能用于 custom 条件');

expectInvalidParameters(function () {
    makeSelectPage(new VirtualItemModel(), 'id,name,label')->execute([
        'showField' => 'label',
        'keyField'  => 'label',
    ]);
}, '已声明追加显示字段不能用于 keyField');

$result = runExecute(makeSelectPage(new VirtualItemModel(), 'id,name,label'), [
    'showField' => 'label',
    'keyField'  => 'id',
    'orderBy'   => [['label', 'ASC']],
]);
check(
    $result['total'] === 5 && resultValues($result, 'label')[0] === 'V:Alpha',
    '已声明追加显示字段不能进入 orderBy 排序'
);

expectInvalidParameters(function () {
    makeSelectPage(new VirtualItemModel(), 'id,name,label')->execute([
        'showField' => 'label',
        'keyField'  => 'id',
        'q_word'    => ['Alpha'],
    ]);
}, '追加显示字段无真实搜索字段时拒绝关键词搜索');

// 显式声明可输出字段之外的真实表字段不得作为输出字段或主键输出
expectInvalidParameters(function () {
    makeSelectPage(new ItemModel(), 'id,name')->execute([
        'showField' => 'status',
        'keyField'  => 'id',
    ]);
}, '显式声明字段外的真实表字段 showField 被拒绝');

expectInvalidParameters(function () {
    makeSelectPage(new ItemModel(), 'id,name')->execute([
        'showField' => 'name',
        'keyField'  => 'status',
    ]);
}, '显式声明字段外的真实表字段 keyField 被拒绝');

$result = runExecute(makeSelectPage(new AdminSelectModel(), 'id,label,username'), [
    'keyField' => 'id', 'q_word' => ['tenant'],
]);
check(($result['list'][0]['username'] ?? '') === 'tenant' && $result['total'] === 1, '省略显示字段时默认搜索跳过虚拟字段');

// 省略 showField 时按服务端声明选择合法默认显示字段（总后台/租户管理员声明）
$result = runExecute(makeSelectPage(new AdminSelectModel(), 'id,username,nickname,avatar'), [
    'keyField' => 'id',
]);
check(
    $result['total'] === 2
    && isset($result['list'][0]['id'], $result['list'][0]['username'], $result['list'][0]['nickname'], $result['list'][0]['avatar']),
    '省略showField按声明输出管理员字段且不拒绝'
);
$result = runExecute(makeSelectPage(new AdminSelectModel(), 'id,username,nickname,avatar'), [
    'keyField' => 'id',
    'q_word'   => ['tenant'],
]);
check(
    $result['total'] === 1 && ($result['list'][0]['username'] ?? null) === 'tenant',
    '省略showField按声明选择合法默认搜索字段'
);
$result = runExecute(makeSelectPage(new ItemModel(), 'id,code,name,nickname'), [
    'keyField' => 'id',
    'q_word'   => ['Beta'],
]);
check(
    $result['total'] === 1 && ($result['list'][0]['name'] ?? null) === 'Beta',
    '声明包含name时省略showField保持name默认显示字段'
);
expectInvalidParameters(function () {
    makeSelectPage(new AdminSelectModel(), 'id,username,nickname,avatar')->execute([
        'showField' => 'name',
        'keyField'  => 'id',
    ]);
}, '管理员声明下显式未授权showField仍被拒绝');

// 3. SelectPage 非法类型与初始化主键值
expectInvalidParameters(function () {
    makeSelectPage(new ItemModel(), 'id,name')->execute([
        'showField' => 'name',
        'keyField'  => 'id',
        'keyValue'  => ['1', ['nested']],
    ]);
}, 'keyValue 嵌套数组被拒绝');

expectInvalidParameters(function () {
    makeSelectPage(new ItemModel(), 'id,name')->execute([
        'showField' => 'name',
        'keyField'  => 'id',
        'keyValue'  => new \stdClass(),
    ]);
}, 'keyValue 对象被拒绝');

expectInvalidParameters(function () {
    makeSelectPage(new ItemModel(), 'id,name')->execute([
        'showField' => 'name',
        'keyField'  => 'id',
        'custom'    => ['name' => ['EXP', '1=1']],
    ]);
}, 'custom 非法操作符被拒绝');

expectInvalidParameters(function () {
    makeSelectPage(new ItemModel(), 'id,name')->setLimitConditions([['admin_id']]);
}, '数据限制条件结构非法被拒绝');

$result = runExecute(makeSelectPage(new ItemModel(), 'id,name'), [
    'q_word'      => [['nested'], 'Alpha'],
    'searchField' => [['name'], 'name'],
    'showField'   => 'name',
    'keyField'    => 'id',
]);
check($result['total'] === 1 && resultValues($result, 'name') === ['Alpha'], '非标量关键词与搜索字段项被过滤后正常查询');

$result = runExecute(makeSelectPage(new ItemModel(), 'id,name'), [
    'showField' => 'name',
    'keyField'  => 'id',
    'keyValue'  => 0,
]);
check($result['total'] === 0 && $result['list'] === [], '初始化主键值 0 保留且无匹配');

$result = runExecute(makeSelectPage(new ItemModel(), 'id,name'), [
    'showField' => 'name',
    'keyField'  => 'name',
    'keyValue'  => "O'Reilly",
]);
check($result['total'] === 1 && resultValues($result, 'name') === ['O&#039;Reilly'], '初始化主键引号值经绑定查询并安全输出');

$result = runExecute(makeSelectPage(new ItemModel(), 'id,code,name'), [
    'showField' => 'name',
    'keyField'  => 'code',
    'keyValue'  => ['中文5', 'A1'],
]);
check($result['total'] === 2 && resultValues($result, 'name') === ['中文', 'Alpha'], '初始化中文与字母主键值按传入顺序返回');

// 4. SelectPage 排序方向与非法排序项
$result = runExecute(makeSelectPage(new ItemModel(), 'id,name'), [
    'showField' => 'name',
    'keyField'  => 'id',
    'orderBy'   => [['weigh', 'ASC']],
]);
check(resultValues($result, 'name') === ['O&#039;Reilly', 'Alpha', '中文', 'Gamma', 'Beta'], 'orderBy ASC 排序正确');

$result = runExecute(makeSelectPage(new ItemModel(), 'id,name'), [
    'showField' => 'name',
    'keyField'  => 'id',
    'orderBy'   => [['weigh', 'asc']],
]);
check(resultValues($result, 'name') === ['O&#039;Reilly', 'Alpha', '中文', 'Gamma', 'Beta'], 'orderBy 小写方向按 ASC 处理');

$result = runExecute(makeSelectPage(new ItemModel(), 'id,name'), [
    'showField' => 'name',
    'keyField'  => 'id',
    'orderBy'   => [['weigh', 'SIDEWAYS']],
]);
check(resultValues($result, 'name') === ['Beta', 'Gamma', '中文', 'Alpha', 'O&#039;Reilly'], 'orderBy 非法方向默认按 DESC 处理');

$result = runExecute(makeSelectPage(new ItemModel(), 'id,name'), [
    'showField' => 'name',
    'keyField'  => 'id',
    'orderBy'   => [['name'], 'bad', ['weigh', 'ASC', 'extra']],
]);
check($result['total'] === 5 && resultValues($result, 'name')[0] === 'O&#039;Reilly', 'orderBy 非法结构项被忽略且有效项生效');

// 5. SelectPage 数据限制与条件不跨语句、跨调用污染
$selectPage = makeSelectPage(new ItemModel(), 'id,name');
$selectPage->setLimitConditions([['admin_id', '=', 1]]);
$first = runExecute($selectPage, ['showField' => 'name', 'keyField' => 'id']);
$second = runExecute($selectPage, ['showField' => 'name', 'keyField' => 'id']);
check($first['total'] === 3 && count($first['list']) === 3, '数据限制条件同时作用于 count 与 list');
check($second['total'] === 3 && count($second['list']) === 3, '重复执行不累积数据限制条件');

$selectPage = makeSelectPage(new ItemModel(), 'id,name');
$first = runExecute($selectPage, [
    'q_word'    => ['Beta'],
    'showField' => 'name',
    'keyField'  => 'id',
    'custom'    => ['status' => 'hidden'],
]);
$second = runExecute($selectPage, [
    'q_word'    => ['Beta'],
    'showField' => 'name',
    'keyField'  => 'id',
    'custom'    => [],
]);
check($first['total'] === 0 && $first['list'] === [], '首次 custom 条件生效');
check($second['total'] === 1 && resultValues($second, 'name') === ['Beta'], 'custom 条件不污染后续执行');

$query = \think\facade\Db::name('item')->where('status', 'normal');
$selectPage = makeSelectPage($query, 'id,name');
$selectPage->setLimitConditions([['admin_id', '=', 1]]);
$first = runExecute($selectPage, ['showField' => 'name', 'keyField' => 'id']);
$second = runExecute($selectPage, ['showField' => 'name', 'keyField' => 'id']);
check($first['total'] === 3 && count($first['list']) === 3, 'Query 查询源正确应用数据限制');
check($second['total'] === 3 && count($second['list']) === 3, 'Query 查询源重复执行不累积条件');
check($query->count() === 4, 'Query 查询源不被 SelectPage 修改');

$result = runExecute(makeSelectPage($query, 'id,code,name'), [
    'showField' => 'name',
    'keyField'  => 'code',
    'keyValue'  => ['D4', 'A1'],
]);
check($result['total'] === 2 && resultValues($result, 'name') === ['O&#039;Reilly', 'Alpha'], 'Query 查询源支持非 id 主键初始化排序');

// 6. SelectPage 非 id 主键与树形模式
$result = runExecute(makeSelectPage(new CodeItemModel(), 'id,code,name'), [
    'showField' => 'name',
    'keyValue'  => ['C3', 'A1'],
]);
check($result['total'] === 2 && resultValues($result, 'name') === ['Gamma', 'Alpha'], 'Model 非 id 主键缺省使用模型主键');

$result = runExecute(makeSelectPage(new ItemModel()), [
    'isTree'    => 1,
    'showField' => 'name',
    'keyField'  => 'id',
    'q_word'    => ['should-be-ignored'],
]);
check($result['total'] === 5 && count($result['list']) === 5, '树形模式忽略关键词并返回全部节点');
check(isset($result['list'][0]['id'], $result['list'][0]['name'], $result['list'][0]['pid']), '树形模式结果保留主键、显示字段与父级字段');

$result = runExecute(makeSelectPage(new ItemModel()), [
    'isTree'    => 1,
    'isHtml'    => 1,
    'showField' => 'name',
    'keyField'  => 'id',
]);
check($result['total'] === 5 && count($result['list']) === 5, '树形 HTML 模式返回全部节点');

// 7. Command 历史下拉字段白名单保持
$command = new TestHistoryCommand($app);
$command->setRequest(makeRequest([], [
    'keyField'    => 'id',
    'showField'   => 'command',
    'searchField' => ['id,command'],
    'orderBy'     => [['status', 'ASC']],
    'custom'      => ['type' => 'min'],
]));
$res = invoke(function () use ($command) {
    $command->exposeVerify();
});
check($res['kind'] === 'return', '命令历史下拉允许安全字段');

foreach ([
    'showField 为 params'   => ['showField' => 'params'],
    'keyField 为 params'    => ['keyField' => 'params'],
    'searchField 含 content' => ['searchField' => ['content']],
    'orderBy 含 params'     => ['orderBy' => [['params', 'ASC']]],
    'custom 含 content'     => ['custom' => ['content' => 'x']],
] as $label => $payload) {
    $command = new TestHistoryCommand($app);
    $command->setRequest(makeRequest([], $payload));
    $res = invoke(function () use ($command) {
        $command->exposeVerify();
    });
    expectControllerInvalid($res, '命令历史下拉拒绝' . $label);
}

// 8. BackendBase 排序方向与字段格式规范化
$backend = makeBackendController($app, makeRequest(['sort' => 'id;DROP TABLE', 'order' => 'desc']), new ItemModel());
$params = $backend->exposeBuildparams();
check($params[1] === 'idDROPTABLE', 'buildparams 过滤排序字段非法字符');
check($params[2] === 'DESC', 'buildparams 排序方向规范化大写');

$backend = makeBackendController($app, makeRequest(['sort' => 'weigh desc', 'order' => 'asc']), new ItemModel());
$params = $backend->exposeBuildparams();
check($params[1] === 'weighdesc' && $params[2] === 'ASC', 'buildparams 去除排序字段空白并规范化升序');

$backend = makeBackendController($app, makeRequest(['sort' => '', 'order' => 'sideways']), new ItemModel());
$params = $backend->exposeBuildparams();
check($params[1] === 'id' && $params[2] === 'DESC', 'buildparams 空排序回退主键且非法方向回退降序');

$backend = makeBackendController($app, makeRequest(['sort' => ',,']), new ItemModel());
$params = $backend->exposeBuildparams();
check($params[1] === 'id', 'buildparams 仅逗号排序回退主键');

$backend = makeBackendController($app, makeRequest(['sort' => '']), new CodeItemModel());
$params = $backend->exposeBuildparams();
check($params[1] === 'code', 'buildparams 空排序回退模型非 id 主键');

$backend = makeBackendController($app, makeRequest(['sort' => 'name, item.code,other.name', 'order' => 'asc']), new Item());
$params = $backend->exposeBuildparams(null, true);
check($params[1] === 'item.name,item.code,other.name', 'buildparams 关联查询排序字段规范添加别名');
check($params[2] === 'ASC', 'buildparams 关联查询排序方向规范化');

// 9. Config 配置表名/字段/主键校验与查询参数绑定
$configController = makeConfigController($app, makeRequest([
    'id'          => 1,
    'showField'   => 'name',
    'keyField'    => 'id',
    'q_word'      => ['Al'],
    'pageNumber'  => 1,
    'pageSize'    => 10,
]));
$res = invoke(function () use ($configController) {
    return $configController->selectpage();
});
check($res['kind'] === 'return', 'Config selectpage 合法配置查询成功 [' . $res['msg'] . ']');
$payload = $res['kind'] === 'return' && is_object($res['value']) && method_exists($res['value'], 'getData') ? $res['value']->getData() : null;
check(is_array($payload) && ($payload['total'] ?? null) === 1 && ($payload['list'][0]['name'] ?? null) === 'Alpha', 'Config selectpage 合法配置返回过滤结果');

$configController = makeConfigController($app, makeRequest([
    'id'          => 6,
    'showField'   => 'nickname',
    'keyField'    => 'code',
    'searchField' => ['nickname'],
    'q_word'      => ['Al'],
    'pageNumber'  => 1,
    'pageSize'    => 10,
]));
$res = invoke(function () use ($configController) {
    return $configController->selectpage();
});
$payload = $res['kind'] === 'return' && is_object($res['value']) && method_exists($res['value'], 'getData') ? $res['value']->getData() : null;
check(is_array($payload) && ($payload['total'] ?? null) === 2, 'Config selectpage 合法非 id 主键配置查询成功');
$codes = is_array($payload) ? array_map(function ($row) {
    return $row['code'] ?? null;
}, $payload['list']) : [];
sort($codes);
check($codes === ['A1', 'B2'], 'Config selectpage 非 id 主键返回字段正确');

foreach ([
    '非法表名'       => 2,
    '非法表名（含空格）' => 7,
    '非法字段名'     => 3,
    '非法主键名'     => 4,
    '空配置'         => 5,
] as $label => $configId) {
    $get = ['id' => $configId, 'q_word' => [], 'pageNumber' => 1, 'pageSize' => 10];
    if ($configId === 3) {
        $get['showField'] = 'name.bad';
        $get['keyField'] = 'id';
    } elseif ($configId === 4) {
        $get['showField'] = 'name';
        $get['keyField'] = 'id.bad';
    } elseif ($configId === 2 || $configId === 7) {
        $get['showField'] = 'name';
        $get['keyField'] = 'id';
    }
    $configController = makeConfigController($app, makeRequest($get));
    $res = invoke(function () use ($configController) {
        return $configController->selectpage();
    });
    expectControllerInvalid($res, 'Config selectpage 拒绝' . $label);
}

$configController = makeConfigController($app, makeRequest());
$res = invoke(function () use ($configController) {
    $configController->get_table_list();
});
check(
    $res['kind'] === 1 && is_array($res['data']['tableList'] ?? null) && count($res['data']['tableList']) === 2,
    'Config get_table_list 正常数据库名返回表列表 [' . $res['msg'] . ']'
);

$originalDatabase = \think\facade\Config::get('database');
$evilDatabase = $originalDatabase;
$evilDatabase['connections']['sqlite']['database'] = "x' OR '1'='1";
\think\facade\Config::set($evilDatabase, 'database');
$res = invoke(function () use ($configController) {
    $configController->get_table_list();
});
\think\facade\Config::set($originalDatabase, 'database');
check(
    $res['kind'] === 1 && is_array($res['data']['tableList'] ?? null) && count($res['data']['tableList']) === 0,
    'Config get_table_list 数据库名使用参数绑定防止注入 [' . $res['msg'] . ']'
);

$configController = makeConfigController($app, makeRequest([], ['table' => 'im_item']));
$res = invoke(function () use ($configController) {
    $configController->get_fields_list();
});
$fieldNames = $res['kind'] === 1 && is_array($res['data']['fieldList'] ?? null) ? array_map(function ($field) {
    return $field['name'] ?? null;
}, $res['data']['fieldList']) : [];
check($fieldNames === ['id', 'code', 'name', 'nickname'], 'Config get_fields_list 正常表名返回字段列表 [' . $res['msg'] . ']');

foreach (['im_item$bad', 'im_item;DROP TABLE im_config', ''] as $badTable) {
    $configController = makeConfigController($app, makeRequest([], ['table' => $badTable]));
    $res = invoke(function () use ($configController) {
        $configController->get_fields_list();
    });
    expectControllerInvalid($res, 'Config get_fields_list 拒绝非法表名 ' . var_export($badTable, true));
}

// 10. Config 中文表名/字段兼容、元数据核实与字段白名单
$db->execute('CREATE TABLE "im_商品表" (
    "商品编号" TEXT PRIMARY KEY,
    "商品名称" TEXT,
    "商品编码" TEXT,
    "状态" TEXT DEFAULT \'normal\'
)');
$cnRows = [
    ['G1', '茶', 'C001', 'normal'],
    ['G2', '咖啡', 'C002', 'normal'],
    ['G3', '茶饮', 'C003', 'hidden'],
];
foreach ($cnRows as $row) {
    $db->execute('INSERT INTO "im_商品表" ("商品编号", "商品名称", "商品编码", "状态") VALUES (?,?,?,?)', $row);
}
$db->execute('CREATE TABLE im_unlisted (id INTEGER PRIMARY KEY, name TEXT)');
$db->execute('INSERT INTO im_unlisted (id, name) VALUES (?,?)', [1, 'Unlisted']);
$db->execute('INSERT INTO information_schema.TABLES (TABLE_NAME, TABLE_COMMENT, TABLE_SCHEMA) VALUES (?,?,?)', ['im_商品表', '商品表', $schemaName]);
$cnColumns = [
    ['商品编号', '商品编号', 'TEXT', 1],
    ['商品名称', '商品名称', 'TEXT', 2],
    ['商品编码', '商品编码', 'TEXT', 3],
    ['状态', '状态', 'TEXT', 4],
];
foreach ($cnColumns as $column) {
    $db->execute(
        'INSERT INTO information_schema.columns (TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, COLUMN_COMMENT, DATA_TYPE, ORDINAL_POSITION) VALUES (?,?,?,?,?,?)',
        array_merge([$schemaName, 'im_商品表'], $column)
    );
}
$db->execute('CREATE TABLE im_zero_item (
    id INTEGER PRIMARY KEY,
    name TEXT,
    status TEXT,
    weigh INTEGER,
    flag INTEGER
)');
$db->execute('INSERT INTO im_zero_item (id, name, status, weigh, flag) VALUES (?,?,?,?,?)', [1, 'Zero', '0', 0, 0]);
$db->execute('INSERT INTO im_zero_item (id, name, status, weigh, flag) VALUES (?,?,?,?,?)', [2, 'One', '1', 1, 1]);
$db->execute('INSERT INTO information_schema.TABLES (TABLE_NAME, TABLE_COMMENT, TABLE_SCHEMA) VALUES (?,?,?)', ['im_zero_item', 'Zero table', $schemaName]);
foreach ([
    ['id', 'ID', 'INTEGER', 1],
    ['name', 'Name', 'TEXT', 2],
    ['status', 'Status', 'TEXT', 3],
    ['weigh', 'Weigh', 'INTEGER', 4],
    ['flag', 'Flag', 'INTEGER', 5],
] as $column) {
    $db->execute(
        'INSERT INTO information_schema.columns (TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME, COLUMN_COMMENT, DATA_TYPE, ORDINAL_POSITION) VALUES (?,?,?,?,?,?)',
        array_merge([$schemaName, 'im_zero_item'], $column)
    );
}
$cnConfigRows = [
    [8, 'cn_item', json_encode(['table' => 'im_商品表', 'field' => '商品名称', 'primarykey' => '商品编号'], JSON_UNESCAPED_UNICODE)],
    [9, 'unknown_table', json_encode(['table' => 'im_not_exists', 'field' => 'name', 'primarykey' => 'id'])],
    [10, 'unknown_field', json_encode(['table' => 'im_item', 'field' => 'missing_col', 'primarykey' => 'id'])],
    [11, 'unknown_pk', json_encode(['table' => 'im_item', 'field' => 'name', 'primarykey' => 'missing_pk'])],
    [12, 'bad_cn_table', json_encode(['table' => 'im_商品表$bad', 'field' => '商品名称', 'primarykey' => '商品编号'], JSON_UNESCAPED_UNICODE)],
    [13, 'unlisted_table', json_encode(['table' => 'im_unlisted', 'field' => 'name', 'primarykey' => 'id'])],
    [14, 'cn_item_normal', json_encode(['table' => 'im_商品表', 'field' => '商品名称', 'primarykey' => '商品编号', 'conditions' => json_encode(['状态' => 'normal'], JSON_UNESCAPED_UNICODE)], JSON_UNESCAPED_UNICODE)],
    [15, 'cn_item_in', json_encode(['table' => 'im_商品表', 'field' => '商品名称', 'primarykey' => '商品编号', 'conditions' => json_encode(['状态' => ['IN', ['normal', 'hidden']]], JSON_UNESCAPED_UNICODE)], JSON_UNESCAPED_UNICODE)],
    [16, 'zero_string', json_encode(['table' => 'im_zero_item', 'field' => 'name', 'primarykey' => 'id', 'conditions' => json_encode(['status' => '0'])])],
    [17, 'zero_int', json_encode(['table' => 'im_zero_item', 'field' => 'name', 'primarykey' => 'id', 'conditions' => json_encode(['weigh' => 0])])],
    [18, 'zero_bool', json_encode(['table' => 'im_zero_item', 'field' => 'name', 'primarykey' => 'id', 'conditions' => json_encode(['flag' => false])])],
    [19, 'zero_combined', json_encode(['table' => 'im_zero_item', 'field' => 'name', 'primarykey' => 'id', 'conditions' => json_encode(['status' => '0', 'weigh' => 0, 'flag' => false])])],
    [20, 'zero_empty_condition', json_encode(['table' => 'im_zero_item', 'field' => 'name', 'primarykey' => 'id', 'conditions' => json_encode(['status' => ''])])],
    [21, 'zero_null_condition', json_encode(['table' => 'im_zero_item', 'field' => 'name', 'primarykey' => 'id', 'conditions' => 'null'])],
];
foreach ($cnConfigRows as $row) {
    $db->execute(
        'INSERT INTO im_config (id, name, "group", title, tip, type, visible, value, content, rule, extend, setting) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
        [$row[0], $row[1], 'test', $row[1], '', 'selectpage', '', '', '', '', '', $row[2]]
    );
}

$configController = makeConfigController($app, makeRequest());
$res = invoke(function () use ($configController) {
    $configController->get_table_list();
});
$tableNames = $res['kind'] === 1 && is_array($res['data']['tableList'] ?? null) ? array_map(function ($table) {
    return $table['name'] ?? null;
}, $res['data']['tableList']) : [];
check(
    count($tableNames) === 4 && in_array('im_商品表', $tableNames, true) && in_array('im_zero_item', $tableNames, true),
    'Config get_table_list 包含中文表名 [' . $res['msg'] . ']'
);

$configController = makeConfigController($app, makeRequest([], ['table' => 'im_商品表']));
$res = invoke(function () use ($configController) {
    $configController->get_fields_list();
});
$cnFieldNames = $res['kind'] === 1 && is_array($res['data']['fieldList'] ?? null) ? array_map(function ($field) {
    return $field['name'] ?? null;
}, $res['data']['fieldList']) : [];
check(
    $cnFieldNames === ['商品编号', '商品名称', '商品编码', '状态'],
    'Config get_fields_list 中文表返回精确字段列表 [' . $res['msg'] . ']'
);

foreach (['im_not_exists', 'im_unlisted', 'im_商品表$bad', 'im_商品 表', "im_item\n"] as $badTable) {
    $configController = makeConfigController($app, makeRequest([], ['table' => $badTable]));
    $res = invoke(function () use ($configController) {
        $configController->get_fields_list();
    });
    expectControllerInvalid($res, 'Config get_fields_list 拒绝未知或非法表名 ' . var_export($badTable, true));
}

$configController = makeConfigController($app, makeRequest([
    'id'          => 8,
    'showField'   => '商品名称',
    'keyField'    => '商品编号',
    'orderBy'     => [['商品名称', 'ASC']],
    'q_word'      => ['茶'],
    'pageNumber'  => 1,
    'pageSize'    => 10,
]));
$res = invoke(function () use ($configController) {
    return $configController->selectpage();
});
$payload = $res['kind'] === 'return' && is_object($res['value']) && method_exists($res['value'], 'getData') ? $res['value']->getData() : null;
$cnNames = is_array($payload) ? array_map(function ($row) {
    return $row['商品名称'] ?? null;
}, $payload['list']) : [];
sort($cnNames);
check(
    is_array($payload) && ($payload['total'] ?? null) === 2 && $cnNames === ['茶', '茶饮'],
    'Config selectpage 中文表下拉搜索成功 [' . $res['msg'] . ']'
);

$configController = makeConfigController($app, makeRequest([
    'id'          => 8,
    'showField'   => '商品名称',
    'keyField'    => '商品编号',
    'keyValue'    => ['G2', 'G1'],
    'pageNumber'  => 1,
    'pageSize'    => 10,
]));
$res = invoke(function () use ($configController) {
    return $configController->selectpage();
});
$payload = $res['kind'] === 'return' && is_object($res['value']) && method_exists($res['value'], 'getData') ? $res['value']->getData() : null;
$cnNames = is_array($payload) ? array_map(function ($row) {
    return $row['商品名称'] ?? null;
}, $payload['list']) : [];
check(
    is_array($payload) && ($payload['total'] ?? null) === 2 && $cnNames === ['咖啡', '茶'],
    'Config selectpage 中文表主键回填按传入顺序返回 [' . $res['msg'] . ']'
);

// 10.1 中文 custom 普通 where、操作符、值绑定与字段/操作符校验
$cnPicker = makeSelectPage(\think\facade\Db::connect()->table('im_商品表'));
$result = runExecute($cnPicker, [
    'showField'   => '商品名称',
    'keyField'    => '商品编号',
    'searchField' => ['商品名称', '商品编号'],
    'andOr'       => 'OR',
    'q_word'      => ['茶'],
    'custom'      => ['状态' => 'normal'],
]);
check(
    $result['total'] === 1 && count($result['list']) === 1 && resultValues($result, '商品名称') === ['茶'],
    '中文custom普通where筛选且计数与列表一致'
);

$result = runExecute($cnPicker, [
    'showField' => '商品名称',
    'keyField'  => '商品编号',
    'orderBy'   => [['商品编号', 'ASC']],
    'custom'    => ['商品名称' => ['LIKE', '%茶%']],
]);
check(
    $result['total'] === 2 && count($result['list']) === 2 && resultValues($result, '商品名称') === ['茶', '茶饮'],
    '中文custom操作符LIKE筛选且计数与列表一致'
);

$result = runExecute($cnPicker, [
    'showField' => '商品名称',
    'keyField'  => '商品编号',
    'orderBy'   => [['商品编号', 'ASC']],
    'custom'    => ['商品编码' => ['IN', ['C001', 'C003']]],
]);
check(
    $result['total'] === 2 && count($result['list']) === 2 && resultValues($result, '商品名称') === ['茶', '茶饮'],
    '中文custom操作符IN筛选且计数与列表一致'
);

$result = runExecute($cnPicker, [
    'showField' => '商品名称',
    'keyField'  => '商品编号',
    'custom'    => ['状态' => "normal' OR '1'='1"],
]);
check($result['total'] === 0 && $result['list'] === [], '中文custom普通where值经参数绑定防止注入');

expectInvalidParameters(function () use ($cnPicker) {
    $cnPicker->execute([
        'showField' => '商品名称',
        'keyField'  => '商品编号',
        'custom'    => ['不存在字段' => 'x'],
    ]);
}, '中文custom未知字段被拒绝');

expectInvalidParameters(function () use ($cnPicker) {
    $cnPicker->execute([
        'showField' => '商品名称',
        'keyField'  => '商品编号',
        'custom'    => ['商品名称' => ['EXP', '1=1']],
    ]);
}, '中文custom非法操作符被拒绝');

// 10.2 Config selectpage 服务端配置覆盖客户端请求
$configController = makeConfigController($app, makeRequest([
    'id'          => 14,
    'showField'   => 'id',
    'keyField'    => 'id',
    'searchField' => ['unknown_field'],
    'custom'      => ['状态' => 'hidden'],
    'q_word'      => ['茶'],
    'pageNumber'  => 1,
    'pageSize'    => 10,
]));
$res = invoke(function () use ($configController) {
    return $configController->selectpage();
});
$payload = $res['kind'] === 'return' && is_object($res['value']) && method_exists($res['value'], 'getData') ? $res['value']->getData() : null;
check(
    is_array($payload) && ($payload['total'] ?? null) === 1 && count($payload['list']) === 1
    && ($payload['list'][0]['商品编号'] ?? null) === 'G1' && ($payload['list'][0]['商品名称'] ?? null) === '茶',
    'Config selectpage 服务端字段/搜索/条件覆盖客户端请求 [' . $res['msg'] . ']'
);

$configController = makeConfigController($app, makeRequest([
    'id'         => 14,
    'q_word'     => [],
    'pageNumber' => 1,
    'pageSize'   => 10,
]));
$res = invoke(function () use ($configController) {
    return $configController->selectpage();
});
$payload = $res['kind'] === 'return' && is_object($res['value']) && method_exists($res['value'], 'getData') ? $res['value']->getData() : null;
$cnNames = is_array($payload) ? array_map(function ($row) {
    return $row['商品名称'] ?? null;
}, $payload['list']) : [];
sort($cnNames);
check(
    is_array($payload) && ($payload['total'] ?? null) === 2 && count($payload['list']) === 2 && $cnNames === ['咖啡', '茶'],
    'Config selectpage 服务端中文条件筛选生效且计数列表一致 [' . $res['msg'] . ']'
);

$configController = makeConfigController($app, makeRequest([
    'id'         => 15,
    'q_word'     => [],
    'pageNumber' => 1,
    'pageSize'   => 10,
]));
$res = invoke(function () use ($configController) {
    return $configController->selectpage();
});
$payload = $res['kind'] === 'return' && is_object($res['value']) && method_exists($res['value'], 'getData') ? $res['value']->getData() : null;
check(
    is_array($payload) && ($payload['total'] ?? null) === 3 && count($payload['list']) === 3,
    'Config selectpage 服务端条件操作符IN生效 [' . $res['msg'] . ']'
);

$configController = makeConfigController($app, makeRequest([
    'id'          => 8,
    'showField'   => 'id',
    'keyField'    => 'id',
    'keyValue'    => ['G2', 'G1'],
    'pageNumber'  => 1,
    'pageSize'    => 10,
]));
$res = invoke(function () use ($configController) {
    return $configController->selectpage();
});
$payload = $res['kind'] === 'return' && is_object($res['value']) && method_exists($res['value'], 'getData') ? $res['value']->getData() : null;
$cnNames = is_array($payload) ? array_map(function ($row) {
    return $row['商品名称'] ?? null;
}, $payload['list']) : [];
check(
    is_array($payload) && ($payload['total'] ?? null) === 2 && count($payload['list']) === 2 && $cnNames === ['咖啡', '茶']
    && ($payload['list'][0]['商品编号'] ?? null) === 'G2',
    'Config selectpage 覆盖客户端字段后中文回填保持顺序与计数一致 [' . $res['msg'] . ']'
);

// 回显必须保留服务端筛选条件，客户端条件和关键字不改变可回显范围。
foreach ([
    [16, ['2'], 'id', []],
    [17, ['2', '1'], 'id', ['1']],
    [18, ['2'], 'id', []],
    [19, ['1', '2'], 'id', ['1']],
    [14, ['G2', 'G3', 'G1'], '商品编号', ['G2', 'G1']],
    [20, ['2', '1'], 'id', ['2', '1']],
] as [$configId, $keys, $keyField, $expected]) {
    $configController = makeConfigController($app, makeRequest([
        'id'       => $configId,
        'keyValue' => $keys,
        'custom'   => ['status' => '1'],
        'q_word'   => ['unmatched'],
    ]));
    $res = invoke(function () use ($configController) {
        return $configController->selectpage();
    });
    $payload = $res['kind'] === 'return' ? $res['value']->getData() : null;
    check(
        is_array($payload) && $payload['total'] === count($expected)
        && count($payload['list']) === count($expected) && array_column($payload['list'], $keyField) === $expected,
        'Config 回显遵守服务端条件并保持顺序，配置 ' . $configId
    );
}
$result = runExecute(makeSelectPage(new ItemModel(), 'id,name'), [
    'keyField' => 'id',
    'keyValue' => ['1'],
    'custom'   => ['status' => 'unmatched'],
]);
check($result['total'] === 1 && resultValues($result, 'id') === ['1'], '普通回显不受客户端临时筛选条件影响');

// 10.3 Config 自定义条件保留 0、"0"、false，并保持空条件语义
foreach ([16 => '字符串0', 17 => '整数0', 18 => '布尔false', 19 => '组合零值'] as $configId => $label) {
    $configController = makeConfigController($app, makeRequest([
        'id'          => $configId,
        'showField'   => 'id',
        'keyField'    => 'id',
        'custom'      => ['status' => '1', 'weigh' => 1, 'flag' => 1],
        'q_word'      => [],
        'pageNumber'  => 1,
        'pageSize'    => 10,
    ]));
    $res = invoke(function () use ($configController) {
        return $configController->selectpage();
    });
    $payload = $res['kind'] === 'return' && is_object($res['value']) && method_exists($res['value'], 'getData') ? $res['value']->getData() : null;
    $zeroNames = is_array($payload) ? array_map(function ($row) {
        return $row['name'] ?? null;
    }, $payload['list']) : [];
    check(
        is_array($payload) && ($payload['total'] ?? null) === 1 && count($payload['list']) === 1 && $zeroNames === ['Zero'],
        'Config selectpage 保留有效零值条件 ' . $label . ' 并覆盖客户端条件 [' . $res['msg'] . ']'
    );
}
foreach ([20 => '空字符串条件', 21 => 'null条件'] as $configId => $label) {
    $configController = makeConfigController($app, makeRequest([
        'id'          => $configId,
        'showField'   => 'id',
        'keyField'    => 'id',
        'custom'      => ['status' => '1'],
        'q_word'      => [],
        'pageNumber'  => 1,
        'pageSize'    => 10,
    ]));
    $res = invoke(function () use ($configController) {
        return $configController->selectpage();
    });
    $payload = $res['kind'] === 'return' && is_object($res['value']) && method_exists($res['value'], 'getData') ? $res['value']->getData() : null;
    check(
        is_array($payload) && ($payload['total'] ?? null) === 2 && count($payload['list']) === 2,
        'Config selectpage 空条件语义保持为无条件 ' . $label . ' [' . $res['msg'] . ']'
    );
}
$configController = makeConfigController($app, makeRequest([
    'id'          => 16,
    'keyValue'    => ['1'],
    'q_word'      => [],
    'pageNumber'  => 1,
    'pageSize'    => 10,
]));
$res = invoke(function () use ($configController) {
    return $configController->selectpage();
});
$payload = $res['kind'] === 'return' && is_object($res['value']) && method_exists($res['value'], 'getData') ? $res['value']->getData() : null;
check(
    is_array($payload) && ($payload['total'] ?? null) === 1
    && ($payload['list'][0]['id'] ?? null) === '1' && ($payload['list'][0]['name'] ?? null) === 'Zero',
    'Config selectpage keyValue 回显语义与服务端零值条件兼容 [' . $res['msg'] . ']'
);

foreach ([
    '未知表'         => 9,
    '未知字段'       => 10,
    '未知主键'       => 11,
    '中文非法表名'   => 12,
    '元数据未登记表' => 13,
] as $label => $configId) {
    $get = ['id' => $configId, 'showField' => 'name', 'keyField' => 'id', 'q_word' => [], 'pageNumber' => 1, 'pageSize' => 10];
    $configController = makeConfigController($app, makeRequest($get));
    $res = invoke(function () use ($configController) {
        return $configController->selectpage();
    });
    expectControllerInvalid($res, 'Config selectpage 拒绝' . $label);
}

// 仅编译 MySQL 查询，禁止连接数据库。
class OfflineSelectMysql extends \think\db\connector\Mysql
{
    public $sql = [];

    // 禁止建立任何连接
    public function connect(array $config = [], $linkNum = 0, $autoConnection = false): PDO
    {
        throw new LogicException('Offline only');
    }

    // 提供内存表结构
    public function getTableFields($tableName): array
    {
        return ['商品编号', '商品名称', '商品编码', '状态', '商品时间', 'sku'];
    }

    // 提供内存字段类型供时间转换与绑定类型解析
    public function getFields(string $tableName): array
    {
        $info = [];
        foreach ([
            '商品编号' => 'varchar(50)',
            '商品名称' => 'varchar(100)',
            '商品编码' => 'varchar(50)',
            '状态' => 'varchar(20)',
            '商品时间' => 'datetime',
            'sku' => 'varchar(50)',
        ] as $name => $type) {
            $info[$name] = ['name' => $name, 'type' => $type, 'notnull' => false, 'default' => null, 'primary' => $name === '商品编号', 'autoinc' => false];
        }
        return $info;
    }

    // 模拟存在匹配行
    public function aggregate(\think\db\BaseQuery $query, string $aggregate, $field, bool $force = false)
    {
        return 1;
    }

    // 调用真实 MySQL 构建器并记录参数
    public function select(\think\db\BaseQuery $query): array
    {
        $query->parseOptions();
        $this->sql[] = [$this->getBuilder()->select($query), $query->getBind()];
        return [];
    }
}
$mysql = new OfflineSelectMysql(['type' => 'mysql']);
$mysql->setDb($app->db);
$picker = new \app\common\library\SelectPage($mysql->table('im_商品表'));
foreach ([
    '搜索' => [['q_word' => ['茶']], ['商品名称', 'LIKE'], '茶'],
    '排序' => [['orderBy' => [['商品名称', 'ASC']]], ['ORDER BY', '商品名称', 'ASC'], ''],
    '回填' => [['keyValue' => ['G2', 'G1']], ['商品编号', ' IN ', 'FIELD('], 'G2'],
    '组合' => [['searchField' => ['商品名称', 'sku'], 'andOr' => 'OR', 'q_word' => ['茶']], ['商品名称', ' OR ', 'sku'], '茶'],
    '中文普通筛选' => [['custom' => ['状态' => 'normal']], ['`状态`', ' = '], 'normal'],
    '中文操作符筛选' => [['custom' => ['商品名称' => ['LIKE', '%茶%']]], ['`商品名称`', ' LIKE '], '茶'],
] as $label => [$params, $parts, $value]) {
    try {
        $picker->execute($params + ['showField' => '商品名称', 'keyField' => '商品编号']);
        [$sql, $bind] = array_pop($mysql->sql);
        foreach ($parts as $part) {
            check(stripos($sql, $part) !== false, "MySQL {$label} {$part} {$sql}");
        }
        if ($value !== '') {
            check(strpos($sql, $value) === false && strpos(serialize($bind), $value) !== false, "MySQL {$label} 参数绑定");
        }
    } catch (Throwable $e) {
        check(false, "MySQL {$label} " . $e->getMessage());
    }
}

// 中文字段六种时间操作符真实 MySQL 构建器离线校验（保持 ORM 时间转换与参数绑定）
$timeExpected = function ($value) {
    if (is_string($value)) {
        $value = strtotime($value) ?: $value;
    }
    if (is_int($value)) {
        return date('Y-m-d H:i:s', $value);
    }
    return $value;
};
$timeCases = [
    '> TIME' => ['2024-01-01', '>', [$timeExpected('2024-01-01')]],
    '< TIME' => [1704067200, '<', [$timeExpected(1704067200)]],
    '>= TIME' => ['2024-01-01 12:30:00', '>=', [$timeExpected('2024-01-01 12:30:00')]],
    '<= TIME' => ['2024-02-01', '<=', [$timeExpected('2024-02-01')]],
    'BETWEEN TIME' => [['2024-01-01', '2024-02-01'], 'BETWEEN', [$timeExpected('2024-01-01'), $timeExpected('2024-02-01')]],
    'NOT BETWEEN TIME' => ['2024-01-01,2024-02-01', 'NOT BETWEEN', [$timeExpected('2024-01-01'), $timeExpected('2024-02-01')]],
];
foreach ($timeCases as $operator => [$input, $sqlOp, $expectedBinds]) {
    try {
        $picker->execute([
            'custom'    => ['商品时间' => [$operator, $input]],
            'showField' => '商品名称',
            'keyField'  => '商品编号',
        ]);
        [$sql, $bind] = array_pop($mysql->sql);
        check(
            strpos($sql, '`商品时间`') !== false && stripos($sql, $sqlOp) !== false,
            "MySQL 中文时间操作符 {$operator} SQL {$sql}"
        );
        $bindValues = array_map(function ($item) {
            return is_array($item) ? $item[0] : $item;
        }, array_values($bind));
        check(
            $bindValues === $expectedBinds,
            "MySQL 中文时间操作符 {$operator} 时间转换绑定 " . json_encode($bindValues, JSON_UNESCAPED_UNICODE)
        );
        $rawInputs = is_array($input) ? $input : explode(',', (string)$input);
        foreach ($rawInputs as $rawInput) {
            check(strpos($sql, (string)$rawInput) === false, "MySQL 中文时间操作符 {$operator} 参数绑定 {$rawInput}");
        }
    } catch (Throwable $e) {
        check(false, "MySQL 中文时间操作符 {$operator} " . get_class($e) . ': ' . $e->getMessage());
    }
}

// SQLite 真实 ORM 中文时间筛选与计数一致
$db->execute('CREATE TABLE "im_时间表" (
    "编号" TEXT PRIMARY KEY,
    "名称" TEXT,
    "商品时间" DATETIME
)');
foreach ([
    ['T1', '一月', '2024-01-01 00:00:00'],
    ['T2', '二月', '2024-02-01 00:00:00'],
    ['T3', '三月', '2024-03-01 00:00:00'],
] as $row) {
    $db->execute('INSERT INTO "im_时间表" ("编号", "名称", "商品时间") VALUES (?,?,?)', $row);
}
$timePicker = makeSelectPage(\think\facade\Db::connect()->table('im_时间表'));
$result = runExecute($timePicker, [
    'showField' => '名称',
    'keyField'  => '编号',
    'orderBy'   => [['编号', 'ASC']],
    'custom'    => ['商品时间' => ['BETWEEN TIME', ['2024-01-01', '2024-02-01']]],
]);
check(
    $result['total'] === 2 && count($result['list']) === 2 && resultValues($result, '名称') === ['一月', '二月'],
    '中文时间字段BETWEEN TIME真实查询与计数列表一致'
);
$result = runExecute($timePicker, [
    'showField' => '名称',
    'keyField'  => '编号',
    'custom'    => ['商品时间' => ['> TIME', '2024-01-15']],
]);
check(
    $result['total'] === 2 && count($result['list']) === 2 && resultValues($result, '名称') === ['二月', '三月'],
    '中文时间字段>TIME真实查询与计数列表一致'
);

ob_end_clean();
foreach ($results['messages'] as $message) {
    echo $message . "\n";
}
echo "PASS: {$results['pass']}, FAIL: {$results['fail']}\n";
exit($results['fail'] > 0 ? 1 : 0);
