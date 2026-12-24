<?php

namespace app\admin\model;

use think\Model;

/**
 * 租户增值授权模型，维护单租户的额外功能和有效期。
 */
class TenantRuleGrant extends Model
{
    protected $name = 'tenant_rule_grant';

    // 启用自动写入时间戳字段
    protected $autoWriteTimestamp = 'int';
    // 定义时间戳字段名
    protected $createTime = 'createtime';
    protected $updateTime = 'updatetime';

    /**
     * 获取增值授权状态选项。
     *
     * @return array
     */
    public function getStatusList()
    {
        return ['normal' => __('Normal'), 'hidden' => __('Hidden')];
    }

    /**
     * 写入前校验授权，确保同一租户和规则不会重复关联。
     *
     * @param Model $row 待写入的授权
     * @return void
     */
    protected static function onBeforeWrite(Model $row): void
    {
        validate([
            'shop_id|租户' => 'require|integer|gt:0|unique:tenant_rule_grant,shop_id^rule_id,' . ($row['id'] ?? 0),
            'rule_id|授权规则' => 'require|integer|gt:0',
            'expiretime|授权到期时间' => 'require|integer|egt:0',
            'remark|备注' => 'max:255',
            'status|授权状态' => 'require|in:normal,hidden',
        ])->failException()->check($row->getData());
        if (!TenantShop::find($row['shop_id']) || !TenantAuthRule::find($row['rule_id'])) {
            throw new \think\Exception('租户或授权规则不存在');
        }
    }
}
