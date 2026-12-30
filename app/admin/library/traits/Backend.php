<?php

namespace app\admin\library\traits;

use Exception;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use kernel\services\excel\CsvReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Writer\Csv;
use think\db\exception\BindParamException;
use think\db\exception\DataNotFoundException;
use think\db\exception\ModelNotFoundException;
use think\db\exception\PDOException;
use think\exception\ValidateException;
use think\facade\Config;
use think\facade\Db;
use think\response\Json;

trait Backend
{
    use \app\common\library\traits\RestoreRows;

    /** 获取当前模型允许写入的真实表字段。 */
    protected function getModelAllowFields(): array
    {
        $query = $this->model->db();
        return $query->getConnection()->getTableFields($query->getTable());
    }

    /** 按模型命名空间确定对应验证器类名。 */
    protected function getValidateClassName(): string
    {
        return str_replace("\\model\\", "\\validate\\", get_class($this->model));
    }

    /** 兼容数组或逗号分隔的 ID 列表并去重。 */
    protected function normalizeIds($ids): array
    {
        $ids = is_array($ids) ? $ids : explode(',', (string)$ids);
        return array_values(array_unique(array_filter($ids, static function ($id) {
            return $id !== '' && $id !== null;
        })));
    }

    /** 编辑前处理允许更新的字段，租户入口可排除归属字段。 */
    protected function preExcludeEditFields(array $params): array
    {
        return $params;
    }

    /** 按管理员权限过滤批量更新字段，租户入口可覆写。 */
    protected function filterMultiFields(array $values): array
    {
        return $this->auth->isSuperAdmin() ? $values : array_intersect_key($values, array_flip(is_array($this->multiFields) ? $this->multiFields : explode(',', $this->multiFields)));
    }

    /** 导入前补齐管理员归属，租户入口可同时补齐店铺归属。 */
    protected function fillImportFields(array $params, array $fieldArr): array
    {
        if (empty($params['admin_id']) && in_array('admin_id', $fieldArr, true)) {
            $params['admin_id'] = $this->auth->isLogin() ? $this->auth->id : 0;
        }
        return $params;
    }

    /**
     * 排序使用当前控制器模型，禁止客户端切换数据表或绕过数据范围。
     */
    public function weigh()
    {
        if (!$this->request->isPost() || !$this->model) {
            $this->error(__('Invalid parameters'));
        }
        if (!$this->auth->check($this->request->controllerPath . '/edit')) {
            $this->error(__('You have no permission'));
        }
        $ids = $this->request->post('ids', '');
        $changeid = $this->request->post('changeid', '');
        $pid = $this->request->post('pid', '');
        if (!is_string($ids) || !preg_match('/^\d+(?:,\d+)*$/D', $ids)
            || !is_scalar($changeid) || !preg_match('/^\d+$/D', (string)$changeid)
            || !is_scalar($pid) || ($pid !== '' && !preg_match('/^\d+(?:,\d+)*$/D', (string)$pid))) {
            $this->error(__('Invalid parameters'));
        }
        $ids = array_values(array_unique(array_map(static fn($id) => ltrim($id, '0'), explode(',', $ids))));
        $changeid = ltrim((string)$changeid, '0');
        if (in_array('', $ids, true) || !in_array($changeid, $ids, true)) {
            $this->error(__('Invalid parameters'));
        }
        $order = strtolower($this->request->post('orderway', '')) === 'asc' ? 'ASC' : 'DESC';
        $pk = $this->model->getPk();
        $limitConditions = $this->getDataLimitWhere();
        try {
            $this->model->db()->getConnection()->transaction(function () use ($ids, $pid, $order, $pk, $limitConditions) {
                $query = $this->model->whereIn($pk, $ids);
                foreach ($limitConditions as $condition) {
                    $query->where($condition[0], $condition[1], $condition[2]);
                }
                if ($pid !== '') {
                    $query->whereIn('pid', explode(',', (string)$pid));
                }
                $rows = $query->order('weigh', $order)->lock(true)->select();
                if (count($rows) !== count($ids)) {
                    throw new \think\Exception(__('You have no permission'));
                }
                $weights = [];
                foreach ($rows as $row) {
                    $weights[] = $row['weigh'];
                }
                foreach ($ids as $index => $id) {
                    if ($this->model->where($pk, $id)->update(['weigh' => $weights[$index]]) === false) {
                        throw new \think\Exception(__('Operation failed'));
                    }
                }
            });
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
        }
        $this->success();
    }

