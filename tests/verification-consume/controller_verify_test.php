<?php
/**
 * 验证码消费控制器隔离测试（内存桩，无数据库/框架/真实短信邮件依赖）
 * 覆盖：API mobilelogin/changeemail/changemobile 经 check(flush=true) 消费后不再冗余 flush、
 *       API 注册表单校验先行不预支验证码、前台注册先表单/CSRF校验后消费验证码、
 *       无效表单不消费验证码且返回新令牌、验证码错误返回新令牌、邮箱/手机验证码类型分发。
 * 运行：php tests/verification-consume/controller_verify_test.php
 */

namespace app\common\controller {

    /** API控制器父类桩：构造请求与认证桩，error/success 以异常中断便于断言 */
    class Api
    {
        /** @var object 请求桩 */
        public $request;
        /** @var object 认证桩 */
        public $auth;

        public function __construct()
        {
            $this->request = new \VerifyTestRequest();
            $this->auth = new \VerifyTestAuthApi();
        }

        public function initialize()
        {
        }

        /** 模拟时长参数被 API 公共校验拒绝。 */
        protected function getTokenExpireFromRequest()
        {
            if ($this->request->post('expire') === 'bad' || $this->request->post('keeptime') === 'bad') {
                $this->error('Invalid parameters');
            }
            return 0;
        }

        public function error(...$args)
        {
            throw new \VerifyCtrlHalt('error', $args[0] ?? '', $args[2] ?? []);
        }

        public function success(...$args)
        {
            throw new \VerifyCtrlHalt('success', $args[0] ?? '', $args[1] ?? '');
        }
    }

    /** 前台控制器父类桩：同 API 桩并附带视图桩 */
    class Frontend
    {
        /** @var object 请求桩 */
        public $request;
        /** @var object 认证桩 */
        public $auth;
        /** @var object 视图桩 */
        public $view;

        public function __construct()
        {
            $this->request = new \VerifyTestRequest();
            $this->auth = new \VerifyTestAuthIndex();
            $this->view = new \VerifyTestView();
        }

        public function initialize()
        {
        }

        public function error(...$args)
        {
            throw new \VerifyCtrlHalt('error', $args[0] ?? '', $args[2] ?? []);
        }

        public function success(...$args)
        {
            throw new \VerifyCtrlHalt('success', $args[0] ?? '', $args[1] ?? '');
        }
    }
}

namespace app\common\library {

    /** 短信验证码库桩：记录调用顺序与参数，可预设校验结果 */
    class Sms
    {
        /** @var bool 预设 check 返回值 */
        public static $checkResult = true;
        /** @var array 调用记录 [方法, 参数] */
        public static $calls = [];

        public static function check($mobile, $code, $event = 'default', $flush = false)
        {
            \VerifyOrderLog::$log[] = 'captcha:' . $event;
            self::$calls[] = ['check', [$mobile, $code, $event, $flush]];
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
        }
    }

    /** 邮箱验证码库桩：同短信桩 */
    class Ems
    {
        /** @var bool 预设 check 返回值 */
        public static $checkResult = true;
        /** @var array 调用记录 [方法, 参数] */
        public static $calls = [];

        public static function check($email, $code, $event = 'default', $flush = false)
        {
            \VerifyOrderLog::$log[] = 'captcha:' . $event;
            self::$calls[] = ['check', [$email, $code, $event, $flush]];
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
        }
    }
}

namespace app\common\model {

    /** 会员模型桩：内存表与最小查询（2参/3参 where、find），实例兼作行对象 */
    class User
    {
        /** @var array 行对象列表，键为会员ID */
        public static $table = [];

        /** 构造行对象属性 */
        public function __construct($row = [])
        {
            foreach ($row as $k => $v) {
                $this->$k = $v;
            }
        }

        public static function getByMobile($mobile)
        {
            foreach (self::$table as $row) {
                if ($row->mobile === $mobile) {
                    return $row;
                }
            }
            return null;
        }

