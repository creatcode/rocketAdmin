<?php

namespace app\admin\model;

use think\Model;

/**
 * 租户类别模型，维护分类及默认套餐推荐。
 */
class TenantCategory extends Model
{
    protected $name = 'tenant_category';

    // 启用自动写入时间戳字段
    protected $autoWriteTimestamp = 'int';
    // 定义时间戳字段名
    protected $createTime = 'createtime';
    protected $updateTime = 'updatetime';

    /**
     * 获取类别状态选项。
     *
     * @return array
     */
    public function getStatusList()
    {
        return ['normal' => __('Normal'), 'hidden' => __('Hidden')];
    }

    /**
     * 写入前校验类别及默认套餐关联。
     *
     * @param Model $row 待写入的类别
     * @return void
     */
    protected static function onBeforeWrite(Model $row): void
    {
        validate([
            'name|类别名称' => 'require|max:100',
            'code|类别编码' => 'require|alphaDash|max:50|unique:tenant_category,code,' . ($row['id'] ?? 0),
            'default_package_id|默认套餐' => 'integer|egt:0',
            'remark|备注' => 'max:255',
            'weigh|权重' => 'integer',
            'status|类别状态' => 'require|in:normal,hidden',
        ])->failException()->check($row->getData());
        $changed = $row->getChangedData();
        if (!empty($row['default_package_id']) && array_key_exists('default_package_id', $changed)
            && !TenantPackage::where('id', $row['default_package_id'])->where('status', 'normal')->lock(true)->find()) {
            throw new \think\Exception('请选择可用的默认套餐');
        }
    }

    /** 删除事务内复核占用，避免并发开户引用失效类别。 */
    protected static function onBeforeDelete(Model $row): void
    {
        if (!self::where('id', $row->id)->lock(true)->find()
            || TenantShop::where('cate_id', $row->id)->lock(true)->find()) {
            throw new \think\Exception('类别已被租户使用，请先调整租户类别');
        }
    }
}
