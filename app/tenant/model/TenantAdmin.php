<?php

namespace app\tenant\model;

use app\tenant\library\traits\TenantQuery;

use think\Model;
use think\facade\Session;

class TenantAdmin extends Model
{
    use TenantQuery;

    protected $name = 'tenant';

    // 开启自动写入时间戳字段
    protected $autoWriteTimestamp = 'int';
    // 定义时间戳字段名
    protected $createTime = 'createtime';
    protected $updateTime = 'updatetime';

    /**
     * 按会话中的租户归属限定账号查询，避免登录校验递归调用模型查询。
     *
     * @param mixed $query 查询对象
     * @return void
     */
    protected function base($query)
    {
        $admin = Session::get('tenant');
        if ($admin) {
            $query->where('shop_id', (int)($admin['shop_id'] ?? 0));
        }
    }

    public static function onBeforeWrite(Model $row)
    {
        $changed = $row->getChangedData();
        //如果修改了用户或密码则需要重新登录
        if (isset($changed['username']) || isset($changed['password']) || isset($changed['salt'])) {
            $row->token = '';
        }
    }
}
