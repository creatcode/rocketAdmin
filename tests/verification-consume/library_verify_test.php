<?php
/**
 * 验证码消费隔离测试（内存桩，无数据库/框架/真实短信邮件依赖）
 * 覆盖：发送间隔与每小时IP配额（含消费后仍生效）、锁定记录单次原子消费（明文码作废不可重用）、
 *       重发交错下旧码失效且不误删新码、过期作废与配额窗口清理、错误码与校验次数上限、
 *       预检不消费、空码与非法类型拒绝、事件兼容、提交失败事务回滚、发送失败回退与锁竞争、
 *       成功消费触发的无参数作废事件及其时序回滚语义、发送时按接收方+事件清理窗口外旧记录
 *       （含冻结时钟下的时间边界临界点）与多轮发送消费不累积过期行。
 * 运行：php tests/verification-consume/library_verify_test.php
 */

namespace app\common\library {

    /** 时钟桩：库内 time() 读取可冻结假时钟，未冻结时回退真实时间 */
    function time()
    {
        return $GLOBALS['fakeNow'] ?? \time();
    }
}

namespace app\common\model {

    /** 内存表查询桩：覆盖验证码库用到的 where/order/lock/find/count/update/delete/create/inc/setInc */
    class VerifyQuery
    {
        /** @var int 行锁调用计数（静态累计供断言） */
        public static $lockCalls = 0;
        /** @var array 查询条件列表 [字段, 操作符, 值] */
        public $conditions = [];
        /** @var bool 是否按 id 倒序 */
        public $orderDesc = false;
        /** @var int|null 查询条数上限 */
        public $limit = null;
        /** @var int 查询偏移量 */
        public $limitOffset = 0;
        /** @var string|null 待自增字段 */
        public $incField = null;
        /** @var string 数据表宿主类名（Sms/Ems） */
        public $store = '';

        public function __construct($store = '')
        {
            $this->store = $store;
        }

        /** 追加查询条件，兼容数组、两参（字段=>值）与三参（字段,操作符,值）形式 */
        public function where($field, $op = null, $value = null)
        {
            if (is_array($field)) {
                foreach ($field as $k => $v) {
                    $this->conditions[] = [$k, '=', $v];
                }
            } elseif ($op === null) {
                $this->conditions[] = [$field, '=', $value];
            } elseif (in_array($op, ['=', '>=', '<', '>', '<=', '<>', '!='], true)) {
                $this->conditions[] = [$field, $op, $value];
            } else {
                $this->conditions[] = [$field, '=', $op];
            }
            return $this;
        }

        /** 记录排序要求（仅实现 id DESC） */
        public function order($field, $direction = 'ASC')
        {
            $this->orderDesc = strtolower($direction) === 'desc';
            return $this;
        }

        /** 记录查询条数上限 */
        public function limit($offset, $length = null)
        {
            if ($length === null) {
                $this->limit = (int)$offset;
            } else {
                $this->limitOffset = (int)$offset;
                $this->limit = (int)$length;
            }
            return $this;
        }

        /** 记录行锁调用并计数 */
        public function lock($lock = true)
        {
            self::$lockCalls++;
            return $this;
        }

        /** 记录待自增字段，随 update 一并生效 */
        public function inc($field, $step = 1)
        {
            $this->incField = $field;
            return $this;
        }

        /** 过滤出满足全部条件的行下标 */
        public function matched()
        {
            $table = $this->store::$table;
            $ids = [];
            foreach ($table as $idx => $row) {
                $ok = true;
                foreach ($this->conditions as $cond) {
                    list($f, $op, $v) = $cond;
                    $cell = $row[$f] ?? null;
                    if ($op === '=' && $cell != $v) {
                        $ok = false;
                    } elseif ($op === '>=' && !($cell >= $v)) {
                        $ok = false;
                    } elseif ($op === '<' && !($cell < $v)) {
                        $ok = false;
                    }
                    if (!$ok) {
                        break;
                    }
                }
                if ($ok) {
                    $ids[] = $idx;
                }
            }
            return $ids;
        }

        /** 按条件取单条，支持 id 倒序取最新 */
        public function find()
        {
            $ids = $this->matched();
            if (!$ids) {
                return null;
            }
            if ($this->orderDesc) {
                rsort($ids);
            }
            $idx = $ids[0];
            return new \VerifyCodeRow($this->store::$table[$idx], $this->store);
        }

        /** 统计满足条件的行数 */
        public function count()
        {
            return count($this->matched());
        }

        /** 对满足条件的行应用自增与字段更新 */
        public function update($data = [])
        {
            if (isset($data['code']) && !empty($GLOBALS['skipConsume'])) {
                return 0;
            }
            $ids = $this->matched();
            foreach ($ids as $idx) {
                if ($this->incField !== null) {
                    $this->store::$table[$idx][$this->incField] = ($this->store::$table[$idx][$this->incField] ?? 0) + 1;
                }
                foreach ($data as $k => $v) {
                    $this->store::$table[$idx][$k] = $v;
                }
            }
            return count($ids);
        }

        /** 删除满足条件的行 */
        public function delete()
        {
            $ids = $this->matched();
            if ($this->orderDesc) {
                rsort($ids);
            }
            if ($this->limit !== null) {
                $ids = array_slice($ids, $this->limitOffset, $this->limit);
            }
            foreach (array_reverse($ids) as $idx) {
                array_splice($this->store::$table, $idx, 1);
            }
            return count($ids);
        }

