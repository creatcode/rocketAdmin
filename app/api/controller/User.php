<?php

namespace app\api\controller;

use app\common\controller\Api;
use app\common\library\Ems;
use app\common\library\Sms;
use think\facade\Config;
use think\facade\Validate;
use util\Random;

/**
 * 会员接口
 */
class User extends Api
{
    protected $noNeedLogin = ['login', 'mobilelogin', 'register', 'resetpwd', 'third'];
    protected $noNeedRight = '*';

    public function initialize()
    {
        parent::initialize();

        if (!Config::get('rocket.usercenter')) {
            $this->error(__('User center already closed'));
        }
    }

    /**
     * 会员中心
     */
    public function index()
    {
        $this->success('', ['welcome' => $this->auth->nickname]);
    }

    /**
     * 会员登录
     *
     * @ApiMethod (POST)
     * @param string $account  账号
     * @param string $password 密码
     */
    public function login()
    {
        $account = $this->request->post('account');
        $password = $this->request->post('password', '', null);
        if (!$account || !$password) {
            $this->error(__('Invalid parameters'));
        }
        $this->auth->keeptime($this->getTokenExpireFromRequest());
        $ret = $this->auth->login($account, $password);
        if ($ret) {
            $data = ['userinfo' => $this->auth->getUserinfo()];
            $this->success(__('Logged in successful'), $data);
        } else {
            $this->error($this->auth->getError());
        }
    }

    /**
     * 手机验证码登录
     *
     * @ApiMethod (POST)
     * @param string $mobile  手机号
     * @param string $captcha 验证码
     */
    public function mobilelogin()
    {
        $mobile = $this->request->post('mobile');
        $captcha = $this->request->post('captcha');
        if (!is_string($mobile) || !is_scalar($captcha) || !$mobile || !$captcha) {
            $this->error(__('Invalid parameters'));
        }
        if (!Validate::regex($mobile, "^1\d{10}$")) {
            $this->error(__('Mobile is incorrect'));
        }
        $this->auth->keeptime($this->getTokenExpireFromRequest());
        $user = \app\common\model\User::getByMobile($mobile);
        if ($user && $user->status !== 'normal') {
            $this->error(__('Account is locked'));
        }
        if (!$user && !$this->auth->canRegister($mobile, '', $mobile)) {
            $this->error($this->auth->getError());
        }
        if (!Sms::check($mobile, $captcha, 'mobilelogin', true)) {
            $this->error(__('Captcha is incorrect'));
        }
        if ($user) {
            //如果已经有账号则直接登录
            $ret = $this->auth->direct($user->id);
        } else {
            $ret = $this->auth->register($mobile, Random::alnum(), '', $mobile, []);
        }
        if ($ret) {
            //验证码已在 check(flush=true) 时消费，不再重复 flush 以免误删交错重发的新码
            $data = ['userinfo' => $this->auth->getUserinfo()];
            $this->success(__('Logged in successful'), $data);
        } else {
            $this->error($this->auth->getError());
        }
    }

    /**
     * 注册会员
     *
     * @ApiMethod (POST)
     * @param string $username 用户名
     * @param string $password 密码
     * @param string $email    邮箱
     * @param string $mobile   手机号
     * @param string $code     验证码
     */
    public function register()
    {
        $username = $this->request->post('username');
        $password = $this->request->post('password', '', null);
        $email = $this->request->post('email');
        $mobile = $this->request->post('mobile');
        $code = $this->request->post('code');
        if (!is_string($username) || !is_string($password) || !$username || !$password
            || !is_string($mobile) || $mobile === '' || !is_scalar($code) || (string)$code === ''
            || ($email !== null && !is_string($email))) {
            $this->error(__('Invalid parameters'));
        }
        $validator = Validate::rule(['username' => 'require|length:3,30', 'password' => 'require|length:6,30']);
        if (!$validator->check(['username' => $username, 'password' => $password])) {
            $this->error($validator->getError());
        }
        if ($email && !Validate::is($email, "email")) {
            $this->error(__('Email is incorrect'));
        }
        if ($mobile && !Validate::regex($mobile, "^1\d{10}$")) {
            $this->error(__('Mobile is incorrect'));
        }
        $this->auth->keeptime($this->getTokenExpireFromRequest());
        if (!$this->auth->canRegister($username, $email, $mobile)) {
            $this->error($this->auth->getError());
        }
        $ret = Sms::check($mobile, $code, 'register', true);
        if (!$ret) {
            $this->error(__('Captcha is incorrect'));
        }
        $ret = $this->auth->register($username, $password, $email, $mobile, []);
        if ($ret) {
            $data = ['userinfo' => $this->auth->getUserinfo()];
            $this->success(__('Sign up successful'), $data);
        } else {
            $this->error($this->auth->getError());
        }
    }

