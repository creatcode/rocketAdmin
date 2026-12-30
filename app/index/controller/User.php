<?php

namespace app\index\controller;

use app\common\controller\Frontend;
use app\common\library\Ems;
use app\common\library\Sms;
use app\common\model\Attachment;
use app\index\validate\User as ValidateUser;
use think\facade\Config;
use think\facade\Cookie;
use think\facade\Event;
use think\facade\Session;

/**
 * 会员中心
 */
class User extends Frontend
{
    protected $layout = 'default';
    protected $noNeedLogin = ['login', 'register', 'third'];
    protected $noNeedRight = ['*'];

    /** 登录/退出表单独立会话令牌键，避免同浏览器多表单共用默认令牌互相覆盖 */
    private const AUTH_TOKEN_KEYS = [
        'login'  => '__token_index_user_login__',
        'logout' => '__token_index_user_logout__',
    ];

    public function initialize()
    {
        parent::initialize();
        $auth = $this->auth;

        if (!Config::get('rocket.usercenter')) {
            $this->error(__('User center already closed'), '/');
        }

        //监听注册登录退出的事件
        Event::listen('user_login_successed', function ($user) use ($auth) {
            $expire = $this->request->post('keeplogin') ? 30 * 86400 : 0;
            Cookie::set('uid', $user->id, $expire);
            Cookie::set('token', $auth->getToken(), $expire);
        });
        Event::listen('user_register_successed', function ($user) use ($auth) {
            Cookie::set('uid', $user->id);
            Cookie::set('token', $auth->getToken());
        });
        Event::listen('user_delete_successed', function ($user) use ($auth) {
            Cookie::delete('uid');
            Cookie::delete('token');
        });
        Event::listen('user_logout_successed', function ($user) use ($auth) {
            Cookie::delete('uid');
            Cookie::delete('token');
        });
    }

