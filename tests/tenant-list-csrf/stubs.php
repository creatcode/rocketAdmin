<?php

/**
 * 租户列表删除/批量操作 CSRF 隔离测试替身：
 * 内存记录模型、会话、视图、事件与权限调用，不访问真实数据库、不执行真实删除、不加载实际 .env。
 */

namespace {
    class TenantListCsrfState
    {
        /** @var array<string, array<int, array>> 按表名存放的内存记录 */
        public static $records = [];
        /** @var array<int> 被删除的记录ID（含来源表） */
        public static $deletes = [];
        /** @var array<int, array> 批量更新记录 */
        public static $saves = [];
        /** @var array<int> 模型 destroy 删除的ID */
        public static $destroys = [];
        /** @var array<string, array<int>> 套餐ID与规则关联（tenant_package_rule） */
        public static $packageRules = [];
        /** @var array<string, array<int>> Db 门面计数表 */
        public static $dbTables = [];
        /** @var array<string> Cache 门面删除的键 */
        public static $cacheDeletes = [];
        /** @var array<int> 事务开启/提交/回滚记录 */
        public static $transactions = [];

        public static function reset()
        {
            self::$records = [];
            self::$deletes = [];
            self::$saves = [];
            self::$destroys = [];
            self::$packageRules = [];
            self::$dbTables = [];
            self::$cacheDeletes = [];
            self::$transactions = [];
        }

        public static function &tableRows($table)
        {
            if (!isset(self::$records[$table])) {
                self::$records[$table] = [];
            }
            return self::$records[$table];
        }
    }

    class TenantListTestRow implements \ArrayAccess, \JsonSerializable
    {
        public $table;
        public $data;

        public function __construct($table, array $data)
        {
            $this->table = $table;
            $this->data = $data;
        }

        public function offsetExists($offset)
        {
            return array_key_exists($offset, $this->data);
        }

        public function offsetGet($offset)
        {
            return $this->data[$offset] ?? null;
        }

        public function offsetSet($offset, $value)
        {
            $this->data[$offset] = $value;
        }

        public function offsetUnset($offset)
        {
            unset($this->data[$offset]);
        }

        public function jsonSerialize()
        {
            return $this->data;
        }

        public function delete()
        {
            $id = (int)($this->data['id'] ?? 0);
            $rows = &\TenantListCsrfState::tableRows($this->table);
            unset($rows[$id]);
            \TenantListCsrfState::$deletes[] = [$this->table, $id];
            return 1;
        }

        public function save($values)
        {
            foreach ($values as $key => $value) {
                $this->data[$key] = $value;
            }
            \TenantListCsrfState::$saves[] = [$this->table, (int)($this->data['id'] ?? 0), $values];
            return 1;
        }
    }

    class TenantListTestQuery
    {
        public $table;
        public $wheres = [];

        public function __construct($table)
        {
            $this->table = $table;
        }

        public function where(...$args)
        {
            if (count($args) === 1 && is_array($args[0])) {
                foreach ($args[0] as $cond) {
                    if (is_array($cond) && count($cond) >= 2) {
                        $this->addWhere($cond[0], $cond[1], $cond[2] ?? null);
                    }
                }
                // buildparams 输出的闭包条件在替身中忽略
                return $this;
            }
            if (count($args) === 1) {
                // 单个闭包条件在替身中忽略
                return $this;
            }
            if (count($args) === 2) {
                return $this->addWhere($args[0], '=', $args[1]);
            }
            return $this->addWhere($args[0], $args[1], $args[2] ?? null);
        }

        public function whereIn($field, $values)
        {
            return $this->addWhere($field, 'in', $values);
        }

        public function addWhere($field, $op, $value)
        {
            $this->wheres[] = [$field, strtolower((string)$op), $value];
            return $this;
        }

        public function order($field = null, $dir = null)
        {
            return $this;
        }

        public function limit($offset = null, $length = null)
        {
            return $this;
        }

        public function lock($lock = false)
        {
            return $this;
        }

        public function alias($alias = [])
        {
            return $this;
        }

        public function withoutField($field = null)
        {
            return $this;
        }

        protected function matchedRows()
        {
            $rows = [];
            foreach (\TenantListCsrfState::tableRows($this->table) as $row) {
                if ($this->matches($row)) {
                    $rows[] = $row;
                }
            }
            return $rows;
        }

