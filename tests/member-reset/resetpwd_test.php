<?php
/**
 * 会员密码重置隔离测试（内存桩，无数据库/框架依赖）
 * 覆盖：匿名重置、登录A重置B、停用账号、预检ID锁定与联系方式转绑防护、
 *       校验期间转绑/删除/停用、无效验证码、令牌清理失败、密码保存失败、
 *       弱密码、参数缺失、字段白名单与目标ID校验。
 * 运行：php tests/member-reset/resetpwd_test.php
 */

namespace app\common\controller {

    /** 测试桩：以异常中断代替 HTTP 响应，便于断言分支走向 */
    class Api
    {
        /** @var object 请求桩 */
        public $request;
        /** @var object 会员认证器 */
        public $auth;

        public function __construct()
        {
            $this->request = new \ResetTestRequest();
            $this->auth = new \app\common\library\Auth();
        }

        public function initialize()
        {
        }

        public function error(...$args)
        {
            throw new \ResetTestHalt('error', $args[0]);
        }

        public function success(...$args)
        {
            throw new \ResetTestHalt('success', $args[0], $args[1] ?? []);
        }
    }
}

namespace app\common\library {

    /** 测试桩：记录调用并按预设返回校验结果 */
    class Sms
    {
        public static $checkResult = true;
        public static $calls = [];
        /** @var callable|null 校验时注入的并发竞态模拟钩子 */
        public static $onCheck = null;

        public static function check($mobile, $code, $event = 'default', $flush = false)
        {
            self::$calls[] = ['check', [$mobile, $code, $event, $flush]];
            if (self::$onCheck) {
                (self::$onCheck)();
            }
            return self::$checkResult;
        }

        public static function flush($mobile, $event = 'default')
        {
            self::$calls[] = ['flush', [$mobile, $event]];
            return true;
        }

        public static function reset()
        {
            self::$checkResult = true;
            self::$calls = [];
            self::$onCheck = null;
        }
    }

    /** 测试桩：同 Sms */
    class Ems
    {
        public static $checkResult = true;
        public static $calls = [];
        /** @var callable|null 校验时注入的并发竞态模拟钩子 */
        public static $onCheck = null;

        public static function check($email, $code, $event = 'default', $flush = false)
        {
            self::$calls[] = ['check', [$email, $code, $event, $flush]];
            if (self::$onCheck) {
                (self::$onCheck)();
            }
            return self::$checkResult;
        }

        public static function flush($email, $event = 'default')
        {
            self::$calls[] = ['flush', [$email, $event]];
            return true;
        }

        public static function reset()
        {
            self::$checkResult = true;
            self::$calls = [];
            self::$onCheck = null;
        }
    }

    /** 测试桩：记录令牌操作，支持预设 clear 失败 */
    class Token
    {
        public static $clearResults = [];
        public static $clearCalls = [];
        public static $setCalls = [];
        public static $deleteCalls = [];

        public static function clear($token = null)
        {
            self::$clearCalls[] = $token;
            if (is_numeric($token) && isset(self::$clearResults[$token])) {
                return self::$clearResults[$token];
            }
            return true;
        }

        public static function set($token, $user_id, $expire = null)
        {
            self::$setCalls[] = [$token, $user_id];
            return true;
        }

        public static function delete($token)
        {
            self::$deleteCalls[] = $token;
            return true;
        }

        public static function get($token)
        {
            return [];
        }

        public static function reset()
        {
            self::$clearResults = [];
            self::$clearCalls = [];
            self::$setCalls = [];
            self::$deleteCalls = [];
        }
    }
}

namespace app\common\model {

    use think\facade\Db;

    /** 测试桩：内存用户表与行对象，save 即时生效并记录事务日志供回滚 */
    class User
    {
        /** @var array 行对象列表，键为会员ID */
        public static $table = [];
        /** @var array 预设保存失败的会员ID => true */
        public static $saveFail = [];

        public $id;
        public $username = '';
        public $nickname = '';
        public $mobile = '';
        public $email = '';
        public $status = 'normal';
        public $loginfailure = 0;
        public $password = '';
        public $salt = '';

        public function __construct($row = [])
        {
            foreach ($row as $k => $v) {
                $this->$k = $v;
            }
        }

        public static function getByMobile($mobile)
        {
            return self::scan('mobile', $mobile);
        }

