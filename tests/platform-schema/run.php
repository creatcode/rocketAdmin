<?php
/**
 * 平台结构升级隔离测试（TP6）
 * 运行：E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/platform-schema/run.php
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require __DIR__ . '/fake-pdo.php';

use app\common\service\PlatformSchema;

$passed = 0;
$failed = 0;

function assertTrue($condition, $message)
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        return;
    }
    $failed++;
    fwrite(STDERR, "FAIL: {$message}\n");
}

function assertSame($expected, $actual, $message)
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        return;
    }
    $failed++;
    fwrite(STDERR, "FAIL: {$message}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
}

function assertThrows(callable $callback, $expectedMessage, $label)
{
    try {
        $callback();
    } catch (Throwable $e) {
        assertTrue(strpos($e->getMessage(), $expectedMessage) !== false, $label . '（实际：' . $e->getMessage() . '）');
        return $e;
    }
    assertTrue(false, $label . '（未抛出异常）');
    return null;
}

function addAdminAndUser(FakePDO $pdo, $prefix)
{
    $pdo->addTable($prefix . 'admin', [
        'id' => ['Type' => 'int(10) unsigned', 'Null' => 'NO', 'Default' => null, 'Comment' => 'ID'],
        'username' => ['Type' => 'varchar(30)', 'Null' => 'NO', 'Default' => '', 'Comment' => '用户名'],
        'password' => ['Type' => 'varchar(100)', 'Null' => 'NO', 'Default' => '', 'Comment' => '密码'],
    ], [
        ['id' => 1, 'username' => 'admin', 'password' => 'old-hash'],
    ]);
    $pdo->addTable($prefix . 'user', [
        'id' => ['Type' => 'int(10) unsigned', 'Null' => 'NO', 'Default' => null, 'Comment' => 'ID'],
        'username' => ['Type' => 'varchar(30)', 'Null' => 'NO', 'Default' => '', 'Comment' => '用户名'],
        'email' => ['Type' => 'varchar(100)', 'Null' => 'NO', 'Default' => '', 'Comment' => '电子邮箱'],
        'mobile' => ['Type' => 'varchar(11)', 'Null' => 'NO', 'Default' => '', 'Comment' => '手机号码'],
        'password' => ['Type' => 'varchar(100)', 'Null' => 'NO', 'Default' => '', 'Comment' => '密码'],
    ], [
        ['id' => 1, 'username' => 'user1', 'email' => 'u@example.com', 'mobile' => '13800000000', 'password' => 'old-hash'],
    ]);
}

function addAuthRuleTable(FakePDO $pdo, $prefix, array $rows = [])
{
    $pdo->addTable($prefix . 'auth_rule', [
        'id' => ['Type' => 'int(10) unsigned', 'Null' => 'NO', 'Default' => null, 'Comment' => 'ID'],
        'type' => ['Type' => "enum('menu','file')", 'Null' => 'NO', 'Default' => 'file', 'Comment' => '类型'],
        'pid' => ['Type' => 'int(10) unsigned', 'Null' => 'NO', 'Default' => '0', 'Comment' => '父ID'],
        'name' => ['Type' => 'varchar(100)', 'Null' => 'YES', 'Default' => '', 'Comment' => '规则名称'],
        'title' => ['Type' => 'varchar(50)', 'Null' => 'YES', 'Default' => '', 'Comment' => '规则名称'],
    ], $rows, [
        ['Key_name' => 'PRIMARY', 'Column_name' => 'id', 'Non_unique' => 0, 'Sub_part' => null],
        ['Key_name' => 'name', 'Column_name' => 'name', 'Non_unique' => 0, 'Sub_part' => null],
    ]);
}

function addAuthGroupTables(FakePDO $pdo, $prefix)
{
    $pdo->addTable($prefix . 'auth_group', [
        'id' => ['Type' => 'int(10) unsigned', 'Null' => 'NO', 'Default' => null, 'Comment' => 'ID'],
        'name' => ['Type' => 'varchar(50)', 'Null' => 'NO', 'Default' => '', 'Comment' => '组名'],
        'rules' => ['Type' => 'text', 'Null' => 'YES', 'Default' => null, 'Comment' => '权限'],
    ], [
        ['id' => 1, 'name' => '运营', 'rules' => '1,2,3'],
    ]);
    $pdo->addTable($prefix . 'auth_group_access', [
        'uid' => ['Type' => 'int(10) unsigned', 'Null' => 'NO', 'Default' => '0', 'Comment' => '会员ID'],
        'group_id' => ['Type' => 'int(10) unsigned', 'Null' => 'NO', 'Default' => '0', 'Comment' => '组ID'],
    ], [
        ['uid' => 1, 'group_id' => 1],
    ]);
}

function addTenantTables(FakePDO $pdo, $prefix, array $tables = ['tenant', 'tenant_shop', 'tenant_attachment'])
{
    foreach ($tables as $table) {
        if ($table === 'tenant') {
            $pdo->addTable($prefix . 'tenant', [
                'id' => ['Type' => 'int(10) unsigned', 'Null' => 'NO', 'Default' => null, 'Comment' => 'ID'],
                'shop_id' => ['Type' => 'int(10)', 'Null' => 'NO', 'Default' => '0', 'Comment' => '商家ID'],
                'username' => ['Type' => 'varchar(20)', 'Null' => 'NO', 'Default' => '', 'Comment' => '用户名'],
                'password' => ['Type' => 'varchar(100)', 'Null' => 'NO', 'Default' => '', 'Comment' => '密码'],
            ], [
                ['id' => 1, 'shop_id' => 7, 'username' => 'tenant1', 'password' => 'old-hash'],
            ]);
        } elseif ($table === 'tenant_shop') {
            $pdo->addTable($prefix . 'tenant_shop', [
                'id' => ['Type' => 'int(10)', 'Null' => 'NO', 'Default' => null, 'Comment' => 'ID'],
                'tenant_no' => ['Type' => 'varchar(50)', 'Null' => 'NO', 'Default' => '', 'Comment' => '租户编号'],
                'name' => ['Type' => 'varchar(100)', 'Null' => 'NO', 'Default' => '', 'Comment' => '店铺名称'],
                'domain' => ['Type' => 'varchar(100)', 'Null' => 'NO', 'Default' => '', 'Comment' => '绑定域名'],
            ], [
                ['id' => 7, 'tenant_no' => 'T001', 'name' => '测试店铺', 'domain' => 't.example.com'],
            ]);
        } elseif ($table === 'tenant_attachment') {
            $pdo->addTable($prefix . 'tenant_attachment', [
                'id' => ['Type' => 'int(10) unsigned', 'Null' => 'NO', 'Default' => null, 'Comment' => 'ID'],
                'shop_id' => ['Type' => 'int(10) unsigned', 'Null' => 'NO', 'Default' => '0', 'Comment' => '商家ID'],
                'url' => ['Type' => 'varchar(255)', 'Null' => 'NO', 'Default' => '', 'Comment' => '物理路径'],
                'filename' => ['Type' => 'varchar(100)', 'Null' => 'NO', 'Default' => '', 'Comment' => '文件名称'],
            ], [
                ['id' => 3, 'shop_id' => 7, 'url' => '/uploads/a.png', 'filename' => 'a.png'],
            ]);
        } else {
            $pdo->addTable($prefix . $table, [
                'id' => ['Type' => 'int(10) unsigned', 'Null' => 'NO', 'Default' => null, 'Comment' => 'ID'],
                'shop_id' => ['Type' => 'int(10)', 'Null' => 'NO', 'Default' => '0', 'Comment' => '商家ID'],
            ]);
        }
    }
}

function ruleRows(FakePDO $pdo, $table, $name)
{
    return array_values(array_filter($pdo->tables[$table]['rows'], static function ($row) use ($name) {
        return ($row['name'] ?? null) === $name;
    }));
}

function countExecutedContaining(FakePDO $pdo, $needle)
{
    return count(array_filter($pdo->executed, static function ($sql) use ($needle) {
        return strpos($sql, $needle) !== false;
    }));
}

$schema = new PlatformSchema();

// 1. 纯平台旧库：只升级平台部分，不创建任何租户对象。
$pdo = new FakePDO();
addAdminAndUser($pdo, 'pre_');
addAuthRuleTable($pdo, 'pre_', [
    ['id' => 1, 'pid' => 0, 'name' => 'custom.keep', 'title' => '自定义节点'],
]);
$columns = ['id' => ['Type' => 'int unsigned'], 'ip' => ['Type' => 'varchar(30)'], 'event' => ['Type' => 'varchar(30)'], 'createtime' => ['Type' => 'bigint']];
$pdo->addTable('pre_sms', $columns + ['mobile' => ['Type' => 'varchar(20)']]);
$pdo->addTable('pre_ems', $columns + ['email' => ['Type' => 'varchar(100)']], [], [[
    'Key_name' => 'custom_time', 'Column_name' => 'createtime',
    'Seq_in_index' => 1, 'Index_type' => 'BTREE', 'Sub_part' => null,
]]);
foreach (['text', 'varchar(1000)', 'varbinary(4000)'] as $badType) {
    $bad = new FakePDO();
    $bad->tables = $pdo->tables;
    $bad->tables['pre_sms']['columns']['mobile']['Type'] = $badType;
    assertThrows(function () use ($schema, $bad) {
        $schema->upgrade($bad, 'pre_');
    }, '验证码索引', '拒绝无法完整索引的收件人列 ' . $badType);
    assertSame(0, countExecutedContaining($bad, 'ALTER TABLE'), '索引预检失败时无结构写入');
}
$binary = new FakePDO();
$binary->tables = $pdo->tables;
$binary->tables['pre_sms']['columns']['ip']['Type'] = 'varbinary(45)';
$binary->tables['pre_ems']['columns']['ip']['Type'] = 'binary(16)';
$schema->upgrade($binary, 'pre_');
assertSame(2, countExecutedContaining($binary, 'idx_ip_createtime'), '二进制 IP 字段按字节建索引');
$conflict = new FakePDO();
$conflict->tables = $pdo->tables;
$conflict->tables['pre_ems']['indexes'][0]['Key_name'] = 'idx_ip_createtime';
assertThrows(function () use ($schema, $conflict) {
    $schema->upgrade($conflict, 'pre_');
}, '验证码索引定义冲突', '同名异构索引拒绝升级');
assertSame(0, countExecutedContaining($conflict, 'ALTER TABLE'), '冲突时不提前变更短信表');
$schema->upgrade($pdo, 'pre_');
foreach (['sms' => 'mobile', 'ems' => 'email'] as $suffix => $field) {
    $indexes = $pdo->tables['pre_' . $suffix]['indexes'];
    assertSame(['createtime', 'ip', 'createtime', $field, 'event', 'id'], array_column($indexes, 'Column_name'), '验证码索引顺序 ' . $suffix);
}
assertSame('custom_time', $pdo->tables['pre_ems']['indexes'][0]['Key_name'], '复用同定义不同名索引');
assertSame('varchar(255)', $pdo->tables['pre_admin']['columns']['password']['Type'], '纯平台库应扩宽 admin 密码列');
assertSame('varchar(255)', $pdo->tables['pre_user']['columns']['password']['Type'], '纯平台库应扩宽 user 密码列');
assertTrue(isset($pdo->tables['pre_user']['columns']['loginfailuretime']), '纯平台库应补齐 user.loginfailuretime');
assertSame('YES', $pdo->tables['pre_user']['columns']['email']['Null'], 'user.email 应改为可空');
assertSame(null, $pdo->tables['pre_user']['columns']['email']['Default'], 'user.email 默认值应为 NULL');
assertTrue(isset($pdo->tables['pre_command']), '纯平台库应创建 command 表');
assertTrue(isset($pdo->tables['pre_system_group']), '纯平台库应创建 system_group 表');
assertTrue(isset($pdo->tables['pre_system_group_data']), '纯平台库应创建 system_group_data 表');
assertTrue(!isset($pdo->tables['pre_tenant_command']), '纯平台库不应创建租户命令表');
assertTrue(!isset($pdo->tables['pre_tenant_service_log']), '纯平台库不应创建 tenant_service_log 表');
assertTrue(!isset($pdo->tables['pre_tenant']), '纯平台库不应创建租户表');
$custom = ruleRows($pdo, 'pre_auth_rule', 'custom.keep');
assertSame(1, count($custom), '原有权限节点应保留');
assertSame('自定义节点', $custom[0]['title'], '原有权限节点标题应保留');
assertSame(1, count(ruleRows($pdo, 'pre_auth_rule', 'system')), '应补齐 system 节点');
assertSame(1, count(ruleRows($pdo, 'pre_auth_rule', 'command')), '应补齐 command 节点');
$tenantRuleCount = count(array_filter($pdo->tables['pre_auth_rule']['rows'], static function ($row) {
    return strpos($row['name'], 'tenant.') === 0;
}));
assertSame(0, $tenantRuleCount, '纯平台库不应插入 tenant.* 权限节点');
assertSame(0, countExecutedContaining($pdo, 'tenant'), '纯平台库不应执行租户相关 SQL');
assertSame([], $pdo->locks, '升级后应释放命名锁');

$beforeRules = count($pdo->tables['pre_auth_rule']['rows']);
$beforeTables = count($pdo->tables);
$pdo->executed = [];
$pdo->lockCalls = [];
$schema->upgrade($pdo, 'pre_');
assertSame($beforeRules, count($pdo->tables['pre_auth_rule']['rows']), '纯平台重复运行不应重复插入权限节点');
assertSame($beforeTables, count($pdo->tables), '纯平台重复运行不应增加表');
assertSame(0, countExecutedContaining($pdo, 'ALTER TABLE'), '纯平台重复运行不应再次修改表结构');
assertTrue(in_array('release', array_column($pdo->lockCalls, 0), true), '纯平台重复运行应释放命名锁');
assertSame([], $pdo->locks, '纯平台重复运行后不应持有命名锁');

// 2. 完整租户基线：补齐租户密码列、服务字段、附件字段、日志表及权限节点，且保留原数据。
$pdo = new FakePDO();
addAdminAndUser($pdo, 'pre_');
addAuthRuleTable($pdo, 'pre_', [
    ['id' => 50, 'pid' => 0, 'name' => 'tenant.shop', 'title' => '租户列表自定义'],
    ['id' => 51, 'pid' => 50, 'name' => 'tenant.shop/detail', 'title' => '自定义详情'],
    ['id' => 60, 'pid' => 0, 'name' => 'custom.keep', 'title' => '保留节点'],
]);
addAuthGroupTables($pdo, 'pre_');
addTenantTables($pdo, 'pre_');
$schema->upgrade($pdo, 'pre_');
assertSame('varchar(255)', $pdo->tables['pre_admin']['columns']['password']['Type'], '完整租户库应扩宽 admin 密码列');
assertSame('varchar(255)', $pdo->tables['pre_user']['columns']['password']['Type'], '完整租户库应扩宽 user 密码列');
assertSame('varchar(255)', $pdo->tables['pre_tenant']['columns']['password']['Type'], '完整租户库应扩宽 tenant 密码列');
$shopColumns = $pdo->tables['pre_tenant_shop']['columns'];
assertSame('varchar(20)', $shopColumns['service_status']['Type'] ?? null, 'tenant_shop 应补齐 service_status');
assertSame('varchar(255)', $shopColumns['service_reason']['Type'] ?? null, 'tenant_shop 应补齐 service_reason');
assertSame('int unsigned', $shopColumns['service_version']['Type'] ?? null, 'tenant_shop 应补齐 service_version');
assertTrue(isset($shopColumns['domain']), 'tenant_shop 原有字段应保留');
assertSame('测试店铺', $pdo->tables['pre_tenant_shop']['rows'][0]['name'] ?? null, 'tenant_shop 原有数据应保留');
$attachmentColumns = $pdo->tables['pre_tenant_attachment']['columns'];
assertSame('varchar(50)', $attachmentColumns['category']['Type'] ?? null, 'tenant_attachment 应补齐 category');
assertSame('int unsigned', $attachmentColumns['admin_id']['Type'] ?? null, 'tenant_attachment 应补齐 admin_id');
assertTrue(isset($attachmentColumns['url']), 'tenant_attachment 原有字段应保留');
assertSame('/uploads/a.png', $pdo->tables['pre_tenant_attachment']['rows'][0]['url'] ?? null, 'tenant_attachment 原有数据应保留');
assertTrue(isset($pdo->tables['pre_tenant_service_log']), '完整租户库应创建 tenant_service_log 表');
assertTrue(isset($pdo->tables['pre_tenant_command']['columns']['admin_id']), '租户基线缺少在线命令表时补齐含执行人的结构');
$logColumns = array_keys($pdo->tables['pre_tenant_service_log']['columns']);
foreach (['id', 'shop_id', 'action', 'admin_id', 'admin_name', 'remark', 'before_state', 'after_state', 'createtime'] as $field) {
    assertTrue(in_array($field, $logColumns, true), 'tenant_service_log 应包含字段 ' . $field);
}
assertSame(1, count(ruleRows($pdo, 'pre_auth_rule', 'tenant.shop')), '原 tenant.shop 节点不应重复');
assertSame('租户列表自定义', ruleRows($pdo, 'pre_auth_rule', 'tenant.shop')[0]['title'], '原 tenant.shop 标题应保留');
assertSame(1, count(ruleRows($pdo, 'pre_auth_rule', 'tenant.shop/detail')), '已存在的 tenant.shop/detail 不应重复插入');
assertSame('自定义详情', ruleRows($pdo, 'pre_auth_rule', 'tenant.shop/detail')[0]['title'], '已存在权限节点不应被覆盖');
assertSame(1, count(ruleRows($pdo, 'pre_auth_rule', 'custom.keep')), '原自定义权限节点应保留');
$expectedTenantNodes = [
    'tenant.shop/renew' => '租户续期',
    'tenant.shop/package' => '变更租户套餐',
    'tenant.shop/suspend' => '停用租户服务',
    'tenant.shop/resume' => '恢复租户服务',
];
foreach ($expectedTenantNodes as $name => $title) {
    $rows = ruleRows($pdo, 'pre_auth_rule', $name);
    assertSame(1, count($rows), '应补齐权限节点 ' . $name);
    assertSame(50, $rows[0]['pid'] ?? null, '权限节点父ID应为 tenant.shop：' . $name);
    assertSame($title, $rows[0]['title'] ?? null, '权限节点标题应正确：' . $name);
}
assertSame([['id' => 1, 'name' => '运营', 'rules' => '1,2,3']], $pdo->tables['pre_auth_group']['rows'], '原有角色组授权不应被修改');
assertSame([['uid' => 1, 'group_id' => 1]], $pdo->tables['pre_auth_group_access']['rows'], '原有角色组关联不应被修改');
$allSql = array_merge($pdo->queries, $pdo->executed, $pdo->prepared);
assertSame(0, count(array_filter($allSql, static function ($sql) {
    return stripos($sql, 'auth_group') !== false;
})), '升级过程不应读写角色组授权表');
$insertTables = [];
foreach ($pdo->executed as $sql) {
    if (preg_match('/^INSERT INTO `([^`]+)`/i', trim($sql), $matches)) {
        $insertTables[$matches[1]] = true;
    }
}
assertSame(['pre_auth_rule'], array_keys($insertTables), '升级插入仅应写入 auth_rule');
assertSame(0, count(array_filter($pdo->executed, static function ($sql) {
    return (bool)preg_match('/^(UPDATE|DELETE)\b.*auth_rule/i', trim($sql));
})), '升级过程不应改写或删除原有权限节点');
assertSame([], $pdo->locks, '完整租户库升级后应释放命名锁');

$beforeRules = count($pdo->tables['pre_auth_rule']['rows']);
$beforeTables = count($pdo->tables);
$pdo->executed = [];
$pdo->lockCalls = [];
$schema->upgrade($pdo, 'pre_');
assertSame($beforeRules, count($pdo->tables['pre_auth_rule']['rows']), '完整租户重复运行不应重复插入权限节点');
assertSame($beforeTables, count($pdo->tables), '完整租户重复运行不应增加表');
assertSame(0, countExecutedContaining($pdo, 'ALTER TABLE'), '完整租户重复运行不应再次修改表结构');
assertTrue(in_array('release', array_column($pdo->lockCalls, 0), true), '完整租户重复运行应释放命名锁');
assertSame([], $pdo->locks, '完整租户重复运行后不应持有命名锁');

// 3. 缺少平台基线表：在任何 DDL 前拒绝并释放锁。
foreach (['admin', 'user', 'auth_rule'] as $missing) {
    $pdo = new FakePDO();
    if ($missing !== 'admin') {
        $pdo->addTable('pre_admin', ['password' => ['Type' => 'varchar(100)', 'Null' => 'NO', 'Default' => '', 'Comment' => '密码']]);
    }
    if ($missing !== 'user') {
        $pdo->addTable('pre_user', [
            'username' => ['Type' => 'varchar(30)', 'Null' => 'NO', 'Default' => '', 'Comment' => '用户名'],
            'email' => ['Type' => 'varchar(100)', 'Null' => 'YES', 'Default' => null, 'Comment' => '电子邮箱'],
            'mobile' => ['Type' => 'varchar(11)', 'Null' => 'YES', 'Default' => null, 'Comment' => '手机号码'],
            'password' => ['Type' => 'varchar(100)', 'Null' => 'NO', 'Default' => '', 'Comment' => '密码'],
            'loginfailuretime' => ['Type' => 'bigint(16)', 'Null' => 'NO', 'Default' => '0', 'Comment' => '最后登录失败时间'],
        ]);
    }
    if ($missing !== 'auth_rule') {
        addAuthRuleTable($pdo, 'pre_');
    }
    addTenantTables($pdo, 'pre_');
    assertThrows(function () use ($schema, $pdo) {
        $schema->upgrade($pdo, 'pre_');
    }, '缺少升级基线表：pre_' . $missing, '缺少基线表应拒绝：' . $missing);
    assertSame([], $pdo->executed, '缺少基线表时不应执行 DDL：' . $missing);
    assertSame([], $pdo->locks, '缺少基线表时应释放命名锁：' . $missing);
}

// 4. 租户基线部分缺失：在 DDL 前明确拒绝并释放锁。
$partialCases = [
    '缺少 tenant_attachment' => [
        'tables' => ['tenant', 'tenant_shop'],
        'expect' => ['pre_tenant_attachment'],
    ],
    '缺少 tenant 与 tenant_shop' => [
        'tables' => ['tenant_attachment'],
        'expect' => ['pre_tenant', 'pre_tenant_shop'],
    ],
    '仅存在其他租户表' => [
        'tables' => ['tenant_auth_group'],
        'expect' => ['pre_tenant', 'pre_tenant_shop', 'pre_tenant_attachment'],
    ],
];
foreach ($partialCases as $label => $case) {
    $pdo = new FakePDO();
    addAdminAndUser($pdo, 'pre_');
    addAuthRuleTable($pdo, 'pre_');
    addTenantTables($pdo, 'pre_', $case['tables']);
    $error = assertThrows(function () use ($schema, $pdo) {
        $schema->upgrade($pdo, 'pre_');
    }, '缺少租户升级基线表', '租户基线部分缺失应拒绝：' . $label);
    foreach ($case['expect'] as $missingTable) {
        assertTrue($error !== null && strpos($error->getMessage(), $missingTable) !== false, '拒绝信息应包含缺失表 ' . $missingTable . '：' . $label);
    }
    assertSame([], $pdo->executed, '租户基线部分缺失时不应执行任何 DDL：' . $label);
    assertSame('varchar(100)', $pdo->tables['pre_admin']['columns']['password']['Type'], '租户基线部分缺失时密码列不应被修改：' . $label);
    assertTrue(!isset($pdo->tables['pre_command']), '租户基线部分缺失时不应创建平台表：' . $label);
    assertSame([], $pdo->locks, '租户基线部分缺失时应释放命名锁：' . $label);
}

// 5. 密码列结构异常：在任何 DDL 前拒绝并释放锁。
$pdo = new FakePDO();
addAdminAndUser($pdo, 'pre_');
addAuthRuleTable($pdo, 'pre_');
addTenantTables($pdo, 'pre_');
$pdo->tables['pre_tenant']['columns']['password']['Type'] = 'text';
assertThrows(function () use ($schema, $pdo) {
    $schema->upgrade($pdo, 'pre_');
}, '密码列结构与升级基线不符：pre_tenant', '租户密码列结构异常应拒绝');
assertSame([], $pdo->executed, '密码列结构异常时不应执行任何 DDL');
assertSame([], $pdo->locks, '密码列结构异常时应释放命名锁');

// 6. 命名锁占用与执行异常释放。
$pdo = new FakePDO();
addAdminAndUser($pdo, 'pre_');
addAuthRuleTable($pdo, 'pre_');
addTenantTables($pdo, 'pre_');
$pdo->lockResult = 0;
assertThrows(function () use ($schema, $pdo) {
    $schema->upgrade($pdo, 'pre_');
}, '数据库结构正在升级', '命名锁被占用时应拒绝');
assertSame([], $pdo->executed, '命名锁被占用时不应执行 DDL');
assertSame([], $pdo->locks, '命名锁被占用时不应持有锁');
assertTrue(!in_array('release', array_column($pdo->lockCalls, 0), true), '未获取到锁时不应调用释放');

$pdo = new FakePDO();
addAdminAndUser($pdo, 'pre_');
addAuthRuleTable($pdo, 'pre_', [
    ['id' => 50, 'pid' => 0, 'name' => 'tenant.shop', 'title' => '租户列表'],
]);
addTenantTables($pdo, 'pre_');
$pdo->failMatch = 'tenant_service_log';
assertThrows(function () use ($schema, $pdo) {
    $schema->upgrade($pdo, 'pre_');
}, '模拟执行失败', '执行异常应向上抛出');
assertTrue(in_array('release', array_column($pdo->lockCalls, 0), true), '执行异常时应调用释放命名锁');
assertSame([], $pdo->locks, '执行异常后不应持有命名锁');

// 7. 前缀：自定义前缀与空前缀均可升级，非法前缀在加锁前拒绝。
$pdo = new FakePDO();
addAdminAndUser($pdo, 'zz_');
addAuthRuleTable($pdo, 'zz_', [
    ['id' => 50, 'pid' => 0, 'name' => 'tenant.shop', 'title' => '租户列表'],
]);
addTenantTables($pdo, 'zz_');
$schema->upgrade($pdo, 'zz_');
$expectedLock = 'platform-schema:' . substr(hash('sha256', 'test_db/zz_'), 0, 40);
assertSame(['get', $expectedLock], $pdo->lockCalls[0] ?? null, '命名锁应按数据库和前缀计算');
assertTrue(isset($pdo->tables['zz_command']), '自定义前缀应创建 zz_command');
assertTrue(isset($pdo->tables['zz_tenant_service_log']), '自定义前缀应创建 zz_tenant_service_log');
assertTrue(!isset($pdo->tables['command']), '自定义前缀不应创建无前缀表');
assertSame(1, count(ruleRows($pdo, 'zz_auth_rule', 'tenant.shop/detail')), '自定义前缀应写入 zz_auth_rule');
assertSame([], $pdo->locks, '自定义前缀升级后应释放命名锁');

$pdo = new FakePDO();
addAdminAndUser($pdo, '');
addAuthRuleTable($pdo, '');
$schema->upgrade($pdo, '');
assertTrue(isset($pdo->tables['command']), '空前缀应创建 command 表');
assertSame('varchar(255)', $pdo->tables['admin']['columns']['password']['Type'], '空前缀应扩宽 admin 密码列');
assertSame([], $pdo->locks, '空前缀升级后应释放命名锁');

$pdo = new FakePDO();
assertThrows(function () use ($schema, $pdo) {
    $schema->upgrade($pdo, 'bad-prefix');
}, '数据库表前缀无效', '非法前缀应拒绝');
assertSame([], $pdo->lockCalls, '非法前缀不应加锁');
assertSame([], $pdo->queries, '非法前缀不应查询数据库');
assertSame([], $pdo->executed, '非法前缀不应执行 SQL');

// 8. tenant.shop 父节点缺失：在 DDL 与 UserSchema 升级前拒绝，无写入并释放锁；补齐后重试幂等。
$pdo = new FakePDO();
addAdminAndUser($pdo, 'pre_');
addAuthRuleTable($pdo, 'pre_', [
    ['id' => 60, 'pid' => 0, 'name' => 'custom.keep', 'title' => '保留节点'],
]);
addAuthGroupTables($pdo, 'pre_');
addTenantTables($pdo, 'pre_');
$error = assertThrows(function () use ($schema, $pdo) {
    $schema->upgrade($pdo, 'pre_');
}, 'tenant.shop', '缺少 tenant.shop 父节点应拒绝');
assertTrue($error !== null && strpos($error->getMessage(), '缺少') !== false && strpos($error->getMessage(), '父节点') !== false, '缺少父节点拒绝信息应明确');
assertSame([], $pdo->executed, '缺少父节点时不应执行任何写入或 DDL');
assertSame([], $pdo->locks, '缺少父节点时应释放命名锁');
assertTrue(in_array('release', array_column($pdo->lockCalls, 0), true), '缺少父节点时应调用释放命名锁');
assertSame('varchar(100)', $pdo->tables['pre_admin']['columns']['password']['Type'], '缺少父节点时 admin 密码列不应被修改');
assertSame('varchar(100)', $pdo->tables['pre_user']['columns']['password']['Type'], '缺少父节点时 user 密码列不应被修改');
assertSame('varchar(100)', $pdo->tables['pre_tenant']['columns']['password']['Type'], '缺少父节点时 tenant 密码列不应被修改');
assertTrue(!isset($pdo->tables['pre_user']['columns']['loginfailuretime']), '缺少父节点时不应升级 UserSchema');
assertTrue(!isset($pdo->tables['pre_command']), '缺少父节点时不应创建平台表');
assertTrue(!isset($pdo->tables['pre_tenant_service_log']), '缺少父节点时不应创建租户日志表');
assertSame(0, count(ruleRows($pdo, 'pre_auth_rule', 'tenant.shop/detail')), '缺少父节点时不应插入 tenant.shop/detail');
assertSame(1, count(ruleRows($pdo, 'pre_auth_rule', 'custom.keep')), '缺少父节点时原权限节点应保留');
assertSame([['id' => 1, 'name' => '运营', 'rules' => '1,2,3']], $pdo->tables['pre_auth_group']['rows'], '缺少父节点时角色组授权不应被修改');
assertSame([['uid' => 1, 'group_id' => 1]], $pdo->tables['pre_auth_group_access']['rows'], '缺少父节点时角色组关联不应被修改');
assertSame(0, count(array_filter(array_merge($pdo->queries, $pdo->executed, $pdo->prepared), static function ($sql) {
    return stripos($sql, 'auth_group') !== false;
})), '缺少父节点时不应读写角色组授权表');

$pdo->tables['pre_auth_rule']['rows'][] = ['id' => 50, 'pid' => 0, 'name' => 'tenant.shop', 'title' => '租户列表'];
$pdo->executed = [];
$pdo->lockCalls = [];
$schema->upgrade($pdo, 'pre_');
foreach (['tenant.shop/detail', 'tenant.shop/renew', 'tenant.shop/package', 'tenant.shop/suspend', 'tenant.shop/resume'] as $name) {
    $rows = ruleRows($pdo, 'pre_auth_rule', $name);
    assertSame(1, count($rows), '补齐父节点重试后应插入操作节点 ' . $name);
    assertSame(50, $rows[0]['pid'] ?? null, '补齐父节点重试后父ID应为 tenant.shop：' . $name);
}
assertSame([], $pdo->locks, '补齐父节点重试后应释放命名锁');
$beforeRules = count($pdo->tables['pre_auth_rule']['rows']);
$pdo->executed = [];
$pdo->lockCalls = [];
$schema->upgrade($pdo, 'pre_');
assertSame($beforeRules, count($pdo->tables['pre_auth_rule']['rows']), '补齐父节点重试后再次运行不应重复插入权限节点');
assertSame(0, countExecutedContaining($pdo, 'ALTER TABLE'), '补齐父节点重试后再次运行不应修改表结构');
assertSame([], $pdo->locks, '补齐父节点重试后再次运行应释放命名锁');

// 9. tenant.shop 父节点重复：在 DDL 与 UserSchema 升级前拒绝，无写入并释放锁；去重后重试成功。
$pdo = new FakePDO();
addAdminAndUser($pdo, 'pre_');
addAuthRuleTable($pdo, 'pre_', [
    ['id' => 50, 'pid' => 0, 'name' => 'tenant.shop', 'title' => '租户列表A'],
    ['id' => 51, 'pid' => 50, 'name' => 'tenant.shop/detail', 'title' => '自定义详情'],
    ['id' => 52, 'pid' => 0, 'name' => 'tenant.shop', 'title' => '租户列表B'],
    ['id' => 60, 'pid' => 0, 'name' => 'custom.keep', 'title' => '保留节点'],
]);
addAuthGroupTables($pdo, 'pre_');
addTenantTables($pdo, 'pre_');
$error = assertThrows(function () use ($schema, $pdo) {
    $schema->upgrade($pdo, 'pre_');
}, 'tenant.shop', '重复 tenant.shop 父节点应拒绝');
assertTrue($error !== null && strpos($error->getMessage(), '重复') !== false && strpos($error->getMessage(), '父节点') !== false, '重复父节点拒绝信息应明确');
assertSame([], $pdo->executed, '重复父节点时不应执行任何写入或 DDL');
assertSame([], $pdo->locks, '重复父节点时应释放命名锁');
assertTrue(in_array('release', array_column($pdo->lockCalls, 0), true), '重复父节点时应调用释放命名锁');
assertSame('varchar(100)', $pdo->tables['pre_admin']['columns']['password']['Type'], '重复父节点时 admin 密码列不应被修改');
assertSame('varchar(100)', $pdo->tables['pre_user']['columns']['password']['Type'], '重复父节点时 user 密码列不应被修改');
assertSame('varchar(100)', $pdo->tables['pre_tenant']['columns']['password']['Type'], '重复父节点时 tenant 密码列不应被修改');
assertTrue(!isset($pdo->tables['pre_user']['columns']['loginfailuretime']), '重复父节点时不应升级 UserSchema');
assertTrue(!isset($pdo->tables['pre_command']), '重复父节点时不应创建平台表');
assertTrue(!isset($pdo->tables['pre_tenant_service_log']), '重复父节点时不应创建租户日志表');
assertSame(2, count(ruleRows($pdo, 'pre_auth_rule', 'tenant.shop')), '重复父节点时不应擅自合并或删除父节点');
assertSame(1, count(ruleRows($pdo, 'pre_auth_rule', 'tenant.shop/detail')), '重复父节点时不应新增操作节点');
assertSame('自定义详情', ruleRows($pdo, 'pre_auth_rule', 'tenant.shop/detail')[0]['title'], '重复父节点时已有节点不应被覆盖');
assertSame(0, count(ruleRows($pdo, 'pre_auth_rule', 'tenant.shop/renew')), '重复父节点时不应插入 tenant.shop/renew');
assertSame([['id' => 1, 'name' => '运营', 'rules' => '1,2,3']], $pdo->tables['pre_auth_group']['rows'], '重复父节点时角色组授权不应被修改');
assertSame([['uid' => 1, 'group_id' => 1]], $pdo->tables['pre_auth_group_access']['rows'], '重复父节点时角色组关联不应被修改');
assertSame(0, count(array_filter(array_merge($pdo->queries, $pdo->executed, $pdo->prepared), static function ($sql) {
    return stripos($sql, 'auth_group') !== false;
})), '重复父节点时不应读写角色组授权表');

$pdo->tables['pre_auth_rule']['rows'] = array_values(array_filter($pdo->tables['pre_auth_rule']['rows'], static function ($row) {
    return ($row['id'] ?? null) !== 52;
}));
$pdo->executed = [];
$pdo->lockCalls = [];
$schema->upgrade($pdo, 'pre_');
assertSame(1, count(ruleRows($pdo, 'pre_auth_rule', 'tenant.shop')), '去重后重试应保留唯一父节点');
assertSame(1, count(ruleRows($pdo, 'pre_auth_rule', 'tenant.shop/detail')), '去重后重试不应重复已有节点');
assertSame('自定义详情', ruleRows($pdo, 'pre_auth_rule', 'tenant.shop/detail')[0]['title'], '去重后重试应保留已有节点标题');
foreach (['tenant.shop/renew', 'tenant.shop/package', 'tenant.shop/suspend', 'tenant.shop/resume'] as $name) {
    $rows = ruleRows($pdo, 'pre_auth_rule', $name);
    assertSame(1, count($rows), '去重后重试应插入操作节点 ' . $name);
    assertSame(50, $rows[0]['pid'] ?? null, '去重后重试父ID应为 tenant.shop：' . $name);
}
assertSame([], $pdo->locks, '去重后重试应释放命名锁');

// 10. 重叠前缀：pre_ 纯平台与另一套 pre_tenant_aux_ 表并存不应误判为部分租户基线。
$pdo = new FakePDO();
addAdminAndUser($pdo, 'pre_');
addAuthRuleTable($pdo, 'pre_', [
    ['id' => 60, 'pid' => 0, 'name' => 'custom.keep', 'title' => '保留节点'],
]);
foreach (['pre_tenant_aux_admin', 'pre_tenant_aux_auth_rule', 'pre_tenant_aux_tenant', 'pre_tenant_aux_tenant_shop', 'pre_tenant_aux_tenant_attachment'] as $otherTable) {
    $pdo->addTable($otherTable, [
        'id' => ['Type' => 'int(10) unsigned', 'Null' => 'NO', 'Default' => null, 'Comment' => 'ID'],
    ], [
        ['id' => 1],
    ]);
}
$schema->upgrade($pdo, 'pre_');
assertTrue(isset($pdo->tables['pre_command']), '重叠前缀纯平台库应创建 pre_command');
assertTrue(!isset($pdo->tables['pre_tenant']), '重叠前缀纯平台库不应创建 pre_tenant');
assertTrue(!isset($pdo->tables['pre_tenant_service_log']), '重叠前缀纯平台库不应创建 pre_tenant_service_log');
assertSame(0, count(array_filter($pdo->tables['pre_auth_rule']['rows'], static function ($row) {
    return strpos($row['name'], 'tenant.') === 0;
})), '重叠前缀纯平台库不应插入 tenant.* 权限节点');
assertSame(0, countExecutedContaining($pdo, 'tenant'), '重叠前缀纯平台库不应执行租户相关 SQL');
assertSame(1, count($pdo->tables['pre_tenant_aux_tenant']['rows']), '重叠前缀其他表数据不应被修改');
assertSame([], $pdo->locks, '重叠前缀升级后应释放命名锁');

// 11. 执行失败后重试：失败释放锁，重试幂等成功。
$pdo = new FakePDO();
addAdminAndUser($pdo, 'pre_');
addAuthRuleTable($pdo, 'pre_', [
    ['id' => 50, 'pid' => 0, 'name' => 'tenant.shop', 'title' => '租户列表'],
]);
addAuthGroupTables($pdo, 'pre_');
addTenantTables($pdo, 'pre_');
$pdo->failMatch = 'tenant_service_log';
assertThrows(function () use ($schema, $pdo) {
    $schema->upgrade($pdo, 'pre_');
}, '模拟执行失败', '执行异常应向上抛出');
assertTrue(in_array('release', array_column($pdo->lockCalls, 0), true), '执行异常时应调用释放命名锁');
assertSame([], $pdo->locks, '执行异常后不应持有命名锁');
$pdo->failMatch = null;
$pdo->executed = [];
$pdo->lockCalls = [];
$schema->upgrade($pdo, 'pre_');
assertTrue(isset($pdo->tables['pre_tenant_service_log']), '失败重试后应创建 tenant_service_log');
foreach (['tenant.shop/detail', 'tenant.shop/renew', 'tenant.shop/package', 'tenant.shop/suspend', 'tenant.shop/resume'] as $name) {
    $rows = ruleRows($pdo, 'pre_auth_rule', $name);
    assertSame(1, count($rows), '失败重试后应补齐操作节点 ' . $name);
    assertSame(50, $rows[0]['pid'] ?? null, '失败重试后父ID应为 tenant.shop：' . $name);
}
assertSame([], $pdo->locks, '失败重试后应释放命名锁');
$beforeRules = count($pdo->tables['pre_auth_rule']['rows']);
$pdo->executed = [];
$schema->upgrade($pdo, 'pre_');
assertSame($beforeRules, count($pdo->tables['pre_auth_rule']['rows']), '失败重试后再次运行不应重复插入权限节点');
assertSame([], $pdo->locks, '失败重试后再次运行应释放命名锁');

// 12. PDO 替身按匹配行和唯一约束模拟 tenant.shop 操作节点插入：零、一、两个父节点。
$tenantInsertSql = "INSERT INTO `pre_auth_rule` (`type`,`pid`,`name`,`title`,`icon`,`condition`,`remark`,`ismenu`,`createtime`,`updatetime`,`weigh`,`status`) SELECT 'file', r.id, 'tenant.shop/detail', '租户详情', 'fa fa-circle-o', '', '', 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 0, 'normal' FROM `pre_auth_rule` r WHERE r.name='tenant.shop' AND NOT EXISTS (SELECT 1 FROM `pre_auth_rule` n WHERE n.name='tenant.shop/detail')";

$pdo = new FakePDO();
addAuthRuleTable($pdo, 'pre_', [
    ['id' => 60, 'pid' => 0, 'name' => 'custom.keep', 'title' => '保留节点'],
]);
$pdo->exec($tenantInsertSql);
assertSame(1, count($pdo->tables['pre_auth_rule']['rows']), 'PDO 替身零个父节点时不应插入操作节点');
assertSame(0, count(ruleRows($pdo, 'pre_auth_rule', 'tenant.shop/detail')), 'PDO 替身零个父节点时操作节点不存在');

$pdo = new FakePDO();
addAuthRuleTable($pdo, 'pre_', [
    ['id' => 50, 'pid' => 0, 'name' => 'tenant.shop', 'title' => '租户列表'],
]);
$pdo->exec($tenantInsertSql);
$detailRows = ruleRows($pdo, 'pre_auth_rule', 'tenant.shop/detail');
assertSame(1, count($detailRows), 'PDO 替身一个父节点时应插入一条操作节点');
assertSame(50, $detailRows[0]['pid'] ?? null, 'PDO 替身一个父节点时父ID应正确');

$pdo = new FakePDO();
addAuthRuleTable($pdo, 'pre_', [
    ['id' => 50, 'pid' => 0, 'name' => 'tenant.shop', 'title' => '租户列表A'],
    ['id' => 52, 'pid' => 0, 'name' => 'tenant.shop', 'title' => '租户列表B'],
]);
assertThrows(function () use ($pdo, $tenantInsertSql) {
    $pdo->exec($tenantInsertSql);
}, '唯一约束冲突', 'PDO 替身两个父节点时应按唯一约束拒绝');
assertSame(2, count($pdo->tables['pre_auth_rule']['rows']), 'PDO 替身唯一约束冲突时不应写入任何子节点');
assertSame(0, count(ruleRows($pdo, 'pre_auth_rule', 'tenant.shop/detail')), 'PDO 替身唯一约束冲突时操作节点不应存在');


$pdo->tables['pre_auth_rule']['indexes'][1]['Non_unique'] = 1;
try {
    $pdo->exec($tenantInsertSql);
} catch (RuntimeException $error) {
    assertTrue(false, $error->getMessage());
}
assertSame(2, count(ruleRows($pdo, 'pre_auth_rule', 'tenant.shop/detail')), '普通索引允许两条匹配记录');

$pdo = new FakePDO();
addAdminAndUser($pdo, 'pre_');
addAuthRuleTable($pdo, 'pre_', [['id' => 50, 'name' => 'tenant.shop']]);
addAdminAndUser($pdo, 'pre_tenant_');
addAuthRuleTable($pdo, 'pre_tenant_');
$pdo->addTable('pre_tenant_attachment', ['id' => [], 'user_id' => [], 'url' => []]);
$attachment = $pdo->tables['pre_tenant_attachment'];
$pdo->tables['pre_tenant_auth_rule']['columns']['url'] = [];
$pdo->addTable('pre_tenant_category', ['id' => [], 'name' => [], 'type' => [], 'nickname' => []]);
$pdo->addTable('pre_tenant_config', ['id' => [], 'name' => [], 'visible' => [], 'value' => []]);
$pdo->addTable('pre_tenant_command', ['id' => [], 'command' => []]);
$pdo->addTable('pre_tenant_auth_group_access', ['uid' => [], 'group_id' => []]);

// 相邻平台存在时，逐表替换为租户残表，确认在首次写入之前拒绝。
$baseTables = $pdo->tables;
foreach ([
    'category' => ['id', 'name', 'code', 'default_package_id', 'remark'],
    'config' => ['id', 'name', 'group', 'default'],
    'auth_rule' => ['id', 'name', 'condition', 'remark', 'ismenu'],
    'auth_group' => ['id', 'shop_id', 'name'],
    'attachment' => ['id', 'shop_id', 'url'],
] as $suffix => $fields) {
    $partial = new FakePDO();
    $partial->tables = $baseTables;
    $partial->addTable('pre_tenant_' . $suffix, array_fill_keys($fields, []));
    assertThrows(function () use ($schema, $partial) {
        $schema->upgrade($partial, 'pre_');
    }, '缺少租户升级基线表', '相邻平台不能掩盖租户残表 ' . $suffix);
    assertTrue(!$partial->executed && !isset($partial->tables['pre_command']), '残表拒绝前无写入 ' . $suffix);
    assertSame([], $partial->locks, '残表拒绝后释放锁 ' . $suffix);
}
try {
    $schema->upgrade($pdo, 'pre_');
    assertTrue(isset($pdo->tables['pre_command']), '重叠前缀仍可升级纯平台');
} catch (RuntimeException $error) {
    assertTrue(false, $error->getMessage());
}
addTenantTables($pdo, 'pre_', ['tenant', 'tenant_shop']);
$pdo->executed = [];
assertThrows(function () use ($schema, $pdo) {
    $schema->upgrade($pdo, 'pre_');
}, 'tenant_attachment', '普通附件表不能充当租户附件表');
assertSame([], $pdo->executed, '归属不符时禁止写入');
assertSame([], $pdo->locks, '归属不符释放锁');
assertSame($attachment, $pdo->tables['pre_tenant_attachment'], '其他平台附件保持不变');

// 旧插件已有执行人，内置租户历史缺执行人。只扩容，保留旧行和宽字段。
$historyDb = new FakePDO();
addAdminAndUser($historyDb, 'hx_');
addAuthRuleTable($historyDb, 'hx_', [['id' => 50, 'name' => 'tenant.shop']]);
addAuthGroupTables($historyDb, 'hx_');
addTenantTables($historyDb, 'hx_');
$columns = [
    'id' => ['Type' => 'int unsigned'],
    'params' => ['Type' => 'varchar(1500)'],
    'command' => ['Type' => 'varchar(1500)'],
    'content' => ['Type' => 'text', 'Null' => 'YES', 'Default' => null],
];
$oldRows = [['id' => 15, 'admin_id' => 72, 'params' => '{}', 'command' => 'original', 'content' => 'ok']];
$historyDb->addTable('hx_command', $columns + ['admin_id' => ['Type' => 'int unsigned']], $oldRows);
$columns['content']['Type'] = 'longtext';
$historyDb->addTable('hx_tenant_command', $columns);
$incompatible = new FakePDO();
$incompatible->tables = $historyDb->tables;
$incompatible->tables['hx_tenant_command']['columns']['params']['Type'] = 'json';
assertThrows(function () use ($schema, $incompatible) {
    $schema->upgrade($incompatible, 'hx_');
}, 'hx_tenant_command.params', '非标准历史列升级前停止');
assertSame([], $incompatible->executed, '历史预检拒绝时尚未执行写操作');
assertSame([], $incompatible->locks, '历史预检拒绝时释放锁');
$schema->upgrade($historyDb, 'hx_');
assertSame($oldRows, $historyDb->tables['hx_command']['rows'], '保留插件命令内容和原执行人');
assertSame('mediumtext', $historyDb->tables['hx_command']['columns']['content']['Type'], '升级旧插件 TEXT');
assertSame('longtext', $historyDb->tables['hx_tenant_command']['columns']['content']['Type'], '不缩窄自定义 LONGTEXT');
foreach (['hx_command', 'hx_tenant_command'] as $table) {
    $fields = $historyDb->tables[$table]['columns'];
    assertSame('int unsigned', $fields['admin_id']['Type'], $table . ' 补齐执行人');
    assertSame('mediumtext', $fields['params']['Type'], $table . ' 扩容参数');
    assertSame('mediumtext', $fields['command']['Type'], $table . ' 扩容命令');
}
$historyDb->executed = [];
$schema->upgrade($historyDb, 'hx_');
assertSame(0, countExecutedContaining($historyDb, 'ALTER TABLE'), '命令历史第二次升级无 DDL');

echo "platform-schema TP6: {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
