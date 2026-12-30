<?php

namespace app\tenant\library\traits;

use Exception;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use kernel\services\excel\CsvReader;
use think\db\exception\BindParamException;
use think\db\exception\DataNotFoundException;
use think\db\exception\ModelNotFoundException;
use think\db\exception\PDOException;
use think\facade\Db;
use think\response\Json;

/**
 * 租户后台 CRUD 流程，独立实现租户归属与字段限制。
 */
trait Backend
{
    use \app\common\library\traits\RestoreRows;

    /**
     * 获取当前模型允许写入的真实表字段。
     *
     * @return array
     */
    protected function getModelAllowFields(): array
    {
        $query = $this->model->db();
        return $query->getConnection()->getTableFields($query->getTable());
    }

    /**
     * 按模型命名空间确定对应验证器类名。
     *
     * @return string
     */
    protected function getValidateClassName(): string
    {
        return str_replace("\\model\\", "\\validate\\", get_class($this->model));
    }

    /**
     * 兼容请求传入的数组或逗号分隔 ID。
     *
     * @param mixed $ids 原始 ID
     * @return array
     */
    protected function normalizeIds($ids): array
    {
        $ids = is_array($ids) ? $ids : explode(',', (string)$ids);
        return array_values(array_unique(array_filter($ids, static function ($id) {
            return $id !== '' && $id !== null;
        })));
    }

    /**
     * 排除前台提交过来的字段。
     *
     * @param array $params 待处理字段
     * @return array
     */
    protected function preExcludeFields($params)
    {
        if (is_array($this->excludeFields)) {
            foreach ($this->excludeFields as $field) {
                if (array_key_exists($field, $params)) {
                    unset($params[$field]);
                }
            }
        } elseif (array_key_exists($this->excludeFields, $params)) {
            unset($params[$this->excludeFields]);
        }
        return $params;
    }

    /**
     * 禁止编辑时更改数据所属租户。
     *
     * @param array $params 待更新字段
     * @return array
     */
    protected function preExcludeEditFields(array $params): array
    {
        if ($this->modelHasField('shop_id')) {
            unset($params['shop_id']);
        }
        return $params;
    }

    /**
     * 租户管理员的批量更新始终受字段白名单约束。
     *
     * @param array $values 待更新字段
     * @return array
     */
    protected function filterMultiFields(array $values): array
    {
        return array_intersect_key($values, array_flip(is_array($this->multiFields) ? $this->multiFields : explode(',', $this->multiFields)));
    }

    /**
     * 补齐导入数据的租户和管理员归属。
     *
     * @param array $params 当前导入行
     * @param array $fieldArr 导入字段映射
     * @return array
     */
    protected function fillImportFields(array $params, array $fieldArr): array
    {
        if (empty($params['shop_id']) && in_array('shop_id', $fieldArr, true)) {
            $params['shop_id'] = $this->auth->isLogin() ? $this->auth->getShopId() : 0;
        }
        if (empty($params['admin_id']) && in_array('admin_id', $fieldArr, true)) {
            $params['admin_id'] = $this->auth->isLogin() ? $this->auth->id : 0;
        }
        return $params;
    }

    /**
     * 以可信记录主键约束编辑参数。
     *
     * @param array $params 编辑参数
     * @param \think\Model $row 已通过权限校验的记录
     * @return array
     */
    protected function bindTrustedPrimaryKey(array $params, $row)
    {
        $pk = $this->model->getPk();
        if (is_string($pk) && $pk !== '') {
            $params[$pk] = $row[$pk];
        }
        return $params;
    }

    /**
     * 判断提交的 belongsTo 外键值是否与编辑前记录一致
     * @param mixed $value 新值
     * @param mixed $existing 原值
     * @return bool
     */
    protected function isSameBelongsToValue($value, $existing): bool
    {
        if (is_array($value) || is_object($value) || is_bool($value)) {
            return false;
        }
        if ($value === null || $existing === null) {
            return $value === $existing;
        }
        return (string) $value === (string) $existing;
    }

    /**
     * 读取指定连接的数据表原始字段定义，无法确认时拒绝
     * @param string $table 完整表名
     * @param string $connection 连接配置名
     * @return array
     */
    protected function getTenantTableSchema(string $table, string $connection = ''): array
    {
        if ($table === '' || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
            throw new \think\Exception(__('Invalid parameters'));
        }
        try {
            $db = Db::connect($connection === '' ? null : $connection);
            $driver = $db->getConfig('type');
            if ($driver === 'mysql') {
                // ORM 的 getFields 会丢弃区分表达式与字面量所需的 Extra。
                $fields = [];
                foreach ($db->query("SHOW FULL COLUMNS FROM `{$table}`") as $column) {
                    $column = array_change_key_case($column, CASE_LOWER);
                    $column['notnull'] = $column['null'] === 'NO';
                    $fields[$column['field']] = $column;
                }
            } else {
                $fields = $db->getFields($table);
            }
        } catch (\Throwable $e) {
            throw new \think\Exception(__('Invalid parameters'));
        }
        if (!is_array($fields) || !$fields) {
            throw new \think\Exception(__('Invalid parameters'));
        }
        foreach ($fields as $name => $meta) {
            $fields[$name]['driver'] = $driver;
        }
        return $fields;
    }

