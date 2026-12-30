<?php
/**
 * 隔离 PDO 替身：在内存中模拟平台结构升级涉及的表、字段、索引、权限节点和命名锁。
 */

final class FakePDO extends PDO
{
    public $database = 'test_db';
    public $tables = [];
    public $locks = [];
    public $lockResult = 1;
    public $failMatch = null;
    public $failOnQueryMatch = null;
    public $queries = [];
    public $executed = [];
    public $prepared = [];
    public $lockCalls = [];

    public function __construct()
    {
    }

    public function addTable($name, array $columns, array $rows = [], array $indexes = [])
    {
        $normalized = [];
        foreach ($columns as $field => $meta) {
            $normalized[$field] = array_merge([
                'Type' => 'varchar(255)',
                'Collation' => 'utf8mb4_unicode_ci',
                'Null' => 'NO',
                'Default' => '',
                'Comment' => '',
            ], $meta);
        }
        $this->tables[$name] = [
            'columns' => $normalized,
            'rows' => array_values($rows),
            'indexes' => array_values($indexes),
        ];
    }

    public function query($sql, $mode = null, ...$args)
    {
        $this->queries[] = $sql;
        if ($this->failOnQueryMatch !== null && strpos($sql, $this->failOnQueryMatch) !== false) {
            throw new RuntimeException('模拟查询失败：' . $sql);
        }
        $normalized = trim(preg_replace('/\s+/', ' ', $sql));

        if (preg_match('/^SELECT DATABASE\(\)$/i', $normalized)) {
            return new FakeStatement([], $this->database, true);
        }
        if (preg_match('/^SHOW TABLES$/i', $normalized)) {
            $rows = [];
            foreach (array_keys($this->tables) as $name) {
                $rows[] = ['TABLE_NAME' => $name];
            }
            return new FakeStatement($rows);
        }
        if (preg_match('/^SHOW FULL COLUMNS FROM `([^`]+)`(?:\s+WHERE\s+Field\s*=\s*\'([^\']+)\')?$/i', $normalized, $matches)) {
            $table = $matches[1];
            $this->assertTable($table);
            $filter = $matches[2] ?? null;
            $rows = [];
            foreach ($this->tables[$table]['columns'] as $field => $meta) {
                if ($filter !== null && $field !== $filter) {
                    continue;
                }
                $rows[] = [
                    'Field' => $field,
                    'Type' => $meta['Type'],
                    'Collation' => $meta['Collation'],
                    'Null' => $meta['Null'],
                    'Default' => $meta['Default'],
                    'Comment' => $meta['Comment'],
                ];
            }
            return new FakeStatement($rows);
        }
        if (preg_match('/^SHOW COLUMNS FROM `([^`]+)`$/i', $normalized, $matches)) {
            $table = $matches[1];
            $this->assertTable($table);
            $rows = [];
            foreach (array_keys($this->tables[$table]['columns']) as $field) {
                $rows[] = ['Field' => $field];
            }
            return new FakeStatement($rows);
        }
        if (preg_match('/^SHOW INDEX FROM `([^`]+)`$/i', $normalized, $matches)) {
            $table = $matches[1];
            $this->assertTable($table);
            return new FakeStatement($this->tables[$table]['indexes']);
        }
        if (preg_match('/^SELECT `([^`]+)` FROM `([^`]+)` WHERE `([^`]+)` = \'([^\']*)\'$/i', $normalized, $matches)) {
            $field = $matches[1];
            $table = $matches[2];
            $whereField = $matches[3];
            $value = $matches[4];
            $this->assertTable($table);
            $rows = [];
            foreach ($this->tables[$table]['rows'] as $row) {
                if ((string)($row[$whereField] ?? '') === $value) {
                    $rows[] = [$field => $row[$field] ?? null];
                }
            }
            return new FakeStatement($rows);
        }
        if (preg_match('/^SELECT 1 FROM `([^`]+)` WHERE `([^`]+)` IS NOT NULL( AND `[^`]+` <> \'\')? GROUP BY/i', $normalized, $matches)) {
            $table = $matches[1];
            $field = $matches[2];
            $skipEmpty = !empty($matches[3]);
            $this->assertTable($table);
            $counts = [];
            foreach ($this->tables[$table]['rows'] as $row) {
                $value = $row[$field] ?? null;
                if ($value === null || ($skipEmpty && $value === '')) {
                    continue;
                }
                $key = (string)$value;
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
            foreach ($counts as $count) {
                if ($count > 1) {
                    return new FakeStatement([], 1, true);
                }
            }
            return new FakeStatement([], false, true);
        }

        throw new RuntimeException('FakePDO 未支持的查询：' . $sql);
    }

    public function prepare($sql, $options = [])
    {
        $this->prepared[] = $sql;
        return new FakeStatement([], null, false, $this, $sql);
    }

    public function exec($sql)
    {
        $this->executed[] = $sql;
        if ($this->failMatch !== null && strpos($sql, $this->failMatch) !== false) {
            throw new RuntimeException('模拟执行失败：' . $sql);
        }
        $normalized = trim($sql);

        if (preg_match('/^(LOCK TABLES|UNLOCK TABLES)\b/i', $normalized)) {
            return 0;
        }
        if (preg_match('/^UPDATE `([^`]+)` SET /i', $normalized, $matches)) {
            $table = $matches[1];
            if (isset($this->tables[$table])) {
                foreach ($this->tables[$table]['rows'] as &$row) {
                    foreach (['email', 'mobile'] as $field) {
                        if (array_key_exists($field, $row) && $row[$field] === '') {
                            $row[$field] = null;
                        }
                    }
                }
                unset($row);
            }
            return 1;
        }
        if (preg_match('/^ALTER TABLE `([^`]+)`\s+(.*)$/is', $normalized, $matches)) {
            $this->applyAlter($matches[1], $matches[2]);
            return 0;
        }
        if (preg_match('/^CREATE TABLE IF NOT EXISTS `([^`]+)`\s*\(/is', $normalized, $matches)) {
            $this->applyCreateTable($matches[1], $sql);
            return 0;
        }
        if (preg_match('/^INSERT INTO `([^`]+)`/i', $normalized, $matches)) {
            $this->applyInsert($matches[1], $normalized);
            return 1;
        }

        throw new RuntimeException('FakePDO 未支持的执行语句：' . $sql);
    }

    public function quote($string, $type = PDO::PARAM_STR)
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], (string)$string) . "'";
    }

    public function handlePrepared($sql, array $params)
    {
        $normalized = trim(preg_replace('/\s+/', ' ', $sql));
        if (preg_match('/^SELECT GET_LOCK\(\?, 0\)$/i', $normalized)) {
            $name = (string)($params[0] ?? '');
            $this->lockCalls[] = ['get', $name];
            if ($this->lockResult !== 1) {
                return new FakeStatement([], 0, true);
            }
            $this->locks[$name] = true;
            return new FakeStatement([], 1, true);
        }
        if (preg_match('/^SELECT RELEASE_LOCK\(\?\)$/i', $normalized)) {
            $name = (string)($params[0] ?? '');
            $this->lockCalls[] = ['release', $name];
            if (isset($this->locks[$name])) {
                unset($this->locks[$name]);
                return new FakeStatement([], 1, true);
            }
            return new FakeStatement([], 0, true);
        }
        throw new RuntimeException('FakePDO 未支持的预处理语句：' . $sql);
    }

    private function assertTable($table)
    {
        if (!isset($this->tables[$table])) {
            throw new RuntimeException('数据表不存在：' . $table);
        }
    }

    private function applyAlter($table, $clausesSql)
    {
        $this->assertTable($table);
        foreach ($this->splitTopLevel($clausesSql) as $clause) {
            if (preg_match('/^ADD INDEX `(\w+)` \(([`\w,]+)\)$/i', $clause, $matches)) {
                foreach (explode(',', $matches[2]) as $i => $column) {
                    $this->tables[$table]['indexes'][] = [
                        'Key_name' => $matches[1], 'Column_name' => trim($column, '`'),
                        'Seq_in_index' => $i + 1, 'Index_type' => 'BTREE', 'Sub_part' => null,
                    ];
                }
                continue;
            }
            if (preg_match('/^MODIFY\s+`([^`]+)`\s+(.*)$/is', $clause, $matches)) {
                $field = $matches[1];
                $definition = $matches[2];
                $meta = $this->tables[$table]['columns'][$field] ?? [
                    'Type' => 'varchar(255)',
                    'Collation' => 'utf8mb4_unicode_ci',
                    'Null' => 'NO',
                    'Default' => '',
                    'Comment' => '',
                ];
                if (preg_match('/^([a-z]+(?:\([^)]*\))?(?:\s+unsigned)?)/i', $definition, $typeMatch)) {
                    $meta['Type'] = strtolower(preg_replace('/\s+/', ' ', trim($typeMatch[1])));
                }
                if (preg_match('/\bNULL\s+DEFAULT\s+NULL\b/i', $definition)) {
                    $meta['Null'] = 'YES';
                    $meta['Default'] = null;
                } elseif (preg_match('/\bNOT NULL\b/i', $definition)) {
                    $meta['Null'] = 'NO';
                } elseif (preg_match('/\bNULL\b/i', $definition)) {
                    $meta['Null'] = 'YES';
                }
                if (preg_match('/\bDEFAULT\s+(\'(?:[^\']|\'\')*\'|\S+)/i', $definition, $defaultMatch)) {
                    $raw = $defaultMatch[1];
                    if (strcasecmp($raw, 'NULL') === 0) {
                        $meta['Default'] = null;
                    } else {
                        $meta['Default'] = $raw[0] === "'" ? str_replace("''", "'", substr($raw, 1, -1)) : $raw;
                    }
                }
                if (preg_match('/\bCOMMENT\s+(\'(?:[^\']|\'\')*\')/i', $definition, $commentMatch)) {
                    $meta['Comment'] = str_replace("''", "'", substr($commentMatch[1], 1, -1));
                }
                $this->tables[$table]['columns'][$field] = $meta;
                continue;
            }
            if (preg_match('/^ADD\s+`([^`]+)`\s+(.*)$/is', $clause, $matches)) {
                $field = $matches[1];
                $definition = $matches[2];
                $meta = [
                    'Type' => 'text',
                    'Collation' => 'utf8mb4_unicode_ci',
                    'Null' => 'YES',
                    'Default' => null,
                    'Comment' => '',
                ];
                if (preg_match('/^([a-z]+(?:\([^)]*\))?(?:\s+unsigned)?)/i', $definition, $typeMatch)) {
                    $meta['Type'] = strtolower(preg_replace('/\s+/', ' ', trim($typeMatch[1])));
                }
                if (preg_match('/\bNOT NULL\b/i', $definition)) {
                    $meta['Null'] = 'NO';
                }
                if (preg_match('/\bDEFAULT\s+(\'(?:[^\']|\'\')*\'|\S+)/i', $definition, $defaultMatch)) {
                    $raw = $defaultMatch[1];
                    if (strcasecmp($raw, 'NULL') === 0) {
                        $meta['Default'] = null;
                    } else {
                        $meta['Default'] = $raw[0] === "'" ? str_replace("''", "'", substr($raw, 1, -1)) : $raw;
                    }
                }
                if (preg_match('/\bCOMMENT\s+(\'(?:[^\']|\'\')*\')/i', $definition, $commentMatch)) {
                    $meta['Comment'] = str_replace("''", "'", substr($commentMatch[1], 1, -1));
                }
                $this->tables[$table]['columns'][$field] = $meta;
                continue;
            }
            if (preg_match('/^DROP INDEX\s+`([^`]+)`$/i', $clause, $matches)) {
                $key = $matches[1];
                $this->tables[$table]['indexes'] = array_values(array_filter(
                    $this->tables[$table]['indexes'],
                    static function ($index) use ($key) {
                        return ($index['Key_name'] ?? '') !== $key;
                    }
                ));
                continue;
            }
            if (preg_match('/^ADD UNIQUE INDEX\s+`([^`]+)`\s*\(`([^`]+)`\)$/i', $clause, $matches)) {
                $this->tables[$table]['indexes'][] = [
                    'Key_name' => $matches[1],
                    'Column_name' => $matches[2],
                    'Non_unique' => 0,
                    'Sub_part' => null,
                ];
                continue;
            }
            throw new RuntimeException('FakePDO 未支持的 ALTER 子句：' . $clause);
        }
    }

    private function applyCreateTable($table, $sql)
    {
        if (isset($this->tables[$table])) {
            return;
        }
        $columns = [];
        if (preg_match_all('/^\s*`([^`]+)`\s+([a-z]+(?:\([^)]*\))?(?:\s+unsigned)?)/mi', $sql, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $columns[$match[1]] = [
                    'Type' => strtolower(preg_replace('/\s+/', ' ', trim($match[2]))),
                    'Collation' => 'utf8mb4_unicode_ci',
                    'Null' => stripos($match[0], 'NOT NULL') !== false ? 'NO' : 'YES',
                    'Default' => null,
                    'Comment' => '',
                ];
            }
        }
        $this->tables[$table] = ['columns' => $columns, 'rows' => [], 'indexes' => []];
    }

    private function applyInsert($table, $sql)
    {
        $this->assertTable($table);
        if (!isset($this->tables[$table]['columns']['name'])) {
            throw new RuntimeException('FakePDO 仅模拟权限节点插入：' . $table);
        }
        $selectPos = stripos($sql, 'SELECT ');
        if ($selectPos === false) {
            throw new RuntimeException('FakePDO 无法解析插入语句：' . $sql);
        }
        if (preg_match('/\s+WHERE\s+NOT\s+EXISTS/i', $sql, $whereMatch, PREG_OFFSET_CAPTURE)) {
            $wherePos = $whereMatch[0][1];
        } elseif (preg_match('/\s+WHERE\s+r\.name\s*=/i', $sql, $whereMatch, PREG_OFFSET_CAPTURE)) {
            $wherePos = $whereMatch[0][1];
        } else {
            throw new RuntimeException('FakePDO 无法定位插入条件：' . $sql);
        }
        $selectClause = trim(substr($sql, $selectPos + 7, $wherePos - ($selectPos + 7)));
        $values = $this->splitTopLevel($selectClause);
        if (count($values) < 4) {
            throw new RuntimeException('FakePDO 无法解析插入字段：' . $sql);
        }
        $name = $this->parseSqlString($values[2]);
        $title = $this->parseSqlString($values[3]);
        if ($name === null) {
            throw new RuntimeException('FakePDO 无法解析节点名称：' . $sql);
        }
        foreach ($this->tables[$table]['rows'] as $row) {
            if (($row['name'] ?? null) === $name) {
                return;
            }
        }
        $sourceParentName = null;
        if (preg_match('/\bFROM\s+`[^`]+`\s+r\s+WHERE\s+r\.name\s*=\s*\'([^\']+)\'/i', $sql, $parentMatch)) {
            $sourceParentName = $parentMatch[1];
        }
        $pids = [];
        if (preg_match('/^r\.id$/i', trim($values[1])) && $sourceParentName !== null) {
            foreach ($this->tables[$table]['rows'] as $row) {
                if (($row['name'] ?? null) === $sourceParentName) {
                    $pids[] = $row['id'];
                }
            }
        } else {
            $pid = 0;
            if (preg_match('/r\.name\s*=\s*\'([^\']+)\'/', $values[1], $parentMatch)) {
                foreach ($this->tables[$table]['rows'] as $row) {
                    if (($row['name'] ?? null) === $parentMatch[1]) {
                        $pid = $row['id'];
                        break;
                    }
                }
            }
            $pids[] = $pid;
        }
        if (!$pids) {
            return;
        }
        $nextId = 1;
        foreach ($this->tables[$table]['rows'] as $row) {
            $nextId = max($nextId, ((int)($row['id'] ?? 0)) + 1);
        }
        $pending = [];
        foreach ($pids as $pid) {
            $pending[] = [
                'id' => $nextId++,
                'pid' => $pid,
                'name' => $name,
                'title' => $title,
            ];
        }
        $uniqueFields = [];
        foreach ($this->tables[$table]['indexes'] as $index) {
            if ((int)($index['Non_unique'] ?? 1) === 0 && ($index['Sub_part'] ?? null) === null && !empty($index['Column_name'])) {
                $uniqueFields[] = $index['Column_name'];
            }
        }
        $seen = [];
        foreach ($this->tables[$table]['rows'] as $row) {
            foreach ($uniqueFields as $field) {
                $seen[$field][(string)($row[$field] ?? '')] = true;
            }
        }
        foreach ($pending as $row) {
            foreach ($uniqueFields as $field) {
                $value = (string)($row[$field] ?? '');
                if (isset($seen[$field][$value])) {
                    throw new RuntimeException('模拟唯一约束冲突：' . $table . '.' . $field . ' = ' . $value);
                }
                $seen[$field][$value] = true;
            }
        }
        foreach ($pending as $row) {
            $this->tables[$table]['rows'][] = $row;
        }
    }

    private function parseSqlString($value)
    {
        $value = trim($value);
        if (strlen($value) < 2 || $value[0] !== "'" || substr($value, -1) !== "'") {
            return null;
        }
        return str_replace("''", "'", substr($value, 1, -1));
    }

    private function splitTopLevel($sql)
    {
        $parts = [];
        $current = '';
        $depth = 0;
        $inQuote = false;
        $inBacktick = false;
        $length = strlen($sql);
        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            if ($inQuote) {
                $current .= $char;
                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $sql[++$i];
                    continue;
                }
                if ($char === "'") {
                    if ($i + 1 < $length && $sql[$i + 1] === "'") {
                        $current .= $sql[++$i];
                        continue;
                    }
                    $inQuote = false;
                }
                continue;
            }
            if ($inBacktick) {
                $current .= $char;
                if ($char === '`') {
                    $inBacktick = false;
                }
                continue;
            }
            if ($char === "'") {
                $inQuote = true;
                $current .= $char;
                continue;
            }
            if ($char === '`') {
                $inBacktick = true;
                $current .= $char;
                continue;
            }
            if ($char === '(') {
                $depth++;
                $current .= $char;
                continue;
            }
            if ($char === ')') {
                $depth--;
                $current .= $char;
                continue;
            }
            if ($char === ',' && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $char;
        }
        if (trim($current) !== '') {
            $parts[] = trim($current);
        }
        return $parts;
    }
}

