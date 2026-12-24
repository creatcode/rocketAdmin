<?php

namespace app\tenant\model;

use app\common\service\TenantConfigService;
use app\tenant\library\traits\TenantQuery;

use app\tenant\library\AdminAuth;
use think\Model;
use think\facade\Db;

/**
 * 配置模型
 */
class TenantConfig extends Model
{
    use TenantQuery;

    // 表名,不含前缀
    protected $name = 'tenant_config';
    // 自动写入时间戳字段
    protected $autoWriteTimestamp = false;
    // 定义时间戳字段名
    protected $createTime = false;
    protected $updateTime = false;
    // 追加属性
    protected $append = [
        'extend_html'
    ];
    protected $type = [
        'setting' => 'json',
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

    /**
     * 公共定义提供默认值，租户值仅从本店铺的 tenant_value 读取。
     */
    public static function getValues(int $shopId): array
    {
        $shop = Db::name('tenant_shop')->where('id', $shopId)->find();
        if (!$shop || $shopId <= 0) {
            throw new \think\Exception('租户不存在');
        }
        $stored = Db::name('tenant_value')->where('shop_id', $shopId)->column('value', 'config_id');
        $shop = array_intersect_key($shop, array_flip(['name', 'logo', 'contact_name', 'contact_mobile', 'address', 'content']));
        $values = [];
        foreach (self::select() as $definition) {
            $values[$definition['name']] = $stored[$definition['id']]
                ?? ($definition['default'] !== '' ? $definition['default'] : ($shop[$definition['name']] ?? ''));
        }
        return $values;
    }

    /**
     * 只保存已定义的配置值，不允许租户改变公共定义或指定其他店铺。
     */
    public static function saveValues(int $shopId, int $adminId, array $values): void
    {
        $auth = AdminAuth::instance();
        if (!$auth->isLogin() || $shopId <= 0 || $shopId !== $auth->getShopId() || $adminId !== (int)$auth->id) {
            throw new \think\Exception('没有修改该租户配置的权限');
        }
        foreach (array_keys($values) as $name) {
            if (!is_string($name) || $name === '') {
                throw new \think\Exception('包含未知配置项');
            }
        }
        Db::transaction(function () use ($shopId, $adminId, $values) {
            if (!Db::name('tenant_shop')->where('id', $shopId)->lock(true)->find()) {
                throw new \think\Exception('租户不存在');
            }
            $definitions = self::whereIn('name', array_keys($values))->order('id')->lock(true)->select();
            if ($definitions->count() !== count($values)) {
                throw new \think\Exception('包含未知配置项');
            }
            $normalized = [];
            foreach ($definitions as $definition) {
                $data = $definition->toArray();
                $normalized[$data['name']] = TenantConfigService::validateValue($data, $values[$data['name']]);
            }
            foreach ($definitions as $definition) {
                $data = $definition->toArray();
                $value = $normalized[$data['name']];
                $query = Db::name('tenant_value')->where('shop_id', $shopId)->where('config_id', $data['id']);
                $row = $query->lock(true)->find();
                $rowData = ['shop_id' => $shopId, 'admin_id' => $adminId, 'config_id' => $data['id'], 'value' => $value];
                $result = $row ? $query->removeOption('lock')->update($rowData) : Db::name('tenant_value')->insert($rowData);
                if ($result === false) {
                    throw new \think\Exception('租户配置保存失败');
                }
            }
        });
    }

    public static function getTypeList()
    {
        return TenantConfigService::getSafeTypeList();
    }

    public static function getRegexList()
    {
        return TenantConfigService::getRuleNameList();
    }

    public function getExtendHtmlAttr($value, $data)
    {
        $result = preg_replace_callback("/\{([a-zA-Z]+)\}/", function ($matches) use ($data) {
            if (isset($data[$matches[1]])) {
                return $data[$matches[1]];
            }
            return '';
        }, (string)($data['extend'] ?? ''));
        return TenantConfigService::sanitizeExtend($result);
    }

    public static function getGroupList()
    {
        $groupList = [];
        $auth = AdminAuth::instance();
        $query = \think\facade\Db::name('tenant_config_group')->order('id', 'asc');
        $table = \think\facade\Db::name('tenant_config_group')->getTable();
        if ($auth->isLogin() && $auth->tableHasField($table, 'shop_id')) {
            $query->where('shop_id', $auth->getShopId());
        }
        $list = $query->select()->toArray();
        foreach ($list as $item) {
            $groupList[$item['identifier']] = $item['name'];
        }
        return $groupList;
    }

    public static function getArrayData($data)
    {
        return \app\common\model\Config::getArrayData($data);
    }

    public static function decode($text, $split = "\r\n")
    {
        return \app\common\model\Config::decode($text, $split);
    }

    public static function encode($array, $split = "\r\n")
    {
        return \app\common\model\Config::encode($array, $split);
    }

    public static function refreshFile()
    {
        return true;
    }
}
