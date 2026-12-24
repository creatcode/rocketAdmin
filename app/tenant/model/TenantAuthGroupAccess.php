<?php
declare (strict_types = 1);

namespace app\tenant\model;

use app\tenant\library\traits\TenantQuery;

use app\tenant\library\AdminAuth;
use think\Model;

/**
 * @mixin \think\Model
 */
class TenantAuthGroupAccess extends Model
{
    use TenantQuery;

    protected $name = 'tenant_auth_group_access';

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
}
