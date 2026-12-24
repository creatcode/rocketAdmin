<?php

namespace app\tenant\model;

use app\tenant\library\traits\TenantQuery;

use app\tenant\library\AdminAuth;
use think\facade\Cache;
use think\Model;

class TenantAuthRule extends Model
{
    use TenantQuery;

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
        $auth = AdminAuth::instance();
        if ($auth->isLogin() && $auth->tableHasField($row->getTable(), 'shop_id') && !isset($row['shop_id'])) {
            $row['shop_id'] = $auth->getShopId();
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

    /**
     * 获取菜单打开方式选项。
     *
     * @return array
     */
    public function getMenutypeList(): array
    {
        return ['addtabs' => __('Addtabs'), 'dialog' => __('Dialog'), 'ajax' => __('Ajax'), 'blank' => __('Blank')];
    }

    protected function base($query)
    {
        $auth = AdminAuth::instance();
        if ($auth->isLogin() && $auth->tableHasField($query->getTable(), 'shop_id')) {
            $query->where('shop_id', $auth->getShopId());
        }
    }
}
