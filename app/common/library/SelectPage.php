<?php

namespace app\common\library;

use think\Exception;
use think\Model;
use think\db\Query;
use util\Tree;

/**
 * SelectPage 下拉搜索查询构建器
 *
 * 仅负责参数规范化校验与查询执行，不依赖请求对象、认证或 HTTP 响应；
 * 数据范围条件由控制器从服务端授权体系计算后注入，count 与 list 查询分别完整应用。
 * 支持 Model 与 Db Query(setTable) 两种数据源。
 */
class SelectPage
{
    /**
     * 模型或查询对象
     * @var Model|Query
     */
    protected $model;

    /**
     * 服务端声明的可显示字段
     * @var array|string
     */
    protected $selectpageFields = '*';

    /**
     * 允许查询/排序/搜索的真实表字段（小写）
     * @var array
     */
    protected $allowedFields = [];

    /**
     * 服务端声明的可输出字段（小写）
     * @var array
     */
    protected $displayFields = [];

    /**
     * 服务端数据限制条件 [字段, 操作符, 值] 列表
     * 每次构建查询（count/list）时都会以 AND 重新注入
     * @var array
     */
    protected $limitConditions = [];

    /**
     * 允许的 custom 条件操作符
     * 与 think-orm Builder 支持的表达式一致，不含 EXP/EXISTS/COLUMN 等表达式能力
     * @var array
     */
    protected static $allowedOperators = [
        '=', '<>', '>', '>=', '<', '<=',
        'LIKE', 'NOT LIKE',
        'IN', 'NOT IN',
        'BETWEEN', 'NOT BETWEEN',
        'NULL', 'NOT NULL',
        '> TIME', '< TIME', '>= TIME', '<= TIME',
        'BETWEEN TIME', 'NOT BETWEEN TIME',
    ];

    /**
     * 树形/初始化模式的分页大小上限
     * @var integer
     */
    protected static $maxPageSize = 999999;

    /**
     * 构造查询器
     * @param Model|Query $model  模型或查询对象
     * @param mixed       $fields 服务端声明的可显示字段（'*'、逗号分隔字符串或数组）
     */
    public function __construct($model, $fields = '*')
    {
        $this->model = $model;
        $this->selectpageFields = ($fields === null || $fields === '') ? '*' : $fields;
        $this->allowedFields = array_map('strtolower', (array)$model->getTableFields());
        // 服务端声明的显示字段仅允许输出，不进入查询、排序与搜索条件
        $this->displayFields = $this->resolveDisplayFields();
    }

    /**
     * 注入服务端数据限制条件
     * 条件由调用方基于授权体系生成，客户端参数不可影响；空授权集合保持“无可访问数据”语义
     * @param array $conditions [字段, 操作符, 值] 三元组列表
     * @return $this
     * @throws Exception
     */
    public function setLimitConditions(array $conditions)
    {
        foreach ($conditions as $condition) {
            if (!is_array($condition) || count($condition) < 3 || !is_string($condition[0])) {
                throw new Exception('Invalid parameters');
            }
        }
        $this->limitConditions = $conditions;

        return $this;
    }

