<?php

namespace app\common\service;

use PDO;
use RuntimeException;

class InstallDatabase
{
    /** 在安装预览和导入前检查前缀替换导致的表名冲突。 */
    public static function assertDistinctTables(array $tables): void
    {
        // 按替换后的实际表名校验，兼容自定义前缀和附属表。
        foreach ($tables as $table) {
            if (mb_strlen($table, 'UTF-8') > 64) {
                throw new RuntimeException('安装 SQL 表名超过 64 个字符，请缩短数据库表前缀');
            }
        }
        if (count(array_unique(array_map('strtolower', $tables))) !== count($tables)) {
            throw new RuntimeException('安装 SQL 存在重复表名，请检查数据库表前缀');
        }
    }

    public function import(PDO $pdo, string $database, string $sql, callable $finish): void
    {
        $lock = 'rocket-install:' . substr(hash('sha256', strtolower($database)), 0, 48);
        $statement = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $statement->execute([$lock]);
        if ((int)$statement->fetchColumn() !== 1) {
            throw new RuntimeException('目标数据库正在安装，请稍后重试');
        }
        $statement->closeCursor();

        try {
            $tables = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_COLUMN);
            $this->assertTablesAvailable($this->getCreateTables($sql), $tables);

            // 初始化文件来自数据库导出，安装时跳过其中的删表语句。
            $sql = preg_replace('/^\h*DROP TABLE IF EXISTS \x60[^\x60\r\n]+\x60;\h*(?:\r?\n|\z)/mi', '', $sql);
            $this->executeScript($pdo, $sql);
            $finish();
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }

    /**
     * 提取初始化脚本中声明的表名
     */
    protected function getCreateTables(string $sql): array
    {
        return self::extractCreateTables($sql);
    }

    /**
     * 按统一规则提取 CREATE TABLE 表名，供安装校验与安装前缀识别共用
     */
    public static function extractCreateTables(string $sql): array
    {
        $identifiers = [];
        // 移除注释与字符串，并将反引号标识符替换为占位符，避免误识别伪建表语句。
        // 连续文本整段匹配，避免长字段逐字符消耗 PCRE 的 JIT 栈。
        $pattern = <<<'REGEX'
~\x60(?:\x60\x60|[^\x60]++)*+\x60|--(?=[\x00-\x20])[^\r\n]*|#[^\r\n]*|/\*[\s\S]*?(?:\*/|\z)|'(?:\\[\s\S]|''|[^'\\]++)*+'|"(?:\\[\s\S]|""|[^"\\]++)*+"~
REGEX;
        $sanitized = preg_replace_callback(
            $pattern,
            function ($matches) use (&$identifiers, $pattern) {
                $text = $matches[0];
                // 条件建表取决于目标服务器版本，不能按普通注释跳过冲突检查。
                if (strncmp($text, '/*!', 3) === 0 || strncasecmp($text, '/*M!', 4) === 0) {
                    // 导出工具的单条 SET 可含关键字或分号，先屏蔽引号内的内容再判断语句边界。
                    $body = substr($text, $text[2] === '!' ? 3 : 4, -2);
                    $plain = preg_replace($pattern, ' ', $body);
                    if ($plain === null) {
                        throw new RuntimeException('安装 SQL 表清单解析失败');
                    }
                    if (preg_match('/^\s*\d*\s*SET\s+[^;]*;?\s*$/iD', $plain) !== 1
                        && preg_match('/(?:CREATE|TABLE)\b/i', $text) !== 0) {
                        throw new RuntimeException('安装 SQL 不支持可执行注释中的建表语句');
                    }
                }
                if ($text[0] === '`') {
                    $identifiers[] = str_replace('``', '`', substr($text, 1, -1));
                    return "\x00" . (count($identifiers) - 1) . "\x00";
                }
                return ' ';
            },
            $sql
        );
        // 前缀替换只支持反引号表名。不能识别的建表语句必须在导入前拒绝。
        $create = '/\bCREATE\s+((?:OR\s+REPLACE\s+)?(?:TEMPORARY\s+)?)TABLE\b'
            . '(?:\s*(?:IF\s+NOT\s+EXISTS\s*)?\x00(\d+)\x00(?!\s*\.))?/i';
        if ($sanitized === null || preg_match_all($create, $sanitized, $matches, PREG_SET_ORDER) === false) {
            throw new RuntimeException('安装 SQL 表清单解析失败');
        }
        $tables = [];
        foreach ($matches as $match) {
            if ($match[1] !== '' || !isset($match[2], $identifiers[(int)$match[2]])) {
                throw new RuntimeException('安装 SQL 仅支持使用反引号的本库普通建表语句');
            }
            $tables[] = $identifiers[(int)$match[2]];
        }

        return $tables;
    }

    /**
     * 检查待安装表是否已存在于目标数据库
     */
    protected function assertTablesAvailable(array $tables, array $existingTables): void
    {
        if (!$tables) {
            throw new RuntimeException('安装 SQL 缺少建表语句');
        }
        self::assertDistinctTables($tables);
        if (array_intersect(array_map('strtolower', $tables), array_map('strtolower', $existingTables))) {
            throw new RuntimeException('目标数据库已有待安装的表，请使用空数据库');
        }
    }

    private function executeScript(PDO $pdo, string $sql): void
    {
        if ($pdo->inTransaction()) {
            throw new RuntimeException('初始化 SQL 需要独立的数据库连接');
        }
        $emulatePrepares = $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES);
        $autocommit = $pdo->getAttribute(PDO::ATTR_AUTOCOMMIT);
        try {
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
            // 行政区划有大量单行 INSERT，避免每条记录单独提交。
            $pdo->setAttribute(PDO::ATTR_AUTOCOMMIT, false);
            $this->executeBatches($pdo, $sql);
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        } finally {
            $pdo->setAttribute(PDO::ATTR_AUTOCOMMIT, $autocommit);
            $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, $emulatePrepares);
        }
    }

    private function executeBatches(PDO $pdo, string $sql): void
    {
        $limit = min(256 * 1024, (int)$pdo->query('SELECT @@max_allowed_packet')->fetchColumn() - 1024);
        $batch = '';
        // 初始化导出中的每条语句以行末分号结尾。
        foreach (preg_split('/;\h*\R/', $sql, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (trim($part) === '') {
                continue;
            }
            $part = rtrim($part, ";\r\n") . ";\n";
            if (strlen($part) > $limit) {
                throw new RuntimeException('安装 SQL 单条语句超过数据库包大小限制');
            }
            if (strlen($batch) + strlen($part) > $limit) {
                $this->executeBatch($pdo, $batch);
                $batch = '';
            }
            $batch .= $part;
        }
        if ($batch !== '') {
            $this->executeBatch($pdo, $batch);
        }
    }

    private function executeBatch(PDO $pdo, string $sql): void
    {
        $statement = $pdo->query($sql);
        while ($statement->nextRowset()) {
            // 遍历结果以检查每条语句是否成功。
        }
        $statement->closeCursor();
    }

    public function writeFile(string $path, string $contents): void
    {
        $temporary = tempnam(dirname($path), '.install-');
        if ($temporary === false) {
            throw new RuntimeException('无法为安装文件创建临时文件：' . basename($path));
        }
        try {
            if (is_file($path) && !chmod($temporary, fileperms($path) & 0777)) {
                throw new RuntimeException('无法保留安装文件权限：' . basename($path));
            }
            if (file_put_contents($temporary, $contents) !== strlen($contents) || !rename($temporary, $path)) {
                throw new RuntimeException('安装文件写入失败：' . basename($path));
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
