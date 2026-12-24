<?php

namespace app\tenant\validate;

use think\Validate;

/**
 * 租户后台账号校验，约束登录标识和个人资料。
 */
class TenantAdmin extends Validate
{
    /**
     * 验证规则.
     */
    protected $rule = [
        'username' => 'require|regex:/^\w{3,12}$/|unique:tenant',
        'nickname' => 'require|max:50',
        'password' => 'require|regex:/^\S{6,30}$/',
        'email'    => 'require|email|max:100|unique:tenant,email',
    ];

    /**
     * 提示消息.
     */
    protected $message = [
    ];

    /**
     * 字段描述.
     */
    protected $field = [
    ];

    /**
     * 验证场景.
     */
    protected $scene = [
        'add'  => ['username', 'email', 'nickname', 'password'],
        'edit' => ['username', 'email', 'nickname', 'password'],
        'edit_no_password' => ['username', 'email', 'nickname'],
    ];

    /**
     * 初始化本地化字段名称与校验提示。
     *
     * @param array $rules 自定义规则
     * @param array $message 自定义提示
     * @param array $field 自定义字段名称
     */
    public function __construct(array $rules = [], array $message = [], array $field = [])
    {
        $this->field = [
            'username' => __('Username'),
            'nickname' => __('Nickname'),
            'password' => __('Password'),
            'email'    => __('Email'),
        ];
        $this->message = array_merge($this->message, [
            'username.regex' => __('Please input correct username'),
            'password.regex' => __('Please input correct password')
        ]);
        parent::__construct($rules, $message, $field);
    }
}

