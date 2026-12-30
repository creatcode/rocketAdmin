<?php
/**
 * 角色组删除与会员规则校验隔离测试（ThinkPHP 6）
 * 运行：E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/role-rules/run.php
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

$app = new \think\App($runtime);
$app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $runtime . '/cache/']]], 'cache');
$app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $runtime . '/log/']]], 'log');
$app->initialize();
require_once $root . '/app/common.php';
set_exception_handler(static function (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL);
    exit(1);
});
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

function resetSchema($db)
{
    $db->execute('DROP TABLE IF EXISTS im_auth_group');
    $db->execute('DROP TABLE IF EXISTS im_auth_group_access');
    $db->execute('DROP TABLE IF EXISTS im_user_rule');
    $db->execute('CREATE TABLE im_auth_group (id INTEGER PRIMARY KEY AUTOINCREMENT, pid INTEGER NOT NULL DEFAULT 0, name TEXT, rules TEXT, status TEXT DEFAULT \'normal\', createtime INTEGER, updatetime INTEGER)');
    $db->execute('CREATE TABLE im_auth_group_access (uid INTEGER, group_id INTEGER)');
    $db->execute('CREATE TABLE im_user_rule (id INTEGER PRIMARY KEY AUTOINCREMENT, pid INTEGER DEFAULT NULL, name TEXT COLLATE NOCASE, title TEXT, remark TEXT, ismenu INTEGER DEFAULT 0, createtime INTEGER, updatetime INTEGER, weigh INTEGER DEFAULT 0, status TEXT DEFAULT \'normal\')');
}

function seedGroups($db)
{
    $db->execute("INSERT INTO im_auth_group (id, pid, name, rules, status, createtime, updatetime) VALUES
        (1, 0, 'Root', '*', 'normal', 0, 0),
        (2, 1, 'MemberGroup', '*', 'normal', 0, 0),
        (3, 1, 'ParentGroup', '*', 'normal', 0, 0),
        (4, 3, 'ChildGroup', '*', 'normal', 0, 0),
        (5, 1, 'DeletableA', '*', 'normal', 0, 0),
        (6, 1, 'DeletableB', '*', 'normal', 0, 0),
        (7, 1, 'DeletableC', '*', 'normal', 0, 0),
        (8, 1, 'OutOfScope', '*', 'normal', 0, 0),
        (10, 0, 'OwnIsolated', '*', 'normal', 0, 0)");
    $db->execute('INSERT INTO im_auth_group_access (uid, group_id) VALUES (10, 2)');
}

function seedRules($db)
{
    $db->execute("INSERT INTO im_user_rule (id, pid, name, title, remark, ismenu, createtime, updatetime, weigh, status) VALUES
        (1, 0, 'index', 'Frontend', '', 1, 0, 0, 1, 'normal'),
        (2, 1, 'user', 'User Module', '', 1, 0, 0, 12, 'normal'),
        (3, 2, 'index/user/login', 'Login', '', 0, 0, 0, 5, 'normal'),
        (4, 2, 'index/user/register', 'Register', '', 0, 0, 0, 7, 'normal'),
        (5, 3, 'index/user/profile', 'Profile', '', 0, 0, 0, 4, 'normal')");
}

function resetGroupFixture($db, $app)
{
    resetSchema($db);
    seedGroups($db);
    postRequest($app, []);
}

function resetRuleFixture($db, $app)
{
    resetSchema($db);
    seedRules($db);
    \util\Tree::instance()->init(collect(\app\common\model\UserRule::select())->toArray());
    postRequest($app, []);
}

function groupIds($db)
{
    return array_map('intval', $db->name('auth_group')->order('id', 'asc')->column('id'));
}

function groupExists($db, $id)
{
    return (bool)$db->name('auth_group')->where('id', $id)->find();
}

function ruleCount($db)
{
    return (int)$db->name('user_rule')->count();
}

function ruleRow($db, $id)
{
    return $db->name('user_rule')->where('id', $id)->find();
}

function postRequest($app, array $post, $method = 'POST')
{
    $request = $app->request;
    $reflection = new \ReflectionObject($request);
    foreach (['param' => [], 'mergeParam' => false] as $property => $value) {
        if ($reflection->hasProperty($property)) {
            $prop = $reflection->getProperty($property);
            $prop->setAccessible(true);
            $prop->setValue($request, $value);
        }
    }
    $request->setMethod($method);
    $request->withPost($post);
}

function invokeController($controller, $method, ...$args)
{
    try {
        $controller->$method(...$args);
        return ['code' => null, 'msg' => ''];
    } catch (TestResponseException $e) {
        return ['code' => $e->getCode(), 'msg' => $e->getMessage()];
    }
}

$results = ['pass' => 0, 'fail' => 0];

function check($condition, $label)
{
    global $results;
    if ($condition) {
        $results['pass']++;
    } else {
        $results['fail']++;
        echo "FAIL: {$label}\n";
    }
}

function expectSuccess($result, $label)
{
    check($result['code'] === 1, $label . ' [code=' . var_export($result['code'], true) . ', msg=' . $result['msg'] . ']');
}

function expectError($result, $expectedMsg, $label)
{
    check($result['code'] === 0 && $result['msg'] === $expectedMsg, $label . ' [code=' . var_export($result['code'], true) . ', msg=' . $result['msg'] . ', expected=' . $expectedMsg . ']');
}

class TestResponseException extends \Exception
{
    public function __construct($code, $msg)
    {
        parent::__construct($msg, $code);
    }
}

class TestAuth
{
    protected $groups;
    protected $superAdmin;

    public function __construct(array $groupIds, $superAdmin = false)
    {
        $this->groups = [];
        foreach ($groupIds as $id) {
            $this->groups[] = ['id' => $id];
        }
        $this->superAdmin = (bool)$superAdmin;
    }

    public function getGroups()
    {
        return $this->groups;
    }

    public function isSuperAdmin()
    {
        return $this->superAdmin;
    }
}

class TestGroupController extends \app\admin\controller\auth\Group
{
    public function initialize()
    {
    }

    public function setAuth($auth)
    {
        $this->auth = $auth;
    }

    public function setChildrenGroupIds(array $ids)
    {
        $this->childrenGroupIds = $ids;
    }

    public function setModel($model)
    {
        $this->model = $model;
    }

    protected function error($msg = '', $url = null, $data = '', int $wait = 3, array $header = [])
    {
        throw new TestResponseException(0, (string)$msg);
    }

    protected function success($msg = '', $url = null, $data = '', int $wait = 3, array $header = [])
    {
        throw new TestResponseException(1, (string)$msg);
    }
}

class TestRuleController extends \app\admin\controller\user\Rule
{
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

    protected function token()
    {
    }

    protected function error($msg = '', $url = null, $data = '', int $wait = 3, array $header = [])
    {
        throw new TestResponseException(0, (string)$msg);
    }

    protected function success($msg = '', $url = null, $data = '', int $wait = 3, array $header = [])
    {
        throw new TestResponseException(1, (string)$msg);
    }
}

function makeGroupController($app, array $ownGroupIds, array $childrenGroupIds)
{
    $controller = new TestGroupController($app);
    $controller->setModel(new \app\admin\model\AuthGroup());
    $controller->setAuth(new TestAuth($ownGroupIds));
    $controller->setChildrenGroupIds($childrenGroupIds);
    return $controller;
}

function makeRuleController($app)
{
    $controller = new TestRuleController($app);
    $controller->setModel(new \app\common\model\UserRule());
    $controller->setAuth(new TestAuth([1], true));
    return $controller;
}

function validRuleParams(array $overrides = [])
{
    return array_merge([
        'pid'    => 2,
        'name'   => 'index/user/test',
        'title'  => 'Test Rule',
        'ismenu' => 1,
        'weigh'  => 0,
        'status' => 'normal',
        'remark' => '',
    ], $overrides);
}

// ---------------- Group::del ----------------
$scope = [1, 2, 3, 4, 5, 6, 7];

// 非 POST 拒绝
resetGroupFixture($db, $app);
postRequest($app, ['ids' => '5'], 'GET');
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '');
expectError($r, __('Invalid parameters'), 'Group::del rejects non-POST');
check(groupIds($db) === [1, 2, 3, 4, 5, 6, 7, 8, 10], 'Group::del non-POST deletes nothing');

// 正常删除（路由参数）
resetGroupFixture($db, $app);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '5');
expectSuccess($r, 'Group::del deletes in-scope idle group');
check(groupIds($db) === [1, 2, 3, 4, 6, 7, 8, 10], 'Group::del deletes only target group');

// 正常批量删除（POST ids）
resetGroupFixture($db, $app);
postRequest($app, ['ids' => '5,7']);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '');
expectSuccess($r, 'Group::del deletes multiple in-scope idle groups');
check(groupIds($db) === [1, 2, 3, 4, 6, 8, 10], 'Group::del batch deletes only requested groups');

// 空参数拒绝
resetGroupFixture($db, $app);
postRequest($app, []);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '');
expectError($r, __('Operation failed'), 'Group::del rejects empty ids');
check(groupIds($db) === [1, 2, 3, 4, 5, 6, 7, 8, 10], 'Group::del empty ids deletes nothing');

resetGroupFixture($db, $app);
postRequest($app, ['ids' => ',']);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '');
expectError($r, __('You can not delete group that contain child group and administrators'), 'Group::del rejects comma-only ids');
check(groupIds($db) === [1, 2, 3, 4, 5, 6, 7, 8, 10], 'Group::del comma-only ids deletes nothing');

// 越界拒绝（存在但不在 childrenGroupIds）
resetGroupFixture($db, $app);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '8');
expectError($r, __('You can not delete group that contain child group and administrators'), 'Group::del rejects out-of-scope group');
check(groupExists($db, 8), 'Group::del out-of-scope group remains');

// 混合非法批次：越界、非数字、不存在、自身、含成员、含子组、可删除
resetGroupFixture($db, $app);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '8,abc,999,1,2,3,4');
expectSuccess($r, 'Group::del mixed batch deletes only deletable in-scope group');
check(groupIds($db) === [1, 2, 3, 5, 6, 7, 8, 10], 'Group::del mixed batch keeps protected/illegal/out-of-scope groups');

// 全部受保护
resetGroupFixture($db, $app);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '1,2,3');
expectError($r, __('You can not delete group that contain child group and administrators'), 'Group::del rejects all protected groups');
check(groupIds($db) === [1, 2, 3, 4, 5, 6, 7, 8, 10], 'Group::del protected batch deletes nothing');

// 含成员保护
resetGroupFixture($db, $app);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '2');
expectError($r, __('You can not delete group that contain child group and administrators'), 'Group::del rejects group with administrators');
check(groupExists($db, 2), 'Group::del member group remains');

// 含子组保护
resetGroupFixture($db, $app);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '3');
expectError($r, __('You can not delete group that contain child group and administrators'), 'Group::del rejects group with child group');
check(groupExists($db, 3) && groupExists($db, 4), 'Group::del parent/child groups remain');

// 自身保护（无成员、无子组）
resetGroupFixture($db, $app);
$r = invokeController(makeGroupController($app, [10], [10]), 'del', '10');
expectError($r, __('You can not delete group that contain child group and administrators'), 'Group::del rejects own group without members or children');
check(groupExists($db, 10), 'Group::del own group remains');

// 数组输入与嵌套非法元素
resetGroupFixture($db, $app);
postRequest($app, ['ids' => ['6', ['bad'], 'abc']]);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '');
expectSuccess($r, 'Group::del accepts array ids and ignores illegal elements');
check(groupIds($db) === [1, 2, 3, 4, 5, 7, 8, 10], 'Group::del array input deletes only valid in-scope group');

resetGroupFixture($db, $app);
postRequest($app, ['ids' => [['bad'], 'abc', '']]);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '');
expectError($r, __('You can not delete group that contain child group and administrators'), 'Group::del rejects array with only illegal ids');
check(groupIds($db) === [1, 2, 3, 4, 5, 6, 7, 8, 10], 'Group::del illegal array deletes nothing');

// 严格类型：零值、前导零、布尔、浮点、溢出、异常标量及不存在节点
resetGroupFixture($db, $app);
postRequest($app, ['ids' => ['0']]);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '');
expectError($r, __('You can not delete group that contain child group and administrators'), 'Group::del rejects zero id array');
check(groupIds($db) === [1, 2, 3, 4, 5, 6, 7, 8, 10], 'Group::del zero id array deletes nothing');

resetGroupFixture($db, $app);
postRequest($app, ['ids' => [0, '00', true, false, 5.0, '05', '9223372036854775808', 'abc', ['6']]]);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '');
expectError($r, __('You can not delete group that contain child group and administrators'), 'Group::del rejects only invalid typed ids');
check(groupIds($db) === [1, 2, 3, 4, 5, 6, 7, 8, 10], 'Group::del invalid typed ids delete nothing');

resetGroupFixture($db, $app);
postRequest($app, ['ids' => [0, '00', true, false, 5.0, '05', '9223372036854775808', 'abc', ['6'], '6']]);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '');
expectSuccess($r, 'Group::del strict mixed batch deletes only valid group');
check(groupIds($db) === [1, 2, 3, 4, 5, 7, 8, 10], 'Group::del strict mixed batch keeps invalid/out-of-scope groups');

resetGroupFixture($db, $app);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '05');
expectError($r, __('You can not delete group that contain child group and administrators'), 'Group::del rejects leading-zero id');
check(groupIds($db) === [1, 2, 3, 4, 5, 6, 7, 8, 10], 'Group::del leading-zero id deletes nothing');

resetGroupFixture($db, $app);
$r = invokeController(makeGroupController($app, [1], $scope), 'del', '999');
expectError($r, __('You can not delete group that contain child group and administrators'), 'Group::del rejects nonexistent id');
check(groupIds($db) === [1, 2, 3, 4, 5, 6, 7, 8, 10], 'Group::del nonexistent id deletes nothing');

// ---------------- user/Rule::add / edit ----------------
// 正常新增（带父级菜单）
resetRuleFixture($db, $app);
postRequest($app, ['row' => validRuleParams()]);
$r = invokeController(makeRuleController($app), 'add');
expectSuccess($r, 'Rule::add creates rule with existing parent');
$row = $db->name('user_rule')->where('name', 'index/user/test')->find();
check($row && (int)$row['pid'] === 2 && $row['title'] === 'Test Rule' && (int)$row['ismenu'] === 1, 'Rule::add persists submitted fields');

// 正常新增（根菜单，pid=0）
resetRuleFixture($db, $app);
postRequest($app, ['row' => validRuleParams(['pid' => 0, 'name' => 'dashboard', 'title' => 'Dashboard'])]);
$r = invokeController(makeRuleController($app), 'add');
expectSuccess($r, 'Rule::add creates root menu rule');
check((bool)$db->name('user_rule')->where('name', 'dashboard')->find(), 'Rule::add root menu persisted');

// 正常新增（非菜单带父级）
resetRuleFixture($db, $app);
postRequest($app, ['row' => validRuleParams(['pid' => 2, 'ismenu' => 0, 'name' => 'index/user/logout', 'title' => 'Logout'])]);
$r = invokeController(makeRuleController($app), 'add');
expectSuccess($r, 'Rule::add creates non-menu rule with existing parent');
check((bool)$db->name('user_rule')->where('name', 'index/user/logout')->find(), 'Rule::add non-menu persisted');

// 新增拒绝场景
$addRejectCases = [
    ['非菜单无父级', validRuleParams(['ismenu' => 0, 'pid' => 0]), __('The non-menu rule must have parent')],
    ['非菜单空父级', validRuleParams(['ismenu' => 0, 'pid' => '']), __('The non-menu rule must have parent')],
    ['非法名称', validRuleParams(['name' => 'bad name!']), __('Invalid parameters')],
    ['空名称', validRuleParams(['name' => '']), __('Invalid parameters')],
    ['空标题', validRuleParams(['title' => '']), __('Parameter %s can not be empty', __('Title'))],
    ['重复名称', validRuleParams(['name' => 'index']), __('Name already exist')],
    ['父级不存在', validRuleParams(['pid' => 999]), __('The parent rule can not found')],
    ['非菜单父级不存在', validRuleParams(['ismenu' => 0, 'pid' => 999]), __('The parent rule can not found')],
    ['父级非数字', validRuleParams(['pid' => '1abc']), __('Invalid parameters')],
    ['父级负数', validRuleParams(['pid' => '-1']), __('Invalid parameters')],
    ['父级数组', validRuleParams(['pid' => ['2']]), __('Invalid parameters')],
    ['非菜单前导零父级', validRuleParams(['ismenu' => 0, 'pid' => '00']), __('The non-menu rule must have parent')],
    ['非菜单多零父级', validRuleParams(['ismenu' => '0', 'pid' => '000']), __('The non-menu rule must have parent')],
    ['菜单标记前导零', validRuleParams(['ismenu' => '00', 'pid' => 2]), __('Invalid parameters')],
    ['菜单标记非法', validRuleParams(['ismenu' => 'abc', 'pid' => 2]), __('Invalid parameters')],
    ['菜单标记越界', validRuleParams(['ismenu' => 2, 'pid' => 2]), __('Invalid parameters')],
    ['菜单标记布尔', validRuleParams(['ismenu' => true, 'pid' => 2]), __('Invalid parameters')],
    ['菜单标记浮点', validRuleParams(['ismenu' => 1.0, 'pid' => 2]), __('Invalid parameters')],
    ['菜单标记数组', validRuleParams(['ismenu' => ['1'], 'pid' => 2]), __('Invalid parameters')],
    ['父级布尔', validRuleParams(['pid' => true]), __('Invalid parameters')],
    ['父级浮点', validRuleParams(['pid' => 2.0]), __('Invalid parameters')],
    ['父级溢出', validRuleParams(['pid' => '9223372036854775808']), __('Invalid parameters')],
];
foreach ($addRejectCases as $case) {
    resetRuleFixture($db, $app);
    $before = ruleCount($db);
    postRequest($app, ['row' => $case[1]]);
    $r = invokeController(makeRuleController($app), 'add');
    expectError($r, $case[2], 'Rule::add rejects ' . $case[0]);
    check(ruleCount($db) === $before, 'Rule::add rejected ' . $case[0] . ' inserts nothing');
}

// 正常编辑（修改父级与字段）
resetRuleFixture($db, $app);
postRequest($app, ['row' => validRuleParams(['pid' => 1, 'name' => 'index/user/login2', 'title' => 'Login2', 'ismenu' => 0])]);
$r = invokeController(makeRuleController($app), 'edit', 3);
expectSuccess($r, 'Rule::edit updates rule fields and parent');
$row = ruleRow($db, 3);
check($row && (int)$row['pid'] === 1 && $row['name'] === 'index/user/login2' && $row['title'] === 'Login2', 'Rule::edit persisted changes');

// 正常编辑（保留自身名称）
resetRuleFixture($db, $app);
postRequest($app, ['row' => validRuleParams(['pid' => 2, 'name' => 'index/user/login', 'title' => 'Login Updated', 'ismenu' => 0])]);
$r = invokeController(makeRuleController($app), 'edit', 3);
expectSuccess($r, 'Rule::edit allows keeping own name');
check(ruleRow($db, 3)['title'] === 'Login Updated', 'Rule::edit same-name update persisted');

// 正常编辑（仅改标题，未提交 pid/ismenu 时沿用原值）
resetRuleFixture($db, $app);
postRequest($app, ['row' => ['name' => 'index/user/login', 'title' => 'Login Partial']]);
$r = invokeController(makeRuleController($app), 'edit', 3);
expectSuccess($r, 'Rule::edit supports partial update with existing parent/ismenu');
check(ruleRow($db, 3)['title'] === 'Login Partial', 'Rule::edit partial update persisted');

// 编辑拒绝场景
$editRejectCases = [
    ['父级为自身', 2, validRuleParams(['pid' => 2, 'name' => 'user', 'title' => 'User Module']), __('Can not change the parent to self')],
    ['父级为直接子级', 1, validRuleParams(['pid' => 2, 'name' => 'index', 'title' => 'Frontend']), __('Can not change the parent to child')],
    ['父级为深层子孙', 1, validRuleParams(['pid' => 5, 'name' => 'index', 'title' => 'Frontend']), __('Can not change the parent to child')],
    ['重复名称', 4, validRuleParams(['pid' => 2, 'name' => 'user', 'title' => 'Register', 'ismenu' => 0]), __('Name already exist')],
    ['父级不存在', 3, validRuleParams(['pid' => 999, 'name' => 'index/user/login', 'title' => 'Login', 'ismenu' => 1]), __('The parent rule can not found')],
    ['非菜单父级不存在', 3, validRuleParams(['pid' => 999, 'name' => 'index/user/login', 'title' => 'Login', 'ismenu' => 0]), __('The parent rule can not found')],
    ['非菜单无父级', 3, validRuleParams(['pid' => 0, 'name' => 'index/user/login', 'title' => 'Login', 'ismenu' => 0]), __('The non-menu rule must have parent')],
    ['非法名称', 3, validRuleParams(['pid' => 2, 'name' => 'bad name!', 'title' => 'Login', 'ismenu' => 0]), __('Invalid parameters')],
    ['空标题', 3, validRuleParams(['pid' => 2, 'name' => 'index/user/login', 'title' => '', 'ismenu' => 0]), __('Parameter %s can not be empty', __('Title'))],
    ['父级非数字', 3, validRuleParams(['pid' => '1abc', 'name' => 'index/user/login', 'title' => 'Login', 'ismenu' => 0]), __('Invalid parameters')],
    ['伪造主键仍判重', 3, validRuleParams(['id' => 2, 'pid' => 2, 'name' => 'user', 'title' => 'Login', 'ismenu' => 0]), __('Name already exist')],
    ['非菜单前导零父级', 3, validRuleParams(['pid' => '00', 'name' => 'index/user/login', 'title' => 'Login', 'ismenu' => 0]), __('The non-menu rule must have parent')],
    ['菜单标记非法', 3, validRuleParams(['pid' => 2, 'name' => 'index/user/login', 'title' => 'Login', 'ismenu' => '00']), __('Invalid parameters')],
    ['菜单标记布尔', 3, validRuleParams(['pid' => 2, 'name' => 'index/user/login', 'title' => 'Login', 'ismenu' => true]), __('Invalid parameters')],
    ['父级浮点', 3, validRuleParams(['pid' => 2.0, 'name' => 'index/user/login', 'title' => 'Login', 'ismenu' => 0]), __('Invalid parameters')],
];
foreach ($editRejectCases as $case) {
    resetRuleFixture($db, $app);
    $before = ruleRow($db, $case[1]);
    $beforeOther = ruleRow($db, 2);
    postRequest($app, ['row' => $case[2]]);
    $r = invokeController(makeRuleController($app), 'edit', $case[1]);
    expectError($r, $case[3], 'Rule::edit rejects ' . $case[0]);
    check(ruleRow($db, $case[1]) === $before, 'Rule::edit rejected ' . $case[0] . ' leaves row unchanged');
    check(ruleRow($db, 2) === $beforeOther, 'Rule::edit rejected ' . $case[0] . ' leaves other rows unchanged');
}

// 编辑目标不存在
resetRuleFixture($db, $app);
postRequest($app, ['row' => validRuleParams()]);
$r = invokeController(makeRuleController($app), 'edit', 999);
expectError($r, __('No Results were found'), 'Rule::edit rejects missing row');

// 实际写入值与 strip_tags 校验结果一致，并规范化 pid/ismenu
resetRuleFixture($db, $app);
postRequest($app, ['row' => validRuleParams(['pid' => '02', 'name' => 'index/user/strip<i>', 'title' => '<b>Bold</b>', 'ismenu' => '1'])]);
$r = invokeController(makeRuleController($app), 'add');
expectSuccess($r, 'Rule::add accepts normal form values and normalizes pid');
$row = $db->name('user_rule')->where('id', 6)->find();
check($row && (int)$row['pid'] === 2 && $row['name'] === 'index/user/strip' && $row['title'] === 'Bold' && (int)$row['ismenu'] === 1, 'Rule::add writes stripped and normalized values');

resetRuleFixture($db, $app);
postRequest($app, ['row' => ['name' => 'index/user/login<i>', 'title' => '<b>Edited</b>', 'pid' => '02', 'ismenu' => '0']]);
$r = invokeController(makeRuleController($app), 'edit', 3);
expectSuccess($r, 'Rule::edit writes stripped and normalized values');
$row = ruleRow($db, 3);
check($row && (int)$row['pid'] === 2 && $row['name'] === 'index/user/login' && $row['title'] === 'Edited' && (int)$row['ismenu'] === 0, 'Rule::edit persisted stripped and normalized values');

// 部分编辑：仅改 ismenu、仅改标题
resetRuleFixture($db, $app);
postRequest($app, ['row' => ['ismenu' => '1']]);
$r = invokeController(makeRuleController($app), 'edit', 3);
expectSuccess($r, 'Rule::edit supports partial update of ismenu only');
check((int)ruleRow($db, 3)['ismenu'] === 1 && (int)ruleRow($db, 3)['pid'] === 2 && ruleRow($db, 3)['name'] === 'index/user/login', 'Rule::edit ismenu-only update keeps parent/name');

resetRuleFixture($db, $app);
postRequest($app, ['row' => ['title' => 'Only Title']]);
$r = invokeController(makeRuleController($app), 'edit', 3);
expectSuccess($r, 'Rule::edit supports partial update of title only');
check(ruleRow($db, 3)['title'] === 'Only Title' && ruleRow($db, 3)['name'] === 'index/user/login' && (int)ruleRow($db, 3)['pid'] === 2 && (int)ruleRow($db, 3)['ismenu'] === 0, 'Rule::edit title-only update keeps other fields');

resetRuleFixture($db, $app);
postRequest($app, ['row' => ['ismenu' => 0]]);
$r = invokeController(makeRuleController($app), 'edit', 1);
expectError($r, __('The non-menu rule must have parent'), 'Rule::edit rejects partial update making root menu non-menu');
check((int)ruleRow($db, 1)['ismenu'] === 1 && (int)ruleRow($db, 1)['pid'] === 0, 'Rule::edit rejected partial ismenu change leaves row unchanged');

// 批量更新不能破坏非菜单父级约束
resetRuleFixture($db, $app);
postRequest($app, ['ids' => '1', 'params' => 'ismenu=0']);
$r = invokeController(makeRuleController($app), 'multi', '');
expectError($r, __('The non-menu rule must have parent'), 'Rule::multi rejects making root menu non-menu');
check((int)ruleRow($db, 1)['ismenu'] === 1, 'Rule::multi rejected root menu change leaves row unchanged');

resetRuleFixture($db, $app);
postRequest($app, ['ids' => '2', 'params' => 'ismenu=0']);
$r = invokeController(makeRuleController($app), 'multi', '');
expectSuccess($r, 'Rule::multi allows non-menu update with existing parent');
check((int)ruleRow($db, 2)['ismenu'] === 0 && (int)ruleRow($db, 2)['pid'] === 1, 'Rule::multi non-menu update persisted');

resetRuleFixture($db, $app);
postRequest($app, ['ids' => '1,2', 'params' => 'ismenu=0']);
$r = invokeController(makeRuleController($app), 'multi', '');
expectError($r, __('The non-menu rule must have parent'), 'Rule::multi rejects mixed batch containing root menu');
check((int)ruleRow($db, 1)['ismenu'] === 1 && (int)ruleRow($db, 2)['ismenu'] === 1, 'Rule::multi rejected mixed batch leaves rows unchanged');

resetRuleFixture($db, $app);
postRequest($app, ['ids' => '2', 'params' => 'ismenu=0&pid=0']);
$r = invokeController(makeRuleController($app), 'multi', '');
expectError($r, __('Invalid parameters'), 'Rule::multi rejects clearing parent for non-menu');
check((int)ruleRow($db, 2)['ismenu'] === 1 && (int)ruleRow($db, 2)['pid'] === 1, 'Rule::multi rejected parent clear leaves row unchanged');

resetRuleFixture($db, $app);
postRequest($app, ['ids' => '1', 'params' => 'ismenu=00']);
$r = invokeController(makeRuleController($app), 'multi', '');
expectError($r, __('Invalid parameters'), 'Rule::multi rejects invalid ismenu value');
check((int)ruleRow($db, 1)['ismenu'] === 1, 'Rule::multi invalid ismenu leaves row unchanged');

resetRuleFixture($db, $app);
postRequest($app, ['ids' => [true], 'params' => 'ismenu=0']);
$r = invokeController(makeRuleController($app), 'multi', '');
expectError($r, __('Invalid parameters'), 'Rule::multi rejects abnormal id type');
check((int)ruleRow($db, 1)['ismenu'] === 1, 'Rule::multi abnormal id leaves row unchanged');

resetRuleFixture($db, $app);
postRequest($app, ['row' => ['name' => 'INDEX']]);
expectSuccess(invokeController(makeRuleController($app), 'edit', 1), 'Case-only rename excludes current rule');
check(ruleRow($db, 1)['name'] === 'INDEX', 'Case-only rename persisted');
postRequest($app, ['row' => ['name' => 'UsEr']]);
expectError(invokeController(makeRuleController($app), 'edit', 1), __('Name already exist'), 'Case-insensitive duplicate still rejected');
check(ruleRow($db, 1)['name'] === 'INDEX', 'Duplicate rejection leaves record unchanged');

// 安装数据在前台、API 分支各保留一个 user 菜单。
resetRuleFixture($db, $app);
$db->execute("INSERT INTO im_user_rule (id,pid,name,title,ismenu) VALUES (6,0,'user','API',1)");
postRequest($app, ['row' => ['name' => 'user', 'title' => 'Updated']]);
expectSuccess(invokeController(makeRuleController($app), 'edit', 2), 'Existing duplicate menu title can change');
check(ruleRow($db, 2)['title'] === 'Updated' && ruleRow($db, 6)['title'] === 'API', 'Only selected menu changed');

foreach ([false, true] as $super) {
    resetRuleFixture($db, $app);
    $controller = makeRuleController($app);
    $controller->setAuth(new TestAuth([1], $super));
    foreach (['pid=3', 'id=3', 'name=user', 'status=bad'] as $invalid) {
        postRequest($app, ['ids' => '2', 'params' => 'status=hidden&' . $invalid]);
        $before = ruleRow($db, 2);
        expectError(invokeController($controller, 'multi', ''), __('Invalid parameters'), 'Reject invalid batch ' . $invalid);
        check(ruleRow($db, 2) === $before && ruleRow($db, 3)['status'] === 'normal', 'No unintended writes');
    }
    postRequest($app, ['ids' => '2', 'params' => 'status=hidden']);
    expectSuccess(invokeController($controller, 'multi', ''), 'Status update allowed');
    check(ruleRow($db, 2)['status'] === 'hidden', 'Status update persisted');
}
resetRuleFixture($db, $app);
$db->execute("CREATE TRIGGER fail_second BEFORE UPDATE ON im_user_rule WHEN OLD.id=2 BEGIN SELECT RAISE(ABORT, 'rollback test'); END");
postRequest($app, ['ids' => '1,2', 'params' => 'status=hidden']);
$r = invokeController(makeRuleController($app), 'multi', '');
check(ruleRow($db, 1)['status'] === 'normal' && ruleRow($db, 2)['status'] === 'normal', 'Failed second update rolls back first');

// ---------------- user/Rule::del ----------------
// 正常删除叶子规则
resetRuleFixture($db, $app);
$r = invokeController(makeRuleController($app), 'del', '5');
expectSuccess($r, 'Rule::del deletes leaf rule');
check(!ruleRow($db, 5) && ruleRow($db, 3), 'Rule::del deletes only leaf rule');

// 正常删除父级并级联子级
resetRuleFixture($db, $app);
$r = invokeController(makeRuleController($app), 'del', '3');
expectSuccess($r, 'Rule::del deletes rule with descendants');
check(!ruleRow($db, 3) && !ruleRow($db, 5) && (bool)ruleRow($db, 4), 'Rule::del cascades descendants without touching siblings');

// 空/非法 ID 拒绝
resetRuleFixture($db, $app);
postRequest($app, ['ids' => 'abc']);
$r = invokeController(makeRuleController($app), 'del', '');
expectError($r, __('Operation failed'), 'Rule::del rejects non-numeric ids');
check(ruleCount($db) === 5, 'Rule::del non-numeric ids deletes nothing');

resetRuleFixture($db, $app);
$r = invokeController(makeRuleController($app), 'del', '');
expectError($r, __('Operation failed'), 'Rule::del rejects empty ids');
check(ruleCount($db) === 5, 'Rule::del empty ids deletes nothing');

// 混合非法批次与数组输入
resetRuleFixture($db, $app);
$r = invokeController(makeRuleController($app), 'del', '4,abc,999');
expectSuccess($r, 'Rule::del mixed batch deletes valid id');
check(!ruleRow($db, 4) && ruleRow($db, 2), 'Rule::del mixed batch leaves other rules');

resetRuleFixture($db, $app);
postRequest($app, ['ids' => ['4', ['bad'], 'abc']]);
$r = invokeController(makeRuleController($app), 'del', '');
expectSuccess($r, 'Rule::del accepts array ids and ignores illegal elements');
check(!ruleRow($db, 4) && ruleRow($db, 2), 'Rule::del array input deletes only valid rule');

// 严格类型：零值数组、前导零、异常标量、不存在节点与混合批次
resetRuleFixture($db, $app);
postRequest($app, ['ids' => ['0']]);
$r = invokeController(makeRuleController($app), 'del', '');
expectError($r, __('Operation failed'), 'Rule::del rejects zero id array');
check(ruleCount($db) === 5, 'Rule::del zero id array deletes nothing');

resetRuleFixture($db, $app);
postRequest($app, ['ids' => [0, '00']]);
$r = invokeController(makeRuleController($app), 'del', '');
expectError($r, __('Operation failed'), 'Rule::del rejects int zero and leading-zero zero');
check(ruleCount($db) === 5, 'Rule::del zero variants delete nothing');

resetRuleFixture($db, $app);
postRequest($app, []);
$r = invokeController(makeRuleController($app), 'del', '0');
expectError($r, __('Operation failed'), 'Rule::del rejects root route id 0');
check(ruleCount($db) === 5, 'Rule::del root route id 0 deletes nothing');

resetRuleFixture($db, $app);
postRequest($app, ['ids' => '05']);
$r = invokeController(makeRuleController($app), 'del', '');
expectError($r, __('Operation failed'), 'Rule::del rejects leading-zero id');
check(ruleCount($db) === 5, 'Rule::del leading-zero id deletes nothing');

resetRuleFixture($db, $app);
postRequest($app, ['ids' => [true, false, 4.0, 5.0, '9223372036854775808', null, ['4'], '1e1', '-1', 'abc']]);
$r = invokeController(makeRuleController($app), 'del', '');
expectError($r, __('Operation failed'), 'Rule::del rejects abnormal scalar ids');
check(ruleCount($db) === 5, 'Rule::del abnormal scalar ids delete nothing');

resetRuleFixture($db, $app);
postRequest($app, ['ids' => '999']);
$r = invokeController(makeRuleController($app), 'del', '');
expectError($r, __('Operation failed'), 'Rule::del rejects nonexistent node');
check(ruleCount($db) === 5, 'Rule::del nonexistent node deletes nothing');

resetRuleFixture($db, $app);
$beforeUnselected = [];
foreach ([1, 2, 3, 5] as $id) {
    $beforeUnselected[$id] = ruleRow($db, $id);
}
postRequest($app, ['ids' => ['0', 0, '00', '05', true, false, 5.0, '9223372036854775808', '999', 'abc', ['4'], '4']]);
$r = invokeController(makeRuleController($app), 'del', '');
expectSuccess($r, 'Rule::del strict mixed batch deletes only existing positive id');
check(!ruleRow($db, 4) && ruleCount($db) === 4, 'Rule::del strict mixed batch deletes only target');
foreach ([1, 2, 3, 5] as $id) {
    check(ruleRow($db, $id) === $beforeUnselected[$id], 'Rule::del strict mixed batch preserves unselected node ' . $id);
}

// 使用真实角色控制器、ORM 和 SQLite 事务，模拟当前操作人及已校验的表单令牌。
class RoleTreeAuth extends TestAuth
{
    public $canLoad = true;

    /** 模拟当前操作人的角色编辑权限。 */
    public function check($name)
    {
        return $this->canLoad;
    }

    /** 限定当前操作人的规则集合。 */
    public function getRuleIds()
    {
        return [1, 2];
    }

    /** 返回隔离租户编号。 */
    public function getShopId()
    {
        return 7;
    }
}

