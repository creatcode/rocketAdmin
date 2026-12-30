<?php

namespace {
    class TestHttpResponse extends \Exception
    {
        public $kind;
        public $msg;
        public $data;
        public $url;

        public function __construct($kind, $msg = '', $data = '', $url = '')
        {
            parent::__construct($msg);
            $this->kind = $kind;
            $this->msg = $msg;
            $this->data = $data;
            $this->url = $url;
        }
    }

    class TestState
    {
        public static $config = [];
        public static $dbFindResults = [];
        public static $dbQueries = [];
        public static $dbUpdates = [];
        public static $adminQueries = [];
        public static $request = null;
        public static $tokenSeq = 0;

        public static function reset()
        {
            self::$config = [
                'rocket' => [
                    'login_unique' => false,
                    'loginip_check' => false,
                ],
            ];
            self::$dbFindResults = [
                'tenant_shop' => ['id' => 5, 'service_status' => 'normal', 'service_reason' => '', 'status' => 2, 'service_version' => 2],
            ];
            self::$dbQueries = [];
            self::$dbUpdates = [];
            self::$adminQueries = [];
            self::$tokenSeq = 0;
            self::$request = new TestRequest();
        }
    }

    class TestModel implements \ArrayAccess
    {
        public $data = [];

        public function __construct(array $data = [])
        {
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

        public function __get($name)
        {
            return $this->data[$name] ?? null;
        }

        public function __set($name, $value)
        {
            $this->data[$name] = $value;
        }

        public function toArray()
        {
            return $this->data;
        }

        public function getData($name = null)
        {
            if ($name === null) {
                return $this->data;
            }
            return $this->data[$name] ?? null;
        }

        public function save($data = null)
        {
            // 模拟 TenantAdmin::onBeforeWrite 在密码更新时撤销旧令牌。
            if (isset($data['password']) && $data['password'] !== $this->data['password']) {
                $this->data['token'] = '';
            }
            if (is_array($data)) {
                foreach ($data as $key => $value) {
                    $this->data[$key] = $value;
                }
            }
            return true;
        }
    }

    class TestDbQuery
    {
        public $table;
        public $wheres = [];
        public $orders = [];

        public function __construct($table)
        {
            $this->table = $table;
        }

        public function where($field, $op = null, $value = null)
        {
            if (func_num_args() === 2) {
                $value = $op;
                $op = '=';
            }
            $this->wheres[] = [$field, $op, $value];
            return $this;
        }

        public function order($field, $dir = null)
        {
            $this->orders[] = [$field, $dir];
            return $this;
        }

        public function lock($lock = null)
        {
            return $this;
        }

        public function find()
        {
            \TestState::$dbQueries[] = ['table' => $this->table, 'op' => 'find', 'wheres' => $this->wheres, 'orders' => $this->orders];
            $result = \TestState::$dbFindResults[$this->table] ?? null;
            if (is_callable($result)) {
                return $result($this);
            }
            return $result;
        }

        public function value($field)
        {
            \TestState::$dbQueries[] = ['table' => $this->table, 'op' => 'value', 'wheres' => $this->wheres, 'field' => $field];
            $result = \TestState::$dbFindResults[$this->table] ?? null;
            if (is_callable($result)) {
                $result = $result($this);
            }
            if (is_array($result)) {
                return $result[$field] ?? null;
            }
            if ($result instanceof \TestModel) {
                return $result[$field] ?? null;
            }
            return null;
        }

        public function update($data)
        {
            \TestState::$dbUpdates[] = ['table' => $this->table, 'wheres' => $this->wheres, 'data' => $data];
            return 1;
        }
    }

    class TestRequest
    {
        public $post = false;
        public $ajax = false;
        public $ip = '127.0.0.1';
        public $params = [];
        public $headers = [];
        public $rawMethod = null;
        public $effectiveMethod = null;

        public function method($origin = false)
        {
            if ($origin) {
                return $this->rawMethod !== null ? $this->rawMethod : ($this->post ? 'POST' : 'GET');
            }
            return $this->effectiveMethod !== null ? $this->effectiveMethod : ($this->post ? 'POST' : 'GET');
        }

        public function isPost()
        {
            return $this->method() === 'POST';
        }

        public function isAjax()
        {
            return $this->ajax;
        }

        public function filter($filter = null)
        {
            return $this;
        }

        public function ip()
        {
            return $this->ip;
        }

        public function param($name = null, $default = null)
        {
            if ($name === null) {
                return $this->params;
            }
            return $this->params[$name] ?? $default;
        }

        public function post($name = null, $default = null, $filter = '')
        {
            if ($name === null) {
                return $this->params;
            }
            if (is_string($name) && substr($name, -2) === '/a') {
                $name = substr($name, 0, -2);
                $value = $this->params[$name] ?? $default;
                return is_array($value) ? $value : (array)$value;
            }
            return $this->params[$name] ?? $default;
        }

        public function checkToken($name = '__token__', array $data = [])
        {
            if (!$this->isPost()) {
                return true;
            }
            $stored = \think\facade\Session::get($name);
            \think\facade\Session::delete($name);
            return $stored !== null && isset($data[$name]) && $stored === $data[$name];
        }

        public function buildToken($name = '__token__', $type = 'md5')
        {
            if (is_callable($type)) {
                $token = call_user_func($type, microtime(true));
            } else {
                $token = 'token-' . (++\TestState::$tokenSeq);
            }
            \think\facade\Session::set($name, $token);
            return $token;
        }
    }

    class TestSettings
    {
        public static function arrGet($data, $name, $default = null)
        {
            if (is_array($data) && array_key_exists($name, $data)) {
                return $data[$name];
            }
            $segments = explode('.', (string)$name);
            $current = $data;
            foreach ($segments as $segment) {
                if (!is_array($current) || !array_key_exists($segment, $current)) {
                    return $default;
                }
                $current = $current[$segment];
            }
            return $current;
        }

        public static function arrSet(&$data, $name, $value)
        {
            $segments = explode('.', (string)$name);
            $current = &$data;
            foreach ($segments as $index => $segment) {
                if ($index === count($segments) - 1) {
                    $current[$segment] = $value;
                } else {
                    if (!isset($current[$segment]) || !is_array($current[$segment])) {
                        $current[$segment] = [];
                    }
                    $current = &$current[$segment];
                }
            }
        }

        public static function arrForget(&$data, $name)
        {
            $segments = explode('.', (string)$name);
            $last = array_pop($segments);
            $current = &$data;
            foreach ($segments as $segment) {
                if (!isset($current[$segment]) || !is_array($current[$segment])) {
                    return;
                }
                $current = &$current[$segment];
            }
            unset($current[$last]);
        }
    }

    class TestValidator
    {
        public function scene($scene)
        {
            return $this;
        }

