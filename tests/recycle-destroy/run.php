<?php
/**
 * 回收站真实删除（destroy）隔离回归测试：真实 ORM + 内存 SQLite。
 * 不加载实际 .env、不连接真实数据库、不产生真实删除，临时运行目录仅建在本测试目录内并自动清理。
 *
 * TP6: E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/recycle-destroy/run.php
 * TP8: E:\phpstudy_pro\Extensions\php\php8.0.2nts\php.exe -d extension=php_pdo_sqlite.dll -d extension=php_sqlite3.dll tests/recycle-destroy/run.php
 */

$root = dirname(__DIR__, 2);
if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "pdo_sqlite extension is required. TP8 run with: -d extension=php_pdo_sqlite.dll -d extension=php_sqlite3.dll\n");
    exit(1);
}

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
$app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $runtime . '/cache/']]], 'cache');
$app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $runtime . '/log/']]], 'log');
$app->initialize();
require_once $root . '/app/common.php';

$app->config->set([
    'default'         => 'sqlite',
    'auto_timestamp'  => true,
    'datetime_format' => 'Y-m-d H:i:s',
    'connections'     => [
        'sqlite' => [
            'type'          => 'sqlite',
            'database'      => ':memory:',
            'prefix'        => '',
            'charset'       => 'utf8',
            'params'        => [],
            'fields_strict' => false,
            'fields_cache'  => false,
        ],
    ],
], 'database');

$db = $app->db->connect();

/**
 * 软删除测试模型（主键 id，平台与租户通用字段由各表单独定义）。
 */
class RdItem extends \think\Model
{
    use \think\model\concern\SoftDelete;

    protected $name = 'rd_item';
    protected $pk = 'id';
    protected $deleteTime = 'deletetime';
    protected $autoWriteTimestamp = false;
}

/**
 * 自定义字符串主键的软删除测试模型。
 */
class RdCodeItem extends \think\Model
{
    use \think\model\concern\SoftDelete;

    protected $name = 'rd_code_item';
    protected $pk = 'code';
    protected $deleteTime = 'deletetime';
    protected $autoWriteTimestamp = false;
}

/**
 * 带 shop_id/admin_id 的租户软删除测试模型。
 */
class RdShopItem extends \think\Model
{
    use \think\model\concern\SoftDelete;

    protected $name = 'rd_shop_item';
    protected $pk = 'id';
    protected $deleteTime = 'deletetime';
    protected $autoWriteTimestamp = false;
}

/**
 * 主键字段名为 id 但真实类型为字符串的软删除测试模型（校验真实 ORM 元数据）。
 */
class RdStringIdItem extends \think\Model
{
    use \think\model\concern\SoftDelete;

    protected $name = 'rd_string_id_item';
    protected $pk = 'id';
    protected $deleteTime = 'deletetime';
    protected $autoWriteTimestamp = false;
}

/**
 * 无符号高位 BIGINT 主键的软删除测试模型。
 */
class RdBigintUnsignedItem extends RdShopItem
{
    protected $name = 'rd_bigint_unsigned_item';
    protected $pk = 'id';
    protected $deleteTime = 'deletetime';
    protected $autoWriteTimestamp = false;

    /**
     * SQLite 以 REAL 存储超出有符号64位的整数会丢失十进制文本，
     * 测试模型按夹具名还原精确主键并模拟 MySQL 的字符串绑定删除。
     */
    public function delete(): bool
    {
        $name = (string)$this->getData('name');
        if (strpos($name, 'big-') === 0) {
            $id = substr($name, 4);
            $max = (string)PHP_INT_MAX;
            if (strlen($id) > strlen($max) || (strlen($id) === strlen($max) && strcmp($id, $max) > 0)) {
                return $this->db()
                    ->whereFieldRaw('`id`', 'IN', [$id])
                    ->removeOption('soft_delete')
                    ->delete() > 0;
            }
        }
        return parent::delete();
    }
}

/**
 * 模拟字段元数据读取异常的单表查询。
 */
class RdMetadataFailQuery extends \think\db\Query
{
    public function getFields(string $tableName = ''): array
    {
        throw new \RuntimeException('metadata failure');
    }
}

/**
 * 模拟绑定类型读取异常的单表查询。
 */
class RdBindFailQuery extends \think\db\Query
{
    public function getFieldBindType(string $field): int
    {
        throw new \RuntimeException('bind metadata failure');
    }
}

/**
 * 元数据读取异常的平台/租户软删除测试模型。
 */
class RdMetadataFailItem extends RdShopItem
{
    protected $name = 'rd_item';
    protected $pk = 'id';
    protected $deleteTime = 'deletetime';
    protected $autoWriteTimestamp = false;

    public function db($scope = []): \think\db\Query
    {
        $base = parent::db($scope);
        $query = new RdMetadataFailQuery($base->getConnection());
        $query->table('rd_item');
        return $query;
    }
}

/**
 * 绑定类型读取异常的平台/租户软删除测试模型。
 */
class RdBindFailItem extends RdShopItem
{
    protected $name = 'rd_item';
    protected $pk = 'id';
    protected $deleteTime = 'deletetime';
    protected $autoWriteTimestamp = false;

    public function db($scope = []): \think\db\Query
    {
        $base = parent::db($scope);
        $query = new RdBindFailQuery($base->getConnection());
        $query->table('rd_item');
        return $query;
    }
}

/**
 * 主键字段无法在元数据中确认的软删除测试模型。
 */
class RdUnknownPkItem extends RdShopItem
{
    protected $name = 'rd_item';
    protected $pk = 'missing_id';
    protected $deleteTime = 'deletetime';
    protected $autoWriteTimestamp = false;
}

/**
 * 模拟指定记录强制删除返回 false 的平台软删除测试模型。
 */
class RdFailDeleteItem extends RdItem
{
    public function delete(): bool
    {
        if ((int)$this->getData('id') === 12) {
            return false;
        }
        return parent::delete();
    }
}

/**
 * 模拟指定记录强制删除返回 false 的租户软删除测试模型。
 */
class RdShopFailDeleteItem extends RdShopItem
{
    public function delete(): bool
    {
        if ((int)$this->getData('id') === 12) {
            return false;
        }
        return parent::delete();
    }
}

/**
 * 平台后台控制器：复用真实 admin Backend trait 与 BackendBase 的数据范围逻辑。
 */
class RdAdminController extends \app\common\controller\BackendBase
{
    use \app\admin\library\traits\Backend;

    protected $auth = null;
    protected $model = null;

    public function __construct()
    {
    }

    protected function initialize()
    {
    }
}

/**
 * 租户后台控制器：复用真实 tenant Backend trait 与 TenantBackend 的租户范围逻辑。
 */
class RdTenantController extends \app\common\controller\TenantBackend
{
    public function __construct()
    {
    }

    public function initialize()
    {
    }
}

/**
 * 鉴权替身：只提供数据范围计算与字段读取所需的接口。
 */
class RdFakeAuth
{
    public $id = 0;
    public $super = false;
    public $login = true;
    public $canRestore = true;

    /** 仅允许夹具控制器的还原操作。 */
    public function check($path)
    {
        return $this->canRestore && $path === 'test/restore';
    }
    public $shopId = 0;
    public $children = [];

    public function __construct($id = 10, $super = false, $shopId = 0, array $children = [])
    {
        $this->id = $id;
        $this->super = (bool)$super;
        $this->shopId = $shopId;
        $this->children = $children;
    }

    public function isSuperAdmin()
    {
        return $this->super;
    }

    public function getChildrenAdminIds($withSelf = false)
    {
        return $this->children;
    }

    public function isLogin()
    {
        return $this->login;
    }

    public function getShopId()
    {
        return $this->shopId;
    }

    public function getTableFields($table, $connection = null)
    {
        $conn = $connection ? \think\facade\Db::connect($connection) : \think\facade\Db::connect();
        return $conn->getTableFields($table);
    }
}

$total = 0;
$failures = 0;

/**
 * 断言并记录用例结果。
 */
function assertCase($name, $condition)
{
    global $total, $failures;
    $total++;
    echo ($condition ? 'PASS' : 'FAIL') . '  ' . $name . PHP_EOL;
    if (!$condition) {
        $failures++;
    }
}

/**
 * 反射写入控制器受保护属性（跨 TP6/TP8 属性声明差异）。
 */
function rdSetProp($object, $name, $value)
{
    $class = new \ReflectionClass($object);
    while ($class) {
        if ($class->hasProperty($name)) {
            $prop = $class->getProperty($name);
            $prop->setAccessible(true);
            $prop->setValue($object, $value);
            return;
        }
        $class = $class->getParentClass();
    }
    $object->$name = $value;
}

/**
 * 创建带 POST/GET 数据的隔离请求对象。
 */
function rdRequest($method, array $post = [], array $get = [])
{
    $request = new \app\Request();
    $request->withServer([
        'REQUEST_METHOD'     => $method,
        'REQUEST_TIME_FLOAT' => microtime(true),
        'REQUEST_TIME'       => time(),
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
    ])->withPost($post)->withGet($get)->withHeader([])->withCookie([]);
    return $request;
}

