<?php
/**
 * 安装器配置生成与表检查隔离测试（ThinkPHP 6）
 * 运行：E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/installer-config/run.php
 */

namespace {
    $GLOBALS['__test_root'] = '';
    $GLOBALS['__test_env_override'] = [];
    $GLOBALS['__test_pass'] = 0;
    $GLOBALS['__test_fail'] = 0;

    function root_path()
    {
        return $GLOBALS['__test_root'] . '/';
    }

    function config_path()
    {
        return $GLOBALS['__test_root'] . '/config/';
    }

    function env($name = null, $default = null)
    {
        $key = strtolower((string) $name);
        if (array_key_exists($key, $GLOBALS['__test_env_override'])) {
            return $GLOBALS['__test_env_override'][$key];
        }
        return $default;
    }

    function __($name, ...$args)
    {
        return $args ? vsprintf($name, $args) : $name;
    }

    function var_export_short($var)
    {
        return var_export($var, true);
    }

    function assertTrue($condition, $message)
    {
        if ($condition) {
            $GLOBALS['__test_pass']++;
            echo "PASS: {$message}\n";
            return;
        }
        $GLOBALS['__test_fail']++;
        echo "FAIL: {$message}\n";
    }

    function assertSame($expected, $actual, $message)
    {
        if ($expected === $actual) {
            $GLOBALS['__test_pass']++;
            echo "PASS: {$message}\n";
            return;
        }
        $GLOBALS['__test_fail']++;
        echo "FAIL: {$message} (expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . ")\n";
    }

    function assertThrows(callable $callback, $message)
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            $GLOBALS['__test_pass']++;
            echo "PASS: {$message}\n";
            return $e;
        }
        $GLOBALS['__test_fail']++;
        echo "FAIL: {$message} (no exception)\n";
        return null;
    }
}

namespace util {
    class Random
    {
        public static function alnum($len)
        {
            $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
            $result = '';
            for ($i = 0; $i < $len; $i++) {
                $result .= $chars[random_int(0, strlen($chars) - 1)];
            }
            return $result;
        }
    }
}

namespace {
    $root = dirname(__DIR__, 2);
    $runtime = __DIR__ . '/runtime-' . getmypid() . '-' . bin2hex(random_bytes(4));
    if (!mkdir($runtime . '/config', 0777, true) && !is_dir($runtime . '/config')) {
        fwrite(STDERR, "无法创建测试临时目录\n");
        exit(1);
    }
    $GLOBALS['__test_root'] = $runtime;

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

    require_once $root . '/vendor/topthink/framework/src/think/Env.php';
    require_once $root . '/app/common/service/InstallDatabase.php';
    require_once $root . '/app/common/service/InstallService.php';

    class TestInstallService extends \app\common\service\InstallService
    {
        public $connectCalled = false;

        public function checkEnv(): void
        {
        }

        protected function connectDatabase(array $data)
        {
            $this->connectCalled = true;
            throw new \RuntimeException('安装器不应连接数据库');
        }

        public function callPrepareEnv(array $data)
        {
            return $this->prepareEnvFile($data);
        }

        public function callReplaceEnv(string $content, array $values)
        {
            return $this->replaceDatabaseEnv($content, $values);
        }

        public function callRefreshToken()
        {
            $this->refreshTokenKey();
        }

        public function callReplaceTokenKey(string $content, string $key)
        {
            return $this->replaceTokenKey($content, $key);
        }

        public function callExtractTokenKey(string $content)
        {
            return $this->extractTokenKey($content);
        }

        public function callExtractSqlAdminPrefix(string $sql)
        {
            return $this->extractSqlAdminPrefix($sql);
        }
    }

    class TestInstallDatabase extends \app\common\service\InstallDatabase
    {
        public function callGetCreateTables(string $sql)
        {
            return $this->getCreateTables($sql);
        }

        public function callAssertTablesAvailable(array $tables, array $existingTables)
        {
            $this->assertTablesAvailable($tables, $existingTables);
        }
    }

    class FakeInstallPdoStatement
    {
        public $query;
        public $executions = [];
        private $tables;

        public function __construct(string $query, array $tables)
        {
            $this->query = $query;
            $this->tables = $tables;
        }

        public function execute($params = null)
        {
            $this->executions[] = $params;
            return true;
        }

        public function fetchColumn()
        {
            return 1;
        }

        public function fetchAll($mode = null)
        {
            return $this->tables;
        }

        public function closeCursor()
        {
            return true;
        }
    }

    class FakeInstallPdo extends \PDO
    {
        public $existingTables;
        public $statements = [];
        public $prepared = [];
        public $executedSql = [];

        public function __construct(array $existingTables)
        {
            $this->existingTables = $existingTables;
        }

        public function prepare($query, $options = [])
        {
            $this->statements[] = $query;
            $statement = new FakeInstallPdoStatement($query, $this->existingTables);
            $this->prepared[] = $statement;
            return $statement;
        }

        public function query($query, $fetchMode = null, ...$fetchModeArgs)
        {
            $this->statements[] = $query;
            return new FakeInstallPdoStatement($query, $this->existingTables);
        }

        public function exec($statement)
        {
            $this->executedSql[] = $statement;
            return 0;
        }
    }

    $service = new TestInstallService();
    $database = new TestInstallDatabase();

    $values = [
        'TYPE'     => 'mysql',
        'HOSTNAME' => 'db.local',
        'DATABASE' => 'shop_db',
        'USERNAME' => 'shop_user',
        'PASSWORD' => 'p@ss$1\\2"\' ;#=x',
        'HOSTPORT' => '3307',
        'PREFIX'   => 'pf_',
        'CHARSET'  => 'utf8mb4',
    ];

