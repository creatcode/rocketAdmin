<?php

/**
 * 使用真实 ThinkPHP 请求/会话令牌实现验证列表删除与代入令牌不可交叉使用。
 * 令牌经由与列表页非Ajax渲染同源的受保护方法生成，无公开静态令牌动作，不加载实际 .env。
 */
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require_once $root . '/vendor/topthink/framework/src/helper.php';

class FrameworkTokenSession extends \think\Session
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

$session = new FrameworkTokenSession();
$request = new \app\Request();
$request->withSession($session)
    ->withServer(['REQUEST_METHOD' => 'POST'])
    ->withPost([])
    ->withGet([])
    ->withHeader([])
    ->withCookie([]);
\think\Container::getInstance()->instance('request', $request);

$results = [];
$assert = function ($condition, $name) use (&$results) {
    $results[] = [$name, (bool)$condition];
    return (bool)$condition;
};

// 令牌经由与列表渲染同源的控制器受保护方法生成，不再存在公开静态令牌动作
$tokenIssuer = new class($request) extends \app\common\controller\BackendBase {
    public function __construct($request)
    {
        $this->request = $request;
    }

    public function issueToken(string $name): string
    {
        return $this->buildCsrfToken($name);
    }
};

$indexField = '__token_tenant_shop_index__';
$directField = '__token_tenant_shop_directlogin__';
$indexToken = $tokenIssuer->issueToken($indexField);
$directToken = $tokenIssuer->issueToken($directField);

$assert(strlen($indexToken) === 64 && ctype_xdigit($indexToken), '真实框架生成删除令牌为安全随机值');
$assert(strlen($directToken) === 64 && ctype_xdigit($directToken), '真实框架生成代入令牌为安全随机值');
$assert($indexToken !== $directToken, '真实框架同请求生成的两类令牌值不同');
$assert($session->get($indexField) === $indexToken && $session->get($directField) === $directToken, '真实框架两类令牌分别保存到会话');
$assert(!(new \ReflectionClass(\app\admin\controller\tenant\Shop::class))->hasMethod('token_field'), '租户控制器不再暴露 token_field 可路由动作');
$assert(!(new \ReflectionClass(\app\admin\controller\Command::class))->hasMethod('token_field'), '命令控制器不再暴露 token_field 可路由动作');

// 列表模板隐藏域固定名称，令牌由 index 非Ajax渲染赋给模板
$shopIndexHtml = (string)file_get_contents($root . '/app/admin/view/tenant/shop/index.html');
$commandIndexHtml = (string)file_get_contents($root . '/app/admin/view/command/index.html');
$assert(strpos($shopIndexHtml, 'name="__token_tenant_shop_index__" value="{$indexToken}"') !== false, '租户列表模板保留删除令牌固定隐藏域');
$assert(strpos($shopIndexHtml, 'name="__token_tenant_shop_directlogin__" value="{$directloginToken}"') !== false, '租户列表模板保留代入令牌固定隐藏域');
$assert(strpos($shopIndexHtml, 'token_field') === false, '租户列表模板不再调用控制器静态令牌方法');
$assert(strpos($commandIndexHtml, 'name="__token_command_index__" value="{$indexToken}"') !== false, '命令列表模板保留固定名称令牌隐藏域');
$assert(strpos($commandIndexHtml, 'token_field') === false, '命令列表模板不再调用控制器静态令牌方法');

$postDirectWithIndex = ['__token_tenant_shop_directlogin__' => $indexToken];
$assert($request->checkToken($directField, $postDirectWithIndex) === false, '真实框架删除令牌不能通过代入令牌校验');
$assert($request->checkToken($indexField, [$indexField => $indexToken]) === true, '真实框架删除令牌可通过自身字段校验');

$directToken2 = $tokenIssuer->issueToken($directField);
$assert($directToken2 !== $directToken && $session->get($directField) === $directToken2, '真实框架刷新后生成的新代入令牌更新会话');
$assert($request->checkToken($directField, [$directField => $directToken]) === false, '真实框架过期代入令牌被拒绝');

$directToken3 = $tokenIssuer->issueToken($directField);
$assert($request->checkToken($directField, [$directField => $directToken3]) === true, '真实框架刷新后的新代入令牌通过校验');

$refreshA = $tokenIssuer->issueToken($directField);
$refreshB = $tokenIssuer->issueToken($directField);
$assert(strlen($refreshA) === 64 && ctype_xdigit($refreshA) && $refreshA !== $refreshB, '真实框架刷新令牌每次生成独立随机值');
$request->withPost([$directField => $refreshA]);
$assert($request->checkToken($directField, [$directField => $refreshA]) === false, '真实框架被刷新覆盖的旧令牌被拒绝');
$refreshC = $tokenIssuer->issueToken($directField);
$request->withPost([$directField => $refreshC]);
$assert($request->checkToken($directField, [$directField => $refreshC]) === true, '真实框架最新刷新令牌通过校验');

$failed = 0;
foreach ($results as [$name, $ok]) {
    echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;
    if (!$ok) {
        $failed++;
    }
}
echo sprintf('TOTAL: %d, FAILED: %d', count($results), $failed) . PHP_EOL;
exit($failed > 0 ? 1 : 0);
