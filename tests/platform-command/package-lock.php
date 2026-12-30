<?php
// mysql.php 已检查应用目录、临时实例 PID、数据目录和数据库。
use app\admin\controller\tenant\Package;
use app\admin\model\TenantCategory;
use app\admin\model\TenantPackage;

if (!isset($pdo, $app, $work, $db) || realpath($app->getRootPath()) !== $work) {
    exit(1);
}

class PackageDeletionFixture extends Package
{
    /** 用隔离实例和本地请求调用实际删除事务。 */
    public function __construct($app)
    {
        $this->app = $app;
        $this->model = new TenantPackage();
        $this->request = (new \app\Request())->withServer(['REQUEST_METHOD' => 'POST', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $app->instance('request', $this->request);
    }

    /** 此处只验证数据库锁，令牌由 tenant-list-csrf 覆盖。 */
    protected function checkListPostToken(string $name): void
    {
    }
}
$remove = static function () use ($app) {
    try {
        (new PackageDeletionFixture($app))->del('101');
    } catch (\think\exception\HttpResponseException $e) {
        return $e->getResponse()->getData();
    }
    throw new RuntimeException('未收到删除结果');
};
$pdo->exec("INSERT INTO hx_tenant_package (id,name,code) VALUES (101,'Trial','trial')");
$pdo->exec("INSERT INTO hx_tenant_package_rule (package_id,rule_id) VALUES (101,2)");
$db->execute('SET SESSION innodb_lock_wait_timeout=1');
$pdo->beginTransaction();
try {
    $pdo->query('SELECT id FROM hx_tenant_package WHERE id=101 FOR UPDATE')->fetchAll();
    $reply = $remove();
    verifyHistory($reply['code'] === 0 && strpos($reply['msg'], '1205') !== false, '并发删除等待套餐行锁');
    $locked = false;
    try {
        $db->transaction(static function () {
            TenantCategory::create(['code' => 'new', 'name' => 'New', 'status' => 'normal', 'default_package_id' => 101]);
        });
    } catch (\Throwable $e) {
        $locked = strpos($e->getMessage(), '1205') !== false;
    }
    verifyHistory($locked, '并发绑定默认套餐等待同一行锁');
    $pdo->exec("INSERT INTO hx_tenant_category (id,code,name,default_package_id) VALUES (4,'demo','Demo',101)");
    $pdo->commit();
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
$reply = $remove();
verifyHistory($reply['code'] === 0 && strpos($reply['msg'], '默认套餐') !== false
    && $db->name('tenant_package_rule')->where('package_id', 101)->count() === 1, '默认套餐占用保留套餐及规则');
$pdo->exec('UPDATE hx_tenant_category SET default_package_id=0 WHERE id=4');
$reply = $remove();
verifyHistory($reply['code'] === 1 && !$db->name('tenant_package_rule')->where('package_id', 101)->count()
    && !$db->name('tenant_package')->where('id', 101)->count(), '解除引用后删除套餐及关联');