        public static function getByEmail($email)
        {
            // 模拟默认排序规则下的 ASCII 邮箱查询。
            foreach (self::$table as $user) {
                if (strcasecmp($user->email, $email) === 0) {
                    return $user;
                }
            }
            return null;
        }

        public static function getByUsername($username)
        {
            return self::scan('username', $username);
        }

        public static function getByNickname($nickname)
        {
            return self::scan('nickname', $nickname);
        }

        public static function where($field, $value)
        {
            return new UserQuery([[$field, $value]]);
        }

        public static function scan($field, $value)
        {
            foreach (self::$table as $row) {
                if ($row->$field == $value) {
                    return $row;
                }
            }
            return null;
        }

        public function save($data)
        {
            if (isset(self::$saveFail[$this->id])) {
                return false;
            }
            Db::journalSave($this, $data);
            foreach ($data as $k => $v) {
                $this->$k = $v;
            }
            return true;
        }

        public static function reset()
        {
            self::$table = [];
            self::$saveFail = [];
        }
    }

    /** 测试桩：记录加锁调用的最小查询对象 */
    class UserQuery
    {
        public static $lockCalls = 0;
        private $conditions;

        public function __construct($conditions)
        {
            $this->conditions = $conditions;
        }

        public function lock($lock = true)
        {
            self::$lockCalls++;
            return $this;
        }

        public function find()
        {
            foreach (User::$table as $row) {
                $match = true;
                foreach ($this->conditions as $cond) {
                    list($field, $value) = $cond;
                    if (!($row->$field == $value)) {
                        $match = false;
                        break;
                    }
                }
                if ($match) {
                    return $row;
                }
            }
            return null;
        }

        public static function reset()
        {
            self::$lockCalls = 0;
        }
    }
}

namespace think\facade {

    /** 测试桩：闭包即时执行，异常时按事务日志逆序回滚 */
    class Db
    {
        public static $journal = [];

        public static function transaction(callable $closure)
        {
            $start = count(self::$journal);
            try {
                return $closure();
            } catch (\Throwable $e) {
                for ($i = count(self::$journal) - 1; $i >= $start; $i--) {
                    $entry = self::$journal[$i];
                    foreach ($entry['snapshot'] as $k => $v) {
                        $entry['obj']->$k = $v;
                    }
                }
                array_splice(self::$journal, $start);
                throw $e;
            }
        }

        public static function journalSave($obj, $data)
        {
            $snapshot = [];
            foreach ($data as $k => $v) {
                $snapshot[$k] = $obj->$k ?? null;
            }
            self::$journal[] = ['obj' => $obj, 'snapshot' => $snapshot];
        }

        public static function reset()
        {
            self::$journal = [];
        }
    }

    class Event
    {
        public static $fired = [];

        public static function trigger($event, $data = null, $once = false)
        {
            self::$fired[] = [$event, $data];
            return null;
        }

        public static function reset()
        {
            self::$fired = [];
        }
    }

    class Log
    {
        public static $errors = [];

        public static function error($msg, ...$rest)
        {
            self::$errors[] = $msg;
        }

        public static function reset()
        {
            self::$errors = [];
        }
    }

    class Config
    {
        public static $data = ['rocket' => ['usercenter' => true], 'token' => ['expire' => 2592000]];

        public static function get($name = null, $value = null)
        {
            $cur = self::$data;
            foreach (explode('.', $name) as $seg) {
                if (!is_array($cur) || !array_key_exists($seg, $cur)) {
                    return $value;
                }
                $cur = $cur[$seg];
            }
            return $cur;
        }
    }

    /** 测试桩：仅覆盖重置流程用到的校验规则 */
    class Validate
    {
        public static function is($value, $rule)
        {
            if ($rule === 'email') {
                return (bool)filter_var($value, FILTER_VALIDATE_EMAIL);
            }
            return false;
        }

        public static function regex($value, $rule)
        {
            return (bool)preg_match('#' . $rule . '#', (string)$value);
        }

        public static function check($data, $rules)
        {
            foreach ($rules as $field => $ruleStr) {
                $value = $data[$field] ?? null;
                foreach (explode('|', $ruleStr) as $rule) {
                    if ($rule === 'require') {
                        if ($value === null || $value === '') {
                            return false;
                        }
                    } elseif (strpos($rule, 'regex:') === 0) {
                        $expr = substr($rule, 6);
                        if (!preg_match('#^(?:' . $expr . ')$#', (string)$value)) {
                            return false;
                        }
                    }
                }
            }
            return true;
        }