    /**
     * 根据字段原始类型判断 belongsTo 关联键是字符键还是数字键
     * @param mixed $type 字段类型
     * @return string string/numeric/空字符串
     */
    protected function resolveBelongsToKeyKind($type): string
    {
        if (!is_string($type)) {
            return '';
        }
        $type = strtolower(trim($type));
        if ($type === '' || preg_match('/(binary|blob)/', $type)) {
            return '';
        }
        if (preg_match('/(char|text|clob|enum|set|uuid)/', $type)) {
            return 'string';
        }
        if (preg_match('/(int|decimal|numeric|float|double|real|bool)/', $type)) {
            return 'numeric';
        }
        return '';
    }

    /**
     * 解析数据库字段默认值，仅接受可确认的字面量
     * @param array $meta 字段元数据
     * @param string $kind 关联键类型
     * @return array [是否安全, 默认值]
     */
    protected function resolveBelongsToDefault(array $meta, string $kind): array
    {
        $mysql = ($meta['driver'] ?? '') === 'mysql';
        if ($mysql && (!isset($meta['extra']) || stripos($meta['extra'], 'DEFAULT_GENERATED') !== false)) {
            return [false, null];
        }
        if (!array_key_exists('default', $meta)) {
            return [false, null];
        }
        $raw = $meta['default'];
        if ($raw === null) {
            return empty($meta['notnull']) ? [true, null] : [false, null];
        }
        if (!is_string($raw) && !is_int($raw) && !is_float($raw)) {
            return [false, null];
        }
        $raw = (string)$raw;
        $trimmed = trim($raw);
        // MySQL 返回已解码的字符默认值，SQLite 返回 SQL 字面量。
        if ($mysql && $kind === 'string') {
            return [true, $raw];
        }
        if ($trimmed === '') {
            return [true, ''];
        }
        if (strcasecmp($trimmed, 'null') === 0) {
            return empty($meta['notnull']) ? [true, null] : [false, null];
        }
        $len = strlen($trimmed);
        if ($len >= 2 && $trimmed[0] === "'" && substr($trimmed, -1) === "'") {
            $value = str_replace("''", "'", substr($trimmed, 1, -1));
            if ($kind === 'numeric' && $value !== '' && !preg_match('/^-?[0-9]+$/D', $value)) {
                return [false, null];
            }
            return [true, $value];
        }
        if ($len >= 2 && $trimmed[0] === '"' && substr($trimmed, -1) === '"') {
            $value = substr($trimmed, 1, -1);
            if ($kind === 'numeric' && $value !== '' && !preg_match('/^-?[0-9]+$/D', $value)) {
                return [false, null];
            }
            return [true, $value];
        }
        if (preg_match('/[()]/', $trimmed)
            || preg_match('/^(current_timestamp|current_date|current_time|localtime|localtimestamp|now|uuid|gen_random_uuid)\b/i', $trimmed)) {
            return [false, null];
        }
        if ($kind === 'numeric') {
            if (!preg_match('/^-?[0-9]+$/D', $trimmed)) {
                return [false, null];
            }
            return [true, $trimmed];
        }
        return [true, $raw];
    }

    /**
     * 校验 belongsTo 外键值并返回是否合法空值及规范化查询值
     * @param mixed $value 外键值
     * @param string $kind 关联键类型
     * @return array [是否合法空值, 规范化值]
     */
    protected function normalizeBelongsToValue($value, string $kind): array
    {
        if ($value === null || $value === '') {
            return [true, null];
        }
        if (is_bool($value) || is_float($value) || is_array($value) || is_object($value)) {
            throw new \think\Exception(__('Invalid parameters'));
        }
        if ($kind === 'string') {
            if (!is_string($value) && !is_int($value)) {
                throw new \think\Exception(__('Invalid parameters'));
            }
            $normalized = (string)$value;
            return $normalized === '' ? [true, null] : [false, $normalized];
        }
        if ($kind === 'numeric') {
            if (is_int($value)) {
                if ($value === 0) {
                    return [true, null];
                }
                if ($value < 0) {
                    throw new \think\Exception(__('Invalid parameters'));
                }
                return [false, (string)$value];
            }
            if (is_string($value)) {
                if ($value === '0') {
                    return [true, null];
                }
                if (!preg_match('/^[0-9]+$/D', $value)) {
                    throw new \think\Exception(__('Invalid parameters'));
                }
                return [false, $value];
            }
            throw new \think\Exception(__('Invalid parameters'));
        }
        throw new \think\Exception(__('Invalid parameters'));
    }

