<?php

namespace app\common\service;

use app\admin\command\UserSchema;
use PDO;
use RuntimeException;

class PlatformSchema
{
    public function upgrade(PDO $pdo, string $prefix): void
    {
        if (!preg_match('/^[a-zA-Z0-9_]*$/D', $prefix)) {
            throw new RuntimeException('数据库表前缀无效');
        }

        $lock = 'platform-schema:' . substr(hash('sha256', $pdo->query('SELECT DATABASE()')->fetchColumn() . '/' . $prefix), 0, 40);
        $statement = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $statement->execute([$lock]);
        if ((int)$statement->fetchColumn() !== 1) {
            throw new RuntimeException('数据库结构正在升级');
        }

        try {
            $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            foreach (['admin', 'user', 'auth_rule'] as $table) {
                if (!in_array($prefix . $table, $tables, true)) {
                    throw new RuntimeException('缺少升级基线表：' . $prefix . $table);
                }
            }
            // 相邻平台前缀可能与本平台租户表同名，仅在另一套平台基线齐全时排除其普通表。
            $other = $prefix . 'tenant_';
            if (!in_array($prefix . 'tenant', $tables, true) && !in_array($other . 'shop', $tables, true)
                && !array_diff([$other . 'admin', $other . 'user', $other . 'auth_rule'], $tables)) {
                foreach (['attachment', 'auth_group', 'auth_group_access', 'auth_rule', 'category', 'command', 'config'] as $suffix) {
                    $table = $other . $suffix;
                    if (in_array($table, $tables, true)) {
                        $fields = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
                        if (!$this->hasTenantColumns($suffix, $fields)) {
                            $tables = array_diff($tables, [$table]);
                        }
                    }
                }
            }
            $attachment = $prefix . 'tenant_attachment';
            if (in_array($attachment, $tables, true)) {
                $fields = $pdo->query("SHOW COLUMNS FROM `{$attachment}`")->fetchAll(PDO::FETCH_COLUMN);
                if (!in_array('shop_id', $fields, true)) {
                    throw new RuntimeException('租户附件表缺少 shop_id：' . $attachment);
                }
            }
            $hasTenant = $this->hasCompleteTenantBaseline($tables, $prefix);
            $passwordTables = $hasTenant ? ['admin', 'user', 'tenant'] : ['admin', 'user'];
            $passwordSql = [];
            foreach ($passwordTables as $table) {
                $passwordSql[$prefix . $table] = $this->passwordWidenSql($pdo, $prefix . $table);
            }
            if ($hasTenant) {
                $this->assertTenantShopParent($pdo, $prefix);
            }
            $indexSql = $this->verificationIndexSql($pdo, $tables, $prefix);
            $historySql = [];
            $historyTables = $hasTenant ? ['command', 'tenant_command'] : ['command'];
            foreach ($historyTables as $suffix) {
                $table = $prefix . $suffix;
                if (in_array($table, $tables, true)) {
                    $historySql[] = $this->commandHistorySql($pdo, $table);
                }
            }
            (new UserSchema())->upgrade($pdo, $prefix . 'user');
            foreach (array_merge($passwordSql, $indexSql, $historySql) as $sql) {
                if ($sql !== null) {
                    $pdo->exec($sql);
                }
            }
            if ($hasTenant) {
                $this->addMissingColumns($pdo, $prefix . 'tenant_shop', [
                    'service_status' => "varchar(20) NOT NULL DEFAULT 'normal' COMMENT '服务状态:normal=正常,suspended=停用'",
                    'service_reason' => "varchar(255) NOT NULL DEFAULT '' COMMENT '停用原因'",
                    'service_version' => "int unsigned NOT NULL DEFAULT 0 COMMENT '停用时递增，使恢复后旧会话保持失效'",
                ]);
                $this->addMissingColumns($pdo, $prefix . 'tenant_attachment', [
                    'category' => "varchar(50) NOT NULL DEFAULT '' COMMENT '附件分类'",
                    'admin_id' => "int unsigned NOT NULL DEFAULT 0 COMMENT '租户管理员ID'",
                ]);
            }
            foreach (preg_split('/;\R+|;$/', self::SQL, -1, PREG_SPLIT_NO_EMPTY) as $sql) {
                $pdo->exec(str_replace('|PREFIX|', $prefix, $sql));
            }
            if ($hasTenant) {
                foreach (preg_split('/;\R+|;$/', self::TENANT_SQL, -1, PREG_SPLIT_NO_EMPTY) as $sql) {
                    $pdo->exec(str_replace('|PREFIX|', $prefix, $sql));
                }
            }
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }

    /** 根据同名表的差异字段识别相邻平台下仍可辨认的租户残表。 */
    private function hasTenantColumns(string $suffix, array $fields): bool
    {
        if (in_array('shop_id', $fields, true)) {
            return true;
        }
        switch ($suffix) {
            case 'category':
                return (bool)array_intersect(['code', 'default_package_id'], $fields);
            case 'config':
                return in_array('default', $fields, true);
            case 'auth_rule':
                return !array_diff(['condition', 'remark', 'ismenu'], $fields)
                    && !array_intersect(['url', 'menutype', 'extend', 'py', 'pinyin'], $fields);
            default:
                // 命令表和权限组关联表两端同构，单凭表结构不能判定为租户残表。
                return false;
        }
    }

    /**
     * 判断租户基线是否完整，纯平台旧库返回 false，部分缺失则在修改结构前拒绝。
     */
    private function hasCompleteTenantBaseline(array $tables, string $prefix): bool
    {
        $required = ['tenant', 'tenant_shop', 'tenant_attachment'];
        $present = [];
        foreach ($required as $table) {
            if (in_array($prefix . $table, $tables, true)) {
                $present[] = $table;
            }
        }
        if (count($present) === count($required)) {
            return true;
        }
        $hasAnyTenantTable = false;
        foreach (self::TENANT_TABLES as $table) {
            if (in_array($prefix . $table, $tables, true)) {
                $hasAnyTenantTable = true;
                break;
            }
        }
        if (!$hasAnyTenantTable) {
            return false;
        }
        $missing = array_diff($required, $present);
        throw new RuntimeException('缺少租户升级基线表：' . implode('、', array_map(static function ($table) use ($prefix) {
            return $prefix . $table;
        }, $missing)));
    }

    /**
     * 校验 tenant.shop 父节点存在且唯一，缺失或重复时拒绝补齐操作权限。
     */
    private function assertTenantShopParent(PDO $pdo, string $prefix): void
    {
        $table = $prefix . 'auth_rule';
        $rows = $pdo->query("SELECT `id` FROM `{$table}` WHERE `name` = 'tenant.shop'")->fetchAll(PDO::FETCH_COLUMN);
        $count = count($rows);
        if ($count === 0) {
            throw new RuntimeException('缺少权限父节点：tenant.shop');
        }
        if ($count > 1) {
            throw new RuntimeException('权限父节点重复：tenant.shop（' . $count . ' 条）');
        }
    }

    /** 预检并扩容旧命令记录，保留已有执行人、排序规则和更大的字段。 */
    private function commandHistorySql(PDO $pdo, string $table): ?string
    {
        $fields = array_column($pdo->query("SHOW FULL COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC), null, 'Field');
        $changes = [];
        if (!isset($fields['admin_id'])) {
            $changes[] = "ADD `admin_id` int unsigned NOT NULL DEFAULT 0 COMMENT '执行管理员ID，0为历史未知'";
        }
        foreach (['params', 'command', 'content'] as $name) {
            $field = $fields[$name] ?? [];
            $type = strtolower($field['Type'] ?? '');
            if (in_array($type, ['mediumtext', 'longtext'], true)) {
                continue;
            }
            if (!preg_match('/^(?:varchar\([0-9]+\)|tinytext|text)$/D', $type)
                || !preg_match('/^[a-zA-Z0-9_]+$/D', $field['Collation'] ?? '')
                || ($field['Extra'] ?? '') !== '' || ($field['Default'] ?? '') !== '') {
                throw new RuntimeException('命令历史字段与升级基线不符：' . $table . '.' . $name);
            }
            $definition = 'mediumtext COLLATE ' . $field['Collation'];
            $definition .= $field['Null'] === 'YES' ? ' NULL' : ' NOT NULL';
            $changes[] = "MODIFY `{$name}` " . $definition . ' COMMENT ' . $pdo->quote($field['Comment']);
        }
        return $changes ? "ALTER TABLE `{$table}` " . implode(', ', $changes) : null;
    }

    /** 在执行任何升级 DDL 前核对新增索引的完整键长和字段类型。 */
    private function checkVerificationKey(PDO $pdo, string $table, array $fields, array $columns): void
    {
        $bytes = 0;
        $sizes = ['tinyint' => 1, 'smallint' => 2, 'mediumint' => 3, 'int' => 4, 'bigint' => 8];
        foreach ($columns as $column) {
            $field = $fields[$column];
            $type = strtolower($field['Type']);
            if (preg_match('/^(tinyint|smallint|mediumint|int|bigint)\b/', $type, $match)) {
                $bytes += $sizes[$match[1]];
            } elseif (preg_match('/^(?:var)?binary\((\d+)\)$/', $type, $match)) {
                $bytes += (int)$match[1];
            } elseif (preg_match('/^(?:var)?char\((\d+)\)$/', $type, $match)) {
                $charset = explode('_', (string)$field['Collation'])[0];
                $widths = ['ascii' => 1, 'latin1' => 1, 'utf8' => 3, 'utf8mb3' => 3, 'utf8mb4' => 4];
                $bytes += (int)$match[1] * ($widths[$charset] ?? 4);
            } else {
                throw new RuntimeException('验证码索引字段类型不兼容：' . $table . '.' . $column);
            }
        }
        // 旧行格式最多支持 767 字节，较宽的键需确认行格式和 InnoDB 页大小。
        if ($bytes <= 767) {
            return;
        }
        if ($bytes <= 3072) {
            $stmt = $pdo->prepare("SELECT ROW_FORMAT, @@innodb_page_size AS page_size FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND ENGINE = 'InnoDB'");
            $stmt->execute([$table]);
            $meta = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($meta && in_array(strtolower($meta['ROW_FORMAT']), ['dynamic', 'compressed'], true)
                && $bytes <= min(3072, (int)$meta['page_size'] * 3 / 16)) {
                return;
            }
        }
        throw new RuntimeException('验证码索引长度超出支持范围：' . $table);
    }

    /** 预检存量验证码表，复用可见的完整前导索引，避免覆盖自定义索引。 */
    private function verificationIndexSql(PDO $pdo, array $tables, string $prefix): array
    {
        $sql = [];
        foreach (['sms' => 'mobile', 'ems' => 'email'] as $suffix => $recipient) {
            $table = $prefix . $suffix;
            if (!in_array($table, $tables, true)) {
                continue;
            }
            $rows = $pdo->query("SHOW FULL COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
            $fields = array_column($rows, null, 'Field');
            if (array_diff(['id', $recipient, 'event', 'ip', 'createtime'], array_keys($fields))) {
                throw new RuntimeException('验证码表结构与升级基线不符：' . $table);
            }
            $indexes = [];
            foreach ($pdo->query("SHOW INDEX FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $name = strtolower($row['Key_name']);
                $usable = ($row['Visible'] ?? 'YES') === 'YES' && ($row['Ignored'] ?? 'NO') === 'NO'
                    && $row['Index_type'] === 'BTREE' && $row['Sub_part'] === null;
                $indexes[$name][(int)$row['Seq_in_index']] = $usable ? $row['Column_name'] : null;
            }
            $changes = [];
            foreach ([['createtime'], ['ip', 'createtime'], [$recipient, 'event', 'id']] as $columns) {
                foreach ($indexes as $parts) {
                    ksort($parts);
                    if (array_slice($parts, 0, count($columns)) === $columns) {
                        continue 2;
                    }
                }
                $name = 'idx_' . implode('_', $columns);
                if (isset($indexes[$name])) {
                    throw new RuntimeException('验证码索引定义冲突：' . $table . '.' . $name);
                }
                $this->checkVerificationKey($pdo, $table, $fields, $columns);
                $changes[] = "ADD INDEX `{$name}` (`" . implode('`,`', $columns) . '`)';
            }
            if ($changes) {
                $sql[] = "ALTER TABLE `{$table}` " . implode(', ', $changes);
            }
        }
        return $sql;
    }

    /**
     * 预校验密码列结构并返回扩宽语句，已满足时返回 null。
     */
    private function passwordWidenSql(PDO $pdo, string $table): ?string
    {
        $column = $pdo->query("SHOW FULL COLUMNS FROM `{$table}` WHERE Field = 'password'")->fetch(PDO::FETCH_ASSOC);
        if (!$column || !preg_match('/^varchar\((\d+)\)$/D', $column['Type'], $matches)) {
            throw new RuntimeException('密码列结构与升级基线不符：' . $table);
        }
        if ((int)$matches[1] >= 255) {
            return null;
        }
        $definition = 'VARCHAR(255) COLLATE ' . $column['Collation'];
        $definition .= $column['Null'] === 'YES' ? ' NULL' : ' NOT NULL';
        if ($column['Default'] !== null) {
            $definition .= ' DEFAULT ' . $pdo->quote($column['Default']);
        }
        $definition .= ' COMMENT ' . $pdo->quote($column['Comment']);
        return "ALTER TABLE `{$table}` MODIFY `password` " . $definition;
    }

    /**
     * 为现有表补齐缺失字段，已存在的字段保持不变。
     */
    private function addMissingColumns(PDO $pdo, string $table, array $definitions): void
    {
        $columns = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
        $changes = [];
        foreach ($definitions as $field => $definition) {
            if (!in_array($field, $columns, true)) {
                $changes[] = "ADD `{$field}` " . $definition;
            }
        }
        if ($changes) {
            $pdo->exec("ALTER TABLE `{$table}` " . implode(', ', $changes));
        }
    }

    private const TENANT_TABLES = [
        'tenant',
        'tenant_attachment',
        'tenant_auth_group',
        'tenant_auth_group_access',
        'tenant_auth_rule',
        'tenant_command',
        'tenant_category',
        'tenant_config',
        'tenant_config_group',
        'tenant_log',
        'tenant_package',
        'tenant_package_rule',
        'tenant_rule_grant',
        'tenant_shop',
        'tenant_value',
        'tenant_service_log',
    ];

    private const SQL = <<<'SQL'
CREATE TABLE IF NOT EXISTS `|PREFIX|command`  (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `admin_id` int unsigned NOT NULL DEFAULT 0 COMMENT '执行管理员ID，0为历史未知',
  `type` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '类型',
  `params` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '参数',
  `command` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '命令',
  `content` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL COMMENT '返回结果',
  `executetime` bigint(16) UNSIGNED NULL DEFAULT NULL COMMENT '执行时间',
  `createtime` bigint(16) UNSIGNED NULL DEFAULT NULL COMMENT '创建时间',
  `updatetime` bigint(16) UNSIGNED NULL DEFAULT NULL COMMENT '更新时间',
  `status` enum('successed','failured') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'failured' COMMENT '状态',
  PRIMARY KEY (`id`) USING BTREE
) ENGINE = InnoDB CHARACTER SET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '在线命令表' ROW_FORMAT = DYNAMIC;

CREATE TABLE IF NOT EXISTS `|PREFIX|system_group`  (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '数据组ID',
  `name` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '数据组标识',
  `title` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '数据组名称',
  `tip` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '用途说明',
  `fields` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL COMMENT '字段定义(JSON)',
  `weigh` int(10) NOT NULL DEFAULT 0 COMMENT '排序',
  `status` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'normal' COMMENT '状态:normal/hidden',
  `createtime` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '创建时间',
  `updatetime` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '更新时间',
  PRIMARY KEY (`id`) USING BTREE,
  UNIQUE INDEX `name`(`name`) USING BTREE
) ENGINE = InnoDB CHARACTER SET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '组合数据组定义' ROW_FORMAT = Dynamic;

CREATE TABLE IF NOT EXISTS `|PREFIX|system_group_data`  (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '记录ID',
  `group_id` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '所属数据组ID',
  `value` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL COMMENT '记录值(JSON)',
  `weigh` int(10) NOT NULL DEFAULT 0 COMMENT '排序',
  `status` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'normal' COMMENT '状态:normal/hidden',
  `createtime` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '创建时间',
  `updatetime` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '更新时间',
  PRIMARY KEY (`id`) USING BTREE,
  INDEX `group_id`(`group_id`, `status`, `weigh`, `id`) USING BTREE
) ENGINE = InnoDB CHARACTER SET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '组合数据记录' ROW_FORMAT = Dynamic;

INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', 0, 'system', 'System', 'fa fa-wrench', '', '', 'System tips', 1, NULL, '', 'xtgl', 'xitongguanli', 1790243083, 1790243083, 100, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system' LIMIT 1), 0), 'system.upgrade', 'System upgrade', 'fa fa-circle-o', '', '', 'System upgrade tips', 1, 'addtabs', '', '', '', 1790148601, 1790578536, 100, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system' LIMIT 1), 0), 'system.about', 'About system', 'fa fa-circle-o', '', '', 'About system tips', 1, 'addtabs', '', 'gyxt', 'guanyuxitong', 1790243083, 1790578536, 90, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.about');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system' LIMIT 1), 0), 'system.system_group', 'System group', 'fa fa-circle-o', '', '', 'System group tips', 1, NULL, '', 'zhsj', 'zuheshuju', 1790567523, 1790578536, 50, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group' LIMIT 1), 0), 'system.system_group/index', 'View', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790567523, 1790674795, 49, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group/index');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group' LIMIT 1), 0), 'system.system_group/add', 'Add', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790567523, 1790674796, 48, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group/add');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group' LIMIT 1), 0), 'system.system_group/edit', 'Edit', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790567523, 1790674796, 47, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group/edit');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group' LIMIT 1), 0), 'system.system_group/del', 'Delete', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790567523, 1790674796, 46, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group/del');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group' LIMIT 1), 0), 'system.system_group/multi', 'Multi', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790567523, 1790674796, 45, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group/multi');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', 0, 'command', '在线命令管理', 'fa fa-terminal', '', '', '', 1, NULL, '', '', '', 1790574120, 1790574120, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'command');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'command' LIMIT 1), 0), 'command/index', '查看', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790574120, 1790574120, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'command/index');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'command' LIMIT 1), 0), 'command/add', '添加', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790574120, 1790574120, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'command/add');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'command' LIMIT 1), 0), 'command/detail', '详情', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790574120, 1790574120, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'command/detail');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'command' LIMIT 1), 0), 'command/command', '生成并执行命令', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790574121, 1790574121, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'command/command');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'command' LIMIT 1), 0), 'command/execute', '再次执行命令', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790574121, 1790574121, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'command/execute');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'command' LIMIT 1), 0), 'command/del', '删除', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790574121, 1790574121, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'command/del');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'command' LIMIT 1), 0), 'command/multi', '批量更新', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790574121, 1790574121, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'command/multi');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system' LIMIT 1), 0), 'system.system_group_data', 'System group data', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790578536, 1790578536, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group_data');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group_data' LIMIT 1), 0), 'system.system_group_data/index', 'View', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790578536, 1790578536, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group_data/index');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group_data' LIMIT 1), 0), 'system.system_group_data/add', 'Add', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790578536, 1790578536, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group_data/add');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group_data' LIMIT 1), 0), 'system.system_group_data/edit', 'Edit', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790578536, 1790578536, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group_data/edit');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group_data' LIMIT 1), 0), 'system.system_group_data/del', 'Delete', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790578536, 1790578536, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group_data/del');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group_data' LIMIT 1), 0), 'system.system_group_data/multi', 'Multi', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1790578536, 1790578536, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.system_group_data/multi');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade' LIMIT 1), 0), 'system.upgrade/index', 'View', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1794297156, 1794297156, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade/index');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade' LIMIT 1), 0), 'system.upgrade/logs', 'Upgrade log', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1794297156, 1794297156, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade/logs');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade' LIMIT 1), 0), 'system.upgrade/status', 'Upgrade status', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1794297156, 1794297156, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade/status');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade' LIMIT 1), 0), 'system.upgrade/detail', 'Detail', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1794297156, 1794297156, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade/detail');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade' LIMIT 1), 0), 'system.upgrade/backup', 'Backup', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1794297156, 1794297156, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade/backup');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade' LIMIT 1), 0), 'system.upgrade/del', 'Delete', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1794297156, 1794297156, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade/del');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade' LIMIT 1), 0), 'system.upgrade/check', 'Check version', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1794297156, 1794297156, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade/check');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade' LIMIT 1), 0), 'system.upgrade/run', 'Run upgrade', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1794297156, 1794297156, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade/run');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade' LIMIT 1), 0), 'system.upgrade/recover', 'Recover upgrade', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1794297156, 1794297156, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.upgrade/recover');
INSERT INTO `|PREFIX|auth_rule` (`type`, `pid`, `name`, `title`, `icon`, `url`, `condition`, `remark`, `ismenu`, `menutype`, `extend`, `py`, `pinyin`, `createtime`, `updatetime`, `weigh`, `status`)
SELECT 'file', COALESCE((SELECT r.id FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.about' LIMIT 1), 0), 'system.about/index', 'View', 'fa fa-circle-o', '', '', '', 0, NULL, '', '', '', 1794297156, 1794297156, 0, 'normal'
WHERE NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` r WHERE r.name = 'system.about/index');
SQL;

    private const TENANT_SQL = <<<'SQL'
CREATE TABLE IF NOT EXISTS `|PREFIX|tenant_command`  (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `admin_id` int unsigned NOT NULL DEFAULT 0 COMMENT '执行管理员ID，0为历史未知',
  `type` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '类型',
  `params` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '参数',
  `command` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '命令',
  `content` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL COMMENT '返回结果',
  `executetime` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '执行时间',
  `createtime` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '创建时间',
  `updatetime` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '更新时间',
  `status` enum('successed','failured') CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'failured' COMMENT '状态',
  PRIMARY KEY (`id`) USING BTREE
) ENGINE = InnoDB CHARACTER SET = utf8mb4 COLLATE = utf8mb4_unicode_ci COMMENT = '租户在线命令表' ROW_FORMAT = DYNAMIC;

CREATE TABLE IF NOT EXISTS `|PREFIX|tenant_service_log` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_id` int unsigned NOT NULL,
  `action` varchar(20) NOT NULL,
  `admin_id` int unsigned NOT NULL,
  `admin_name` varchar(100) NOT NULL DEFAULT '',
  `remark` varchar(255) NOT NULL DEFAULT '',
  `before_state` mediumtext NOT NULL,
  `after_state` mediumtext NOT NULL,
  `createtime` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `shop_id_id` (`shop_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='租户服务变更记录';

INSERT INTO `|PREFIX|auth_rule` (`type`,`pid`,`name`,`title`,`icon`,`condition`,`remark`,`ismenu`,`createtime`,`updatetime`,`weigh`,`status`) SELECT 'file', r.id, 'tenant.shop/detail', '租户详情', 'fa fa-circle-o', '', '', 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 0, 'normal' FROM `|PREFIX|auth_rule` r WHERE r.name='tenant.shop' AND NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` n WHERE n.name='tenant.shop/detail');
INSERT INTO `|PREFIX|auth_rule` (`type`,`pid`,`name`,`title`,`icon`,`condition`,`remark`,`ismenu`,`createtime`,`updatetime`,`weigh`,`status`) SELECT 'file', r.id, 'tenant.shop/renew', '租户续期', 'fa fa-circle-o', '', '', 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 0, 'normal' FROM `|PREFIX|auth_rule` r WHERE r.name='tenant.shop' AND NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` n WHERE n.name='tenant.shop/renew');
INSERT INTO `|PREFIX|auth_rule` (`type`,`pid`,`name`,`title`,`icon`,`condition`,`remark`,`ismenu`,`createtime`,`updatetime`,`weigh`,`status`) SELECT 'file', r.id, 'tenant.shop/package', '变更租户套餐', 'fa fa-circle-o', '', '', 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 0, 'normal' FROM `|PREFIX|auth_rule` r WHERE r.name='tenant.shop' AND NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` n WHERE n.name='tenant.shop/package');
INSERT INTO `|PREFIX|auth_rule` (`type`,`pid`,`name`,`title`,`icon`,`condition`,`remark`,`ismenu`,`createtime`,`updatetime`,`weigh`,`status`) SELECT 'file', r.id, 'tenant.shop/suspend', '停用租户服务', 'fa fa-circle-o', '', '', 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 0, 'normal' FROM `|PREFIX|auth_rule` r WHERE r.name='tenant.shop' AND NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` n WHERE n.name='tenant.shop/suspend');
INSERT INTO `|PREFIX|auth_rule` (`type`,`pid`,`name`,`title`,`icon`,`condition`,`remark`,`ismenu`,`createtime`,`updatetime`,`weigh`,`status`) SELECT 'file', r.id, 'tenant.shop/resume', '恢复租户服务', 'fa fa-circle-o', '', '', 0, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 0, 'normal' FROM `|PREFIX|auth_rule` r WHERE r.name='tenant.shop' AND NOT EXISTS (SELECT 1 FROM `|PREFIX|auth_rule` n WHERE n.name='tenant.shop/resume');
SQL;
}
