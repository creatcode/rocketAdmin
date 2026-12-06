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
            (new UserSchema())->upgrade($pdo, $prefix . 'user');
            foreach (['admin', 'user'] as $table) {
                $this->widenPassword($pdo, $prefix . $table);
            }
            foreach (preg_split('/;\R+|;$/', self::SQL, -1, PREG_SPLIT_NO_EMPTY) as $sql) {
                $pdo->exec(str_replace('|PREFIX|', $prefix, $sql));
            }
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }

    private function widenPassword(PDO $pdo, string $table): void
    {
        $column = $pdo->query("SHOW FULL COLUMNS FROM `{$table}` WHERE Field = 'password'")->fetch(PDO::FETCH_ASSOC);
        if (!$column || !preg_match('/^varchar\((\d+)\)$/D', $column['Type'], $matches)) {
            throw new RuntimeException('密码列结构与升级基线不符：' . $table);
        }
        if ((int)$matches[1] >= 255) {
            return;
        }
        $definition = 'VARCHAR(255) COLLATE ' . $column['Collation'];
        $definition .= $column['Null'] === 'YES' ? ' NULL' : ' NOT NULL';
        if ($column['Default'] !== null) {
            $definition .= ' DEFAULT ' . $pdo->quote($column['Default']);
        }
        $definition .= ' COMMENT ' . $pdo->quote($column['Comment']);
        $pdo->exec("ALTER TABLE `{$table}` MODIFY `password` " . $definition);
    }

    private const SQL = <<<'SQL'
CREATE TABLE IF NOT EXISTS `|PREFIX|command`  (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'ID',
  `type` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '类型',
  `params` varchar(1500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '参数',
  `command` varchar(1500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '命令',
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
}
