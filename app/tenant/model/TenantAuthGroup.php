<?php

namespace app\tenant\model;

use app\tenant\library\traits\TenantQuery;

use app\tenant\library\AdminAuth;
use think\Model;

class TenantAuthGroup extends Model
{
    use TenantQuery;

    protected $name = 'tenant_auth_group';

    // 开启自动写入时间戳字段
    protected $autoWriteTimestamp = 'int';
    // 定义时间戳字段名
    protected $createTime = 'createtime';
    protected $updateTime = 'updatetime';

    protected function base($query)
    {
        $auth = AdminAuth::instance();
        if ($auth->isLogin()) {
            $query->where('shop_id', $auth->shop_id ?? 0);
        }
    }

    protected static function onBeforeInsert($row)
    {
        $auth = AdminAuth::instance();
        if (!isset($row['shop_id'])) {
            $row['shop_id'] = $auth->shop_id ?? 0;
        }
    }

    public function getNameAttr($value, $data)
    {
        return __($value);
    }
}