        public function rule($rule)
        {
            return $this;
        }

        public function failException($fail = true)
        {
            return $this;
        }

        public function check(array $data): bool
        {
            return true;
        }
    }

    function request()
    {
        if (!\TestState::$request) {
            \TestState::$request = new \TestRequest();
        }
        return \TestState::$request;
    }

    function validate($name = null)
    {
        return new \TestValidator();
    }

    function url($url = '', array $params = [], $domain = false)
    {
        return '/tenant/index/index';
    }

    function config($name = '', $default = null)
    {
        if (is_array($name)) {
            return $name;
        }
        if ($name === 'token.key') {
            return 'tenant-entry-test-key';
        }
        return \TestSettings::arrGet(\TestState::$config, $name, $default);
    }

    function __($name, $vars = [], $lang = '')
    {
        return is_scalar($name) ? (string)$name : '';
    }
}

namespace think\facade {
    class Session
    {
        public static $data = [];
        public static $regenerations = 0;

        public static function reset(array $data = [])
        {
            self::$data = $data;
            self::$regenerations = 0;
        }

        public static function get($name, $default = null)
        {
            return \TestSettings::arrGet(self::$data, $name, $default);
        }

        public static function set($name, $value)
        {
            \TestSettings::arrSet(self::$data, $name, $value);
        }

        public static function has($name)
        {
            $sentinel = new \stdClass();
            return \TestSettings::arrGet(self::$data, $name, $sentinel) !== $sentinel;
        }

        public static function delete($name)
        {
            \TestSettings::arrForget(self::$data, $name);
        }

        public static function regenerate($destroy = false)
        {
            self::$regenerations++;
        }
    }

    class Cookie
    {
        public static $data = [];
        public static $sets = [];
        public static $deletes = [];

        public static function reset(array $data = [])
        {
            self::$data = $data;
            self::$sets = [];
            self::$deletes = [];
        }

        public static function get($name, $default = null)
        {
            return self::$data[$name] ?? $default;
        }

        public static function set($name, $value, $expire = 0)
        {
            self::$data[$name] = $value;
            self::$sets[] = [$name, $value, $expire];
        }

        public static function delete($name)
        {
            unset(self::$data[$name]);
            self::$deletes[] = $name;
        }
    }

    class Config
    {
        public static function get($name = '', $default = null)
        {
            return \TestSettings::arrGet(\TestState::$config, $name, $default);
        }
    }

    class Db
    {
        public static function name($table)
        {
            return new \TestDbQuery($table);
        }

        public static function transaction($callback)
        {
            return $callback();
        }
    }

    class Event
    {
        public static function trigger()
        {
            return null;
        }
    }

    class Validate
    {
        public static function is($value, $rule)
        {
            return true;
        }
    }
}

namespace app\common\library {
    class Password
    {
        public static function sessionFingerprint($password)
        {
            return md5((string)$password);
        }

        public static function verify($password, $hash, $salt = '')
        {
            return (string)$password === 'secret';
        }

        public static function needsRehash($hash)
        {
            return false;
        }

        public static function hash($password)
        {
            return 'hashed-' . md5((string)$password);
        }
    }
}

namespace util {
    class Random
    {
        public static function uuid()
        {
            static $seq = 0;
            return 'uuid-' . (++$seq);
        }
    }
}

namespace app\admin\library {
    class AdminAuth
    {
        public static $instance = null;
        public $id = 0;
        public $username = '';
        public $loggedIn = false;
        public $rules = [];

        public static function instance()
        {
            if (!self::$instance) {
                self::$instance = new self();
            }
            return self::$instance;
        }

        public static function reset()
        {
            self::$instance = null;
        }

        public function isLogin()
        {
            return (bool)$this->loggedIn;
        }

        public function check($name, $uid = '', $relation = 'or', $mode = 'url')
        {
            return !empty($this->rules[$name]);
        }
    }
}

namespace app\tenant\model {
    class TenantAdmin
    {
        public static $findResult = null;
        public static $findCalls = [];

        public static function reset()
        {
            self::$findResult = null;
            self::$findCalls = [];
        }

        public static function find($id)
        {
            self::$findCalls[] = $id;
            return self::$findResult;
        }

        public static function where($field, $op = null, $value = null)
        {
            $query = new \TestDbQuery('tenant');
            \TestState::$adminQueries[] = [$field, $op, $value];
            if (func_num_args() >= 3) {
                return $query->where($field, $op, $value);
            }
            return $query->where($field, $op);
        }
    }
}

namespace app\admin\model {
    class AdminLog
    {
        public static $titles = [];
        public static $contents = [];
        public static $records = 0;

        public static function reset()
        {
            self::$titles = [];
            self::$contents = [];
            self::$records = 0;
        }

        public static function setTitle($title)
        {
            self::$titles[] = $title;
        }

        public static function setContent($content)
        {
            self::$contents[] = $content;
        }

        public static function record($title = '', $content = '')
        {
            self::$records++;
        }
    }
}

namespace app\common\controller {
    class Backend
    {
        protected $request;
        protected $auth;
        protected $view;
        protected $model;

        protected function tokenNamed(string $name = '__token__')
        {
            $check = $this->request->checkToken($name, $this->request->param());
            $token = $this->request->buildToken($name);
            $this->request->headers['__token__'] = $token;
            if (false === $check) {
                $this->error('Token verification error', '', ['__token__' => $token]);
            }
        }

        protected function buildCsrfToken(string $name): string
        {
            return $this->request->buildToken($name, static function ($seed = null) {
                return bin2hex(random_bytes(32));
            });
        }

        protected function token()
        {
            $this->tokenNamed('__token__');
        }

        protected function error($msg = '', $url = null, $data = '', $wait = 3, array $header = [])
        {
            throw new \TestHttpResponse('error', (string)$msg, $data, (string)$url);
        }

        protected function success($msg = '', $url = null, $data = '', $wait = 3, array $header = [])
        {
            throw new \TestHttpResponse('success', (string)$msg, $data, (string)$url);
        }

        protected function redirect(string $url, int $code = 302, array $with = [])
        {
            throw new \TestHttpResponse('redirect', '', '', $url);
        }
    }

    class TenantBackend extends Backend
    {
    }
}

namespace kernel\services {
    class AuthService
    {
        protected $config = [
            'auth_on' => 1,
            'auth_type' => 1,
            'auth_group' => 'auth_group',
            'auth_group_access' => 'auth_group_access',
            'auth_rule' => 'auth_rule',
            'auth_user' => 'user',
        ];

        public function __construct()
        {
        }

        public static function instance($options = [])
        {
            return new static();
        }

        public function check($name, $uid, $relation = 'or', $mode = 'url')
        {
            return false;
        }

        public function getGroups($uid)
        {
            return [];
        }