    /**
     * 执行查询
     * @param array $params SelectPage 请求参数
     * @return array ['list' => array, 'total' => int]
     * @throws Exception 参数非法时抛出，由控制器转换为错误响应
     */
    public function execute(array $params)
    {
        $word = $this->getArrayParam($params, 'q_word');
        $page = max(1, (int)($params['pageNumber'] ?? 1));
        $pagesize = max(1, min(self::$maxPageSize, (int)($params['pageSize'] ?? 10)));
        $andor = strtoupper((string)($params['andOr'] ?? 'AND')) === 'OR' ? 'OR' : 'AND';
        $showField = trim((string)($params['showField'] ?? ''));
        $keyField = trim((string)($params['keyField'] ?? ''));
        $keyValue = array_key_exists('keyValue', $params) ? $params['keyValue'] : null;
        $searchField = $this->getArrayParam($params, 'searchField');
        $custom = isset($params['custom']) && is_array($params['custom']) ? $params['custom'] : [];
        $isTree = !empty($params['isTree']);
        $isHtml = !empty($params['isHtml']);

        $keyField = $this->normalizeKeyField($keyField);
        if ($showField === '') {
            $showField = $this->resolveDefaultShowField($keyField);
            // 追加属性仅用于显示，省略搜索字段时优先选已授权的非主键真实列。
            if (!$searchField && !in_array($showField, $this->allowedFields, true)) {
                foreach ($this->displayFields as $field) {
                    if ($field !== strtolower($keyField) && in_array($field, $this->allowedFields, true)) {
                        $searchField = [$field];
                        break;
                    }
                }
            }
        }

        //初始化传值与树形模式的分页及关键词处理
        $keyValues = null;
        if ($keyValue !== null) {
            $keyValues = $this->normalizeKeyValues($keyValue);
            $pagesize = self::$maxPageSize;
        } elseif ($isTree) {
            $word = [];
            $pagesize = self::$maxPageSize;
        }

        $order = $this->buildOrder($params['orderBy'] ?? []);
        $this->validateDisplayField($showField);
        $searchField = $this->validateSearchFields($searchField, $showField, $andor);
        $custom = $this->validateCustomConditions($custom);
        // 字符串 0 是有效关键词，不能使用默认的真假值过滤。
        $word = array_filter(array_unique($word), 'strlen');
        if ($searchField === '' && $word) {
            throw new Exception('Invalid parameters');
        }

        if ($keyValues === null) {
            $where = $this->buildSearchWhere($word, $andor, $showField, $searchField, $custom);
        } else {
            // 回显忽略客户端临时筛选和关键词，保留服务端明确指定的数据范围。
            $filter = !empty($params['filterOnInit']) && $custom
                ? $this->buildSearchWhere([], $andor, $showField, $searchField, $custom)
                : null;
            $where = function ($query) use ($keyField, $keyValues, $filter) {
                $this->applyCondition($query, $keyField, 'IN', $keyValues);
                if ($filter) {
                    $filter($query);
                }
            };
        }

        //查询条件不跨语句保留，count 与 list 分别构建并注入数据范围条件
        $total = $this->buildQuery($where, $order, $keyField, $keyValues)->count();
        if ($total <= 0) {
            return ['list' => [], 'total' => 0];
        }

        $datalist = $this->buildQuery($where, $order, $keyField, $keyValues)
            ->page($page, $pagesize)
            ->select();

        $list = $this->buildResultList($datalist, $keyField, $showField);

        if ($isTree && $keyValues === null) {
            $list = $this->buildTreeList($list, $showField, $isHtml);
        }

        return ['list' => $list, 'total' => $total];
    }

    /**
     * 校验主键字段并补充缺省值
     * @param string $keyField 请求的主键字段
     * @return string
     * @throws Exception
     */
    protected function normalizeKeyField($keyField)
    {
        if ($keyField === '') {
            $pk = $this->model->getPk();
            if (is_string($pk) && $pk !== '') {
                $keyField = $pk;
            }
        }
        $this->validateField($keyField);
        $this->validateDisplayField($keyField);

        return $keyField;
    }

    /**
     * 省略 showField 时按服务端声明选择合法默认显示字段：优先 name，其次首个非主键声明字段
     * @param string $keyField 已规范化的主键字段
     * @return string
     */
    protected function resolveDefaultShowField($keyField)
    {
        if (in_array('name', $this->displayFields, true)) {
            return 'name';
        }
        $key = strtolower($keyField);
        foreach ($this->displayFields as $field) {
            if ($field !== $key) {
                return $field;
            }
        }

        return $this->displayFields[0] ?? 'name';
    }

    /**
     * 规范化初始化主键值
     * 保留字符串主键、0、引号及中文，值经参数绑定处理，不做任何 SQL 转义拼接
     * @param mixed $keyValue
     * @return array
     * @throws Exception
     */
    protected function normalizeKeyValues($keyValue)
    {
        if (is_array($keyValue)) {
            $values = [];
            foreach ($keyValue as $value) {
                if (!is_scalar($value) && $value !== null) {
                    throw new Exception('Invalid parameters');
                }
                $values[] = (string)$value;
            }
        } elseif (is_scalar($keyValue)) {
            $values = explode(',', (string)$keyValue);
        } else {
            throw new Exception('Invalid parameters');
        }

        return array_unique($values);
    }

    /**
     * 获取数组参数，兼容逗号分隔字符串与非标量过滤
     * @param array  $params
     * @param string $key
     * @return array
     */
    protected function getArrayParam(array $params, $key)
    {
        $value = $params[$key] ?? [];
        if (is_array($value)) {
            $result = [];
            foreach ($value as $item) {
                //丢弃嵌套数组等非法层级，仅保留标量项
                if (is_scalar($item)) {
                    $result[] = (string)$item;
                }
            }

            return $result;
        }
        if (is_string($value) && strpos($value, ',') !== false) {
            return array_map('trim', explode(',', $value));
        }
        if (is_scalar($value) && (string)$value !== '') {
            return [(string)$value];
        }

        return [];
    }

