<?php

namespace app\admin\library;

use think\facade\Config;
use think\facade\Db;
use think\helper\Str;

/**
 * 租户在线命令参数校验与命令构建
 */
class TenantCommandService
{
    /** 支持的租户命令类型 */
    public const COMMAND_TYPES = ['crud', 'menu', 'min'];

    /** 固定映射的租户命令类 */
    protected const COMMAND_CLASSES = [
        'crud' => \app\admin\tenantcommand\Crud::class,
        'menu' => \app\admin\tenantcommand\Menu::class,
        'min'  => \app\admin\tenantcommand\Min::class,
    ];

    /** 禁止 CRUD 使用的平台及租户系统表与历史表 */
    protected const BLOCKED_TABLES = [
        'admin',
        'admin_log',
        'addon',
        'attachment',
        'auth_group',
        'auth_group_access',
        'auth_rule',
        'category',
        'command',
        'config',
        'ems',
        'sms',
        'system_group',
        'system_group_data',
        'tenant_command',
        'tenant',
        'tenant_auth_group',
        'tenant_auth_group_access',
        'tenant_auth_rule',
        'tenant_attachment',
        'tenant_category',
        'tenant_config',
        'tenant_config_group',
        'tenant_log',
        'tenant_package',
        'tenant_package_rule',
        'tenant_rule_grant',
        'tenant_service_log',
        'tenant_shop',
        'tenant_value',
        'user',
        'user_group',
        'user_rule',
        'user_score_log',
        'user_token',
    ];

    /** 禁止租户 CRUD 覆盖的保留控制器路径（首级目录） */
    protected const RESERVED_CONTROLLER_DIRS = ['auth', 'general', 'user', 'tenant'];

    /** 禁止租户 CRUD 覆盖的根控制器名称 */
    protected const RESERVED_CONTROLLER_NAMES = [
        'addon',
        'ajax',
        'command',
        'dashboard',
        'index',
        'tenantcategory',
    ];

    /** 禁止租户 CRUD 覆盖的既有租户模型名称 */
    protected const RESERVED_MODEL_NAMES = [
        'tenantadmin',
        'tenantadminlog',
        'tenantattachment',
        'tenantauthgroup',
        'tenantauthgroupaccess',
        'tenantauthrule',
        'tenantcategory',
        'tenantconfig',
        'tenantuser',
        'tenantusergroup',
        'tenantuserrule',
    ];

    /** CRUD 允许的后缀与扩展选项 */
    protected const CRUD_EXTEND_OPTIONS = [
        'setcheckboxsuffix',
        'enumradiosuffix',
        'imagefield',
        'filefield',
        'intdatesuffix',
        'switchsuffix',
        'citysuffix',
        'selectpagesuffix',
        'selectpagessuffix',
        'ignorefields',
        'sortfield',
        'editorsuffix',
        'headingfilterfield',
        'tagsuffix',
        'jsonsuffix',
        'fixedcolumns',
    ];

    /**
     * 校验并归一化本次提交的命令参数
     * @param array $input 请求参数
     * @return array
     */
    public static function normalizeRequest(array $input): array
    {
        if (!array_key_exists('commandtype', $input)) {
            throw new \InvalidArgumentException('缺少命令类型');
        }
        $type = $input['commandtype'];
        if (!is_string($type) || !in_array($type, self::COMMAND_TYPES, true)) {
            throw new \InvalidArgumentException('不支持的命令类型');
        }
        unset($input['commandtype'], $input['__token__']);
        return self::buildCommand($type, $input);
    }

