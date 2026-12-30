<?php

declare(strict_types=1);

namespace app\tenant\controller;

use app\tenant\model\TenantAdminLog as AdminLog;
use app\common\controller\TenantBackend;
use think\facade\Config;
use think\facade\Event;
use think\facade\Session;
use think\facade\Validate;

/**
 * 后台首页
 * @internal
 */
class Index extends TenantBackend
{

    protected $noNeedLogin = ['login'];
    protected $noNeedRight = ['index', 'logout'];
    protected $layout = '';

    /** 登录/退出表单独立会话令牌键，避免同浏览器多表单共用默认令牌互相覆盖 */
    private const AUTH_TOKEN_KEYS = [
        'login'  => '__token_tenant_index_login__',
        'logout' => '__token_tenant_index_logout__',
    ];

    public function initialize()
    {
        parent::initialize();
        //移除HTML标签
        $this->request->filter('trim,strip_tags,htmlspecialchars');
    }

    /** 将退出表单绑定到当前账号和本次登录凭据。 */
    protected function logoutIdentity(): string
    {
        $id = (string)$this->auth->id;
        $token = (string)$this->auth->token;
        return $id !== '' && $token !== '' ? hash('sha256', $id . "\0" . $token) : '';
    }

    /** 生成指定认证动作的随机令牌并写入独立会话键 */
    protected function issueAuthToken(string $action): string
    {
        $key = self::AUTH_TOKEN_KEYS[$action];
        if ($action === 'logout') {
            Session::set($key . '_identity', $this->logoutIdentity());
        }
        return $this->request->buildToken($key, static function ($seed = null) {
            return bin2hex(random_bytes(32));
        });
    }

    /** 判断原始请求方法与有效请求方法是否均为 POST */
    protected function isRealPost(): bool
    {
        return strtoupper((string)$this->request->method(true)) === 'POST'
            && strtoupper((string)$this->request->method()) === 'POST';
    }

    /** 校验并轮换指定认证动作的 POST 体令牌，返回[是否有效, 新令牌] */
    protected function consumeAuthToken(string $action): array
    {
        $key = self::AUTH_TOKEN_KEYS[$action];
        $expected = Session::get($key);
        $provided = $this->request->post('__token__', '', null);
        $identityValid = true;
        if ($action === 'logout') {
            $identity = Session::get($key . '_identity');
            $identityValid = is_string($identity) && $identity !== '' && hash_equals($identity, $this->logoutIdentity());
        }
        Session::delete($key);
        $newToken = $this->issueAuthToken($action);
        $valid = $identityValid && is_string($expected) && $expected !== ''
            && is_string($provided) && $provided !== ''
            && hash_equals($expected, $provided);
        return [$valid, $newToken];
    }

    /**
     * 后台首页
     */
    public function index()
    {
        $cookieArr = ['tenantskin' => "/^skin\-([a-z\-]+)\$/i", 'multiplenav' => "/^(0|1)\$/", 'multipletab' => "/^(0|1)\$/", 'show_submenu' => "/^(0|1)\$/"];
        foreach ($cookieArr as $key => $regex) {
            $cookieValue = $this->request->cookie($key);
            if (!is_null($cookieValue) && preg_match($regex, $cookieValue)) {
                Config::set([$key => $cookieValue], 'rocket');
            }
        }

        //左侧菜单
        list($menulist, $navlist, $fixedmenu, $referermenu) = $this->auth->getSidebar([
            'dashboard' => 'hot',
        ], $this->view->site['fixedpage']);
        $action = $this->request->request('action');
        if ($this->request->isPost()) {
            if ($action == 'refreshmenu') {
                $this->success('', null, ['menulist' => $menulist, 'navlist' => $navlist]);
            }
        }
        $this->assignconfig('cookie', ['prefix' => '']);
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
        $url = $url ?: (string) url('index/index', [], false);
        if ($this->auth->isLogin()) {
            $this->success(__("You have logged in, do not login again"), $url);
        }
        //保持会话有效时长，单位小时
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
                Event::trigger("tenant_login_after", $this->request);
                $this->success(__('Login successful'), $url, ['url' => $url, 'id' => $this->auth->id, 'username' => $username, 'avatar' => $this->auth->avatar]);
            } else {
                $msg = $this->auth->getError();
                $msg = $msg ? $msg : __('Username or password is incorrect');
                $this->error($msg, $url, ['token' => $newToken]);
            }
        }

        // 根据客户端的cookie,判断是否可以自动登录
        if ($this->auth->autologin()) {
            Session::delete("tenant.referer");
            $this->redirect($url);
        }
        $background = Config::get('rocket.login_background');
        $background = $background ? (stripos($background, 'http') === 0 ? $background : config('site.cdnurl') . $background) : '';
        $this->view->assign('keeyloginhours', $keeyloginhours);
        $this->view->assign('background', $background);
        $this->view->assign('title', __('Login'));
        Event::trigger("tenant_login_init", $this->request);
        $this->view->assign('authToken', $this->issueAuthToken('login'));
        return $this->view->fetch();
    }

    /**
     * 退出登录
     */
    public function logout()
    {
        if ($this->isRealPost()) {
            // 校验 Referer 是否来自本站（允许为空）并校验 Token，防止跨站请求伪造退出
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
            $this->auth->backendlog = $this->request->session('tenant');

            $this->auth->logout();
            Event::trigger("tenant_logout_after", $this->request);
            $this->success(__('Logout successful'), 'index/login');
        }
        //GET 阶段不自动提交注销：返回需用户确认的 POST 表单，Token 在 POST 中校验
        $this->view->assign('authToken', $this->issueAuthToken('logout'));
        $this->view->assign('title', __('Logout'));
        return $this->view->fetch();
    }
}