    /**
     * 校验字段是否为真实表字段（允许用于查询、排序、搜索与自定义条件）
     * @param string $field
     * @throws Exception
     */
    protected function validateField($field)
    {
        if ($field === '' || !in_array(strtolower($field), $this->allowedFields, true)) {
            throw new Exception('Invalid parameters');
        }
    }

    /**
     * 校验字段是否在服务端声明的可输出字段范围内
     * @param string $field
     * @throws Exception
     */
    protected function validateDisplayField($field)
    {
        if ($field === '' || !in_array(strtolower($field), $this->displayFields, true)) {
            throw new Exception('Invalid parameters');
        }
    }

    /**
     * 校验搜索字段，返回按 andOr 逻辑连接的有效字段串
     * 兼容 'a|b'、'a,b' 形式的组合传入；全部无效时回退到显示字段
     * @param array  $searchField
     * @param string $showField
     * @param string $andor
     * @return string
     * @throws Exception
     */
    protected function validateSearchFields(array $searchField, $showField, $andor)
    {
        $validFields = [];
        foreach ($searchField as $item) {
            foreach (preg_split('/[&|,]/', (string)$item) as $field) {
                $field = trim($field);
                if ($field === '' || !in_array(strtolower($field), $this->allowedFields, true)) {
                    if ($field !== '') {
                        throw new Exception('Invalid parameters');
                    }
                    continue;
                }
                $validFields[] = $field;
            }
        }
        if (empty($validFields)) {
            // 显示字段可能为追加虚拟字段，仅真实表字段可回退用于搜索
            return in_array(strtolower($showField), $this->allowedFields, true) ? $showField : '';
        }

        return implode($andor === 'AND' ? '&' : '|', $validFields);
    }

    /**
     * 校验并规范化自定义条件
     * 字段必须是真实表字段；操作符限定为受支持的比较操作
     * @param array $custom
     * @return array [字段 => 值] 或 [字段 => [操作符, 值]]
     * @throws Exception
     */
    protected function validateCustomConditions(array $custom)
    {
        $result = [];
        foreach ($custom as $field => $condition) {
            $field = (string)$field;
            $this->validateField($field);
            if (is_array($condition) && count($condition) >= 2) {
                $operator = strtoupper(trim((string)$condition[0]));
                if (!in_array($operator, self::$allowedOperators, true)) {
                    throw new Exception('Invalid parameters');
                }
                $result[$field] = [$operator, $condition[1]];
            } else {
                $result[$field] = is_scalar($condition) || $condition === null ? $condition : '';
            }
        }

        return $result;
    }

    /**
     * 构建排序，方向仅允许 ASC/DESC，非法字段静默忽略
     * @param array $orderby
     * @return array [字段 => ASC|DESC]
     */
    protected function buildOrder(array $orderby)
    {
        $order = [];
        foreach ($orderby as $item) {
            if (!is_array($item) || !isset($item[0], $item[1])) {
                continue;
            }
            $field = trim((string)$item[0]);
            $direction = strtoupper((string)$item[1]) === 'ASC' ? 'ASC' : 'DESC';
            if ($field !== '' && in_array(strtolower($field), $this->allowedFields, true)) {
                $order[$field] = $this->needsQuotedField($field)
                    ? new \think\db\Raw($this->quoteField($field) . ' ' . $direction)
                    : $direction;
            }
        }

        return $order;
    }

    // MySQL 构建器的普通字段校验仅支持 ASCII。
    private function needsQuotedField($field)
    {
        return preg_match('/[^\x00-\x7f]/', $field) === 1;
    }

    // 表达式仅允许已登记的单个标识符，值仍由 ORM 绑定。
    private function quoteField($field)
    {
        $this->validateField($field);
        if (!preg_match('/^[\p{L}\p{N}_]+\z/u', $field)) {
            throw new Exception('Invalid parameters');
        }
        return '`' . $field . '`';
    }

