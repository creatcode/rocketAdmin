<?php

namespace app\admin\model;

use think\facade\Cache;
use think\Model;

class TenantAuthRule extends Model
{
    protected $name = 'tenant_auth_rule';

    // 开启自动写入时间戳字段
    protected $autoWriteTimestamp = 'int';
    // 定义时间戳字段名
    protected $createTime = 'createtime';
    protected $updateTime = 'updatetime';

    protected static function onBeforeWrite($row)
    {
        if (isset($_POST['row']) && is_array($_POST['row']) && isset($_POST['row']['condition'])) {
            $originRow = $_POST['row'];
            $row['condition'] = $originRow['condition'] ?? '';
        }
    }

    protected static function onAfterWrite($row)
    {
        Cache::delete('__tenant_menu__');
    }

    public function getTitleAttr($value, $data)
    {
        return __($value);
    }
}
