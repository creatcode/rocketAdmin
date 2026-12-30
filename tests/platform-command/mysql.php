<?php
// 只由同目录 mysql.js 调用，连接本次创建的临时实例。
use app\admin\library\CommandRunner;
use app\common\service\PlatformSchema;

if (PHP_SAPI !== 'cli' || $argc !== 4) {
    exit(1);
}
$root = dirname(__DIR__, 2);
$work = realpath($argv[1]);
$port = (int)$argv[2];
if (!$work || dirname($work) !== realpath(sys_get_temp_dir()) || !preg_match('/^fa-history-[a-z0-9]+$/iD', basename($work))) {
    exit(1);
}

/** 任何一项失败立即停止，避免错误被后续结果覆盖。 */
function verifyHistory($ok, string $case): void
{
    if (!$ok) {
        throw new RuntimeException($case);
    }
    echo "PASS $case\n";
}

$pdo = null;
for ($i = 0; $i < 60; ++$i) {
    if (is_file($work . '/mysqld.pid') && trim(file_get_contents($work . '/mysqld.pid')) === $argv[3]) {
        try {
            $pdo = new PDO("mysql:host=127.0.0.1;port={$port};charset=utf8mb4", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            break;
        } catch (PDOException $e) {
            // 仅记录连接错误编号，避免输出连接信息。
            if ($i === 59) {
                fwrite(STDERR, '连接错误编号 ' . ($e->errorInfo[1] ?? $e->getCode()) . PHP_EOL);
            }
        }
    }
    usleep(200000);
}
if (!$pdo || realpath($pdo->query('SELECT @@datadir')->fetchColumn()) !== realpath($work . '/data')
    || realpath($pdo->query('SELECT @@pid_file')->fetchColumn()) !== realpath($work . '/mysqld.pid')) {
    throw new RuntimeException('未确认临时实例身份，拒绝执行');
}
try {
    echo 'MySQL ' . $pdo->query('SELECT VERSION()')->fetchColumn() . PHP_EOL;
    require $root . '/vendor/autoload.php';
    $pdo->exec('CREATE DATABASE fa_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo->exec('USE fa_test');
    $app = new \think\App($work);
    $app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $work . '/cache/']]], 'cache');
    $app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $work . '/log/']]], 'log');
    $app->initialize();
    require_once $root . '/app/common.php';
    $app->config->set(['default' => 'mysql', 'connections' => ['mysql' => [
        'type' => 'mysql', 'hostname' => '127.0.0.1', 'hostport' => $port, 'username' => 'root', 'password' => '',
        'database' => 'fa_test', 'prefix' => 'hx_', 'charset' => 'utf8mb4', 'fields_cache' => false,
    ]]], 'database');
    $db = $app->db->connect();
    verifyHistory(realpath($db->query('SELECT @@datadir AS dir')[0]['dir']) === realpath($work . '/data'), 'ORM 隔离实例');

    // 从安装文件提取所需 DDL，完全跳过导出数据。
    $schemaFile = is_file($root . '/rocketadmin.sql') ? '/rocketadmin.sql' : '/数据库.sql';
    $sql = fopen($root . $schemaFile, 'rb');
    $ddl = [];
    while (($line = fgets($sql)) !== false) {
        if (!preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?`im_(admin|auth_rule|user|tenant|tenant_shop|tenant_attachment|tenant_category|tenant_package|tenant_auth_rule|tenant_rule_grant|tenant_package_rule|command|tenant_command)`/i', $line, $m)) {
            continue;
        }
        $stmt = $line;
        while (substr(rtrim($stmt), -1) !== ';' && ($line = fgets($sql)) !== false) {
            $stmt .= $line;
        }
        $ddl[$m[1]] = str_replace('`im_', '`hx_', $stmt);
    }
    fclose($sql);
    verifyHistory(count($ddl) === 13, '安装结构提取');
    foreach ($ddl as $stmt) {
        $pdo->exec($stmt);
    }
    foreach (['command', 'tenant_command'] as $table) {
        $fields = array_column($pdo->query("SHOW COLUMNS FROM hx_{$table}")->fetchAll(PDO::FETCH_ASSOC), 'Type', 'Field');
        verifyHistory(isset($fields['admin_id']) && $fields['params'] === 'mediumtext' && $fields['command'] === 'mediumtext', $table . ' 新装结构');
        $pdo->exec("ALTER TABLE hx_{$table} MODIFY params VARCHAR(1500) NOT NULL DEFAULT '', MODIFY command VARCHAR(1500) NOT NULL DEFAULT '', MODIFY content TEXT");
    }
    $pdo->exec('ALTER TABLE hx_tenant_command DROP COLUMN admin_id');
    $pdo->exec("INSERT INTO hx_auth_rule (id,name,status) VALUES (40,'tenant.shop','normal'),(41,'command','hidden')");
    $pdo->exec("INSERT INTO hx_command (admin_id,type,params,command,content) VALUES (72,'menu','{}','old','history')");
    $pdo->exec("INSERT INTO hx_tenant_command (type,params,command,content) VALUES ('menu','{}','old','history')");
    $schema = new PlatformSchema();
    $schema->upgrade($pdo, 'hx_');
    $schema->upgrade($pdo, 'hx_');
    verifyHistory((int)$pdo->query("SELECT id FROM hx_auth_rule WHERE name='command'")->fetchColumn() === 41, '重复升级保留原菜单 ID');
    foreach (['command' => 72, 'tenant_command' => 0] as $table => $owner) {
        $row = $pdo->query("SELECT admin_id,content FROM hx_{$table}")->fetch(PDO::FETCH_ASSOC);
        verifyHistory((int)$row['admin_id'] === $owner && $row['content'] === 'history', $table . ' 原历史归属');
        $model = $table === 'command' ? new \app\admin\model\Command() : new \app\admin\model\TenantCommand();
        $params = json_encode(['note' => str_repeat('测', 7000)], JSON_UNESCAPED_UNICODE);
        $command = str_repeat('Item', 600);
        verifyHistory(CommandRunner::saveHistory($model, [
            'admin_id' => 75, 'type' => 'menu', 'params' => $params, 'command' => $command,
            'executetime' => time(), 'status' => 'failured',
        ]), $table . ' ORM 插入');
        $model->content = str_repeat('result', 13000);
        verifyHistory(CommandRunner::saveHistory($model), $table . ' 大结果保存');
        $row = $pdo->query("SELECT * FROM hx_{$table} WHERE admin_id=75")->fetch(PDO::FETCH_ASSOC);
        verifyHistory($row && $row['content'] === $model->content && $row['command'] === $command && $row['params'] === $params, $table . ' 字节完整');
    }
    require __DIR__ . '/package-lock.php';
    require __DIR__ . '/relations.php';
    // 临时应用只放待扫描控制器，复用项目实际菜单生成命令。
    $controllerDir = $app->getBasePath() . 'admin/controller/';
    verifyHistory(strpos(str_replace('\\', '/', $controllerDir), str_replace('\\', '/', $work) . '/') === 0, '临时控制器目录');
    mkdir($controllerDir . 'tenant', 0777, true);
    foreach (['Command', 'tenant/Command'] as $controller) {
        copy($root . '/app/admin/controller/' . $controller . '.php', $controllerDir . $controller . '.php');
        $name = strtolower(str_replace('/', '.', $controller));
        $db->name('auth_rule')->where('name', $name . '/index')->update(['status' => 'hidden']);
        $id = $db->name('auth_rule')->where('name', $name . '/index')->value('id');
        for ($i = 0; $i < 2; ++$i) {
            [$ok, $log] = CommandRunner::run(\app\admin\command\Menu::class, ['--controller=' . $controller]);
            verifyHistory($ok, $name . ' 菜单重新生成 ' . ($i + 1) . ($ok ? '' : ' ' . substr(strip_tags($log), 0, 175)));
        }
        $updated = $db->name('auth_rule')->where('name', $name . '/index')->find();
        verifyHistory($updated && (!$id || ($updated['id'] == $id && $updated['status'] === 'hidden')), $name . ' 保留主键和停用状态');
        verifyHistory(!$db->name('auth_rule')->whereIn('name', [$name . '/edit', $name . '/weigh'])->count(), $name . ' 不生成无效继承菜单');
    }
    // 遍历内置控制器并执行两次全量生成，核对授权主键和无效继承操作。
    foreach (['admin' => \app\admin\command\Menu::class, 'tenant' => \app\admin\tenantcommand\Menu::class] as $module => $class) {
        $source = $root . '/app/' . $module . '/controller/';
        $target = $app->getBasePath() . $module . '/controller/';
        $table = $module === 'admin' ? 'auth_rule' : 'tenant_auth_rule';
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source)) as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $copy = $target . substr($file->getPathname(), strlen($source));
            if (!is_dir(dirname($copy))) {
                mkdir(dirname($copy), 0700, true);
            }
            if (!is_file($copy)) {
                copy($file->getPathname(), $copy);
            }
        }
        $before = $db->name($table)->column('id', 'name');
        for ($i = 0; $i < 2; ++$i) {
            [$ok, $log] = CommandRunner::run($class, ['--controller=all-controller']);
            verifyHistory($ok, $module . ' 全量生成 ' . ($i + 1) . ($ok ? '' : ' ' . substr(strip_tags($log), 0, 150)));
            $after = $db->name($table)->column('id', 'name');
            verifyHistory(!array_diff_assoc($before, $after) && (!$i || count($before) === count($after)), $module . ' 授权主键稳定');
            $before = $after;
        }
        $blocked = $module === 'admin'
            ? ['dashboard/add', 'addon/edit', 'general.profile/del', 'system.upgrade/edit', 'tenant.shop/multi', 'tenant.config/weigh', 'command/weigh']
            : ['dashboard/add', 'general.profile/del', 'general.tenant_config/add', 'addon/install'];
        verifyHistory(!array_intersect($blocked, array_keys($after)), $module . ' 不生成无业务入口的动作');
        verifyHistory(isset($after['orders/index'], $after['orders/add'], $after['orders/edit']), $module . ' 继承的有效业务动作保留');
    }
    foreach (['auth_rule' => \app\admin\command\Menu::class, 'tenant_auth_rule' => \app\admin\tenantcommand\Menu::class] as $table => $class) {
        $names = ['sales.item_list', 'sales.item_list/edit', 'sales.itemXlist/edit', 'sales.item_list_log/detail'];
        foreach ($names as $name) {
            $db->name($table)->insert(['name' => $name]);
        }
        [$ok, $log] = CommandRunner::run($class, ['--controller=sales/ItemList', '--delete=1', '--force=1']);
        $left = $db->name($table)->whereIn('name', $names)->order('id')->column('name');
        verifyHistory($ok && $left === array_slice($names, 2), $table . ' 下划线与前缀匹配');
    }
} catch (Throwable $e) {
    $message = $e instanceof PDOException ? 'SQLSTATE ' . $e->getCode() : $e->getMessage();
    fwrite(STDERR, basename($e->getFile()) . ':' . $e->getLine() . ' ' . $message . PHP_EOL);
    $failed = true;
} finally {
    $pdo->exec('SHUTDOWN');
}
exit(isset($failed) ? 1 : 0);
