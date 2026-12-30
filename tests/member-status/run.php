<?php
/**
 * 后台会员停用令牌撤销隔离回归测试（真实 ORM + 内存 SQLite + 真实 MySQL Token 驱动）
 * 不加载实际 .env，不连接真实数据库/Redis，临时运行目录在本目录内自动清理。
 *
 * TP6: E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/member-status/run.php
 * TP8: E:\phpstudy_pro\Extensions\php\php8.0.2nts\php.exe -d extension=php_pdo_sqlite.dll -d extension=php_sqlite3.dll tests/member-status/run.php
 */

$root = dirname(__DIR__, 2);
if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "pdo_sqlite extension is required. TP8 run with: -d extension=php_pdo_sqlite.dll -d extension=php_sqlite3.dll\n");
    exit(1);
}

require $root . '/vendor/autoload.php';
require_once $root . '/vendor/topthink/framework/src/helper.php';
require_once __DIR__ . '/MysqlToken.php';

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
            'prefix'        => 'im_',
            'charset'       => 'utf8',
            'params'        => [],
            'fields_strict' => false,
            'fields_cache'  => false,
        ],
    ],
], 'database');

$app->config->set([
    'type'       => 'MemberStatusTest\\MysqlToken',
    'key'        => 'member-status-test-key',
    'hashalgo'   => 'ripemd160',
    'expire'     => 3600,
    'max_expire' => 3600,
], 'token');

$db = $app->db->connect();

$total = 0;
$failures = 0;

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
 * 重建会员与令牌表并写入固定夹具。
 */