    /**
     * 排除前台提交过来的字段
     * @param array $params
     * @return array
     */
    protected function preExcludeFields($params)
    {
        if (is_array($this->excludeFields)) {
            foreach ($this->excludeFields as $field) {
                unset($params[$field]);
            }
        } elseif (array_key_exists($this->excludeFields, $params)) {
            unset($params[$this->excludeFields]);
        }
        return $params;
    }

    /**
     * 以可信记录主键约束编辑参数
     * 客户端提交的主键不能改变更新目标或改写主键；主键以已通过权限校验的记录为准，
     * 同时保证唯一性验证（unique 规则）能正确排除当前记录
     * @param array  $params 编辑参数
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

    protected function validateModel(array $params, string $scene, ?\think\Model $row = null): void
    {
        if (!$this->modelValidate) {
            return;
        }
        $name = $this->getValidateClassName();
        $validate = is_bool($this->modelValidate) ? ($this->modelSceneValidate ? $name . '.' . $scene : $name) : $this->modelValidate;
        $validator = validate($validate);
        $connection = $this->model->getConnection();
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
                    $fields = array_intersect($fields, $this->only);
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
     * 事务包装器：统一事务+异常处理
     * @param callable $callback 业务逻辑
     * @param string   $failMsg  失败时的提示信息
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
        //设置过滤方法
        $this->request->filter(['strip_tags', 'trim']);
        if (false === $this->request->isAjax()) {
            return $this->view->fetch();
        }
        //如果发送的来源是 Selectpage，则转发到 Selectpage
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
        //设置过滤方法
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
     * @param $ids
     * @return string
     * @throws DbException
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
     * @param $ids
     * @return void
     * @throws DbException
     * @throws DataNotFoundException
     * @throws ModelNotFoundException
     */
    public function del($ids = null)
    {
        if (false === $this->request->isPost()) {
            $this->error(__("Invalid parameters"));
        }
        $ids = $ids ?: $this->request->post("ids");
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
     * @param $ids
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
     * @param $ids
     * @return void
     */
    public function restore($ids = null)
    {
        $this->restoreRecycleRows($ids, false);
    }

    /**
     * 批量更新
     *
     * @param $ids
     * @return void
     */
    public function multi($ids = null)
    {
        if (false === $this->request->isPost()) {
            $this->error(__('Invalid parameters'));
        }
        $ids = $ids ?: $this->request->post('ids');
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

    /** 仅接受整数或十进制数字字符串，避免表格布尔值和浮点数参与权限比较。 */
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
        //导入仅接受 POST，避免 GET 触发文件读取与解析
        if (!$this->request->isPost()) {
            $this->error(__('Invalid parameters'));
        }
        $file = $this->request->post('file');
        if (!is_string($file) || $file === '') {
            $this->error(__('Parameter %s can not be empty', 'file'));
        }
        //禁止目录穿越及非法字符
        if (strpos($file, '..') !== false || strpos($file, "\0") !== false || preg_match('/[<>:"|?*\\\\]/', $file)) {
            $this->error(__('No results were found'));
        }
        //文件必须位于 public 目录内（realpath 边界含目录分隔符，拒绝穿越）
        $publicPath = realpath(public_path());
        $publicPath = $publicPath ? rtrim($publicPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR : false;
        $filePath = realpath(public_path() . ltrim((string)$file, '/\\'));
        if (!$publicPath || !$filePath || strpos($filePath, $publicPath) !== 0 || !is_file($filePath)) {
            $this->error(__('No results were found'));
        }
        //附件归属校验：必须存在附件记录，且物理文件就是该记录指向的文件（等价于限定在实际上传目录内）
        $attachmentUrl = '/' . ltrim((string)$file, '/\\');
        $attachment = \app\common\model\Attachment::where('url', $attachmentUrl)->find();
        if (!$attachment) {
            $this->error(__('No results were found'));
        }
        if (realpath(public_path() . ltrim((string)$attachment['url'], '/\\')) !== $filePath) {
            $this->error(__('No results were found'));
        }
        //归属判定独立于目标表的 dataLimit 开关：非超级管理员只能导入本人或被管理子管理员上传的附件
        if (!$this->auth->isSuperAdmin()) {
            $adminIds = $this->dataLimit == 'auth' ? $this->auth->getChildrenAdminIds(true) : [$this->auth->id];
            if (!$this->importIdAllowed($attachment['admin_id'], array_map('strval', $adminIds))) {
                $this->error(__('You have no permission'));
            }
        }
        //实例化reader
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'xls', 'xlsx'])) {
            $this->error(__('Unknown data format'));
        }

