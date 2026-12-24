<?php

namespace app\tenant\model;

use app\tenant\library\traits\TenantQuery;

use app\tenant\library\AdminAuth;

class TenantAttachment extends \app\common\model\Attachment
{
    use TenantQuery;

    protected $name = 'tenant_attachment';

    protected function base($query)
    {
        $auth = AdminAuth::instance();
        if ($auth->isLogin()) {
            $query->where('shop_id', $auth->shop_id ?? 0);
        }
    }

    protected static function onBeforeUpdate($model)
    {
        $allowed = ['category', 'filename', 'updatetime'];
        if (array_diff(array_keys($model->getChangedData()), $allowed)) {
            throw new \think\Exception('附件归属、路径和文件信息不允许修改');
        }
        if (mb_strlen((string)$model['filename']) > 100) {
            throw new \think\Exception('文件名过长');
        }
        $category = $model['category'];
        if ($category && !array_key_exists($category, self::getCategoryList())) {
            throw new \think\Exception('附件分类不存在');
        }
    }

    protected static function onBeforeInsert($model)
    {
        $auth = AdminAuth::instance();
        if (!$auth->isLogin() || $auth->getShopId() <= 0) {
            throw new \think\Exception('请登录有效的租户账号');
        }
        $model['shop_id'] = $auth->getShopId();
        $model['admin_id'] = $auth->id;
        if (self::where('url', $model['url'])->where('storage', $model['storage'])->find()) {
            return false;
        }
    }
}