        public static function getByEmail($email)
        {
            foreach (self::$table as $row) {
                if (strcasecmp($row->email, $email) === 0) {
                    return $row;
                }
            }
            return null;
        }

        public static function where($field, $op = null, $value = null)
        {
            $q = new \VerifyUserQuery();
            if ($op === null) {
                return $q->where($field, '=', $value);
            }
            if (in_array($op, ['=', '<>', '!=', '>', '<', '>=', '<='], true)) {
                return $q->where($field, $op, $value);
            }
            return $q->where($field, '=', $op);
        }

        public static function reset()
        {
            self::$table = [];
        }
    }
}

namespace think\facade {

    /** 配置桩：点分读取 */
    class Config
    {
        /** @var array 配置数据 */
        public static $data = [
            'rocket' => ['usercenter' => true, 'user_register_captcha' => 'mobile'],
        ];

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

    /** 校验器门面桩：覆盖 regex/is/check/rule */
    class Validate
    {
        public static function regex($value, $rule)
        {
            return (bool)preg_match('#^(?:' . $rule . ')$#', (string)$value);
        }

        public static function is($value, $rule)
        {
            if ($rule === 'email') {
                return (bool)filter_var($value, FILTER_VALIDATE_EMAIL);
            }
            if ($rule === 'captcha') {
                return is_string($value) && (bool)preg_match('/^[a-z0-9]{4}$/', $value);
            }
            return false;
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
                        if (!preg_match('#^(?:' . substr($rule, 6) . ')$#', (string)$value)) {
                            return false;
                        }
                    }
                }
            }
            return true;
        }

        public static function rule($rules = [])
        {
            return new \VerifyRuleValidator();
        }
    }
}

namespace {

    /** 校验器实例桩：记录表单校验调用并可预设通过与否 */
    class VerifyRuleValidator
    {
        /** @var bool 预设 check 返回值 */
        public static $pass = true;

        public function scene($name = '')
        {
            return $this;
        }

        public function check($data = [])
        {
            \VerifyOrderLog::$log[] = 'form';
            return self::$pass;
        }

        public function getError()
        {
            return 'Form validation failed';
        }
    }

    /** 视图桩：记录 assign 并返回占位内容 */
    class VerifyTestView
    {
        /** @var array 已赋值变量 */
        public $assigned = [];

        public function assign($name, $value)
        {
            $this->assigned[$name] = $value;
            return $this;
        }

        public function fetch()
        {
            return 'view-content';
        }
    }

    /** 调用顺序记录桩：区分表单校验与验证码校验先后 */
    class VerifyOrderLog
    {
        /** @var array 顺序记录 */
        public static $log = [];

        public static function reset()
        {
            self::$log = [];
        }
    }

    /** 会员行对象桩：verification 子对象与 save 记录 */
    class VerifyTestUserRow
    {
        public $id = 0;
        public $username = '';
        public $nickname = '';
        public $bio = '';
        public $avatar = '';
        public $email = '';
        public $mobile = '';
        public $status = 'normal';
        /** @var object 验证标记子对象 */
        public $verification;

        public function __construct($row = [])
        {
            foreach ($row as $k => $v) {
                $this->$k = $v;
            }
            if (!$this->verification) {
                $this->verification = new \VerifyTestVerification();
            }
        }

        public function save()
        {
            return true;
        }
    }

    /** 验证标记子对象桩 */
    class VerifyTestVerification
    {
        public $email = 0;
        public $mobile = 0;
    }

    /** 会员查询桩：条件列表与 find */
    class VerifyUserQuery
    {
        /** @var array 查询条件 */
        public $conditions = [];

        public function where($field, $op, $value)
        {
            $this->conditions[] = [$field, $op, $value];
            return $this;
        }