        protected function matches(array $row)
        {
            foreach ($this->wheres as $where) {
                list($field, $op, $value) = $where;
                $actual = $row[$field] ?? null;
                if ($op === '=') {
                    if ((string)$actual !== (string)$value) {
                        return false;
                    }
                } elseif ($op === '<>' || $op === '!=') {
                    if ((string)$actual === (string)$value) {
                        return false;
                    }
                } elseif ($op === 'in') {
                    $values = is_array($value) ? $value : explode(',', (string)$value);
                    if (!in_array((string)$actual, array_map('strval', $values), true)) {
                        return false;
                    }
                }
            }
            return true;
        }

        public function find()
        {
            $rows = $this->matchedRows();
            return $rows ? new \TenantListTestRow($this->table, $rows[0]) : null;
        }

        public function select()
        {
            $rows = [];
            foreach ($this->matchedRows() as $row) {
                $rows[] = new \TenantListTestRow($this->table, $row);
            }
            return $rows;
        }

        public function count()
        {
            return count($this->matchedRows());
        }

        public function column($field, $key = '')
        {
            $values = [];
            foreach ($this->matchedRows() as $row) {
                if ($key !== '') {
                    $values[$row[$key]] = $row[$field] ?? null;
                } else {
                    $values[] = $row[$field] ?? null;
                }
            }
            return $values;
        }

        public function paginate($options = [])
        {
            $rows = $this->matchedRows();
            return new \TenantListTestPaginator(count($rows), $this->table, $rows);
        }

        public function delete()
        {
            $count = 0;
            foreach ($this->matchedRows() as $row) {
                (new \TenantListTestRow($this->table, $row))->delete();
                $count++;
            }
            return $count;
        }

        public static function destroyIds($table, $ids)
        {
            $rows = &\TenantListCsrfState::tableRows($table);
            $count = 0;
            foreach ((array)$ids as $id) {
                $id = (int)$id;
                if (isset($rows[$id])) {
                    unset($rows[$id]);
                    \TenantListCsrfState::$destroys[] = $id;
                    $count++;
                }
            }
            return $count;
        }
    }

    class TenantListTestPaginator
    {
        public $total;
        public $table;
        public $rows;

        public function __construct($total, $table, array $rows)
        {
            $this->total = $total;
            $this->table = $table;
            $this->rows = $rows;
        }

        public function total()
        {
            return $this->total;
        }

        public function items()
        {
            $items = [];
            foreach ($this->rows as $row) {
                $items[] = new \TenantListTestRow($this->table, $row);
            }
            return $items;
        }
    }

    class TenantListTestConnection
    {
        public function startTrans()
        {
            \TenantListCsrfState::$transactions[] = 'start';
        }

        public function commit()
        {
            \TenantListCsrfState::$transactions[] = 'commit';
        }

        public function rollback()
        {
            \TenantListCsrfState::$transactions[] = 'rollback';
        }
    }

    class TenantListTestDb
    {
        public function getConnection()
        {
            return new \TenantListTestConnection();
        }
    }

    /** 模型替身基类：实例调用走 __call，静态业务校验由各替身类自行声明静态 where */
    abstract class TenantListFakeModelBase
    {
        public $modelTable = '';

        public function __construct()
        {
        }

        public function __call($method, $args)
        {
            switch ($method) {
                case 'where':
                    return (new \TenantListTestQuery($this->modelTable))->where(...$args);
                case 'getPk':
                    return 'id';
                case 'db':
                    return new \TenantListTestDb();
                case 'alias':
                    return null;
                case 'destroy':
                    return \TenantListTestQuery::destroyIds($this->modelTable, $args[0]);
                default:
                    throw new \RuntimeException('替身模型不支持调用: ' . $method);
            }
        }
    }

    class TenantListTestSession extends \think\Session
    {
        public $data = [];

        public function __construct()
        {
        }

        public function get($name = '', $default = null)
        {
            if ($name === '') {
                return $this->data;
            }
            return array_key_exists($name, $this->data) ? $this->data[$name] : $default;
        }

        public function set($name, $value)
        {
            $this->data[$name] = $value;
        }

        public function has($name)
        {
            return array_key_exists($name, $this->data);
        }

        public function delete($name)
        {
            unset($this->data[$name]);
        }

        public function all()
        {
            return $this->data;
        }
    }

    class TenantListTestView extends \think\View
    {
        public $assigned = [];
        public $config = ['upload' => ['cdnurl' => '']];
        public $template = '';

        public function __construct()
        {
        }

        public function assign($name, $value = null)
        {
            if (is_array($name)) {
                $this->assigned = array_merge($this->assigned, $name);
            } else {
                $this->assigned[$name] = $value;
            }
            return $this;
        }

        public function fetch(string $template = '', array $vars = []): string
        {
            $this->template = $template;
            return 'rendered';
        }
    }

    class TenantListFakeAuth
    {
        public $super;

