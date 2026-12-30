<?php
/**
 * 附件删除/归类 CSRF 隔离测试（ThinkPHP 6/8 通用）
 * 使用真实框架 Request/Session 令牌实现与纯内存替身，不加载实际 .env、不连接数据库、不触碰真实附件。
 * 运行：
 *   TP6: E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/attachment-csrf/run.php
 *   TP8: E:\phpstudy_pro\Extensions\php\php8.0.2nts\php.exe tests/attachment-csrf/run.php
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require_once $root . '/vendor/topthink/framework/src/helper.php';
require_once __DIR__ . '/stubs.php';

$runtime = __DIR__ . '/runtime-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!mkdir($runtime, 0777, true) && !is_dir($runtime)) {
    fwrite(STDERR, "Failed to create runtime directory\n");
    exit(1);
}
register_shutdown_function(static function () use ($runtime) {
    if (!is_dir($runtime)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($runtime, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($runtime);
});

$app = new \think\App($runtime);
$app->config->set(['default' => 'file', 'stores' => ['file' => ['type' => 'File', 'path' => $runtime . '/cache/']]], 'cache');
$app->config->set(['default' => 'file', 'channels' => ['file' => ['type' => 'File', 'path' => $runtime . '/log/']]], 'log');
$app->initialize();
set_exception_handler(function ($e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . PHP_EOL . $e->getTraceAsString() . PHP_EOL);
    exit(1);
});
require_once $root . '/app/common.php';
$app->instance('event', new \AttachmentTestEvent($app));
$app->instance('lang', new AttachmentTestLang());
$app->instance('request', new \app\Request());

require_once $root . '/app/admin/controller/general/Attachment.php';
require_once $root . '/app/tenant/controller/general/TenantAttachment.php';

class AttachmentTestLang
{
    public function get($name, $vars = [], $lang = '')
    {
        return $name;
    }
}

class AttachmentTestSession extends \think\Session
{
    public $data = [];

    public function __construct()
    {
    }

    public function get($name = '', $default = null)
    {
        if ($name === '') {
            return $this->data;
        }
        return array_key_exists($name, $this->data) ? $this->data[$name] : $default;
    }

    public function set($name, $value)
    {
        $this->data[$name] = $value;
    }

    public function has($name)
    {
        return array_key_exists($name, $this->data);
    }

    public function delete($name)
    {
        unset($this->data[$name]);
    }

    public function all()
    {
        return $this->data;
    }
}

class AttachmentTestView extends \think\View
{
    public $assigned = [];
    public $config = ['upload' => ['cdnurl' => '']];
    public $template = '';

    public function __construct()
    {
    }

    public function assign($name, $value = null)
    {
        if (is_array($name)) {
            $this->assigned = array_merge($this->assigned, $name);
        } else {
            $this->assigned[$name] = $value;
        }
        return $this;
    }

    public function fetch(string $template = '', array $vars = []): string
    {
        $this->template = $template;
        return 'rendered';
    }
}

class AttachmentFakeAuth
{
    public $shopId;
    public $rules;
    public $super;
    public $checks = [];

    public function __construct($shopId = 1, array $rules = [], $super = false)
    {
        $this->shopId = $shopId;
        $this->rules = $rules;
        $this->super = (bool)$super;
    }

    public function check($name, $uid = '', $relation = 'or', $mode = 'url')
    {
        $this->checks[] = $name;
        \AttachmentTestState::$checks[] = $name;
        if ($this->super) {
            return true;
        }
        return in_array($name, $this->rules, true);
    }

    public function getShopId()
    {
        return $this->shopId;
    }

    public function isSuperAdmin()
    {
        return $this->super;
    }
}

function attachmentRequest($session, $rawMethod, array $post = [], array $get = [], $ajax = true, array $headers = [])
{
    \think\Container::getInstance()->instance('session', $session);
    $request = new \app\Request();
    $request->withSession($session)
        ->withServer([
            'REQUEST_METHOD' => $rawMethod,
            'REQUEST_TIME_FLOAT' => microtime(true),
            'HTTP_X_REQUESTED_WITH' => $ajax ? 'XMLHttpRequest' : '',
        ])
        ->withPost($post)
        ->withGet($get)
        ->withHeader($headers)
        ->withCookie([]);
    return $request;
}

function attachmentMakeController($class, $request, $auth, $view = null)
{
    $reflection = new \ReflectionClass($class);
    $controller = $reflection->newInstanceWithoutConstructor();
    $set = function ($name, $value) use ($reflection, $controller) {
        $property = $reflection->getProperty($name);
        $property->setAccessible(true);
        $property->setValue($controller, $value);
    };
    $set('request', $request);
    $set('auth', $auth);
    $set('app', \think\Container::getInstance());
    if ($view !== null) {
        $set('view', $view);
    }
    $modelClass = strpos($class, '\\tenant\\') !== false
        ? \app\tenant\model\TenantAttachment::class
        : \app\common\model\Attachment::class;
    $set('model', new $modelClass());
    return $controller;
}

function attachmentInvoke($controller, $action, ...$args)
{
    try {
        $value = $controller->$action(...$args);
        $raw = $value instanceof \think\Response ? $value->getData() : $value;
        return [
            'thrown' => false,
            'value' => $value,
            'raw' => $raw,
            'code' => null,
            'msg' => '',
            'data' => null,
        ];
    } catch (\think\exception\HttpResponseException $e) {
        $raw = $e->getResponse()->getData();
        return [
            'thrown' => true,
            'value' => null,
            'raw' => $raw,
            'code' => is_array($raw) ? ($raw['code'] ?? null) : null,
            'msg' => is_array($raw) ? ($raw['msg'] ?? '') : '',
            'data' => is_array($raw) ? ($raw['data'] ?? null) : null,
        ];
    }
}

function attachmentRun($class, $session, $method, $action, array $post = [], array $get = [], array $headers = [], $ajax = true, $auth = null, $view = null, array $args = [])
{
    $request = attachmentRequest($session, $method, $post, $get, $ajax, $headers);
    \think\Container::getInstance()->instance('request', $request);
    if ($auth === null) {
        $auth = new AttachmentFakeAuth(1, ['general.attachment/edit', 'general.tenant_attachment/edit']);
    }
    $controller = attachmentMakeController($class, $request, $auth, $view);
    $result = attachmentInvoke($controller, $action, ...$args);
    $result['request'] = $request;
    $result['auth'] = $auth;
    return $result;
}

function attachmentRenderIndex($class, $session)
{
    $view = new AttachmentTestView();
    $result = attachmentRun($class, $session, 'GET', 'index', [], [], [], false, new AttachmentFakeAuth(), $view);
    return ['result' => $result, 'view' => $view];
}

function attachmentSeedRecords($count, $shopId = 1)
{
    $ids = [];
    for ($i = 0; $i < $count; $i++) {
        $ids[] = \AttachmentTestState::seed(['shop_id' => $shopId]);
    }
    return $ids;
}

function attachmentEventNames()
{
    $names = [];
    foreach (\AttachmentTestState::$events as $event) {
        $names[] = $event['event'];
    }
    return $names;
}

$results = [];
$assert = function ($condition, $name) use (&$results) {
    $results[] = [$name, (bool)$condition];
    return (bool)$condition;
};

$platformClass = \app\admin\controller\general\Attachment::class;
$tenantClass = \app\tenant\controller\general\TenantAttachment::class;
$platformTokenName = '__token_general_attachment_index__';
$tenantTokenName = '__token_general_tenant_attachment_index__';

$suites = [
    [
        'label' => '平台',
        'class' => $platformClass,
        'tokenName' => $platformTokenName,
        'editRule' => 'general.attachment/edit',
        'permissionEvent' => 'admin_nopermission',
        'template' => $root . '/app/admin/view/general/attachment/index.html',
        'selectTemplate' => $root . '/app/admin/view/general/attachment/select.html',
        'isTenant' => false,
    ],
    [
        'label' => '租户',
        'class' => $tenantClass,
        'tokenName' => $tenantTokenName,
        'editRule' => 'general.tenant_attachment/edit',
        'permissionEvent' => 'tenant_nopermission',
        'template' => $root . '/app/tenant/view/general/tenant_attachment/index.html',
        'selectTemplate' => $root . '/app/tenant/view/general/tenant_attachment/select.html',
        'isTenant' => true,
    ],
];

foreach ($suites as $suite) {
    $label = $suite['label'];
    $class = $suite['class'];
    $tokenName = $suite['tokenName'];
    $editRule = $suite['editRule'];
    $isTenant = $suite['isTenant'];
    $editAuth = new AttachmentFakeAuth(1, [$editRule]);

    // 1. 模板、常量与公开方法约束
    $indexHtml = (string)file_get_contents($suite['template']);
    $selectHtml = (string)file_get_contents($suite['selectTemplate']);
    $assert(defined($class . '::INDEX_TOKEN'), $label . '控制器定义列表独立令牌常量');
    $assert(defined($class . '::INDEX_TOKEN') && constant($class . '::INDEX_TOKEN') === $tokenName, $label . '列表独立令牌字段名固定');
    $assert(strpos($indexHtml, '<input type="hidden" name="' . $tokenName . '" value="{$indexToken}" />') !== false, $label . '列表模板包含固定名称令牌隐藏域');
    $assert(strpos($indexHtml, 'token_field') === false, $label . '列表模板不调用框架静态令牌助手');
    $assert(strpos($selectHtml, '{$indexToken}') === false && strpos($selectHtml, $tokenName) === false, $label . '选择弹窗模板不生成或携带列表令牌');
    $assert(strpos($selectHtml, 'token_field') === false, $label . '选择弹窗模板不调用框架静态令牌助手');
    $reflection = new \ReflectionClass($class);
    $publicTokenMethod = false;
    foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
        if (stripos($method->getName(), 'token') !== false) {
            $publicTokenMethod = $method->getName();
            break;
        }
    }
    $assert($publicTokenMethod === false, $label . '控制器不暴露公开令牌生成动作');
    $assert(!$reflection->hasMethod('token_field'), $label . '控制器不暴露 token_field 动作');
    $noNeedRightProp = $reflection->getProperty('noNeedRight');
    $noNeedRightProp->setAccessible(true);
    $assert($noNeedRightProp->getValue($reflection->newInstanceWithoutConstructor()) === ['classify'], $label . '保留 classify 既有权限配置');
    $assert($reflection->getMethod('del')->isPublic() && $reflection->getMethod('classify')->isPublic(), $label . '保留 del/classify 既有路由入口');
    $assert($reflection->hasMethod('verifyPostToken') && !$reflection->getMethod('verifyPostToken')->isPublic(), $label . '令牌校验方法保持受保护');

    // 2. 列表页生成独立随机令牌，选择弹窗 Ajax/非Ajax 不轮换令牌
    \AttachmentTestState::reset();
    \AttachmentTestState::$currentShopId = 1;
    $session = new AttachmentTestSession();
    $render = attachmentRenderIndex($class, $session);
    $firstToken = (string)($render['view']->assigned['indexToken'] ?? '');
    $assert(strlen($firstToken) === 64 && ctype_xdigit($firstToken), $label . '列表渲染生成64位十六进制随机令牌');
    $assert($session->get($tokenName) === $firstToken, $label . '列表渲染令牌写入独立会话字段');
    $assert($render['result']['thrown'] === false && $render['result']['raw'] === 'rendered', $label . '列表非Ajax渲染返回页面');
    $renderAgain = attachmentRenderIndex($class, $session);
    $secondToken = (string)($renderAgain['view']->assigned['indexToken'] ?? '');
    $assert($secondToken !== '' && $secondToken !== $firstToken, $label . '再次渲染生成新的随机令牌');
    $assert($session->get($tokenName) === $secondToken, $label . '新令牌覆盖会话旧值');

    $selectView = new AttachmentTestView();
    $selectPlain = attachmentRun($class, $session, 'GET', 'select', [], ['mimetype' => 'image/'], [], false, new AttachmentFakeAuth(), $selectView);
    $assert($selectPlain['thrown'] === false && $selectPlain['raw'] === 'rendered', $label . '选择弹窗非Ajax渲染成功');
    $assert(!array_key_exists('indexToken', $selectView->assigned), $label . '选择弹窗非Ajax渲染不生成列表令牌');
    $assert($session->get($tokenName) === $secondToken, $label . '选择弹窗非Ajax渲染不轮换列表令牌');

    attachmentSeedRecords(2, 1);
    $selectViewAjax = new AttachmentTestView();
    $selectAjax = attachmentRun($class, $session, 'GET', 'select', [], [], ['X-Requested-With' => 'XMLHttpRequest'], true, new AttachmentFakeAuth(), $selectViewAjax);
    $selectRaw = is_array($selectAjax['raw']) ? $selectAjax['raw'] : [];
    $assert($selectAjax['thrown'] === false && isset($selectRaw['total'], $selectRaw['rows']), $label . '选择弹窗Ajax列表返回真实结构');
    $assert(($selectRaw['total'] ?? -1) === 2 && count($selectRaw['rows'] ?? []) === 2, $label . '选择弹窗Ajax列表携带当前数据');
    $assert($session->get($tokenName) === $secondToken, $label . '选择弹窗Ajax刷新不轮换列表令牌');

    // 3. del/classify 令牌攻击矩阵：仅请求头、错误体+正确头、仅查询串、缺失、错误、GET 均拒绝且无写入
    $actions = [
        'del' => function ($ids) {
            return ['ids' => is_array($ids) ? implode(',', $ids) : (string)$ids];
        },
        'classify' => function ($ids) {
            return ['ids' => is_array($ids) ? implode(',', $ids) : (string)$ids, 'category' => 'image'];
        },
    ];

    foreach ($actions as $action => $payloadBuilder) {
        $actionLabel = $label . ' ' . $action;

        // 先准备有效令牌与数据
        $setup = function () use ($class, $editAuth, $isTenant) {
            \AttachmentTestState::reset();
            $ids = attachmentSeedRecords(3, 1);
            \AttachmentTestState::seed(['shop_id' => 2]);
            \AttachmentTestState::$currentShopId = 1;
            $session = new AttachmentTestSession();
            $render = attachmentRenderIndex($class, $session);
            $token = (string)($render['view']->assigned['indexToken'] ?? '');
            return [$session, $token, $ids, $editAuth];
        };

        $assertNoWrite = function ($caseLabel) use ($assert) {
            $assert(count(\AttachmentTestState::$deletes) === 0 && count(\AttachmentTestState::$updates) === 0, $caseLabel . '无删除或更新副作用');
            $assert(!in_array('upload_delete', attachmentEventNames(), true), $caseLabel . '不触发附件删除事件');
        };

        // 无法识别的拒绝请求不得签发新令牌，也不得挤占其他标签页。
        $expectUnchanged = function ($response, $session, $before, $caseLabel) use ($assert) {
            $assert($response['data'] === ['list_page_expired' => true], $caseLabel . '提示重载且无补发令牌');
            $assert($session->all() === $before, $caseLabel . '不改写任何会话令牌');
        };

        // 仅请求头携带有效令牌：必须拒绝（两版 checkToken 会优先接受请求头，新增保护不能沿用）
        list($session, $token, $ids, $auth) = $setup();
        $payload = $payloadBuilder($ids[0]);
        $result = attachmentRun($class, $session, 'POST', $action, $payload, [], ['X-CSRF-TOKEN' => $token], true, $auth);
        $assert($result['code'] === 0 && $result['msg'] === 'Token verification error', $actionLabel . '仅请求头有效令牌被拒绝');
        $assertNoWrite($actionLabel . '仅请求头有效令牌');
        $assert($session->get($tokenName) !== $token && strlen((string)$session->get($tokenName)) === 64, $actionLabel . '仅请求头拒绝后刷新列表令牌');
        $assert(is_array($result['data']) && ($result['data']['__token__'] ?? null) === $session->get($tokenName), $actionLabel . '仅请求头拒绝响应携带刷新令牌');

        $assert($session->get($tokenName . '_pages')['tokens'] === [], $actionLabel . '有效头重试只替换当前令牌');

        // 错误请求体 + 正确请求头：必须拒绝
        list($session, $token, $ids, $auth) = $setup();
        $payload = $payloadBuilder($ids[0]);
        $payload[$tokenName] = 'wrong-body-token';
        $beforeSession = $session->all();
        $result = attachmentRun($class, $session, 'POST', $action, $payload, [], ['X-CSRF-TOKEN' => $token], true, $auth);
        $assert($result['code'] === 0 && $result['msg'] === 'Token verification error', $actionLabel . '错误请求体配合正确请求头被拒绝');
        $assertNoWrite($actionLabel . '错误体+正确头');
        $expectUnchanged($result, $session, $beforeSession, $actionLabel . '错误体+正确头');

        // 仅查询串携带有效令牌：必须拒绝
        list($session, $token, $ids, $auth) = $setup();
        $payload = $payloadBuilder($ids[0]);
        $beforeSession = $session->all();
        $result = attachmentRun($class, $session, 'POST', $action, $payload, [$tokenName => $token], [], true, $auth);
        $assert($result['code'] === 0 && $result['msg'] === 'Token verification error', $actionLabel . '仅查询串有效令牌被拒绝');
        $assertNoWrite($actionLabel . '仅查询串令牌');
        $expectUnchanged($result, $session, $beforeSession, $actionLabel . '仅查询串');

        // 缺失令牌、错误令牌
        list($session, $token, $ids, $auth) = $setup();
        $payload = $payloadBuilder($ids[0]);
        $beforeSession = $session->all();
        $result = attachmentRun($class, $session, 'POST', $action, $payload, [], [], true, $auth);
        $assert($result['code'] === 0 && $result['msg'] === 'Token verification error', $actionLabel . '缺失请求体令牌被拒绝');
        $assertNoWrite($actionLabel . '缺失令牌');
        $expectUnchanged($result, $session, $beforeSession, $actionLabel . '缺失令牌');

        list($session, $token, $ids, $auth) = $setup();
        $payload = $payloadBuilder($ids[0]);
        $payload[$tokenName] = 'bad-token';
        $beforeSession = $session->all();
        $result = attachmentRun($class, $session, 'POST', $action, $payload, [], [], true, $auth);
        $assert($result['code'] === 0 && $result['msg'] === 'Token verification error', $actionLabel . '错误请求体令牌被拒绝');
        $assertNoWrite($actionLabel . '错误令牌');
        $expectUnchanged($result, $session, $beforeSession, $actionLabel . '错误令牌');

        // 原始 GET 请求与方法伪造 GET->POST：拒绝且无写入
        list($session, $token, $ids, $auth) = $setup();
        $result = attachmentRun($class, $session, 'GET', $action, [], [$tokenName => $token, 'ids' => $ids[0], 'category' => 'image'], [], true, $auth);
        $assert($result['code'] === 0 && $result['msg'] === 'Invalid parameters', $actionLabel . 'GET 请求携带令牌仍被拒绝');
        $assertNoWrite($actionLabel . 'GET 请求');
        $assert($session->get($tokenName) === $token, $actionLabel . 'GET 请求不改写令牌');

        list($session, $token, $ids, $auth) = $setup();
        $post = $payloadBuilder($ids[0]);
        $post['_method'] = 'post';
        $post[$tokenName] = $token;
        $result = attachmentRun($class, $session, 'GET', $action, $post, [], [], true, $auth);
        $assert($result['code'] === 0 && $result['msg'] === 'Invalid parameters', $actionLabel . '原始GET伪造POST被拒绝');
        $assertNoWrite($actionLabel . '原始GET伪造POST');
        $assert($session->get($tokenName) === $token, $actionLabel . '原始GET伪造POST不改写令牌');

        // 正确请求体令牌：单条成功并刷新，旧令牌重放被拒绝，最新令牌连续批量成功
        list($session, $token, $ids, $auth) = $setup();
        $payload = $payloadBuilder($ids[0]);
        $payload[$tokenName] = $token;
        $result = attachmentRun($class, $session, 'POST', $action, $payload, [], [], true, $auth);
        $assert($result['code'] === 1, $actionLabel . '正确请求体令牌单条成功');
        if ($action === 'del') {
            $assert(\AttachmentTestState::$deletes === [$ids[0]], $actionLabel . '单条删除命中指定附件');
            $assert(in_array('upload_delete', attachmentEventNames(), true), $actionLabel . '单条删除触发上传删除事件');
        } else {
            $assert(count(\AttachmentTestState::$updates) === 1 && \AttachmentTestState::$updates[0]['ids'] === [$ids[0]], $actionLabel . '单条归类命中指定附件');
            $assert(\AttachmentTestState::$updates[0]['data'] === ['category' => 'image'], $actionLabel . '归类只写入分类字段');
            if ($isTenant) {
                $assert((int)\AttachmentTestState::$records[$ids[0]]['shop_id'] === 1, $actionLabel . '归类不改变附件店铺归属');
            }
        }
        $refreshed = (string)$session->get($tokenName);
        $assert($refreshed !== '' && $refreshed !== $token && strlen($refreshed) === 64, $actionLabel . '成功后刷新列表令牌');

        // 旧令牌重放
        $beforeDeletes = count(\AttachmentTestState::$deletes);
        $beforeUpdates = count(\AttachmentTestState::$updates);
        $beforeEvents = count(\AttachmentTestState::$events);
        $payload = $payloadBuilder($ids[1]);
        $payload[$tokenName] = $token;
        $beforeSession = $session->all();
        $replay = attachmentRun($class, $session, 'POST', $action, $payload, [], [], true, $auth);
        $assert($replay['code'] === 0 && $replay['msg'] === 'Token verification error', $actionLabel . '旧令牌重放被拒绝');
        $assert(count(\AttachmentTestState::$deletes) === $beforeDeletes && count(\AttachmentTestState::$updates) === $beforeUpdates && count(\AttachmentTestState::$events) === $beforeEvents, $actionLabel . '旧令牌重放无写入副作用');
        $replayNew = (string)$session->get($tokenName);
        $expectUnchanged($replay, $session, $beforeSession, $actionLabel . '旧令牌重放');
        $assert($replayNew === $refreshed && strlen($replayNew) === 64, $actionLabel . '重放不影响成功后签发的有效令牌');

        // 使用最新令牌进行批量操作，再次刷新
        $batchIds = [$ids[1], $ids[2]];
        $payload = $payloadBuilder($batchIds);
        $payload[$tokenName] = $replayNew;
        $batch = attachmentRun($class, $session, 'POST', $action, $payload, [], [], true, $auth);
        $assert($batch['code'] === 1, $actionLabel . '刷新后的最新令牌批量成功');
        if ($action === 'del') {
            $assert(\AttachmentTestState::$deletes === array_merge([$ids[0]], $batchIds), $actionLabel . '批量删除命中全部指定附件');
        } else {
            $lastUpdate = end(\AttachmentTestState::$updates);
            $assert($lastUpdate && $lastUpdate['ids'] === $batchIds, $actionLabel . '批量归类命中全部指定附件');
        }
        $latest = (string)$session->get($tokenName);
        $assert($latest !== '' && $latest !== $replayNew && strlen($latest) === 64, $actionLabel . '批量成功后再次刷新令牌');
        if ($isTenant && $action === 'classify') {
            $assert((int)\AttachmentTestState::$records[$ids[0]]['shop_id'] === 1, $actionLabel . '租户附件归属保持当前店铺');
            $assert((int)\AttachmentTestState::$records[$ids[2]]['shop_id'] === 1, $actionLabel . '租户批量归类后归属保持当前店铺');
        }
        if ($isTenant && $action === 'del') {
            $otherRecords = array_filter(\AttachmentTestState::$records, function ($row) {
                return (int)$row['shop_id'] === 2;
            });
            $assert(count($otherRecords) === 1, $actionLabel . '租户删除不影响他店附件');
        }

        // 错误请求体 + 正确请求头在合法会话刷新后仍被拒绝（确保不是偶发）
        $payload = $payloadBuilder($ids[0]);
        $payload[$tokenName] = 'tampered';
        $tampered = attachmentRun($class, $session, 'POST', $action, $payload, [], ['X-CSRF-TOKEN' => $latest], true, $auth);
        $assert($tampered['code'] === 0 && $tampered['msg'] === 'Token verification error', $actionLabel . '刷新后错误体+正确头仍被拒绝');
    }

    // 同一身份的两个页面可分别使用自己的令牌，已消费或过期身份的令牌不能复用。
    \AttachmentTestState::reset();
    \AttachmentTestState::$currentShopId = 1;
    $ids = attachmentSeedRecords(2, 1);
    $pages = new AttachmentTestSession();
    $account = $isTenant ? 'tenant' : 'admin';
    $pages->set($account, ['id' => 7, 'token' => 'session-a']);
    $first = attachmentRenderIndex($class, $pages)['view']->assigned['indexToken'];
    $second = attachmentRenderIndex($class, $pages)['view']->assigned['indexToken'];
    foreach ([$first, $second] as $i => $pageToken) {
        $payload = $actions['classify']($ids[$i]);
        $payload[$tokenName] = $pageToken;
        $reply = attachmentRun($class, $pages, 'POST', 'classify', $payload, [], [], true, $editAuth);
        $assert($reply['code'] === 1, $label . ' 多页独立提交 ' . $i);
    }
    $payload[$tokenName] = $first;
    $reply = attachmentRun($class, $pages, 'POST', 'classify', $payload, [], [], true, $editAuth);
    $assert($reply['code'] === 0, $label . ' 多页提交后旧令牌不能重放');
    $payload[$tokenName] = $pages->get($tokenName);
    $pages->set($account, ['id' => 8, 'token' => 'session-b']);
    $reply = attachmentRun($class, $pages, 'POST', 'classify', $payload, [], [], true, $editAuth);
    $assert($reply['code'] === 0 && !isset($reply['data']['__token__']), $label . ' 身份切换后旧列表不能换取新身份令牌');
    $newPage = attachmentRenderIndex($class, $pages)['view']->assigned['indexToken'];
    $freshState = $pages->all();
    foreach (array_merge([$payload[$tokenName], ''], array_fill(0, 18, 'unrecognized')) as $invalid) {
        $payload[$tokenName] = $invalid;
        $reply = attachmentRun($class, $pages, 'POST', 'classify', $payload, [], [], true, $editAuth);
        $assert($reply['code'] === 0 && $reply['data'] === ['list_page_expired' => true], $label . ' 新身份重建令牌池后旧页面必须刷新');
    }
    $assert($freshState === $pages->all(), $label . '连续无效请求不占用新身份的令牌池');
    $payload[$tokenName] = $newPage;
    $reply = attachmentRun($class, $pages, 'POST', 'classify', $payload, [], [], true, $editAuth);
    $assert($reply['code'] === 1, $label . ' 新账户页面不受旧页面提交影响');
    for ($i = 0; $i < 16; ++$i) {
        $issued = attachmentRenderIndex($class, $pages)['view']->assigned['indexToken'];
        if ($i === 0) {
            $oldest = $issued;
        }
    }
    $payload[$tokenName] = $first;
    $reply = attachmentRun($class, $pages, 'POST', 'classify', $payload, [], [], true, $editAuth);
    $assert($reply['code'] === 0 && $reply['data'] === ['list_page_expired' => true], $label . ' 过期提交不挤占已满令牌池');
    $payload[$tokenName] = $oldest;
    $reply = attachmentRun($class, $pages, 'POST', 'classify', $payload, [], [], true, $editAuth);
    $assert($reply['code'] === 1, $label . ' 已满令牌池最早页面仍能操作');

    // 4. 标准 __token__ 既有表单入口兼容且与列表独立令牌隔离
    list($session, $token, $ids, $auth) = [new AttachmentTestSession(), '', attachmentSeedRecords(1, 1), $editAuth];
    $updatesBeforeCompat = count(\AttachmentTestState::$updates);
    $session->set('__token__', 'standard-form-token');
    $session->set($tokenName, 'list-token-stays');
    $payload = $actions['classify']($ids[0]);
    $payload['__token__'] = 'standard-form-token';
    $standard = attachmentRun($class, $session, 'POST', 'classify', $payload, [], [], true, $auth);
    $assert($standard['code'] === 1, $label . ' classify 兼容标准表单 __token__');
    $compatUpdates = \AttachmentTestState::$updates;
    $lastCompatUpdate = end($compatUpdates);
    $assert(count($compatUpdates) === $updatesBeforeCompat + 1 && $lastCompatUpdate['ids'] === [$ids[0]], $label . ' classify 标准表单令牌命中目标附件');
    $assert($session->get('__token__') !== 'standard-form-token' && strlen((string)$session->get('__token__')) === 64, $label . ' classify 标准表单令牌使用后刷新');
    $assert($session->get($tokenName) === 'list-token-stays', $label . ' classify 标准表单令牌刷新不影响列表独立令牌');

    // 标准字段提交列表令牌值不能通过标准令牌校验（字段隔离）
    $session2 = new AttachmentTestSession();
    $session2->set($tokenName, 'independent-token');
    $payload = $actions['classify']($ids[0]);
    $payload['__token__'] = 'independent-token';
    $crossField = attachmentRun($class, $session2, 'POST', 'classify', $payload, [], [], true, $auth);
    $assert($crossField['code'] === 0 && $crossField['msg'] === 'Token verification error', $label . ' classify 列表令牌放入标准字段被拒绝');
    $assert(count(\AttachmentTestState::$updates) === $updatesBeforeCompat + 1, $label . ' classify 字段隔离拒绝无新增更新');

    // 列表字段提交标准令牌值不能通过独立令牌校验
    $session3 = new AttachmentTestSession();
    $session3->set('__token__', 'standard-only');
    $payload = $actions['classify']($ids[0]);
    $payload[$tokenName] = 'standard-only';
    $crossField2 = attachmentRun($class, $session3, 'POST', 'classify', $payload, [], [], true, $auth);
    $assert($crossField2['code'] === 0 && $crossField2['msg'] === 'Token verification error', $label . ' classify 标准令牌放入列表字段被拒绝');

    // 5. classify 权限拒绝：校验权限且无写入，既有权限事件保留
    \AttachmentTestState::reset();
    \AttachmentTestState::$currentShopId = 1;
    $permIds = attachmentSeedRecords(1, 1);
    $permSession = new AttachmentTestSession();
    $permView = attachmentRenderIndex($class, $permSession)['view'];
    $permToken = (string)($permView->assigned['indexToken'] ?? '');
    $deniedAuth = new AttachmentFakeAuth(1, []);
    $permPayload = ['ids' => (string)$permIds[0], 'category' => 'image', $tokenName => $permToken];
    $permResult = attachmentRun($class, $permSession, 'POST', 'classify', $permPayload, [], [], true, $deniedAuth);
    $assert($permResult['code'] === 0 && $permResult['msg'] === 'You have no permission', $label . ' classify 无权限角色被拒绝');
    $assert(count(\AttachmentTestState::$updates) === 0 && count(\AttachmentTestState::$deletes) === 0, $label . ' classify 无权限拒绝无写入');
    $assert(in_array($suite['permissionEvent'], attachmentEventNames(), true), $label . ' classify 权限拒绝保留既有权限事件');
    $assert(in_array($editRule, \AttachmentTestState::$checks, true), $label . ' classify 校验既有编辑权限节点');
    $assert($permSession->get($tokenName) === $permToken, $label . ' classify 权限拒绝不消费令牌');
}

// 6. 租户跨店隔离：删除与归类仅能命中当前店铺附件
$tenantTokenName = '__token_general_tenant_attachment_index__';
\AttachmentTestState::reset();
$ownId = \AttachmentTestState::seed(['shop_id' => 1]);
$otherId = \AttachmentTestState::seed(['shop_id' => 2]);
\AttachmentTestState::$currentShopId = 1;
$tenantSession = new AttachmentTestSession();
$tenantView = attachmentRenderIndex($tenantClass, $tenantSession)['view'];
$tenantToken = (string)($tenantView->assigned['indexToken'] ?? '');
$tenantAuth = new AttachmentFakeAuth(1, ['general.tenant_attachment/edit']);

$mixedDel = attachmentRun($tenantClass, $tenantSession, 'POST', 'del', ['ids' => $ownId . ',' . $otherId, $tenantTokenName => $tenantToken], [], [], true, $tenantAuth);
$assert($mixedDel['code'] === 0 && $mixedDel['msg'] === 'You have no permission', '租户 del 跨店混合ID被拒绝');
$assert(count(\AttachmentTestState::$deletes) === 0 && !in_array('upload_delete', attachmentEventNames(), true), '租户 del 跨店拒绝无删除与事件');
$assert(isset(\AttachmentTestState::$records[$ownId], \AttachmentTestState::$records[$otherId]), '租户 del 跨店拒绝保留全部附件');

$tenantToken = (string)$tenantSession->get($tenantTokenName);
$crossDel = attachmentRun($tenantClass, $tenantSession, 'POST', 'del', ['ids' => (string)$otherId, $tenantTokenName => $tenantToken], [], [], true, $tenantAuth);
$assert($crossDel['code'] === 0 && $crossDel['msg'] === 'You have no permission', '租户 del 仅跨店ID被拒绝');
$assert(count(\AttachmentTestState::$deletes) === 0 && isset(\AttachmentTestState::$records[$otherId]), '租户 del 仅跨店拒绝无删除');
$assert((int)\AttachmentTestState::$records[$otherId]['shop_id'] === 2, '租户 del 跨店拒绝不改动他店归属');

$tenantToken = (string)$tenantSession->get($tenantTokenName);
$ownDel = attachmentRun($tenantClass, $tenantSession, 'POST', 'del', ['ids' => (string)$ownId, $tenantTokenName => $tenantToken], [], [], true, $tenantAuth);
$assert($ownDel['code'] === 1 && \AttachmentTestState::$deletes === [$ownId], '租户 del 仅删除本店附件');
$assert(!isset(\AttachmentTestState::$records[$ownId]) && isset(\AttachmentTestState::$records[$otherId]), '租户 del 不影响他店附件');

// 归类跨店混合请求拒绝且不修改任何记录
$ownId2 = \AttachmentTestState::seed(['shop_id' => 1]);
$tenantToken = (string)$tenantSession->get($tenantTokenName);
$mixedClassify = attachmentRun($tenantClass, $tenantSession, 'POST', 'classify', ['ids' => $ownId2 . ',' . $otherId, 'category' => 'image', $tenantTokenName => $tenantToken], [], [], true, $tenantAuth);
$assert($mixedClassify['code'] === 0 && $mixedClassify['msg'] === 'You have no permission', '租户 classify 跨店混合ID被拒绝');
$assert(count(\AttachmentTestState::$updates) === 0 && (string)\AttachmentTestState::$records[$ownId2]['category'] === '' && (string)\AttachmentTestState::$records[$otherId]['category'] === '', '租户 classify 跨店拒绝不修改分类');

$tenantToken = (string)$tenantSession->get($tenantTokenName);
$ownClassify = attachmentRun($tenantClass, $tenantSession, 'POST', 'classify', ['ids' => (string)$ownId2, 'category' => 'file', $tenantTokenName => $tenantToken], [], [], true, $tenantAuth);
$assert($ownClassify['code'] === 1 && count(\AttachmentTestState::$updates) === 1 && \AttachmentTestState::$updates[0]['ids'] === [$ownId2], '租户 classify 仅更新本店附件');
$assert((string)\AttachmentTestState::$records[$ownId2]['category'] === 'file' && (string)\AttachmentTestState::$records[$otherId]['category'] === '', '租户 classify 不越店修改分类');
$assert((int)\AttachmentTestState::$records[$ownId2]['shop_id'] === 1 && (int)\AttachmentTestState::$records[$otherId]['shop_id'] === 2, '租户 classify 不改变附件归属');

// 7. 既有表单模板未被破坏
$tenantEditHtml = (string)file_get_contents($root . '/app/tenant/view/general/tenant_attachment/edit.html');
$assert(strpos($tenantEditHtml, '{:token_field()}') !== false, '租户附件编辑表单保留既有标准令牌字段');
$assert(strpos($tenantEditHtml, '__token_general_tenant_attachment_index__') === false, '租户编辑表单不混入列表独立令牌');

$failed = 0;
foreach ($results as [$name, $ok]) {
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}
echo sprintf('TOTAL: %d, FAILED: %d', count($results), $failed) . PHP_EOL;
exit($failed > 0 ? 1 : 0);