    // 1. CRLF 配置保留其他配置与行尾，特殊字符可无损回读
    $sampleCrlf = "APP_DEBUG = true\r\n\r\n[APP]\r\nDEFAULT_TIMEZONE = Asia/Shanghai\r\n\r\n[DATABASE]\r\nTYPE = mysql\r\nHOSTNAME = 127.0.0.1\r\nDATABASE = test\r\nUSERNAME = username\r\nPASSWORD = password\r\nHOSTPORT = 3306\r\nCHARSET = utf8\r\nPREFIX = im_\r\nDEBUG = false\r\n\r\n[LANG]\r\nDEFAULT_LANG = zh-cn\r\n";
    $out = $service->callReplaceEnv($sampleCrlf, $values);
    $parsed = parse_ini_string($out, true, INI_SCANNER_RAW);
    $dbSection = array_change_key_case($parsed['DATABASE'] ?? [], CASE_UPPER);
    foreach ($values as $key => $value) {
        assertSame($value, $dbSection[$key] ?? null, 'CRLF 环境配置 ' . $key . ' 无损写入');
    }
    assertTrue(strpos($out, "[APP]\r\nDEFAULT_TIMEZONE = Asia/Shanghai\r\n") !== false, 'CRLF 保留其他配置段');
    assertTrue(strpos($out, "DEBUG = false\r\n") !== false, 'CRLF 保留数据库段其他配置');
    assertTrue(strpos($out, "[LANG]\r\nDEFAULT_LANG = zh-cn\r\n") !== false, 'CRLF 保留后续配置段');
    assertSame(0, preg_match('/(?<!\r)\n/', $out), 'CRLF 行尾未被破坏');

    // 2. LF 配置与特殊字符集合
    $specialPasswords = [
        'plain',
        'p@ss$1\\2',
        'quote"inside',
        "single'inside",
        'semi;hash#space =backtick`',
        'trailing\\',
        '中文密码',
    ];
    foreach ($specialPasswords as $index => $password) {
        $lfValues = $values;
        $lfValues['PASSWORD'] = $password;
        $lfContent = "[DATABASE]\nPASSWORD = old\nDEBUG = false\n";
        $lfOut = $service->callReplaceEnv($lfContent, $lfValues);
        $lfParsed = parse_ini_string($lfOut, true, INI_SCANNER_RAW);
        assertSame($password, $lfParsed['DATABASE']['PASSWORD'] ?? null, 'LF 特殊字符密码回读 ' . $index);
        assertTrue(strpos($lfOut, "DEBUG = false\n") !== false, 'LF 保留数据库段其他配置 ' . $index);
        assertSame(false, strpos($lfOut, "\r"), 'LF 行尾保持不变 ' . $index);
    }

    // 3. 缺少 [DATABASE] 段时追加且保留原内容
    $noSection = "[APP]\r\nDEBUG = true\r\n";
    $appended = $service->callReplaceEnv($noSection, $values);
    assertTrue(strpos($appended, "[APP]\r\nDEBUG = true\r\n") === 0, '缺少数据库段时保留原配置');
    assertTrue(strpos($appended, "[DATABASE]\r\n") !== false, '缺少数据库段时追加数据库段');
    assertSame(0, preg_match('/(?<!\r)\n/', $appended), '追加数据库段沿用 CRLF 行尾');
    $appendedParsed = parse_ini_string($appended, true, INI_SCANNER_RAW);
    assertSame($values['PASSWORD'], $appendedParsed['DATABASE']['PASSWORD'] ?? null, '追加数据库段值可回读');

    // 4. prepareEnvFile 读取 .env.sample 且不提前写 .env
    $envSample = $runtime . '/.env.sample';
    $envFile = $runtime . '/.env';
    file_put_contents($envSample, $sampleCrlf);
    $prepared = $service->callPrepareEnv([
        'mysqlHostname' => $values['HOSTNAME'],
        'mysqlHostport' => $values['HOSTPORT'],
        'mysqlDatabase' => $values['DATABASE'],
        'mysqlUsername' => $values['USERNAME'],
        'mysqlPassword' => $values['PASSWORD'],
        'mysqlPrefix'   => $values['PREFIX'],
    ]);
    assertSame(false, is_file($envFile), '准备配置阶段不写入 .env');
    assertSame($values['PASSWORD'], parse_ini_string($prepared, true, INI_SCANNER_RAW)['DATABASE']['PASSWORD'] ?? null, 'prepareEnvFile 生成内容可回读');

    // 5. 已有 .env 时保留自定义配置
    file_put_contents($envFile, "[APP]\r\nCUSTOM_KEY = keepme\r\n\r\n[DATABASE]\r\nPASSWORD = old\r\n");
    $preparedExisting = $service->callPrepareEnv([
        'mysqlHostname' => $values['HOSTNAME'],
        'mysqlHostport' => $values['HOSTPORT'],
        'mysqlDatabase' => $values['DATABASE'],
        'mysqlUsername' => $values['USERNAME'],
        'mysqlPassword' => $values['PASSWORD'],
        'mysqlPrefix'   => $values['PREFIX'],
    ]);
    assertTrue(strpos($preparedExisting, "CUSTOM_KEY = keepme\r\n") !== false, '已有 .env 保留其他配置');
    assertSame($values['PASSWORD'], parse_ini_string($preparedExisting, true, INI_SCANNER_RAW)['DATABASE']['PASSWORD'] ?? null, '已有 .env 更新密码可回读');