final class FakeStatement
{
    private $rows;
    private $scalar;
    private $hasScalar;
    private $pdo;
    private $sql;

    public function __construct(array $rows = [], $scalar = null, $hasScalar = false, $pdo = null, $sql = '')
    {
        $this->rows = array_values($rows);
        $this->scalar = $scalar;
        $this->hasScalar = $hasScalar;
        $this->pdo = $pdo;
        $this->sql = $sql;
    }

    public function execute($params = null)
    {
        if ($this->pdo !== null) {
            $result = $this->pdo->handlePrepared($this->sql, $params ?: []);
            $this->rows = $result->rows;
            $this->scalar = $result->scalar;
            $this->hasScalar = $result->hasScalar;
        }
        return true;
    }

    public function fetchColumn($column = 0)
    {
        if ($this->hasScalar) {
            return $this->scalar;
        }
        if (!isset($this->rows[0])) {
            return false;
        }
        $values = array_values($this->rows[0]);
        return $values[$column] ?? false;
    }

    public function fetch($mode = PDO::FETCH_ASSOC)
    {
        if (!isset($this->rows[0])) {
            return false;
        }
        return $this->rows[0];
    }

    public function fetchAll($mode = PDO::FETCH_BOTH)
    {
        if ($mode === PDO::FETCH_COLUMN) {
            $out = [];
            foreach ($this->rows as $row) {
                $values = array_values($row);
                $out[] = $values[0] ?? null;
            }
            return $out;
        }
        if (($mode & PDO::FETCH_UNIQUE) === PDO::FETCH_UNIQUE) {
            $out = [];
            foreach ($this->rows as $row) {
                $values = array_values($row);
                $out[(string)$values[0]] = $row;
            }
            return $out;
        }
        return $this->rows;
    }

    public function closeCursor()
    {
        return true;
    }

    public function nextRowset()
    {
        return false;
    }
}
