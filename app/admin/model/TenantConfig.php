<?php

namespace app\admin\model;

use think\Model;

/**
 * 租户公共配置定义模型。
 */
class TenantConfig extends Model
{
    protected $name = 'tenant_config';
    protected $autoWriteTimestamp = false;
}