        public static function getError()
        {
            return 'Validation failed';
        }
    }
}

namespace {

    /** 语言函数桩：原样返回键名 */
    function __($name, ...$args)
    {
        return $name;
    }

    /** 请求桩 */
    class ResetTestRequest
    {
        public $posts = [];

        public function post($name = null, $default = '', $filter = null)
        {
            return $this->posts[$name] ?? $default;
        }
    }

    /** 控制器中断桩 */
    class ResetTestHalt extends Exception
    {
        public $kind;
        public $payload;

        public function __construct($kind, $message, $payload = [])
        {
            parent::__construct($message);
            $this->kind = $kind;
            $this->payload = $payload;
        }
    }

    $root = dirname(__DIR__, 2);
    require $root . '/app/common/library/Password.php';
    require $root . '/app/common/library/Auth.php';
    require $root . '/app/api/controller/User.php';

    $total = $failures = 0;

    function assertCase($name, $cond)
    {
        global $failures, $total;
        $total++;
        echo ($cond ? 'PASS' : 'FAIL') . '  ' . $name . PHP_EOL;
        if (!$cond) {
            $failures++;
        }
    }

    /** 重建测试数据：A=1 正常、B=2 正常、C=3 停用、D=4 正常 */
    function buildFixture()
    {
        \app\common\model\User::reset();
        \app\common\model\UserQuery::reset();
        \app\common\model\User::$table = [
            1 => new \app\common\model\User(['id' => 1, 'mobile' => '13800000001', 'email' => 'a@test.com', 'password' => 'old-hash-a', 'salt' => 'salt-a']),
            2 => new \app\common\model\User(['id' => 2, 'mobile' => '13800000002', 'email' => 'b@test.com', 'password' => 'old-hash-b', 'salt' => 'salt-b']),
            3 => new \app\common\model\User(['id' => 3, 'mobile' => '13800000003', 'email' => 'c@test.com', 'password' => 'old-hash-c', 'salt' => 'salt-c', 'status' => 'hidden']),
            4 => new \app\common\model\User(['id' => 4, 'mobile' => '13800000004', 'email' => 'd@test.com', 'password' => 'old-hash-d', 'salt' => 'salt-d']),
        ];
        \app\common\library\Sms::reset();
        \app\common\library\Ems::reset();
        \app\common\library\Token::reset();
        \think\facade\Db::reset();
        \think\facade\Event::reset();
        \think\facade\Log::reset();
    }

    /** 设置受保护属性的兼容辅助（PHP7.4 需显式放开访问） */
    function setProtected($object, $prop, $value)
    {
        $ref = new ReflectionProperty($object, $prop);
        $ref->setAccessible(true);
        $ref->setValue($object, $value);
    }

    /** 读取受保护属性的兼容辅助 */
    function getProtected($object, $prop)
    {
        $ref = new ReflectionProperty($object, $prop);
        $ref->setAccessible(true);
        return $ref->getValue($object);
    }

    /** 构造控制器并发起重置请求 */
    function postReset($posts)
    {
        $controller = new \app\api\controller\User();
        $controller->request->posts = $posts;
        try {
            $controller->resetpwd();
            return ['kind' => 'none'];
        } catch (\ResetTestHalt $halt) {
            return ['kind' => $halt->kind, 'message' => $halt->getMessage()];
        }
    }

    function makeAuth($userId = null, $token = '')
    {
        $auth = new \app\common\library\Auth();
        if ($userId !== null) {
            setProtected($auth, '_user', \app\common\model\User::$table[$userId]);
            setProtected($auth, '_logined', true);
            setProtected($auth, '_token', $token);
        }
        return $auth;
    }

    // 场景1：匿名通过手机验证码重置 B，成功且不模拟登录、无重复 flush
    buildFixture();
    $result = postReset(['type' => 'mobile', 'mobile' => '13800000002', 'newpassword' => 'newpass1', 'captcha' => '123456']);
    $b = \app\common\model\User::$table[2];
    assertCase('1.1 匿名手机重置返回成功', $result['kind'] === 'success' && $result['message'] === 'Reset password successful');
    assertCase('1.2 目标密码已更新且事件触发', strpos($b->password, 'bcrypt-sha384:') === 0 && $b->salt === ''
        && \think\facade\Event::$fired === [['user_changepwd_successed', $b]]);
    assertCase('1.3 验证码经 check(flush=true) 消费且未再单独 flush',
        \app\common\library\Sms::$calls === [['check', ['13800000002', '123456', 'resetpwd', true]]]);
    assertCase('1.4 未签发新令牌且已清理目标令牌', \app\common\library\Token::$setCalls === [] && \app\common\library\Token::$clearCalls === [2]);
    assertCase('1.5 查询加行锁', \app\common\model\UserQuery::$lockCalls === 1);