        public function find()
        {
            foreach (\app\common\model\User::$table as $row) {
                $ok = true;
                foreach ($this->conditions as $cond) {
                    list($f, $op, $v) = $cond;
                    $cell = $row->$f ?? null;
                    if ($op === '=' && $cell != $v) {
                        $ok = false;
                    } elseif (in_array($op, ['<>', '!='], true) && $cell == $v) {
                        $ok = false;
                    }
                    if (!$ok) {
                        break;
                    }
                }
                if ($ok) {
                    return $row;
                }
            }
            return null;
        }
    }

    /** 请求桩：覆盖 post/request/server/isPost/buildToken */
    class VerifyTestRequest
    {
        /** @var array 模拟POST数据 */
        public $posts = [];
        /** @var bool 是否POST */
        public static $isPost = true;

        public function post($name = null, $default = '', $filter = null)
        {
            return $this->posts[$name] ?? $default;
        }

        public function request($name = null, $default = '', $filter = null)
        {
            return $this->posts[$name] ?? $default;
        }

        public function server($name, $default = null)
        {
            return $default;
        }

        public function isPost()
        {
            return self::$isPost;
        }

        public function buildToken()
        {
            return 'fresh-token';
        }
    }

    /** API认证器桩：静态记录 direct/register 调用并可预设结果 */
    class VerifyTestAuthApi
    {
        /** @var bool direct 预设返回 */
        public static $directResult = true;
        /** @var bool register 预设返回 */
        public static $registerResult = true;
        /** @var string 预设错误信息 */
        public static $error = '';
        /** @var object getUser 返回的会员行 */
        public static $user;
        /** @var array direct 调用记录 */
        public static $directCalls = [];
        /** @var array register 调用记录 */
        public static $registerCalls = [];

        /** 模拟已占用的注册身份。 */
        public function canRegister($username, $email, $mobile)
        {
            return $username !== 'occupied';
        }

        public function keeptime($expire = null)
        {
        }

        public function direct($userId)
        {
            self::$directCalls[] = $userId;
            return self::$directResult;
        }

        public function register(...$args)
        {
            self::$registerCalls[] = $args;
            return self::$registerResult;
        }

        public function getUserinfo()
        {
            return ['id' => 1];
        }

        public function getUser()
        {
            return self::$user;
        }

        public function getError()
        {
            return self::$error;
        }

        public static function reset()
        {
            self::$directResult = true;
            self::$registerResult = true;
            self::$error = '';
            self::$user = null;
            self::$directCalls = [];
            self::$registerCalls = [];
        }
    }

    /** 前台认证器桩：游客态与静态 register 记录 */
    class VerifyTestAuthIndex
    {
        /** @var int 当前会员ID，0为游客 */
        public $id = 0;
        /** @var bool register 预设返回 */
        public static $registerResult = true;
        /** @var string 预设错误信息 */
        public static $error = '';
        /** @var array register 调用记录 */
        public static $registerCalls = [];

        public function register(...$args)
        {
            self::$registerCalls[] = $args;
            return self::$registerResult;
        }

        public function getError()
        {
            return self::$error;
        }

        public static function reset()
        {
            self::$registerResult = true;
            self::$error = '';
            self::$registerCalls = [];
        }
    }

    /** 控制器中断桩：携带应答类型、消息与附加数据 */
    class VerifyCtrlHalt extends \Exception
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

    /** 语言桩：原样返回键名 */
    function __($name, ...$args)
    {
        return $name;
    }

    /** 配置桩：转发到门面桩 */
    function config($name = null, $default = null)
    {
        return \think\facade\Config::get($name, $default);
    }

    /** URL桩：返回占位地址 */
    function url($name = '')
    {
        return 'http://localhost/' . $name;
    }

    /** 校验器工厂桩：返回校验器实例桩 */
    function validate($validate = '', $message = [], $type = null, $batch = false)
    {
        return new \VerifyRuleValidator();
    }

    /** 插件信息桩：统一返回未安装 */
    function get_addon_info($name = '')
    {
        return ['state' => 0];
    }

    $root = dirname(__DIR__, 2);
    require $root . '/extend/util/Random.php';
    require $root . '/app/api/controller/User.php';
    require $root . '/app/index/controller/User.php';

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