        public function getRuleList($uid)
        {
            return [];
        }

        public function getRuleIds($uid)
        {
            return [];
        }
    }
}

namespace {
    $root = dirname(__DIR__, 2);
    require_once $root . '/app/tenant/library/AdminAuth.php';
    require_once $root . '/app/admin/controller/tenant/Shop.php';
    require_once $root . '/app/tenant/controller/general/Profile.php';

    $results = [];
    $assert = function ($condition, $name) use (&$results) {
        $results[] = [$name, (bool)$condition];
        return (bool)$condition;
    };

    $resetAll = function () {
        \TestState::reset();
        \think\facade\Session::reset();
        \think\facade\Cookie::reset();
        \TestState::$request = new \TestRequest();
        \app\tenant\model\TenantAdmin::reset();
        \app\admin\model\AdminLog::reset();
        \app\admin\library\AdminAuth::reset();
    };

    $tenantRow = function () {
        return [
            'id' => 10,
            'shop_id' => 5,
            'is_main' => 1,
            'status' => 'normal',
            'username' => 'tenant_main',
            'password' => 'stored-password-hash',
            'token' => 'db-main-token',
            'loginip' => '127.0.0.1',
            'logintime' => 100,
        ];
    };

    $setPlatform = function ($loggedIn = true, $id = 1, $allowed = true) {
        $auth = new \app\admin\library\AdminAuth();
        $auth->id = $id;
        $auth->username = 'platform_admin';
        $auth->loggedIn = $loggedIn;
        $auth->rules = $allowed ? ['tenant.shop/directlogin' => true] : [];
        \app\admin\library\AdminAuth::$instance = $auth;
        return $auth;
    };

