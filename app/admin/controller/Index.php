<?php

declare(strict_types=1);

namespace app\admin\controller;

use app\admin\model\AdminLog;
use app\common\controller\Backend;
use think\facade\Config;
use think\facade\Event;
use think\facade\Session;
use think\facade\Validate;

/**
 * 后台首页
 * @internal
 */
class Index extends Backend
{

    protected $noNeedLogin = ['login'];
    protected $noNeedRight = ['index', 'logout'];
    protected $layout = '';

    /** 登录/退出表单独立会话令牌键，避免同浏览器多表单共用默认令牌互相覆盖 */
    private const AUTH_TOKEN_KEYS = [
        'login'  => '__token_admin_index_login__',
        'logout' => '__token_admin_index_logout__',
    ];

    /** 记录后台退出令牌所属登录身份指纹的会话键 */
    private const LOGOUT_IDENTITY_KEY = '__token_admin_index_logout_identity__';

    public function initialize()
    {
        parent::initialize();
        //移除HTML标签
        $this->request->filter('trim,strip_tags,htmlspecialchars');
    }

    /** 计算当前后台登录身份指纹，登录身份变化后旧退出令牌自动失效 */
    protected function logoutIdentity(): string
    {
        $admin = Session::get('admin');
        if (!is_array($admin)) {
            return '';
        }
        $id = isset($admin['id']) ? (string)$admin['id'] : '';
        $token = isset($admin['token']) ? (string)$admin['token'] : '';
        if ($id === '' && $token === '') {
            return '';
        }
        return hash('sha256', $id . "\0" . $token);
    }

    /** 生成指定认证动作的随机令牌并写入独立会话键，退出令牌同时绑定当前登录身份 */
    protected function issueAuthToken(string $action): string
    {
        $token = $this->request->buildToken(self::AUTH_TOKEN_KEYS[$action], static function ($seed = null) {
            return bin2hex(random_bytes(32));
        });
        if ($action === 'logout') {
            Session::set(self::LOGOUT_IDENTITY_KEY, $this->logoutIdentity());
        }
        return $token;
    }

    /** 获取后台退出令牌：同动作 GET 复用当前有效且登录身份未变的随机令牌 */
    protected function reusableLogoutToken(): string
    {
        $current = Session::get(self::AUTH_TOKEN_KEYS['logout']);
        $identity = Session::get(self::LOGOUT_IDENTITY_KEY);
        if (is_string($current) && preg_match('/^[a-f0-9]{64}$/D', $current)
            && is_string($identity) && hash_equals($identity, $this->logoutIdentity())) {
            return $current;
        }
        return $this->issueAuthToken('logout');
    }

    /** 判断原始请求方法与有效请求方法是否均为 POST */
    protected function isRealPost(): bool
    {
        return strtoupper((string)$this->request->method(true)) === 'POST'
            && strtoupper((string)$this->request->method()) === 'POST';
    }

    /** 校验并轮换指定认证动作的 POST 体令牌，退出令牌同时校验登录身份，返回[是否有效, 新令牌] */
    protected function consumeAuthToken(string $action): array
    {
        $key = self::AUTH_TOKEN_KEYS[$action];
        $expected = Session::get($key);
        $provided = $this->request->post('__token__', '', null);
        $identityValid = true;
        Session::delete($key);
        if ($action === 'logout') {
            $identity = Session::get(self::LOGOUT_IDENTITY_KEY);
            $identityValid = is_string($identity) && hash_equals($identity, $this->logoutIdentity());
            Session::delete(self::LOGOUT_IDENTITY_KEY);
        }
        $newToken = $this->issueAuthToken($action);
        $valid = $identityValid && is_string($expected) && $expected !== ''
            && is_string($provided) && $provided !== ''
            && hash_equals($expected, $provided);
        return [$valid, $newToken];
    }

    /** 生成全局清缓存前端令牌配置，仅授权角色可见 */
    protected function wipecacheConfig(): array
    {
        if (!$this->auth->isSuperAdmin() && !$this->auth->check('ajax/wipecache')) {
            return [];
        }
        $tokenName = Session::get('wipecache_token_name');
        if (!is_string($tokenName) || !preg_match('/^__token_wipecache_[a-f0-9]{32}__$/D', $tokenName)) {
            $tokenName = '__token_wipecache_' . bin2hex(random_bytes(16)) . '__';
            Session::set('wipecache_token_name', $tokenName);
        }
        return [
            'tokenName' => $tokenName,
            'token'     => $this->buildCsrfToken($tokenName),
        ];
    }