    // 复刻 ORM parseDateTime 的时间值转换，避免 Raw 字段传入 parseTime 触发 TypeError。
    private function normalizeTimeValue($query, $field, $value)
    {
        $type = $query->getFieldType($field);
        if ($type) {
            if (is_string($value)) {
                $value = strtotime($value) ?: $value;
            }
            if (is_int($value)) {
                if (preg_match('/(datetime|timestamp)/is', $type)) {
                    $value = date('Y-m-d H:i:s', $value);
                } elseif (preg_match('/(date)/is', $type)) {
                    $value = date('Y-m-d', $value);
                }
            }
        }
        return $value;
    }

    // 中文字段的时间比较使用已校验标识符与绑定值构建，保持 ORM 时间转换语义。
    private function applyTimeCondition($query, $field, $operator, $value)
    {
        $quoted = $this->quoteField($field);
        $bindType = $query->getFieldBindType($field);
        if ($operator === 'BETWEEN TIME' || $operator === 'NOT BETWEEN TIME') {
            $values = is_array($value) ? array_values($value) : explode(',', (string)$value);
            if (count($values) < 2) {
                throw new Exception('Invalid parameters');
            }
            $bind1 = $query->bindValue($this->normalizeTimeValue($query, $field, $values[0]), $bindType);
            $bind2 = $query->bindValue($this->normalizeTimeValue($query, $field, $values[1]), $bindType);
            $sql = $quoted . ' ' . trim(substr($operator, 0, -4)) . ' :' . $bind1 . ' AND :' . $bind2;
            $query->whereRaw($sql, [], 'AND');
            return;
        }
        $bind = $query->bindValue($this->normalizeTimeValue($query, $field, $value), $bindType);
        $sql = $quoted . ' ' . trim(substr($operator, 0, 2)) . ' :' . $bind;
        $query->whereRaw($sql, [], 'AND');
    }

    // 普通字段直接走 ORM；中文/非ASCII字段使用已校验的标识符表达式并保持值绑定。
    private function applyCondition($query, $field, $operator, $value)
    {
        if (!$this->needsQuotedField($field)) {
            $query->where($field, $operator, $value);
            return;
        }
        $normalized = strtoupper(trim((string)$operator));
        if (in_array($normalized, ['> TIME', '< TIME', '>= TIME', '<= TIME', 'BETWEEN TIME', 'NOT BETWEEN TIME'], true)) {
            $this->applyTimeCondition($query, $field, $normalized, $value);
            return;
        }
        if ($value === null) {
            if ($normalized === '=' || $normalized === 'NULL') {
                $operator = 'NULL';
            } elseif ($normalized === '<>' || $normalized === 'NOT NULL' || $normalized === 'NOTNULL') {
                $operator = 'NOTNULL';
            }
            $value = '';
        }
        $query->whereFieldRaw($this->quoteField($field), $operator, $value);
    }

    // 组合搜索单独分组，避免 OR 影响其他筛选条件。
    private function applyKeyword($query, $fields, $word)
    {
        $pattern = '%' . $word . '%';
        if (!$this->needsQuotedField($fields)) {
            $query->where($fields, 'like', $pattern);
            return;
        }
        $query->where(function ($group) use ($fields, $pattern) {
            $logic = strpos($fields, '|') !== false ? 'OR' : 'AND';
            foreach (preg_split('/[|&]/', $fields) as $field) {
                $group->whereFieldRaw($this->quoteField($field), 'LIKE', $pattern, $logic);
            }
        });
    }

    /**
     * 构建搜索条件闭包，关键词与 custom 均经参数绑定
     * @param array  $words
     * @param string $andor
     * @param string $showField
     * @param string $searchField
     * @param array  $custom
     * @return \Closure
     */
    protected function buildSearchWhere(array $words, $andor, $showField, $searchField, array $custom)
    {
        return function ($query) use ($words, $searchField, $custom) {
            if (count($words) == 1) {
                $this->applyKeyword($query, $searchField, reset($words));
            } elseif ($words) {
                $query->where(function ($query) use ($words, $searchField) {
                    foreach ($words as $word) {
                        $query->whereOr(function ($query) use ($word, $searchField) {
                            $this->applyKeyword($query, $searchField, $word);
                        });
                    }
                });
            }
            foreach ($custom as $field => $condition) {
                if (is_array($condition)) {
                    $this->applyCondition($query, $field, $condition[0], $condition[1]);
                } else {
                    $this->applyCondition($query, $field, '=', $condition);
                }
            }
        };
    }