    /**
     * 退出登录
     * @ApiMethod (POST)
     */
    public function logout()
    {
        if (!$this->request->isPost()) {
            $this->error(__('Invalid parameters'));
        }
        $this->auth->logout();
        $this->success(__('Logout successful'));
    }

    /**
     * 修改会员个人信息
     *
     * @ApiMethod (POST)
     * @param string $avatar   头像地址
     * @param string $username 用户名
     * @param string $nickname 昵称
     * @param string $bio      个人简介
     */
    public function profile()
    {
        $user = $this->auth->getUser();
        $username = $this->request->post('username');
        $nickname = $this->request->post('nickname');
        $bio = $this->request->post('bio');
        $avatar = $this->request->post('avatar', '', 'trim,strip_tags,htmlspecialchars');
        if ($username) {
            $exists = \app\common\model\User::where('username', $username)->where('id', '<>', $this->auth->id)->find();
            if ($exists) {
                $this->error(__('Username already exists'));
            }
            $user->username = $username;
        }
        if ($nickname) {
            $exists = \app\common\model\User::where('nickname', $nickname)->where('id', '<>', $this->auth->id)->find();
            if ($exists) {
                $this->error(__('Nickname already exists'));
            }
            $user->nickname = $nickname;
        }
        $user->bio = $bio;
        //仅允许站内相对路径或本站/CDN前缀，避免写入任意外链
        if ($avatar) {
            $cdnurl = rtrim((string)config('upload.cdnurl'), '/');
            $host = $this->request->host();
            if (preg_match('#^/[^/]#', $avatar)
                || ($cdnurl && strpos($avatar, $cdnurl . '/') === 0)
                || strpos($avatar, 'http://' . $host . '/') === 0
                || strpos($avatar, 'https://' . $host . '/') === 0) {
                $user->avatar = $avatar;
            }
        }
        $user->save();
        $this->success();
    }

    /**
     * 修改邮箱
     *
     * @ApiMethod (POST)
     * @param string $email   邮箱
     * @param string $captcha 验证码
     */
    public function changeemail()
    {
        $user = $this->auth->getUser();
        $email = $this->request->post('email');
        $captcha = $this->request->post('captcha');
        if (!$email || !$captcha) {
            $this->error(__('Invalid parameters'));
        }
        if (!Validate::is($email, "email")) {
            $this->error(__('Email is incorrect'));
        }
        if (\app\common\model\User::where('email', $email)->where('id', '<>', $user->id)->find()) {
            $this->error(__('Email already exists'));
        }
        $result = Ems::check($email, $captcha, 'changeemail', true);
        if (!$result) {
            $this->error(__('Captcha is incorrect'));
        }
        $verification = $user->verification;
        $verification->email = 1;
        $user->verification = $verification;
        $user->email = $email;
        $user->save();

        //验证码已在 check(flush=true) 时消费，不再重复 flush 以免误删交错重发的新码
        $this->success();
    }

    /**
     * 修改手机号
     *
     * @ApiMethod (POST)
     * @param string $mobile  手机号
     * @param string $captcha 验证码
     */
    public function changemobile()
    {
        $user = $this->auth->getUser();
        $mobile = $this->request->post('mobile');
        $captcha = $this->request->post('captcha');
        if (!is_string($mobile) || !is_scalar($captcha) || !$mobile || !$captcha) {
            $this->error(__('Invalid parameters'));
        }
        if (!Validate::regex($mobile, "^1\d{10}$")) {
            $this->error(__('Mobile is incorrect'));
        }
        if (\app\common\model\User::where('mobile', $mobile)->where('id', '<>', $user->id)->find()) {
            $this->error(__('Mobile already exists'));
        }
        $result = Sms::check($mobile, $captcha, 'changemobile', true);
        if (!$result) {
            $this->error(__('Captcha is incorrect'));
        }
        $verification = $user->verification;
        $verification->mobile = 1;
        $user->verification = $verification;
        $user->mobile = $mobile;
        $user->save();

        //验证码已在 check(flush=true) 时消费，不再重复 flush 以免误删交错重发的新码
        $this->success();
    }