    /** 构造API控制器并发起调用，捕获中断桩 */
    function callApi($method, $posts, $setup = null)
    {
        $controller = new \app\api\controller\User();
        $controller->request->posts = $posts;
        if ($setup) {
            $setup($controller);
        }
        try {
            $controller->$method();
            return ['kind' => 'none', 'message' => '', 'payload' => []];
        } catch (\VerifyCtrlHalt $halt) {
            return ['kind' => $halt->kind, 'message' => $halt->getMessage(), 'payload' => $halt->payload];
        }
    }

    /** 构造前台控制器并发起注册调用，捕获中断桩 */
    function callIndexRegister($posts, $setup = null)
    {
        $controller = new \app\index\controller\User();
        $controller->request->posts = $posts;
        if ($setup) {
            $setup($controller);
        }
        try {
            $controller->register();
            return ['kind' => 'none', 'message' => '', 'payload' => []];
        } catch (\VerifyCtrlHalt $halt) {
            return ['kind' => $halt->kind, 'message' => $halt->getMessage(), 'payload' => $halt->payload];
        }
    }

    /** 重置全部桩状态 */
    function resetStubs()
    {
        \app\common\library\Sms::reset();
        \app\common\library\Ems::reset();
        \app\common\model\User::reset();
        \VerifyTestAuthApi::reset();
        \VerifyTestAuthIndex::reset();
        \VerifyRuleValidator::$pass = true;
        \VerifyOrderLog::reset();
        \think\facade\Config::$data['rocket']['user_register_captcha'] = 'mobile';
        \VerifyTestRequest::$isPost = true;
    }

    // 场景A1：mobilelogin 现有用户，验证码经 check(flush=true) 消费且无冗余 flush
    resetStubs();
    \app\common\model\User::$table[2] = new \app\common\model\User(['id' => 2, 'mobile' => '13800000002', 'email' => 'b@test.example', 'status' => 'normal']);
    $result = callApi('mobilelogin', ['mobile' => '13800000002', 'captcha' => '123456']);
    assertCase('A1.1 手机验证码登录返回成功', $result['kind'] === 'success' && $result['message'] === 'Logged in successful');
    assertCase('A1.2 验证码仅经 check(flush=true) 消费一次且无 flush',
        \app\common\library\Sms::$calls === [['check', ['13800000002', '123456', 'mobilelogin', true]]]);
    assertCase('A1.3 按预检会员ID直接登录', \VerifyTestAuthApi::$directCalls === [2]);

    $registration = ['username' => 'available', 'password' => 'example123', 'mobile' => '13800000009', 'code' => '123456'];
    foreach (['expire', 'keeptime'] as $name) {
        foreach (['mobilelogin' => ['mobile' => '13800000009', 'captcha' => '123456'], 'register' => $registration] as $method => $params) {
            resetStubs();
            $result = callApi($method, [$name => 'bad'] + $params);
            assertCase($method . ' 拒绝 ' . $name . ' 不消费验证码', $result['kind'] === 'error' && \app\common\library\Sms::$calls === []);
        }
    }
    resetStubs();
    \app\common\model\User::$table[2] = new \app\common\model\User(['id' => 2, 'mobile' => '13800000002', 'status' => 'hidden']);
    $result = callApi('mobilelogin', ['mobile' => '13800000002', 'captcha' => '123456']);
    assertCase('锁定账号不消费验证码', $result['kind'] === 'error' && \app\common\library\Sms::$calls === []);
    resetStubs();
    $result = callApi('register', ['username' => 'occupied'] + $registration);
    assertCase('身份已占用不消费验证码', $result['kind'] === 'error' && \app\common\library\Sms::$calls === []);
    resetStubs();
    $result = callApi('register', $registration);
    assertCase('合法注册仅消费一次', $result['kind'] === 'success' && \app\common\library\Sms::$calls === [['check', ['13800000009', '123456', 'register', true]]]);

