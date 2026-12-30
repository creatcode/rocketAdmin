<?php

namespace app\api\controller;

use app\api\library\UserVerify;
use app\common\controller\Api;
use app\common\library\Ems as Emslib;

/**
 * 邮箱验证码接口
 */
class Ems extends Api
{
    protected $noNeedLogin = '*';
    protected $noNeedRight = '*';

    /** 只在启用图形验证码时为发送接口启动会话。 */
    public function initialize()
    {
        if (config('rocket.user_api_captcha')) {
            $this->middleware[\app\common\middleware\SessionInit::class] = ['only' => ['send']];
        }
        parent::initialize();
    }

    /**
     * 发送验证码
     *
     * @ApiMethod (POST)
     * @param string $email 邮箱
     * @param string $event 事件名称
     */
    public function send()
    {
        $email = $this->request->post("email");
        $event = $this->request->post('event', 'register');
        $captcha = $this->request->post("captcha");

        if (!UserVerify::isEmail($email)) {
            $this->error(__('邮箱格式错误'));
        }
        if (!UserVerify::isEvent($event)) {
            $this->error(__('事件名称错误'));
        }

        //发送前验证码
        if (config('rocket.user_api_captcha')) {

            if (!is_scalar($captcha) || !preg_match("/^[a-z0-9]{4,6}\$/i", $captcha)) {
                $this->error(__('验证码格式错误'));
            }

            if (!captcha_check((string)$captcha)) {
                $this->error("验证码不正确");
            }
        }

        $last = Emslib::get($email, $event);
        if ($last && time() - $last['createtime'] < 60) {
            $this->error(__('发送频繁'));
        }

        $ipSendTotal = \app\common\model\Ems::where(['ip' => $this->request->ip()])->whereTime('createtime', '-1 hours')->count();
        if ($ipSendTotal >= 5) {
            $this->error(__('发送频繁'));
        }

        if ($message = UserVerify::checkEmailEvent($email, $event)) {
            $this->error($message);
        }
        $ret = Emslib::send($email, null, $event);
        if ($ret) {
            $this->success(__('发送成功'));
        } else {
            $this->error(__('发送失败'));
        }
    }

    /**
     * 检测验证码
     *
     * @ApiMethod (POST)
     * @param string $email   邮箱
     * @param string $event   事件名称
     * @param string $captcha 验证码
     */
    public function check()
    {
        $email = $this->request->post("email");
        $event = $this->request->post('event', 'register');
        $captcha = $this->request->post("captcha");

        if (!UserVerify::isEmail($email)) {
            $this->error(__('邮箱格式错误'));
        }
        if (!UserVerify::isEvent($event)) {
            $this->error(__('事件名称错误'));
        }

        if (!is_scalar($captcha) || !preg_match("/^[a-z0-9]{4,6}\$/i", $captcha)) {
            $this->error(__('验证码格式错误'));
        }

        if ($message = UserVerify::checkEmailEvent($email, $event)) {
            $this->error($message);
        }
        $ret = Emslib::check($email, $captcha, $event);
        if ($ret) {
            $this->success(__('成功'));
        } else {
            $this->error(__('验证码不正确'));
        }
    }
}
