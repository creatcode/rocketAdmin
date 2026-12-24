<?php

declare (strict_types = 1);

namespace app\admin\model;

use think\Model;

/**
 * @mixin \think\Model
 */
class TenantAuthGroupAccess extends Model
{
    protected $name = 'tenant_auth_group_access';
}