    /** 将退出表单绑定到当前账号和本次登录凭据。 */
    protected function logoutIdentity(): string
    {
        $id = (string)$this->auth->id;
        $token = (string)$this->auth->getToken();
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
     * 会员中心
     */
    public function index()
    {
        $this->view->assign('title', __('User center'));
        return $this->view->fetch();
    }

    /**
     * 注册会员
     */
    public function register()
    {
        $url = $this->request->request('url', '', 'url_clean');
        if ($this->auth->id) {
            $this->success(__('You have logged in, do not login again'), $url ?: (string)url('user/index'));
        }
        if ($this->request->isPost()) {
            $username = $this->request->post('username');
            $password = $this->request->post('password', '', null);
            $email = $this->request->post('email');
            $mobile = $this->request->post('mobile', '');
            $captcha = $this->request->post('captcha');
            $token = $this->request->post('__token__');
            // 数据验证（含CSRF令牌），通过后再校验验证码，避免无效表单浪费验证码
            $validate = validate(ValidateUser::class, [], false, false);
            $result = $validate->scene('register')->check([
                'username'  => $username,
                'password'  => $password,
                'email'     => $email,
                'mobile'    => $mobile,
                '__token__' => $token,
            ]);
            if (!$result) {
                $this->error(__($validate->getError()), null, ['token' => $this->request->buildToken()]);
                return false;
            }
            //验证码
            $captchaResult = true;
            $captchaType = config('rocket.user_register_captcha');
            if ($captchaType) {
                if ($captchaType == 'mobile') {
                    //注册是最终业务入口，校验通过后立即消费，避免同一验证码被重复使用
                    $captchaResult = Sms::check($mobile, $captcha, 'register', true);
                } elseif ($captchaType == 'email') {
                    $captchaResult = Ems::check($email, $captcha, 'register', true);
                } elseif ($captchaType == 'wechat') {
                    $captchaResult = !empty(get_addon_info('wechat')['state'])
                        && is_callable([\addons\wechat\model\WechatCaptcha::class, 'check'])
                        && \addons\wechat\model\WechatCaptcha::check($captcha, 'register');
                } elseif ($captchaType == 'text') {
                    $captchaResult = is_string($captcha) && captcha_check($captcha);
                }
            }
            if (!$captchaResult) {
                //表单校验已消费CSRF令牌，返回新令牌供重试
                $this->error(__('Captcha is incorrect'), null, ['token' => $this->request->buildToken()]);
            }

            if ($this->auth->register($username, $password, $email, $mobile)) {
                $this->success(__('Sign up successful'), $url ?: (string)url('user/index'));
            } else {
                $this->error($this->auth->getError(), null, ['token' => $this->request->buildToken()]);
            }
        }
        //判断来源
        $referer = $this->request->server('HTTP_REFERER');
        if (!$url && $referer && !preg_match("/(user\/login|user\/register|user\/logout)/i", $referer)) {
            $url = $referer;
        }
        $this->view->assign('captchaType', config('rocket.user_register_captcha'));
        $this->view->assign('url', $url);
        $this->view->assign('title', __('Register'));
        return $this->view->fetch();
    }

    /**
     * 会员登录
     */
    public function login()
    {
        $url = $this->request->request('url', '', 'url_clean');
        if ($this->auth->id) {
            $this->success(__('You have logged in, do not login again'), $url ?: (string)url('user/index'));
        }
        if ($this->isRealPost()) {
            [$tokenValid, $newToken] = $this->consumeAuthToken('login');
            if (!$tokenValid) {
                $this->error(__('Token verification error'), null, ['token' => $newToken]);
            }
            $account = $this->request->post('account');
            $password = $this->request->post('password', '', null);
            $keeplogin = (int)$this->request->post('keeplogin');

            // 数据验证
            $validate = validate(ValidateUser::class, [], false, false);
            $result = $validate->scene('login')->check([
                'account'   => $account,
                'password'  => $password,
            ]);
            if (!$result) {
                $this->error(__($validate->getError()), null, ['token' => $newToken]);
                return false;
            }

            if ($this->auth->login($account, $password)) {
                $this->success(__('Logged in successful'), $url ?: (string)url('user/index'));
            } else {
                $this->error($this->auth->getError(), null, ['token' => $newToken]);
            }
        }
        //判断来源
        $referer = $this->request->server('HTTP_REFERER');
        if (
            !$url && (strtolower(parse_url($referer, PHP_URL_HOST)) == strtolower($this->request->host()))
            && !preg_match("/(user\/login|user\/register|user\/logout)/i", $referer)
        ) {
            $url = $referer;
        }
        $this->view->assign('url', $url);
        $this->view->assign('title', __('Login'));
        $this->view->assign('authToken', $this->issueAuthToken('login'));
        return $this->view->fetch();
    }

    /**
     * 退出登录
     */
    public function logout()
    {
        if ($this->isRealPost()) {
            //Referer同源校验
            $referer = $this->request->server('HTTP_REFERER');
            if (!$referer || strtolower((string)parse_url($referer, PHP_URL_HOST)) != strtolower($this->request->host(true))) {
                $this->error(__('Invalid request'));
            }
            [$tokenValid, $newToken] = $this->consumeAuthToken('logout');
            if (!$tokenValid) {
                $this->error(__('Token verification error'), '', ['token' => $newToken, '__token__' => $newToken], 3, ['__token__' => $newToken]);
            }
            //退出本站
            $this->auth->logout();
            $this->success(__('Logout successful'), (string)url('user/index'));
        }
        //GET 阶段不自动提交注销：返回需用户确认的 POST 表单，Token 在 POST 中校验
        $this->view->assign('authToken', $this->issueAuthToken('logout'));
        $this->view->assign('title', __('Logout'));
        return $this->view->fetch('user/logout');
    }

    /**
     * 个人信息
     */
    public function profile()
    {
        $this->view->assign('title', __('Profile'));
        return $this->view->fetch();
    }

    /**
     * 修改密码
     */
    public function changepwd()
    {
        if ($this->request->isPost()) {
            $oldpassword = $this->request->post("oldpassword", '', null);
            $newpassword = $this->request->post("newpassword", '', null);
            $renewpassword = $this->request->post("renewpassword", '', null);
            $token = $this->request->post('__token__');
            // 数据验证
            $validate = validate(ValidateUser::class, [], false, false);
            $result = $validate->scene('changepwd')->check([
                'oldpassword'   => $oldpassword,
                'newpassword'   => $newpassword,
                'renewpassword' => $renewpassword,
                '__token__'     => $token,
            ]);
            if (!$result) {
                $this->error(__($validate->getError()), null, ['token' => $this->request->buildToken()]);
                return false;
            }

            $ret = $this->auth->changepwd($newpassword, $oldpassword);
            if ($ret) {
                $this->success(__('Reset password successful'), (string)url('user/login'));
            } else {
                $this->error($this->auth->getError(), null, ['token' => $this->request->buildToken()]);
            }
        }
        $this->view->assign('title', __('Change password'));
        return $this->view->fetch();
    }

    public function attachment()
    {
        //设置过滤方法
        $this->request->filter(['strip_tags']);
        if ($this->request->isAjax()) {
            $mimetypeQuery = [];
            $where = [];
            $filter = $this->request->request('filter', '{}');
            $filterArr = (array)json_decode($filter, true);
            if (isset($filterArr['mimetype']) && preg_match("/(\/|\,|\*)/", $filterArr['mimetype'])) {
                $this->request->get(['filter' => json_encode(array_diff_key($filterArr, ['mimetype' => '']))]);
                $mimetypeQuery = function ($query) use ($filterArr) {
                    $mimetypeArr = array_filter(explode(',', $filterArr['mimetype']));
                    foreach ($mimetypeArr as $index => $item) {
                        $query->whereOr('mimetype', 'like', '%' . str_replace("/*", "/", $item) . '%');
                    }
                };
            } elseif (isset($filterArr['mimetype'])) {
                $where['mimetype'] = ['mimetype', 'like', '%' . $filterArr['mimetype'] . '%'];
            }

            if (isset($filterArr['filename'])) {
                $where['filename'] = ['filename', 'like', '%' . $filterArr['filename'] . '%'];
            }

            if (isset($filterArr['createtime'])) {
                $timeArr = explode(' - ', $filterArr['createtime']);
                if (count($timeArr) === 2) {
                    $where['createtime'] = ['createtime', 'between', [strtotime($timeArr[0]), strtotime($timeArr[1])]];
                }
            }
            $search = $this->request->get('search');
            if ($search) {
                $where['filename'] = ['filename', 'like', '%' . $search . '%'];
            }

            $model = new Attachment();
            $offset = $this->request->get("offset", 0);
            $limit = $this->request->get("limit", 0);
            $total = $model
                ->where(array_values($where))
                ->where($mimetypeQuery)
                ->where('user_id', $this->auth->id)
                ->order("id", "DESC")
                ->count();

            $list = $model
                ->where(array_values($where))
                ->where($mimetypeQuery)
                ->where('user_id', $this->auth->id)
                ->order("id", "DESC")
                ->limit($offset, $limit)
                ->select();
            $cdnurl = preg_replace("/\/(\w+)\.php$/i", '', $this->request->root());
            foreach ($list as $k => &$v) {
                $v['fullurl'] = ($v['storage'] == 'local' ? $cdnurl : $this->view->config['upload']['cdnurl']) . $v['url'];
            }
            unset($v);
            $result = array("total" => $total, "rows" => $list);

            return json($result);
        }
        $mimetype = $this->request->get('mimetype', '');
        $mimetype = substr($mimetype, -1) === '/' ? $mimetype . '*' : $mimetype;
        $this->view->assign('mimetype', $mimetype);
        $this->view->assign("mimetypeList", \app\common\model\Attachment::getMimetypeList());
        return $this->view->fetch();
    }
}