    // 6. 非法输入在写入前拒绝，已有文件保持不变
    $before = file_get_contents($envFile);
    foreach (["bad\npass", "bad\rpass", "bad\0pass"] as $badPassword) {
        assertThrows(function () use ($service, $values, $badPassword) {
            $service->callPrepareEnv([
                'mysqlHostname' => $values['HOSTNAME'],
                'mysqlHostport' => $values['HOSTPORT'],
                'mysqlDatabase' => $values['DATABASE'],
                'mysqlUsername' => $values['USERNAME'],
                'mysqlPassword' => $badPassword,
                'mysqlPrefix'   => $values['PREFIX'],
            ]);
        }, '非法控制字符配置被拒绝');
        assertSame($before, file_get_contents($envFile), '拒绝后 .env 未被修改');
    }
    assertThrows(function () use ($service, $values) {
        $service->callReplaceEnv("[DATABASE\nPASSWORD = old\n", $values);
    }, '损坏的 INI 配置被拒绝');

    // 7. token.php 保留 env() 动态读取与随机默认密钥
    $tokenFile = config_path() . 'token.php';
    $tokenTemplate = "<?php\r\n\r\nreturn [\r\n    // 驱动方式\r\n    'type'     => 'Mysql',\r\n    // 缓存前缀\r\n    'key'      => env('token.key', 'i3d6o32wo8fvs1fvdpwens'),\r\n    // 加密方式\r\n    'hashalgo' => 'ripemd160',\r\n];\r\n";
    file_put_contents($tokenFile, $tokenTemplate);
    $GLOBALS['__test_env_override'] = [];
    $service->callRefreshToken();
    $updatedToken = file_get_contents($tokenFile);
    assertTrue(strpos($updatedToken, "env('token.key', '") !== false, 'token.php 保留 env 动态读取表达式');
    assertTrue(preg_match("/env\\(\\s*'token\\.key'\\s*,\\s*'([A-Za-z0-9]{32})'\\s*\\)/", $updatedToken, $tokenMatch) === 1, 'token.php 写入 32 位随机默认密钥');
    assertTrue(strpos($updatedToken, "// 缓存前缀\r\n") !== false && strpos($updatedToken, "// 加密方式\r\n") !== false, 'token.php 保留注释与其他配置');
    assertSame(0, preg_match('/(?<!\r)\n/', $updatedToken), 'token.php 保留 CRLF 行尾');
    $generatedKey = $tokenMatch[1] ?? '';
    assertSame($generatedKey, (include $tokenFile)['key'] ?? null, 'token.php 未设置环境变量时使用随机默认密钥');
    $GLOBALS['__test_env_override']['token.key'] = 'runtime_override_key';
    assertSame('runtime_override_key', (include $tokenFile)['key'] ?? null, 'token.php 仍可通过环境变量覆盖密钥');
    $GLOBALS['__test_env_override'] = [];

    $staticToken = "<?php\n\nreturn [\n    'key' => 'oldstatic',\n    'expire' => 0,\n];\n";
    assertSame(
        "<?php\n\nreturn [\n    'key' => 'newstatic',\n    'expire' => 0,\n];\n",
        $service->callReplaceTokenKey($staticToken, 'newstatic'),
        '静态 token 配置仅替换密钥值'
    );
    assertSame(null, $service->callReplaceTokenKey("<?php\nreturn ['type' => 'Mysql'];\n", 'newstatic'), '缺少密钥配置时返回失败');

    file_put_contents($tokenFile, "<?php\nreturn ['type' => 'Mysql'];\n");
    assertThrows(function () use ($service) {
        $service->callRefreshToken();
    }, '损坏的 token.php 拒绝写入');
    assertSame("<?php\nreturn ['type' => 'Mysql'];\n", file_get_contents($tokenFile), '损坏的 token.php 保持不变');

    // 8. 表检查覆盖 CREATE TABLE IF NOT EXISTS
    $sql = "CREATE TABLE `im_admin` (\n  id int\n);\nCREATE TABLE IF NOT EXISTS `im_user` (\n  id int\n);\ncreate table if not exists `im_extra` (\n  id int\n);\n";
    assertSame(['im_admin', 'im_user', 'im_extra'], $database->callGetCreateTables($sql), '提取普通与 IF NOT EXISTS 建表语句');
    assertThrows(function () use ($database) {
        $database->callAssertTablesAvailable(['im_admin', 'im_user'], ['other', 'IM_USER']);
    }, '已有表冲突时拒绝安装');
    assertThrows(function () {
        \app\common\service\InstallDatabase::extractCreateTables("CREATE TABLE `new_user` (id int); CREATE TABLE IF NOT EXISTS new_user (id int);");
    }, '未引用表名不能绕过安装冲突检查');
    foreach (['new_user', 'NEW_USER'] as $attached) {
        $collision = "CREATE TABLE `im_admin` (id int); CREATE TABLE `im_user` (id int); CREATE TABLE `im_auth_rule` (id int); CREATE TABLE `{$attached}` (id int);";
        assertThrows(function () use ($database, $collision) {
            $tables = \app\common\service\InstallDatabase::extractCreateTables(str_replace('`im_', '`new_', $collision));
            $database->callAssertTablesAvailable($tables, []);
        }, '拒绝替换前缀后的附属表重名 ' . $attached);
    }
    $database->callAssertTablesAvailable(['im_admin'], ['other_table']);
    assertTrue(true, '目标库无冲突表时允许安装');

    assertSame('im_', $service->callExtractSqlAdminPrefix("CREATE TABLE `im_admin` (\n  id int\n);"), '识别普通管理员表前缀');
    assertSame('pf_', $service->callExtractSqlAdminPrefix("CREATE TABLE IF NOT EXISTS `pf_admin` (\n  id int\n);"), '识别 IF NOT EXISTS 管理员表前缀');
    assertSame('', $service->callExtractSqlAdminPrefix("CREATE TABLE IF NOT EXISTS `admin` (\n  id int\n);"), '识别无前缀管理员表');
    assertSame(null, $service->callExtractSqlAdminPrefix("CREATE TABLE `other` (\n  id int\n);"), '缺少管理员表时返回空');