    // 场景A2：mobilelogin 验证码错误，未登录且无 flush
    resetStubs();
    \app\common\library\Sms::$checkResult = false;
    $result = callApi('mobilelogin', ['mobile' => '13800000002', 'captcha' => '000000']);
    assertCase('A2.1 返回验证码错误', $result['kind'] === 'error' && $result['message'] === 'Captcha is incorrect');
    assertCase('A2.2 无 flush 且未发起登录', \app\common\library\Sms::$calls === [['check', ['13800000002', '000000', 'mobilelogin', true]]]
        && \VerifyTestAuthApi::$directCalls === []);

    // 场景A3：mobilelogin 新用户自动注册，无 flush
    resetStubs();
    $result = callApi('mobilelogin', ['mobile' => '13800000009', 'captcha' => '123456']);
    assertCase('A3.1 新用户注册成功', $result['kind'] === 'success');
    assertCase('A3.2 以手机号注册且无 flush', count(\VerifyTestAuthApi::$registerCalls) === 1
        && \VerifyTestAuthApi::$registerCalls[0][0] === '13800000009'
        && \app\common\library\Sms::$calls === [['check', ['13800000009', '123456', 'mobilelogin', true]]]);

    // 场景A4：mobilelogin 注册失败仍无 flush
    resetStubs();
    $result = callApi('mobilelogin', ['mobile' => '13800000009', 'captcha' => '123456'], function () {
        \VerifyTestAuthApi::$registerResult = false;
        \VerifyTestAuthApi::$error = '注册失败';
    });
    assertCase('A4.1 注册失败返回错误', $result['kind'] === 'error' && $result['message'] === '注册失败');
    assertCase('A4.2 失败路径同样无 flush', \app\common\library\Sms::$calls === [['check', ['13800000009', '123456', 'mobilelogin', true]]]);

    // 场景A5：changeemail 成功消费且无冗余 flush
    resetStubs();
    $user = new \VerifyTestUserRow(['id' => 1, 'email' => 'old@test.example']);
    $result = callApi('changeemail', ['email' => 'new@test.example', 'captcha' => '654321'], function () use ($user) {
        \VerifyTestAuthApi::$user = $user;
    });
    assertCase('A5.1 修改邮箱返回成功', $result['kind'] === 'success');
    assertCase('A5.2 邮箱已更新并标记已验证', $user->email === 'new@test.example' && $user->verification->email === 1);
    assertCase('A5.3 邮箱验证码仅消费一次且无 flush',
        \app\common\library\Ems::$calls === [['check', ['new@test.example', '654321', 'changeemail', true]]]);

    // 场景A6：changemobile 成功消费且无冗余 flush
    resetStubs();
    $user = new \VerifyTestUserRow(['id' => 1, 'mobile' => '13800000001']);
    $result = callApi('changemobile', ['mobile' => '13800000003', 'captcha' => '654321'], function () use ($user) {
        \VerifyTestAuthApi::$user = $user;
    });
    assertCase('A6.1 修改手机号返回成功', $result['kind'] === 'success');
    assertCase('A6.2 手机号已更新并标记已验证', $user->mobile === '13800000003' && $user->verification->mobile === 1);
    assertCase('A6.3 短信验证码仅消费一次且无 flush',
        \app\common\library\Sms::$calls === [['check', ['13800000003', '654321', 'changemobile', true]]]);

    // 场景A7：API注册表单无效时验证码未被消费
    resetStubs();
    \VerifyRuleValidator::$pass = false;
    $result = callApi('register', ['username' => 'ab', 'password' => 'pass123456', 'mobile' => '13800000005', 'code' => '123456']);
    assertCase('A7.1 表单无效返回校验错误', $result['kind'] === 'error' && $result['message'] === 'Form validation failed' && $result['payload'] === []);
    assertCase('A7.2 无效表单未消费验证码', \app\common\library\Sms::$calls === []);

