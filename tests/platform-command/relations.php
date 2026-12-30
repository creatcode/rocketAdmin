<?php
// 仅在 mysql.php 已核对临时数据库身份后执行。
use app\admin\library\CommandRunner;

if (!isset($pdo, $app, $work, $db) || realpath($app->getRootPath()) !== $work) {
    exit(1);
}

$app->config->set(['type' => 'file', 'name' => 'FA_TEST', 'path' => $work . '/session/'], 'session');
$app->session->init();
$app->session->set('tenant', ['id' => 1, 'shop_id' => 7]);
$auth = \app\tenant\library\AdminAuth::instance();
$loggedIn = new ReflectionProperty($auth, 'logined');
$loggedIn->setAccessible(true);
$loggedIn->setValue($auth, true);
verifyHistory($auth->getShopId() === 7, '租户隔离请求的店铺上下文');

$pdo->exec('CREATE TABLE hx_orders (id INT PRIMARY KEY, shop_id INT NOT NULL, buyer_id INT NOT NULL, title VARCHAR(32) NOT NULL)');
$pdo->exec('CREATE TABLE hx_buyer (id INT PRIMARY KEY, shop_id INT NOT NULL, nickname VARCHAR(32) NOT NULL)');
$pdo->exec("INSERT INTO hx_orders VALUES (1,7,1,'one'),(2,7,2,'two'),(3,8,3,'three'),(4,7,9,'four')");
$pdo->exec("INSERT INTO hx_buyer VALUES (1,7,'Amy'),(2,7,'Ben'),(3,8,'Amy')");
$pdo->exec('CREATE TABLE orders (id INT PRIMARY KEY)');
$pdo->exec('CREATE TABLE buyer (id INT PRIMARY KEY)');
$app->config->set(['default_lang' => 'zh-cn'], 'lang');
foreach (['admin' => \app\admin\command\Crud::class, 'tenant' => \app\admin\tenantcommand\Crud::class] as $module => $generator) {
    $base = $app->getBasePath() . $module . '/';
    if ($module === 'tenant') {
        mkdir($base, 0700, true);
        copy($root . '/app/tenant/common.php', $base . 'common.php');
    }
    $args = ['--table=hx_orders', '--local=1', '--controller=Orders', '--model=Orders',
        '--relation=hx_buyer', '--relationmode=belongsto', '--relationforeignkey=buyer_id',
        '--relationprimarykey=id', '--relationfields=nickname'];
    [$ok, $log] = CommandRunner::run($generator, $args);
    verifyHistory($ok, $module . ' 生成关联 CRUD' . ($ok ? '' : ' ' . substr(strip_tags($log), 0, 195)));
    foreach (['model/Buyer', 'model/Orders', 'controller/Orders'] as $class) {
        require $base . $class . '.php';
    }
    $model = 'app\\' . $module . '\\model\\Orders';
    $reflection = new ReflectionClass('app\\' . $module . '\\controller\\Orders');
    foreach ([['', 1, $module === 'admin' ? 4 : 3, 1], ['', 2, $module === 'admin' ? 4 : 3, 2],
        ['Amy', 1, $module === 'admin' ? 2 : 1, 1], ['Ben', 1, 1, 2]] as [$nickname, $page, $total, $first]) {
        $get = ['sort' => 'id', 'order' => 'asc', 'limit' => 1, 'offset' => $page - 1];
        if ($nickname !== '') {
            $get['filter'] = json_encode(['buyer.nickname' => $nickname]);
            $get['op'] = json_encode(['buyer.nickname' => '=']);
        }
        $request = (new \app\Request())->withGet($get)->withServer(['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'REQUEST_METHOD' => 'GET'])->withHeader(['x-requested-with' => 'XMLHttpRequest']);
        $app->instance('request', $request);
        $controller = $reflection->newInstanceWithoutConstructor();
        foreach (['request' => $request, 'model' => new $model(), 'app' => $app, 'auth' => $auth] as $key => $value) {
            $property = $reflection->getProperty($key);
            $property->setAccessible(true);
            $property->setValue($controller, $value);
        }
        $result = $controller->index()->getData();
        verifyHistory($result['total'] === $total && count($result['rows']) === 1 && (int)$result['rows'][0]['id'] === $first,
            $module . ' 关联筛选与分页 ' . $nickname . $page);
        $rendered = $result['rows'][0]->toArray();
        verifyHistory(($rendered['buyer'] ?? null) === ['nickname' => $first === 1 ? 'Amy' : 'Ben'], $module . ' 只显示选中的关联字段');
    }
}