        public function __construct($super = true)
        {
            $this->super = (bool)$super;
        }

        public function check($name, $uid = '', $relation = 'or', $mode = 'url')
        {
            return $this->super;
        }

        public function isSuperAdmin()
        {
            return $this->super;
        }
    }

    /** Db 门面替身：业务校验 name()->whereIn()->count()/delete() 与事务标记 */
    class TenantListFakeDbManager
    {
        public function name($table)
        {
            return new \TenantListFakeTableQuery($table);
        }

        public function startTrans()
        {
            \TenantListCsrfState::$transactions[] = 'start';
        }

        public function commit()
        {
            \TenantListCsrfState::$transactions[] = 'commit';
        }

        public function rollback()
        {
            \TenantListCsrfState::$transactions[] = 'rollback';
        }
    }

    class TenantListFakeTableQuery
    {
        public $table;
        public $wheres = [];

        public function __construct($table)
        {
            $this->table = $table;
        }

        public function whereIn($field, $values)
        {
            $this->wheres[$field] = is_array($values) ? $values : explode(',', (string)$values);
            return $this;
        }

        public function where(...$args)
        {
            return $this;
        }

        public function lock($lock = false)
        {
            return $this;
        }

        protected function matched()
        {
            $known = \TenantListCsrfState::$dbTables[$this->table] ?? [];
            $matched = [];
            foreach ($known as $item) {
                foreach ($this->wheres as $field => $values) {
                    if (!in_array((string)($item[$field] ?? ''), array_map('strval', $values), true)) {
                        continue 2;
                    }
                }
                $matched[] = $item;
            }
            return $matched;
        }

        public function count()
        {
            return count($this->matched());
        }

        public function find()
        {
            $matched = $this->matched();
            return $matched ? $matched[0] : null;
        }

        public function delete()
        {
            $matched = $this->matched();
            foreach ($matched as $item) {
                $key = array_search($item, \TenantListCsrfState::$dbTables[$this->table], true);
                if ($key !== false) {
                    unset(\TenantListCsrfState::$dbTables[$this->table][$key]);
                }
                \TenantListCsrfState::$deletes[] = [$this->table, $item['id'] ?? 0];
            }
            \TenantListCsrfState::$dbTables[$this->table] = array_values(\TenantListCsrfState::$dbTables[$this->table] ?? []);
            return count($matched);
        }
    }

    class TenantListFakeCache
    {
        public function delete($name)
        {
            \TenantListCsrfState::$cacheDeletes[] = $name;
            return true;
        }

        public function get($name, $default = null)
        {
            return $default;
        }

        public function set($name, $value)
        {
            return true;
        }
    }

    class TenantListTestLang
    {
        public function get($name, $vars = [], $lang = '')
        {
            return $name;
        }
    }

    class TenantListTestEvent extends \think\Event
    {
        public function __construct(\think\App $app)
        {
            parent::__construct($app);
        }

        public function trigger($event, $params = null, $once = false)
        {
            return null;
        }
    }

    function tenantListRequest($session, $method, array $post = [], array $get = [], array $headers = [], $ajax = true)
    {
        $request = new \app\Request();
        $request->withSession($session)
            ->withServer([
                'REQUEST_METHOD' => $method,
                'REQUEST_TIME_FLOAT' => microtime(true),
                'HTTP_X_REQUESTED_WITH' => $ajax ? 'XMLHttpRequest' : '',
            ])
            ->withPost($post)
            ->withGet($get)
            ->withHeader($headers)
            ->withCookie([]);
        return $request;
    }