    /**
     * 第三方登录
     *
     * @ApiMethod (POST)
     * @param string $platform 平台名称
     * @param string $code     Code码
     */
    public function third()
    {
        $platform = $this->request->post('platform');
        $code = $this->request->post('code', '', null);
        if (!$this->request->isPost() || !is_string($platform) || $platform === '' || !is_string($code) || $code === '') {
            $this->error(__('Invalid parameters'));
        }

        $info = get_addon_info('third');
        if (empty($info['state'])
            || !class_exists(\addons\third\library\Application::class)
            || !class_exists(\addons\third\library\Service::class)) {
            $this->error(__('Operation failed'));
        }

        $config = get_addon_config('third');
        if (!isset($config[$platform])) {
            $this->error(__('Invalid parameters'));
        }

        try {
            $app = new \addons\third\library\Application($config);
            $thirdInfo = $app->{$platform}->getUserInfo(['code' => $code]);
            $connected = $thirdInfo && \addons\third\library\Service::connect($platform, $thirdInfo);
        } catch (\Throwable $e) {
            $this->error(__('Operation failed'));
        }

        if (!$connected || !$this->auth->isLogin()) {
            $this->error(__('Operation failed'));
        }

        $this->success(__('Logged in successful'), [
            'userinfo'  => $this->auth->getUserinfo(),
            'thirdinfo' => $thirdInfo,
        ]);
    }

    /**
     * 重置密码
     *
     * @ApiMethod (POST)
     * @param string $mobile      手机号
     * @param string $newpassword 新密码
     * @param string $captcha     验证码
     */
    public function resetpwd()
    {
        $type = $this->request->post("type", "mobile");
        $mobile = $this->request->post("mobile");
        $email = $this->request->post("email");
        $newpassword = $this->request->post("newpassword", '', null);
        $captcha = $this->request->post("captcha");
        if (!$newpassword || !$captcha) {
            $this->error(__('Invalid parameters'));
        }
        //验证Token
        if (!Validate::check(['newpassword' => $newpassword], ['newpassword' => 'require|regex:\S{6,30}'])) {
            $this->error(__('Password must be 6 to 30 characters'));
        }
        if ($type == 'mobile') {
            if (!Validate::regex($mobile, "^1\d{10}$")) {
                $this->error(__('Mobile is incorrect'));
            }
            $user = \app\common\model\User::getByMobile($mobile);
            if (!$user) {
                $this->error(__('User not found'));
            }
            if ($user->status != 'normal') {
                $this->error(__('Account is locked'));
            }
            //预检目标ID必须在验证码校验前固定，防止校验期间转绑后改错账号
            $userId = (int)$user->id;
            $originalContact = (string)$user->mobile;
            //校验成功即消费验证码，不再重复flush
            if (!Sms::check($mobile, $captcha, 'resetpwd', true)) {
                $this->error(__('Captcha is incorrect'));
            }
            //专用重置流程，只重置预检ID对应账号，联系方式已变更则拒绝，不模拟登录
            $ret = $this->auth->resetpwd($userId, $originalContact, 'mobile', $newpassword);
        } else {
            if (!Validate::is($email, "email")) {
                $this->error(__('Email is incorrect'));
            }
            $user = \app\common\model\User::getByEmail($email);
            if (!$user) {
                $this->error(__('User not found'));
            }
            if ($user->status != 'normal') {
                $this->error(__('Account is locked'));
            }
            //预检目标ID必须在验证码校验前固定，防止校验期间转绑后改错账号
            $userId = (int)$user->id;
            $originalContact = (string)$user->email;
            //校验成功即消费验证码，不再重复flush
            if (!Ems::check($email, $captcha, 'resetpwd', true)) {
                $this->error(__('Captcha is incorrect'));
            }
            //专用重置流程，只重置预检ID对应账号，联系方式已变更则拒绝，不模拟登录
            $ret = $this->auth->resetpwd($userId, $originalContact, 'email', $newpassword);
        }
        if ($ret) {
            $this->success(__('Reset password successful'));
        } else {
            $this->error($this->auth->getError());
        }
    }
}