    /**
     * 校验 belongsTo 关联外键属于当前店铺的有效记录
     * @param array $params 待写入字段
     * @param mixed $row 编辑或导入编辑时的原记录
     * @return void
     */
    protected function validateBelongsToRelations(array $params, $row = null): void
    {
        $rules = $this->tenantBelongsToRules ?? [];
        if (!is_array($rules) || !$rules) {
            return;
        }
        $connection = '';
        $mainTable = '';
        foreach ($rules as $field => $rule) {
            if (!is_string($field) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $field)) {
                throw new \think\Exception(__('Invalid parameters'));
            }
            $hasField = array_key_exists($field, $params);
            if (!$hasField && $row !== null) {
                continue;
            }
            if ($hasField && $row !== null && $this->isSameBelongsToValue($params[$field], $row[$field] ?? null)) {
                continue;
            }
            if (!is_array($rule)) {
                throw new \think\Exception(__('Invalid parameters'));
            }
            $table = trim((string) ($rule['table'] ?? ''));
            $primaryKey = trim((string) ($rule['primaryKey'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9_]+$/', $table)
                || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $primaryKey)) {
                throw new \think\Exception(__('Invalid parameters'));
            }
            if ($mainTable === '') {
                try {
                    $connection = $this->getModelConnectionName();
                    $mainTable = $this->getModelTableName();
                } catch (\Throwable $e) {
                    throw new \think\Exception(__('You have no permission'));
                }
                if ($mainTable === '') {
                    throw new \think\Exception(__('You have no permission'));
                }
            }
            $mainFields = $this->getTenantTableSchema($mainTable, $connection);
            if (!isset($mainFields[$field]) || !is_array($mainFields[$field])) {
                throw new \think\Exception(__('Invalid parameters'));
            }
            $mainMeta = $mainFields[$field];
            $relationFields = $this->getTenantTableSchema($table, $connection);
            if (!isset($relationFields[$primaryKey]) || !is_array($relationFields[$primaryKey])) {
                throw new \think\Exception(__('Invalid parameters'));
            }
            $mainKind = $this->resolveBelongsToKeyKind($mainMeta['type'] ?? '');
            $relationKind = $this->resolveBelongsToKeyKind($relationFields[$primaryKey]['type'] ?? '');
            if ($mainKind === '' || $relationKind === '') {
                throw new \think\Exception(__('Invalid parameters'));
            }
            // 任一关联键为字符类型时按字符键校验，避免字符 '0' 被当作空值。
            $kind = ($mainKind === 'string' || $relationKind === 'string') ? 'string' : 'numeric';
            if ($hasField) {
                $value = $params[$field];
                if ($value === null || $value === '') {
                    continue;
                }
                list($isEmpty, $normalized) = $this->normalizeBelongsToValue($value, $kind);
            } else {
                list($safeDefault, $value) = $this->resolveBelongsToDefault($mainMeta, $kind);
                if (!$safeDefault) {
                    throw new \think\Exception(__('You have no permission'));
                }
                if ($value === null || $value === '') {
                    continue;
                }
                list($isEmpty, $normalized) = $this->normalizeBelongsToValue($value, $kind);
            }
            if ($isEmpty) {
                continue;
            }
            $shopId = ($this->auth && $this->auth->isLogin()) ? (int) $this->auth->getShopId() : 0;
            if ($shopId <= 0) {
                throw new \think\Exception(__('You have no permission'));
            }
            try {
                $exists = Db::connect($connection === '' ? null : $connection)
                    ->table($table)
                    ->where($primaryKey, $normalized)
                    ->where('shop_id', $shopId)
                    ->count();
            } catch (\Throwable $e) {
                throw new \think\Exception(__('You have no permission'));
            }
            if ($exists <= 0) {
                throw new \think\Exception(__('You have no permission'));
            }
        }
    }

    /**
     * 验证新增或编辑数据，失败时抛出异常交由事务回滚。
     *
     * @param array $params 待写入数据
     * @param string $scene 验证场景
     * @param \think\Model|null $row 导入编辑时已锁定的原记录
     * @return void
     */
    protected function validateModel(array $params, string $scene, ?\think\Model $row = null): void
    {
        if (!$this->modelValidate) {
            return;
        }
        $name = $this->getValidateClassName();
        $validate = is_bool($this->modelValidate) ? ($this->modelSceneValidate ? $name . '.' . $scene : $name) : $this->modelValidate;
        $validator = validate($validate);
        $connection = $this->model->getOption('connection');
        if ($connection) {
            // 保留当前事务的连接，仅调整本次校验的默认连接。
            $db = clone app()->db;
            $config = clone app()->config;
            $config->set(['default' => $connection], 'database');
            $db->setConfig($config);
            $validator->setDb($db);
        }

        if ($row !== null) {
            // 先应用验证场景，再限定为导入中实际修改的字段。
            $restrictFields = function (array $fields): bool {
                if ($this->currentScene) {
                    $this->getScene($this->currentScene);
                    $this->scene('');
                }
                if ($this->only) {
                    $fields = array_values(array_filter($fields, function ($field) {
                        return in_array($field, $this->only, true) || array_key_exists($field, $this->only);
                    }));
                }
                $this->only($fields);
                return $fields !== [];
            };
            if (!$restrictFields->call($validator, array_keys($params))) {
                return;
            }
            $params += $row->getData();
        }

        $validator->failException(true)->check($params);
    }

    /**
     * 事务包装器：统一事务与异常处理。
     *
     * @param callable $callback 业务逻辑
     * @param string $failMsg 失败提示
     * @return mixed
     */
    private function runInTransaction(callable $callback, string $failMsg = '')
    {
        $connection = $this->model->db()->getConnection();
        $connection->startTrans();
        try {
            $result = $callback();
            $connection->commit();
            return $result;
        } catch (\Throwable $e) {
            $connection->rollback();
            $this->error($failMsg ?: $e->getMessage());
        }
    }

    /**
     * 查看
     *
     * @return string|Json
     * @throws \think\Exception
     */
    public function index()
    {
        // 设置过滤方法
        $this->request->filter(['strip_tags', 'trim']);
        if (false === $this->request->isAjax()) {
            return $this->view->fetch();
        }
        // 如果发送的来源是 Selectpage，则转发到 Selectpage
        if ($this->request->request('keyField')) {
            return $this->selectpage();
        }
        [$where, $sort, $order, $offset, $limit, $page] = $this->buildparams();
        $list = $this->model
            ->where($where)
            ->order($sort, $order)
            ->paginate(['list_rows' => $limit, 'page' => $page]);
        $result = ['total' => $list->total(), 'rows' => $list->items()];
        return json($result);
    }

    /**
     * 回收站
     *
     * @return string|Json
     * @throws \think\Exception
     */
    public function recyclebin()
    {
        // 设置过滤方法
        $this->request->filter(['strip_tags', 'trim']);
        if (false === $this->request->isAjax()) {
            return $this->view->fetch();
        }
        [$where, $sort, $order, $offset, $limit, $page] = $this->buildparams();
        $list = $this->model
            ->onlyTrashed()
            ->where($where)
            ->order($sort, $order)
            ->paginate(['list_rows' => $limit, 'page' => $page]);
        $result = ['total' => $list->total(), 'rows' => $list->items()];
        return json($result);
    }

    /**
     * 添加
     *
     * @return string
     * @throws \think\Exception
     */
    public function add()
    {
        if (false === $this->request->isPost()) {
            return $this->view->fetch();
        }
        $params = $this->request->post('row/a');
        if (empty($params)) {
            $this->error(__('Parameter %s can not be empty', ''));
        }
        $params = $this->preExcludeFields($params);
        $params = $this->fillDataLimitFields($params);

        $this->runInTransaction(function () use ($params) {
            $this->validateModel($params, 'add');
            $this->validateBelongsToRelations($params);
            $result = $this->model->save($params);
            if ($result === false) {
                throw new \think\Exception(__('No rows were inserted'));
            }
            return $result;
        });

        $this->success();
    }

    /**
     * 编辑
     *
     * @param mixed $ids 记录主键
     * @return string
     * @throws \think\Exception
     */
    public function edit($ids = null)
    {
        $row = $this->model->where($this->getDataLimitWhere())->find($ids);
        if (!$row) {
            $this->error(__('No Results were found'));
        }
        if (false === $this->request->isPost()) {
            $this->view->assign('row', $row);
            return $this->view->fetch();
        }
        $params = $this->request->post('row/a');
        if (empty($params)) {
            $this->error(__('Parameter %s can not be empty', ''));
        }
        $params = $this->preExcludeFields($params);
        $params = $this->preExcludeEditFields($params);
        $params = $this->bindTrustedPrimaryKey($params, $row);

        $this->runInTransaction(function () use ($row, $params) {
            $this->validateModel($params, 'edit');
            $this->validateBelongsToRelations($params, $row);
            $result = $row->save($params);
            if (false === $result) {
                throw new \think\Exception(__('No rows were updated'));
            }
            return $result;
        });

        $this->success();
    }

    /**
     * 删除
     *
     * @param mixed $ids 记录主键
     * @return void
     * @throws DataNotFoundException
     * @throws ModelNotFoundException
     */
    public function del($ids = null)
    {
        if (false === $this->request->isPost()) {
            $this->error(__("Invalid parameters"));
        }
        $ids = $ids ?: $this->request->post("ids");
        $ids = $this->normalizeIds($ids);
        if (empty($ids)) {
            $this->error(__('Parameter %s can not be empty', 'ids'));
        }
        $pk = $this->model->getPk();
        $where = $this->getDataLimitWhere();
        $where[] = [$pk, 'in', $ids];

        $count = $this->runInTransaction(function () use ($where) {
            $count = 0;
            $list = $this->model->where($where)->select();
            foreach ($list as $item) {
                if ($item->delete()) {
                    $count++;
                }
            }
            return $count;
        });

        if ($count > 0) {
            $this->success();
        }
        $this->error(__('No rows were deleted'));
    }

    /**
     * 获取真实删除主键的查询约束：整型上下界与ORM绑定方式。
     * 无法确认主键字段类型或安全绑定方式时返回 null，由调用方整批拒绝。
     */
    private function getDestroyIdInfo($pkName)
    {
        if ($pkName === '') {
            return null;
        }
        try {
            $query = $this->model->db();
            $fields = $query->getFields();
        } catch (\Throwable $e) {
            return null;
        }
        if (!isset($fields[$pkName]) || !is_array($fields[$pkName])) {
            return null;
        }
        $rawType = strtolower(trim((string)($fields[$pkName]['type'] ?? '')));
        if ($rawType === '') {
            return null;
        }
        try {
            $bindType = $query->getFieldBindType($pkName);
        } catch (\Throwable $e) {
            return null;
        }
        if ($bindType !== \PDO::PARAM_STR && $bindType !== \PDO::PARAM_INT) {
            return null;
        }
        $base = null;
        if (preg_match('/^(bigserial|bigint|tinyint|smallint|mediumint|serial|integer|int|bit)\b/i', $rawType, $match)) {
            $base = strtolower($match[1]);
        }
        if ($base === null) {
            if ($bindType !== \PDO::PARAM_STR) {
                return null;
            }
            return ['min' => null, 'max' => null, 'signed' => true, 'stringBind' => false];
        }
        $unsigned = strpos($rawType, 'unsigned') !== false;
        $min = '0';
        $max = (string)PHP_INT_MAX;
        $signed = false;
        switch ($base) {
            case 'bigserial':
                $max = '18446744073709551615';
                break;
            case 'bigint':
                if ($unsigned) {
                    $max = '18446744073709551615';
                } else {
                    $min = '-9223372036854775808';
                    $max = '9223372036854775807';
                    $signed = true;
                }
                break;
            case 'serial':
                $max = '4294967295';
                break;
            case 'integer':
                // SQLite 的 INTEGER 为64位整数，MySQL 的 INTEGER 别名由 SHOW 返回为 int
                if ($unsigned) {
                    $max = '4294967295';
                } else {
                    $min = '-9223372036854775808';
                    $max = '9223372036854775807';
                    $signed = true;
                }
                break;
            case 'int':
                if ($unsigned) {
                    $max = '4294967295';
                } else {
                    $min = '-2147483648';
                    $max = '2147483647';
                    $signed = true;
                }
                break;
            case 'mediumint':
                if ($unsigned) {
                    $max = '16777215';
                } else {
                    $min = '-8388608';
                    $max = '8388607';
                    $signed = true;
                }
                break;
            case 'smallint':
                if ($unsigned) {
                    $max = '65535';
                } else {
                    $min = '-32768';
                    $max = '32767';
                    $signed = true;
                }
                break;
            case 'tinyint':
                if ($unsigned) {
                    $max = '255';
                } else {
                    $min = '-128';
                    $max = '127';
                    $signed = true;
                }
                break;
            case 'bit':
                $max = (string)PHP_INT_MAX;
                break;
        }
        if ($bindType === \PDO::PARAM_INT) {
            if ($this->exceedsDecimalString($max, (string)PHP_INT_MAX)) {
                // 非字符串绑定时 ORM 可能将超范围值截断为 PHP_INT_MAX，不得放行
                $max = (string)PHP_INT_MAX;
            }
            if ($signed && $this->exceedsDecimalString(substr($min, 1), ltrim((string)PHP_INT_MIN, '-'))) {
                // 非字符串绑定时下界同样不得超出当前 PHP 整数范围
                $min = (string)PHP_INT_MIN;
            }
        }
        return ['min' => $min, 'max' => $max, 'signed' => $signed, 'stringBind' => $bindType === \PDO::PARAM_STR];
    }

    /**
     * 比较非负十进制字符串是否超过上界，避免浮点或整数转换溢出。
     */
    private function exceedsDecimalString($value, $max)
    {
        $length = strlen($value);
        $maxLength = strlen($max);
        if ($length !== $maxLength) {
            return $length > $maxLength;
        }
        return strcmp($value, $max) > 0;
    }

    /**
     * 校验并规范化真实删除的主键列表，非法或嵌套输入整批拒绝。
     */
    private function normalizeDestroyIds($ids, $pk): array
    {
        if (is_array($ids)) {
            $raw = array_values($ids);
        } elseif (is_int($ids) || is_string($ids)) {
            $raw = explode(',', (string)$ids);
        } else {
            $this->error(__('Invalid parameters'));
            return [];
        }

        $list = [];
        foreach ($raw as $id) {
            if (is_array($id) || is_object($id) || is_resource($id)) {
                $this->error(__('Invalid parameters'));
                return [];
            }
            if ($id === '' || $id === null) {
                continue;
            }
            if (is_bool($id) || is_float($id)) {
                $this->error(__('Invalid parameters'));
                return [];
            }
            $id = (string)$id;
            if (trim($id) === '') {
                $this->error(__('Invalid parameters'));
                return [];
            }
            $list[] = $id;
        }

        if (empty($list)) {
            $this->error(__('Parameter %s can not be empty', 'ids'));
            return [];
        }

        // 入口只接收单列 ID，按复合主键首列查询会扩大永久删除范围。
        if (is_array($pk) && count($pk) !== 1) {
            $this->error(__('Invalid parameters'));
            return [];
        }
        $pkName = is_array($pk) ? (string)reset($pk) : (string)$pk;
        $idInfo = $this->getDestroyIdInfo($pkName);
        if ($idInfo === null) {
            $this->error(__('Invalid parameters'));
            return [];
        }
        $minId = $idInfo['min'] ?? '0';
        $maxId = $idInfo['max'];
        if ($maxId !== null) {
            foreach ($list as $id) {
                // 整型主键仅接受规范十进制整数，负数仅限有符号类型，上下界按真实字段类型精确比较
                if (!preg_match('/^-?[1-9]\d*\z/D', $id)) {
                    $this->error(__('Invalid parameters'));
                    return [];
                }
                if ($id[0] === '-') {
                    if (empty($idInfo['signed'])) {
                        $this->error(__('Invalid parameters'));
                        return [];
                    }
                    if ($this->exceedsDecimalString(substr($id, 1), ltrim((string)$minId, '-'))) {
                        $this->error(__('Invalid parameters'));
                        return [];
                    }
                } elseif ($this->exceedsDecimalString($id, $maxId)) {
                    $this->error(__('Invalid parameters'));
                    return [];
                }
            }
        }

        return [
            'pkName'     => $pkName,
            'ids'        => array_values(array_unique($list)),
            'stringBind' => $idInfo['stringBind'],
        ];
    }

    /**
     * 真实删除
     *
     * @param mixed $ids 记录主键
     * @return void
     */
    public function destroy($ids = null)
    {
        if (false === $this->request->isPost()) {
            $this->error(__("Invalid parameters"));
        }
        if ($ids === null) {
            $ids = $this->request->post('ids');
        }
        $pk = $this->model->getPk();
        $normalized = $this->normalizeDestroyIds($ids, $pk);
        $ids = $normalized['ids'];
        $where = $this->getDataLimitWhere();

        $count = $this->runInTransaction(function () use ($where, $pk, $normalized, $ids) {
            $count = 0;
            $query = $this->model->onlyTrashed();
            if (!empty($where)) {
                $query->where($where);
            }
            if ($normalized['stringBind']) {
                // 整型主键强制字符串绑定，避免高位 BIGINT UNSIGNED 被 PDO 截断为 PHP_INT_MAX
                $query->whereFieldRaw('`' . str_replace('`', '``', $normalized['pkName']) . '`', 'IN', $ids);
            } else {
                $query->where($pk, 'in', $ids);
            }
            $list = $query->select();
            foreach ($list as $item) {
                if (!$item->force()->delete()) {
                    throw new \think\Exception(__('Operation failed'));
                }
                $count++;
            }
            return $count;
        });

        if ($count) {
            $this->success();
        }
        $this->error(__('No rows were deleted'));
    }

    /**
     * 还原
     *
     * @param mixed $ids 记录主键
     * @return void
     */
    public function restore($ids = null)
    {
        $this->restoreRecycleRows($ids, true);
    }

    /**
     * 批量更新
     *
     * @param mixed $ids 记录主键
     * @return void
     */
    public function multi($ids = null)
    {
        if (false === $this->request->isPost()) {
            $this->error(__('Invalid parameters'));
        }
        $ids = $ids ?: $this->request->post('ids');
        $ids = $this->normalizeIds($ids);
        if (empty($ids)) {
            $this->error(__('Parameter %s can not be empty', 'ids'));
        }

        if (false === $this->request->has('params')) {
            $this->error(__('No rows were updated'));
        }
        parse_str($this->request->post('params'), $values);
        $values = $this->filterMultiFields($values);
        if (empty($values)) {
            $this->error(__('You have no permission'));
        }
        $pk = $this->model->getPk();
        $where = $this->getDataLimitWhere();
        $where[] = [$pk, 'in', $ids];

        $count = $this->runInTransaction(function () use ($where, $values) {
            $count = 0;
            $list = $this->model->where($where)->select();
            foreach ($list as $item) {
                $this->validateBelongsToRelations($values, $item);
                if ($item->save($values)) {
                    $count++;
                }
            }
            return $count;
        });

        if ($count > 0) {
            $this->success();
        }
        $this->error(__('No rows were updated'));
    }

    /**
     * 仅接受整数或十进制数字字符串，避免表格布尔值和浮点数参与权限比较。
     *
     * @param mixed $value 待校验值
     * @param array $allowed 允许的 ID 字符串集合
     * @return bool
     */
    protected function importIdAllowed($value, array $allowed): bool
    {
        return (is_int($value) || is_string($value))
            && preg_match('/^[0-9]+$/D', (string) $value)
            && in_array((string) $value, $allowed, true);
    }

    /**
     * 导入
     *
     * @return void
     * @throws PDOException
     * @throws BindParamException
     */
    protected function import()
    {
        // 导入仅接受 POST，避免 GET 触发文件读取与解析
        if (!$this->request->isPost()) {
            $this->error(__('Invalid parameters'));
        }
        $file = $this->request->post('file');
        if (!is_string($file) || $file === '') {
            $this->error(__('Parameter %s can not be empty', 'file'));
        }
        // 禁止目录穿越及非法字符
        if (strpos($file, '..') !== false || strpos($file, "\0") !== false || preg_match('/[<>:"|?*\\\\]/', $file)) {
            $this->error(__('No results were found'));
        }
        // 文件必须位于 public 目录内（realpath 边界含目录分隔符，拒绝穿越）
        $publicPath = realpath(public_path());
        $publicPath = $publicPath ? rtrim($publicPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : false;
        $filePath = realpath(public_path() . ltrim((string)$file, '/\\'));
        if (!$publicPath || !$filePath || strpos($filePath, $publicPath) !== 0 || !is_file($filePath)) {
            $this->error(__('No results were found'));
        }
        // 附件归属校验：租户只能使用本店铺附件表中的记录
        $attachmentUrl = '/' . ltrim((string)$file, '/\\');
        $attachment = \app\tenant\model\TenantAttachment::where('url', $attachmentUrl)->find();
        if (!$attachment) {
            $this->error(__('No results were found'));
        }
        if (realpath(public_path() . ltrim((string)$attachment['url'], '/\\')) !== $filePath) {
            $this->error(__('No results were found'));
        }
        // 归属判定独立于目标表的 dataLimit 开关：非超级管理员只能导入本人或被管理子管理员上传的附件
        if (!$this->auth->isSuperAdmin()) {
            $adminIds = $this->dataLimit == 'auth' ? $this->auth->getChildrenAdminIds(true) : [$this->auth->id];
            if (!$this->importIdAllowed($attachment['admin_id'], array_map('strval', $adminIds))) {
                $this->error(__('You have no permission'));
            }
        }
        // 实例化reader
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'xls', 'xlsx'])) {
            $this->error(__('Unknown data format'));
        }

        // 导入文件首行类型,默认是注释,如果需要使用字段名称请使用name
        $importHeadType = !empty($this->importHeadType) ? $this->importHeadType : 'comment';

        $query = $this->model->db();
        $connection = $query->getConnection();
        $table = $query->getTable();
        $database = $connection->getConfig('database');
        $fieldArr = [];
        try {
            $list = $connection->query("SELECT COLUMN_NAME,COLUMN_COMMENT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ? AND TABLE_SCHEMA = ?", [$table, $database]);
            foreach ($list as $v) {
                if ($importHeadType == 'comment') {
                    $comment = explode(':', $v['COLUMN_COMMENT'])[0];
                    $fieldArr[$comment] = $v['COLUMN_NAME'];
                } else {
                    $fieldArr[$v['COLUMN_NAME']] = $v['COLUMN_NAME'];
                }
            }
        } catch (Exception $e) {
            $this->error($e->getMessage());
        }

        // 加载文件
        $insert = [];
        try {
            $reader = $ext === 'csv' ? new CsvReader() : \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($filePath);
            if ($reader instanceof CsvReader) {
                $encoding = mb_detect_encoding(file_get_contents($filePath), ['UTF-8', 'GBK', 'ISO-8859-1', 'BIG5']);
                $reader->setEscapeCharacter('')->setInputEncoding(CsvReader::guessEncoding($filePath, $encoding));
            }
            $spreadsheet = $reader->load($filePath);

            $sheet = $spreadsheet->getActiveSheet();
            $highestRow = $sheet->getHighestRow();
            $highestColumn = $sheet->getHighestColumn();
            $highestColumnIndex = Coordinate::columnIndexFromString($highestColumn);

            // 读取表头
            // 旧式反斜杠转义可能导致拆列，禁止静默丢弃超出表头的值。
            if ($ext === 'csv' && $sheet->getHighestDataColumn() !== $sheet->getHighestDataColumn(1)) {
                throw new \think\Exception(__('Unknown data format'));
            }
            $columnMap = [];
            $mappedFields = [];
            for ($col = 1; $col <= $highestColumnIndex; $col++) {
                $columnLetter = Coordinate::stringFromColumnIndex($col);
                $field = $sheet->getCell($columnLetter . '1')->getValue();
                if ($field === null || $field === '' || !isset($fieldArr[$field])) {
                    continue;
                }
                $target = $fieldArr[$field];
                // 映射前拒绝重复有效列指向同一字段，避免静默覆盖。
                if (isset($mappedFields[$target])) {
                    throw new \think\Exception(__('Unknown data format'));
                }
                $mappedFields[$target] = true;
                $columnMap[$col] = $target;
            }

            // 读取数据行
            for ($row = 2; $row <= $highestRow; $row++) {
                $rowData = [];
                foreach ($columnMap as $col => $field) {
                    $cell = Coordinate::stringFromColumnIndex($col) . $row;
                    $rowData[$field] = $sheet->getCell($cell)->getValue() ?? '';
                }
                if ($rowData) {
                    $insert[] = $rowData;
                }
            }
            unset($spreadsheet, $sheet);
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());
        }

        if (!$insert) {
            $this->error(__('No rows were updated'));
        }

        try {
            $connection->transaction(function () use ($insert, $fieldArr) {
                $pk = $this->model->getPk();
                $modelClass = get_class($this->model);
                $scopeField = $this->getDataLimitFieldName();
                $adminIds = $this->getDataLimitAdminIds($scopeField);
                $limits = is_array($adminIds) ? [$scopeField => array_map('strval', $adminIds)] : [];
                $where = $this->getDataLimitWhere();
                if ($this->modelHasField('shop_id')) {
                    $limits['shop_id'] = [(string)$this->auth->getShopId()];
                }
                foreach ($insert as $params) {
                    // 自动填充或剔除字段前，先校验表格显式指定的归属。
                    foreach ($limits as $field => $allowed) {
                        $value = $params[$field] ?? '';
                        if ($value !== '' && !$this->importIdAllowed($value, $allowed)) {
                            throw new \think\Exception(__('You have no permission'));
                        }
                    }
                    if (isset($params[$pk]) && !is_int($params[$pk]) && !is_string($params[$pk])) {
                        throw new \think\Exception(__('You have no permission'));
                    }
                    $params = $this->preExcludeFields($params);
                    if (!empty($params[$pk])) {
                        if (!$this->auth->check($this->request->controllerPath . '/edit')) {
                            throw new \think\Exception(__('You have no permission'));
                        }
                        $row = $this->model->where($where)->where($pk, $params[$pk])->lock(true)->find();
                        if (!$row) {
                            throw new \think\Exception(__('You have no permission'));
                        }
                        $params = $this->preExcludeEditFields($params);
                        if ($this->dataLimit) {
                            unset($params[$scopeField]);
                        }
                        $this->validateModel($this->bindTrustedPrimaryKey($params, $row), 'edit', $row);
                        $this->validateBelongsToRelations($params, $row);
                        unset($params[$pk]);
                    } else {
                        unset($params[$pk]);
                        $params = $this->fillImportFields($params, $fieldArr);
                        $params = $this->fillDataLimitFields($params);
                        foreach ($limits as $field => $allowed) {
                            if (!$this->importIdAllowed($params[$field] ?? null, $allowed)) {
                                throw new \think\Exception(__('You have no permission'));
                            }
                        }
                        $this->validateModel($params, 'add');
                        $this->validateBelongsToRelations($params);
                        $row = new $modelClass();
                    }
                    if ($row->save($params) === false) {
                        throw new \think\Exception(__('Operation failed'));
                    }
                }
            });
        } catch (PDOException $exception) {
            $msg = $exception->getMessage();
            if (preg_match("/.+Integrity constraint violation: 1062 Duplicate entry '(.+)' for key '(.+)'/is", $msg, $matches)) {
                $msg = "导入失败，包含【{$matches[1]}】的记录已存在";
            }
            $this->error($msg);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }

        $this->success();
    }
}