        //导入文件首行类型,默认是注释,如果需要使用字段名称请使用name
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

        //加载文件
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

    /**
     * 基于原生PHP的高速导出（CSV/XLSX，无需任何扩展）
     * CSV 模式直接流式写入，适合百万级数据
     *
     * @param array $headers 表头名称数组，如 ['ID', '名称', '创建时间']
     * @param array $fieldNames 字段名数组，如 ['id', 'name', 'createtime']，与headers一一对应
     * @param array $data 导出的数据数组，如果为空则根据fieldNames从数据库查询
     * @param string $fileName 导出文件名，不含扩展名
     * @throws Exception
     */
    protected function fastExport($headers = [], $fieldNames = [], $data = [], $fileName = '', $exportLimit = 100000)
    {
        $this->request->filter(['strip_tags', 'trim']);

        $format = $this->request->request('format', 'csv');
        if ($exportLimit <= 0) {
            $exportLimit = (int) $this->request->request('limit', 100000);
            $exportLimit = $exportLimit > 0 ? min($exportLimit, 1000000) : 100000;
        } else {
            $exportLimit = min($exportLimit, 1000000);
        }

        if (empty($headers) || empty($fieldNames)) {
            [$where, $sort, $order] = $this->buildparams();

            $table = $this->model->getTable();
            $default = Config::get('database.default');
            $database = Config::get('database.connections.' . $default . '.database');

            $fieldMap = [];
            $exportFields = $this->exportFields ?? [];
            try {
                $columns = Db::query(
                    "SELECT COLUMN_NAME, COLUMN_COMMENT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ? AND TABLE_SCHEMA = ?",
                    [$table, $database]
                );
                foreach ($columns as $col) {
                    $comment = explode(':', $col['COLUMN_COMMENT'])[0];
                    $fieldName = $col['COLUMN_NAME'];
                    if ($exportFields && !in_array($fieldName, $exportFields)) {
                        continue;
                    }
                    $fieldMap[$fieldName] = $comment ?: $fieldName;
                }
            } catch (Exception $e) {
                $this->error($e->getMessage());
            }

            if (empty($fieldMap)) {
                $this->error(__('No fields available for export'));
            }

            $fieldNames = array_keys($fieldMap);
            $headers = array_values($fieldMap);
        }

        $fileName = $fileName ?: ($this->exportFileName ?? 'export') . '_' . date('YmdHis');

        if ($format === 'csv') {
            $this->fastExportCsv($headers, $fieldNames, $data, $fileName, $exportLimit);
        } else {
            $this->fastExportXlsx($headers, $fieldNames, $data, $fileName, $exportLimit);
        }
    }