    /**
     * 历史记录重跑前按原类型重新严格校验参数
     * @param string $type 历史命令类型
     * @param string $paramsJson 历史参数JSON
     * @return array
     */
    public static function normalizeHistory(string $type, string $paramsJson): array
    {
        if (!in_array($type, self::COMMAND_TYPES, true)) {
            throw new \InvalidArgumentException('不支持的命令类型');
        }
        try {
            $params = json_decode($paramsJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('历史命令参数格式无效');
        }
        if (!is_array($params)) {
            throw new \InvalidArgumentException('历史命令参数格式无效');
        }
        if (isset($params['commandtype']) && $params['commandtype'] !== $type) {
            throw new \InvalidArgumentException('历史命令类型与参数不一致');
        }
        unset($params['commandtype']);
        return self::buildCommand($type, $params);
    }

    /**
     * 按白名单构建命令参数与命令行
     * @param string $type 命令类型
     * @param array $params 归一化前参数
     * @return array
     */
    public static function buildCommand(string $type, array $params): array
    {
        if (!in_array($type, self::COMMAND_TYPES, true)) {
            throw new \InvalidArgumentException('不支持的命令类型');
        }
        if ($type === 'crud') {
            [$normalized, $argv] = self::buildCrud($params);
        } elseif ($type === 'menu') {
            [$normalized, $argv] = self::buildMenu($params);
        } else {
            [$normalized, $argv] = self::buildMin($params);
        }
        self::assertSafeArgv($argv);
        $command = 'php think tenant:' . $type . ($argv ? ' ' . implode(' ', $argv) : '');
        if (strlen($command) > 1500) {
            throw new \InvalidArgumentException('命令参数过长');
        }
        $storedParams = array_merge(['commandtype' => $type], $normalized);
        $encoded = self::encodeParams($storedParams);
        if (strlen($encoded) > 1500) {
            throw new \InvalidArgumentException('命令参数过长');
        }
        return [
            'type'        => $type,
            'params'      => $storedParams,
            'params_json' => $encoded,
            'argv'        => $argv,
            'command'     => $command,
        ];
    }

    /**
     * 返回固定映射的租户命令类
     * @param string $type 命令类型
     * @return string
     */
    public static function getCommandClass(string $type): string
    {
        if (!in_array($type, self::COMMAND_TYPES, true)) {
            throw new \InvalidArgumentException('不支持的命令类型');
        }
        return self::COMMAND_CLASSES[$type];
    }

    /**
     * 序列化归一化参数用于历史记录
     * @param array $params 归一化参数
     * @return string
     */
    public static function encodeParams(array $params): string
    {
        return json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * 清理命令输出中的根目录等敏感信息并限制长度
     * @param string $content 原始输出
     * @return string
     */
    public static function sanitizeOutput(string $content): string
    {
        $root = app()->getRootPath();
        if ($root !== '') {
            $content = str_replace([$root, str_replace('\\', '/', $root)], '', $content);
        }
        $content = preg_replace('/__token__[^\s&"\']*/i', '', $content);
        $content = trim($content);
        if (strlen($content) > 20000) {
            $content = substr($content, 0, 20000) . "\n...";
        }
        return $content;
    }

    /**
     * 校验并返回安全表名（可带配置前缀）
     * @param mixed $value 表名
     * @return string
     */
    public static function normalizeTableName($value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('参数 table 的值不正确');
        }
        $value = trim($value);
        if ($value === '' || strlen($value) > 64 || !preg_match('/^[A-Za-z0-9_]+$/', $value)) {
            throw new \InvalidArgumentException('参数 table 的值不正确');
        }
        $prefix = self::getPrefix();
        $base = ($prefix !== '' && stripos($value, $prefix) === 0) ? substr($value, strlen($prefix)) : $value;
        if ($base === '' || in_array(strtolower($base), self::BLOCKED_TABLES, true)) {
            throw new \InvalidArgumentException('不允许对该数据表执行租户命令');
        }
        return $value;
    }

    /**
     * 获取当前数据库连接前缀
     * @return string
     */
    public static function getPrefix(): string
    {
        $default = (string) Config::get('database.default', '');
        return (string) Config::get('database.connections.' . $default . '.prefix', '');
    }

    /**
     * 剥离当前数据库连接前缀
     * @param string $table 表名
     * @return string
     */
    protected static function stripTablePrefix(string $table): string
    {
        $prefix = self::getPrefix();
        return ($prefix !== '' && stripos($table, $prefix) === 0) ? substr($table, strlen($prefix)) : $table;
    }

    /**
     * 校验主表及关联表均具备店铺归属字段，避免生成缺少租户隔离条件的代码
     * @param string $table 主表名
     * @param array $relations 关联定义
     * @return void
     */
    protected static function assertTenantIsolation(string $table, array $relations): void
    {
        self::assertTableHasShopId($table);
        foreach ($relations as $relation) {
            self::assertTableHasShopId((string) $relation['relation']);
        }
    }

    /**
     * 校验数据表存在且包含 shop_id 字段
     * @param string $table 表名
     * @return void
     */
    protected static function assertTableHasShopId(string $table): void
    {
        $fullTable = self::getPrefix() . self::stripTablePrefix($table);
        try {
            $fields = Db::connect()->getTableFields($fullTable);
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException('数据表不存在或无法读取字段：' . $table);
        }
        if (!is_array($fields) || !$fields) {
            throw new \InvalidArgumentException('数据表不存在：' . $table);
        }
        if (!in_array('shop_id', $fields, true)) {
            throw new \InvalidArgumentException('数据表缺少租户归属字段 shop_id：' . $table);
        }
    }

    /**
     * 校验 Crud 缺省由表名派生的控制器路径未覆盖租户系统控制器
     * @param string $baseTable 去前缀表名
     * @return void
     */
    public static function assertDerivedControllerTarget(string $baseTable): void
    {
        $segments = explode('/', str_replace('_', '/', $baseTable));
        $classSegment = array_pop($segments);
        $controllerClass = Str::studly((string) $classSegment);
        $dirs = array_map(function ($part) {
            return Str::snake((string) $part);
        }, $segments);
        $controller = implode('/', array_merge($dirs, [$controllerClass]));
        if (self::isReservedControllerPath($controller)) {
            throw new \InvalidArgumentException('不允许覆盖租户系统控制器');
        }
    }

    /**
     * 校验 Crud 派生的模型目标未覆盖既有租户系统模型
     * @param string $modelPath 解析后的模型名称或路径
     * @return void
     */
    public static function assertDerivedModelTarget(string $modelPath): void
    {
        $segments = explode('/', str_replace(['.', '\\'], '/', $modelPath));
        $classSegment = array_pop($segments);
        $modelClass = Str::studly((string) $classSegment);
        if (!$segments && self::isReservedModelName($modelClass)) {
            throw new \InvalidArgumentException('不允许覆盖租户系统模型');
        }
    }

    /**
     * 构建租户 CRUD 命令参数
     * @param array $params 参数
     * @return array
     */
    protected static function buildCrud(array $params): array
    {
        $allowed = array_merge(
            ['table', 'controller', 'model', 'fields', 'force', 'local', 'delete', 'menu', 'isrelation', 'relation'],
            self::CRUD_EXTEND_OPTIONS
        );
        self::assertKnownKeys($params, $allowed);
        if (!array_key_exists('table', $params)) {
            throw new \InvalidArgumentException('缺少数据表');
        }
        $table = self::normalizeTableName($params['table']);
        $normalized = ['table' => $table];
        $argv = ['--table=' . $table];

        $baseTable = self::stripTablePrefix($table);
        $controller = null;
        if (array_key_exists('controller', $params) && $params['controller'] !== '' && $params['controller'] !== null) {
            $controller = self::normalizeControllerPath($params['controller']);
            if (self::isReservedControllerPath($controller)) {
                throw new \InvalidArgumentException('不允许覆盖租户系统控制器');
            }
            $normalized['controller'] = $controller;
            $argv[] = '--controller=' . $controller;
        }
        $model = null;
        if (array_key_exists('model', $params) && $params['model'] !== '' && $params['model'] !== null) {
            $model = self::normalizeIdentifier($params['model'], 'model');
            if (self::isReservedModelName($model)) {
                throw new \InvalidArgumentException('不允许覆盖租户系统模型');
            }
            $normalized['model'] = $model;
            $argv[] = '--model=' . $model;
        }
        if ($controller !== null) {
            if ($model === null) {
                self::assertDerivedModelTarget($controller);
            }
        } else {
            self::assertDerivedControllerTarget($baseTable);
            if ($model === null) {
                self::assertDerivedModelTarget(str_replace('_', '/', $baseTable));
            }
        }
        if (array_key_exists('fields', $params)) {
            $fields = self::normalizeIdentifierList($params['fields'], 'fields', 200);
            if ($fields) {
                $fieldString = implode(',', $fields);
                $normalized['fields'] = $fieldString;
                $argv[] = '--fields=' . $fieldString;
            }
        }
        $isRelation = 0;
        foreach (['force', 'delete', 'menu', 'isrelation'] as $flagKey) {
            if (!array_key_exists($flagKey, $params)) {
                continue;
            }
            $flag = self::normalizeFlag($params[$flagKey], $flagKey);
            if ($flagKey === 'isrelation') {
                $isRelation = $flag;
                $normalized['isrelation'] = $flag;
            } else {
                $normalized[$flagKey] = $flag;
                $argv[] = '--' . $flagKey . '=' . $flag;
            }
        }
        if (array_key_exists('local', $params)) {
            $local = self::normalizeFlag($params['local'], 'local');
            if ($local !== 1) {
                throw new \InvalidArgumentException('仅允许在租户应用内生成模型');
            }
        }
        $normalized['local'] = 1;
        $argv[] = '--local=1';
        if (array_key_exists('delete', $normalized) && $normalized['delete'] === 1
            && (!isset($normalized['force']) || $normalized['force'] !== 1)) {
            throw new \InvalidArgumentException('删除模式必须同时开启强制模式');
        }
        $relations = [];
        if (array_key_exists('relation', $params) && $params['relation'] !== [] && $params['relation'] !== '' && $params['relation'] !== null) {
            if ($isRelation !== 1) {
                throw new \InvalidArgumentException('关联参数与关联开关不一致');
            }
            $relations = self::normalizeRelations($params['relation']);
            $normalized['relation'] = $relations;
            foreach ($relations as $relation) {
                $argv[] = '--relation=' . $relation['relation'];
                $argv[] = '--relationmode=' . $relation['relationmode'];
                $argv[] = '--relationforeignkey=' . $relation['relationforeignkey'];
                $argv[] = '--relationprimarykey=' . $relation['relationprimarykey'];
                if (!empty($relation['relationfields'])) {
                    $argv[] = '--relationfields=' . implode(',', $relation['relationfields']);
                }
            }
        }
        if (array_key_exists('delete', $normalized) && $normalized['delete'] === 1) {
            // 删除生成文件不写入新代码，允许清理历史遗留的无归属表产物。
        } else {
            self::assertTenantIsolation($table, $relations);
        }
        foreach (self::CRUD_EXTEND_OPTIONS as $option) {
            if (!array_key_exists($option, $params)) {
                continue;
            }
            if ($option === 'fixedcolumns') {
                $value = $params[$option];
                if (!is_scalar($value)) {
                    throw new \InvalidArgumentException('参数 fixedcolumns 的值不正确');
                }
                $value = trim((string) $value);
                if ($value === '') {
                    continue;
                }
                if (!preg_match('/^-?\d{1,2}$/', $value)) {
                    throw new \InvalidArgumentException('参数 fixedcolumns 的值不正确');
                }
                $normalized[$option] = $value;
                $argv[] = '--fixedcolumns=' . $value;
                continue;
            }
            $single = in_array($option, ['sortfield', 'headingfilterfield'], true);
            $tokens = self::normalizeIdentifierList($params[$option], $option, $single ? 1 : 50);
            if (!$tokens) {
                continue;
            }
            $normalized[$option] = implode(',', $tokens);
            foreach ($tokens as $token) {
                $argv[] = '--' . $option . '=' . $token;
            }
        }
        return [$normalized, $argv];
    }

    /**
     * 构建租户菜单命令参数
     * @param array $params 参数
     * @return array
     */
    protected static function buildMenu(array $params): array
    {
        self::assertKnownKeys($params, ['allcontroller', 'controllerfile', 'controllerfile_text', 'delete', 'force']);
        if (array_key_exists('controllerfile_text', $params) && !is_scalar($params['controllerfile_text'])) {
            throw new \InvalidArgumentException('参数 controllerfile_text 的值不正确');
        }
        $normalized = [];
        $argv = [];
        $allcontroller = 0;
        if (array_key_exists('allcontroller', $params)) {
            $allcontroller = self::normalizeFlag($params['allcontroller'], 'allcontroller');
            $normalized['allcontroller'] = $allcontroller;
        }
        $delete = 0;
        $force = 0;
        if (array_key_exists('delete', $params)) {
            $delete = self::normalizeFlag($params['delete'], 'delete');
            $normalized['delete'] = $delete;
        }
        if (array_key_exists('force', $params)) {
            $force = self::normalizeFlag($params['force'], 'force');
            $normalized['force'] = $force;
        }
        if ($delete === 1 && $force !== 1) {
            throw new \InvalidArgumentException('删除模式必须同时开启强制模式');
        }
        if ($allcontroller === 1) {
            $argv[] = '--controller=all-controller';
        } else {
            $controllerfile = $params['controllerfile'] ?? '';
            if (!is_string($controllerfile) || trim($controllerfile) === '') {
                throw new \InvalidArgumentException('请选择控制器');
            }
            $items = array_values(array_unique(array_filter(array_map('trim', explode(',', $controllerfile)), function ($item) {
                return $item !== '';
            })));
            if (!$items || count($items) > 50) {
                throw new \InvalidArgumentException('参数 controllerfile 的值不正确');
            }
            foreach ($items as $item) {
                if (strlen($item) > 150 || !preg_match('/^[A-Za-z0-9_]+(?:\/[A-Za-z0-9_]+)*\.php$/', $item)) {
                    throw new \InvalidArgumentException('参数 controllerfile 的值不正确');
                }
                $argv[] = '--controller=' . substr($item, 0, -4);
            }
            $normalized['controllerfile'] = implode(',', $items);
        }
        if (array_key_exists('delete', $normalized)) {
            $argv[] = '--delete=' . $normalized['delete'];
        }
        if (array_key_exists('force', $normalized)) {
            $argv[] = '--force=' . $normalized['force'];
        }
        return [$normalized, $argv];
    }

    /**
     * 构建租户资源压缩命令参数
     * @param array $params 参数
     * @return array
     */
    protected static function buildMin(array $params): array
    {
        self::assertKnownKeys($params, ['module', 'resource', 'optimize']);
        $module = $params['module'] ?? null;
        if (!is_string($module) || !in_array($module, ['tenant', 'all'], true)) {
            throw new \InvalidArgumentException('压缩模块仅支持租户资源');
        }
        $resource = $params['resource'] ?? null;
        if (!is_string($resource) || !in_array($resource, ['js', 'css', 'all'], true)) {
            throw new \InvalidArgumentException('参数 resource 的值不正确');
        }
        $normalized = ['module' => $module, 'resource' => $resource];
        $argv = ['--module=' . $module, '--resource=' . $resource];
        if (array_key_exists('optimize', $params)) {
            $optimize = $params['optimize'];
            if (!is_string($optimize) || !in_array($optimize, ['', 'none', 'uglify', 'closure'], true)) {
                throw new \InvalidArgumentException('参数 optimize 的值不正确');
            }
            $normalized['optimize'] = $optimize;
            if ($optimize !== '') {
                $argv[] = '--optimize=' . $optimize;
            }
        }
        return [$normalized, $argv];
    }

    /**
     * 校验关联表参数
     * @param mixed $value 关联参数
     * @return array
     */
    protected static function normalizeRelations($value): array
    {
        if (!is_array($value) || count($value) > 10) {
            throw new \InvalidArgumentException('参数 relation 的值不正确');
        }
        $relations = [];
        foreach ($value as $relation) {
            if (!is_array($relation)) {
                throw new \InvalidArgumentException('参数 relation 的值不正确');
            }
            self::assertKnownKeys($relation, ['relation', 'relationmode', 'relationforeignkey', 'relationprimarykey', 'relationfields']);
            $table = self::normalizeTableName($relation['relation'] ?? '');
            $baseTable = self::stripTablePrefix($table);
            self::assertDerivedControllerTarget($baseTable);
            self::assertDerivedModelTarget(str_replace('_', '/', $baseTable));
            $mode = $relation['relationmode'] ?? '';
            if (!is_string($mode) || !in_array($mode, ['hasone', 'belongsto'], true)) {
                throw new \InvalidArgumentException('参数 relationmode 的值不正确');
            }
            $foreignKey = self::normalizeIdentifier($relation['relationforeignkey'] ?? '', 'relationforeignkey');
            $primaryKey = self::normalizeIdentifier($relation['relationprimarykey'] ?? '', 'relationprimarykey');
            $fields = [];
            if (array_key_exists('relationfields', $relation) && $relation['relationfields'] !== '' && $relation['relationfields'] !== null) {
                $fields = self::normalizeIdentifierList($relation['relationfields'], 'relationfields', 200);
            }
            $relations[] = [
                'relation'           => $table,
                'relationmode'       => $mode,
                'relationforeignkey' => $foreignKey,
                'relationprimarykey' => $primaryKey,
                'relationfields'     => $fields,
            ];
        }
        return $relations;
    }

    /**
     * 校验控制器相对路径，禁止目录越界
     * @param mixed $value 控制器名称
     * @return string
     */
    protected static function normalizeControllerPath($value): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('参数 controller 的值不正确');
        }
        $value = trim($value);
        if ($value === '' || strlen($value) > 150 || strpos($value, '\\') !== false || strpos($value, '.') !== false) {
            throw new \InvalidArgumentException('参数 controller 的值不正确');
        }
        $parts = explode('/', $value);
        if (count($parts) > 5) {
            throw new \InvalidArgumentException('参数 controller 的值不正确');
        }
        foreach ($parts as $part) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $part)) {
                throw new \InvalidArgumentException('参数 controller 的值不正确');
            }
        }
        return implode('/', $parts);
    }

    /**
     * 判断控制器路径是否命中租户系统保留路径
     * @param string $controller 归一化控制器路径
     * @return bool
     */
    public static function isReservedControllerPath(string $controller): bool
    {
        $controller = strtolower((string) preg_replace('/[^A-Za-z0-9_\/]/', '', $controller));
        if ($controller === '') {
            return true;
        }
        $parts = explode('/', $controller);
        if (in_array(str_replace('_', '', $parts[0]), self::RESERVED_CONTROLLER_DIRS, true)) {
            return true;
        }
        $normalized = str_replace('_', '', $controller);
        return in_array($normalized, self::RESERVED_CONTROLLER_NAMES, true);
    }

    /**
     * 判断模型名称是否命中既有租户模型
     * @param string $model 归一化模型名称
     * @return bool
     */
    public static function isReservedModelName(string $model): bool
    {
        $normalized = strtolower(str_replace('_', '', $model));
        return $normalized === '' || in_array($normalized, self::RESERVED_MODEL_NAMES, true);
    }

    /**
     * 校验单个标识符参数
     * @param mixed $value 参数值
     * @param string $key 参数名
     * @return string
     */
    protected static function normalizeIdentifier($value, string $key): string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('参数 ' . $key . ' 的值不正确');
        }
        $value = trim($value);
        if ($value === '' || strlen($value) > 64 || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $value)) {
            throw new \InvalidArgumentException('参数 ' . $key . ' 的值不正确');
        }
        return $value;
    }

    /**
     * 校验逗号或数组形式的标识符列表
     * @param mixed $value 参数值
     * @param string $key 参数名
     * @param int $maxCount 最大数量
     * @return array
     */
    protected static function normalizeIdentifierList($value, string $key, int $maxCount): array
    {
        if (is_string($value) || is_int($value)) {
            $items = explode(',', (string) $value);
        } elseif (is_array($value)) {
            $items = $value;
        } else {
            throw new \InvalidArgumentException('参数 ' . $key . ' 的值不正确');
        }
        $tokens = [];
        foreach ($items as $item) {
            if (!is_string($item) && !is_int($item)) {
                throw new \InvalidArgumentException('参数 ' . $key . ' 的值不正确');
            }
            $item = trim((string) $item);
            if ($item === '') {
                continue;
            }
            if (strlen($item) > 64 || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $item)) {
                throw new \InvalidArgumentException('参数 ' . $key . ' 的值不正确');
            }
            $tokens[] = $item;
        }
        $tokens = array_values(array_unique($tokens));
        if (count($tokens) > $maxCount) {
            throw new \InvalidArgumentException('参数 ' . $key . ' 的值不正确');
        }
        return $tokens;
    }

    /**
     * 校验布尔开关参数
     * @param mixed $value 参数值
     * @param string $key 参数名
     * @return int
     */
    protected static function normalizeFlag($value, string $key): int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_int($value) || is_string($value)) {
            if ($value === 0 || $value === '0') {
                return 0;
            }
            if ($value === 1 || $value === '1') {
                return 1;
            }
        }
        throw new \InvalidArgumentException('参数 ' . $key . ' 的值不正确');
    }

    /**
     * 拒绝未在白名单内的参数
     * @param array $params 参数
     * @param array $allowed 允许的键
     * @return void
     */
    protected static function assertKnownKeys(array $params, array $allowed): void
    {
        foreach ($params as $key => $value) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                throw new \InvalidArgumentException('参数 ' . (is_scalar($key) ? $key : '') . ' 不正确');
            }
        }
    }

    /**
     * 最终校验命令行参数只包含安全字符
     * @param array $argv 参数列表
     * @return void
     */
    protected static function assertSafeArgv(array $argv): void
    {
        foreach ($argv as $arg) {
            if (!is_string($arg) || !preg_match('/^--[a-z]+=[A-Za-z0-9_\/,\-]+$/', $arg)) {
                throw new \InvalidArgumentException('命令参数不安全');
            }
        }
    }
}