    /**
     * 构建查询：搜索/初始化条件 + 服务端数据限制 + 排序
     * 排序使用参数绑定生成 FIELD()，不拼接转义字符串
     * @param \Closure|array $where
     * @param array          $order
     * @param string         $keyField
     * @param array|null     $keyValues
     * @return Query
     */
    protected function buildQuery($where, array $order, $keyField, $keyValues)
    {
        //Query 源每次从初始状态复制构建，count/list 及连续执行互不积累条件，也不修改调用方传入的对象
        if ($this->model instanceof Query) {
            $query = (clone $this->model)->where($where);
        } else {
            $query = $this->model->where($where);
        }
        foreach ($this->limitConditions as $condition) {
            $query->where($condition[0], $condition[1], $condition[2]);
        }
        if ($keyValues !== null && $keyValues) {
            $query->orderRaw('FIELD(`' . $keyField . '`, ' . implode(',', array_fill(0, count($keyValues), '?')) . ')', $keyValues);
        } else {
            $query->order($order);
        }

        return $query;
    }

    /**
     * 构建结果列表
     * @param mixed  $datalist
     * @param string $keyField
     * @param string $showField
     * @return array
     */
    protected function buildResultList($datalist, $keyField, $showField)
    {
        $list = [];
        foreach ($datalist as $item) {
            unset($item['password'], $item['salt']);
            if ($this->selectpageFields == '*') {
                $row = $item instanceof Model ? $item->toArray() : (array)$item;
                $result = [
                    $keyField  => $row[$keyField] ?? '',
                    $showField => $row[$showField] ?? '',
                ];
            } else {
                $row = $item instanceof Model ? $item->toArray() : (array)$item;
                $result = array_intersect_key($row, array_flip($this->resolveSelectpageFields()));
            }
            $result['pid'] = isset($row['pid']) ? $row['pid'] : (isset($row['parent_id']) ? $row['parent_id'] : 0);
            //复杂值不参与 HTML 编码，统一编码为空串
            $result = array_map(function ($value) {
                return is_scalar($value) ? htmlentities((string)$value, ENT_QUOTES, 'UTF-8') : '';
            }, $result);
            $list[] = $result;
        }

        return $list;
    }

    /**
     * 构建树形列表
     * @param array  $list
     * @param string $showField
     * @param bool   $isHtml
     * @return array
     */
    protected function buildTreeList(array $list, $showField, $isHtml)
    {
        $tree = Tree::instance();
        $tree->init($list, 'pid');
        $list = $tree->getTreeList($tree->getTreeArray(0), $showField);
        if (!$isHtml) {
            foreach ($list as &$item) {
                $item = str_replace('&nbsp;', ' ', $item);
            }
            unset($item);
        }

        return $list;
    }

    /**
     * 解析服务端声明的可显示字段
     * @return array
     */
    protected function resolveSelectpageFields()
    {
        if (is_array($this->selectpageFields)) {
            return $this->selectpageFields;
        }
        if ($this->selectpageFields && $this->selectpageFields != '*') {
            return array_map('trim', explode(',', $this->selectpageFields));
        }

        return [];
    }

    /**
     * 解析服务端允许输出的字段：显式声明时仅限声明字段，通配时覆盖真实表字段与模型追加字段
     * @return array
     */
    protected function resolveDisplayFields()
    {
        if ($this->selectpageFields == '*') {
            return array_values(array_unique(array_merge($this->allowedFields, $this->resolveModelAppendFields())));
        }
        $fields = [];
        foreach ($this->resolveSelectpageFields() as $field) {
            if (is_scalar($field)) {
                $field = strtolower(trim((string)$field));
                if ($field !== '') {
                    $fields[] = $field;
                }
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * 读取模型服务端声明的追加显示字段（小写），兼容 TP8 原生 getOption('append') 与 TP6 属性声明
     * @return array
     */
    protected function resolveModelAppendFields()
    {
        if (!($this->model instanceof Model)) {
            return [];
        }
        $append = null;
        if (method_exists($this->model, 'getOption')) {
            try {
                $option = $this->model->getOption('append', []);
                if (is_array($option)) {
                    $append = $option;
                }
            } catch (\Throwable $e) {
                $append = null;
            }
        }
        if ($append === null) {
            try {
                $property = new \ReflectionProperty($this->model, 'append');
                $property->setAccessible(true);
                $append = $property->getValue($this->model);
            } catch (\Throwable $e) {
                return [];
            }
        }
        if (!is_array($append)) {
            return [];
        }
        $fields = [];
        foreach ($append as $field) {
            if (is_string($field) && $field !== '') {
                $fields[] = strtolower($field);
            }
        }

        return $fields;
    }
}