    /**
     * CSV 高速导出（流式写入，内存占用极低）
     *
     * @param array $headers 表头名称数组
     * @param array $fieldNames 字段名数组
     * @param array $data 数据数组，如果为空则使用默认查询
     * @param string $fileName 文件名
     * @param int $exportLimit 导出数量限制
     * @throws Exception
     */
    protected function fastExportCsv($headers, $fieldNames, $data = [], $fileName = '', $exportLimit = 100000)
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'export_');

        try {
            $fp = fopen($tempFile, 'w');
            if ($fp === false) {
                $this->error('无法创建临时文件');
            }

            // BOM + 表头
            fprintf($fp, "\xEF\xBB\xBF");
            fputcsv($fp, $headers, ',', '"', '');

            $totalWritten = 0;
            $batchSize = 2000;

            $writeRow = function ($row) use ($fp, &$totalWritten, $fieldNames, $exportLimit) {
                if ($totalWritten >= $exportLimit) {
                    return false;
                }

                $rowData = is_object($row) ? $row->toArray() : $row;
                $line = [];
                foreach ($fieldNames as $fieldName) {
                    $value = $rowData[$fieldName] ?? '';

                    if (is_array($value)) {
                        $value = json_encode($value, JSON_UNESCAPED_UNICODE);
                    } elseif (is_null($value)) {
                        $value = '';
                    } elseif (in_array($fieldName, ['createtime', 'updatetime', 'deletetime'])) {
                        $value = $value ? date('Y-m-d H:i:s', $value) : '';
                    }

                    $line[] = $value;
                }

                fputcsv($fp, $line, ',', '"', '');
                $totalWritten++;

                if ($totalWritten % 20000 === 0) {
                    fflush($fp);
                    gc_collect_cycles();
                }
            };

            if (!empty($data)) {
                foreach ($data as $row) {
                    if ($writeRow($row) === false) break;
                }
            } else {
                [$where, $sort, $order] = $this->buildparams();
                $query = $this->model->where($where)->order($sort, $order)->limit($exportLimit);
                $query->chunk($batchSize, function ($list) use ($writeRow) {
                    foreach ($list as $row) {
                        if ($writeRow($row) === false) {
                            return false;
                        }
                    }
                });
            }

            fclose($fp);
            $fileSize = filesize($tempFile);
            $downloadFileName = $fileName . '.csv';

            header('Content-Description: File Transfer');
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . rawurlencode($downloadFileName) . '"');
            header('Content-Transfer-Encoding: binary');
            header('Expires: 0');
            header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
            header('Pragma: public');
            header('Content-Length: ' . $fileSize);

            readfile($tempFile);
            @unlink($tempFile);
            return;
        } catch (Exception $e) {
            if (isset($fp) && is_resource($fp)) {
                fclose($fp);
            }
            if (isset($tempFile) && file_exists($tempFile)) {
                @unlink($tempFile);
            }
            $this->error($e->getMessage());
        }
    }

    /**
     * XLSX 高速导出（基于原生 XML 打包，内存效率高）
     *
     * @param array $headers 表头名称数组
     * @param array $fieldNames 字段名数组
     * @param array $data 数据数组，如果为空则使用默认查询
     * @param string $fileName 文件名
     * @param int $exportLimit 导出数量限制
     * @throws Exception
     */
    protected function fastExportXlsx($headers, $fieldNames, $data = [], $fileName = '', $exportLimit = 100000)
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($headers as $colIndex => $title) {
            $colLetter = Coordinate::stringFromColumnIndex($colIndex + 1);
            $sheet->setCellValue($colLetter . '1', $title);
        }

        $currentRow = 2;
        $totalWritten = 0;
        $batchSize = 2000;

        $writeRow = function ($row) use (&$currentRow, &$totalWritten, $sheet, $fieldNames, $exportLimit) {
            if ($totalWritten >= $exportLimit) {
                return false;
            }

            $rowData = is_object($row) ? $row->toArray() : $row;
            foreach ($fieldNames as $colIndex => $fieldName) {
                $colLetter = Coordinate::stringFromColumnIndex($colIndex + 1);
                $value = $rowData[$fieldName] ?? '';

                if (is_array($value)) {
                    $value = json_encode($value, JSON_UNESCAPED_UNICODE);
                } elseif (is_null($value)) {
                    $value = '';
                } elseif (in_array($fieldName, ['createtime', 'updatetime', 'deletetime'])) {
                    $value = $value ? date('Y-m-d H:i:s', $value) : '';
                }

                $sheet->setCellValue($colLetter . $currentRow, $value);
            }
            $currentRow++;
            $totalWritten++;

            if ($totalWritten % 10000 === 0) {
                gc_collect_cycles();
            }
        };

        try {
            if (!empty($data)) {
                foreach ($data as $row) {
                    if ($writeRow($row) === false) break;
                }
            } else {
                [$where, $sort, $order] = $this->buildparams();
                $query = $this->model->where($where)->order($sort, $order)->limit($exportLimit);
                $query->chunk($batchSize, function ($list) use ($writeRow) {
                    foreach ($list as $row) {
                        if ($writeRow($row) === false) {
                            return false;
                        }
                    }
                });
            }
        } catch (Exception $e) {
            unset($spreadsheet);
            $this->error($e->getMessage());
        }

        try {
            ob_end_clean();
            ob_start();

            $writer = new Xlsx($spreadsheet);
            $tempFile = tempnam(sys_get_temp_dir(), 'export_');
            $writer->save($tempFile);

            $fileSize = filesize($tempFile);
            $downloadFileName = $fileName . '.xlsx';

            header('Content-Description: File Transfer');
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . rawurlencode($downloadFileName) . '"');
            header('Content-Transfer-Encoding: binary');
            header('Expires: 0');
            header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
            header('Pragma: public');
            header('Content-Length: ' . $fileSize);

            readfile($tempFile);
            @unlink($tempFile);
            unset($spreadsheet, $writer);
            return;
        } catch (Exception $e) {
            $this->error($e->getMessage());
        }
    }

    /**
     * 导出
     *
     * @param array $headers 表头名称数组，如 ['ID', '名称', '创建时间']
     * @param array $fieldNames 字段名数组，如 ['id', 'name', 'createtime']，与headers一一对应
     * @param array $data 导出的数据数组，如果为空则根据fieldNames从数据库查询
     * @param string $fileName 导出文件名，不含扩展名
     * @param int $exportLimit 导出数量限制，默认100000
     * @throws Exception
     */
    protected function export($headers = [], $fieldNames = [], $data = [], $fileName = '', $exportLimit = 100000)
    {
        $this->request->filter(['strip_tags', 'trim']);

        $format = $this->request->request('format', 'xlsx');
        if ($exportLimit <= 0) {
            $exportLimit = (int) $this->request->request('limit', 100000);
            $exportLimit = $exportLimit > 0 ? min($exportLimit, 100000) : 100000;
        } else {
            $exportLimit = min($exportLimit, 100000);
        }

        if (empty($headers) || empty($fieldNames)) {
            [$where, $sort, $order] = $this->buildparams();

            $table = $this->model->getTable();
            $default = Config::get('database.default');
            $database = Config::get('database.connections.' . $default . '.database');

            $fieldMap = [];
            $exportFields = $this->exportFields ?? [];
            try {
                $columns = Db::query(
                    "SELECT COLUMN_NAME, COLUMN_COMMENT FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = ? AND TABLE_SCHEMA = ?",
                    [$table, $database]
                );
                foreach ($columns as $col) {
                    $comment = explode(':', $col['COLUMN_COMMENT'])[0];
                    $fieldName = $col['COLUMN_NAME'];
                    if ($exportFields && !in_array($fieldName, $exportFields)) {
                        continue;
                    }
                    $fieldMap[$fieldName] = [
                        'comment' => $comment ?: $fieldName,
                        'name' => $fieldName,
                    ];
                }
            } catch (Exception $e) {
                $this->error($e->getMessage());
            }

            if (empty($fieldMap)) {
                $this->error(__('No fields available for export'));
            }

            $fileName = ($this->exportFileName ?? $table) . '_' . date('YmdHis');
            $headers = array_column($fieldMap, 'comment');
            $fieldNames = array_keys($fieldMap);
        } else {
            $fileName = $fileName ?: 'export_' . date('YmdHis');
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($headers as $colIndex => $title) {
            $colLetter = Coordinate::stringFromColumnIndex($colIndex + 1);
            $sheet->setCellValue($colLetter . '1', $title);
        }

        $currentRow = 2;
        $batchSize = 1000;
        $totalWritten = 0;

        $writeRow = function ($row) use (&$currentRow, &$totalWritten, $sheet, $fieldNames, $exportLimit) {
            if ($totalWritten >= $exportLimit) {
                return false;
            }

            $rowData = is_object($row) ? $row->toArray() : $row;
            foreach ($fieldNames as $colIndex => $fieldName) {
                $colLetter = Coordinate::stringFromColumnIndex($colIndex + 1);
                $value = $rowData[$fieldName] ?? '';

                if (is_array($value)) {
                    $value = json_encode($value, JSON_UNESCAPED_UNICODE);
                } elseif (is_null($value)) {
                    $value = '';
                } elseif (in_array($fieldName, ['createtime', 'updatetime', 'deletetime'])) {
                    $value = $value ? date('Y-m-d H:i:s', $value) : '';
                }

                $sheet->setCellValue($colLetter . $currentRow, $value);
            }
            $currentRow++;
            $totalWritten++;

            if ($totalWritten % 10000 === 0) {
                gc_collect_cycles();
            }
        };

        try {
            if (!empty($data)) {
                foreach ($data as $row) {
                    if ($writeRow($row) === false) break;
                }
            } else {
                [$where, $sort, $order] = $this->buildparams();
                $query = $this->model->where($where)->order($sort, $order)->limit($exportLimit);
                $query->chunk($batchSize, function ($list) use ($writeRow) {
                    foreach ($list as $row) {
                        if ($writeRow($row) === false) {
                            return false;
                        }
                    }
                });
            }
        } catch (Exception $e) {
            $this->error($e->getMessage());
        }

        try {
            ob_end_clean();
            ob_start();

            if ($format === 'csv') {
                $writer = new Csv($spreadsheet);
                $writer->setDelimiter(',');
                $writer->setEnclosure('"');
                $writer->setLineEnding("\r\n");
                $writer->setUseBOM(true);
                $contentType = 'text/csv';
            } else {
                $writer = new Xlsx($spreadsheet);
                $contentType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            }

            $tempFile = tempnam(sys_get_temp_dir(), 'export_');
            $writer->save($tempFile);

            $fileSize = filesize($tempFile);
            $downloadFileName = $fileName . '.' . $format;

            header('Content-Description: File Transfer');
            header('Content-Type: ' . $contentType);
            header('Content-Disposition: attachment; filename="' . rawurlencode($downloadFileName) . '"');
            header('Content-Transfer-Encoding: binary');
            header('Expires: 0');
            header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
            header('Pragma: public');
            header('Content-Length: ' . $fileSize);

            readfile($tempFile);
            @unlink($tempFile);
            unset($spreadsheet, $writer);
            return;
        } catch (Exception $e) {
            $this->error($e->getMessage());
        }
    }

    /**
     * Excel导出
     *
     * @param string $filename 完整文件名
     * @param array $header 首行
     * @param array $export_data 数据
     */
    protected function exportData(string $filename, array $header, array $export_data)
    {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        // 首行
        $h_column = 'A';
        $row = 1;
        foreach ($header as $value) {
            $sheet->getColumnDimension($h_column)->setWidth(25);
            $sheet->setCellValue($h_column . $row, $value);
            $h_column++;
        }
        $sheet->getRowDimension(1)->setRowHeight(30);
        $sheet->getStyle('A1:' . $h_column . $row)->getFont()->setBold(true);

        // 写入数据
        foreach ($export_data as $item) {
            $column = 'A';
            $row++;
            foreach ($item as $kk => $vv) {
                $sheet->setCellValue($column . $row, $vv);
                $column++;
            }
        }

        // 设置内容样式
        $sheet->getStyle('A1:' . $column . $row)->applyFromArray([
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
                'wrapText' => true
            ]
        ]);
        $sheet->getStyle('A1:' . $column . $row)->getNumberFormat()->setFormatCode(\PhpOffice\PhpSpreadsheet\Style\NumberFormat::FORMAT_TEXT);

        // 下载
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment;filename="' . $filename . '"');
        header('Cache-Control: max-age=0');

        $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, 'Xlsx');
        $writer->save('php://output');
    }
}
