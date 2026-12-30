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
        $tokenUpdate = $this->prepareTokenKeyUpdate();
        $sql = file_get_contents($this->getSqlFile());
        $adminPrefix = $sql === false ? null : $this->extractSqlAdminPrefix($sql);
        if ($adminPrefix === null || $adminPrefix === '') {
            throw new Exception('安装 SQL 缺少带前缀的管理员表结构');
        }
        $sql = str_replace("\x60" . $adminPrefix, "\x60" . $data['mysqlPrefix'], $sql);
        InstallDatabase::assertDistinctTables(InstallDatabase::extractCreateTables($sql));
        $connection = $this->connectDatabase($data);
        (new InstallDatabase())->import($connection->getPdo(), $data['mysqlDatabase'], $sql, function () use ($connection, $data, $envText, $tokenUpdate) {
            $connection->transaction(function () use ($connection, $data) {
                $this->initializeAccounts($connection, $data);
                $this->syncSiteConfig($connection, $data['siteName']);
            });
            (new InstallDatabase())->writeFile($tokenUpdate['file'], $tokenUpdate['content']);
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

    /**
     * 准备刷新后的令牌配置，校验通过后再返回待写入内容
     */
    protected function prepareTokenKeyUpdate(): array
    {
        $tokenConfigFile = config_path() . 'token.php';
        $content = @file_get_contents($tokenConfigFile);
        if ($content === false) {
            throw new Exception('无法读取令牌配置文件');
        }

        $key = Random::alnum(32);
        $updated = $this->replaceTokenKey($content, $key);
        if ($updated === null) {
            throw new Exception('无法更新令牌密钥');
        }

        return ['file' => $tokenConfigFile, 'content' => $updated];
    }

    /**
     * 刷新令牌密钥，保留配置文件中的动态读取表达式与其他内容
     */
    protected function refreshTokenKey(): void
    {
        $update = $this->prepareTokenKeyUpdate();
        (new InstallDatabase())->writeFile($update['file'], $update['content']);
    }

    /**
     * 仅替换返回数组中生效的令牌密钥默认值，保留动态 env 与原始格式
     */
    protected function replaceTokenKey(string $content, string $key): ?string
    {
        $located = $this->locateTokenKey($content);
        if ($located === null) {
            return null;
        }
        $literal = $this->encodePhpStringLiteral($key, $located['quote']);
        $updated = substr($content, 0, $located['start']) . $literal . substr($content, $located['end']);
        if ($this->extractTokenKey($updated) !== $key) {
            return null;
        }

        return $updated;
    }

    /**
     * 读取令牌配置中当前生效的默认密钥值
     */
    protected function extractTokenKey(string $content): ?string
    {
        $located = $this->locateTokenKey($content);
        return $located === null ? null : $located['value'];
    }

    /**
     * 通过词法分析定位返回数组中的 key 默认值字面量
     */
    protected function locateTokenKey(string $content): ?array
    {
        try {
            $rawTokens = token_get_all($content, TOKEN_PARSE);
        } catch (\Throwable $e) {
            return null;
        }

        $offset = 0;
        $significant = [];
        $started = false;
        $closed = false;
        foreach ($rawTokens as $rawToken) {
            if (is_array($rawToken)) {
                $id = $rawToken[0];
                $text = $rawToken[1];
            } else {
                $id = null;
                $text = $rawToken;
            }
            $length = strlen($text);
            $token = [
                'id'    => $id,
                'text'  => $text,
                'start' => $offset,
                'end'   => $offset + $length,
            ];
            $offset += $length;

            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                continue;
            }
            if ($id === T_INLINE_HTML) {
                if (trim($text) !== '') {
                    return null;
                }
                continue;
            }
            if ($id === T_OPEN_TAG) {
                if ($started || $closed) {
                    return null;
                }
                $started = true;
                continue;
            }
            if (!$started || $closed) {
                return null;
            }
            if ($id === T_CLOSE_TAG) {
                $closed = true;
            }
            $significant[] = $token;
        }

        if (($significant[0]['id'] ?? null) === T_DECLARE
            && preg_match('/^declare\(strict_types=[01]\);$/iD', implode('', array_column(array_slice($significant, 0, 7), 'text')))) {
            $significant = array_slice($significant, 7);
        }
        if (!$started || empty($significant) || $significant[0]['id'] !== T_RETURN) {
            return null;
        }

        $index = 1;
        if (!isset($significant[$index])) {
            return null;
        }
        $opener = $significant[$index];
        if ($opener['id'] === null && $opener['text'] === '[') {
            $closer = ']';
            $index++;
        } elseif ($opener['id'] === T_ARRAY) {
            $index++;
            if (!isset($significant[$index]) || $significant[$index]['id'] !== null || $significant[$index]['text'] !== '(') {
                return null;
            }
            $closer = ')';
            $index++;
        } else {
            return null;
        }

        $arrayStart = $index;
        $depth = 0;
        $closeIndex = null;
        for ($i = $arrayStart, $total = count($significant); $i < $total; $i++) {
            $token = $significant[$i];
            if ($token['id'] !== null) {
                continue;
            }
            $char = $token['text'];
            if ($char === '[' || $char === '(' || $char === '{') {
                $depth++;
            } elseif ($char === ']' || $char === ')' || $char === '}') {
                if ($depth === 0) {
                    if ($char !== $closer) {
                        return null;
                    }
                    $closeIndex = $i;
                    break;
                }
                $depth--;
            }
        }
        if ($closeIndex === null) {
            return null;
        }

        $after = $closeIndex + 1;
        if (isset($significant[$after]) && $significant[$after]['id'] === null && $significant[$after]['text'] === ';') {
            $after++;
        }
        if (isset($significant[$after]) && $significant[$after]['id'] === T_CLOSE_TAG) {
            $after++;
        }
        if ($after !== count($significant)) {
            return null;
        }

        $entries = [];
        $current = [];
        $depth = 0;
        for ($i = $arrayStart; $i < $closeIndex; $i++) {
            $token = $significant[$i];
            if ($token['id'] === null) {
                $char = $token['text'];
                if ($char === '[' || $char === '(' || $char === '{') {
                    $depth++;
                } elseif ($char === ']' || $char === ')' || $char === '}') {
                    $depth--;
                    if ($depth < 0) {
                        return null;
                    }
                } elseif ($char === ',' && $depth === 0) {
                    if (empty($current)) {
                        return null;
                    }
                    $entries[] = $current;
                    $current = [];
                    continue;
                }
            }
            $current[] = $token;
        }
        if ($depth !== 0) {
            return null;
        }
        if (!empty($current)) {
            $entries[] = $current;
        }
        if (empty($entries)) {
            return null;
        }

        $located = null;
        foreach ($entries as $entryTokens) {
            $arrowIndex = null;
            $depth = 0;
            foreach ($entryTokens as $tokenIndex => $token) {
                if ($token['id'] === null) {
                    $char = $token['text'];
                    if ($char === '[' || $char === '(' || $char === '{') {
                        $depth++;
                    } elseif ($char === ']' || $char === ')' || $char === '}') {
                        $depth--;
                    }
                } elseif ($depth === 0 && $token['id'] === T_DOUBLE_ARROW) {
                    if ($arrowIndex !== null) {
                        return null;
                    }
                    $arrowIndex = $tokenIndex;
                }
            }
            if ($arrowIndex === null || $arrowIndex === 0) {
                return null;
            }
            $keyTokens = array_slice($entryTokens, 0, $arrowIndex);
            if (count($keyTokens) !== 1 || $keyTokens[0]['id'] !== T_CONSTANT_ENCAPSED_STRING) {
                return null;
            }
            $entryKey = $this->decodePhpStringLiteral($keyTokens[0]['text']);
            if ($entryKey === null) {
                return null;
            }
            if ($entryKey !== 'key') {
                continue;
            }
            if ($located !== null) {
                return null;
            }
            $located = $this->locateTokenKeyValue(array_slice($entryTokens, $arrowIndex + 1));
            if ($located === null) {
                return null;
            }
        }

        return $located;
    }

    /**
     * 定位 key 值中的静态字符串或 env() 默认参数字面量
     */
    protected function locateTokenKeyValue(array $valueTokens): ?array
    {
        if (count($valueTokens) === 1 && $valueTokens[0]['id'] === T_CONSTANT_ENCAPSED_STRING) {
            $token = $valueTokens[0];
            $value = $this->decodePhpStringLiteral($token['text']);
            if ($value === null) {
                return null;
            }
            return [
                'start' => $token['start'],
                'end'   => $token['end'],
                'quote' => substr($token['text'], 0, 1),
                'value' => $value,
            ];
        }

        $count = count($valueTokens);
        if ($count < 4) {
            return null;
        }
        if ($valueTokens[0]['id'] !== T_STRING || strtolower($valueTokens[0]['text']) !== 'env') {
            return null;
        }
        if ($valueTokens[1]['id'] !== null || $valueTokens[1]['text'] !== '(') {
            return null;
        }
        $depth = 0;
        $closeIndex = null;
        for ($i = 1; $i < $count; $i++) {
            $token = $valueTokens[$i];
            if ($token['id'] !== null) {
                continue;
            }
            $char = $token['text'];
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                $depth--;
                if ($depth === 0) {
                    if ($char !== ')') {
                        return null;
                    }
                    $closeIndex = $i;
                    break;
                }
            }
        }
        if ($closeIndex !== $count - 1) {
            return null;
        }

        $args = [];
        $current = [];
        $depth = 0;
        for ($i = 2; $i < $closeIndex; $i++) {
            $token = $valueTokens[$i];
            if ($token['id'] === null) {
                $char = $token['text'];
                if ($char === '(' || $char === '[' || $char === '{') {
                    $depth++;
                } elseif ($char === ')' || $char === ']' || $char === '}') {
                    $depth--;
                    if ($depth < 0) {
                        return null;
                    }
                } elseif ($char === ',' && $depth === 0) {
                    if (empty($current)) {
                        return null;
                    }
                    $args[] = $current;
                    $current = [];
                    continue;
                }
            }
            $current[] = $token;
        }
        if ($depth !== 0) {
            return null;
        }
        if (!empty($current)) {
            $args[] = $current;
        }
        if (count($args) !== 2) {
            return null;
        }
        foreach ($args as $argTokens) {
            if (count($argTokens) !== 1 || $argTokens[0]['id'] !== T_CONSTANT_ENCAPSED_STRING) {
                return null;
            }
        }
        $envName = $this->decodePhpStringLiteral($args[0][0]['text']);
        if ($envName === null || $envName === '') {
            return null;
        }
        $defaultToken = $args[1][0];
        $value = $this->decodePhpStringLiteral($defaultToken['text']);
        if ($value === null) {
            return null;
        }

        return [
            'start' => $defaultToken['start'],
            'end'   => $defaultToken['end'],
            'quote' => substr($defaultToken['text'], 0, 1),
            'value' => $value,
        ];
    }

    /**
     * 解析 PHP 字符串字面量内容
     */
    protected function decodePhpStringLiteral(string $literal): ?string
    {
        if (strlen($literal) < 2) {
            return null;
        }
        $quote = $literal[0];
        if (($quote !== "'" && $quote !== '"') || substr($literal, -1) !== $quote) {
            return null;
        }
        $inner = substr($literal, 1, -1);
        if ($quote === "'") {
            $result = '';
            $length = strlen($inner);
            for ($i = 0; $i < $length; $i++) {
                if ($inner[$i] === '\\' && $i + 1 < $length && ($inner[$i + 1] === '\\' || $inner[$i + 1] === "'")) {
                    $result .= $inner[++$i];
                } else {
                    $result .= $inner[$i];
                }
            }
            return $result;
        }

        // 双引号转义可能产生相同的 PHP 数组键，无法确认时拒绝改写。
        return strpos($inner, '\\') === false ? $inner : null;
    }

    /**
     * 按原引号风格编码 PHP 字符串字面量
     */
    protected function encodePhpStringLiteral(string $value, string $quote): string
    {
        if ($quote === "'") {
            return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
        }

        return '"' . str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value) . '"';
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
        // BOM 不属于首行的段名或键名，匹配前暂时移出，回读前原样恢复。
        $bom = substr($content, 0, 3) === "\xEF\xBB\xBF" ? "\xEF\xBB\xBF" : '';
        $content = substr($content, strlen($bom));
        $values = array_map('strval', $values);
        foreach ($values as $key => $value) {
            if (strpbrk($value, "\r\n\0") !== false) {
                throw new Exception('数据库配置包含非法字符：' . $key);
            }
        }

        $newline = strpos($content, "\r\n") === false ? "\n" : "\r\n";
        $pattern = '/(^\h*\[DATABASE\]\h*(?:[;#][^\r\n]*)?(?:\r?\n|\z))([\s\S]*?)(?=^\h*\[|\z)/mi';
        if (preg_match_all($pattern, $content) > 1) {
            throw new Exception('数据库配置段重复：DATABASE');
        }
        if (!preg_match($pattern, $content)) {
            $content .= ($content === '' || substr($content, -1) === "\n" ? '' : $newline) . '[DATABASE]' . $newline;
        }

        $content = preg_replace_callback($pattern, function ($matches) use ($values, $newline) {
            $header = $matches[1];
            $section = $matches[2];
            foreach ($values as $key => $value) {
                if (preg_match('/^\h*' . preg_quote($key, '/') . '\h*\[/mi', $section)) {
                    throw new Exception('数据库配置必须为标量：' . $key);
                }
                $encoded = '"' . $value . '"';
                $section = preg_replace_callback('/^(\h*' . $key . '\h*=\h*)[^\r\n]*/mi', function ($line) use ($encoded) {
                    return $line[1] . $encoded;
                }, $section, -1, $count);
                if ($count > 1) {
                    throw new Exception('数据库配置重复：' . $key);
                }
                if ($count === 0) {
                    if ($section !== '' && substr($section, -1) !== "\n") {
                        $section .= $newline;
                    }
                    $section .= $key . ' = ' . $encoded . $newline;
                }
            }
            return $header . (substr($header, -1) === "\n" ? '' : $newline) . $section;
        }, $content);

        $content = $bom . $content;
        $this->assertDatabaseEnvRoundTrip($content, $values);

        return $content;
    }

    /**
     * 校验生成配置经框架 Env 读取后与提交值完全一致且无覆盖冲突
     */
    protected function assertDatabaseEnvRoundTrip(string $content, array $values): void
    {
        $parsed = @parse_ini_string($content, true, INI_SCANNER_RAW);
        if (!is_array($parsed)) {
            throw new Exception('数据库配置无法正确写入');
        }

        $keyMap = $this->getDatabaseEnvKeyMap();
        $targetKeys = [];
        foreach ($values as $key => $value) {
            if (!isset($keyMap[$key])) {
                throw new Exception('数据库配置无法正确写入');
            }
            $envKey = strtoupper(str_replace('.', '_', $keyMap[$key]));
            $targetKeys[$envKey] = $key;
        }

        $occurrences = [];
        foreach ($parsed as $section => $entries) {
            $sectionName = strtoupper((string)$section);
            if (is_array($entries)) {
                foreach ($entries as $entryKey => $entryValue) {
                    $flatKey = $sectionName . '_' . strtoupper((string)$entryKey);
                    if (isset($targetKeys[$flatKey])) {
                        $occurrences[$flatKey] = ($occurrences[$flatKey] ?? 0) + 1;
                    }
                }
            } elseif (isset($targetKeys[$sectionName])) {
                $occurrences[$sectionName] = ($occurrences[$sectionName] ?? 0) + 1;
            }
        }

        $sentinel = new \stdClass();
        $env = new \think\Env();
        foreach ($targetKeys as $envKey => $submittedKey) {
            if (($occurrences[$envKey] ?? 0) !== 1) {
                throw new Exception('数据库配置存在冲突或缺失：' . $submittedKey);
            }
            $env->set($envKey, $sentinel);
        }
        $env->set($parsed);
        foreach ($targetKeys as $envKey => $submittedKey) {
            if ($env->get($keyMap[$submittedKey], $sentinel) !== $values[$submittedKey]) {
                throw new Exception('数据库配置无法无损生效：' . $submittedKey);
            }
        }
    }

    /**
     * 返回数据库配置提交键与 config/database.php 读取键的映射
     */
    protected function getDatabaseEnvKeyMap(): array
    {
        return [
            'TYPE'     => 'database.type',
            'HOSTNAME' => 'database.hostname',
            'DATABASE' => 'database.database',
            'USERNAME' => 'database.username',
            'PASSWORD' => 'database.password',
            'HOSTPORT' => 'database.hostport',
            'CHARSET'  => 'database.charset',
            'PREFIX'   => 'database.prefix',
        ];
    }

    /**
     * 提取安装 SQL 中管理员表的表前缀
     */
    protected function extractSqlAdminPrefix(string $sql): ?string
    {
        // 优先按唯一完整平台核心表组合识别，兼容无前缀附属表并避免误认 tenant_admin。
        $tables = InstallDatabase::extractCreateTables($sql);
        $coreTables = ['admin', 'user', 'auth_rule'];
        $matches = [];
        foreach ($tables as $table) {
            foreach ($coreTables as $core) {
                if (strcasecmp(substr($table, -strlen($core)), $core) !== 0) {
                    continue;
                }
                $prefix = substr($table, 0, -strlen($core));
                $matches[$prefix][$core] = true;
            }
        }
        $complete = [];
        foreach ($matches as $prefix => $present) {
            if (count($present) === count($coreTables)) {
                $complete[$prefix] = true;
            }
        }
        if (count($complete) > 1) {
            return null;
        }
        if (count($complete) === 1) {
            $prefix = (string)array_key_first($complete);
            $length = strlen($prefix);
            foreach ($tables as $table) {
                if (strncasecmp($table, $prefix, $length) === 0 && strncmp($table, $prefix, $length) !== 0) {
                    return null;
                }
                if (strcasecmp(substr($table, -5), 'admin') === 0 && strpos($table, $prefix) !== 0) {
                    return null;
                }
            }
            return $prefix;
        }

        $prefixes = [];
        foreach ($tables as $table) {
            if (strcasecmp(substr($table, -5), 'admin') !== 0) {
                continue;
            }
            if (strcasecmp(substr($table, -12), 'tenant_admin') === 0) {
                continue;
            }
            $prefix = substr($table, 0, -5);
            $prefixes[$prefix] = true;
        }
        if (count($prefixes) !== 1) {
            return null;
        }

        // 旧脚本缺少完整核心表时，也必须保证所有同前缀表可被区分大小写的替换命中。
        $prefix = (string)array_key_first($prefixes);
        $length = strlen($prefix);
        foreach ($tables as $table) {
            if (strncasecmp($table, $prefix, $length) === 0 && strncmp($table, $prefix, $length) !== 0) {
                return null;
            }
        }
        return $prefix;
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