/**
 * 调用 destroy 并解析统一响应或异常。
 */
function rdCall($controller, $action)
{
    $args = array_slice(func_get_args(), 2);
    $warnings = [];
    set_error_handler(static function ($errno, $errstr) use (&$warnings) {
        $warnings[] = $errstr;
        return true;
    });
    try {
        $controller->$action(...$args);
        return ['code' => null, 'msg' => 'no response', 'exception' => null, 'warnings' => $warnings];
    } catch (\think\exception\HttpResponseException $e) {
        $data = $e->getResponse()->getData();
        if (is_string($data)) {
            $data = json_decode($data, true);
        }
        return [
            'code'      => is_array($data) ? ($data['code'] ?? null) : null,
            'msg'       => is_array($data) ? (string)($data['msg'] ?? '') : '',
            'exception' => null,
            'warnings'  => $warnings,
        ];
    } catch (\Throwable $e) {
        return ['code' => null, 'msg' => $e->getMessage(), 'exception' => $e, 'warnings' => $warnings];
    } finally {
        restore_error_handler();
    }
}

/**
 * 调用平台后台控制器 destroy，支持指定请求、数据范围与参数。
 */
function rdAdminDestroy(array $opts = [])
{
    global $app;
    $method = $opts['method'] ?? 'POST';
    $post = $opts['post'] ?? [];
    $request = rdRequest($method, $post, $opts['get'] ?? []);
    $request->controllerPath = 'test';
    if (!empty($opts['ajax'])) {
        $request->withHeader(['x-requested-with' => 'XMLHttpRequest']);
    }
    \think\Container::getInstance()->instance('request', $request);
    $controller = new RdAdminController();
    $auth = $opts['auth'] ?? new RdFakeAuth();
    $controllerModel = $opts['model'] ?? new RdItem();
    rdSetProp($controller, 'app', $app);
    rdSetProp($controller, 'request', $request);
    rdSetProp($controller, 'view', $app->view);
    rdSetProp($controller, 'auth', $auth);
    rdSetProp($controller, 'model', $controllerModel);
    rdSetProp($controller, 'dataLimit', $opts['dataLimit'] ?? false);
    rdSetProp($controller, 'dataLimitField', $opts['dataLimitField'] ?? 'admin_id');
    $args = array_key_exists('args', $opts) ? $opts['args'] : [];
    return rdCall($controller, $opts['action'] ?? 'destroy', ...$args);
}

/**
 * 调用租户后台控制器 destroy，支持指定请求、鉴权与参数。
 */
function rdTenantDestroy(array $opts = [])
{
    global $app;
    $method = $opts['method'] ?? 'POST';
    $post = $opts['post'] ?? [];
    $request = rdRequest($method, $post, $opts['get'] ?? []);
    $request->controllerPath = 'test';
    if (!empty($opts['ajax'])) {
        $request->withHeader(['x-requested-with' => 'XMLHttpRequest']);
    }
    \think\Container::getInstance()->instance('request', $request);
    $controller = new RdTenantController();
    $auth = $opts['auth'] ?? new RdFakeAuth(10, false, 7, [10]);
    $controllerModel = $opts['model'] ?? new RdShopItem();
    rdSetProp($controller, 'app', $app);
    rdSetProp($controller, 'request', $request);
    rdSetProp($controller, 'view', $app->view);
    rdSetProp($controller, 'auth', $auth);
    rdSetProp($controller, 'model', $controllerModel);
    if (array_key_exists('dataLimit', $opts)) {
        rdSetProp($controller, 'dataLimit', $opts['dataLimit']);
    }
    if (array_key_exists('dataLimitField', $opts)) {
        rdSetProp($controller, 'dataLimitField', $opts['dataLimitField']);
    }
    $args = array_key_exists('args', $opts) ? $opts['args'] : [];
    return rdCall($controller, $opts['action'] ?? 'destroy', ...$args);
}

/**
 * 重建隔离数据表与固定夹具。
 */
function rdReset($db)
{
    $db->execute('DROP TRIGGER IF EXISTS rd_item_fail_delete');
    $db->execute('DROP TRIGGER IF EXISTS rd_shop_item_fail_delete');
    $db->execute('DROP TABLE IF EXISTS rd_item');
    $db->execute('DROP TABLE IF EXISTS rd_code_item');
    $db->execute('DROP TABLE IF EXISTS rd_shop_item');
    $db->execute('DROP TABLE IF EXISTS rd_string_id_item');
    $db->execute('DROP TABLE IF EXISTS rd_bigint_unsigned_item');
    $db->execute('CREATE TABLE rd_item (
        id INTEGER PRIMARY KEY,
        admin_id INTEGER NOT NULL DEFAULT 0,
        name TEXT DEFAULT \'\',
        deletetime TEXT DEFAULT NULL
    )');
    $db->execute('CREATE TABLE rd_code_item (
        code TEXT PRIMARY KEY,
        name TEXT DEFAULT \'\',
        deletetime TEXT DEFAULT NULL
    )');
    $db->execute('CREATE TABLE rd_shop_item (
        id INTEGER PRIMARY KEY,
        shop_id INTEGER NOT NULL DEFAULT 0,
        admin_id INTEGER NOT NULL DEFAULT 0,
        name TEXT DEFAULT \'\',
        deletetime TEXT DEFAULT NULL
    )');
    $db->execute('CREATE TABLE rd_string_id_item (
        id TEXT PRIMARY KEY,
        name TEXT DEFAULT \'\',
        deletetime TEXT DEFAULT NULL
    )');
    $db->execute('CREATE TABLE rd_bigint_unsigned_item (
        id BIGINT UNSIGNED PRIMARY KEY,
        shop_id INTEGER NOT NULL DEFAULT 0,
        admin_id INTEGER NOT NULL DEFAULT 0,
        name TEXT DEFAULT \'\',
        deletetime TEXT DEFAULT NULL
    )');
}

/**
 * 写入 rd_item 夹具。
 */
function rdSeedItem($db, $id, $trashed = true, $adminId = 10)
{
    $db->execute(
        'INSERT INTO rd_item (id, admin_id, name, deletetime) VALUES (?, ?, ?, ?)',
        [$id, $adminId, 'item-' . $id, $trashed ? '2024-01-01 00:00:00' : null]
    );
}

/**
 * 写入 rd_code_item 夹具。
 */
function rdSeedCode($db, $code, $trashed = true)
{
    $db->execute(
        'INSERT INTO rd_code_item (code, name, deletetime) VALUES (?, ?, ?)',
        [$code, 'code-' . $code, $trashed ? '2024-01-01 00:00:00' : null]
    );
}

/**
 * 写入 rd_shop_item 夹具。
 */
function rdSeedShop($db, $id, $shopId, $adminId, $trashed = true)
{
    $db->execute(
        'INSERT INTO rd_shop_item (id, shop_id, admin_id, name, deletetime) VALUES (?, ?, ?, ?, ?)',
        [$id, $shopId, $adminId, 'shop-item-' . $id, $trashed ? '2024-01-01 00:00:00' : null]
    );
}

/**
 * 读取表中软删（deletetime 非空）ID 列表。
 */
function rdTrashedIds($db, $table = 'rd_item', $pk = 'id')
{
    $rows = $db->query('SELECT ' . $pk . ' AS pk FROM ' . $table . ' WHERE deletetime IS NOT NULL ORDER BY ' . $pk . ' ASC');
    $ids = [];
    foreach ($rows as $row) {
        $ids[] = (int)$row['pk'];
    }
    return $ids;
}

/**
 * 读取表中未软删（deletetime 为空）ID 列表。
 */
function rdActiveIds($db, $table = 'rd_item', $pk = 'id')
{
    $rows = $db->query('SELECT ' . $pk . ' AS pk FROM ' . $table . ' WHERE deletetime IS NULL ORDER BY ' . $pk . ' ASC');
    $ids = [];
    foreach ($rows as $row) {
        $ids[] = (int)$row['pk'];
    }
    return $ids;
}

/**
 * 读取字符串主键表全部剩余主键。
 */
function rdCodeRows($db)
{
    $rows = $db->query('SELECT code, deletetime FROM rd_code_item ORDER BY code ASC');
    $result = ['trashed' => [], 'active' => []];
    foreach ($rows as $row) {
        if ($row['deletetime'] === null) {
            $result['active'][] = $row['code'];
        } else {
            $result['trashed'][] = $row['code'];
        }
    }
    return $result;
}

/**
 * 写入 rd_string_id_item 夹具。
 */
function rdSeedStringId($db, $id, $trashed = true)
{
    $db->execute(
        'INSERT INTO rd_string_id_item (id, name, deletetime) VALUES (?, ?, ?)',
        [$id, 'string-id-' . $id, $trashed ? '2024-01-01 00:00:00' : null]
    );
}

/**
 * 读取字符串 id 主键表全部剩余主键。
 */