    // 场景2：匿名通过邮箱验证码重置 B
    buildFixture();
    $result = postReset(['type' => 'email', 'email' => 'b@test.com', 'newpassword' => 'newpass2', 'captcha' => '654321']);
    $b = \app\common\model\User::$table[2];
    assertCase('2.1 匿名邮箱重置返回成功', $result['kind'] === 'success' && $result['message'] === 'Reset password successful');
    assertCase('2.2 邮箱验证码消费且无重复 flush', \app\common\library\Ems::$calls === [['check', ['b@test.com', '654321', 'resetpwd', true]]]);
    assertCase('2.3 密码已更新', strpos($b->password, 'bcrypt-sha384:') === 0);

    buildFixture();
    $b = \app\common\model\User::$table[2];
    $b->email = 'b@Test.com';
    $result = postReset(['type' => 'email', 'email' => 'B@test.com', 'newpassword' => 'newpass2', 'captcha' => '654321']);
    assertCase('2.4 邮箱大小写不同仍可重置预检会员', $result['kind'] === 'success' && strpos($b->password, 'bcrypt-sha384:') === 0);
    assertCase('2.5 使用提交的邮箱验证一次', \app\common\library\Ems::$calls === [['check', ['B@test.com', '654321', 'resetpwd', true]]]);

    // 场景3：登录态 A 重置 B，仅 B 受影响，A 的会话与密码不变
    buildFixture();
    $auth = makeAuth(1, 'token-a');
    $controller = new \app\api\controller\User();
    $controller->auth = $auth;
    $controller->request->posts = ['type' => 'mobile', 'mobile' => '13800000002', 'newpassword' => 'newpass3', 'captcha' => '123456'];
    try {
        $controller->resetpwd();
    } catch (\ResetTestHalt $halt) {
        assertCase('3.0 A 代重置返回成功', $halt->kind === 'success');
    }
    $a = \app\common\model\User::$table[1];
    $b = \app\common\model\User::$table[2];
    assertCase('3.1 A 密码与盐不变', $a->password === 'old-hash-a' && $a->salt === 'salt-a');
    assertCase('3.2 A 登录态保持且令牌未被清理', \app\common\library\Token::$clearCalls === [2]);
    assertCase('3.3 认证器登录态未被重置流程改动', getProtected($auth, '_logined') === true
        && getProtected($auth, '_user') === $a
        && getProtected($auth, '_token') === 'token-a');
    assertCase('3.4 B 密码已更新', strpos($b->password, 'bcrypt-sha384:') === 0);

    // 场景4：无效验证码被拒绝，不触发重置
    buildFixture();
    \app\common\library\Sms::$checkResult = false;
    $result = postReset(['type' => 'mobile', 'mobile' => '13800000002', 'newpassword' => 'newpass4', 'captcha' => '000000']);
    $b = \app\common\model\User::$table[2];
    assertCase('4.1 返回验证码错误', $result['kind'] === 'error' && $result['message'] === 'Captcha is incorrect');
    assertCase('4.2 未更新密码且未清理令牌', $b->password === 'old-hash-b' && \app\common\library\Token::$clearCalls === []);

    // 场景5：停用账号在外层预检即拒绝，验证码未被消费
    buildFixture();
    $result = postReset(['type' => 'mobile', 'mobile' => '13800000003', 'newpassword' => 'newpass5', 'captcha' => '123456']);
    $c = \app\common\model\User::$table[3];
    assertCase('5.1 停用账号返回锁定错误', $result['kind'] === 'error' && $result['message'] === 'Account is locked');
    assertCase('5.2 验证码未被消费且密码不变', \app\common\library\Sms::$calls === [] && $c->password === 'old-hash-c');