    // 8.1 缩进、空白、跨行与 IF NOT EXISTS 变体在表清单与前缀识别中保持一致
    $variantSql = [
        '缩进空格'             => "  CREATE TABLE `im_admin` (id int);\n",
        '缩进制表符'           => "\tCREATE TABLE `im_admin` (id int);\n",
        '关键字多空格'         => "CREATE  TABLE `im_admin` (id int);\n",
        '关键字制表符'         => "CREATE\tTABLE `im_admin` (id int);\n",
        'IF NOT EXISTS 多空格' => "CREATE TABLE IF  NOT  EXISTS `im_admin` (id int);\n",
        'IF NOT EXISTS 换行'   => "CREATE TABLE IF\nNOT\nEXISTS `im_admin` (id int);\n",
        'CREATE 与 TABLE 跨行' => "CREATE\nTABLE `im_admin` (id int);\n",
        '大小写混合'           => "  create  table  if  not  exists `im_admin` (id int);\n",
    ];
    foreach ($variantSql as $label => $variant) {
        assertSame(['im_admin'], $database->callGetCreateTables($variant), '统一提取表清单：' . $label);
        assertSame('im_', $service->callExtractSqlAdminPrefix($variant), '统一识别表前缀：' . $label);
    }
    $mixedSql = "  CREATE TABLE `pf_admin` (id int);\n\tCREATE  TABLE IF\nNOT\nEXISTS `pf_user` (id int);\n";
    assertSame(['pf_admin', 'pf_user'], $database->callGetCreateTables($mixedSql), '统一提取带缩进与空白的正常前缀表清单');
    assertSame('pf_', $service->callExtractSqlAdminPrefix($mixedSql), '统一识别带缩进与空白的正常前缀');

    $sameLineSql = "CREATE TABLE `im_admin` (id int); CREATE TABLE `im_user` (id int);\n";
    assertSame(['im_admin', 'im_user'], $database->callGetCreateTables($sameLineSql), '提取同行分号分隔的多张表');
    assertSame('im_', $service->callExtractSqlAdminPrefix($sameLineSql), '同行多条建表识别统一前缀');

    $pseudoSql = "-- CREATE TABLE `zz_admin` (id int);\n"
        . "# CREATE TABLE `zz_hash` (id int);\n"
        . "/* CREATE TABLE `zz_block` (id int); */\n"
        . "INSERT INTO `im_seed` VALUES ('CREATE TABLE `zz_string` (id int);', \"CREATE TABLE `zz_double` (id int);\");\n"
        . "CREATE TABLE `im_admin` (id int);\n";
    assertSame(['im_admin'], $database->callGetCreateTables($pseudoSql), '忽略注释与字符串中的伪建表语句');
    assertSame('im_', $service->callExtractSqlAdminPrefix($pseudoSql), '忽略伪建表后识别真实前缀');

    // 8.2 实际安装 SQL 的表清单与前缀识别一致
    $actualSql = file_get_contents($root . '/rocketadmin.sql');
    $actualTables = $database->callGetCreateTables($actualSql);
    assertSame(39, count($actualTables), '实际安装 SQL 表清单数量完整');
    assertTrue(in_array('im_admin', $actualTables, true) && in_array('im_tenant_service_log', $actualTables, true), '实际安装 SQL 包含首尾建表语句');
    assertSame('im_', $service->callExtractSqlAdminPrefix($actualSql), '实际安装 SQL 识别默认前缀');
    assertSame([], array_filter($actualTables, function ($table) {
        return strpos($table, 'im_') !== 0;
    }), '实际安装 SQL 全部表共享默认前缀');

    // 8.3 已有表在导入前拒绝，不执行导入 SQL 或完成回调，并释放安装锁
    // 长字符串及替换前缀后增长的值不得使后续表从冲突检查中消失。
    $longSql = "CREATE TABLE `im_admin` (id int); SELECT '" . str_repeat('a', 65536) . "'; CREATE\nTABLE `im_user` (id int);";
    $sourceSql = str_replace(str_repeat('a', 65536), str_repeat('`im_', 500), $longSql);
    $longPrefix = str_repeat('p', 29) . '_';
    $expandedSql = str_replace('`im_', '`' . $longPrefix, $sourceSql);
    assertSame(['im_admin', 'im_user'], $database->callGetCreateTables($longSql), '长字符串前后建表均可识别');
    assertSame(['im_admin', 'im_user'], $database->callGetCreateTables($sourceSql), '替换前表清单完整');
    assertSame([$longPrefix . 'admin', $longPrefix . 'user'], $database->callGetCreateTables($expandedSql), '替换增长后表清单完整');
    assertSame(['im_admin', 'im_user'], $database->callGetCreateTables(str_replace('; ', '; SELECT 1--2; ', $sameLineSql)), '连续减号后无空白时保留同行建表');