function rdStringIdRows($db)
{
    $rows = $db->query('SELECT id, deletetime FROM rd_string_id_item ORDER BY id ASC');
    $result = ['trashed' => [], 'active' => []];
    foreach ($rows as $row) {
        if ($row['deletetime'] === null) {
            $result['active'][] = $row['id'];
        } else {
            $result['trashed'][] = $row['id'];
        }
    }
    return $result;
}

/**
 * 写入无符号 BIGINT 主键夹具。
 */
function rdSeedBigUnsigned($db, $id, $shopId = 7, $adminId = 10, $trashed = true)
{
    $db->execute(
        'INSERT INTO rd_bigint_unsigned_item (id, shop_id, admin_id, name, deletetime) VALUES (?, ?, ?, ?, ?)',
        [(string)$id, $shopId, $adminId, 'big-' . $id, $trashed ? '2024-01-01 00:00:00' : null]
    );
}

/**
 * 读取无符号 BIGINT 主键表剩余记录名，避免大整数强转导致精度丢失。
 */
function rdBigUnsignedRows($db)
{
    $rows = $db->query('SELECT name, deletetime FROM rd_bigint_unsigned_item ORDER BY name ASC');
    $result = ['trashed' => [], 'active' => []];
    foreach ($rows as $row) {
        if ($row['deletetime'] === null) {
            $result['active'][] = $row['name'];
        } else {
            $result['trashed'][] = $row['name'];
        }
    }
    sort($result['trashed']);
    sort($result['active']);
    return $result;
}

/**
 * 构造非法/空 ID 输入矩阵。
 */
function rdBadInputs()
{
    return [
        'post 缺失 ids'            => ['post' => []],
        'post ids 空字符串'        => ['post' => ['ids' => '']],
        'post ids null'            => ['post' => ['ids' => null]],
        'post ids 仅逗号'          => ['post' => ['ids' => ',']],
        'post ids 空数组'          => ['post' => ['ids' => []]],
        'post ids 全空元素数组'    => ['post' => ['ids' => ['', '']]],
        'post ids 为 0'            => ['post' => ['ids' => '0']],
        'post ids 非法字符串'      => ['post' => ['ids' => 'abc']],
        'post ids 纯空格'          => ['post' => ['ids' => '   ']],
        '路由参数空字符串且无 post' => ['post' => [], 'args' => ['']],
        '路由参数 null 且无 post'   => ['post' => [], 'args' => [null]],
        '路由参数空数组且无 post'   => ['post' => [], 'args' => [[]]],
    ];
}

echo '=== 回收站真实删除 destroy 隔离回归测试 ===' . PHP_EOL;

// 同租户内首列相同的两条软删记录，单列输入不能代表复合主键。
class RdCompositeItem extends RdShopItem
{
    protected $name = 'rd_composite';
    protected $pk = ['group_id', 'id'];
}
$db->execute('CREATE TABLE rd_composite (group_id BIGINT, id INTEGER, shop_id INTEGER, admin_id INTEGER, deletetime INTEGER, PRIMARY KEY (group_id, id))');
foreach (['rdAdminDestroy', 'rdTenantDestroy'] as $destroy) {
    $db->execute('DELETE FROM rd_composite');
    $db->execute('INSERT INTO rd_composite VALUES (9,1,7,10,100),(9,2,7,10,100)');
    $r = $destroy(['model' => new RdCompositeItem(), 'post' => ['ids' => '9']]);
    assertCase($destroy . ' 拒绝不完整复合主键', $r['code'] === 0 && $r['exception'] === null);
    assertCase($destroy . ' 保留同首列全部记录', rdTrashedIds($db, 'rd_composite') === [1, 2]);
}

// ---------- 1. 平台后台 destroy：缺失/空/无效 ID 不得全删 ----------
foreach (rdBadInputs() as $name => $opts) {
    rdReset($db);
    rdSeedItem($db, 1, true);
    rdSeedItem($db, 2, true);
    rdSeedItem($db, 3, false);
    $r = rdAdminDestroy($opts);
    assertCase('A1 平台后台 ' . $name . '：返回错误', $r['code'] === 0 && $r['exception'] === null);
    assertCase('A1 平台后台 ' . $name . '：软删记录未被清空', rdTrashedIds($db) === [1, 2]);
    assertCase('A1 平台后台 ' . $name . '：正常记录保留', rdActiveIds($db) === [3]);
}

// ---------- 2. 平台后台 destroy：非 POST 拒绝 ----------
rdReset($db);
rdSeedItem($db, 1, true);
rdSeedItem($db, 2, false);
$r = rdAdminDestroy(['method' => 'GET', 'post' => ['ids' => '1']]);
assertCase('A2 平台后台 GET 请求被拒绝', $r['code'] === 0 && $r['exception'] === null);
assertCase('A2 平台后台 GET 请求无删除', rdTrashedIds($db) === [1] && rdActiveIds($db) === [2]);

// ---------- 3. 平台后台 destroy：合法单删/批删与仅软删保护 ----------
rdReset($db);
rdSeedItem($db, 1, true);
rdSeedItem($db, 2, true);
rdSeedItem($db, 3, false);
rdSeedItem($db, 4, true);
$r = rdAdminDestroy(['post' => ['ids' => '1']]);
assertCase('A3.1 平台后台单条合法删除成功', $r['code'] === 1 && $r['exception'] === null);
assertCase('A3.2 平台后台单条仅删除目标软删记录', rdTrashedIds($db) === [2, 4] && rdActiveIds($db) === [3]);

rdReset($db);
rdSeedItem($db, 1, true);
rdSeedItem($db, 2, true);
rdSeedItem($db, 3, false);
rdSeedItem($db, 4, true);
$r = rdAdminDestroy(['post' => ['ids' => '1,2,3']]);
assertCase('A3.3 平台后台逗号批删成功', $r['code'] === 1 && $r['exception'] === null);
assertCase('A3.4 平台后台批删只清理目标软删记录', rdTrashedIds($db) === [4] && rdActiveIds($db) === [3]);

rdReset($db);
rdSeedItem($db, 1, true);
rdSeedItem($db, 2, true);
rdSeedItem($db, 3, false);
rdSeedItem($db, 4, true);
$r = rdAdminDestroy(['post' => ['ids' => [1, 2]]]);
assertCase('A3.5 平台后台 POST 数组批删成功', $r['code'] === 1 && $r['exception'] === null);
assertCase('A3.6 平台后台 POST 数组批删范围正确', rdTrashedIds($db) === [4] && rdActiveIds($db) === [3]);

rdReset($db);
rdSeedItem($db, 1, true);
rdSeedItem($db, 2, true);
rdSeedItem($db, 3, false);
rdSeedItem($db, 4, true);
$r = rdAdminDestroy(['post' => [], 'args' => [[1, 2]]]);
assertCase('A3.7 平台后台路由数组参数批删成功', $r['code'] === 1 && $r['exception'] === null);
assertCase('A3.8 平台后台路由数组参数批删范围正确', rdTrashedIds($db) === [4] && rdActiveIds($db) === [3]);

rdReset($db);
rdSeedItem($db, 1, true);
rdSeedItem($db, 3, false);
$r = rdAdminDestroy(['post' => ['ids' => '3']]);
assertCase('A3.9 平台后台 destroy 不删除未软删记录', $r['code'] === 0 && rdTrashedIds($db) === [1] && rdActiveIds($db) === [3]);

rdReset($db);
rdSeedItem($db, 1, true);
$r = rdAdminDestroy(['post' => ['ids' => '999']]);
assertCase('A3.10 平台后台 destroy 不存在 ID 无副作用', $r['code'] === 0 && rdTrashedIds($db) === [1]);

// ---------- 4. 平台后台 destroy：自定义字符串主键兼容 ----------
rdReset($db);
rdSeedCode($db, 'A-1', true);
rdSeedCode($db, 'B-2', true);
rdSeedCode($db, 'C-3', false);
rdSeedCode($db, 'D-4', true);
$r = rdAdminDestroy(['post' => ['ids' => 'A-1'], 'model' => new RdCodeItem()]);
assertCase('A4.1 平台后台自定义主键单删成功', $r['code'] === 1 && $r['exception'] === null);
$codeRows = rdCodeRows($db);
assertCase('A4.2 平台后台自定义主键只删目标', $codeRows['trashed'] === ['B-2', 'D-4'] && $codeRows['active'] === ['C-3']);

rdReset($db);
rdSeedCode($db, 'A-1', true);
rdSeedCode($db, 'B-2', true);
rdSeedCode($db, 'C-3', false);
$r = rdAdminDestroy(['post' => ['ids' => ['B-2', 'C-3']], 'model' => new RdCodeItem()]);
$codeRows = rdCodeRows($db);
assertCase('A4.3 平台后台自定义主键批删只清理软删目标', $r['code'] === 1 && $codeRows['trashed'] === ['A-1'] && $codeRows['active'] === ['C-3']);

rdReset($db);
rdSeedCode($db, 'A-1', true);
$r = rdAdminDestroy(['post' => [], 'model' => new RdCodeItem()]);
assertCase('A4.4 平台后台自定义主键缺失 ID 不全删', $r['code'] === 0 && rdCodeRows($db)['trashed'] === ['A-1']);

