<?php

/**
 * 修复前复现：同浏览器平台/租户/会员登录退出表单共用默认 __token__ 相互覆盖，
 * 且默认令牌可跨表单使用；修复后运行本脚本将显示“已修复”。
 * 运行：E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/auth-form-tokens/repro_before_fix.php
 */

require __DIR__ . '/bootstrap.php';

use app\admin\controller\Index as AdminIndex;
use app\tenant\controller\Index as TenantIndex;
use app\index\controller\User as MemberUser;

$lines = [];
$lines[] = '=== 认证表单令牌修复前复现（隔离桩环境，不触碰真实数据） ===';

// 场景1：先开平台登录再开租户登录，平台表单令牌被默认 __token__ 覆盖
authFormReset();
$adminForm = authFormRun(AdminIndex::class, 'login', 'GET');
$adminToken = authFormHiddenToken($adminForm['html']);
$tenantForm = authFormRun(TenantIndex::class, 'login', 'GET');
$tenantToken = authFormHiddenToken($tenantForm['html']);
$session = $GLOBALS['AuthFormSession'];
$sessionDefault = $session->get('__token__');
$lines[] = '平台登录令牌: ' . $adminToken;
$lines[] = '租户登录令牌: ' . $tenantToken;
$lines[] = '会话默认 __token__: ' . $sessionDefault;
$auth = new \AuthFormTestAuth();
$submit = authFormRun(AdminIndex::class, 'login', 'POST', [
    'username' => 'admin', 'password' => 'secret', '__token__' => $adminToken,
], [], [], [], true, $auth);
if ($submit['code'] === 1) {
    $lines[] = '[已修复] 交错开后提交平台登录成功';
} elseif (strpos((string)$submit['msg'], 'token') !== false || strpos((string)$submit['msg'], 'Token') !== false || strpos((string)$submit['msg'], '令牌') !== false) {
    $lines[] = '[漏洞成立] 交错开后提交平台登录被拒绝: code=' . var_export($submit['code'], true) . ' msg=' . $submit['msg'];
} else {
    $lines[] = '[异常] code=' . var_export($submit['code'], true) . ' msg=' . $submit['msg'];
}

// 场景2：后开表单令牌可提交先开表单（默认键共用导致跨用）
authFormReset();
$adminForm2 = authFormRun(AdminIndex::class, 'login', 'GET');
$tenantForm2 = authFormRun(TenantIndex::class, 'login', 'GET');
$tenantToken2 = authFormHiddenToken($tenantForm2['html']);
$auth2 = new \AuthFormTestAuth();
$cross = authFormRun(AdminIndex::class, 'login', 'POST', [
    'username' => 'admin', 'password' => 'secret', '__token__' => $tenantToken2,
], [], [], [], true, $auth2);
if ($cross['code'] === 1 && count($auth2->loginCalls) === 1) {
    $lines[] = '[漏洞成立] 租户登录页令牌可直接通过平台登录校验';
} elseif ($cross['code'] === 0) {
    $lines[] = '[已修复] 租户登录页令牌提交平台登录被拒绝: ' . $cross['msg'];
} else {
    $lines[] = '[异常] code=' . var_export($cross['code'], true) . ' msg=' . $cross['msg'];
}

// 场景3：认证表单页面/失败刷新改写默认 __token__，影响注册/改密表单
authFormReset(['__token__' => $defaultToken = bin2hex(random_bytes(16))]);
$memberLogin = authFormRun(MemberUser::class, 'login', 'GET');
$afterRender = $session->get('__token__');
$lines[] = '注册页打开后的默认令牌: ' . ($afterRender === $defaultToken ? '未变化' : '已被登录页覆盖');
$lines[] = $afterRender === $defaultToken
    ? '[已修复] 会员登录页渲染不覆盖注册/改密默认令牌'
    : '[漏洞成立] 会员登录页渲染覆盖了注册/改密默认令牌';

$lines[] = '=== 复现结束 ===';
echo implode(PHP_EOL, $lines), PHP_EOL;