    /**
     * 后台首页
     */
    public function index()
    {
        $cookieArr = ['adminskin' => "/^skin\-([a-z\-]+)\$/i", 'multiplenav' => "/^(0|1)\$/", 'multipletab' => "/^(0|1)\$/", 'show_submenu' => "/^(0|1)\$/"];
        foreach ($cookieArr as $key => $regex) {
            $cookieValue = $this->request->cookie($key);
            if (!is_null($cookieValue) && preg_match($regex, $cookieValue)) {
                Config::set([$key => $cookieValue], 'rocket');
            }
        }

        //左侧菜单
        list($menulist, $navlist, $fixedmenu, $referermenu) = $this->auth->getSidebar([
            'dashboard' => 'hot',
            'addon'     => ['new', 'red', 'badge'],
            'auth.rule' => __('Menu'),
        ], $this->view->site['fixedpage']);
        $action = $this->request->request('action');
        if ($this->request->isPost()) {
            if ($action == 'refreshmenu') {
                $this->success('', null, ['menulist' => $menulist, 'navlist' => $navlist]);
            }
        }
        //页面水印：占位符替换后交由模板静态渲染，与首屏同帧出现，不依赖 JS
        $watermarkAdmin = $this->auth->getUserInfo();
        $this->view->assign('watermarkText', config('rocket.watermark') ? strtr((string)config('rocket.watermark_text'), [
            '{nickname}' => $watermarkAdmin ? $watermarkAdmin['nickname'] : '',
            '{username}' => $watermarkAdmin ? $watermarkAdmin['username'] : '',
            '{date}'     => date('Y-m-d'),
            '{time}'     => date('H:i'),
        ]) : '');
        $config = [
            'cookie'     => ['prefix' => ''],
            //无操作自动登出秒数,0 表示不启用
            'autoLogout' => (int)config('rocket.auto_logout'),
        ];
        $wipecacheConfig = $this->wipecacheConfig();
        if ($wipecacheConfig) {
            $config['wipecache'] = $wipecacheConfig;
        }
        $this->assignconfig($config);
        $this->view->assign('menulist', $menulist);
        $this->view->assign('navlist', $navlist);
        $this->view->assign('fixedmenu', $fixedmenu);
        $this->view->assign('referermenu', $referermenu);
        $this->view->assign('title', __('Home'));
        return $this->view->fetch();
    }

    /**
     * 管理员登录
     */
    public function login()
    {
        $url = $this->request->get('url', '', 'url_clean');
        $url = $url ?: (string)url('index/index', [], false);
        if ($this->auth->isLogin()) {
            $this->success(__("You have logged in, do not login again"), $url);
        }
        //保持会话有效时长，单位:小时
        $keeyloginhours = 24;
        if ($this->isRealPost()) {
            [$tokenValid, $newToken] = $this->consumeAuthToken('login');
            if (!$tokenValid) {
                $this->error(__('Token verification error'), $url, ['token' => $newToken]);
            }
            $username = $this->request->post('username');
            $password = $this->request->post('password', '', null);
            $keeplogin = $this->request->post('keeplogin');
            $rule = [
                'username|' . __('Username')  => 'require|length:3,30',
                'password|' . __('Password')  => 'require|length:3,30',
            ];
            $data = [
                'username'  => $username,
                'password'  => $password,
            ];
            if (Config::get('rocket.login_captcha')) {
                $rule['captcha|' . __('Captcha')] = 'require|captcha';
                $data['captcha'] = $this->request->post('captcha');
            }
            $validate = Validate::rule($rule);
            $result = $validate->check($data);
            if (!$result) {
                $this->error($validate->getError(), $url, ['token' => $newToken]);
            }
            AdminLog::setTitle(__('Login'));
            $result = $this->auth->login($username, $password, $keeplogin ? $keeyloginhours * 3600 : 0);
            if ($result === true) {
                Event::trigger("admin_login_after", $this->request);
                $this->success(__('Login successful'), $url, ['url' => $url, 'id' => $this->auth->id, 'username' => $username, 'avatar' => $this->auth->avatar]);
            } else {
                $msg = $this->auth->getError();
                $msg = $msg ?: __('Username or password is incorrect');
                $this->error($msg, $url, ['token' => $newToken]);
            }
        }

        // 根据客户端的cookie,判断是否可以自动登录
        if ($this->auth->autologin()) {
            Session::delete("referer");
            $this->redirect($url);
        }
        $background = Config::get('rocket.login_background');
        $background = $background ? (stripos($background, 'http') === 0 ? $background : config('site.cdnurl') . $background) : '';
        $this->view->assign('keeyloginhours', $keeyloginhours);
        $this->view->assign('background', $background);
        $this->view->assign('title', __('Login'));
        Event::trigger("admin_login_init", $this->request);
        $this->view->assign('authToken', $this->issueAuthToken('login'));
        return $this->view->fetch();
    }

    /**
     * 退出登录
     */
    public function logout()
    {
        if ($this->isRealPost()) {
            //Referer同源校验，允许为空
            $referer = $this->request->server('HTTP_REFERER');
            if ($referer && strtolower((string)parse_url($referer, PHP_URL_HOST)) != strtolower($this->request->host(true))) {
                $this->error(__('Invalid request'));
            }
            [$tokenValid, $newToken] = $this->consumeAuthToken('logout');
            if (!$tokenValid) {
                $this->error(__('Token verification error'), '', ['token' => $newToken, '__token__' => $newToken], 3, ['__token__' => $newToken]);
            }

            AdminLog::setTitle(__('Logout'));
            // TODO:传递参数给访问日志调用
            $this->auth->backendlog = $this->request->session('admin');

            $this->auth->logout();
            Event::trigger("admin_logout_after", $this->request);
            $this->success(__('Logout successful'), 'index/login');
        }
        //GET 阶段不自动提交注销：复用当前有效退出令牌供多标签页共享确认表单，Token 在 POST 中校验并消费
        $this->view->assign('authToken', $this->reusableLogoutToken());
        $this->view->assign('title', __('Logout'));
        return $this->view->fetch();
    }
}