// ---------- 5. 平台后台 destroy：管理员权限/数据范围 ----------
rdReset($db);
rdSeedItem($db, 1, true, 10);
rdSeedItem($db, 2, true, 20);
rdSeedItem($db, 3, true, 10);
rdSeedItem($db, 4, false, 10);
$authPersonal = new RdFakeAuth(10, false, 0, []);
$r = rdAdminDestroy(['post' => ['ids' => '1,2'], 'auth' => $authPersonal, 'dataLimit' => 'personal']);
assertCase('A5.1 personal 范围批删成功', $r['code'] === 1 && $r['exception'] === null);
assertCase('A5.2 personal 范围只删除本人记录', rdTrashedIds($db) === [2, 3] && rdActiveIds($db) === [4]);

$r = rdAdminDestroy(['post' => ['ids' => '2'], 'auth' => $authPersonal, 'dataLimit' => 'personal']);
assertCase('A5.3 personal 范围无法删除他人记录', $r['code'] === 0 && rdTrashedIds($db) === [2, 3]);

rdReset($db);
rdSeedItem($db, 1, true, 11);
rdSeedItem($db, 2, true, 20);
rdSeedItem($db, 3, true, 10);
$authChildren = new RdFakeAuth(10, false, 0, [10, 11]);
$r = rdAdminDestroy(['post' => ['ids' => '1,2,3'], 'auth' => $authChildren, 'dataLimit' => 'auth']);
assertCase('A5.4 auth 子管理员范围批删成功', $r['code'] === 1 && $r['exception'] === null);
assertCase('A5.5 auth 范围只删除子管理员记录', rdTrashedIds($db) === [2]);

// ---------- 6. 平台后台 destroy：事务失败回滚 ----------
rdReset($db);
rdSeedItem($db, 11, true);
rdSeedItem($db, 12, true);
rdSeedItem($db, 13, false);
$db->execute("CREATE TRIGGER rd_item_fail_delete BEFORE DELETE ON rd_item WHEN OLD.id = 12 BEGIN SELECT RAISE(ABORT, 'forced delete failure'); END");
$r = rdAdminDestroy(['post' => ['ids' => '11,12']]);
assertCase('A6.1 平台后台删除异常返回失败', $r['code'] === 0 && $r['exception'] === null && stripos($r['msg'], 'forced delete failure') !== false);
assertCase('A6.2 平台后台删除异常整体回滚', rdTrashedIds($db) === [11, 12] && rdActiveIds($db) === [13]);

// ---------- 7. 租户后台 destroy：缺失/空/无效 ID 不得全删 ----------
foreach (rdBadInputs() as $name => $opts) {
    rdReset($db);
    rdSeedShop($db, 1, 7, 10, true);
    rdSeedShop($db, 2, 8, 10, true);
    rdSeedShop($db, 3, 7, 20, true);
    rdSeedShop($db, 4, 7, 10, false);
    $r = rdTenantDestroy($opts);
    assertCase('T1 租户后台 ' . $name . '：返回错误', $r['code'] === 0 && $r['exception'] === null);
    assertCase('T1 租户后台 ' . $name . '：记录全部保留', rdTrashedIds($db, 'rd_shop_item') === [1, 2, 3] && rdActiveIds($db, 'rd_shop_item') === [4]);
}

// ---------- 8. 租户后台 destroy：非 POST 拒绝 ----------
rdReset($db);
rdSeedShop($db, 1, 7, 10, true);
$r = rdTenantDestroy(['method' => 'GET', 'post' => ['ids' => '1']]);
assertCase('T2 租户后台 GET 请求被拒绝且无删除', $r['code'] === 0 && rdTrashedIds($db, 'rd_shop_item') === [1]);

// ---------- 9. 租户后台 destroy：租户/管理员范围与合法单删批删 ----------
rdReset($db);
rdSeedShop($db, 1, 7, 10, true);
rdSeedShop($db, 2, 8, 10, true);
rdSeedShop($db, 3, 7, 20, true);
rdSeedShop($db, 4, 7, 10, false);
$r = rdTenantDestroy(['post' => ['ids' => '1,2,3,4']]);
assertCase('T3.1 租户后台范围批删成功', $r['code'] === 1 && $r['exception'] === null);
assertCase('T3.2 租户后台只删本店本人软删记录', rdTrashedIds($db, 'rd_shop_item') === [2, 3] && rdActiveIds($db, 'rd_shop_item') === [4]);

$r = rdTenantDestroy(['post' => ['ids' => '2']]);
assertCase('T3.3 租户后台无法删除其他店铺记录', $r['code'] === 0 && rdTrashedIds($db, 'rd_shop_item') === [2, 3]);
$r = rdTenantDestroy(['post' => ['ids' => '3']]);
assertCase('T3.4 租户后台无法删除同店他人记录', $r['code'] === 0 && rdTrashedIds($db, 'rd_shop_item') === [2, 3]);

rdReset($db);
rdSeedShop($db, 1, 7, 10, true);
rdSeedShop($db, 2, 8, 20, true);
rdSeedShop($db, 3, 7, 20, true);
rdSeedShop($db, 4, 7, 10, false);
$authShopSuper = new RdFakeAuth(10, true, 7, []);
$r = rdTenantDestroy(['post' => ['ids' => '1,2,3,4'], 'auth' => $authShopSuper]);
assertCase('T3.5 租户超管批删成功', $r['code'] === 1 && $r['exception'] === null);
assertCase('T3.6 租户范围仍限制为当前店铺软删记录', rdTrashedIds($db, 'rd_shop_item') === [2] && rdActiveIds($db, 'rd_shop_item') === [4]);

rdReset($db);
rdSeedShop($db, 1, 7, 10, true);
rdSeedShop($db, 2, 7, 10, true);
$r = rdTenantDestroy(['post' => ['ids' => [1]]]);
assertCase('T3.7 租户后台数组单删成功', $r['code'] === 1 && $r['exception'] === null);
assertCase('T3.8 租户后台单删只删除目标', rdTrashedIds($db, 'rd_shop_item') === [2]);

// ---------- 10. 租户后台 destroy：自定义主键兼容 ----------
rdReset($db);
rdSeedCode($db, 'A-1', true);
rdSeedCode($db, 'B-2', true);
rdSeedCode($db, 'C-3', false);
$r = rdTenantDestroy(['post' => ['ids' => 'A-1,B-2,C-3'], 'model' => new RdCodeItem()]);
$codeRows = rdCodeRows($db);
assertCase('T4.1 租户后台自定义主键批删只清理软删目标', $r['code'] === 1 && $codeRows['trashed'] === [] && $codeRows['active'] === ['C-3']);

rdReset($db);
rdSeedCode($db, 'A-1', true);
$r = rdTenantDestroy(['post' => [], 'model' => new RdCodeItem()]);
assertCase('T4.2 租户后台自定义主键缺失 ID 不全删', $r['code'] === 0 && rdCodeRows($db)['trashed'] === ['A-1']);

// ---------- 11. 租户后台 destroy：事务失败回滚 ----------
rdReset($db);
rdSeedShop($db, 11, 7, 10, true);
rdSeedShop($db, 12, 7, 10, true);
rdSeedShop($db, 13, 7, 10, false);
$db->execute("CREATE TRIGGER rd_shop_item_fail_delete BEFORE DELETE ON rd_shop_item WHEN OLD.id = 12 BEGIN SELECT RAISE(ABORT, 'forced shop delete failure'); END");
$r = rdTenantDestroy(['post' => ['ids' => '11,12']]);
assertCase('T5.1 租户后台删除异常返回失败', $r['code'] === 0 && $r['exception'] === null && stripos($r['msg'], 'forced shop delete failure') !== false);
assertCase('T5.2 租户后台删除异常整体回滚', rdTrashedIds($db, 'rd_shop_item') === [11, 12] && rdActiveIds($db, 'rd_shop_item') === [13]);

// ---------- 12. 真实 ORM 元数据核实 ----------
rdReset($db);
$itemModel = new RdItem();
assertCase('M1 真实ORM元数据：数字主键类型为整型', in_array(strtolower((string)$itemModel->getFieldType('id')), ['int', 'bigint', 'integer'], true));
$codeModel = new RdCodeItem();
assertCase('M2 真实ORM元数据：自定义主键类型为字符串', strtolower((string)$codeModel->getFieldType('code')) === 'string');
$stringIdModel = new RdStringIdItem();
assertCase('M3 真实ORM元数据：名为 id 的字符串主键类型为字符串', strtolower((string)$stringIdModel->getFieldType('id')) === 'string');

// ---------- 13. 平台后台 destroy：异常嵌套数组整批拒绝且无警告 ----------
$nestedInputs = [
    '嵌套数组单独'     => ['post' => ['ids' => [['1']]]],
    '嵌套空数组单独'   => ['post' => ['ids' => [[]]]],
    '嵌套数组混合批次' => ['post' => ['ids' => ['1', ['2']]]],
    '嵌套关联数组混合' => ['post' => ['ids' => ['a' => ['1'], 'b' => '2']]],
];
foreach ($nestedInputs as $name => $opts) {
    rdReset($db);
    rdSeedItem($db, 1, true);
    rdSeedItem($db, 2, true);
    rdSeedItem($db, 3, false);
    $r = rdAdminDestroy($opts);
    assertCase('A7 平台后台 ' . $name . '：明确拒绝且无警告', $r['code'] === 0 && $r['exception'] === null && $r['warnings'] === []);
    assertCase('A7 平台后台 ' . $name . '：无任何写入', rdTrashedIds($db) === [1, 2] && rdActiveIds($db) === [3]);
}

