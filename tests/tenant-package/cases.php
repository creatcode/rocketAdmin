<?php
// 由 tests/role-rules/run.php 加载，使用该入口创建的 SQLite 内存库及模拟表单。
use app\admin\model\TenantShop;

class TenantPackageFixture extends \app\admin\controller\tenant\Package
{
    use RoleTreeFixture;

    /** 使用真实套餐模型和隔离权限。 */
    public function initialize()
    {
        $this->auth = new RoleTreeAuth([1]);
        $this->model = new \app\admin\model\TenantPackage();
    }
}

class TenantGrantFixture extends \app\admin\controller\tenant\Grant
{
    use RoleTreeFixture;

    /** 跳过与日期解析无关的列表加载。 */
    public function initialize()
    {
    }

    /** 直接验证授权日期转换边界。 */
    public function expiry($value)
    {
        return $this->formatExpiretime($value);
    }
}

$db->execute("CREATE TABLE im_tenant_package (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, code TEXT UNIQUE, price TEXT, billing_cycle TEXT, duration_days INTEGER, status TEXT, createtime INTEGER, updatetime INTEGER)");
$db->execute("CREATE TABLE im_tenant_package_rule (id INTEGER PRIMARY KEY AUTOINCREMENT, package_id INTEGER, rule_id INTEGER, UNIQUE(package_id,rule_id))");
$db->execute("INSERT INTO im_tenant_package VALUES (1,'Standard','STD','10.00','day',30,'normal',0,0)");
$db->execute("ALTER TABLE im_tenant_auth_rule ADD COLUMN status TEXT DEFAULT 'normal'");
$db->execute("INSERT INTO im_tenant_auth_rule VALUES (3,0,'old','Old',0,'hidden')");
$db->execute("INSERT INTO im_tenant_package_rule (package_id,rule_id) VALUES (1,1),(1,3)");
$package = new TenantPackageFixture($app);
$packageRules = static function () use ($db) {
    return array_map('intval', array_column($db->query('SELECT rule_id FROM im_tenant_package_rule WHERE package_id=1 ORDER BY rule_id'), 'rule_id'));
};
postRequest($app, ['row' => ['name' => 'Changed']]);
expectError(invokeController($package, 'edit', 1), '套餐权限未加载，请刷新后重试', '拒绝权限树缺失');
check($packageRules() === [1, 3], '权限树缺失保留旧规则');
postRequest($app, ['row' => ['name' => 'Changed', 'rules' => '1'], 'rules_unchanged' => '1']);
expectSuccess(invokeController($package, 'edit', 1), '套餐未修改权限树');
check($packageRules() === [1, 3], '未修改权限树时保留历史停用节点');
postRequest($app, ['row' => ['name' => 'Bad', 'rules' => '1,999']]);
expectError(invokeController($package, 'edit', 1), '套餐包含不存在或已停用的菜单规则', '套餐引用无效菜单');
check($packageRules() === [1, 3] && $db->name('tenant_package')->where('id', 1)->value('name') === 'Changed', '套餐规则失败回滚基本信息');
postRequest($app, ['row' => ['name' => 'Changed', 'rules' => '1,2']]);
expectSuccess(invokeController($package, 'edit', 1), '套餐更新有效授权');
check($packageRules() === [1, 2], '套餐更新后规则集一致');
postRequest($app, ['row' => ['name' => 'Changed', 'rules' => '']]);
expectSuccess(invokeController($package, 'edit', 1), '套餐显式清空');
check($packageRules() === [], '套餐显式清空成功');

$shop = new TenantShop();
$grant = new TenantGrantFixture($app);
check($shop->setPackageExpiretimeAttr('2147483647') === 2147483647, '套餐时间上界');
check($grant->expiry('4294967295') === 4294967295, '授权时间上界');
check($shop->setPackageExpiretimeAttr('') === 0 && $grant->expiry('') === 0, '允许空到期时间');
foreach (['2147483648', '2040-01-01 00:00:00', -1, [], false] as $value) {
    try {
        $shop->setPackageExpiretimeAttr($value);
        check(false, '非法套餐到期时间未拒绝');
    } catch (\think\Exception $e) {
        check($e->getMessage() === '套餐到期时间无效', '拒绝套餐到期时间越界或类型异常');
    }
}
foreach (['4294967296', '2110-01-01 00:00:00', -1, [], false] as $value) {
    expectError(invokeController($grant, 'expiry', $value), '授权到期时间无效', '拒绝授权到期时间越界或类型异常');
}