    $makeShop = function ($shop, $storeAuth, $tenantRows) use ($resetAll) {
        $reflection = new \ReflectionClass(\app\admin\controller\tenant\Shop::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        $set = function ($name, $value) use ($reflection, $controller) {
            $property = $reflection->getProperty($name);
            $property->setAccessible(true);
            $property->setValue($controller, $value);
        };
        $set('request', \TestState::$request);
        $set('auth', $storeAuth);
        $set('model', new class($shop) {
            private $shop;
            public function __construct($shop)
            {
                $this->shop = $shop;
            }
            public function find($id)
            {
                return $this->shop;
            }
        });
        \TestState::$dbFindResults['tenant'] = $tenantRows;
        return $controller;
    };

    $capture = function (callable $callback) {
        try {
            $callback();
        } catch (\TestHttpResponse $response) {
            return $response;
        }
        return null;
    };

    // ---- Shop::directlogin 行为测试 ----
    $resetAll();
    \TestState::$request->post = false;
    $platform = $setPlatform();
    $shopController = $makeShop(['id' => 5, 'name' => '测试租户', 'status' => 2], $platform, $tenantRow());
    $response = $capture(function () use ($shopController) {
        $shopController->directlogin(5);
    });
    $assert($response && $response->kind === 'error' && $response->msg === 'Invalid parameters', 'directlogin 拒绝 GET 请求');
    $assert(\think\facade\Session::$regenerations === 0 && !\think\facade\Session::has('tenant'), 'directlogin GET 不修改会话');
    $assert(count(\TestState::$dbUpdates) === 0, 'directlogin GET 不写数据库');

    $resetAll();
    \TestState::$request->post = true;
    \TestState::$request->params = ['ids' => 5];
    \think\facade\Session::set('__token_tenant_shop_directlogin__', 'valid-token');
    $platform = $setPlatform(true, 1, false);
    $shopController = $makeShop(['id' => 5, 'name' => '测试租户'], $platform, $tenantRow());
    $response = $capture(function () use ($shopController) {
        $shopController->directlogin(5);
    });
    $assert($response && $response->kind === 'error' && $response->msg === 'You have no permission', 'directlogin 拒绝无权限平台管理员');
    $assert(!\think\facade\Session::has('tenant'), 'directlogin 无权限不建立租户会话');

    $resetAll();
    \TestState::$request->post = true;
    \TestState::$request->params = ['ids' => 5, '__token_tenant_shop_directlogin__' => 'wrong-token'];
    \think\facade\Session::set('__token_tenant_shop_directlogin__', 'valid-token');
    $platform = $setPlatform();
    $shopController = $makeShop(['id' => 5, 'name' => '测试租户'], $platform, $tenantRow());
    $response = $capture(function () use ($shopController) {
        $shopController->directlogin(5);
    });
    $assert($response && $response->kind === 'error' && $response->msg === 'Token verification error', 'directlogin 校验独立 CSRF 令牌');
    $assert(!\think\facade\Session::has('tenant') && \think\facade\Session::$regenerations === 0, 'directlogin CSRF 失败不修改会话');
    $assert(count(\TestState::$dbUpdates) === 0, 'directlogin CSRF 失败不写数据库');

    $resetAll();
    \TestState::$request->post = true;
    \TestState::$request->params = ['ids' => 5, '__token_tenant_shop_directlogin__' => 'valid-token'];
    \think\facade\Session::reset([
        'admin' => ['id' => 1, 'username' => 'platform_admin'],
        '__token_tenant_shop_index__' => 'index-token',
        '__token_tenant_shop_directlogin__' => 'valid-token',
    ]);
    \think\facade\Cookie::reset(['tenant_keeplogin' => 'main-keep-login']);
    $platform = $setPlatform();
    $shopController = $makeShop(['id' => 5, 'name' => '测试租户', 'status' => 2], $platform, $tenantRow());
    $response = $capture(function () use ($shopController) {
        $shopController->directlogin(5);
    });
    $assert($response && $response->kind === 'redirect' && $response->url === '/tenant/index/index', 'directlogin POST 成功跳转租户后台');
    $sessionTenant = \think\facade\Session::get('tenant');
    $assert(is_array($sessionTenant) && (int)$sessionTenant['id'] === 10 && (int)$sessionTenant['shop_id'] === 5, 'directlogin 建立主账号租户会话');
    $assert((string)$sessionTenant['token'] !== 'db-main-token' && (string)$sessionTenant['token'] !== '', '代入会话令牌与主账号数据库令牌隔离');
    $assert($sessionTenant['status'] === 'normal' && $sessionTenant['loginip'] === '127.0.0.1', '代入会话记录当前 IP');
    $assert(($sessionTenant['from_admin']['admin_id'] ?? 0) === 1 && ($sessionTenant['from_admin']['shop_id'] ?? 0) === 5, '代入会话保存平台来源与租户归属');
    $assert(\think\facade\Session::$regenerations === 1, 'directlogin 成功轮换会话 ID');
    $assert((\think\facade\Session::get('admin.id') ?? 0) === 1, 'directlogin 不破坏平台管理员会话');
    $assert((\think\facade\Cookie::$data['tenant_keeplogin'] ?? null) === 'main-keep-login', 'directlogin 不破坏主账号保持登录 Cookie');
    $assert(empty(\think\facade\Cookie::$deletes), 'directlogin 不删除主账号保持登录 Cookie');
    $assert(count(\TestState::$dbUpdates) === 0, 'directlogin 不改写主账号登录状态');
    $assert(count(\TestState::$adminQueries) === 0, 'directlogin 不对主账号执行更新');
    $assert(\think\facade\Session::get('__token_tenant_shop_index__') === 'index-token', 'directlogin 不改写列表删除独立令牌');
    $assert(\think\facade\Session::get('__token_tenant_shop_directlogin__') !== 'valid-token', 'directlogin 成功后刷新独立 CSRF 令牌');
    $tenantQuery = null;
    foreach (\TestState::$dbQueries as $query) {
        if (($query['table'] ?? '') === 'tenant' && ($query['op'] ?? '') === 'find') {
            $tenantQuery = $query;
            break;
        }
    }
    $assert($tenantQuery && $tenantQuery['wheres'] === [['shop_id', '=', 5], ['is_main', '=', 1]], 'directlogin 按店铺归属和主账号标记查询');
    $assert(\app\admin\model\AdminLog::$records === 1, 'directlogin 记录平台操作日志');

    $resetAll();
    \TestState::$request->post = true;
    \TestState::$request->ajax = true;
    \TestState::$request->params = ['ids' => 5, '__token_tenant_shop_directlogin__' => 'valid-token'];
    \think\facade\Session::reset(['__token_tenant_shop_directlogin__' => 'valid-token']);
    $platform = $setPlatform();
    $shopController = $makeShop(['id' => 5, 'name' => '测试租户'], $platform, $tenantRow());
    $response = $capture(function () use ($shopController) {
        $shopController->directlogin(5);
    });
    $assert($response && $response->kind === 'success' && ($response->data['url'] ?? '') === '/tenant/index/index', 'directlogin AJAX 返回新窗口跳转地址');

    $resetAll();
    \TestState::$request->post = true;
    \TestState::$request->params = ['ids' => 0, '__token_tenant_shop_directlogin__' => 'valid-token'];
    \think\facade\Session::set('__token_tenant_shop_directlogin__', 'valid-token');
    $platform = $setPlatform();
    $shopController = $makeShop(['id' => 5], $platform, $tenantRow());
    $response = $capture(function () use ($shopController) {
        $shopController->directlogin(0);
    });
    $assert($response && $response->kind === 'error' && $response->msg === 'Invalid parameters', 'directlogin 拒绝无效租户 ID');

    $resetAll();
    \TestState::$request->post = true;
    \TestState::$request->params = ['ids' => 5, '__token_tenant_shop_directlogin__' => 'valid-token'];
    \think\facade\Session::set('__token_tenant_shop_directlogin__', 'valid-token');
    $platform = $setPlatform();
    $hidden = $tenantRow();
    $hidden['status'] = 'hidden';
    $shopController = $makeShop(['id' => 5], $platform, $hidden);
    $response = $capture(function () use ($shopController) {
        $shopController->directlogin(5);
    });
    $assert($response && $response->kind === 'error' && $response->msg === '租户主账号已禁用', 'directlogin 拒绝已禁用主账号');
    $assert(!\think\facade\Session::has('tenant'), 'directlogin 主账号禁用时不建立会话');

    $resetAll();
    \TestState::$request->post = true;
    \TestState::$request->params = ['ids' => 5, '__token_tenant_shop_directlogin__' => 'valid-token'];
    \think\facade\Session::set('__token_tenant_shop_directlogin__', 'valid-token');
    $platform = $setPlatform();
    $shopController = $makeShop(['id' => 5], $platform, null);
    $response = $capture(function () use ($shopController) {
        $shopController->directlogin(5);
    });
    $assert($response && $response->kind === 'error' && $response->msg === '该租户下没有主账号', 'directlogin 拒绝无主账号租户');

    // ---- AdminAuth::isLogin / logout 行为测试 ----
    $setupTenantSession = function ($row, $overrides = [], $source = []) use ($tenantRow) {
        \app\tenant\model\TenantAdmin::$findResult = new \TestModel($row);
        $auth = new \app\tenant\library\AdminAuth();
        $safe = $auth->getEncryptSafecode(new \TestModel($row));
        $sessionTenant = array_merge([
            'id' => 10,
            'shop_id' => 5,
            'is_main' => 1,
            'status' => 'normal',
            'username' => 'tenant_main',
            'password' => 'stored-password-hash',
            'token' => 'session-imp-token',
            'loginip' => '127.0.0.1',
            'safecode' => $safe,
        ], $overrides);
        if ($source !== null) {
            $sessionTenant['from_admin'] = $source;
        }
        \think\facade\Session::reset(['tenant' => $sessionTenant]);
        return $auth;
    };

    $resetAll();
    \TestState::$config['rocket']['login_unique'] = true;
    \TestState::$config['rocket']['loginip_check'] = true;
    $setPlatform();
    $row = $tenantRow();
    $auth = $setupTenantSession($row, ['token' => 'different-session-token'], [
        'admin_id' => 1,
        'admin_username' => 'platform_admin',
        'shop_id' => 5,
        'shop_name' => '测试租户',
        'time' => time(),
    ]);
    $assert($auth->isLogin() === true, '代入会话在 login_unique 与 IP 检查下可登录且不依赖主账号令牌');

    $resetAll();
    \TestState::$config['rocket']['login_unique'] = true;
    $setPlatform();
    $row = $tenantRow();
    $auth = $setupTenantSession($row, ['token' => 'different-session-token'], null);
    $assert($auth->isLogin() === false, '普通租户会话在 login_unique 下校验数据库令牌');
    $assert(!\think\facade\Session::has('tenant'), '普通租户会话令牌失效时清理会话');

    $resetAll();
    \TestState::$config['rocket']['loginip_check'] = true;
    $setPlatform();
    \think\facade\Cookie::reset(['tenant_keeplogin' => 'main-keep-login']);
    $row = $tenantRow();
    $auth = $setupTenantSession($row, [], ['admin_id' => 1, 'shop_id' => 5]);
    \TestState::$request->ip = '127.0.0.2';
    $assert($auth->isLogin() === false, '代入会话 IP 变动时拒绝登录');
    $assert(!\think\facade\Session::has('tenant'), '代入会话 IP 变动时清理会话');
    $assert(empty(\think\facade\Cookie::$deletes), '代入会话 IP 异常不删除主账号保持登录 Cookie');
    $assert(count(\TestState::$dbUpdates) === 0, '代入会话 IP 异常不撤销主账号令牌');

    $resetAll();
    $setPlatform(true, 1, false);
    \think\facade\Cookie::reset(['tenant_keeplogin' => 'main-keep-login']);
    $row = $tenantRow();
    $auth = $setupTenantSession($row, [], ['admin_id' => 1, 'shop_id' => 5]);
    $assert($auth->isLogin() === false, '平台管理员权限撤销后代入会话失效');
    $assert(!\think\facade\Session::has('tenant'), '权限撤销后清理代入会话');
    $assert(empty(\think\facade\Cookie::$deletes), '权限撤销不删除主账号保持登录 Cookie');

    $resetAll();
    $setPlatform(false, 1, true);
    $row = $tenantRow();
    $auth = $setupTenantSession($row, [], ['admin_id' => 1, 'shop_id' => 5]);
    $assert($auth->isLogin() === false, '平台会话退出后代入会话失效');

    $resetAll();
    $setPlatform(true, 2, true);
    $row = $tenantRow();
    $auth = $setupTenantSession($row, [], ['admin_id' => 1, 'shop_id' => 5]);
    $assert($auth->isLogin() === false, '代入来源管理员不匹配时拒绝登录');

    $resetAll();
    $setPlatform();
    $row = $tenantRow();
    $row['is_main'] = 0;
    $auth = $setupTenantSession($row, [], ['admin_id' => 1, 'shop_id' => 5]);
    $assert($auth->isLogin() === false, '非主账号会话不能沿用平台代入标记');

    $resetAll();
    $setPlatform();
    $row = $tenantRow();
    $row['shop_id'] = 6;
    $auth = $setupTenantSession($row, [], ['admin_id' => 1, 'shop_id' => 5]);
    $assert($auth->isLogin() === false, '代入来源店铺归属不匹配时拒绝登录');

    $resetAll();
    $setPlatform();
    $row = $tenantRow();
    $row['status'] = 'hidden';
    $auth = $setupTenantSession($row, [], ['admin_id' => 1, 'shop_id' => 5]);
    $assert($auth->isLogin() === false, '主账号禁用后代入会话失效');

    $resetAll();
    $setPlatform();
    $row = $tenantRow();
    $auth = $setupTenantSession($row, ['safecode' => 'tampered'], ['admin_id' => 1, 'shop_id' => 5]);
    $assert($auth->isLogin() === false, '安全码变化后代入会话失效');

    $resetAll();
    $setPlatform();
    $row = $tenantRow();
    \TestState::$dbFindResults['tenant_shop'] = ['id' => 5, 'service_status' => 'suspended', 'service_reason' => '服务到期', 'status' => 2, 'service_version' => 2];
    $auth = $setupTenantSession($row, [], ['admin_id' => 1, 'shop_id' => 5]);
    $assert($auth->isLogin() === true, '平台代入可进入服务停用租户（保留既有平台能力）');

    $resetAll();
    $setPlatform();
    \TestState::$dbFindResults['tenant_shop'] = ['id' => 5, 'service_status' => 'suspended', 'service_reason' => '服务到期', 'status' => 2, 'service_version' => 2];
    $row = $tenantRow();
    $auth = $setupTenantSession($row, ['token' => 'db-main-token'], null);
    $assert($auth->isLogin() === false, '普通租户会话不能进入服务停用租户');

    $resetAll();
    $setPlatform();
    \think\facade\Cookie::reset(['tenant_keeplogin' => 'main-keep-login']);
    $row = $tenantRow();
    $auth = $setupTenantSession($row, [], ['admin_id' => 1, 'shop_id' => 5]);
    $auth->logout();
    $assert(!\think\facade\Session::has('tenant'), '代入会话退出时清理租户会话');
    $assert(empty(\think\facade\Cookie::$deletes), '代入会话退出不删除主账号保持登录 Cookie');
    $assert(count(\TestState::$dbUpdates) === 0, '代入会话退出不撤销主账号数据库令牌');

    $resetAll();
    $setPlatform();
    \think\facade\Cookie::reset(['tenant_keeplogin' => 'main-keep-login']);
    $row = $tenantRow();
    $auth = $setupTenantSession($row, ['token' => 'db-main-token'], null);
    $auth->logout();
    $assert(!\think\facade\Session::has('tenant'), '普通租户退出清理租户会话');
    $assert(in_array('tenant_keeplogin', \think\facade\Cookie::$deletes, true), '普通租户退出删除保持登录 Cookie');
    $assert(count(\TestState::$dbUpdates) === 1 && (\TestState::$dbUpdates[0]['data']['token'] ?? null) === '', '普通租户退出撤销自身令牌');
    $assert(\TestState::$dbUpdates[0]['wheres'] === [['id', '=', 10], ['token', '=', 'db-main-token']], '普通租户退出仅撤销匹配当前会话的令牌');

    $resetAll();
    $setPlatform();
    $row = $tenantRow();
    $auth = $setupTenantSession($row, ['token' => 'old-session-token'], null);
    $auth->logout();
    $assert(count(\TestState::$dbUpdates) === 1
        && \TestState::$dbUpdates[0]['wheres'] === [['id', '=', 10], ['token', '=', 'old-session-token']],
        '普通租户旧会话退出仅按旧令牌条件撤销，不覆盖已轮换的新令牌');

    $resetAll();
    $setPlatform();
    $row = $tenantRow();
    $auth = new \app\tenant\library\AdminAuth();
    $rowModel = new \TestModel($row);
    \app\tenant\model\TenantAdmin::$findResult = $rowModel;
    $expiretime = time() + 3600;
    $keeploginKey = $auth->getKeeploginKey($rowModel, 3600, $expiretime);
    \think\facade\Cookie::reset(['tenant_keeplogin' => implode('|', [10, 3600, $expiretime, $keeploginKey])]);
    \think\facade\Session::reset(['tenant' => ['id' => 10, 'shop_id' => 5, 'from_admin' => ['admin_id' => 1, 'shop_id' => 5]]]);
    $assert($auth->autologin() === true, '普通租户自动登录成功');
    $assert(\think\facade\Session::has('tenant') && !\think\facade\Session::has('tenant.from_admin'), '普通租户重新登录清理旧代入标记');
    $assert(\think\facade\Session::$regenerations === 1, '普通租户自动登录轮换会话 ID');

    // ---- 静态检查视图与前端脚本关键行为 ----
    $view = file_get_contents($root . '/app/admin/view/tenant/shop/index.html');
    $js = file_get_contents($root . '/public/assets/js/backend/tenant/shop.js');
    $assert(strpos($view, 'name="__token_tenant_shop_index__" value="{$indexToken}"') !== false, '列表模板保留删除独立令牌固定隐藏域');
    $assert(strpos($view, 'name="__token_tenant_shop_directlogin__" value="{$directloginToken}"') !== false, '列表模板包含快捷代入独立令牌固定隐藏域');
    $assert(strpos($view, 'token_field') === false, '列表模板不再调用控制器静态令牌方法');
    $assert(strpos($js, "__token_tenant_shop_directlogin__") !== false, '前端脚本提交快捷代入独立令牌');
    $assert(strpos($js, 'window.open') !== false && strpos($js, "_blank") !== false, '前端脚本保留新窗口体验');
    $assert(strpos($js, 'getResponseHeader') !== false && strpos($js, '__token__') !== false, '前端脚本刷新列表删除与代入令牌');
    $assert(strpos($js, "action === 'del'") !== false && strpos($js, "action === 'multi'") !== false, '前端脚本保留列表删除令牌刷新');

    // ---- 代入会话退出/失效后阻止旧保持登录 Cookie 无提示切换 ----
    $resetAll();
    $setPlatform();
    \think\facade\Cookie::reset(['tenant_keeplogin' => 'tenant-b-cookie']);
    $row = $tenantRow();
    $auth = $setupTenantSession($row, [], ['admin_id' => 1, 'shop_id' => 5]);
    \think\facade\Session::set('admin', ['id' => 1, 'username' => 'platform_admin']);
    $auth->logout();
    $assert(!\think\facade\Session::has('tenant'), '代入会话退出仍清理租户会话');
    $assert(\think\facade\Cookie::get('tenant_keeplogin') === 'tenant-b-cookie' && empty(\think\facade\Cookie::$deletes), '代入会话退出保留其他租户保持登录Cookie');
    $assert((bool)\think\facade\Session::get('tenant_autologin_blocked') === true, '代入会话退出标记阻止无提示自动登录');
    $assert(\think\facade\Session::get('admin.id') === 1, '代入会话退出不影响平台身份会话');
    $assert($auth->autologin() === false, '代入会话退出后不自动登录其他租户');
    $assert(\think\facade\Cookie::get('tenant_keeplogin') === 'tenant-b-cookie' && !\think\facade\Session::has('tenant'), '阻止自动登录时保留Cookie且不恢复租户会话');

    $resetAll();
    $setPlatform();
    \TestState::$config['rocket']['loginip_check'] = true;
    \think\facade\Cookie::reset(['tenant_keeplogin' => 'tenant-b-cookie']);
    $row = $tenantRow();
    $auth = $setupTenantSession($row, [], ['admin_id' => 1, 'shop_id' => 5]);
    \TestState::$request->ip = '127.0.0.2';
    $assert($auth->isLogin() === false, '代入会话IP失效时拒绝登录');
    $assert((bool)\think\facade\Session::get('tenant_autologin_blocked') === true, '代入会话失效标记阻止无提示自动登录');
    $assert(\think\facade\Cookie::get('tenant_keeplogin') === 'tenant-b-cookie' && empty(\think\facade\Cookie::$deletes), '代入会话失效保留其他租户保持登录Cookie');
    $assert($auth->autologin() === false, '代入会话失效后不自动登录其他租户');

    $resetAll();
    $setPlatform();
    \think\facade\Session::set('tenant_autologin_blocked', 1);
    \think\facade\Cookie::reset(['tenant_keeplogin' => 'tenant-b-cookie']);
    \TestState::$dbFindResults['tenant'] = new \TestModel($tenantRow());
    $auth = new \app\tenant\library\AdminAuth();
    $assert($auth->login('tenant_main', 'secret', 0) === true, '显式普通登录可清除阻止标记并成功');
    $assert(!\think\facade\Session::has('tenant_autologin_blocked'), '显式普通登录清除自动登录阻止标记');
    $assert(in_array('tenant_keeplogin', \think\facade\Cookie::$deletes, true) && \think\facade\Cookie::get('tenant_keeplogin') === null, '显式普通登录未记住登录时清理旧保持登录Cookie');
    $assert(\think\facade\Session::get('tenant.id') === 10 && (string)\think\facade\Session::get('tenant.token') !== '', '显式普通登录建立新租户会话');

    $resetAll();
    $setPlatform();
    \think\facade\Cookie::reset(['tenant_keeplogin' => 'tenant-b-cookie']);
    \TestState::$dbFindResults['tenant'] = new \TestModel($tenantRow());
    $auth = new \app\tenant\library\AdminAuth();
    $assert($auth->login('tenant_main', 'secret', 3600) === true, '显式记住登录成功');
    $newKeepCookie = \think\facade\Cookie::get('tenant_keeplogin');
    $assert(is_string($newKeepCookie) && $newKeepCookie !== '' && $newKeepCookie !== 'tenant-b-cookie' && empty(\think\facade\Cookie::$deletes), '显式记住登录覆盖旧租户保持登录Cookie');
    $assert(!\think\facade\Session::has('tenant_autologin_blocked'), '显式记住登录不保留自动登录阻止标记');

    // ---- Profile 保存资料保留代入会话专有字段 ----
    $makeProfile = function ($request, $auth) {
        $reflection = new \ReflectionClass(\app\tenant\controller\general\Profile::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        foreach (['request' => $request, 'auth' => $auth] as $name => $value) {
            $property = $reflection->getProperty($name);
            $property->setAccessible(true);
            $property->setValue($controller, $value);
        }
        return $controller;
    };

    $resetAll();
    $setPlatform();
    $row = $tenantRow();
    $auth = new \app\tenant\library\AdminAuth();
    $safe = $auth->getEncryptSafecode(new \TestModel($row));
    $source = ['admin_id' => 1, 'admin_username' => 'platform_admin', 'shop_id' => 5, 'shop_name' => '测试租户', 'time' => 123];
    \think\facade\Session::reset([
        'tenant' => array_merge($row, [
            'token' => 'imp-token',
            'loginip' => '10.0.0.1',
            'logintime' => 123456,
            'loginfailure' => 0,
            'safecode' => $safe,
            'from_admin' => $source,
        ]),
        '__token__' => 'profile-token',
    ]);
    \TestState::$request = new \TestRequest();
    $request = \TestState::$request;
    $request->post = true;
    $request->ip = '10.0.0.1';
    $request->params = [
        'row' => ['email' => 'new@example.com', 'nickname' => '新昵称', 'password' => ''],
        '__token__' => 'profile-token',
    ];
    \TestState::$dbFindResults['tenant'] = null;
    $adminModel = new \TestModel($row);
    \app\tenant\model\TenantAdmin::$findResult = $adminModel;
    $profile = $makeProfile($request, $auth);
    $response = $capture(function () use ($profile) {
        $profile->update();
    });
    $sessionTenant = \think\facade\Session::get('tenant');
    $assert($response && $response->kind === 'success', 'Profile 保存个人资料成功');
    $assert(($sessionTenant['token'] ?? '') === 'imp-token' && ($sessionTenant['loginip'] ?? '') === '10.0.0.1', 'Profile 保存资料保留代入会话独立令牌和IP');
    $assert(($sessionTenant['logintime'] ?? 0) === 123456 && ($sessionTenant['from_admin']['admin_id'] ?? 0) === 1 && ($sessionTenant['from_admin']['shop_id'] ?? 0) === 5, 'Profile 保存资料保留代入会话时间与来源');
    $assert(($sessionTenant['safecode'] ?? '') === $auth->getEncryptSafecode($adminModel), 'Profile 保存资料刷新并保留安全码');
    $assert(($sessionTenant['email'] ?? '') === 'new@example.com' && ($sessionTenant['nickname'] ?? '') === '新昵称', 'Profile 保存资料同步更新会话资料字段');

    $dbRow = array_merge($row, [
        'email' => 'new@example.com',
        'nickname' => '新昵称',
        'token' => 'db-main-token',
        'loginip' => '127.0.0.1',
    ]);
    \app\tenant\model\TenantAdmin::$findResult = new \TestModel($dbRow);
    $setPlatform();
    \TestState::$config['rocket']['loginip_check'] = true;
    \TestState::$config['rocket']['login_unique'] = true;
    $request->ip = '10.0.0.1';
    $checkAuth = new \app\tenant\library\AdminAuth();
    $assert($checkAuth->isLogin() === true, 'Profile 保存代入资料后IP检查通过且不依赖数据库IP');

    $resetAll();
    $setPlatform();
    $row = $tenantRow();
    $auth = new \app\tenant\library\AdminAuth();
    $safe = $auth->getEncryptSafecode(new \TestModel($row));
    \think\facade\Session::reset([
        'tenant' => array_merge($row, ['safecode' => $safe]),
        '__token__' => 'profile-token',
    ]);
    \TestState::$request = new \TestRequest();
    $request = \TestState::$request;
    $request->post = true;
    $request->ip = '127.0.0.1';
    $request->params = [
        'row' => ['email' => 'normal@example.com', 'nickname' => '普通昵称', 'password' => ''],
        '__token__' => 'profile-token',
    ];
    \TestState::$dbFindResults['tenant'] = null;
    $adminModel = new \TestModel($row);
    \app\tenant\model\TenantAdmin::$findResult = $adminModel;
    $profile = $makeProfile($request, $auth);
    $response = $capture(function () use ($profile) {
        $profile->update();
    });
    $sessionTenant = \think\facade\Session::get('tenant');
    $assert($response && $response->kind === 'success', '普通租户 Profile 保存个人资料成功');
    $assert(($sessionTenant['token'] ?? '') === 'db-main-token' && ($sessionTenant['loginip'] ?? '') === '127.0.0.1' && !array_key_exists('from_admin', $sessionTenant), '普通租户 Profile 保存资料保留原会话字段且不注入代入来源');
    $assert(($sessionTenant['safecode'] ?? '') === $auth->getEncryptSafecode($adminModel), '普通租户 Profile 保存资料安全码有效');
    \app\tenant\model\TenantAdmin::$findResult = new \TestModel(array_merge($row, [
        'email' => 'normal@example.com',
        'nickname' => '普通昵称',
    ]));
    \TestState::$config['rocket']['loginip_check'] = true;
    \TestState::$config['rocket']['login_unique'] = true;
    $checkAuth = new \app\tenant\library\AdminAuth();
    $assert($checkAuth->isLogin() === true, '普通租户 Profile 保存资料后 IP 与令牌检查通过');

    \think\facade\Session::set('__token__', 'profile-token');
    $request->params['row']['password'] = 'new-test-pass';
    \app\tenant\model\TenantAdmin::$findResult = $adminModel;
    $response = $capture(function () use ($profile) {
        $profile->update();
    });
    $assert($response && $response->kind === 'success', '普通租户改密成功');
    $assert($adminModel['token'] === '' && \think\facade\Session::get('tenant.token') === '', '改密后会话同步模型已清空的令牌');
    $checkAuth = new \app\tenant\library\AdminAuth();
    $assert($checkAuth->isLogin() === true, '单点登录开启时普通租户改密后下一次请求仍通过');

    // ---- 列表删除与代入令牌独立安全随机且不可交叉使用 ----
    $resetAll();
    \TestState::$request->post = true;
    \TestState::$request->ajax = false;
    \TestState::$request->params = [];
    $setPlatform();
    $renderShopIndex = function () {
        // 非Ajax列表渲染由 index 用固定常量名生成独立随机令牌赋给模板
        $view = new class {
            public $assigned = [];

            public function assign($name, $value = null)
            {
                $this->assigned[$name] = $value;
                return $this;
            }

            public function fetch($template = '')
            {
                return '';
            }
        };
        $reflection = new \ReflectionClass(\app\admin\controller\tenant\Shop::class);
        $shopController = $reflection->newInstanceWithoutConstructor();
        foreach (['request' => \TestState::$request, 'view' => $view] as $name => $value) {
            $property = $reflection->getProperty($name);
            $property->setAccessible(true);
            $property->setValue($shopController, $value);
        }
        $shopController->index();
        return $view->assigned;
    };
    $assert(!(new \ReflectionClass(\app\admin\controller\tenant\Shop::class))->hasMethod('token_field'), '租户控制器不再暴露 token_field 可路由动作');

    $assigned = $renderShopIndex();
    $indexToken = (string)($assigned['indexToken'] ?? '');
    $directToken = (string)($assigned['directloginToken'] ?? '');
    $assert(strlen($indexToken) === 64 && ctype_xdigit($indexToken), '列表删除令牌首次渲染为独立安全随机值');
    $assert(strlen($directToken) === 64 && ctype_xdigit($directToken), '代入令牌首次渲染为独立安全随机值');
    $assert($indexToken !== $directToken, '列表删除令牌与代入令牌首次渲染值不同');
    $assert(\think\facade\Session::get('__token_tenant_shop_index__') === $indexToken && \think\facade\Session::get('__token_tenant_shop_directlogin__') === $directToken, '列表删除与代入令牌分别写入会话');

    $request = \TestState::$request;
    $assert($request->checkToken('__token_tenant_shop_directlogin__', ['__token_tenant_shop_directlogin__' => $indexToken]) === false, '列表删除令牌值不能通过代入校验');
    $assert($request->checkToken('__token_tenant_shop_index__', ['__token_tenant_shop_index__' => $indexToken]) === true, '列表删除令牌仅能通过自身字段校验');

    $assigned = $renderShopIndex();
    $directToken2 = (string)($assigned['directloginToken'] ?? '');
    $indexToken2 = (string)($assigned['indexToken'] ?? '');
    $assert($directToken2 !== $directToken && $directToken2 !== $indexToken && strlen($directToken2) === 64, '刷新后生成新的独立随机代入令牌');
    $assert($indexToken2 !== $indexToken, '刷新渲染同步更新列表删除令牌');
    $assert($request->checkToken('__token_tenant_shop_directlogin__', ['__token_tenant_shop_directlogin__' => $directToken]) === false, '过期代入令牌被拒绝');

    $assigned = $renderShopIndex();
    $directToken3 = (string)($assigned['directloginToken'] ?? '');
    $assert($directToken3 !== $directToken2 && $request->checkToken('__token_tenant_shop_directlogin__', ['__token_tenant_shop_directlogin__' => $directToken3]) === true, '刷新后的新代入令牌可通过校验');

    // ---- directlogin 严格校验原始POST方法与单一数据库范围正整数ID ----
    $resetAll();
    \TestState::$request->post = true;
    \TestState::$request->rawMethod = 'GET';
    \TestState::$request->effectiveMethod = 'POST';
    \TestState::$request->params = ['ids' => 5, '__token_tenant_shop_directlogin__' => 'valid-token'];
    \think\facade\Session::set('__token_tenant_shop_directlogin__', 'valid-token');
    $platform = $setPlatform();
    $shopController = $makeShop(['id' => 5, 'name' => '测试租户', 'status' => 2], $platform, $tenantRow());
    $response = $capture(function () use ($shopController) {
        $shopController->directlogin(5);
    });
    $assert($response && $response->kind === 'error' && $response->msg === 'Invalid parameters', 'directlogin 拒绝原始方法非POST的伪造请求');
    $assert(!\think\facade\Session::has('tenant') && count(\TestState::$dbUpdates) === 0, 'directlogin 原始方法非法时不建立会话也不写库');

    $resetAll();
    \TestState::$request->post = true;
    \TestState::$request->rawMethod = 'POST';
    \TestState::$request->effectiveMethod = 'GET';
    \TestState::$request->params = ['ids' => 5, '__token_tenant_shop_directlogin__' => 'valid-token'];
    \think\facade\Session::set('__token_tenant_shop_directlogin__', 'valid-token');
    $platform = $setPlatform();
    $shopController = $makeShop(['id' => 5, 'name' => '测试租户', 'status' => 2], $platform, $tenantRow());
    $response = $capture(function () use ($shopController) {
        $shopController->directlogin(5);
    });
    $assert($response && $response->kind === 'error' && $response->msg === 'Invalid parameters', 'directlogin 拒绝方法覆盖为非POST的请求');
    $assert(\think\facade\Session::$regenerations === 0 && !\think\facade\Session::has('tenant'), 'directlogin 方法非法时不轮换会话或建立会话');

    $invalidShopIds = [
        '5.0', '5.9', '5abc', '5,6', '05', '+5', ' 5', '5 ', '1e2', '0', '-5',
        '2147483648', '99999999999999999999', 2147483648, 1.5, [5], true, false, null,
    ];
    foreach ($invalidShopIds as $invalidShopId) {
        $resetAll();
        \TestState::$request->post = true;
        \TestState::$request->rawMethod = 'POST';
        \TestState::$request->effectiveMethod = 'POST';
        \TestState::$request->params = ['ids' => 5, '__token_tenant_shop_directlogin__' => 'valid-token'];
        if ($invalidShopId === null) {
            \TestState::$request->params['ids'] = [5];
        }
        \think\facade\Session::set('__token_tenant_shop_directlogin__', 'valid-token');
        $platform = $setPlatform();
        $shopController = $makeShop(['id' => 5, 'name' => '测试租户', 'status' => 2], $platform, $tenantRow());
        $response = $capture(function () use ($shopController, $invalidShopId) {
            $shopController->directlogin($invalidShopId);
        });
        $label = is_scalar($invalidShopId) ? var_export($invalidShopId, true) : gettype($invalidShopId);
        $assert($response && $response->kind === 'error' && $response->msg === 'Invalid parameters', 'directlogin 严格拒绝非法租户ID:' . $label);
        $assert(!\think\facade\Session::has('tenant') && \think\facade\Session::$regenerations === 0, 'directlogin 非法租户ID不建立会话:' . $label);
    }

    $resetAll();
    \TestState::$request->post = true;
    \TestState::$request->rawMethod = 'POST';
    \TestState::$request->effectiveMethod = 'POST';
    \TestState::$request->params = ['ids' => '5', '__token_tenant_shop_directlogin__' => 'valid-token'];
    \think\facade\Session::set('__token_tenant_shop_directlogin__', 'valid-token');
    \think\facade\Cookie::reset(['tenant_keeplogin' => 'tenant-b-cookie']);
    $platform = $setPlatform();
    $shopController = $makeShop(['id' => 5, 'name' => '测试租户', 'status' => 2], $platform, $tenantRow());
    $response = $capture(function () use ($shopController) {
        $shopController->directlogin('5');
    });
    $assert($response && $response->kind === 'redirect' && $response->url === '/tenant/index/index', 'directlogin 接受严格正整数ID字符串');
    $assert((\think\facade\Session::get('tenant.id') ?? 0) === 10 && (\think\facade\Session::get('tenant.from_admin.shop_id') ?? 0) === 5, 'directlogin 合法ID保留归属与代入来源');
    $assert(\think\facade\Cookie::get('tenant_keeplogin') === 'tenant-b-cookie' && empty(\think\facade\Cookie::$deletes), 'directlogin 保留其他租户保持登录Cookie');
    $assert((bool)\think\facade\Session::get('tenant_autologin_blocked') === true, 'directlogin 代入会话标记阻止退出后无提示切换');

    $resetAll();
    $platform = $setPlatform();
    $shopController = $makeShop(['id' => 5, 'name' => '测试租户', 'status' => 2], $platform, $tenantRow());
    $normalize = new \ReflectionMethod(\app\admin\controller\tenant\Shop::class, 'normalizeShopId');
    $normalize->setAccessible(true);
    $assert($normalize->invoke($shopController, 2147483647) === 2147483647 && $normalize->invoke($shopController, '2147483647') === 2147483647, 'directlogin 接受数据库范围内最大正整数ID');
    $assert($normalize->invoke($shopController, 2147483648) === 0 && $normalize->invoke($shopController, '9223372036854775807') === 0, 'directlogin 拒绝超出数据库范围的正整数ID');
    $assert($normalize->invoke($shopController, '5.0') === 0 && $normalize->invoke($shopController, '5abc') === 0 && $normalize->invoke($shopController, [5]) === 0, 'directlogin 校验不执行宽松强转');

    $failed = 0;
    foreach ($results as [$name, $ok]) {
        echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;
        if (!$ok) {
            $failed++;
        }
    }
    echo sprintf('TOTAL: %d, FAILED: %d', count($results), $failed) . PHP_EOL;
    exit($failed > 0 ? 1 : 0);
}
