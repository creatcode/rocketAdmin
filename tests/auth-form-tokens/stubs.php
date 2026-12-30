<?php

/**
 * 认证表单令牌隔离测试替身：
 * 使用真实 ThinkPHP 请求/会话令牌实现、真实模板与验证器，仅内存替代认证、事件、日志与视图渲染。
 */

namespace {
    class AuthFormState
    {
        /** @var array<string> 记录触发的事件名 */
        public static $events = [];
        /** @var array<string> 记录平台登录日志标题 */
        public static $adminLogTitles = [];
        /** @var array<string> 记录租户登录日志标题 */
        public static $tenantLogTitles = [];

        public static function reset()
        {
            self::$events = [];
            self::$adminLogTitles = [];
            self::$tenantLogTitles = [];
        }
    }

    class AuthFormTestSession extends \think\Session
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

        public function clear()
        {
            $this->data = [];
        }
    }

    class AuthFormTestAuth
    {
        public $id = null;
        public $token = 'test-login';
        public $avatar = '';
        public $backendlog = null;
        public $isLogin = false;
        public $loginResult = true;
        public $error = '';
        public $autologinResult = false;
        public $loginCalls = [];
        public $logoutCalls = 0;
        public $autologinCalls = 0;
        public $superAdmin = false;
        public $wipecacheAllowed = false;
        public $sidebar = ['', '', ['id' => '1', 'title' => 'Home', 'url' => '/admin.php/index/index', 'icon' => 'fa-dashboard'], []];

        /** 返回模拟的会员登录凭据。 */
        public function getToken()
        {
            return $this->token;
        }

        public function isLogin()
        {
            return $this->isLogin;
        }

        /** 返回模板所需侧边栏数据，隔离真实菜单查询 */
        public function getSidebar($params = [], $fixedpage = null)
        {
            return $this->sidebar;
        }

        /** 返回管理员信息，隔离真实管理员查询 */
        public function getUserInfo($uid = null)
        {
            return ['nickname' => 'Admin', 'username' => 'admin'];
        }

        /** 支持后台首页水印/清缓存配置渲染 */
        public function isSuperAdmin()
        {
            return $this->superAdmin;
        }

        /** 支持清缓存权限配置渲染 */
        public function check($name, $uid = '', $relation = 'or', $mode = 'url')
        {
            return $this->superAdmin || ($this->wipecacheAllowed && $name === 'ajax/wipecache');
        }

        public function login($username, $password, $keep = 0)
        {
            $this->loginCalls[] = [$username, $password, $keep];
            return $this->loginResult;
        }

        public function logout()
        {
            $this->logoutCalls++;
            return true;
        }

        public function getError()
        {
            return $this->error;
        }

        public function autologin()
        {
            $this->autologinCalls++;
            return $this->autologinResult;
        }
    }

    class AuthFormTestEvent extends \think\Event
    {
        public function __construct(\think\App $app)
        {
            parent::__construct($app);
        }

        public function trigger($event, $params = null, $once = false)
        {
            \AuthFormState::$events[] = is_object($event) ? get_class($event) : (string)$event;
            return null;
        }
    }

    class AuthFormTestLang extends \think\Lang
    {
        public function __construct()
        {
        }

        public function get(?string $name = null, array $vars = [], string $range = '')
        {
            return $name;
        }

        public function has(string $name, string $range = ''): bool
        {
            return false;
        }

        public function load($file, $range = ''): array
        {
            return [];
        }

        public function getLangSet(): string
        {
            return 'zh-cn';
        }
    }

    class AuthFormTestView extends \think\View
    {
        public $assigned = [];
        public $config = [];
        public $site = ['name' => 'Test', 'cdnurl' => '', 'version' => '1.0.0', 'fixedpage' => ['id' => '1', 'title' => 'Home', 'url' => '/admin.php/index/index', 'icon' => 'fa-dashboard']];
        public $template = '';
        public $html = '';

        public static $root;
        public static $runtime;
        public static $viewPath;
        public static $defaultTemplate = '';
        public static $skipTemplate = false;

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
            $this->template = $template !== '' ? $template : self::$defaultTemplate;
            if (self::$skipTemplate) {
                $this->html = '<template:' . $this->template . '>';
                return $this->html;
            }
            $engine = new \think\Template([
                'view_path' => self::$viewPath,
                'view_suffix' => 'html',
                'cache_path' => self::$runtime . '/view/',
            ]);
            $defaults = [
                'site' => ['name' => 'Test', 'cdnurl' => '', 'version' => '1.0.0'],
                'admin' => ['avatar' => '', 'nickname' => ''],
                'config' => array_merge(['language' => 'zh-cn'], is_array($this->config) ? $this->config : []),
                'Think' => ['config' => [
                    'site' => ['name' => 'Test', 'version' => '1.0.0'],
                    'rocket' => ['login_captcha' => false, 'adminskin' => '', 'tenantskin' => ''],
                    'captcha' => ['length' => 4],
                    'app' => ['app_debug' => false],
                ]],
                'Request' => ['env' => ['app_debug' => false]],
            ];
            ob_start();
            try {
                $engine->fetch($this->template, array_merge($defaults, $this->assigned, $vars));
            } finally {
                $this->html = (string)ob_get_clean();
            }
            return $this->html;
        }
    }
}

namespace app\admin\model {
    class AdminLog
    {
        public static function setTitle($title)
        {
            \AuthFormState::$adminLogTitles[] = $title;
        }
    }
}

namespace app\tenant\model {
    class TenantAdminLog
    {
        public static function setTitle($title)
        {
            \AuthFormState::$tenantLogTitles[] = $title;
        }
    }
}