        /** TP8 兼容：setInc 即时自增 */
        public function setInc($field, $step = 1)
        {
            foreach ($this->matched() as $idx) {
                $this->store::$table[$idx][$field] = ($this->store::$table[$idx][$field] ?? 0) + $step;
            }
            return true;
        }
    }

    /** 短信验证码表内存桩 */
    class Sms
    {
        /** @var array 行数据列表 */
        public static $table = [];
        /** @var array|null 事务快照 */
        public static $snapshot = null;

        /** 开启查询 */
        public static function where($field, $op = null, $value = null)
        {
            $q = new VerifyQuery(Sms::class);
            return $q->where($field, $op, $value);
        }

        /** 新增记录并返回行对象（times 默认 0 对齐表结构） */
        public static function create($data)
        {
            $data['times'] = $data['times'] ?? 0;
            $data['id'] = self::$table ? max(array_column(self::$table, 'id')) + 1 : 1;
            self::$table[] = $data;
            return new \VerifyCodeRow($data, Sms::class);
        }

        /** 清空内存表与快照 */
        public static function reset()
        {
            self::$table = [];
            self::$snapshot = null;
        }

        /** 生成事务快照 */
        public static function snapshot()
        {
            self::$snapshot = self::$table;
        }

        /** 回滚到事务快照 */
        public static function restore()
        {
            if (self::$snapshot !== null) {
                self::$table = self::$snapshot;
                self::$snapshot = null;
            }
        }
    }

    /** 邮箱验证码表内存桩 */
    class Ems
    {
        /** @var array 行数据列表 */
        public static $table = [];
        /** @var array|null 事务快照 */
        public static $snapshot = null;

        /** 开启查询 */
        public static function where($field, $op = null, $value = null)
        {
            $q = new VerifyQuery(Ems::class);
            return $q->where($field, $op, $value);
        }

        /** 新增记录并返回行对象（times 默认 0 对齐表结构） */
        public static function create($data)
        {
            $data['times'] = $data['times'] ?? 0;
            $data['id'] = self::$table ? max(array_column(self::$table, 'id')) + 1 : 1;
            self::$table[] = $data;
            return new \VerifyCodeRow($data, Ems::class);
        }

        /** 清空内存表与快照 */
        public static function reset()
        {
            self::$table = [];
            self::$snapshot = null;
        }

        /** 生成事务快照 */
        public static function snapshot()
        {
            self::$snapshot = self::$table;
        }

        /** 回滚到事务快照 */
        public static function restore()
        {
            if (self::$snapshot !== null) {
                self::$table = self::$snapshot;
                self::$snapshot = null;
            }
        }
    }
}

namespace think\facade {

    /** 数据库桩：事务以内存快照模拟，commit 可注入失败验证回滚 */
    class Db
    {
        /** @var bool 注入 commit 失败 */
        public static $failCommit = false;
        /** @var bool 是否处于事务中 */
        public static $inTrans = false;

        /** 开启事务：快照两张验证码表 */
        public static function startTrans()
        {
            \app\common\model\Sms::snapshot();
            \app\common\model\Ems::snapshot();
            self::$inTrans = true;
            $GLOBALS['opLog'][] = 'trans:start';
        }

        /** 提交事务：可注入失败以验证 catch 回滚 */
        public static function commit()
        {
            $GLOBALS['opLog'][] = 'trans:commit';
            if (self::$failCommit) {
                throw new \RuntimeException('commit failed');
            }
            \app\common\model\Sms::$snapshot = null;
            \app\common\model\Ems::$snapshot = null;
            self::$inTrans = false;
        }

        /** 回滚事务：恢复快照 */
        public static function rollback()
        {
            $GLOBALS['opLog'][] = 'trans:rollback';
            \app\common\model\Sms::restore();
            \app\common\model\Ems::restore();
            self::$inTrans = false;
        }

        /** 返回连接桩 */
        public static function connect()
        {
            return new DbConnection();
        }

        /** 重置状态 */
        public static function reset()
        {
            self::$failCommit = false;
            self::$inTrans = false;
            DbConnection::$denyPurgeLock = false;
        }
    }

    /** 连接桩：GET_LOCK 默认成功，可注入失败 */
    class DbConnection
    {
        /** @var bool 注入锁获取失败 */
        public static $lockFail = false;

        /** @var bool 仅注入全局清理锁获取失败 */
        public static $denyPurgeLock = false;

        /** 返回库配置（库名/前缀） */
        public function getConfig($name)
        {
            return $name === 'database' ? 'test_db' : 'im_';
        }

        /** 模拟 GET_LOCK/RELEASE_LOCK 查询结果 */
        public function query($sql, $params = [], $fetch = false)
        {
            if (self::$denyPurgeLock && isset($params[0]) && strpos((string)$params[0], ':purge:') !== false) {
                return [['acquired' => 0]];
            }
            return [['acquired' => self::$lockFail ? 0 : 1]];
        }
    }

    /** 事件桩：记录触发并可按事件名注入返回值或监听异常 */
    class Event
    {
        /** @var array 已触发事件记录 [名称, 数据] */
        public static $fired = [];
        /** @var array 事件名 => 注入返回值 */
        public static $results = [];
        /** @var array 事件名 => 各次触发的 once 实参记录 */
        public static $onceFlags = [];
        /** @var array 事件名 => 注入的监听异常实例 */
        public static $throw = [];

