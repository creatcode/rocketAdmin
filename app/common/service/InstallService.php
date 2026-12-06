<?php

namespace app\common\service;

use app\common\library\Password;
use Exception;
use PDO;
use think\facade\Config;
use think\facade\Db;
use util\Random;

class InstallService
{
    /**
     * 安装锁文件，沿用 FastAdmin 旧版位置。
     */
    public const LOCK_FILE = 'app/admin/command/Install/install.lock';

    protected string $lockFile;

    public function __construct()
    {
        $this->lockFile = root_path() . self::LOCK_FILE;
    }

    public function getLockFile(): string
    {
        return $this->lockFile;
    }

    public function isInstalled(): bool
    {
        if (is_file($this->lockFile)) {
            return true;
        }
        if (!env('database.database')) {
            return false;
        }
        // 已通过 SQL 部署的站点也必须阻止安装入口重新初始化。
        try {
            return in_array(Db::name('admin')->getTable(), Db::connect()->getTables(), true);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function getInstallInfo(): array
    {
        if (!$this->isInstalled()) {
            return [];
        }

        if (!is_file($this->lockFile)) {
            return ['installed' => true, 'lockFile' => $this->lockFile];
        }
        $content = file_get_contents($this->lockFile);
        $data = json_decode((string)$content, true);

        return is_array($data) ? $data : ['installed' => true, 'lockFile' => $this->lockFile];
    }

    public function getEnvironmentStatus(): array
    {
        $checks = [];
        $checks[] = $this->makeCheck(
            'PHP',
            version_compare(PHP_VERSION, '7.4.3', '>='),
            sprintf('PHP %s / minimum 7.4.3', PHP_VERSION)
        );
        $checks[] = $this->makeCheck('PDO', extension_loaded('PDO'), 'PDO extension');
        $checks[] = $this->makeCheck('pdo_mysql', extension_loaded('pdo_mysql'), 'pdo_mysql extension');
        $checks[] = $this->makeCheck(
            'rocketadmin.sql',
            is_file($this->getSqlFile()),
            __('Please go to the official website to download the full package or resource package and try to install')
        );

        foreach ($this->getRequiredDirectories() as $directory) {
            $checks[] = $this->makeCheck(
                $directory,
                is_dir(root_path() . $directory),
                __('Please go to the official website to download the full package or resource package and try to install')
            );
        }

        foreach ($this->getWritableTargets() as $target) {
            $checks[] = $this->makeCheck(
                $target['label'],
                $target['check'](),
                $target['message']
            );
        }

        return [
            'ok'    => !in_array(false, array_column($checks, 'passed')),
            'items' => $checks,
        ];
    }

    public function checkEnv(): void
    {
        $status = $this->getEnvironmentStatus();
        if ($status['ok']) {
            return;
        }

        foreach ($status['items'] as $item) {
            if (!$item['passed']) {
                throw new Exception($item['message']);
            }
        }

        throw new Exception('Environment check failed');
    }

    public function install(array $data, bool $force = false): array
    {
        if ($this->isInstalled() && !$force) {
            throw new Exception(__('The system has been installed. If you need to reinstall, please remove %s first', self::LOCK_FILE));
        }

        $this->checkEnv();
        $this->validateInstallData($data);
        $envText = $this->prepareEnvFile($data);
        $sql = file_get_contents($this->getSqlFile());
        if ($sql === false || !preg_match('/^CREATE TABLE \x60([^\x60]*?)admin\x60/mi', $sql, $matches)) {
            throw new Exception('安装 SQL 缺少管理员表结构');
        }
        $sql = str_replace("\x60" . $matches[1], "\x60" . $data['mysqlPrefix'], $sql);
        $connection = $this->connectDatabase($data);
        (new InstallDatabase())->import($connection->getPdo(), $data['mysqlDatabase'], $sql, function () use ($connection, $data, $envText) {
            $connection->transaction(function () use ($connection, $data) {
                $this->initializeAccounts($connection, $data);
                $this->syncSiteConfig($connection, $data['siteName']);
            });
            $this->refreshTokenKey();
            $this->writeEnvFile($envText);
            $this->writeLock($data);
        });
        $this->removeWebInstaller();

        return [
            'adminPath' => '/admin/index/login',
            'lockFile'  => $this->lockFile,
        ];
    }

    protected function validateInstallData(array $data): void
    {
        if (empty($data['mysqlHostname'])) {
            throw new Exception(__('Please input correct database'));
        }
        if (!preg_match('/^[1-9]\d{0,4}$/', (string)$data['mysqlHostport']) || (int)$data['mysqlHostport'] > 65535) {
            throw new Exception(__('Please input correct database'));
        }
        if (empty($data['mysqlDatabase']) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $data['mysqlDatabase'])) {
            throw new Exception(__('Please input correct database'));
        }
        if (!is_string($data['mysqlPrefix']) || !preg_match('/^[A-Za-z0-9_]{0,30}$/D', $data['mysqlPrefix'])) {
            throw new Exception(__('Please input correct database'));
        }
        if (empty($data['mysqlUsername'])) {
            throw new Exception(__('Please input correct database'));
        }
        if (!preg_match('/^\w{3,30}$/', $data['adminUsername'])) {
            throw new Exception(__('Please input correct username'));
        }
        if (!preg_match('/^[\S]{6,30}$/', $data['adminPassword'])) {
            throw new Exception(__('Please input correct password'));
        }
        if (!filter_var($data['adminEmail'], FILTER_VALIDATE_EMAIL)) {
            throw new Exception(__('Please input correct username'));
        }

        $weakPasswords = ['123456', '12345678', '123456789', '654321', '111111', '000000', 'password', 'qwerty', 'abc123', '1qaz2wsx'];
        if (in_array(strtolower($data['adminPassword']), $weakPasswords)) {
            throw new Exception(__('Password is too weak'));
        }

        if (empty($data['siteName']) || preg_match('/(fastadmin|rocketadmin)/i', $data['siteName'])) {
            throw new Exception(__('Please input correct website'));
        }
    }

    protected function connectDatabase(array $data)
    {
        $default = Config::get('database.default');
        $config = Config::get('database.connections.' . $default);
        $database = $this->quoteIdentifier($data['mysqlDatabase']);

        try {
            $pdo = new PDO(
                "{$config['type']}:host={$data['mysqlHostname']}" . ($data['mysqlHostport'] ? ";port={$data['mysqlHostport']}" : ''),
                $data['mysqlUsername'],
                $data['mysqlPassword']
            );
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec("CREATE DATABASE IF NOT EXISTS {$database} CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;");
        } catch (\PDOException $e) {
            throw new Exception($e->getMessage());
        }

        $databaseConfig = Config::get('database');
        $databaseConfig['connections']['install'] = [
            'type'            => $config['type'],
            'hostname'        => $data['mysqlHostname'],
            'hostport'        => $data['mysqlHostport'],
            'database'        => $data['mysqlDatabase'],
            'username'        => $data['mysqlUsername'],
            'password'        => $data['mysqlPassword'],
            'charset'         => 'utf8mb4',
            'prefix'          => $data['mysqlPrefix'],
            'params'          => [],
            'fields_strict'   => true,
            'break_reconnect' => false,
        ];
        Config::set($databaseConfig, 'database');

        try {
            $connection = Db::connect('install', true);
            $connection->execute('SELECT 1');
        } catch (\PDOException $e) {
            throw new Exception($e->getMessage());
        }

        return $connection;
    }

    protected function prepareEnvFile(array $data): string
    {
        $envFile = root_path() . '.env';
        $source = is_file($envFile) ? $envFile : root_path() . '.env.sample';
        $envText = file_get_contents($source);
        if ($envText === false) {
            throw new Exception('无法读取数据库配置文件');
        }

        return $this->replaceDatabaseEnv($envText, [
            'TYPE'     => 'mysql',
            'HOSTNAME' => $data['mysqlHostname'],
            'DATABASE' => $data['mysqlDatabase'],
            'USERNAME' => $data['mysqlUsername'],
            'PASSWORD' => $data['mysqlPassword'],
            'HOSTPORT' => $data['mysqlHostport'],
            'PREFIX'   => $data['mysqlPrefix'],
            'CHARSET'  => 'utf8mb4',
        ]);
    }

    protected function writeEnvFile(string $envText): void
    {
        (new InstallDatabase())->writeFile(root_path() . '.env', $envText);
    }

    protected function refreshTokenKey(): void
    {
        $tokenConfigFile = config_path() . 'token.php';
        $tokenConfig = include $tokenConfigFile;
        $tokenConfig['key'] = Random::alnum(32);

        (new InstallDatabase())->writeFile($tokenConfigFile, '<?php' . "\n\nreturn " . var_export_short($tokenConfig) . ";\n");
    }

    protected function initializeAccounts($connection, array $data): void
    {
        $avatar = '/assets/img/avatar.png';

        $adminPassword = Password::hash($data['adminPassword']);
        $connection->name('admin')->where('id', 1)->update([
            'username' => $data['adminUsername'],
            'email'    => $data['adminEmail'],
            'avatar'   => $avatar,
            'password' => $adminPassword,
            'salt'     => '',
        ]);

        $userPassword = Password::hash(Random::alnum(8));
        $connection->name('user')->where('username', 'admin')->update([
            'avatar'   => $avatar,
            'password' => $userPassword,
            'salt'     => '',
        ]);
    }

    protected function syncSiteConfig($connection, string $siteName): void
    {
        $connection->name('config')->where('name', 'name')->update(['value' => $siteName]);

        $siteConfigFile = config_path() . 'site.php';
        $siteConfig = include $siteConfigFile;
        $configList = $connection->name('config')->select()->toArray();

        foreach ($configList as $value) {
            if (in_array($value['type'], ['selects', 'checkbox', 'images', 'files'])) {
                $value['value'] = is_array($value['value']) ? $value['value'] : explode(',', $value['value']);
            }
            if ($value['type'] === 'array') {
                $value['value'] = (array)json_decode($value['value'], true);
            }
            $siteConfig[$value['name']] = $value['value'];
        }

        $siteConfig['name'] = $siteName;
        (new InstallDatabase())->writeFile($siteConfigFile, '<?php' . "\n\nreturn " . var_export_short($siteConfig) . ";\n");
    }

    protected function writeLock(array $data): void
    {
        $payload = json_encode([
            'installed'   => true,
            'site'        => $data['siteName'],
            'database'    => $data['mysqlDatabase'],
            'prefix'      => $data['mysqlPrefix'],
            'admin_user'  => $data['adminUsername'],
            'lockFile'    => $this->lockFile,
            'installedAt' => date('Y-m-d H:i:s'),
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        (new InstallDatabase())->writeFile($this->lockFile, $payload);
    }

    /**
     * 安装完成后删除 Web 安装入口，避免安装脚本长期暴露
     */
    protected function removeWebInstaller(): void
    {
        $installer = root_path() . 'public' . DIRECTORY_SEPARATOR . 'install.php';
        if (is_file($installer)) {
            @unlink($installer);
        }
    }

    protected function replaceDatabaseEnv(string $content, array $values): string
    {
        $values = array_map('strval', $values);
        foreach ($values as $key => $value) {
            if (strpbrk($value, "\r\n\0") !== false) {
                throw new Exception('数据库配置包含非法字符：' . $key);
            }
        }

        $newline = strpos($content, "\r\n") === false ? "\n" : "\r\n";
        $pattern = '/(^\h*\[DATABASE\]\h*(?:[;#][^\r\n]*)?(?:\r?\n|\z))([\s\S]*?)(?=^\h*\[|\z)/mi';
        if (!preg_match($pattern, $content)) {
            $content .= ($content === '' || substr($content, -1) === "\n" ? '' : $newline) . '[DATABASE]' . $newline;
        }

        $content = preg_replace_callback($pattern, function ($matches) use ($values, $newline) {
            $header = $matches[1];
            $section = $matches[2];
            foreach ($values as $key => $value) {
                $encoded = '"' . $value . '"';
                $section = preg_replace_callback('/^(\h*' . $key . '\h*=\h*)[^\r\n]*/mi', function ($line) use ($encoded) {
                    return $line[1] . $encoded;
                }, $section, -1, $count);
                if ($count === 0) {
                    if ($section !== '' && substr($section, -1) !== "\n") {
                        $section .= $newline;
                    }
                    $section .= $key . ' = ' . $encoded . $newline;
                }
            }
            return $header . (substr($header, -1) === "\n" ? '' : $newline) . $section;
        }, $content);

        $parsed = parse_ini_string($content, true, INI_SCANNER_RAW);
        $database = is_array($parsed) ? (array_change_key_case($parsed, CASE_UPPER)['DATABASE'] ?? []) : [];
        if (!is_array($database) || array_diff_assoc($values, array_change_key_case($database, CASE_UPPER))) {
            throw new Exception('数据库配置无法正确写入');
        }

        return $content;
    }

    protected function getSqlFile(): string
    {
        return root_path() . 'rocketadmin.sql';
    }

    protected function quoteIdentifier(string $value): string
    {
        return '`' . str_replace('`', '``', $value) . '`';
    }

    protected function getRequiredDirectories(): array
    {
        return [
            'vendor',
            'public' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'libs',
        ];
    }

    protected function getWritableTargets(): array
    {
        return [
            [
                'label'   => '.env',
                'message' => __('The current permissions are insufficient to write the file %s', '.env'),
                'check'   => function () {
                    $envFile = root_path() . '.env';
                    $envSample = root_path() . '.env.sample';
                    return is_file($envFile) ? is_really_writable($envFile) : is_file($envSample) && is_really_writable(root_path());
                },
            ],
            [
                'label'   => 'config/token.php',
                'message' => __('The current permissions are insufficient to write the file %s', 'config/token.php'),
                'check'   => function () {
                    return is_really_writable(config_path() . 'token.php');
                },
            ],
            [
                'label'   => 'config/site.php',
                'message' => __('The current permissions are insufficient to write the file %s', 'config/site.php'),
                'check'   => function () {
                    return is_really_writable(config_path() . 'site.php');
                },
            ],
            [
                'label'   => self::LOCK_FILE,
                'message' => __('The current permissions are insufficient to write the file %s', self::LOCK_FILE),
                'check'   => function () {
                    return is_file($this->lockFile)
                        ? is_really_writable($this->lockFile)
                        : is_really_writable(dirname($this->lockFile));
                },
            ],
        ];
    }

    protected function makeCheck(string $name, bool $passed, string $message): array
    {
        return [
            'name'    => $name,
            'passed'  => $passed,
            'message' => $message,
        ];
    }
}