function resetFixture($db)
{
    $db->execute('DROP TABLE IF EXISTS im_user_token');
    $db->execute('DROP TABLE IF EXISTS im_user');
    $db->execute('CREATE TABLE im_user (
        id INTEGER PRIMARY KEY,
        group_id INTEGER NOT NULL DEFAULT 0,
        username TEXT DEFAULT \'\',
        nickname TEXT DEFAULT \'\',
        password TEXT DEFAULT \'\',
        salt TEXT DEFAULT \'\',
        email TEXT DEFAULT NULL,
        mobile TEXT DEFAULT NULL,
        avatar TEXT DEFAULT \'\',
        level INTEGER DEFAULT 0,
        gender INTEGER DEFAULT 0,
        birthday TEXT DEFAULT NULL,
        bio TEXT DEFAULT \'\',
        money NUMERIC DEFAULT 0,
        score INTEGER DEFAULT 0,
        successions INTEGER DEFAULT 1,
        maxsuccessions INTEGER DEFAULT 1,
        prevtime INTEGER DEFAULT NULL,
        logintime INTEGER DEFAULT NULL,
        loginip TEXT DEFAULT \'\',
        loginfailure INTEGER DEFAULT 0,
        joinip TEXT DEFAULT \'\',
        jointime INTEGER DEFAULT NULL,
        createtime INTEGER DEFAULT NULL,
        updatetime INTEGER DEFAULT NULL,
        token TEXT DEFAULT \'\',
        status TEXT DEFAULT \'\',
        verification TEXT DEFAULT \'\',
        loginfailuretime INTEGER DEFAULT 0
    )');
    $db->execute('CREATE TABLE im_user_token (
        token TEXT PRIMARY KEY,
        user_id INTEGER NOT NULL,
        createtime INTEGER DEFAULT NULL,
        expiretime INTEGER DEFAULT NULL
    )');
    $db->execute("INSERT INTO im_user (id, username, nickname, password, salt, email, mobile, status, money, score, createtime, updatetime) VALUES
        (1, 'alice', 'Alice', 'old-hash-a', 'salt-a', 'a@test.com', '13800000001', 'normal', 0, 0, 0, 0),
        (2, 'bob', 'Bob', 'old-hash-b', 'salt-b', 'b@test.com', '13800000002', 'normal', 0, 0, 0, 0),
        (3, 'carol', 'Carol', 'old-hash-c', 'salt-c', 'c@test.com', '13800000003', 'normal', 0, 0, 0, 0),
        (4, 'dave', 'Dave', 'old-hash-d', 'salt-d', 'd@test.com', '13800000004', 'normal', 0, 0, 0, 0),
        (5, 'eve', 'Eve', 'old-hash-e', 'salt-e', 'e@test.com', '13800000005', 'hidden', 0, 0, 0, 0)");
    \MemberStatusTest\MysqlToken::reset();
}

/**
 * 读取会员记录。
 */
function userRow($db, $id)
{
    return $db->name('user')->where('id', $id)->find();
}

/**
 * 统计会员令牌数量。
 */
function tokenCount($db, $id)
{
    return (int)$db->name('user_token')->where('user_id', $id)->count();
}

/**
 * 模拟后台单条编辑事务保存。
 */
function editUser($db, $id, array $data)
{
    return $db->transaction(function () use ($id, $data) {
        $row = \app\admin\model\User::find($id);
        if (!$row) {
            throw new \RuntimeException('user not found');
        }
        return $row->save($data);
    });
}

/**
 * 模拟后台批量编辑事务保存。
 */
function multiUser($db, array $ids, array $data)
{
    return $db->transaction(function () use ($ids, $data) {
        $list = \app\admin\model\User::whereIn('id', $ids)->select();
        foreach ($list as $item) {
            $item->save($data);
        }
    });
}

/**
 * 通过 Auth 校验令牌当前是否仍可登录。
 */
function authTokenValid($token)
{
    $auth = new \app\common\library\Auth();
    return $auth->init($token);
}

/**
 * 规范化清理调用记录为整数列表。
 */
function clearTargets()
{
    return array_map('intval', \MemberStatusTest\MysqlToken::$clearCalls);
}

// 场景1：普通编辑、空白密码及停用会员普通编辑均不得清理令牌
resetFixture($db);
\app\common\library\Token::set('t-a1', 1);
\app\common\library\Token::set('t-b1', 2);
\app\common\library\Token::set('t-e1', 5);
assertCase('1.0 初始令牌可校验', \app\common\library\Token::check('t-a1', 1) && authTokenValid('t-a1'));
editUser($db, 1, ['nickname' => 'Alice2', 'status' => 'normal', 'password' => '']);
assertCase('1.1 正常会员普通编辑不清理令牌', \MemberStatusTest\MysqlToken::$clearCalls === []
    && tokenCount($db, 1) === 1 && \app\common\library\Token::check('t-a1', 1) && authTokenValid('t-a1'));
assertCase('1.2 正常会员普通编辑字段已保存', userRow($db, 1)['nickname'] === 'Alice2');
editUser($db, 2, ['nickname' => 'Bob2']);
assertCase('1.3 未提交状态与密码的编辑不清令牌', \MemberStatusTest\MysqlToken::$clearCalls === []
    && tokenCount($db, 2) === 1 && \app\common\library\Token::check('t-b1', 2));
editUser($db, 5, ['nickname' => 'Eve2', 'status' => 'hidden']);
assertCase('1.4 停用会员重提交停用状态的普通编辑不清令牌', \MemberStatusTest\MysqlToken::$clearCalls === []
    && tokenCount($db, 5) === 1 && userRow($db, 5)['status'] === 'hidden');

// 场景2：单改禁用清理目标令牌，重新启用后旧令牌不会恢复有效
resetFixture($db);
\app\common\library\Token::set('t-a1', 1);
\app\common\library\Token::set('t-a2', 1);
\app\common\library\Token::set('t-b1', 2);
editUser($db, 1, ['status' => 'hidden']);
assertCase('2.1 禁用仅清理目标会员一次', count(\MemberStatusTest\MysqlToken::$clearCalls) === 1
    && clearTargets() === [1]);
assertCase('2.2 禁用后目标旧令牌全部失效', userRow($db, 1)['status'] === 'hidden'
    && tokenCount($db, 1) === 0
    && !\app\common\library\Token::check('t-a1', 1)
    && !\app\common\library\Token::check('t-a2', 1)
    && !authTokenValid('t-a1'));
assertCase('2.3 禁用不影响其他会员令牌', tokenCount($db, 2) === 1
    && \app\common\library\Token::check('t-b1', 2) && authTokenValid('t-b1'));
editUser($db, 1, ['status' => 'normal']);
assertCase('2.4 重新启用后旧令牌仍不可用', userRow($db, 1)['status'] === 'normal'
    && tokenCount($db, 1) === 0
    && !\app\common\library\Token::check('t-a1', 1)
    && !authTokenValid('t-a1')
    && array_values(array_unique(clearTargets())) === [1]);
assertCase('2.5 重新启用不影响其他会员令牌', tokenCount($db, 2) === 1 && authTokenValid('t-b1'));

// 场景2b：停用期间遗留的旧令牌在重新启用时必须被清理，避免恢复有效
resetFixture($db);
\app\common\library\Token::set('t-e1', 5);
assertCase('2.6 停用会员遗留令牌在停用期间无法登录', tokenCount($db, 5) === 1 && !authTokenValid('t-e1'));
editUser($db, 5, ['status' => 'normal']);
assertCase('2.7 重新启用清理停用期间遗留旧令牌', userRow($db, 5)['status'] === 'normal'
    && tokenCount($db, 5) === 0
    && !\app\common\library\Token::check('t-e1', 5)
    && !authTokenValid('t-e1'));

// 场景3：批量禁用仅清理目标ID且隔离其他账号
resetFixture($db);
foreach ([1, 2, 3, 4, 5] as $uid) {
    \app\common\library\Token::set('t-batch-' . $uid, $uid);
}
multiUser($db, [1, 2, 4], ['status' => 'hidden']);
$batchTargets = clearTargets();
sort($batchTargets);
assertCase('3.1 批量禁用逐个清理目标ID', $batchTargets === [1, 2, 4]);
assertCase('3.2 批量禁用目标状态与令牌均失效', userRow($db, 1)['status'] === 'hidden'
    && userRow($db, 2)['status'] === 'hidden'
    && userRow($db, 4)['status'] === 'hidden'
    && tokenCount($db, 1) === 0 && tokenCount($db, 2) === 0 && tokenCount($db, 4) === 0);
assertCase('3.3 批量禁用不影响未选中账号令牌', userRow($db, 3)['status'] === 'normal'
    && tokenCount($db, 3) === 1 && \app\common\library\Token::check('t-batch-3', 3)
    && tokenCount($db, 5) === 1 && \app\common\library\Token::check('t-batch-5', 5));

// 场景3b：批量中状态未变化的账号不误清令牌
resetFixture($db);
\app\common\library\Token::set('t-batch-1', 1);
\app\common\library\Token::set('t-batch-5', 5);
multiUser($db, [1, 5], ['status' => 'hidden']);
assertCase('3.4 批量提交相同停用状态不误清已停用账号令牌', clearTargets() === [1]
    && tokenCount($db, 1) === 0 && tokenCount($db, 5) === 1);

// 场景4：改密保留原语义、空白密码不清理、同时改密与禁用不重复清理
resetFixture($db);
\app\common\library\Token::set('t-a1', 1);
\app\common\library\Token::set('t-a2', 1);
\app\common\library\Token::set('t-b1', 2);
editUser($db, 1, ['password' => 'newpass123']);
$row1 = userRow($db, 1);
assertCase('4.1 改密更新密码并仅清理目标令牌一次', strpos($row1['password'], 'bcrypt-sha384:') === 0
    && \app\common\library\Password::verify('newpass123', $row1['password'], $row1['salt'])
    && $row1['salt'] === ''
    && count(\MemberStatusTest\MysqlToken::$clearCalls) === 1
    && clearTargets() === [1]
    && tokenCount($db, 1) === 0
    && tokenCount($db, 2) === 1 && \app\common\library\Token::check('t-b1', 2));
$passwordBefore = $row1['password'];
\app\common\library\Token::set('t-a3', 1);
editUser($db, 1, ['password' => '', 'nickname' => 'Alice3']);
assertCase('4.2 空白密码编辑不改密码不清令牌', userRow($db, 1)['password'] === $passwordBefore
    && userRow($db, 1)['nickname'] === 'Alice3'
    && count(\MemberStatusTest\MysqlToken::$clearCalls) === 1
    && tokenCount($db, 1) === 1 && \app\common\library\Token::check('t-a3', 1));
resetFixture($db);
\app\common\library\Token::set('t-a1', 1);
\app\common\library\Token::set('t-a2', 1);
\app\common\library\Token::set('t-b1', 2);
editUser($db, 1, ['password' => 'newpass456', 'status' => 'hidden']);
$row1 = userRow($db, 1);
assertCase('4.3 同时改密与禁用仅清理一次', count(\MemberStatusTest\MysqlToken::$clearCalls) === 1
    && clearTargets() === [1]
    && tokenCount($db, 1) === 0
    && $row1['status'] === 'hidden'
    && \app\common\library\Password::verify('newpass456', $row1['password'], $row1['salt'])
    && tokenCount($db, 2) === 1);

// 场景5：令牌清理失败/异常时中断并回滚，不静默成功
resetFixture($db);
\app\common\library\Token::set('t-a1', 1);
\app\common\library\Token::set('t-b1', 2);
\MemberStatusTest\MysqlToken::$failOnId = 1;
$caught = null;
try {
    editUser($db, 1, ['status' => 'hidden']);
} catch (\Throwable $e) {
    $caught = $e;
}
assertCase('5.1 单改禁用清理失败抛出错误', $caught instanceof \Throwable && $caught->getMessage() === '会员令牌清理失败'
    && clearTargets() === [1]);
assertCase('5.2 单改禁用清理失败状态回滚且令牌保留', userRow($db, 1)['status'] === 'normal'
    && tokenCount($db, 1) === 1 && \app\common\library\Token::check('t-a1', 1) && authTokenValid('t-a1')
    && tokenCount($db, 2) === 1);
resetFixture($db);
\app\common\library\Token::set('t-a1', 1);
\MemberStatusTest\MysqlToken::$failOnId = 1;
$caught = null;
try {
    editUser($db, 1, ['password' => 'newpass789']);
} catch (\Throwable $e) {
    $caught = $e;
}
assertCase('5.3 改密清理失败密码回滚且令牌保留', $caught instanceof \Throwable && $caught->getMessage() === '会员令牌清理失败'
    && userRow($db, 1)['password'] === 'old-hash-a'
    && tokenCount($db, 1) === 1);
resetFixture($db);
\app\common\library\Token::set('t-a1', 1);
\MemberStatusTest\MysqlToken::$throwOnId = 1;
$caught = null;
try {
    editUser($db, 1, ['status' => 'hidden']);
} catch (\Throwable $e) {
    $caught = $e;
}
assertCase('5.4 清理驱动异常向上传递并回滚状态', $caught instanceof \Throwable && $caught->getMessage() === '模拟令牌清理异常'
    && userRow($db, 1)['status'] === 'normal'
    && tokenCount($db, 1) === 1);
resetFixture($db);
foreach ([1, 2, 3] as $uid) {
    \app\common\library\Token::set('t-fail-' . $uid, $uid);
}
\MemberStatusTest\MysqlToken::$failOnId = 2;
$caught = null;
try {
    multiUser($db, [1, 2], ['status' => 'hidden']);
} catch (\Throwable $e) {
    $caught = $e;
}
assertCase('5.5 批量清理失败整体回滚', $caught instanceof \Throwable && $caught->getMessage() === '会员令牌清理失败'
    && userRow($db, 1)['status'] === 'normal' && userRow($db, 2)['status'] === 'normal'
    && tokenCount($db, 1) === 1 && tokenCount($db, 2) === 1 && tokenCount($db, 3) === 1
    && clearTargets() === [1, 2]);

// 场景6：无法确定目标ID时拒绝清理与更新，绝不以空ID清理
resetFixture($db);
foreach ([1, 2, 3] as $uid) {
    \app\common\library\Token::set('t-empty-' . $uid, $uid);
}
$caught = null;
try {
    \app\admin\model\User::update(['status' => 'hidden'], ['id' => 1]);
} catch (\Throwable $e) {
    $caught = $e;
}
assertCase('6.1 无会员ID状态更新被拒绝且不调用清理', $caught instanceof \Throwable
    && $caught->getMessage() === '会员ID无效，无法清理令牌'
    && \MemberStatusTest\MysqlToken::$clearCalls === []);
assertCase('6.2 无会员ID更新未改写状态且未清理任何令牌', userRow($db, 1)['status'] === 'normal'
    && tokenCount($db, 1) === 1 && tokenCount($db, 2) === 1 && tokenCount($db, 3) === 1);

// 使用真实控制器方法，仅替换请求上下文与响应出口。
require_once $root . '/app/common.php';
class MemberBatchResponse extends RuntimeException {}
class MemberBatchController extends \app\admin\controller\user\User
{
    // 注入请求与隔离的会员数据范围。
    public function __construct($ids, $params)
    {
        $this->request = (new \think\Request())->withServer(['REQUEST_METHOD' => 'POST'])
            ->withPost(['ids' => $ids, 'params' => $params]);
        $this->model = new \app\admin\model\User();
        $this->auth = new class {
            // 模拟不受通用字段限制的超管。
            public function isSuperAdmin() { return true; }
        };
    }

    // 将第三位会员排除在可管理范围外。
    protected function getDataLimitWhere() { return [['id', 'in', [1, 2]]]; }

    // 记录控制器拒绝响应。
    protected function error($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new MemberBatchResponse($msg, 0);
    }

    // 记录控制器成功响应。
    protected function success($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new MemberBatchResponse($msg, 1);
    }
}

// 调用批量入口并返回实际响应状态。
function runMemberBatch($ids, $params)
{
    try {
        (new MemberBatchController($ids, $params))->multi();
    } catch (MemberBatchResponse $response) {
        return $response->getCode() === 1;
    }
    throw new RuntimeException('缺少批量操作响应');
}

foreach (['money', 'score'] as $field) {
    $db->execute("CREATE TABLE im_user_{$field}_log (id INTEGER PRIMARY KEY, user_id INTEGER, {$field} NUMERIC, before NUMERIC, after NUMERIC, memo TEXT, createtime INTEGER)");
}
foreach (['id=9', 'id=2&money=20', 'id=9999999999999999999999999', 'score=55', 'password=bad'] as $extra) {
    resetFixture($db);
    \app\common\library\Token::set('target', 1);
    \app\common\library\Token::set('other', 2);
    $ok = runMemberBatch('1', 'status=hidden&' . $extra);
    assertCase('批量拒绝附加字段 ' . $extra, !$ok && clearTargets() === []
        && tokenCount($db, 1) === 1 && tokenCount($db, 2) === 1
        && userRow($db, 1)['status'] === 'normal' && userRow($db, 2)['status'] === 'normal'
        && !$db->name('user_money_log')->count() && !$db->name('user_score_log')->count());
}
resetFixture($db);
foreach ([1, 2, 3] as $uid) {
    \app\common\library\Token::set('batch-' . $uid, $uid);
}
foreach (['1,0', '1,2x', '1,4294967296', '01', [true], [1.0], [[]]] as $badIds) {
    assertCase('拒绝异常ID ' . json_encode($badIds), !runMemberBatch($badIds, 'status=hidden') && !clearTargets());
}
foreach ([2, 9, '99999999999999999999'] as $newId) {
    $rejected = false;
    try {
        editUser($db, 1, ['id' => $newId, 'status' => 'hidden', 'money' => 20, 'score' => 7]);
    } catch (RuntimeException $e) {
        $rejected = $e->getMessage() === '会员ID无效，无法清理令牌';
    }
    assertCase('模型拒绝变更目标 ' . $newId, $rejected && !clearTargets()
        && !$db->name('user_money_log')->count() && !$db->name('user_score_log')->count());
}
assertCase('拒绝范围外整批', !runMemberBatch('1,3', 'status=hidden') && clearTargets() === []);
assertCase('拒绝非法状态', !runMemberBatch('1', 'status=invalid'));
\MemberStatusTest\MysqlToken::$failOnId = 2;
assertCase('批量失败回滚', !runMemberBatch('1,2', 'status=hidden')
    && userRow($db, 1)['status'] === 'normal' && tokenCount($db, 1) === 1);
\MemberStatusTest\MysqlToken::reset();
assertCase('批量仅撤销所选会员', runMemberBatch('2,1', 'status=hidden') && clearTargets() === [1, 2]
    && tokenCount($db, 3) === 1 && userRow($db, 3)['status'] === 'normal');
assertCase('重新启用及去重', runMemberBatch([1, 2, 2], 'status=normal') && userRow($db, 2)['status'] === 'normal'
    && clearTargets() === [1, 2, 1, 2]);
editUser($db, 1, ['money' => 12, 'score' => 3]);
foreach (['money' => 12, 'score' => 3] as $field => $amount) {
    $log = $db->name('user_' . $field . '_log')->order('id', 'desc')->find();
    assertCase('正常单改日志 ' . $field, $log['user_id'] == 1 && $log['before'] == 0
        && $log['after'] == $amount && $log[$field] == $amount);
}

// 使用真实组别和规则查询验证授权，避免替身遗漏会员组状态。
resetFixture($db);
$db->execute('CREATE TABLE im_user_group (id INTEGER PRIMARY KEY, rules TEXT, status TEXT)');
$db->execute('CREATE TABLE im_user_rule (id INTEGER PRIMARY KEY, pid INTEGER, name TEXT, title TEXT, ismenu INTEGER, status TEXT, weigh INTEGER DEFAULT 0, createtime INTEGER, updatetime INTEGER)');
$db->execute('INSERT INTO im_user_group VALUES (1, ?, ?), (2, ?, ?)', ['1', 'normal', '1', 'hidden']);
$db->execute('INSERT INTO im_user_rule (id,pid,name,title,ismenu,status) VALUES (1, 0, ?, ?, 0, ?)', ['Api/Sample/View', '示例', 'normal']);
$db->execute('UPDATE im_user SET group_id = id WHERE id IN (1, 2, 3)');
foreach ([1, 2, 3] as $memberId) {
    \app\common\library\Token::set('group-' . $memberId, $memberId);
}
$auth = new \app\common\library\Auth();
assertCase('正常组混合大小写规则可授权', $auth->init('group-1') && $auth->check('sample/view', 'api'));
$db->execute("UPDATE im_user_group SET status = 'hidden' WHERE id = 1");
assertCase('同一请求内会员组停用立即失去授权', !$auth->check('sample/view', 'api'));
$db->execute("UPDATE im_user_group SET status = 'normal' WHERE id = 1");
assertCase('同一请求内会员组恢复后重新授权', $auth->check('sample/view', 'api'));
assertCase('切换账号后停用组不能沿用原账号授权', $auth->logout() && $auth->init('group-2') && !$auth->check('sample/view', 'api'));
assertCase('退出后原令牌已撤销', !\app\common\library\Token::get('group-1'));
foreach ([2 => '停用组', 3 => '不存在的组', 1 => '停用规则'] as $memberId => $label) {
    if ($memberId === 1) {
        // 首次登录令牌已由 logout 撤销，重新签发以单独验证规则状态。
        \app\common\library\Token::set('group-1', 1);
        $db->execute('UPDATE im_user_rule SET status = ?', ['hidden']);
    }
    $auth = new \app\common\library\Auth();
    assertCase($label . '不授权', $auth->init('group-' . $memberId) && !$auth->check('sample/view', 'api'));
}

resetFixture($db);
editUser($db, 1, ['birthday' => '2000-02-29']);
assertCase('后台编辑保留有效生日', userRow($db, 1)['birthday'] === '2000-02-29');
editUser($db, 1, ['birthday' => '']);
assertCase('清空生日写 NULL', userRow($db, 1)['birthday'] === null);
$newUser = new \app\admin\model\User();
$newUser->save(['username' => 'newmember', 'nickname' => 'newmember', 'birthday' => '', 'password' => 'temporary-example', 'status' => 'normal']);
assertCase('新增会员空生日写 NULL', userRow($db, $newUser->id)['birthday'] === null);
$member = \app\admin\model\User::find(1);
assertCase('使用当前 ORM 获取原始会员数据', (int)$member->getOriginData()['id'] === 1);
$registration = new \app\common\library\Auth();
assertCase('已占用账号预检失败', !$registration->canRegister('alice'));
assertCase('新用户可通过注册预检', $registration->canRegister('freename'));
// 两个模型都指向实际安装结构中的 user_rule 表。
foreach (['user_rule' => \app\common\model\UserRule::class, 'tenant_user_rule' => \app\tenant\model\TenantUserRule::class] as $table => $modelClass) {
    foreach ([0, 91] as $weight) {
        $row = new $modelClass();
        $row->save(['name' => 'item' . $weight, 'weigh' => $weight]);
        $saved = $db->name('user_rule')->where('id', $row->id)->value('weigh');
        assertCase($table . ' 排序权重 ' . $weight, (int)$saved === ($weight ?: (int)$row->id));
    }
}

// 临时生成旧版格式的数据，不读取真实账号信息。
resetFixture($db);
$plain = bin2hex(random_bytes(15));
$salt = bin2hex(random_bytes(3));
$legacy = md5(md5($plain) . $salt);
$db->name('user')->where('id', 1)->update(['password' => $legacy, 'salt' => $salt]);
$login = new \app\common\library\Auth();
assertCase('错误输入不会升级旧密码', !$login->login('alice', 'wrong') && userRow($db, 1)['password'] === $legacy);
assertCase('旧版会员可正常登录', $login->login('alice', $plain) && $login->isLogin());
$upgraded = userRow($db, 1);
assertCase('登录后更新旧摘要并清空旧盐值', $upgraded['salt'] === '' && $upgraded['password'] !== $legacy
    && \app\common\library\Password::verify($plain, $upgraded['password'])
    && !\app\common\library\Password::needsRehash($upgraded['password']));

echo PHP_EOL . 'PHP ' . PHP_VERSION . '  通过 ' . ($total - $failures) . '/' . $total . '  失败 ' . $failures . PHP_EOL;
exit($failures > 0 ? 1 : 0);