    // 场景6：Auth 层按预检ID重置与联系方式转绑防护（并发竞态，直接驱动 Auth 层）
    buildFixture();
    $auth = new \app\common\library\Auth();
    $ret = $auth->resetpwd(99, '13900000009', 'mobile', 'newpass6');
    assertCase('6.1 预检ID不存在返回 User not found', $ret === false && $auth->getError() === 'User not found'
        && \app\common\model\User::$table[2]->password === 'old-hash-b' && \think\facade\Event::$fired === []);

    // 场景6b：预检后（Auth调用前）联系方式已转绑到另一账号，禁止跟随换人
    buildFixture();
    \app\common\model\User::$table[2]->mobile = '13800000005';
    \app\common\model\User::$table[4]->mobile = '13800000002';
    $auth = new \app\common\library\Auth();
    $ret = $auth->resetpwd(2, '13800000002', 'mobile', 'newpass6b');
    assertCase('6.2 转绑后按原预检ID重置被拒绝', $ret === false && $auth->getError() === 'User not found'
        && \app\common\model\User::$table[2]->password === 'old-hash-b'
        && \app\common\model\User::$table[4]->password === 'old-hash-d'
        && \app\common\library\Token::$clearCalls === [] && \think\facade\Event::$fired === []);

    // 场景6c：请求开始前新持有人已持有该联系方式，按其预检ID走正常流程
    $auth = new \app\common\library\Auth();
    $ret = $auth->resetpwd(4, '13800000002', 'mobile', 'newpass6b');
    assertCase('6.3 请求前已绑定的新持有人可正常重置', $ret === true
        && strpos(\app\common\model\User::$table[4]->password, 'bcrypt-sha384:') === 0
        && \app\common\model\User::$table[2]->password === 'old-hash-b'
        && \app\common\library\Token::$clearCalls === [4]);

    // 场景6d：事务内复查停用状态直接拒绝
    buildFixture();
    $auth = new \app\common\library\Auth();
    $ret = $auth->resetpwd(3, '13800000003', 'mobile', 'newpass6c');
    assertCase('6.4 事务内复查停用账号返回锁定', $ret === false && $auth->getError() === 'Account is locked'
        && \app\common\model\User::$table[3]->password === 'old-hash-c');

    // 场景7：令牌清理失败回滚密码更新
    buildFixture();
    \app\common\library\Token::$clearResults = [2 => false];
    $result = postReset(['type' => 'mobile', 'mobile' => '13800000002', 'newpassword' => 'newpass7', 'captcha' => '123456']);
    $b = \app\common\model\User::$table[2];
    assertCase('7.1 返回令牌清理失败错误', $result['kind'] === 'error' && $result['message'] === '会员令牌清理失败');
    assertCase('7.2 密码与盐回滚为原值', $b->password === 'old-hash-b' && $b->salt === 'salt-b' && \think\facade\Event::$fired === []);

    // 场景8：密码保存失败回滚
    buildFixture();
    \app\common\model\User::$saveFail = [2 => true];
    $result = postReset(['type' => 'mobile', 'mobile' => '13800000002', 'newpassword' => 'newpass8', 'captcha' => '123456']);
    $b = \app\common\model\User::$table[2];
    assertCase('8.1 返回密码保存失败错误', $result['kind'] === 'error' && $result['message'] === '会员密码保存失败');
    assertCase('8.2 密码回滚且未清理令牌', $b->password === 'old-hash-b' && \app\common\library\Token::$clearCalls === []);

    // 场景9：弱密码与缺参在验证码消费前被拒绝
    buildFixture();
    $result = postReset(['type' => 'mobile', 'mobile' => '13800000002', 'newpassword' => '12345', 'captcha' => '123456']);
    assertCase('9.1 弱密码返回格式错误', $result['kind'] === 'error' && $result['message'] === 'Password must be 6 to 30 characters');
    $result = postReset(['type' => 'mobile', 'mobile' => '13800000002', 'newpassword' => 'newpass9']);
    assertCase('9.2 缺验证码返回参数错误', $result['kind'] === 'error' && $result['message'] === 'Invalid parameters');
    assertCase('9.3 两类拒绝均未消费验证码', \app\common\library\Sms::$calls === []);

    // 场景10：Auth 层字段白名单与目标ID严格校验
    buildFixture();
    $auth = new \app\common\library\Auth();
    $ret = $auth->resetpwd(2, 'admin', 'username', 'newpass10');
    assertCase('10.1 非法匹配字段被拒绝', $ret === false && $auth->getError() === 'Invalid parameters');
    $ret = $auth->resetpwd(0, '13800000002', 'mobile', 'newpass10');
    assertCase('10.2 非法目标ID被拒绝', $ret === false && $auth->getError() === 'Invalid parameters'
        && \app\common\model\User::$table[2]->password === 'old-hash-b');