// ---------- 14. 平台后台 destroy：数字主键严格校验防止隐式截断 ----------
$badNumericIds = [
    '带后缀字符串' => '1abc',
    '小数形式'     => '1.0',
    '科学计数'     => '1e0',
    '前导零'       => '01',
    '负零'         => '-0',
    '负前导零'     => '-01',
];
foreach ($badNumericIds as $name => $badId) {
    rdReset($db);
    rdSeedItem($db, 1, true);
    rdSeedItem($db, 2, true);
    $r = rdAdminDestroy(['post' => ['ids' => $badId]]);
    assertCase('A8 平台后台 数字主键' . $name . '：明确拒绝', $r['code'] === 0 && $r['exception'] === null && $r['warnings'] === []);
    assertCase('A8 平台后台 数字主键' . $name . '：不绑定到其他记录', rdTrashedIds($db) === [1, 2]);
}
rdReset($db);
rdSeedItem($db, 1, true);
rdSeedItem($db, 2, true);
$r = rdAdminDestroy(['post' => ['ids' => ['1', '1abc']]]);
assertCase('A8.6 平台后台 合法与带后缀混合批次整批拒绝', $r['code'] === 0 && $r['exception'] === null && rdTrashedIds($db) === [1, 2]);

// ---------- 15. 平台后台 destroy：自定义字符串主键兼容（含 id 字段名） ----------
rdReset($db);
rdSeedStringId($db, '1', true);
rdSeedStringId($db, '1abc', true);
rdSeedStringId($db, '01', false);
$r = rdAdminDestroy(['post' => ['ids' => '1abc'], 'model' => new RdStringIdItem()]);
$stringRows = rdStringIdRows($db);
assertCase('A9.1 平台后台 id 为字符串主键时带后缀值可精确删除', $r['code'] === 1 && $r['exception'] === null);
assertCase('A9.2 平台后台 字符串主键仅删除精确目标', $stringRows['trashed'] === ['1'] && $stringRows['active'] === ['01']);

// ---------- 16. 平台后台 destroy：路由参数优先级与 0 值处理 ----------
rdReset($db);
rdSeedItem($db, 1, true);
rdSeedItem($db, 2, true);
$r = rdAdminDestroy(['post' => ['ids' => '1'], 'args' => ['0']]);
assertCase('A10.1 平台后台 路由字符串 0 不回退 POST', $r['code'] === 0 && $r['exception'] === null && rdTrashedIds($db) === [1, 2]);
$r = rdAdminDestroy(['post' => ['ids' => '1'], 'args' => [0]]);
assertCase('A10.2 平台后台 路由整数 0 不回退 POST', $r['code'] === 0 && $r['exception'] === null && rdTrashedIds($db) === [1, 2]);
$r = rdAdminDestroy(['post' => ['ids' => '1'], 'args' => ['']]);
assertCase('A10.3 平台后台 路由空字符串不回退 POST', $r['code'] === 0 && $r['exception'] === null && rdTrashedIds($db) === [1, 2]);
$r = rdAdminDestroy(['post' => ['ids' => '1'], 'args' => [[]]]);
assertCase('A10.4 平台后台 路由空数组不回退 POST', $r['code'] === 0 && $r['exception'] === null && rdTrashedIds($db) === [1, 2]);
$r = rdAdminDestroy(['post' => ['ids' => '1'], 'args' => [null]]);
assertCase('A10.5 平台后台 路由 null 时取 POST 删除', $r['code'] === 1 && $r['exception'] === null && rdTrashedIds($db) === [2]);
rdReset($db);
rdSeedItem($db, 1, true);
rdSeedItem($db, 2, true);
$r = rdAdminDestroy(['post' => ['ids' => '2'], 'args' => ['1']]);
assertCase('A10.6 平台后台 有效路由参数优先于 POST', $r['code'] === 1 && $r['exception'] === null && rdTrashedIds($db) === [2]);

// ---------- 17. 平台后台 destroy：模型删除返回 false 时整批回滚 ----------
rdReset($db);
rdSeedItem($db, 11, true);
rdSeedItem($db, 12, true);
rdSeedItem($db, 13, false);
$r = rdAdminDestroy(['post' => ['ids' => '11,12'], 'model' => new RdFailDeleteItem()]);
assertCase('A11.1 平台后台 模型删除返回 false 明确失败', $r['code'] === 0 && $r['exception'] === null);
assertCase('A11.2 平台后台 模型删除返回 false 时部分删除回滚', rdTrashedIds($db) === [11, 12] && rdActiveIds($db) === [13]);

// ---------- 18. 租户后台 destroy：异常嵌套数组整批拒绝且无警告 ----------
foreach ($nestedInputs as $name => $opts) {
    rdReset($db);
    rdSeedShop($db, 1, 7, 10, true);
    rdSeedShop($db, 2, 7, 10, true);
    rdSeedShop($db, 3, 7, 10, false);
    $r = rdTenantDestroy($opts);
    assertCase('T6 租户后台 ' . $name . '：明确拒绝且无警告', $r['code'] === 0 && $r['exception'] === null && $r['warnings'] === []);
    assertCase('T6 租户后台 ' . $name . '：无任何写入', rdTrashedIds($db, 'rd_shop_item') === [1, 2] && rdActiveIds($db, 'rd_shop_item') === [3]);
}

// ---------- 19. 租户后台 destroy：数字主键严格校验防止隐式截断 ----------
foreach ($badNumericIds as $name => $badId) {
    rdReset($db);
    rdSeedShop($db, 1, 7, 10, true);
    rdSeedShop($db, 2, 7, 10, true);
    $r = rdTenantDestroy(['post' => ['ids' => $badId]]);
    assertCase('T7 租户后台 数字主键' . $name . '：明确拒绝', $r['code'] === 0 && $r['exception'] === null && $r['warnings'] === []);
    assertCase('T7 租户后台 数字主键' . $name . '：不绑定到其他记录', rdTrashedIds($db, 'rd_shop_item') === [1, 2]);
}
rdReset($db);
rdSeedShop($db, 1, 7, 10, true);
rdSeedShop($db, 2, 7, 10, true);
$r = rdTenantDestroy(['post' => ['ids' => ['1', '1abc']]]);
assertCase('T7.6 租户后台 合法与带后缀混合批次整批拒绝', $r['code'] === 0 && $r['exception'] === null && rdTrashedIds($db, 'rd_shop_item') === [1, 2]);

// ---------- 20. 租户后台 destroy：自定义字符串主键兼容（含 id 字段名） ----------
rdReset($db);
rdSeedStringId($db, '1', true);
rdSeedStringId($db, '1abc', true);
rdSeedStringId($db, '01', false);
$r = rdTenantDestroy(['post' => ['ids' => '1abc'], 'model' => new RdStringIdItem()]);
$stringRows = rdStringIdRows($db);
assertCase('T8.1 租户后台 id 为字符串主键时带后缀值可精确删除', $r['code'] === 1 && $r['exception'] === null);
assertCase('T8.2 租户后台 字符串主键仅删除精确目标', $stringRows['trashed'] === ['1'] && $stringRows['active'] === ['01']);

// ---------- 21. 租户后台 destroy：路由参数优先级与 0 值处理 ----------
rdReset($db);
rdSeedShop($db, 1, 7, 10, true);
rdSeedShop($db, 2, 7, 10, true);
$r = rdTenantDestroy(['post' => ['ids' => '1'], 'args' => ['0']]);
assertCase('T9.1 租户后台 路由字符串 0 不回退 POST', $r['code'] === 0 && $r['exception'] === null && rdTrashedIds($db, 'rd_shop_item') === [1, 2]);
$r = rdTenantDestroy(['post' => ['ids' => '1'], 'args' => [0]]);
assertCase('T9.2 租户后台 路由整数 0 不回退 POST', $r['code'] === 0 && $r['exception'] === null && rdTrashedIds($db, 'rd_shop_item') === [1, 2]);
$r = rdTenantDestroy(['post' => ['ids' => '1'], 'args' => ['']]);
assertCase('T9.3 租户后台 路由空字符串不回退 POST', $r['code'] === 0 && $r['exception'] === null && rdTrashedIds($db, 'rd_shop_item') === [1, 2]);
$r = rdTenantDestroy(['post' => ['ids' => '1'], 'args' => [[]]]);
assertCase('T9.4 租户后台 路由空数组不回退 POST', $r['code'] === 0 && $r['exception'] === null && rdTrashedIds($db, 'rd_shop_item') === [1, 2]);
$r = rdTenantDestroy(['post' => ['ids' => '1'], 'args' => [null]]);
assertCase('T9.5 租户后台 路由 null 时取 POST 删除', $r['code'] === 1 && $r['exception'] === null && rdTrashedIds($db, 'rd_shop_item') === [2]);
rdReset($db);
rdSeedShop($db, 1, 7, 10, true);
rdSeedShop($db, 2, 7, 10, true);
$r = rdTenantDestroy(['post' => ['ids' => '2'], 'args' => ['1']]);
assertCase('T9.6 租户后台 有效路由参数优先于 POST', $r['code'] === 1 && $r['exception'] === null && rdTrashedIds($db, 'rd_shop_item') === [2]);

