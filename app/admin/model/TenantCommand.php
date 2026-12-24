<?php

namespace app\admin\model;

use think\Model;

/**
 * 租户在线命令历史模型
 */
class TenantCommand extends Model
{
    // 表名
    protected $name = 'tenant_command';

    // 自动写入时间戳字段
    protected $autoWriteTimestamp = 'int';

    // 定义时间戳字段名
    protected $createTime = 'createtime';
    protected $updateTime = 'updatetime';

    // 追加属性
    protected $append = [
        'executetime_text',
        'type_text',
        'status_text',
    ];

    /**
     * 返回状态选项
     * @return array
     */
    public function getStatusList()
    {
        return ['successed' => __('Successed'), 'failured' => __('Failured')];
    }

    /**
     * 格式化执行时间
     * @param mixed $value 值
     * @param array $data 行数据
     * @return string
     */
    public function getExecutetimeTextAttr($value, $data)
    {
        $value = $value ? $value : $data['executetime'];
        return is_numeric($value) ? date('Y-m-d H:i:s', (int) $value) : $value;
    }

    /**
     * 格式化命令类型
     * @param mixed $value 值
     * @param array $data 行数据
     * @return string
     */
    public function getTypeTextAttr($value, $data)
    {
        $value = $value ? $value : $data['type'];
        $list = ['crud' => '一键生成CRUD', 'menu' => '一键生成菜单', 'min' => '一键压缩打包'];
        return isset($list[$value]) ? $list[$value] : '';
    }

    /**
     * 格式化状态文本
     * @param mixed $value 值
     * @param array $data 行数据
     * @return string
     */
    public function getStatusTextAttr($value, $data)
    {
        $value = $value ? $value : $data['status'];
        $list = $this->getStatusList();
        return isset($list[$value]) ? $list[$value] : '';
    }

    /**
     * 写入执行时间
     * @param mixed $value 值
     * @return int|false
     */
    protected function setExecutetimeAttr($value)
    {
        return $value && !is_numeric($value) ? strtotime((string) $value) : $value;
    }
}
