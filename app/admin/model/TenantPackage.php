<?php

namespace app\admin\model;

use think\Model;

/**
 * 租户套餐模型，统一约束套餐价格、期限及状态。
 */
class TenantPackage extends Model
{
    protected $name = 'tenant_package';

    // 启用自动写入时间戳字段
    protected $autoWriteTimestamp = 'int';
    // 定义时间戳字段名
    protected $createTime = 'createtime';
    protected $updateTime = 'updatetime';

    /**
     * 获取数据库支持的计费周期选项。
     *
     * @return array
     */
    public function getDurationTypeList()
    {
        return [
            'day'       => '按天',
            'month'     => '按月',
            'year'      => '按年',
            'permanent' => '永久',
        ];
    }

    /**
     * 获取套餐状态选项。
     *
     * @return array
     */
    public function getStatusList()
    {
        return ['normal' => __('Normal'), 'hidden' => __('Hidden')];
    }

    /**
     * 写入前校验套餐，防止批量更新绕过表单约束。
     *
     * @param Model $row 待写入的套餐
     * @return void
     */
    protected static function onBeforeWrite(Model $row): void
    {
        validate([
            'name|套餐名称' => 'require|max:100',
            'code|套餐编码' => 'require|alphaDash|max:50|unique:tenant_package,code,' . ($row['id'] ?? 0),
            'price|套餐价格' => 'require|float|between:0,99999999.99|regex:/^\d+(\.\d{1,2})?$/',
            'billing_cycle|期限类型' => 'require|in:day,month,year,permanent',
            'duration_days|期限天数' => 'require|integer|egt:0',
            'max_admins|管理员上限' => 'integer|between:0,4294967295',
            'max_storage_mb|存储空间上限' => 'integer|between:0,4294967295',
            'status|套餐状态' => 'require|in:normal,hidden',
        ])->failException()->check($row->getData());
        if ($row['billing_cycle'] != 'permanent' && $row['duration_days'] <= 0) {
            throw new \think\Exception('非永久套餐的期限天数必须大于0');
        }
    }
}