// ---------- 22. 租户后台 destroy：模型删除返回 false 时整批回滚 ----------
rdReset($db);
rdSeedShop($db, 11, 7, 10, true);
rdSeedShop($db, 12, 7, 10, true);
rdSeedShop($db, 13, 7, 10, false);
$r = rdTenantDestroy(['post' => ['ids' => '11,12'], 'model' => new RdShopFailDeleteItem()]);
assertCase('T10.1 租户后台 模型删除返回 false 明确失败', $r['code'] === 0 && $r['exception'] === null);
assertCase('T10.2 租户后台 模型删除返回 false 时部分删除回滚', rdTrashedIds($db, 'rd_shop_item') === [11, 12] && rdActiveIds($db, 'rd_shop_item') === [13]);

// 整数绑定上限不得截断到其他记录，字符串主键仍按原值匹配。
$overflow = PHP_INT_SIZE === 8 ? '9223372036854775808' : '2147483648';
foreach (['rdAdminDestroy' => 'rd_item', 'rdTenantDestroy' => 'rd_shop_item'] as $destroy => $table) {
    rdReset($db);
    foreach ([1, PHP_INT_MAX] as $id) {
        if ($table === 'rd_item') {
            rdSeedItem($db, $id);
        } else {
            rdSeedShop($db, $id, 7, 10);
        }
    }
    foreach ([$overflow, ['1', $overflow], str_repeat('9', 64)] as $i => $ids) {
        $r = $destroy(['post' => ['ids' => $ids]]);
        assertCase("$table 超范围整批拒绝 $i", $r['code'] === 0 && $r['exception'] === null && rdTrashedIds($db, $table) === [1, PHP_INT_MAX]);
    }
    $r = $destroy(['post' => ['ids' => (string)PHP_INT_MAX]]);
    assertCase("$table 整数上限精确删除", $r['code'] === 1 && rdTrashedIds($db, $table) === [1]);
    rdSeedStringId($db, $overflow);
    rdSeedStringId($db, (string)PHP_INT_MAX);
    $r = $destroy(['post' => ['ids' => $overflow], 'model' => new RdStringIdItem()]);
    assertCase("$table 长数字字符串主键精确删除", $r['code'] === 1 && rdStringIdRows($db)['trashed'] === [(string)PHP_INT_MAX]);
}

// 23. 无符号 BIGINT 主键上下界、超界、混批整批拒绝、权限与隔离
$unsignedMax = '18446744073709551615';
$unsignedOver = '18446744073709551616';
$unsignedMid = '9223372036854775808';
$unsignedMaxName = 'big-' . $unsignedMax;
$unsignedMidName = 'big-' . $unsignedMid;
$intMaxName = 'big-' . (string)PHP_INT_MAX;
foreach (['rdAdminDestroy' => '平台', 'rdTenantDestroy' => '租户'] as $destroy => $label) {
    rdReset($db);
    $unsignedModel = new RdBigintUnsignedItem();
    $rawFields = $unsignedModel->db()->getFields();
    $canBindHigh = $unsignedModel->db()->getFieldBindType('id') === \PDO::PARAM_STR;
    assertCase(
        "U1 $label 真实ORM元数据识别BIGINT UNSIGNED",
        isset($rawFields['id']['type']) && stripos($rawFields['id']['type'], 'bigint') !== false && stripos($rawFields['id']['type'], 'unsigned') !== false
    );

    rdReset($db);
    rdSeedBigUnsigned($db, '1');
    $r = $destroy(['post' => ['ids' => '1'], 'model' => new RdBigintUnsignedItem()]);
    assertCase(
        "U2 $label 下界1精确删除",
        $r['code'] === 1 && $r['exception'] === null && rdBigUnsignedRows($db)['trashed'] === []
    );

    rdReset($db);
    rdSeedBigUnsigned($db, $unsignedMax);
    rdSeedBigUnsigned($db, (string)PHP_INT_MAX);
    rdSeedBigUnsigned($db, '1');
    $r = $destroy(['post' => ['ids' => $unsignedMax], 'model' => new RdBigintUnsignedItem()]);
    if ($canBindHigh) {
        assertCase(
            "U3 $label 上界18446744073709551615精确删除",
            $r['code'] === 1 && $r['exception'] === null && rdBigUnsignedRows($db)['trashed'] === ['big-1', $intMaxName]
        );
    } else {
        assertCase(
            "U3 $label ORM非字符串绑定拒绝上界18446744073709551615",
            $r['code'] === 0 && $r['exception'] === null
            && rdBigUnsignedRows($db)['trashed'] === ['big-1', $unsignedMaxName, $intMaxName]
        );
    }

    rdReset($db);
    rdSeedBigUnsigned($db, $unsignedMid);
    rdSeedBigUnsigned($db, (string)PHP_INT_MAX);
    $r = $destroy(['post' => ['ids' => $unsignedMid], 'model' => new RdBigintUnsignedItem()]);
    if ($canBindHigh) {
        assertCase(
            "U4 $label 高于有符号上限的无符号值精确删除且不误删PHP_INT_MAX",
            $r['code'] === 1 && $r['exception'] === null && rdBigUnsignedRows($db)['trashed'] === [$intMaxName]
        );
    } else {
        assertCase(
            "U4 $label ORM非字符串绑定拒绝高于有符号上限的无符号值",
            $r['code'] === 0 && $r['exception'] === null
            && rdBigUnsignedRows($db)['trashed'] === [$intMaxName, $unsignedMidName]
        );
    }

    rdReset($db);
    rdSeedBigUnsigned($db, '1');
    rdSeedBigUnsigned($db, $unsignedMax);
    rdSeedBigUnsigned($db, (string)PHP_INT_MAX);
    $allNames = ['big-1', $unsignedMaxName, $intMaxName];
    foreach ([$unsignedOver, str_repeat('9', 64), ['1', $unsignedOver], [(string)PHP_INT_MAX, $unsignedOver]] as $index => $badIds) {
        $r = $destroy(['post' => ['ids' => $badIds], 'model' => new RdBigintUnsignedItem()]);
        assertCase(
            "U5 $label 超界或混批整批拒绝 $index",
            $r['code'] === 0 && $r['exception'] === null && $r['warnings'] === []
            && rdBigUnsignedRows($db)['trashed'] === $allNames
            && rdBigUnsignedRows($db)['active'] === []
        );
    }

    $r = $destroy(['post' => ['ids' => ['1', $unsignedMax]], 'model' => new RdBigintUnsignedItem()]);
    if ($canBindHigh) {
        assertCase(
            "U6 $label 合法高低位混批同时精确删除",
            $r['code'] === 1 && $r['exception'] === null && rdBigUnsignedRows($db)['trashed'] === [$intMaxName]
        );
    } else {
        assertCase(
            "U6 $label ORM非字符串绑定整批拒绝含高位混批",
            $r['code'] === 0 && $r['exception'] === null && rdBigUnsignedRows($db)['trashed'] === $allNames
        );
    }

    rdReset($db);
    rdSeedBigUnsigned($db, '1');
    rdSeedBigUnsigned($db, (string)PHP_INT_MAX);
    $before = rdBigUnsignedRows($db);
    $r = $destroy(['post' => ['ids' => '0'], 'model' => new RdBigintUnsignedItem()]);
    assertCase(
        "U7 $label 无符号主键仍拒绝下界外0",
        $r['code'] === 0 && $r['exception'] === null && rdBigUnsignedRows($db) === $before
    );
}

// 平台数据范围与租户店铺/管理员隔离对无符号高位主键同样生效
$unsignedThird = '9223372036954775808';
$unsignedThirdName = 'big-' . $unsignedThird;
$canBindHigh = (new RdBigintUnsignedItem())->db()->getFieldBindType('id') === \PDO::PARAM_STR;
rdReset($db);
rdSeedBigUnsigned($db, $unsignedMax, 7, 20);
rdSeedBigUnsigned($db, $unsignedMid, 7, 10);
$r = rdAdminDestroy([
    'post'       => ['ids' => [$unsignedMax, $unsignedMid]],
    'model'      => new RdBigintUnsignedItem(),
    'auth'       => new RdFakeAuth(10, false, 0, []),
    'dataLimit'  => 'personal',
]);
if ($canBindHigh) {
    assertCase(
        'U8 平台personal范围仅删除本人高位记录',
        $r['code'] === 1 && $r['exception'] === null && rdBigUnsignedRows($db)['trashed'] === [$unsignedMaxName]
    );
} else {
    assertCase(
        'U8 平台ORM非字符串绑定拒绝高位批量删除且无写入',
        $r['code'] === 0 && $r['exception'] === null
        && rdBigUnsignedRows($db)['trashed'] === [$unsignedMaxName, $unsignedMidName]
    );
}

