<?php

/**
 * 控制器调用与断言辅助：真实 app\Request + 会话内存存储 + 真实模板渲染。
 */

use app\admin\controller\Index as AdminIndex;
use app\tenant\controller\Index as TenantIndex;
use app\index\controller\User as MemberUser;

/**
 * 构建真实 ThinkPHP 请求对象
 */
function authFormRequest($session, $rawMethod, array $post = [], array $get = [], array $headers = [], array $server = [], $ajax = false)
{
    $server = array_merge([
        'REQUEST_METHOD' => $rawMethod,
        'REQUEST_TIME_FLOAT' => microtime(true),
        'HTTP_HOST' => 'localhost',
        'SERVER_NAME' => 'localhost',
    ], $server);
    if ($ajax) {
        $server['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    }
    $request = new \app\Request();
    $request->withSession($session)
        ->withServer($server)
        ->withPost($post)
        ->withGet($get)
        ->withHeader($headers)
        ->withCookie([]);
    //模拟应用层合并后的 request 参数，覆盖 Index::index 使用 request('action') 的场景
    $requestProp = new \ReflectionProperty(\think\Request::class, 'request');
    $requestProp->setAccessible(true);
    $requestProp->setValue($request, array_merge($get, $post));
    return $request;
}

/**
 * 解析模块、动作对应的真实模板路径与默认模板名
 */
function authFormRoute($class, $action)
{
    if ($class === AdminIndex::class) {
        return ['module' => 'admin', 'view' => $GLOBALS['AuthFormRoot'] . '/app/admin/view/', 'template' => 'index/' . $action, 'event' => 'admin'];
    }
    if ($class === TenantIndex::class) {
        return ['module' => 'tenant', 'view' => $GLOBALS['AuthFormRoot'] . '/app/tenant/view/', 'template' => 'index/' . $action, 'event' => 'tenant'];
    }
    return ['module' => 'index', 'view' => $GLOBALS['AuthFormRoot'] . '/app/index/view/', 'template' => 'user/' . $action, 'event' => 'member'];
}

/**
 * 调用真实控制器动作并捕获 success/error 响应或视图 HTML
 */
function authFormRun($class, $action, $rawMethod, array $post = [], array $get = [], array $headers = [], array $server = [], $ajax = false, $auth = null)
{
    $session = $GLOBALS['AuthFormSession'];
    $request = authFormRequest($session, $rawMethod, $post, $get, $headers, $server, $ajax);
    \think\Container::getInstance()->instance('request', $request);

    $route = authFormRoute($class, $action);
    \AuthFormTestView::$viewPath = $route['view'];
    \AuthFormTestView::$defaultTemplate = $route['template'];
    $view = new \AuthFormTestView();
    $auth = $auth ?: new \AuthFormTestAuth();
    if ($action === 'logout' && $auth->id === null) {
        $auth->id = 7;
    }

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
    $set('view', $view);

    try {
        $value = $controller->$action();
        return [
            'type' => 'view',
            'thrown' => false,
            'code' => null,
            'msg' => '',
            'data' => null,
            'headers' => [],
            'html' => is_string($value) ? $value : '',
            'view' => $view,
            'request' => $request,
            'auth' => $auth,
        ];
    } catch (\think\exception\HttpResponseException $e) {
        $response = $e->getResponse();
        $raw = $response->getData();
        return [
            'type' => $raw === null ? 'empty' : (is_array($raw) ? 'json' : 'html'),
            'thrown' => true,
            'code' => is_array($raw) ? ($raw['code'] ?? null) : null,
            'msg' => is_array($raw) ? ($raw['msg'] ?? '') : '',
            'data' => is_array($raw) ? ($raw['data'] ?? null) : null,
            'url' => is_array($raw) ? ($raw['url'] ?? '') : '',
            'headers' => $response->getHeader(),
            'html' => $view->html,
            'view' => $view,
            'request' => $request,
            'auth' => $auth,
        ];
    }
}

/**
 * 清空会话、事件与日志状态
 */
function authFormReset(array $seed = [])
{
    $session = $GLOBALS['AuthFormSession'];
    $session->clear();
    foreach ($seed as $key => $value) {
        $session->set($key, $value);
    }
    \AuthFormState::reset();
}

/**
 * 从渲染的 HTML 中提取名为 __token__ 的隐藏域值
 */
function authFormHiddenToken($html)
{
    if (preg_match('/<input[^>]*name=["\']__token__["\'][^>]*value=["\']([^"\']*)["\']/i', (string)$html, $m)) {
        return $m[1];
    }
    if (preg_match('/<input[^>]*value=["\']([^"\']*)["\'][^>]*name=["\']__token__["\']/i', (string)$html, $m)) {
        return $m[1];
    }
    return '';
}

/**
 * 断言并记录结果
 */
function authFormCheck($condition, $desc)
{
    if (!isset($GLOBALS['AuthFormResults'])) {
        $GLOBALS['AuthFormResults'] = [];
    }
    $GLOBALS['AuthFormResults'][] = [(string)$desc, (bool)$condition];
    return (bool)$condition;
}

/**
 * 输出断言结果并返回退出码
 */
function authFormSummary()
{
    $results = $GLOBALS['AuthFormResults'] ?? [];
    $failed = 0;
    $lines = [];
    foreach ($results as [$desc, $ok]) {
        $lines[] = ($ok ? '[PASS] ' : '[FAIL] ') . $desc;
        if (!$ok) {
            $failed++;
        }
    }
    $lines[] = sprintf('TOTAL: %d, FAILED: %d', count($results), $failed);
    echo implode(PHP_EOL, $lines) . PHP_EOL;
    return $failed > 0 ? 1 : 0;
}

/**
 * 读取会话中的令牌值
 */
function authFormSessionToken($key)
{
    return $GLOBALS['AuthFormSession']->get($key);
}
