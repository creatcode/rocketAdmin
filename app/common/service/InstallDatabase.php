<?php

namespace app\common\service;

use PDO;
use RuntimeException;

class InstallDatabase
{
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
            preg_match_all('/^CREATE TABLE\s+\x60([^\x60]+)\x60/mi', $sql, $matches);
            $tables = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_COLUMN);
            if (array_intersect(array_map('strtolower', $matches[1]), array_map('strtolower', $tables))) {
                throw new RuntimeException('目标数据库已有待安装的表，请使用空数据库');
            }

            // 初始化文件来自数据库导出，安装时跳过其中的删表语句。
            $sql = preg_replace('/^\h*DROP TABLE IF EXISTS \x60[^\x60\r\n]+\x60;\h*(?:\r?\n|\z)/mi', '', $sql);
            $this->executeScript($pdo, $sql);
            $finish();
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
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