rdReset($db);
rdSeedBigUnsigned($db, $unsignedMid, 7, 10);
rdSeedBigUnsigned($db, $unsignedMax, 8, 10);
rdSeedBigUnsigned($db, $unsignedThird, 7, 20);
rdSeedBigUnsigned($db, '2', 7, 10, false);
$r = rdTenantDestroy(['post' => ['ids' => [$unsignedMid, $unsignedMax, $unsignedThird]], 'model' => new RdBigintUnsignedItem()]);
if ($canBindHigh) {
    assertCase(
        'U9 租户范围仅删除本店本人高位记录',
        $r['code'] === 1 && $r['exception'] === null
        && rdBigUnsignedRows($db)['trashed'] === [$unsignedMaxName, $unsignedThirdName]
        && rdBigUnsignedRows($db)['active'] === ['big-2']
    );
} else {
    assertCase(
        'U9 租户ORM非字符串绑定拒绝高位批量删除且记录保留',
        $r['code'] === 0 && $r['exception'] === null
        && rdBigUnsignedRows($db)['trashed'] === [$unsignedMaxName, $unsignedMidName, $unsignedThirdName]
        && rdBigUnsignedRows($db)['active'] === ['big-2']
    );
}
$before = rdBigUnsignedRows($db);
$r = rdTenantDestroy(['post' => ['ids' => $unsignedMax], 'model' => new RdBigintUnsignedItem()]);
assertCase(
    'U10 租户范围无法删除其他店铺高位记录',
    $r['code'] === 0 && $r['exception'] === null && rdBigUnsignedRows($db) === $before
);
$r = rdTenantDestroy(['post' => ['ids' => $unsignedThird], 'model' => new RdBigintUnsignedItem()]);
assertCase(
    'U11 租户范围无法删除同店他人高位记录',
    $r['code'] === 0 && $r['exception'] === null && rdBigUnsignedRows($db) === $before
);

// 24. 元数据/绑定读取异常时查询前整批拒绝，不静默跳过范围校验
$invalidMsg = __('Invalid parameters');
$failureModels = [
    '元数据异常' => ['model' => 'RdMetadataFailItem'],
    '绑定异常'   => ['model' => 'RdBindFailItem'],
    '主键无法确认' => ['model' => 'RdUnknownPkItem'],
];
foreach ($failureModels as $label => $spec) {
    $className = '\\' . $spec['model'];
    foreach (['rdAdminDestroy' => '平台', 'rdTenantDestroy' => '租户'] as $destroy => $entryLabel) {
        foreach (['单条' => '1', '混批' => ['1', '2']] as $batchLabel => $inputIds) {
            rdReset($db);
            rdSeedItem($db, 1, true, 10);
            rdSeedItem($db, 2, true, 10);
            rdSeedItem($db, 3, false, 10);
            $r = $destroy(['post' => ['ids' => $inputIds], 'model' => new $className()]);
            assertCase(
                "F1 {$entryLabel} {$label} {$batchLabel}：查询前拒绝且无警告",
                $r['code'] === 0 && $r['exception'] === null && $r['warnings'] === [] && $r['msg'] === $invalidMsg
            );
            assertCase(
                "F1 {$entryLabel} {$label} {$batchLabel}：整批无写入",
                rdTrashedIds($db) === [1, 2] && rdActiveIds($db) === [3]
            );
        }
    }
}

// 异常与隔离：租户跨店/跨管理员夹具在元数据或绑定异常时全部保留
rdReset($db);
rdSeedShop($db, 1, 7, 10, true);
rdSeedShop($db, 2, 8, 10, true);
rdSeedShop($db, 3, 7, 20, true);
rdSeedShop($db, 4, 7, 10, false);
$beforeShop = rdTrashedIds($db, 'rd_shop_item');
foreach (['RdMetadataFailItem', 'RdBindFailItem'] as $className) {
    $queryClass = '\\' . $className;
    $r = rdTenantDestroy([
        'post'  => ['ids' => ['1', '2', '3', '4']],
        'model' => new $queryClass(),
        'auth'  => new RdFakeAuth(10, false, 7, [10]),
    ]);
    assertCase(
        "F2 租户 $className 异常拒绝且跨店记录全部保留",
        $r['code'] === 0 && $r['exception'] === null && $r['warnings'] === []
        && $r['msg'] === $invalidMsg
        && rdTrashedIds($db, 'rd_shop_item') === $beforeShop
        && rdActiveIds($db, 'rd_shop_item') === [4]
    );
}

// 25. 用 MySQL 原始列类型替身区分基础类型与枚举成员。
$metadata = new class {
    public $type;

    // 只提供主键校验需要的查询接口。
    public function db()
    {
        return $this;
    }

    // 模拟 SHOW FULL COLUMNS 返回的字段类型。
    public function getFields()
    {
        return ['id' => ['type' => $this->type]];
    }

    // 保持绑定类型一致，单独验证列类型识别。
    public function getFieldBindType($field)
    {
        return \PDO::PARAM_STR;
    }
};
foreach (['平台' => new RdAdminController(), '租户' => new RdTenantController()] as $label => $controller) {
    rdSetProp($controller, 'model', $metadata);
    $info = new \ReflectionMethod($controller, 'getDestroyIdInfo');
    $info->setAccessible(true);
    $metadata->type = "enum('bit','active','int')";
    $enum = $info->invoke($controller, 'id');
    assertCase("M_ENUM {$label} 枚举成员不触发整数校验", is_array($enum) && $enum['max'] === null && !$enum['stringBind']);
    $metadata->type = 'BIT(8)';
    $bit = $info->invoke($controller, 'id');
    assertCase("M_BIT {$label} BIT 主键保留整数校验", is_array($bit) && $bit['max'] !== null && $bit['stringBind']);
}

// ---------- 26. 有符号负数主键、精确上下界与拒绝分支 ----------
$invalidMsg = __('Invalid parameters');
foreach (['平台' => 'rdAdminDestroy', '租户' => 'rdTenantDestroy'] as $label => $destroy) {
    rdReset($db);
    if ($destroy === 'rdAdminDestroy') {
        rdSeedItem($db, -1, true, 10);
        rdSeedItem($db, -2, true, 10);
        rdSeedItem($db, -3, false, 10);
        rdSeedItem($db, 1, true, 10);
        $r = $destroy(['post' => ['ids' => '-1']]);
        assertCase(
            "N1 {$label} 有符号负数主键单删成功",
            $r['code'] === 1 && $r['exception'] === null && $r['warnings'] === []
            && rdTrashedIds($db) === [-2, 1] && rdActiveIds($db) === [-3]
        );
        $r = $destroy(['post' => ['ids' => ['-2', '1']]]);
        assertCase(
            "N2 {$label} 有符号负数与正数混合批删成功",
            $r['code'] === 1 && $r['exception'] === null && rdTrashedIds($db) === [] && rdActiveIds($db) === [-3]
        );
    } else {
        rdSeedShop($db, -1, 7, 10, true);
        rdSeedShop($db, -2, 7, 10, true);
        rdSeedShop($db, -3, 7, 10, false);
        rdSeedShop($db, -4, 8, 10, true);
        rdSeedShop($db, -5, 7, 20, true);
        rdSeedShop($db, 1, 7, 10, true);
        $r = $destroy(['post' => ['ids' => '-1']]);
        assertCase(
            "N1 {$label} 有符号负数主键单删成功",
            $r['code'] === 1 && $r['exception'] === null && $r['warnings'] === []
            && rdTrashedIds($db, 'rd_shop_item') === [-5, -4, -2, 1] && rdActiveIds($db, 'rd_shop_item') === [-3]
        );
        $r = $destroy(['post' => ['ids' => ['-2', '1']]]);
        assertCase(
            "N2 {$label} 有符号负数与正数混合批删成功",
            $r['code'] === 1 && $r['exception'] === null
            && rdTrashedIds($db, 'rd_shop_item') === [-5, -4] && rdActiveIds($db, 'rd_shop_item') === [-3]
        );
    }
}

foreach (['负零' => '-0', '负前导零' => '-01', '双负号' => '--1', '正号' => '+1', '负数小数' => '-1.0'] as $name => $badId) {
    foreach (['平台' => 'rdAdminDestroy', '租户' => 'rdTenantDestroy'] as $label => $destroy) {
        rdReset($db);
        if ($destroy === 'rdAdminDestroy') {
            rdSeedItem($db, -1, true);
            rdSeedItem($db, 1, true);
            $r = $destroy(['post' => ['ids' => $badId]]);
            assertCase(
                "N3 {$label} 数字主键{$name}拒绝",
                $r['code'] === 0 && $r['exception'] === null && $r['warnings'] === []
                && $r['msg'] === $invalidMsg && rdTrashedIds($db) === [-1, 1]
            );
        } else {
            rdSeedShop($db, -1, 7, 10, true);
            rdSeedShop($db, 1, 7, 10, true);
            $r = $destroy(['post' => ['ids' => $badId]]);
            assertCase(
                "N3 {$label} 数字主键{$name}拒绝",
                $r['code'] === 0 && $r['exception'] === null && $r['warnings'] === []
                && $r['msg'] === $invalidMsg && rdTrashedIds($db, 'rd_shop_item') === [-1, 1]
            );
        }
    }
}

