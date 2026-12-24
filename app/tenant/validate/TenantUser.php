<?php

namespace app\tenant\validate;

use think\Validate;

class TenantUser extends Validate
{
    /**
     * 验证规则
     */
    protected $rule = [
        'username' => 'require|regex:\w{3,32}|unique:user',
        'nickname' => 'require|unique:user',
        'password' => 'regex:\S{6,32}',
        'email'    => 'require|email|unique:user',
        'mobile'   => 'unique:user',
    ];

    /**
     * 字段描述
     */
    protected $field = [
    ];
    /**
     * 提示消息
     */
    protected $message = [
    ];
    /**
     * 验证场景
     */
    protected $scene = [
        'add'  => [],
        'edit' => ['username', 'email', 'nickname', 'password', 'email', 'mobile'],
    ];

    public function __construct(array $rules = [], array $message = [], array $field = [])
    {
        $this->field = [
            'username' => __('Username'),
            'nickname' => __('Nickname'),
            'password' => __('Password'),
            'email'    => __('Email'),
            'mobile'   => __('Mobile'),
        ];
        parent::__construct($rules, $message, $field);
    }
}