        /** 记录触发并返回预设值（可注入监听异常） */
        public static function trigger($name, $data = null, $once = false)
        {
            self::$fired[] = [$name, $data];
            self::$onceFlags[$name][] = $once;
            $GLOBALS['opLog'][] = 'event:' . $name;
            if (!empty(self::$throw[$name])) {
                throw self::$throw[$name];
            }
            return self::$results[$name] ?? null;
        }

        /** 始终声明已有监听，避免验证码库注册默认邮件监听 */
        public static function hasListener($name)
        {
            return true;
        }

        /** 接收监听注册但不执行 */
        public static function listen($name, $closure = null)
        {
        }

        /** 清空记录与预设 */
        public static function reset()
        {
            self::$fired = [];
            self::$results = [];
            self::$onceFlags = [];
            self::$throw = [];
        }
    }
}

namespace {

    /** 验证码行对象桩：数组式访问与按主键删除 */
    class VerifyCodeRow implements \ArrayAccess
    {
        /** @var array 行数据 */
        public $data = [];
        /** @var string 宿主表类名 */
        public $store = '';

        public function __construct($data, $store = '')
        {
            $this->data = $data;
            $this->store = $store;
        }

        public function offsetExists($offset)
        {
            return isset($this->data[$offset]);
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

        /** 属性式读取（发送失败回退 delete 前不受影响） */
        public function __get($name)
        {
            return $this->data[$name] ?? null;
        }

        /** 按主键值从内存表删除（索引可能漂移故遍历匹配） */
        public function delete()
        {
            foreach ($this->store::$table as $i => $row) {
                if (($row['id'] ?? null) === ($this->data['id'] ?? null)) {
                    array_splice($this->store::$table, $i, 1);
                    return true;
                }
            }
            return false;
        }
    }

    /** 请求桩：仅提供发送限流所需的 ip() */
    class VerifyTestRequest
    {
        /** @var string 当前模拟IP */
        public static $ip = '127.0.0.1';

        /** 返回模拟IP */
        public function ip()
        {
            return self::$ip;
        }
    }

    /** 返回请求桩 */
    function request()
    {
        return new VerifyTestRequest();
    }

    /** 配置桩：返回默认值，验证码长度走库内缺省 6 位 */
    function config($name = null, $default = null)
    {
        return $default;
    }

    /** 语言桩：原样返回键名 */
    function __($name, ...$args)
    {
        return $name;
    }

    $root = dirname(__DIR__, 2);
    require $root . '/extend/util/Random.php';
    require $root . '/app/common/library/Sms.php';
    require $root . '/app/common/library/Ems.php';

    $total = $failures = 0;

    /** 断言并输出单用例结果 */
    function assertCase($name, $cond)
    {
        global $total, $failures;
        $total++;
        echo ($cond ? 'PASS' : 'FAIL') . '  ' . $name . PHP_EOL;
        if (!$cond) {
            $failures++;
        }
    }

    /** 取指定目标与事件下最新一条记录（原始数组或 null） */
    function lastRow($model, $contact, $event, $field)
    {
        $found = null;
        foreach ($model::$table as $row) {
            if (($row[$field] ?? null) == $contact && ($row['event'] ?? null) === $event) {
                if ($found === null || $row['id'] > $found['id']) {
                    $found = $row;
                }
            }
        }
        return $found;
    }

    /** 判断是否存在指定目标+事件+明文码的记录 */
    function hasRow($model, $field, $contact, $event, $code)
    {
        foreach ($model::$table as $row) {
            if (($row[$field] ?? null) == $contact && ($row['event'] ?? null) === $event && ($row['code'] ?? null) === $code) {
                return true;
            }
        }
        return false;
    }