trait RoleTreeFixture
{
    /** 在内存数据库中绑定测试用角色和可管理范围。 */
    public function initialize()
    {
        $this->auth = new RoleTreeAuth([1]);
        $this->childrenGroupIds = [1, 3, 4, 99];
        $this->model = $this instanceof TestGroupController
            ? new \app\admin\model\AuthGroup() : new \app\tenant\model\TenantAuthGroup();
    }

    /** 模拟已完成表单令牌检查。 */
    protected function token()
    {
    }

    /** 切换操作权限以覆盖拒绝路径。 */
    public function allowTree($allowed)
    {
        $this->auth->canLoad = $allowed;
    }

    /** 捕获控制器的成功响应。 */
    protected function success($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new TestResponseException(1, (string)$msg);
    }

    /** 捕获控制器的拒绝响应。 */
    protected function error($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new TestResponseException(0, (string)$msg);
    }
}

class PlatformRoleFixture extends TestGroupController
{
    use RoleTreeFixture;
}

class TenantRoleFixture extends \app\tenant\controller\auth\TenantAuthGroup
{
    use RoleTreeFixture;
}

resetGroupFixture($db, $app);
$db->execute("UPDATE im_auth_group SET rules='1,2' WHERE id IN (3,4)");
$db->execute("CREATE TABLE im_tenant_auth_group (id INTEGER PRIMARY KEY AUTOINCREMENT, pid INTEGER NOT NULL, name TEXT, rules TEXT, status TEXT, createtime INTEGER, updatetime INTEGER, shop_id INTEGER NOT NULL)");
$db->execute("INSERT INTO im_tenant_auth_group SELECT *,7 FROM im_auth_group");
foreach (['auth' => PlatformRoleFixture::class, 'tenant_auth' => TenantRoleFixture::class] as $prefix => $class) {
    $table = 'im_' . $prefix . '_group';
    $ruleTable = 'im_' . $prefix . '_rule';
    $db->execute("CREATE TABLE {$ruleTable} (id INTEGER PRIMARY KEY, pid INTEGER, name TEXT, title TEXT, weigh INTEGER)");
    $db->execute("INSERT INTO {$ruleTable} VALUES (1,0,'sales','Sales',1), (2,1,'sales/index','Index',0)");
    $controller = new $class($app);
    \util\Tree::instance()->init($db->query("SELECT * FROM {$table}"));
    foreach ([['pid' => 8], ['pid' => 1, 'id' => 8], ['pid' => 99], ['pid' => []], ['pid' => 4, 'id' => 3]] as $invalid) {
        postRequest($app, $invalid);
        check(invokeController($controller, 'roletree')['code'] === 0, $prefix . ' 拒绝无效上级、越界角色和循环层级');
    }
    postRequest($app, ['pid' => 1, 'id' => 3]);
    $controller->allowTree(false);
    expectError(invokeController($controller, 'roletree'), __('You have no permission'), $prefix . ' 编辑授权校验');
    $controller->allowTree(true);
    expectSuccess(invokeController($controller, 'roletree'), $prefix . ' 获取角色树');
    $row = ['pid' => 1, 'name' => 'Role', 'status' => 'normal'];
    foreach (['add', 'edit'] as $action) {
        foreach ([[], ['rules' => []], ['rules' => '1,x']] as $invalid) {
            postRequest($app, ['row' => $row + $invalid]);
            expectError(invokeController($controller, $action, 3), __('Invalid parameters'), $prefix . ' ' . $action . ' 缺失或异常规则');
        }
    }
    $rules = static function () use ($db, $table) {
        return array_column($db->query("SELECT rules FROM {$table} WHERE id IN (3,4) ORDER BY id"), 'rules');
    };
    check($rules() === ['1,2', '1,2'], $prefix . ' 拒绝请求保留原权限');
    $db->execute("CREATE TRIGGER fail_{$prefix} BEFORE UPDATE ON {$table} WHEN OLD.id=4 BEGIN SELECT RAISE(ABORT,'child failure'); END");
    postRequest($app, ['row' => $row + ['rules' => '1,3']]);
    $failed = invokeController($controller, 'edit', 3);
    check($failed['code'] === 0 && $rules() === ['1,2', '1,2'], $prefix . ' 下级写入失败回滚上级');
    $db->execute("DROP TRIGGER fail_{$prefix}");
    expectSuccess(invokeController($controller, 'edit', 3), $prefix . ' 修改角色');
    check($rules() === ['1', '1'], $prefix . ' 上下级联动及当前操作人范围');
    postRequest($app, ['row' => $row + ['rules' => '']]);
    expectSuccess(invokeController($controller, 'edit', 3), $prefix . ' 显式清空角色');
    check($rules() === ['', ''], $prefix . ' 显式清空同步到下级');
}

require __DIR__ . '/../tenant-package/cases.php';

echo "PASS: {$results['pass']}, FAIL: {$results['fail']}\n";
exit($results['fail'] > 0 ? 1 : 0);