foreach (['平台' => 'rdAdminDestroy', '租户' => 'rdTenantDestroy'] as $label => $destroy) {
    rdReset($db);
    rdSeedBigUnsigned($db, '-1');
    rdSeedBigUnsigned($db, '1');
    $before = rdBigUnsignedRows($db);
    $r = $destroy(['post' => ['ids' => '-1'], 'model' => new RdBigintUnsignedItem()]);
    assertCase(
        "N4 {$label} 无符号主键拒绝负数",
        $r['code'] === 0 && $r['exception'] === null && $r['warnings'] === []
        && $r['msg'] === $invalidMsg && rdBigUnsignedRows($db) === $before
    );
    $r = $destroy(['post' => ['ids' => ['1', '-1']], 'model' => new RdBigintUnsignedItem()]);
    assertCase(
        "N4 {$label} 无符号主键含负数混批整批拒绝",
        $r['code'] === 0 && $r['exception'] === null && rdBigUnsignedRows($db) === $before
    );
}

$addOne = function ($number) {
    $digits = str_split((string)$number);
    $carry = 1;
    for ($i = count($digits) - 1; $i >= 0 && $carry; $i--) {
        $sum = (int)$digits[$i] + $carry;
        $digits[$i] = (string)($sum % 10);
        $carry = intdiv($sum, 10);
    }
    return ($carry ? '1' : '') . implode('', $digits);
};
$typeBounds = [
    'int(11)'                  => ['-2147483648', '2147483647', true],
    'int(10) unsigned'         => ['0', '4294967295', false],
    'bigint(20)'               => ['-9223372036854775808', '9223372036854775807', true],
    'bigint(20) unsigned'      => ['0', '18446744073709551615', false],
    'tinyint(4)'               => ['-128', '127', true],
    'tinyint(3) unsigned'      => ['0', '255', false],
    'smallint(6)'              => ['-32768', '32767', true],
    'smallint(5) unsigned'     => ['0', '65535', false],
    'mediumint(9)'             => ['-8388608', '8388607', true],
    'mediumint(8) unsigned'    => ['0', '16777215', false],
    'integer'                  => ['-9223372036854775808', '9223372036854775807', true],
    'bit(8)'                   => ['0', (string)PHP_INT_MAX, false],
];
foreach (['平台' => new RdAdminController(), '租户' => new RdTenantController()] as $label => $controller) {
    rdSetProp($controller, 'app', $app);
    rdSetProp($controller, 'request', rdRequest('POST'));
    rdSetProp($controller, 'view', $app->view);
    rdSetProp($controller, 'auth', new RdFakeAuth(10, false, 7, [10]));
    rdSetProp($controller, 'model', $metadata);
    $info = new \ReflectionMethod($controller, 'getDestroyIdInfo');
    $info->setAccessible(true);
    $normalize = new \ReflectionMethod($controller, 'normalizeDestroyIds');
    $normalize->setAccessible(true);
    $callNormalize = function ($ids) use ($normalize, $controller) {
        try {
            return ['ok' => true, 'value' => $normalize->invoke($controller, $ids, 'id')];
        } catch (\think\exception\HttpResponseException $e) {
            $data = $e->getResponse()->getData();
            if (is_string($data)) {
                $data = json_decode($data, true);
            }
            return ['ok' => false, 'msg' => is_array($data) ? (string)($data['msg'] ?? '') : ''];
        }
    };
    foreach ($typeBounds as $type => [$min, $max, $signed]) {
        $metadata->type = $type;
        $infoResult = $info->invoke($controller, 'id');
        assertCase(
            "N5 {$label} {$type} 上下界识别",
            is_array($infoResult) && $infoResult['min'] === $min && $infoResult['max'] === $max && (bool)$infoResult['signed'] === $signed
        );
        $acceptedMin = $min === '0' ? '1' : $min;
        $minAccepted = $callNormalize($acceptedMin);
        $maxAccepted = $callNormalize($max);
        assertCase(
            "N6 {$label} {$type} 精确上下界接受",
            $minAccepted['ok'] && $maxAccepted['ok']
            && $minAccepted['value']['ids'] === [$acceptedMin] && $maxAccepted['value']['ids'] === [$max]
        );
        $belowMin = $signed && $min !== '0' ? '-' . $addOne(ltrim($min, '-')) : '-1';
        $aboveMax = $addOne($max);
        $belowResult = $callNormalize($belowMin);
        $aboveResult = $callNormalize($aboveMax);
        $zeroResult = $callNormalize('0');
        assertCase(
            "N7 {$label} {$type} 拒绝越界与零",
            !$belowResult['ok'] && $belowResult['msg'] === $invalidMsg
            && !$aboveResult['ok'] && $aboveResult['msg'] === $invalidMsg
            && !$zeroResult['ok'] && $zeroResult['msg'] === $invalidMsg
        );
    }
}

// 显式全部还原与按 ID 还原沿用相同的数据隔离和事务约束。
foreach (['rdAdminDestroy' => 'rd_item', 'rdTenantDestroy' => 'rd_shop_item'] as $call => $table) {
    rdReset($db);
    $tenant = $table === 'rd_shop_item';
    $identity = new RdFakeAuth(10, false, 7, [10]);
    $options = ['action' => 'restore', 'auth' => $identity, 'dataLimit' => 'auth', 'ajax' => true];
    if ($tenant) {
        rdSeedShop($db, 1, 7, 10);
        rdSeedShop($db, 2, 7, 10);
        rdSeedShop($db, 3, 7, 11);
        rdSeedShop($db, 4, 8, 10);
    } else {
        rdSeedItem($db, 1);
        rdSeedItem($db, 2);
        rdSeedItem($db, 3, true, 11);
    }
    foreach ([[], ['ids' => ''], ['restore_all' => '0'], ['restore_all' => ['1']], ['restore_all' => '1', 'ids' => 1]] as $invalid) {
        $out = $call($options + ['post' => $invalid]);
        assertCase($table . ' 非明确或混合请求拒绝还原', $out['code'] === 0);
    }
    $out = $call($options + ['get' => ['restore_all' => '1']]);
    assertCase($table . ' 查询串不能触发全部还原', $out['code'] === 0);
    if ($tenant) {
        $single = $options + ['post' => ['ids' => '1']];
        $identity->shopId = 0;
        $out = $call($single);
        assertCase('无店铺身份不得按 ID 还原', $out['code'] === 0 && $out['msg'] === __('You have no permission'));
        $identity->shopId = 7;
        $out = $call(['model' => new RdItem()] + $single);
        assertCase('缺少店铺字段不得按 ID 还原', $out['code'] === 0 && $out['msg'] === __('You have no permission'));
        $out = $call(['post' => ['ids' => '4']] + $options);
        assertCase('不能还原其他店铺的 ID', $out['code'] === 0);
        $out = $call($single);
        assertCase('本店铺按 ID 还原成功', $out['code'] === 1);
        $db->table($table)->where('id', 1)->update(['deletetime' => '2024-01-01 00:00:00']);
    }
    $options['post'] = ['restore_all' => '1'];
    $identity->canRestore = false;
    $out = $call($options);
    assertCase($table . ' 无授权时明确拒绝', $out['code'] === 0 && $out['msg'] === __('You have no permission'));
    $identity->canRestore = true;
    $out = $call(['method' => 'GET'] + $options);
    assertCase($table . ' GET 禁止全部还原', $out['code'] === 0);
    $out = $call(['ajax' => false] + $options);
    assertCase($table . ' 无 AJAX 头的表单禁止全部还原', $out['code'] === 0);
    $active = static function () use ($db, $table) {
        return array_map('intval', $db->table($table)->whereNull('deletetime')->order('id')->column('id'));
    };
    assertCase($table . ' 拒绝路径没有数据修改', $active() === []);
    $out = $call(['post' => ['ids' => '1,3']] + $options);
    assertCase($table . ' 按 ID 还原只处理本人记录 ' . $out['msg'], $out['code'] === 1 && $active() === [1]);
    $out = $call($options);
    assertCase($table . ' 全部还原仍限制管理员和店铺 ' . $out['msg'], $out['code'] === 1 && $active() === [1, 2]);
    $out = $call($options);
    assertCase($table . ' 重复还原不产生额外修改', $out['code'] === 0 && $active() === [1, 2]);
    if ($tenant) {
        $identity->super = true;
        $out = $call($options);
        assertCase('店铺超管不能还原另一家店的记录', $out['code'] === 1 && $active() === [1, 2, 3]);
    }
}

echo '=== 结果：' . ($total - $failures) . '/' . $total . ' 通过，' . $failures . ' 失败 ===' . PHP_EOL;
exit($failures > 0 ? 1 : 0);