    /**
     * 运行单个验证码库的完整场景集（Sms 与 Ems 逻辑同构，参数化复跑）
     * @param string $lib        库类名
     * @param string $model      模型类名
     * @param string $prefix     事件前缀（sms/ems）
     * @param string $field      联系方式字段名（mobile/email）
     * @param callable $contact  序号 => 联系地址生成器
     */
    function runSuite($lib, $model, $prefix, $field, $contact)
    {
        $sendEvent = $prefix . '_send';

        // 场景1：发送间隔（含消费后仍生效）
        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Db::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(1);
        $ok = $lib::send($c1, null, 'register');
        assertCase("[{$prefix}]1.1 首次发送成功并入库", $ok === true && count($model::$table) === 1);
        $ok = $lib::send($c1, null, 'register');
        assertCase("[{$prefix}]1.2 60秒内重复发送被拦截", $ok === false && count($model::$table) === 1);
        $row = lastRow($model, $c1, 'register', $field);
        $code = $row['code'];
        $consumed = $lib::check($c1, $code, 'register', true);
        $ok = $lib::send($c1, null, 'register');
        assertCase("[{$prefix}]1.3 消费后立即重发仍受间隔限制（配额行保留）", $consumed === true && $ok === false && count($model::$table) === 1);
        $model::$table[0]['createtime'] -= 61;
        $ok = $lib::send($c1, null, 'register');
        assertCase("[{$prefix}]1.4 超过间隔后可再次发送", $ok === true && count($model::$table) === 2);

        // 场景2：每小时IP配额
        $model::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $results = [];
        foreach (range(1, 6) as $n) {
            $results[] = $lib::send($contact($n + 10), null, 'register');
        }
        assertCase("[{$prefix}]2.1 同IP第六次发送被配额拦截", $results === [true, true, true, true, true, false] && count($model::$table) === 5);
        $model::reset();
        for ($n = 1; $n <= 3; $n++) {
            $cn = $contact($n + 30);
            $lib::send($cn, null, 'register');
            $row = lastRow($model, $cn, 'register', $field);
            $lib::check($cn, $row['code'], 'register', true);
        }
        $r4 = $lib::send($contact(34), null, 'register');
        $r5 = $lib::send($contact(35), null, 'register');
        $r6 = $lib::send($contact(36), null, 'register');
        assertCase("[{$prefix}]2.2 已消费记录仍计入每小时IP配额", $r4 === true && $r5 === true && $r6 === false);
        VerifyTestRequest::$ip = '1.2.3.4';
        $ok = $lib::send($contact(36), null, 'register');
        assertCase("[{$prefix}]2.3 更换IP后配额独立计算", $ok === true);
        VerifyTestRequest::$ip = '5.6.7.8';
        \think\facade\DbConnection::$lockFail = true;
        $ok = $lib::send($contact(40), null, 'register');
        \think\facade\DbConnection::$lockFail = false;
        VerifyTestRequest::$ip = '127.0.0.1';
        assertCase("[{$prefix}]2.4 获取发送锁失败时发送失败且不落库", $ok === false && lastRow($model, $contact(40), 'register', $field) === null);

        // 场景3：锁定记录单次原子消费
        $model::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(50);
        $lib::send($c1, null, 'register');
        $row = lastRow($model, $c1, 'register', $field);
        $code = $row['code'];
        $ok = $lib::check($c1, $code, 'register', true);
        $row = lastRow($model, $c1, 'register', $field);
        assertCase("[{$prefix}]3.1 首次校验通过即消费", $ok === true);
        assertCase("[{$prefix}]3.2 消费后记录保留且明文码被作废", $row !== null && $row['code'] !== $code && strlen((string)$row['code']) === 10);
        $ok = $lib::check($c1, $code, 'register', true);
        assertCase("[{$prefix}]3.3 同一验证码二次校验被拒绝", $ok === false);

        assertCase("[{$prefix}] 作废标记不得作为验证码", !$lib::check($c1, $row['code'], 'register', true));
        $model::reset();
        $lib::send($c1, null, 'register');
        $code = lastRow($model, $c1, 'register', $field)['code'];
        $GLOBALS['skipConsume'] = true;
        $failed = $lib::check($c1, $code, 'register', true);
        $GLOBALS['skipConsume'] = false;
        assertCase("[{$prefix}] 消费未写入时拒绝并回滚", !$failed && lastRow($model, $c1, 'register', $field)['times'] === 0);

        // 场景4：预检（flush=false）不消费
        $model::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(60);
        $lib::send($c1, null, 'register');
        $row = lastRow($model, $c1, 'register', $field);
        $code = $row['code'];
        $ok = $lib::check($c1, $code, 'register');
        $row2 = lastRow($model, $c1, 'register', $field);
        assertCase("[{$prefix}]4.1 预检通过且不消费明文码", $ok === true && $row2['code'] === $code);
        $ok = $lib::check($c1, $code, 'register', true);
        assertCase("[{$prefix}]4.2 预检后仍可正式消费", $ok === true);

        // 场景5：重发交错
        $model::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(70);
        $lib::send($c1, null, 'register');
        $oldCode = lastRow($model, $c1, 'register', $field)['code'];
        $model::$table[0]['createtime'] -= 61;
        $lib::send($c1, null, 'register');
        $newCode = lastRow($model, $c1, 'register', $field)['code'];
        assertCase("[{$prefix}]5.1 重发生成独立新码", $newCode !== $oldCode && count($model::$table) === 2);
        $ok = $lib::check($c1, $newCode, 'register', true);
        $after = lastRow($model, $c1, 'register', $field);
        assertCase("[{$prefix}]5.2 校验消费的是最新码且旧码行不被波及", $ok === true && $after['code'] !== $newCode && count($model::$table) === 2);
        $ok = $lib::check($c1, $oldCode, 'register', true);
        assertCase("[{$prefix}]5.3 旧码在新码消费后不可再用", $ok === false);
        // 消费之后交错插入的新记录不受此前消费影响
        $model::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $lib::send($c1, null, 'register');
        $code = lastRow($model, $c1, 'register', $field)['code'];
        $lib::check($c1, $code, 'register', true);
        $model::create([$field => $c1, 'event' => 'register', 'code' => '999999', 'ip' => '127.0.0.1', 'times' => 0, 'createtime' => time()]);
        $ok = $lib::check($c1, '999999', 'register', true);
        assertCase("[{$prefix}]5.4 交错新插入的记录不受此前消费影响", $ok === true);

        // 场景6：过期作废与配额窗口清理
        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(80);
        $lib::send($c1, null, 'register');
        $code = lastRow($model, $c1, 'register', $field)['code'];
        $model::$table[0]['createtime'] -= 121;
        $ok = $lib::check($c1, $code, 'register', true);
        $row = lastRow($model, $c1, 'register', $field);
        assertCase("[{$prefix}]6.1 过期验证码校验失败", $ok === false);
        assertCase("[{$prefix}]6.2 过期作废保留行且明文码已作废", $row !== null && $row['code'] !== $code);
        assertCase("[{$prefix}]6.3 过期触发作废事件", in_array([$prefix . '_flush', null], \think\facade\Event::$fired, true));
        $model::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(81);
        $lib::send($c1, null, 'register');
        $model::$table[0]['createtime'] -= 3700;
        $lib::send($c1, null, 'register');
        $freshCode = lastRow($model, $c1, 'register', $field)['code'];
        $lib::flush($c1, 'register');
        assertCase("[{$prefix}]6.4 作废清理配额窗口外旧记录且保留窗口内记录", count($model::$table) === 1 && lastRow($model, $c1, 'register', $field)['code'] !== $freshCode);

        // 场景7：错误码与校验次数上限
        $model::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(90);
        $lib::send($c1, null, 'register');
        $code = lastRow($model, $c1, 'register', $field)['code'];
        $ok = $lib::check($c1, '000000', 'register');
        $row = lastRow($model, $c1, 'register', $field);
        assertCase("[{$prefix}]7.1 错误码校验失败并计数", $ok === false && $row['times'] === 1);
        $ok = $lib::check($c1, $code, 'register', true);
        assertCase("[{$prefix}]7.2 错误尝试后正确码仍可通过", $ok === true);
        $model::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $lib::send($c1, null, 'register');
        $code = lastRow($model, $c1, 'register', $field)['code'];
        $model::$table[0]['times'] = 10;
        $ok = $lib::check($c1, $code, 'register', true);
        assertCase("[{$prefix}]7.3 超过最大校验次数后正确码也被拒绝", $ok === false);

        // 场景8：空码与非法类型输入
        $model::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(95);
        $lib::send($c1, null, 'register');
        $row = lastRow($model, $c1, 'register', $field);
        $code = $row['code'];
        $timesBefore = $row['times'];
        $allFalse = true;
        foreach (['', null, false, [], ['123456']] as $bad) {
            if ($lib::check($c1, $bad, 'register', true) !== false) {
                $allFalse = false;
            }
        }
        $row = lastRow($model, $c1, 'register', $field);
        assertCase("[{$prefix}]8.1 空码与非法类型输入全部被拒绝", $allFalse);
        assertCase("[{$prefix}]8.2 非法输入未触及记录状态", count($model::$table) === 1 && $row['times'] === $timesBefore && $row['code'] === $code);
        assertCase("[{$prefix}]8.3 空目标被拒绝", $lib::check('', '123456', 'register') === false);
        assertCase("[{$prefix}]8.4 无记录目标被拒绝", $lib::check($contact(96), '123456', 'register') === false);

        // 场景9：事件兼容
        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(100);
        $ok = $lib::send($c1, null, 'register');
        $payload = null;
        foreach (\think\facade\Event::$fired as $fired) {
            if ($fired[0] === $sendEvent) {
                $payload = $fired[1];
            }
        }
        assertCase("[{$prefix}]9.1 发送成功触发发送事件且携带记录对象", $ok === true && $payload !== null && $payload['code'] !== '' && $payload[$field] === $c1);
        $code = lastRow($model, $c1, 'register', $field)['code'];
        \think\facade\Event::$fired = [];
        $lib::get($c1, 'register');
        assertCase("[{$prefix}]9.2 读取触发获取事件", count(array_filter(\think\facade\Event::$fired, function ($fired) use ($prefix) {
            return $fired[0] === $prefix . '_get';
        })) === 1);
        \think\facade\Event::$fired = [];
        $lib::check($c1, $code, 'register', true);
        assertCase("[{$prefix}]9.3 校验成功触发校验事件", count(array_filter(\think\facade\Event::$fired, function ($fired) use ($prefix) {
            return $fired[0] === $prefix . '_check';
        })) === 1);
        $model::reset();
        \think\facade\Event::$results[$sendEvent] = false;
        $ok = $lib::send($c1, null, 'register');
        assertCase("[{$prefix}]9.4 发送事件失败时记录回退删除", $ok === false && count($model::$table) === 0);

        $failure = new \RuntimeException('send listener failed');
        \think\facade\Event::$throw[$sendEvent] = $failure;
        $caught = null;
        try {
            $lib::send($c1, null, 'register');
        } catch (\Throwable $e) {
            $caught = $e;
        }
        assertCase("[{$prefix}]9.5 发送异常撤销本次记录并保留原异常", $caught === $failure && count($model::$table) === 0);

        // 场景10：提交失败事务回滚
        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(110);
        $lib::send($c1, null, 'register');
        $code = lastRow($model, $c1, 'register', $field)['code'];
        \think\facade\Db::$failCommit = true;
        $ok = $lib::check($c1, $code, 'register', true);
        \think\facade\Db::$failCommit = false;
        $row = lastRow($model, $c1, 'register', $field);
        assertCase("[{$prefix}]10.1 提交异常时校验失败", $ok === false);
        assertCase("[{$prefix}]10.2 计数与消费均随事务回滚", $row['times'] === 0 && $row['code'] === $code);
        $ok = $lib::check($c1, $code, 'register', true);
        assertCase("[{$prefix}]10.3 回滚后原验证码仍可正常消费", $ok === true);

        // 场景11：成功消费恢复无参数作废事件，保持HEAD时序与回滚语义
        // TP6 原有方式：sms_check 不传 once 参数、ems_check 传 true（TP8 版两事件均不传，见该仓测试副本）
        $checkOnce = ($prefix === 'ems');
        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Db::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(120);
        $lib::send($c1, null, 'register');
        $code = lastRow($model, $c1, 'register', $field)['code'];
        $GLOBALS['opLog'] = [];
        $ok = $lib::check($c1, $code, 'register', true);
        $flushFired = array_values(array_filter(\think\facade\Event::$fired, function ($fired) use ($prefix) {
            return $fired[0] === $prefix . '_flush';
        }));
        assertCase("[{$prefix}]11.1 成功消费返回通过", $ok === true);
        assertCase("[{$prefix}]11.2 作废事件无参数触发恰一次", count($flushFired) === 1 && $flushFired[0][1] === null && (\think\facade\Event::$onceFlags[$prefix . '_flush'] ?? []) === [false]);
        assertCase("[{$prefix}]11.3 事件时序对齐HEAD：作废事件在提交前、校验事件在提交后", $GLOBALS['opLog'] === ['trans:start', 'event:' . $prefix . '_flush', 'trans:commit', 'event:' . $prefix . '_check']);
        assertCase("[{$prefix}]11.4 校验事件按各版原有方式触发一次", (\think\facade\Event::$onceFlags[$prefix . '_check'] ?? []) === [$checkOnce]);
        $model::$table[0]['createtime'] -= 61;
        $lib::send($c1, null, 'register');
        $code2 = lastRow($model, $c1, 'register', $field)['code'];
        \think\facade\Event::$fired = [];
        \think\facade\Event::$onceFlags = [];
        $ok = $lib::check($c1, $code2, 'register');
        assertCase("[{$prefix}]11.5 预检通过且不触发作废事件", $ok === true && empty(\think\facade\Event::$onceFlags[$prefix . '_flush']) && (\think\facade\Event::$onceFlags[$prefix . '_check'] ?? []) === [$checkOnce]);
        \think\facade\Event::$fired = [];
        \think\facade\Event::$onceFlags = [];
        $ok = $lib::check($c1, '000000', 'register', true);
        assertCase("[{$prefix}]11.6 错误码不触发作废与校验事件", $ok === false && empty(\think\facade\Event::$onceFlags[$prefix . '_flush']) && empty(\think\facade\Event::$onceFlags[$prefix . '_check']));
        $timesBefore = lastRow($model, $c1, 'register', $field)['times'];
        $GLOBALS['skipConsume'] = true;
        $ok = $lib::check($c1, $code2, 'register', true);
        $GLOBALS['skipConsume'] = false;
        $row = lastRow($model, $c1, 'register', $field);
        assertCase("[{$prefix}]11.7 消费写入失败不触发作废事件且回滚", $ok === false && empty(\think\facade\Event::$onceFlags[$prefix . '_flush']) && empty(\think\facade\Event::$onceFlags[$prefix . '_check']) && $row['times'] === $timesBefore && $row['code'] === $code2);
        \think\facade\Event::$fired = [];
        \think\facade\Event::$onceFlags = [];
        $GLOBALS['opLog'] = [];
        $timesBefore = lastRow($model, $c1, 'register', $field)['times'];
        \think\facade\Event::$throw[$prefix . '_flush'] = new \RuntimeException('flush listener failed');
        $ok = $lib::check($c1, $code2, 'register', true);
        \think\facade\Event::$throw = [];
        $row = lastRow($model, $c1, 'register', $field);
        assertCase("[{$prefix}]11.8 作废事件监听异常时校验失败且回滚", $ok === false && $GLOBALS['opLog'] === ['trans:start', 'event:' . $prefix . '_flush', 'trans:rollback'] && empty(\think\facade\Event::$onceFlags[$prefix . '_check']) && $row['times'] === $timesBefore && $row['code'] === $code2);
        \think\facade\Event::$fired = [];
        \think\facade\Event::$onceFlags = [];
        $GLOBALS['opLog'] = [];
        $timesBefore = $row['times'];
        \think\facade\Db::$failCommit = true;
        $ok = $lib::check($c1, $code2, 'register', true);
        \think\facade\Db::$failCommit = false;
        $row = lastRow($model, $c1, 'register', $field);
        assertCase("[{$prefix}]11.9 提交失败时作废事件已触发、校验事件不触发且回滚", $ok === false && (\think\facade\Event::$onceFlags[$prefix . '_flush'] ?? []) === [false] && empty(\think\facade\Event::$onceFlags[$prefix . '_check']) && $GLOBALS['opLog'] === ['trans:start', 'event:' . $prefix . '_flush', 'trans:commit', 'trans:rollback'] && $row['times'] === $timesBefore && $row['code'] === $code2);

        // 场景12：发送按全局范围清理配额窗口外旧记录，不误伤窗口内记录
        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Db::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(130);
        $other1 = $contact(131);
        $other2 = $contact(132);
        $lib::send($c1, null, 'register');
        $code = lastRow($model, $c1, 'register', $field)['code'];
        $lib::check($c1, $code, 'register', true);
        $model::$table[0]['createtime'] -= 3700;
        $model::create([$field => $other1, 'event' => 'register', 'code' => '111111', 'ip' => '127.0.0.1', 'times' => 0, 'createtime' => time()]);
        $model::create([$field => $other2, 'event' => 'register', 'code' => '444444', 'ip' => '127.0.0.1', 'times' => 0, 'createtime' => time() - 3700]);
        $model::create([$field => $c1, 'event' => 'login', 'code' => '222222', 'ip' => '127.0.0.1', 'times' => 0, 'createtime' => time() - 3700]);
        $model::create([$field => $c1, 'event' => 'register', 'code' => '333333', 'ip' => '127.0.0.1', 'times' => 0, 'createtime' => time() - 3500]);
        $ok = $lib::send($c1, null, 'register');
        $ownRows = count(array_filter($model::$table, function ($row) use ($c1, $field) {
            return ($row[$field] ?? null) == $c1 && ($row['event'] ?? null) === 'register';
        }));
        assertCase("[{$prefix}]12.1 触发清理的发送成功", $ok === true);
        assertCase("[{$prefix}]12.2 该接收方窗口外旧记录被清理且仅保留窗口内记录", $ownRows === 2);
        assertCase("[{$prefix}]12.3 窗口内交错新码明文保留", hasRow($model, $field, $c1, 'register', '333333'));
        assertCase("[{$prefix}]12.4 他方窗口外旧记录被全局清理且窗口内记录保留", !hasRow($model, $field, $other2, 'register', '444444') && !hasRow($model, $field, $c1, 'login', '222222') && hasRow($model, $field, $other1, 'register', '111111'));
        assertCase("[{$prefix}]12.5 清理发送后60秒间隔仍生效", $lib::send($c1, null, 'register') === false);

        // 场景13：冻结时钟验证单次清理时间边界临界点
        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Db::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(140);
        $GLOBALS['fakeNow'] = time();
        $lib::send($c1, null, 'register');
        $code = lastRow($model, $c1, 'register', $field)['code'];
        $lib::check($c1, $code, 'register', true);
        $model::$table[0]['createtime'] -= 3600;
        $ok = $lib::send($c1, null, 'register');
        assertCase("[{$prefix}]13.1 恰在窗口边界的记录被保留不误删", $ok === true && count($model::$table) === 2);
        $model::reset();
        $lib::send($c1, null, 'register');
        $code = lastRow($model, $c1, 'register', $field)['code'];
        $lib::check($c1, $code, 'register', true);
        $model::$table[0]['createtime'] -= 3601;
        $ok = $lib::send($c1, null, 'register');
        assertCase("[{$prefix}]13.2 窗口外1秒的记录发送时被清理", $ok === true && count($model::$table) === 1);
        $model::reset();
        $lib::send($c1, null, 'register');
        $model::$table[0]['createtime'] -= 3600;
        $lib::flush($c1, 'register');
        assertCase("[{$prefix}]13.3 作废清理在边界临界点保留记录仅作废明文", count($model::$table) === 1 && lastRow($model, $c1, 'register', $field)['times'] === 10);
        $model::reset();
        $lib::send($c1, null, 'register');
        $model::$table[0]['createtime'] -= 3601;
        $lib::flush($c1, 'register');
        assertCase("[{$prefix}]13.4 作废清理删除窗口外1秒的记录", count($model::$table) === 0);
        $GLOBALS['fakeNow'] = null;

        // 场景14：五轮隔时发送消费不累积配额窗口外过期行
        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Db::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $c1 = $contact(150);
        $allOk = true;
        $maxRows = 0;
        for ($round = 1; $round <= 5; $round++) {
            if ($round > 1) {
                foreach ($model::$table as $i => $row) {
                    $model::$table[$i]['createtime'] -= 3700;
                }
            }
            $sent = $lib::send($c1, null, 'register');
            $code = lastRow($model, $c1, 'register', $field)['code'];
            $consumed = $lib::check($c1, $code, 'register', true);
            $allOk = $allOk && $sent && $consumed;
            $maxRows = max($maxRows, count($model::$table));
        }
        assertCase("[{$prefix}]14.1 五轮隔时发送与成功消费全部通过", $allOk);
        assertCase("[{$prefix}]14.2 过期行不随轮次累积（峰值与终态均单行）", $maxRows === 1 && count($model::$table) === 1);

        // 场景15：跨收件人全局清理消费残留、有效期保留、有界分批与清理锁容错
        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Db::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $GLOBALS['fakeNow'] = time();
        $cA = $contact(160);
        $cB = $contact(161);
        $lib::send($cA, null, 'register');
        $codeA = lastRow($model, $cA, 'register', $field)['code'];
        $consumedA = $lib::check($cA, $codeA, 'register', true);
        foreach ($model::$table as $i => $row) {
            if (($row[$field] ?? null) == $cA) {
                $model::$table[$i]['createtime'] -= 3601;
            }
        }
        $okB = $lib::send($cB, null, 'register');
        assertCase(
            "[{$prefix}]15.1 另一收件人发送时清理已消费且不再发送的过期记录",
            $consumedA && $okB && lastRow($model, $cA, 'register', $field) === null && lastRow($model, $cB, 'register', $field) !== null
        );

        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Db::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $expireProp = new \ReflectionProperty($lib, 'expire');
        $expireProp->setAccessible(true);
        $oldExpire = $expireProp->getValue();
        $expireProp->setValue(null, 7200);
        $cC = $contact(162);
        $lib::send($cC, null, 'register');
        $codeC = lastRow($model, $cC, 'register', $field)['code'];
        $model::$table[0]['createtime'] -= 5000;
        $okD = $lib::send($contact(163), null, 'register');
        assertCase(
            "[{$prefix}]15.2 超过1小时但仍在有效期内的记录保留",
            $okD && hasRow($model, $field, $cC, 'register', $codeC)
        );
        $lib::flush($cC, 'register');
        $stillC = lastRow($model, $cC, 'register', $field);
        assertCase(
            "[{$prefix}]15.2b 作废清理同样保留仍有效记录仅作废明文",
            $stillC !== null && $stillC['code'] !== $codeC && $stillC['times'] === 10
        );
        $expireProp->setValue(null, $oldExpire);

        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Db::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $cE = $contact(164);
        $cF = $contact(165);
        $cG = $contact(166);
        $model::create([$field => $cE, 'event' => 'register', 'code' => '111111', 'ip' => '10.0.0.1', 'times' => 0, 'createtime' => time() - 3600]);
        $model::create([$field => $cF, 'event' => 'register', 'code' => '222222', 'ip' => '10.0.0.2', 'times' => 0, 'createtime' => time() - 3601]);
        $okG = $lib::send($cG, null, 'register');
        assertCase(
            "[{$prefix}]15.3 跨收件人清理保留窗口边界并删除窗口外记录",
            $okG && hasRow($model, $field, $cE, 'register', '111111') && !hasRow($model, $field, $cF, 'register', '222222')
        );

        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Db::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        $batchProp = new \ReflectionProperty($lib, 'purgeBatchSize');
        $batchProp->setAccessible(true);
        $maxBatchProp = new \ReflectionProperty($lib, 'purgeMaxBatches');
        $maxBatchProp->setAccessible(true);
        $batchSize = (int)$batchProp->getValue();
        $maxBatches = (int)$maxBatchProp->getValue();
        $backlog = $batchSize * $maxBatches + 25;
        $recent = $contact(170);
        $model::create([$field => $recent, 'event' => 'register', 'code' => '000001', 'ip' => '10.9.9.9', 'times' => 0, 'createtime' => time() - 3599]);
        for ($i = 0; $i < $backlog; $i++) {
            $model::create([$field => $contact(1000 + $i), 'event' => 'register', 'code' => '000000', 'ip' => '10.9.9.9', 'times' => 0, 'createtime' => time() - 3700]);
        }
        $okFirst = $lib::send($contact(171), null, 'register');
        $expiredRemaining = count(array_filter($model::$table, function ($row) use ($recent, $field) {
            return ($row[$field] ?? null) != $recent && ($row['createtime'] ?? 0) < time() - 3600;
        }));
        assertCase(
            "[{$prefix}]15.4 单次发送全局清理有界分批，不一次清空积压",
            $okFirst && $expiredRemaining === $backlog - $batchSize * $maxBatches
        );
        $okSecond = $lib::send($contact(172), null, 'register');
        $expiredRemaining2 = count(array_filter($model::$table, function ($row) use ($recent, $field) {
            return ($row[$field] ?? null) != $recent && ($row['createtime'] ?? 0) < time() - 3600;
        }));
        assertCase(
            "[{$prefix}]15.5 后续发送继续清理积压且保留窗口内记录",
            $okSecond && $expiredRemaining2 === 0 && hasRow($model, $field, $recent, 'register', '000001')
        );

        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Db::reset();
        \think\facade\Event::$results[$sendEvent] = true;
        \think\facade\DbConnection::$denyPurgeLock = true;
        $oldRecipient = $contact(180);
        $model::create([$field => $oldRecipient, 'event' => 'register', 'code' => '123456', 'ip' => '10.2.2.2', 'times' => 0, 'createtime' => time() - 3700]);
        $okLock = $lib::send($contact(181), null, 'register');
        \think\facade\DbConnection::$denyPurgeLock = false;
        assertCase(
            "[{$prefix}]15.6 全局清理锁被占用时跳过清理且发送不受影响",
            $okLock && hasRow($model, $field, $oldRecipient, 'register', '123456') && lastRow($model, $contact(181), 'register', $field) !== null
        );

        $model::reset();
        \think\facade\Event::reset();
        \think\facade\Db::reset();
        $flushOld = $contact(182);
        $flushRecent = $contact(183);
        $model::create([$field => $flushOld, 'event' => 'register', 'code' => '123456', 'ip' => '10.3.3.3', 'times' => 0, 'createtime' => time() - 3701]);
        $model::create([$field => $flushRecent, 'event' => 'register', 'code' => '654321', 'ip' => '10.3.3.4', 'times' => 0, 'createtime' => time() - 3599]);
        $lib::flush($contact(184), 'register');
        assertCase(
            "[{$prefix}]15.7 作废操作同样跨收件人清理过期记录并保留窗口内记录",
            !hasRow($model, $field, $flushOld, 'register', '123456') && hasRow($model, $field, $flushRecent, 'register', '654321')
        );
        $GLOBALS['fakeNow'] = null;
    }

    runSuite('app\\common\\library\\Sms', 'app\\common\\model\\Sms', 'sms', 'mobile', function ($n) {
        return '138' . sprintf('%08d', $n);
    });
    runSuite('app\\common\\library\\Ems', 'app\\common\\model\\Ems', 'ems', 'email', function ($n) {
        return 'user' . $n . '@test.example';
    });

    echo PHP_EOL . 'PHP ' . PHP_VERSION . '  通过 ' . ($total - $failures) . '/' . $total . '  失败 ' . $failures . PHP_EOL;
    exit($failures > 0 ? 1 : 0);
}