    // 场景A8：API注册有效时先表单校验后消费验证码
    resetStubs();
    \VerifyOrderLog::reset();
    $result = callApi('register', ['username' => 'user8', 'password' => 'pass123456', 'email' => '', 'mobile' => '13800000008', 'code' => '123456']);
    assertCase('A8.1 注册成功', $result['kind'] === 'success');
    assertCase('A8.2 先表单校验后消费验证码', \VerifyOrderLog::$log === ['form', 'captcha:register']);
    assertCase('A8.3 验证码仅消费一次', \app\common\library\Sms::$calls === [['check', ['13800000008', '123456', 'register', true]]]);
    assertCase('A8.4 会员注册参数完整', \VerifyTestAuthApi::$registerCalls === [['user8', 'pass123456', '', '13800000008', []]]);

    // 场景B1：前台注册先表单/CSRF校验后消费验证码
    resetStubs();
    $posts = ['username' => 'userb1', 'password' => 'pass123456', 'email' => 'b1@test.example', 'mobile' => '13800000021', 'captcha' => '123456', '__token__' => 'tok'];
    $result = callIndexRegister($posts);
    assertCase('B1.1 前台注册成功', $result['kind'] === 'success');
    assertCase('B1.2 先表单/CSRF后验证码', \VerifyOrderLog::$log === ['form', 'captcha:register']);
    assertCase('B1.3 验证码以注册事件消费一次', \app\common\library\Sms::$calls === [['check', ['13800000021', '123456', 'register', true]]]);

    // 场景B2：前台注册无效表单（含CSRF失败）不消费验证码并返回新令牌
    resetStubs();
    \VerifyRuleValidator::$pass = false;
    $result = callIndexRegister($posts);
    assertCase('B2.1 无效表单返回错误并携带新令牌', $result['kind'] === 'error' && $result['message'] === 'Form validation failed'
        && $result['payload'] === ['token' => 'fresh-token']);
    assertCase('B2.2 无效表单未消费验证码', \app\common\library\Sms::$calls === []);

    // 场景B3：前台注册验证码错误返回新令牌且未注册
    resetStubs();
    \app\common\library\Sms::$checkResult = false;
    $result = callIndexRegister($posts);
    assertCase('B3.1 验证码错误返回错误并携带新令牌', $result['kind'] === 'error' && $result['message'] === 'Captcha is incorrect'
        && $result['payload'] === ['token' => 'fresh-token']);
    assertCase('B3.2 未发起会员注册', \VerifyTestAuthIndex::$registerCalls === []);

    // 场景B4：前台注册成功消费一次验证码
    resetStubs();
    $result = callIndexRegister($posts);
    assertCase('B4.1 注册成功且参数完整', $result['kind'] === 'success'
        && \VerifyTestAuthIndex::$registerCalls === [['userb1', 'pass123456', 'b1@test.example', '13800000021']]);

    // 场景B5：邮箱验证码类型分发到 Ems
    resetStubs();
    \think\facade\Config::$data['rocket']['user_register_captcha'] = 'email';
    $result = callIndexRegister($posts);
    assertCase('B5.1 邮箱验证码经 Ems 消费', $result['kind'] === 'success'
        && \app\common\library\Ems::$calls === [['check', ['b1@test.example', '123456', 'register', true]]]
        && \app\common\library\Sms::$calls === []);

    // 场景B6：前台注册会员层失败仍返回新令牌
    resetStubs();
    $result = callIndexRegister($posts, function ($c) {
        \VerifyTestAuthIndex::$registerResult = false;
        \VerifyTestAuthIndex::$error = '注册失败';
    });
    assertCase('B6.1 会员注册失败返回错误并携带新令牌', $result['kind'] === 'error' && $result['message'] === '注册失败'
        && $result['payload'] === ['token' => 'fresh-token']);

    echo PHP_EOL . 'PHP ' . PHP_VERSION . '  通过 ' . ($total - $failures) . '/' . $total . '  失败 ' . $failures . PHP_EOL;
    exit($failures > 0 ? 1 : 0);
}