    // 场景11：控制器级手机重置，验证码校验期间目标转绑并停用，任何账号都不受影响
    buildFixture();
    $auth = makeAuth(1, 'token-a');
    $controller = new \app\api\controller\User();
    $controller->auth = $auth;
    $controller->request->posts = ['type' => 'mobile', 'mobile' => '13800000002', 'newpassword' => 'newpass11', 'captcha' => '123456'];
    \app\common\library\Sms::$onCheck = function () {
        //模拟校验期间的并发：B 手机号转出并停用，D 接管原手机号
        \app\common\model\User::$table[2]->mobile = '13800000005';
        \app\common\model\User::$table[2]->status = 'hidden';
        \app\common\model\User::$table[4]->mobile = '13800000002';
    };
    $halt = null;
    try {
        $controller->resetpwd();
    } catch (\ResetTestHalt $caught) {
        $halt = $caught;
    }
    \app\common\library\Sms::$onCheck = null;
    $a = \app\common\model\User::$table[1];
    $b = \app\common\model\User::$table[2];
    $d = \app\common\model\User::$table[4];
    assertCase('11.1 转绑停用后重置被拒绝', $halt !== null && $halt->kind === 'error' && $halt->getMessage() === 'User not found');
    assertCase('11.2 验证码经 check(flush=true) 消费', \app\common\library\Sms::$calls === [['check', ['13800000002', '123456', 'resetpwd', true]]]);
    assertCase('11.3 原目标与新持有人密码令牌均未变', $b->password === 'old-hash-b' && $b->salt === 'salt-b'
        && $d->password === 'old-hash-d' && $d->salt === 'salt-d'
        && \app\common\library\Token::$clearCalls === [] && \think\facade\Event::$fired === []);
    assertCase('11.4 登录A密码令牌身份不受影响', $a->password === 'old-hash-a'
        && getProtected($auth, '_logined') === true && getProtected($auth, '_user') === $a
        && getProtected($auth, '_token') === 'token-a');

    // 场景12：控制器级邮箱重置，验证码校验期间目标被删除并转绑，任何账号都不受影响
    buildFixture();
    $auth = makeAuth(1, 'token-a');
    $controller = new \app\api\controller\User();
    $controller->auth = $auth;
    $controller->request->posts = ['type' => 'email', 'email' => 'b@test.com', 'newpassword' => 'newpass12', 'captcha' => '654321'];
    $b = \app\common\model\User::$table[2];
    \app\common\library\Ems::$onCheck = function () {
        //模拟校验期间的并发：B 被删除，邮箱转绑到 D
        unset(\app\common\model\User::$table[2]);
        \app\common\model\User::$table[4]->email = 'b@test.com';
    };
    $halt = null;
    try {
        $controller->resetpwd();
    } catch (\ResetTestHalt $caught) {
        $halt = $caught;
    }
    \app\common\library\Ems::$onCheck = null;
    $d = \app\common\model\User::$table[4];
    assertCase('12.1 目标删除后重置被拒绝', $halt !== null && $halt->kind === 'error' && $halt->getMessage() === 'User not found');
    assertCase('12.2 验证码经 check(flush=true) 消费', \app\common\library\Ems::$calls === [['check', ['b@test.com', '654321', 'resetpwd', true]]]);
    assertCase('12.3 原目标已删除且新持有人密码令牌未变', !isset(\app\common\model\User::$table[2]) && $b->password === 'old-hash-b'
        && $d->password === 'old-hash-d' && $d->email === 'b@test.com'
        && \app\common\library\Token::$clearCalls === [] && \think\facade\Event::$fired === []);
    assertCase('12.4 登录A密码令牌身份不受影响', \app\common\model\User::$table[1]->password === 'old-hash-a'
        && getProtected($auth, '_logined') === true && getProtected($auth, '_user') === \app\common\model\User::$table[1]
        && getProtected($auth, '_token') === 'token-a');

    echo PHP_EOL . 'PHP ' . PHP_VERSION . '  通过 ' . ($total - $failures) . '/' . $total . '  失败 ' . $failures . PHP_EOL;
    exit($failures > 0 ? 1 : 0);
}
