<?php

namespace app\admin\model;

use think\Model;

/**
 * 租户公共配置分组模型。
 */
class TenantConfigGroup extends Model
{
    protected $name = 'tenant_config_group';
    protected $autoWriteTimestamp = false;
}
