<?php

namespace app\tenant\validate;

use think\Validate;

/**
 * 校验公共菜单节点的标识、父级及展示属性。
 */
class TenantAuthRule extends Validate
{
    /**
     * 正则.
     */
    protected $regex = ['format' => '^[a-z0-9_\/]+$'];

    /**
     * 验证规则.
     */
    protected $rule = [
        'name'  => 'require|format|max:100|unique:tenant_auth_rule',
        'title' => 'require|max:50',
        'pid' => 'integer|egt:0',
        'ismenu' => 'in:0,1',
        'status' => 'in:normal,hidden',
    ];

    /**
     * 提示消息.
     */
    protected $message = [
        'name.format' => 'URL规则只能是小写字母、数字、下划线和/组成',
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
    ];

    /**
     * 初始化字段名称与本地化校验提示。
     *
     * @param array $rules 自定义规则
     * @param array $message 自定义提示
     * @param array $field 自定义字段名称
     */
    public function __construct(array $rules = [], array $message = [], array $field = [])
    {
        $this->field = [
            'name'  => __('Name'),
            'title' => __('Title'),
        ];
        $this->message['name.format'] = __('Name only supports letters, numbers, underscore and slash');
        parent::__construct($rules, $message, $field);
    }
}