    function tenantListMakeController($class, $request, $auth, $view = null, $model = null)
    {
        $reflection = new \ReflectionClass($class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $set = function ($name, $value) use ($reflection, $controller) {
            $property = $reflection->getProperty($name);
            $property->setAccessible(true);
            $property->setValue($controller, $value);
        };
        $set('request', $request);
        $set('auth', $auth);
        $set('app', \think\Container::getInstance());
        if ($view !== null) {
            $set('view', $view);
        }
        if ($model !== null) {
            $set('model', $model);
        }
        return $controller;
    }

    function tenantListInvoke($controller, $action, ...$args)
    {
        try {
            $value = $controller->$action(...$args);
            $raw = $value instanceof \think\Response ? $value->getData() : $value;
            return [
                'thrown' => false,
                'value' => $value,
                'raw' => $raw,
                'code' => is_array($raw) ? ($raw['code'] ?? null) : null,
                'msg' => is_array($raw) ? ($raw['msg'] ?? '') : '',
                'data' => is_array($raw) ? ($raw['data'] ?? null) : null,
            ];
        } catch (\think\exception\HttpResponseException $e) {
            $response = $e->getResponse();
            $raw = $response->getData();
            return [
                'thrown' => true,
                'value' => null,
                'raw' => $raw,
                'code' => is_array($raw) ? ($raw['code'] ?? null) : null,
                'msg' => is_array($raw) ? ($raw['msg'] ?? '') : '',
                'data' => is_array($raw) ? ($raw['data'] ?? null) : null,
                'response' => $response,
            ];
        }
    }

    function tenantListModelClass($class)
    {
        $map = [
            'Category' => '\\app\\admin\\model\\TenantCategory',
            'Rule' => '\\app\\admin\\model\\TenantAuthRule',
            'Package' => '\\app\\admin\\model\\TenantPackage',
            'Grant' => '\\app\\admin\\model\\TenantRuleGrant',
        ];
        $short = substr($class, (int)strrpos($class, '\\') + 1);
        return $map[$short] ?? null;
    }

    function tenantListRun($class, $session, $method, $action, array $post = [], array $get = [], array $headers = [], $ajax = true, $auth = null, $view = null, array $args = [])
    {
        $request = tenantListRequest($session, $method, $post, $get, $headers, $ajax);
        \think\Container::getInstance()->instance('request', $request);
        \think\Container::getInstance()->instance('session', $session);
        $auth = $auth ?: new \TenantListFakeAuth(true);
        $modelClass = tenantListModelClass($class);
        $controller = tenantListMakeController($class, $request, $auth, $view, $modelClass ? new $modelClass() : null);
        $result = tenantListInvoke($controller, $action, ...$args);
        $result['request'] = $request;
        $result['auth'] = $auth;
        $result['controller'] = $controller;
        return $result;
    }

    function tenantListRenderIndex($class, $session)
    {
        $view = new \TenantListTestView();
        $result = tenantListRun($class, $session, 'GET', 'index', [], [], [], false, new \TenantListFakeAuth(true), $view);
        return ['result' => $result, 'view' => $view];
    }

    /**
     * 以指定原始HTTP方法发起请求并调用控制器动作，用于验证方法伪装拒绝场景。
     * _method 伪装变量同时写入 $_POST 与请求POST体（TP8 从 $_POST、TP6 从请求体读取），
     * X-HTTP-Method-Override 经 server 变量传递，与真实HTTP请求的读取路径一致。
     */
    function tenantListRunRaw($class, $session, $rawMethod, $action, array $post = [], array $server = [], array $headers = [], $auth = null)
    {
        $prevPost = $_POST;
        $_POST = $post;
        try {
            $request = new \app\Request();
            $request->withSession($session)
                ->withServer(array_merge([
                    'REQUEST_METHOD' => $rawMethod,
                    'REQUEST_TIME_FLOAT' => microtime(true),
                    'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
                ], $server))
                ->withPost($post)
                ->withGet([])
                ->withHeader($headers)
                ->withCookie([]);
            \think\Container::getInstance()->instance('request', $request);
            \think\Container::getInstance()->instance('session', $session);
            $auth = $auth ?: new \TenantListFakeAuth(true);
            $modelClass = tenantListModelClass($class);
            $controller = tenantListMakeController($class, $request, $auth, null, $modelClass ? new $modelClass() : null);
            $result = tenantListInvoke($controller, $action);
            $result['request'] = $request;
            return $result;
        } finally {
            $_POST = $prevPost;
        }
    }
}

namespace app\admin\model {
    /** 租户类别替身：实例供 Category 控制器删除流程使用，静态供 Package 业务校验使用 */
    class TenantCategory extends \TenantListFakeModelBase
    {
        public $modelTable = 'tenant_category';

        public static function where(...$args)
        {
            return (new \TenantListTestQuery('tenant_category'))->where(...$args);
        }
    }

    class TenantPackage extends \TenantListFakeModelBase
    {
        public $modelTable = 'tenant_package';
    }

    class TenantShop extends \TenantListFakeModelBase
    {
        public $modelTable = 'tenant_shop';

        public static function where(...$args)
        {
            return (new \TenantListTestQuery('tenant_shop'))->where(...$args);
        }
    }

    class TenantAuthRule extends \TenantListFakeModelBase
    {
        public $modelTable = 'tenant_auth_rule';
    }

    class TenantRuleGrant extends \TenantListFakeModelBase
    {
        public $modelTable = 'tenant_rule_grant';
    }

    class TenantPackageRule extends \TenantListFakeModelBase
    {
        public $modelTable = 'tenant_package_rule';

        public static function where(...$args)
        {
            return (new \TenantListTestQuery('tenant_package_rule'))->where(...$args);
        }
    }
}