    // 仅在本次调用期间限制 PCRE，验证解析异常不会被当成无冲突。
    $pdo = new FakeInstallPdo([]);
    $finishCalled = false;
    $error = assertThrows(function () use ($database, $pdo, $sameLineSql, &$finishCalled) {
        $limit = ini_set('pcre.backtrack_limit', '0');
        try {
            $database->import($pdo, 'test_db', $sameLineSql, function () use (&$finishCalled) {
                $finishCalled = true;
            });
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }, '表清单解析失败必须拒绝导入');
    assertTrue($error instanceof \RuntimeException && $error->getMessage() === '安装 SQL 表清单解析失败', '明确报告表清单解析异常');
    assertSame([], $pdo->executedSql, '解析失败不执行导入 SQL');
    assertSame(false, $finishCalled, '解析失败不进入完成回调');
    assertTrue(isset($pdo->prepared[1]) && strpos($pdo->prepared[1]->query, 'RELEASE_LOCK') !== false
        && $pdo->prepared[1]->executions === $pdo->prepared[0]->executions && count($pdo->prepared[1]->executions) === 1, '解析失败释放原安装锁');
    assertThrows(function () use ($database) {
        $database->callAssertTablesAvailable([], []);
    }, '空表清单不能通过冲突预检');

    $conditionalSql = "CREATE TABLE `im_admin` (id int); /*!50000\nCREATE TABLE `im_user` (id int) */;";
    $pdo = new FakeInstallPdo(['im_user']);
    $error = assertThrows(function () use ($database, $pdo, $conditionalSql) {
        $database->import($pdo, 'test_db', $conditionalSql, function () {
            throw new \LogicException('不应执行完成回调');
        });
    }, '拒绝条件执行的建表语句');
    assertTrue($error instanceof \RuntimeException && strpos($error->getMessage(), '可执行注释') !== false, '明确拒绝注释中的条件建表');
    assertSame([], $pdo->executedSql, '条件建表拒绝时未执行导入');
    assertTrue(isset($pdo->prepared[1]) && strpos($pdo->prepared[1]->query, 'RELEASE_LOCK') !== false
        && $pdo->prepared[1]->executions === $pdo->prepared[0]->executions && count($pdo->prepared[1]->executions) === 1, '条件建表拒绝时释放原锁');
    assertSame(['im_admin'], $database->callGetCreateTables("/*!40101 SET NAMES utf8 */; SELECT '/*! CREATE TABLE `fake` */'; CREATE TABLE `im_admin` (id int);"), '兼容导出设置与字符串中的注释文本');

    foreach ([
        "/*!40101 SET @fixture_table = 1 */",
        "/*! SET @label = 'CREATE TABLE' */",
        "/*M!100100 SET @fixture_table = '; CREATE TABLE', @other = 1 */",
    ] as $setting) {
        assertSame(['im_admin'], $database->callGetCreateTables($setting . "; CREATE TABLE `im_admin` (id int);"), '设置变量名与字符串不作为建表语句');
    }
    foreach (['/*!50000 SET @n=1; CREATE TABLE `im_user` (id int) */', '/*M!100100 CREATE TABLE `im_user` (id int) */'] as $ddl) {
        assertThrows(function () use ($database, $ddl) {
            $database->callGetCreateTables($ddl);
        }, '设置语句后的建表及 MariaDB 条件建表仍拒绝');
    }

    $rejectCases = [
        '长字符串后第二张表' => [$longSql, 'im_user'],
        '前缀转换后第二张表' => [$expandedSql, $longPrefix . 'user'],
        '缩进建表语句'          => ["  CREATE  TABLE\nIF  NOT  EXISTS `im_admin` (id int);\n\tCREATE TABLE `im_user` (id int);\n", 'im_user'],
        '同行第二条建表语句'    => ["CREATE TABLE `im_admin` (id int); CREATE TABLE `im_user` (id int);\n", 'im_user'],
        'CREATE 与 TABLE 跨行' => ["CREATE\nTABLE `im_admin` (id int);\n", 'im_admin'],
    ];
    foreach ($rejectCases as $label => [$rejectSql, $existingTable]) {
        $finishCalled = false;
        $pdo = new FakeInstallPdo([$existingTable]);
        $error = assertThrows(function () use ($database, $pdo, $rejectSql, &$finishCalled) {
            $database->import($pdo, 'test_db', $rejectSql, function () use (&$finishCalled) {
                $finishCalled = true;
            });
        }, $label . '对应的已有表在导入前拒绝');
        assertTrue($error instanceof \RuntimeException && strpos($error->getMessage(), '已有待安装的表') !== false, $label . '在导入前的表检查被拒绝');
        assertSame(false, $finishCalled, $label . '拒绝时不执行安装完成回调');
        assertSame([], $pdo->executedSql, $label . '拒绝时不执行任何导入 SQL');
        $lockStatement = null;
        $releaseStatement = null;
        foreach ($pdo->prepared as $statement) {
            if (stripos($statement->query, 'GET_LOCK') !== false) {
                $lockStatement = $statement;
            } elseif (stripos($statement->query, 'RELEASE_LOCK') !== false) {
                $releaseStatement = $statement;
            }
        }
        assertTrue(
            $lockStatement !== null && $releaseStatement !== null
            && count($lockStatement->executions) === 1 && count($releaseStatement->executions) === 1
            && $lockStatement->executions[0][0] === $releaseStatement->executions[0][0],
            $label . '拒绝后释放安装锁'
        );
    }

    // 8.4 旧安装 SQL 含无前缀独立附属表时仍按管理员核心表识别前缀，不误认 tenant_admin
    $legacySql = "CREATE TABLE `im_admin` (id int);\nCREATE TABLE `im_user` (id int);\nCREATE TABLE `reference` (id int);\n";
    assertSame('im_', $service->callExtractSqlAdminPrefix($legacySql), '含无前缀独立附属表仍识别管理员表前缀');
    assertSame('im_', $service->callExtractSqlAdminPrefix($legacySql . "CREATE TABLE `im_tenant_admin` (id int);\n"), '含 tenant_admin 与无前缀附属表仍识别平台前缀');
    assertSame(null, $service->callExtractSqlAdminPrefix("CREATE TABLE `im_tenant_admin` (id int);\nCREATE TABLE `reference` (id int);\n"), '仅 tenant_admin 与附属表时不误认前缀');
    assertSame(null, $service->callExtractSqlAdminPrefix("CREATE TABLE `im_admin` (id int);\nCREATE TABLE `pf_admin` (id int);\nCREATE TABLE `reference` (id int);\n"), '多个管理员表前缀候选时拒绝');
    $coreSql = "CREATE TABLE `im_admin` (id int);\nCREATE TABLE `im_user` (id int);\nCREATE TABLE `im_auth_rule` (id int);\nCREATE TABLE `im_sub_admin` (id int);\nCREATE TABLE `reference` (id int);\n";
    assertSame('im_', $service->callExtractSqlAdminPrefix($coreSql), '完整平台核心表组合识别前缀并忽略非核心 admin 后缀表');
    assertSame('tenant_', $service->callExtractSqlAdminPrefix("CREATE TABLE `tenant_admin` (id int);\nCREATE TABLE `tenant_user` (id int);\nCREATE TABLE `tenant_auth_rule` (id int);\n"), '完整平台核心表组合支持 tenant_ 前缀');
    assertSame(null, $service->callExtractSqlAdminPrefix("CREATE TABLE `im_admin` (id int);\nCREATE TABLE `IM_admin` (id int);\n"), '大小写不同的管理员表前缀不合并');
    assertSame(null, $service->callExtractSqlAdminPrefix("CREATE TABLE `im_admin` (id int); CREATE TABLE `IM_user` (id int); CREATE TABLE `im_auth_rule` (id int);"), '拒绝混合前缀 IM_user im_auth_rule');
    assertSame(null, $service->callExtractSqlAdminPrefix("CREATE TABLE `im_admin` (id int); CREATE TABLE `im_user` (id int); CREATE TABLE `IM_auth_rule` (id int);"), '拒绝混合前缀 im_user IM_auth_rule');
    assertSame(null, $service->callExtractSqlAdminPrefix("CREATE TABLE `im_admin` (id int);\nCREATE TABLE `im_user` (id int);\nCREATE TABLE `im_auth_rule` (id int);\nCREATE TABLE `pf_admin` (id int);\nCREATE TABLE `pf_user` (id int);\nCREATE TABLE `pf_auth_rule` (id int);\n"), '多平台完整核心表组合歧义时拒绝');
    assertSame(null, $service->callExtractSqlAdminPrefix("CREATE TABLE `im_admin` (id int);\nCREATE TABLE `im_user` (id int);\nCREATE TABLE `im_auth_rule` (id int);\nCREATE TABLE `IM_admin` (id int);\n"), '完整组合存在大小写不匹配表时拒绝');
    assertSame(null, $service->callExtractSqlAdminPrefix("CREATE TABLE `im_admin` (id int);\nCREATE TABLE `im_user` (id int);\nCREATE TABLE `im_auth_rule` (id int);\nCREATE TABLE `pf_admin` (id int);\n"), '完整组合存在其他平台管理员表时拒绝');
    assertSame('im_', $service->callExtractSqlAdminPrefix("CREATE TABLE `im_admin` (id int);\nCREATE TABLE `im_user` (id int);\nCREATE TABLE `im_auth_rule` (id int);\nCREATE TABLE `im_tenant_admin` (id int);\nCREATE TABLE `reference` (id int);\n"), '完整组合下兼容同前缀 tenant_admin 与无前缀附属表');
    assertSame('im_', $service->callExtractSqlAdminPrefix($actualSql . "\nCREATE TABLE `reference` (id int);\n"), '实际安装 SQL 追加无前缀附属表仍识别默认前缀');
    $database->callAssertTablesAvailable(['im_admin', 'reference'], ['other_table']);
    assertTrue(true, '无前缀附属表不在目标库时允许安装');
    assertThrows(function () use ($database) {
        $database->callAssertTablesAvailable(['im_admin', 'reference'], ['REFERENCE']);
    }, '无前缀附属表冲突仍拒绝安装');

    // 9. 生成配置经真实框架 Env 读取与提交值一致
    $envReader = new \think\Env();
    $envReader->set(parse_ini_string($out, true, INI_SCANNER_RAW));
    $envKeyMap = [
        'TYPE'     => 'database.type',
        'HOSTNAME' => 'database.hostname',
        'DATABASE' => 'database.database',
        'USERNAME' => 'database.username',
        'PASSWORD' => 'database.password',
        'HOSTPORT' => 'database.hostport',
        'CHARSET'  => 'database.charset',
        'PREFIX'   => 'database.prefix',
    ];
    foreach ($envKeyMap as $key => $envName) {
        assertSame($values[$key], $envReader->get($envName), '真实 Env 读取 ' . $key . ' 与提交值一致');
    }

    // 10. Env 会转换为布尔的字面量必须拒绝且异常不泄露值
    foreach (['false', 'true', 'on', 'off'] as $literalValue) {
        $boolValues = $values;
        $boolValues['PASSWORD'] = $literalValue;
        $error = assertThrows(function () use ($service, $boolValues) {
            $service->callReplaceEnv("[DATABASE]\nPASSWORD = old\n", $boolValues);
        }, 'Env 布尔转换值被拒绝 ' . $literalValue);
        assertTrue($error !== null && strpos($error->getMessage(), $literalValue) === false, '异常信息不泄露配置值 ' . $literalValue);
    }

    // 11. 重复键覆盖冲突必须拒绝
    foreach (["[DATABASE]\nPASSWORD=a\nPASSWORD=b\n", "[DATABASE]\nPASSWORD=a\n[DATABASE]\nPASSWORD=b\n"] as $duplicate) {
        assertThrows(function () use ($service, $values, $duplicate) {
            $service->callReplaceEnv($duplicate, $values);
        }, '重复数据库配置拒绝');
    }
    $conflictTop = "DATABASE_PASSWORD = \"evil\"\n[DATABASE]\nPASSWORD = old\n";
    $error = assertThrows(function () use ($service, $conflictTop, $values) {
        $service->callReplaceEnv($conflictTop, $values);
    }, '顶层与数据库段重复键冲突被拒绝');
    assertTrue($error !== null && strpos($error->getMessage(), 'evil') === false, '冲突异常不泄露配置值');
    $conflictSection = "[DATABASE]\nPASSWORD = old\n[database]\nPASSWORD = old\n";
    assertThrows(function () use ($service, $conflictSection, $values) {
        $service->callReplaceEnv($conflictSection, $values);
    }, '大小写重复数据库段冲突被拒绝');

    // 12. 令牌配置忽略注释示例、保留格式并拒绝不可靠结构
    $dynamicComment = "<?php\r\n\r\n// 'key' => 'linecomment'\r\n/* env('token.key', 'blockcomment') */\r\nreturn [\r\n    'type' => 'Mysql',\r\n    // 'key' => 'linecomment2',\r\n    'key' => env('token.key', 'olddefault'),\r\n    /* 'key' => 'blockcomment2' */\r\n    'hashalgo' => 'ripemd160',\r\n];\r\n";
    $dynamicExpected = str_replace("env('token.key', 'olddefault')", "env('token.key', 'newdefault')", $dynamicComment);
    assertSame($dynamicExpected, $service->callReplaceTokenKey($dynamicComment, 'newdefault'), '注释中的密钥示例不会被替换且动态 env 仅改默认值');
    assertSame('olddefault', $service->callExtractTokenKey($dynamicComment), '回读仅读取生效的 env 默认密钥');
    assertSame(0, preg_match('/(?<!\r)\n/', (string) $service->callReplaceTokenKey($dynamicComment, 'newdefault')), '令牌配置保留 CRLF 行尾');

    $staticComment = "<?php\n// 'key' => 'lineold'\nreturn [\n    /* 'key' => 'blockold' */\n    'key' => \"oldstatic\",\n    'note' => '中文 \"quoted\" ;#= chars',\n];\n";
    $staticExpected = str_replace('"oldstatic"', '"newstatic"', $staticComment);
    assertSame($staticExpected, $service->callReplaceTokenKey($staticComment, 'newstatic'), '静态密钥仅替换返回数组值并保留注释与特殊字符');
    assertSame('oldstatic', $service->callExtractTokenKey($staticComment), '静态密钥回读忽略注释示例');
    assertTrue(strpos($staticExpected, "// 'key' => 'lineold'\n") !== false && strpos($staticExpected, "/* 'key' => 'blockold' */\n") !== false, '令牌配置保留行注释与块注释');

    // 管理员表可能排在其他以 admin 结尾的表之后。
    $tenantSql = "CREATE TABLE IF NOT EXISTS `im_tenant_admin` (id int);\n";
    foreach (['im_admin' => 'im_', 'admin' => ''] as $table => $expected) {
        $adminSql = "CREATE TABLE `{$table}` (id int);\n";
        foreach ([$tenantSql . $adminSql, $adminSql . $tenantSql] as $sql) {
            assertSame($expected, $service->callExtractSqlAdminPrefix($sql), '管理员表前缀不依赖顺序 ' . $table);
        }
    }
    foreach (['[]', '[0]', '[legacy]'] as $suffix) {
        $fixture = "[DATABASE]\nPASSWORD{$suffix}=legacy\nPASSWORD=old\n";
        assertThrows(function () use ($service, $values, $fixture) {
            $service->callReplaceEnv($fixture, $values);
        }, '拒绝数组与标量同名 ' . $suffix);
    }
    foreach (['DECLARE(strict_types=1);', 'declare(strict_types=0);'] as $declaration) {
        $fixture = '<?php ' . $declaration . ' return ["key"=>"old"];';
        assertSame(str_replace('old', 'fresh', $fixture), $service->callReplaceTokenKey($fixture, 'fresh'), '保留声明 ' . $declaration);
    }
    $strict = '<?php declare(strict_types=1); return ["key"=>"old"];';
    $strictUpdated = $service->callReplaceTokenKey($strict, 'fresh');
    assertSame(str_replace('old', 'fresh', $strict), $strictUpdated, '保留严格类型声明');
    file_put_contents($tokenFile, $strictUpdated);
    assertSame('fresh', (include $tokenFile)['key'], 'PHP 读取替换后的合成配置');
    $badTokenConfigs = [
        'Unicode 重复键' => '<?php return ["key"=>"first","\u{6b}ey"=>"second"];',
        '非数组返回'     => "<?php\nreturn 'not-array';\n",
        '缺少 key'       => "<?php\n// 'key' => 'commented'\nreturn ['type' => 'Mysql'];\n",
        '重复 key'       => "<?php\nreturn ['key' => 'a', 'key' => 'b'];\n",
        '动态 key'       => "<?php\nreturn [\$k => 'a', 'key' => 'b'];\n",
        '缺少 env 默认值' => "<?php\nreturn ['key' => env('token.key')];\n",
        '拼接表达式'     => "<?php\nreturn ['key' => 'a' . 'b'];\n",
        '变量值'         => "<?php\nreturn ['key' => \$key];\n",
        '条件返回'       => "<?php\nif (true) { return ['key' => 'a']; }\n",
    ];
    foreach ($badTokenConfigs as $label => $badContent) {
        assertSame(null, $service->callReplaceTokenKey($badContent, 'newstatic'), '无法确认令牌配置时拒绝替换：' . $label);
    }

    // 13. 安装流程在连接数据库前拒绝无效令牌或无法还原的配置且无副作用
    @unlink($envFile);
    $installData = [
        'mysqlHostname' => $values['HOSTNAME'],
        'mysqlHostport' => $values['HOSTPORT'],
        'mysqlDatabase' => $values['DATABASE'],
        'mysqlUsername' => $values['USERNAME'],
        'mysqlPassword' => $values['PASSWORD'],
        'mysqlPrefix'   => $values['PREFIX'],
        'adminUsername' => 'admin',
        'adminPassword' => 'Admin@12345',
        'adminEmail'    => 'admin@example.com',
        'siteName'      => '测试站点',
    ];
    $badTokenContent = "<?php\n// 'key' => 'old'\nreturn ['type' => 'Mysql'];\n";
    file_put_contents($tokenFile, $badTokenContent);
    $installService = new TestInstallService();
    assertThrows(function () use ($installService, $installData) {
        $installService->install($installData);
    }, '无效令牌配置在连接数据库前失败');
    assertSame(false, $installService->connectCalled, '令牌配置无效时未连接数据库');
    assertSame(false, is_file($envFile), '令牌配置无效时未创建 .env');
    assertSame(false, is_file($service->getLockFile()), '令牌配置无效时未写入安装锁');
    assertSame($badTokenContent, file_get_contents($tokenFile), '令牌配置无效时文件保持不变');

    file_put_contents($tokenFile, "<?php\nreturn ['key' => 'old'];\n");
    file_put_contents(root_path() . 'rocketadmin.sql', 'CREATE TABLE IF NOT EXISTS `admin` (`id` int);');
    $noPrefix = new TestInstallService();
    $error = assertThrows(function () use ($noPrefix, $installData) {
        $noPrefix->install($installData);
    }, '无前缀表禁止改写');
    assertTrue(!$noPrefix->connectCalled && strpos($error->getMessage(), '前缀') !== false, '无前缀 SQL 在连接前拒绝');
    $installServiceEnv = new TestInstallService();
    $envInstallData = $installData;
    $envInstallData['mysqlPassword'] = 'false';
    $error = assertThrows(function () use ($installServiceEnv, $envInstallData) {
        $installServiceEnv->install($envInstallData);
    }, '无法无损还原的配置在安装时被拒绝');
    assertTrue($error !== null && strpos($error->getMessage(), 'false') === false, '安装异常不泄露配置值');
    assertSame(false, $installServiceEnv->connectCalled, '配置无法还原时未连接数据库');
    assertSame(false, is_file($envFile), '配置无法还原时未创建 .env');
    assertSame(false, is_file($service->getLockFile()), '配置无法还原时未写入安装锁');

    // 用真实入口和连接替身验证首行 BOM 不遮蔽冲突，也不破坏原有配置。
    $bom = "\xEF\xBB\xBF";
    $valid = $bom . "[DATABASE]\r\nPASSWORD=old\r\nCUSTOM_OPTION=keep\r\n";
    $updated = $service->callReplaceEnv($valid, $values);
    assertSame($bom, substr($updated, 0, 3), '保留 UTF-8 BOM');
    assertSame(1, substr_count($updated, '[DATABASE]'), '首行数据库配置未重复追加');
    file_put_contents($envFile, $updated);
    $env = new \think\Env();
    $env->load($envFile);
    assertSame('keep', $env->get('database.custom_option'), '框架保留 BOM 配置中的自定义键');
    assertSame($values['PASSWORD'], $env->get('database.password'), '框架读回 BOM 配置密码');

    file_put_contents(root_path() . 'rocketadmin.sql', 'CREATE TABLE `im_admin` (id int);');
    $positive = new TestInstallService();
    assertThrows(function () use ($positive, $installData) {
        $positive->install($installData);
    }, '正常 BOM 配置由连接替身终止安装');
    assertSame(true, $positive->connectCalled, '正常 BOM 配置可通过全部预检');

    // 用连接替身确认最终表名在建库前完成检查。
    foreach ([64, 65] as $length) {
        $data = $installData;
        $data['mysqlPrefix'] = str_repeat('P', 30);
        $suffix = str_repeat('x', $length - 30);
        file_put_contents(root_path() . 'rocketadmin.sql', "CREATE TABLE `im_admin` (id int); CREATE TABLE `im_{$suffix}` (id int);");
        $probe = new TestInstallService();
        $error = assertThrows(function () use ($probe, $data) {
            $probe->install($data);
        }, "表名长度 {$length} 由预检或连接替身终止安装");
        assertSame($length === 64, $probe->connectCalled, "最终表名长度 {$length} 的连接边界");
        if ($length === 65) {
            assertTrue(strpos($error->getMessage(), '64') !== false, '表名超限时提示长度上限');
        }
    }

    file_put_contents(root_path() . 'rocketadmin.sql', "CREATE TABLE `im_admin` (id int); CREATE TABLE `reference` (id int);");
    $legacyInstall = new TestInstallService();
    assertThrows(function () use ($legacyInstall, $installData) {
        $legacyInstall->install($installData);
    }, '含无前缀附属表的旧安装 SQL 由连接替身终止安装');
    assertSame(true, $legacyInstall->connectCalled, '含无前缀附属表的旧安装 SQL 可通过全部预检');

    $bad = $bom . "[DATABASE]\r\nPASSWORD[]=legacy\r\nPASSWORD=old\r\n";
    file_put_contents($envFile, $bad);
    $installer = new TestInstallService();
    $error = assertThrows(function () use ($installer, $installData) {
        $installer->install($installData);
    }, '拒绝 BOM 后同名数组与标量');
    assertTrue($error && strpos($error->getMessage(), 'PASSWORD') !== false, '在数据库键检查处拒绝冲突');
    assertSame(false, $installer->connectCalled, 'BOM 配置冲突不连接数据库');
    assertSame($bad, file_get_contents($envFile), 'BOM 冲突不覆盖原文件');

    echo "\n结果: {$GLOBALS['__test_pass']} passed, {$GLOBALS['__test_fail']} failed\n";
    exit($GLOBALS['__test_fail'] > 0 ? 1 : 0);
}
