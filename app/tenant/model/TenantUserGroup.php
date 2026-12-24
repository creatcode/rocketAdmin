<?php

namespace app\tenant\model;

use app\tenant\library\traits\TenantQuery;

use app\tenant\library\AdminAuth;
use think\Model;

class TenantUserGroup extends Model
{
    use TenantQuery;


    // 表名
    protected $name = 'user_group';
    // 自动写入时间戳字段
    protected $autoWriteTimestamp = 'int';
    // 定义时间戳字段名
    protected $createTime = 'createtime';
    protected $updateTime = 'updatetime';
    // 追加属性
    protected $append = [
        'status_text'
    ];

    protected function base($query)
    {
        $auth = AdminAuth::instance();
        if ($auth->isLogin() && $auth->tableHasField($query->getTable(), 'shop_id')) {
            $query->where('shop_id', $auth->getShopId());
        }
    }

    protected static function onBeforeInsert($row)
    {
        $auth = AdminAuth::instance();
        if ($auth->isLogin() && $auth->tableHasField($row->getTable(), 'shop_id') && !isset($row['shop_id'])) {
            $row['shop_id'] = $auth->getShopId();
        }
    }

    public function getStatusList()
    {
        return ['normal' => __('Normal'), 'hidden' => __('Hidden')];
    }

    public function getStatusTextAttr($value, $data)
    {
        $value = $value ? $value : $data['status'];
        $list = $this->getStatusList();
        return $list[$value] ?? '';
    }

}
