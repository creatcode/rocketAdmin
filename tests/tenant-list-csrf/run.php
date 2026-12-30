<?php

/**
 * 租户列表删除/批量操作 CSRF 全套断言（隔离桩环境，不连接数据库、不加载实际 .env、无真实写入）。
 * 覆盖：POST体命名令牌为准、仅头有效/错误体+正确头/仅查询串拒绝且无写入、正确体可刷新、
 *       缺令牌/错误/旧令牌拒绝无副作用、单条与批量、GET拒绝、业务校验保留、权限隔离保留。
 * 运行：E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/tenant-list-csrf/run.php
 */

require __DIR__ . '/bootstrap.php';

use app\admin\controller\tenant\Category;
use app\admin\controller\tenant\Grant;
use app\admin\controller\tenant\Package;
use app\admin\controller\tenant\Rule;

$lines = [];
$passed = 0;
$failed = 0;

/**
 * 断言并记录结果
 */
function tl_check($cond, $desc)
{
    global $passed, $failed, $lines;
    if ($cond) {
        $passed++;
        $lines[] = '[PASS] ' . $desc;
    } else {
        $failed++;
        $lines[] = '[FAIL] ' . $desc;
    }
}

/**
 * 生成测试令牌值
 */
function tl_newtoken()
{
    return bin2hex(random_bytes(16));
}

$lines[] = '=== 租户列表 CSRF 断言套件 ===';

// ---------- 框架事实：checkToken 的头优先与 param 合并，不能单独依赖 ----------
$sessionFact = new \TenantListTestSession();
$tokenFact = tl_newtoken();
$sessionFact->set(TL_TOKEN_CATEGORY, $tokenFact);
$reqFact = \tenantListRequest($sessionFact, 'POST', [], [], ['x-csrf-token' => $tokenFact]);
tl_check($reqFact->header('X-CSRF-TOKEN') === $tokenFact, '框架事实: 请求头 X-CSRF-TOKEN 可读取');
tl_check($reqFact->checkToken(TL_TOKEN_CATEGORY, $reqFact->param()) === true, '框架事实: POST 仅携带匹配令牌头即可通过 checkToken（无POST体令牌）');

$sessionFact2 = new \TenantListTestSession();
$sessionFact2->set(TL_TOKEN_CATEGORY, $tokenFact);
$reqFact2 = \tenantListRequest($sessionFact2, 'POST', [TL_TOKEN_CATEGORY => 'wrong-body-token'], [], ['x-csrf-token' => $tokenFact]);
tl_check($reqFact2->checkToken(TL_TOKEN_CATEGORY, $reqFact2->param()) === true, '框架事实: 错误POST体令牌+正确请求头仍可通过 checkToken');

$sessionFact3 = new \TenantListTestSession();
$sessionFact3->set(TL_TOKEN_CATEGORY, $tokenFact);
$reqFact3 = \tenantListRequest($sessionFact3, 'POST', [], [TL_TOKEN_CATEGORY => $tokenFact]);
tl_check($reqFact3->checkToken(TL_TOKEN_CATEGORY, $reqFact3->param()) === true, '框架事实: 令牌仅出现在查询串时经 param() 合并可通过 checkToken');

$reqFact4 = \tenantListRequest(new \TenantListTestSession(), 'GET', [], [], []);
tl_check($reqFact4->checkToken(TL_TOKEN_CATEGORY, $reqFact4->param()) === true, '框架事实: GET 请求 checkToken 直接放行（因此 del/multi 必须先拒绝非POST）');

// ---------- Category：del ----------
\TenantListCsrfState::reset();
$session = new \TenantListTestSession();
$t0 = \tenantListRenderIndex(Category::class, $session)['view']->assigned['indexToken'];
tl_seed('tenant_category', ['id' => 5, 'name' => '类别5']);
tl_seed('tenant_category', ['id' => 6, 'name' => '类别6']);
tl_seed('tenant_category', ['id' => 7, 'name' => '类别7']);

// C1 GET 拒绝且不消费令牌
$r = \tenantListRun(Category::class, $session, 'GET', 'del', ['ids' => '5'], [], [], true);
tl_check($r['code'] === 0 && $r['msg'] !== '', 'C1 GET tenant.category/del 被拒绝');
tl_check(\TenantListCsrfState::$deletes === [], 'C1 GET 删除无副作用');
tl_check($session->get(TL_TOKEN_CATEGORY) === $t0, 'C1 GET 不轮换会话令牌');

// C2 POST 缺令牌拒绝、无副作用、失败响应携带新令牌并已写入会话
$r = \tenantListRun(Category::class, $session, 'POST', 'del', ['ids' => '5'], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'C2 POST 缺令牌被拒绝');
tl_check(\TenantListCsrfState::$deletes === [], 'C2 缺令牌删除无副作用');
$newToken = $r['data'][TL_TOKEN_CATEGORY] ?? '';
tl_check(is_string($newToken) && $newToken !== '' && $newToken !== $t0, 'C2 失败响应携带可恢复的新令牌');
tl_check($session->get(TL_TOKEN_CATEGORY) === $newToken && preg_match('/^[0-9a-f]{64}$/', $newToken), 'C2 会话令牌已轮换为64位随机值');

// C3 仅查询串令牌拒绝
$t1 = \tenantListRenderIndex(Category::class, $session)['view']->assigned['indexToken'];
$r = \tenantListRun(Category::class, $session, 'POST', 'del', [], [TL_TOKEN_CATEGORY => $t1], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'C3 仅查询串令牌被拒绝');
tl_check(\TenantListCsrfState::$deletes === [], 'C3 仅查询串删除无副作用');

// C4 仅请求头有效令牌拒绝
$t2 = \tenantListRenderIndex(Category::class, $session)['view']->assigned['indexToken'];
$r = \tenantListRun(Category::class, $session, 'POST', 'del', ['ids' => '5'], [], ['x-csrf-token' => $t2], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'C4 仅请求头令牌被拒绝（POST体为准）');
tl_check(\TenantListCsrfState::$deletes === [], 'C4 仅请求头删除无副作用');

// C5 错误体令牌+正确请求头拒绝
$t3 = \tenantListRenderIndex(Category::class, $session)['view']->assigned['indexToken'];
$r = \tenantListRun(Category::class, $session, 'POST', 'del', ['ids' => '5', TL_TOKEN_CATEGORY => 'wrong'], [], ['x-csrf-token' => $t3], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'C5 错误体令牌+正确请求头被拒绝');
tl_check(\TenantListCsrfState::$deletes === [], 'C5 错误体删除无副作用');

// C6 正确POST体令牌删除单条成功，会话令牌轮换
$t4 = \tenantListRenderIndex(Category::class, $session)['view']->assigned['indexToken'];
$r = \tenantListRun(Category::class, $session, 'POST', 'del', ['ids' => '5', TL_TOKEN_CATEGORY => $t4], [], [], true);
tl_check($r['code'] === 1, 'C6 正确POST体令牌删除单条成功');
tl_check(\TenantListCsrfState::$deletes === [['tenant_category', 5]], 'C6 仅删除目标记录');
tl_check($session->get(TL_TOKEN_CATEGORY) !== $t4 && preg_match('/^[0-9a-f]{64}$/', (string)$session->get(TL_TOKEN_CATEGORY)), 'C6 成功后会话令牌已轮换');

// C7 旧令牌拒绝（页面令牌在首次删除后已被轮换，重放旧令牌）
$r = \tenantListRun(Category::class, $session, 'POST', 'del', ['ids' => '6', TL_TOKEN_CATEGORY => $t4], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'C7 旧令牌重放被拒绝');
tl_check(\TenantListCsrfState::$deletes === [['tenant_category', 5]], 'C7 旧令牌删除无副作用');

// C8 正确刷新后的令牌删除多条（批量）
$t5 = $session->get(TL_TOKEN_CATEGORY);
$r = \tenantListRun(Category::class, $session, 'POST', 'del', ['ids' => '6,7', TL_TOKEN_CATEGORY => $t5], [], [], true);
tl_check($r['code'] === 1, 'C8 刷新后令牌批量删除成功');
tl_check(\TenantListCsrfState::$deletes === [['tenant_category', 5], ['tenant_category', 6], ['tenant_category', 7]], 'C8 批量删除两条记录');

// C9 业务校验保留：类别仍被租户使用时即使令牌正确也拒绝
\TenantListCsrfState::reset();
$session9 = new \TenantListTestSession();
\tenantListRenderIndex(Category::class, $session9);
tl_seed('tenant_category', ['id' => 8, 'name' => '在用类别']);
tl_seed('tenant_shop', ['id' => 1, 'cate_id' => 8]);
$r = \tenantListRun(Category::class, $session9, 'POST', 'del', ['ids' => '8', TL_TOKEN_CATEGORY => $session9->get(TL_TOKEN_CATEGORY)], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], '类别已被租户使用') !== false, 'C9 类别被租户使用时业务校验拒绝');
tl_check(\TenantListCsrfState::$deletes === [], 'C9 业务拒绝删除无副作用');

// C10 列表渲染生成令牌、AJAX列表不轮换
\TenantListCsrfState::reset();
$session10 = new \TenantListTestSession();
$render = \tenantListRenderIndex(Category::class, $session10);
$pageToken = $render['view']->assigned['indexToken'] ?? '';
tl_check(preg_match('/^[0-9a-f]{64}$/', (string)$pageToken) === 1, 'C10 列表页渲染生成64位随机令牌');
tl_check($session10->get(TL_TOKEN_CATEGORY) === $pageToken, 'C10 渲染令牌与会话存储一致');
$r = \tenantListRun(Category::class, $session10, 'GET', 'index', [], [], [], true);
tl_check($session10->get(TL_TOKEN_CATEGORY) === $pageToken, 'C10 AJAX列表请求不轮换页面令牌');

// 两个页面交替提交，已消费的令牌不得重放，切号后不得沿用。
\TenantListCsrfState::reset();
$tabs = new \TenantListTestSession();
$tabs->set('admin', ['id' => 1, 'token' => 'account-a']);
foreach ([81, 82, 83, 84] as $id) {
    tl_seed('tenant_category', ['id' => $id, 'name' => '类别' . $id]);
}
$tabA = \tenantListRenderIndex(Category::class, $tabs)['view']->assigned['indexToken'];
$tabB = \tenantListRenderIndex(Category::class, $tabs)['view']->assigned['indexToken'];
$remove = static function ($id, $token) use ($tabs) {
    return \tenantListRun(Category::class, $tabs, 'POST', 'del', ['ids' => (string)$id, TL_TOKEN_CATEGORY => $token])['code'];
};
tl_check($tabA !== $tabB && $remove(81, $tabA) === 1, '后开页面不影响先开页面');
$nextA = $tabs->get(TL_TOKEN_CATEGORY);
tl_check($remove(82, $tabA) === 0 && count(\TenantListCsrfState::$deletes) === 1, '跨页重放无副作用');
tl_check($remove(82, $tabB) === 1 && $remove(83, $nextA) === 1, '拒绝重放后两个页面仍可交替操作');
$previous = $tabs->get(TL_TOKEN_CATEGORY);
$tabs->set('admin', ['id' => 2, 'token' => 'account-b']);
tl_check($remove(84, $previous) === 0 && count(\TenantListCsrfState::$deletes) === 3, '切换身份后拒绝旧列表操作');
for ($i = 0; $i < 17; $i++) {
    $page = \tenantListRenderIndex(Category::class, $tabs)['view']->assigned['indexToken'];
    if ($i === 0) {
        $oldest = $page;
    }
}
tl_check($remove(84, $oldest) === 0 && $remove(84, $page) === 1, '有界列表令牌淘汰最早页面并保留最新页面');

// 切号后拒绝旧页面连续操作，不给旧页面补发新身份令牌，也不影响新页面。
foreach (['切号', '新会话', '新账号已打开列表', '同账号重登'] as $mode) {
    \TenantListCsrfState::reset();
    $session = new \TenantListTestSession();
    $session->set('admin', ['id' => 1, 'token' => 'login-a']);
    $oldToken = \tenantListRenderIndex(Category::class, $session)['view']->assigned['indexToken'];
    if ($mode === '新会话') {
        $session = new \TenantListTestSession();
    }
    $session->set('admin', ['id' => $mode === '同账号重登' ? 1 : 2, 'token' => 'login-b']);
    if ($mode === '新账号已打开列表') {
        \tenantListRenderIndex(Category::class, $session);
    }
    $before = $session->all();
    foreach ([91, 92] as $id) {
        tl_seed('tenant_category', ['id' => $id, 'name' => '类别' . $id]);
        $r = \tenantListRun(Category::class, $session, 'POST', 'del', ['ids' => (string)$id, TL_TOKEN_CATEGORY => $oldToken]);
        tl_check($r['code'] === 0 && ($r['data']['list_page_expired'] ?? false) === true
            && !isset($r['data'][TL_TOKEN_CATEGORY]), $mode . ' 旧页面不获取新身份令牌 ' . $id);
        $oldToken = $r['data'][TL_TOKEN_CATEGORY] ?? $oldToken;
    }
    tl_check($session->all() === $before && \TenantListCsrfState::$deletes === [], $mode . ' 两次旧请求无写入且当前会话不变');
    $newPage = $mode === '新账号已打开列表' ? $before[TL_TOKEN_CATEGORY]
        : \tenantListRenderIndex(Category::class, $session)['view']->assigned['indexToken'];
    $r = \tenantListRun(Category::class, $session, 'POST', 'del', ['ids' => '92', TL_TOKEN_CATEGORY => $newPage]);
    tl_check($r['code'] === 1 && \TenantListCsrfState::$deletes === [['tenant_category', 92]], $mode . ' 新页面仍可正常操作');
}

// 旧会话只剩单个令牌，缺少所属身份记录时不能自动认领。
\TenantListCsrfState::reset();
$unbound = new \TenantListTestSession();
$unbound->set('admin', ['id' => 2, 'token' => 'login-b']);
$unbound->set(TL_TOKEN_CATEGORY, $orphan = bin2hex(random_bytes(32)));
tl_seed('tenant_category', ['id' => 93, 'name' => '类别93']);
$r = \tenantListRun(Category::class, $unbound, 'POST', 'del', ['ids' => '93', TL_TOKEN_CATEGORY => $orphan]);
tl_check($r['code'] === 0 && !empty($r['data']['list_page_expired']) && !isset($r['data'][TL_TOKEN_CATEGORY])
    && \TenantListCsrfState::$deletes === [], '没有身份记录的旧令牌不能执行操作或换取新令牌');

// C11 正确令牌连续删除（连续刷新）
\TenantListCsrfState::reset();
$session11 = new \TenantListTestSession();
tl_seed('tenant_category', ['id' => 21, 'name' => '类别21']);
tl_seed('tenant_category', ['id' => 22, 'name' => '类别22']);
$render = \tenantListRenderIndex(Category::class, $session11);
$tokenA = $render['view']->assigned['indexToken'];
$r = \tenantListRun(Category::class, $session11, 'POST', 'del', ['ids' => '21', TL_TOKEN_CATEGORY => $tokenA], [], [], true);
$tokenB = $session11->get(TL_TOKEN_CATEGORY);
tl_check($r['code'] === 1 && $tokenB !== $tokenA, 'C11 第一次删除成功并轮换令牌');
$r = \tenantListRun(Category::class, $session11, 'POST', 'del', ['ids' => '22', TL_TOKEN_CATEGORY => $tokenB], [], [], true);
tl_check($r['code'] === 1 && $session11->get(TL_TOKEN_CATEGORY) !== $tokenB, 'C11 刷新后的令牌可继续删除并再次轮换');

// C12-C14 Category multi（继承入口）
\TenantListCsrfState::reset();
$session12 = new \TenantListTestSession();
\tenantListRenderIndex(Category::class, $session12);
tl_seed('tenant_category', ['id' => 31, 'status' => 'normal']);
tl_seed('tenant_category', ['id' => 32, 'status' => 'normal']);
$r = \tenantListRun(Category::class, $session12, 'POST', 'multi', ['ids' => '31', 'params' => 'status=hidden'], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'C12 multi 缺令牌被拒绝');
tl_check(\TenantListCsrfState::$saves === [], 'C12 multi 缺令牌无写入');
$r = \tenantListRun(Category::class, $session12, 'POST', 'multi', ['ids' => '31', 'params' => 'status=hidden', TL_TOKEN_CATEGORY => $session12->get(TL_TOKEN_CATEGORY)], [], [], true);
tl_check($r['code'] === 1 && \TenantListCsrfState::$saves === [['tenant_category', 31, ['status' => 'hidden']]], 'C13 multi 正确令牌批量更新成功');
$r = \tenantListRun(Category::class, $session12, 'POST', 'multi', ['ids' => '32', 'params' => 'name=越权修改', TL_TOKEN_CATEGORY => $session12->get(TL_TOKEN_CATEGORY)], [], [], true, new \TenantListFakeAuth(false));
tl_check($r['code'] === 0 && strpos($r['msg'], 'permission') !== false, 'C14 非超管 multi 越权字段被拒绝（权限隔离保留）');

// ---------- Rule：del（Tree子级扩展）+ multi ----------
\TenantListCsrfState::reset();
$ruleRows = [
    ['id' => 40, 'pid' => 0, 'ismenu' => 1, 'status' => 'normal', 'title' => '菜单40'],
    ['id' => 41, 'pid' => 40, 'ismenu' => 0, 'status' => 'normal', 'title' => '子节点41'],
    ['id' => 42, 'pid' => 0, 'ismenu' => 1, 'status' => 'normal', 'title' => '菜单42'],
];
$sessionR = new \TenantListTestSession();
\tenantListRenderIndex(Rule::class, $sessionR);
foreach ($ruleRows as $row) {
    tl_seed('tenant_auth_rule', $row);
}

// R1 缺令牌
$r = \tenantListRun(Rule::class, $sessionR, 'POST', 'del', ['ids' => '40'], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'R1 rule/del 缺令牌被拒绝');
tl_check(\TenantListCsrfState::$deletes === [], 'R1 rule/del 缺令牌无副作用');

// R2-R4 头/查询串/错误体+正确头
$rt = \tenantListRenderIndex(Rule::class, $sessionR)['view']->assigned['indexToken'];
$r = \tenantListRun(Rule::class, $sessionR, 'POST', 'del', ['ids' => '40'], [], ['x-csrf-token' => $rt], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'R2 rule/del 仅请求头令牌被拒绝');
\TenantListCsrfState::$deletes = [];
$rt = \tenantListRenderIndex(Rule::class, $sessionR)['view']->assigned['indexToken'];
$r = \tenantListRun(Rule::class, $sessionR, 'POST', 'del', [], [TL_TOKEN_RULE => $rt], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'R3 rule/del 仅查询串令牌被拒绝');
$rt = \tenantListRenderIndex(Rule::class, $sessionR)['view']->assigned['indexToken'];
$r = \tenantListRun(Rule::class, $sessionR, 'POST', 'del', ['ids' => '40', TL_TOKEN_RULE => 'wrong'], [], ['x-csrf-token' => $rt], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'R4 rule/del 错误体+正确请求头被拒绝');
tl_check(\TenantListCsrfState::$deletes === [], 'R2-R4 rule/del 拒绝均无副作用');

// R5 正确令牌删除含Tree子级扩展与缓存清理
\TenantListCsrfState::reset();
$sessionR = new \TenantListTestSession();
\tenantListRenderIndex(Rule::class, $sessionR);
foreach ($ruleRows as $row) {
    tl_seed('tenant_auth_rule', $row);
}
\util\Tree::instance()->init($ruleRows);
$rt = \tenantListRenderIndex(Rule::class, $sessionR)['view']->assigned['indexToken'];
$r = \tenantListRun(Rule::class, $sessionR, 'POST', 'del', ['ids' => '40', TL_TOKEN_RULE => $rt], [], [], true);
tl_check($r['code'] === 1, 'R5 rule/del 正确令牌删除成功');
$deletedIds = array_map(static function ($item) {
    return $item[1];
}, \TenantListCsrfState::$deletes);
sort($deletedIds);
tl_check($deletedIds === [40, 41], 'R5 Tree子级随父级一并删除（业务行为保留）');
tl_check(\TenantListCsrfState::$cacheDeletes === ['__tenant_menu__'], 'R5 菜单缓存按原逻辑清理');

// R6 旧令牌重放拒绝
$r = \tenantListRun(Rule::class, $sessionR, 'POST', 'del', ['ids' => '42', TL_TOKEN_RULE => $rt], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'R6 rule/del 旧令牌重放被拒绝');
$deletedIds = array_map(static function ($item) {
    return $item[1];
}, \TenantListCsrfState::$deletes);
tl_check(!in_array(42, $deletedIds, true), 'R6 旧令牌删除无副作用');

// R7 菜单仍被套餐/授权引用时业务拒绝
\TenantListCsrfState::reset();
$sessionR7 = new \TenantListTestSession();
foreach ($ruleRows as $row) {
    tl_seed('tenant_auth_rule', $row);
}
\util\Tree::instance()->init($ruleRows);
\TenantListCsrfState::$dbTables['tenant_package_rule'] = [['rule_id' => 40]];
$rt = \tenantListRenderIndex(Rule::class, $sessionR7)['view']->assigned['indexToken'];
$r = \tenantListRun(Rule::class, $sessionR7, 'POST', 'del', ['ids' => '40', TL_TOKEN_RULE => $rt], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], '菜单仍被套餐或增值授权使用') !== false, 'R7 菜单被套餐引用时业务校验拒绝');
tl_check(\TenantListCsrfState::$deletes === [], 'R7 业务拒绝删除无副作用');

// R8-R9 rule multi（状态切换）
\TenantListCsrfState::reset();
$sessionR8 = new \TenantListTestSession();
\tenantListRenderIndex(Rule::class, $sessionR8);
tl_seed('tenant_auth_rule', ['id' => 50, 'pid' => 0, 'ismenu' => 1, 'status' => 'normal', 'title' => '规则50']);
$r = \tenantListRun(Rule::class, $sessionR8, 'POST', 'multi', ['ids' => '50', 'params' => 'status=hidden'], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'R8 rule/multi 缺令牌被拒绝');
tl_check(\TenantListCsrfState::$saves === [], 'R8 rule/multi 缺令牌无写入');
$r = \tenantListRun(Rule::class, $sessionR8, 'POST', 'multi', ['ids' => '50', 'params' => 'status=hidden', TL_TOKEN_RULE => $sessionR8->get(TL_TOKEN_RULE)], [], [], true);
tl_check($r['code'] === 1 && \TenantListCsrfState::$saves === [['tenant_auth_rule', 50, ['status' => 'hidden']]], 'R9 rule/multi 正确令牌批量更新成功');

// R10 rule 列表渲染令牌与AJAX不轮换
\TenantListCsrfState::reset();
$sessionR10 = new \TenantListTestSession();
$render = \tenantListRenderIndex(Rule::class, $sessionR10);
$pageToken = $render['view']->assigned['indexToken'] ?? '';
tl_check(preg_match('/^[0-9a-f]{64}$/', (string)$pageToken) === 1, 'R10 rule 列表页渲染生成独立令牌');
$ruleController = \tenantListMakeController(Rule::class, \tenantListRequest($sessionR10, 'GET', [], [], [], true), new \TenantListFakeAuth(true), null, new \app\admin\model\TenantAuthRule());
$rp = new \ReflectionProperty($ruleController, 'rulelist');
$rp->setAccessible(true);
$rp->setValue($ruleController, [['id' => 40, 'title' => 'x']]);
$rAjax = \tenantListInvoke($ruleController, 'index');
tl_check(($rAjax['raw']['total'] ?? null) === 1, 'R10 rule AJAX列表返回树形数据');
tl_check($sessionR10->get(TL_TOKEN_RULE) === $pageToken, 'R10 rule AJAX列表不轮换页面令牌');

// ---------- Package：del + multi ----------
\TenantListCsrfState::reset();
$sessionP = new \TenantListTestSession();
\tenantListRenderIndex(Package::class, $sessionP);
tl_seed('tenant_package', ['id' => 60, 'name' => '套餐60']);
tl_seed('tenant_package_rule', ['id' => 1, 'pid' => 0]);
$r = \tenantListRun(Package::class, $sessionP, 'POST', 'del', ['ids' => '60'], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'P1 package/del 缺令牌被拒绝');
tl_check(\TenantListCsrfState::$destroys === [] && \TenantListCsrfState::$deletes === [], 'P1 package/del 缺令牌无副作用');

\TenantListCsrfState::reset();
$sessionP = new \TenantListTestSession();
tl_seed('tenant_package', ['id' => 60, 'name' => '套餐60']);
tl_seed('tenant_package_rule', ['id' => 1, 'package_id' => 60, 'rule_id' => 40]);
$render = \tenantListRenderIndex(Package::class, $sessionP);
$pageToken = $render['view']->assigned['indexToken'];
tl_check(preg_match('/^[0-9a-f]{64}$/', (string)$pageToken) === 1, 'P2 package 列表页渲染生成独立令牌');
$r = \tenantListRun(Package::class, $sessionP, 'POST', 'del', ['ids' => '60', TL_TOKEN_PACKAGE => $pageToken], [], [], true);
tl_check($r['code'] === 1, 'P2 package/del 正确令牌删除成功');
tl_check(\TenantListCsrfState::$destroys === [60], 'P2 套餐记录被删除');
tl_check(\TenantListCsrfState::$deletes === [['tenant_package_rule', 1]], 'P2 套餐规则关联按原逻辑清理');
tl_check($sessionP->get(TL_TOKEN_PACKAGE) !== $pageToken, 'P2 成功后令牌已轮换');

// P3 旧令牌重放
$r = \tenantListRun(Package::class, $sessionP, 'POST', 'del', ['ids' => '60', TL_TOKEN_PACKAGE => $pageToken], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'P3 package/del 旧令牌重放被拒绝');

// P4 业务校验保留：套餐被租户使用
\TenantListCsrfState::reset();
$sessionP4 = new \TenantListTestSession();
\tenantListRenderIndex(Package::class, $sessionP4);
tl_seed('tenant_package', ['id' => 61]);
tl_seed('tenant_shop', ['id' => 1, 'package_id' => 61]);
$r = \tenantListRun(Package::class, $sessionP4, 'POST', 'del', ['ids' => '61', TL_TOKEN_PACKAGE => $sessionP4->get(TL_TOKEN_PACKAGE)], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], '套餐已被租户使用') !== false, 'P4 套餐被租户使用时业务校验拒绝');
tl_check(\TenantListCsrfState::$destroys === [], 'P4 业务拒绝删除无副作用');

// 批次中存在默认套餐、失效 ID 或错误格式时不得部分删除。
\TenantListCsrfState::reset();
$sessionDefaults = new \TenantListTestSession();
\tenantListRenderIndex(Package::class, $sessionDefaults);
tl_seed('tenant_package', ['id' => 70]);
tl_seed('tenant_package', ['id' => 71]);
tl_seed('tenant_category', ['id' => 9, 'default_package_id' => 71]);
foreach (['70,71' => '默认套餐', '70,72' => 'No Results', '70a' => 'Invalid parameters'] as $ids => $message) {
    $r = \tenantListRun(Package::class, $sessionDefaults, 'POST', 'del', ['ids' => $ids, TL_TOKEN_PACKAGE => $sessionDefaults->get(TL_TOKEN_PACKAGE)], [], [], true);
    tl_check($r['code'] === 0 && strpos($r['msg'], $message) !== false && !\TenantListCsrfState::$destroys, '套餐整批拒绝 ' . $ids);
}

// P5-P6 package multi
\TenantListCsrfState::reset();
$sessionP5 = new \TenantListTestSession();
\tenantListRenderIndex(Package::class, $sessionP5);
tl_seed('tenant_package', ['id' => 62, 'status' => 'normal']);
$r = \tenantListRun(Package::class, $sessionP5, 'POST', 'multi', ['ids' => '62', 'params' => 'status=hidden'], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'P5 package/multi 缺令牌被拒绝');
tl_check(\TenantListCsrfState::$saves === [], 'P5 package/multi 缺令牌无写入');
$r = \tenantListRun(Package::class, $sessionP5, 'POST', 'multi', ['ids' => '62', 'params' => 'status=hidden', TL_TOKEN_PACKAGE => $sessionP5->get(TL_TOKEN_PACKAGE)], [], [], true);
tl_check($r['code'] === 1 && \TenantListCsrfState::$saves === [['tenant_package', 62, ['status' => 'hidden']]], 'P6 package/multi 正确令牌批量更新成功');

// ---------- Grant：del（继承入口）+ multi ----------
\TenantListCsrfState::reset();
$sessionG = new \TenantListTestSession();
\tenantListRenderIndex(Grant::class, $sessionG);
tl_seed('tenant_rule_grant', ['id' => 70, 'shop_id' => 1, 'rule_id' => 40, 'status' => 'normal']);
$r = \tenantListRun(Grant::class, $sessionG, 'POST', 'del', ['ids' => '70'], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'G1 grant/del 缺令牌被拒绝');
tl_check(\TenantListCsrfState::$deletes === [], 'G1 grant/del 缺令牌无副作用');

\TenantListCsrfState::reset();
$sessionG = new \TenantListTestSession();
tl_seed('tenant_rule_grant', ['id' => 70, 'shop_id' => 1, 'rule_id' => 40, 'status' => 'normal']);
tl_seed('tenant_rule_grant', ['id' => 71, 'shop_id' => 1, 'rule_id' => 42, 'status' => 'normal']);
$render = \tenantListRenderIndex(Grant::class, $sessionG);
$gt = $render['view']->assigned['indexToken'];
tl_check(preg_match('/^[0-9a-f]{64}$/', (string)$gt) === 1, 'G2 grant 列表页渲染生成独立令牌');
$r = \tenantListRun(Grant::class, $sessionG, 'POST', 'del', ['ids' => '70', TL_TOKEN_GRANT => $gt], [], [], true);
tl_check($r['code'] === 1 && \TenantListCsrfState::$deletes === [['tenant_rule_grant', 70]], 'G2 grant/del 正确令牌单条删除成功');
// G3 错误体+正确请求头拒绝
$gt2 = $sessionG->get(TL_TOKEN_GRANT);
$r = \tenantListRun(Grant::class, $sessionG, 'POST', 'del', ['ids' => '71', TL_TOKEN_GRANT => 'wrong'], [], ['x-csrf-token' => $gt2], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'G3 grant/del 错误体+正确请求头被拒绝');
// G4 刷新令牌批量删除
$gt3 = $sessionG->get(TL_TOKEN_GRANT);
$r = \tenantListRun(Grant::class, $sessionG, 'POST', 'del', ['ids' => '71', TL_TOKEN_GRANT => $gt3], [], [], true);
tl_check($r['code'] === 1 && \TenantListCsrfState::$deletes === [['tenant_rule_grant', 70], ['tenant_rule_grant', 71]], 'G4 grant/del 刷新令牌后批量删除成功');

// G5 grant multi
\TenantListCsrfState::reset();
$sessionG5 = new \TenantListTestSession();
\tenantListRenderIndex(Grant::class, $sessionG5);
tl_seed('tenant_rule_grant', ['id' => 72, 'status' => 'normal']);
$r = \tenantListRun(Grant::class, $sessionG5, 'POST', 'multi', ['ids' => '72', 'params' => 'status=hidden'], [], [], true);
tl_check($r['code'] === 0 && strpos($r['msg'], 'Token') !== false, 'G5 grant/multi 缺令牌被拒绝');
tl_check(\TenantListCsrfState::$saves === [], 'G5 grant/multi 缺令牌无写入');
$r = \tenantListRun(Grant::class, $sessionG5, 'POST', 'multi', ['ids' => '72', 'params' => 'status=hidden', TL_TOKEN_GRANT => $sessionG5->get(TL_TOKEN_GRANT)], [], [], true);
tl_check($r['code'] === 1 && \TenantListCsrfState::$saves === [['tenant_rule_grant', 72, ['status' => 'hidden']]], 'G6 grant/multi 正确令牌批量更新成功');

/**
 * 方法伪装拒绝断言：对单个入口验证五类伪装请求均被拒绝、无写入副作用、不消费不轮换令牌。
 * 伪装请求体携带当前有效令牌，拒绝只能来自原始方法校验（method(true)），用于证明令牌未被消费。
 */
function tl_method_guard_checks($class, $tokenName, $session, $t0, $action, $targetId, $label)
{
    $body = ['ids' => (string)$targetId, $tokenName => $t0];
    if ($action === 'multi') {
        $body['params'] = 'status=hidden';
    }
    // 伪装请求若绕过守卫会深入业务流程，可能中断响应，异常同样按副作用判定
    $runRaw = function ($rawMethod, $action, array $post, array $server = []) use ($class, $session) {
        try {
            return \tenantListRunRaw($class, $session, $rawMethod, $action, $post, $server);
        } catch (\Throwable $e) {
            return ['code' => -1, 'msg' => 'EXCEPTION:' . get_class($e), 'exception' => true];
        }
    };
    // 拒绝 = 明确的 Invalid parameters 响应，或框架对异常方法的请求直接中断（业务均未执行）
    $checkRejected = function ($r, $desc) {
        $rejected = (!empty($r['exception']) && $r['exception'] === true)
            || ($r['code'] === 0 && strpos($r['msg'], 'Invalid parameters') !== false);
        tl_check($rejected, $desc);
    };
    // 原始PUT经 X-HTTP-Method-Override 伪装POST：isPost()可被绕过，必须以原始方法为准
    $r = $runRaw('PUT', $action, $body, ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST']);
    $checkRejected($r, $label . ' PUT经Override伪装POST被拒绝');
    tl_check(\TenantListCsrfState::$deletes === [] && \TenantListCsrfState::$saves === [] && \TenantListCsrfState::$destroys === [], $label . ' PUT伪装POST无写入副作用');
    tl_check($session->get($tokenName) === $t0, $label . ' PUT伪装POST不消费不轮换令牌');
    // 原始PUT经 _method 伪装POST（isPost()同样被绕过）
    $r = $runRaw('PUT', $action, array_merge(['_method' => 'POST'], $body));
    $checkRejected($r, $label . ' PUT经_method伪装POST被拒绝');
    tl_check(\TenantListCsrfState::$deletes === [] && \TenantListCsrfState::$saves === [], $label . ' PUT_method伪装POST无写入副作用');
    tl_check($session->get($tokenName) === $t0, $label . ' PUT_method伪装POST不消费令牌');
    // 原始DELETE伪装POST
    $r = $runRaw('DELETE', $action, $body, ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST']);
    $checkRejected($r, $label . ' DELETE经Override伪装POST被拒绝');
    tl_check($session->get($tokenName) === $t0, $label . ' DELETE伪装POST不消费令牌');
    // 原始GET经 _method 伪装POST
    $r = $runRaw('GET', $action, array_merge(['_method' => 'POST'], $body));
    tl_check($r['code'] === 0 && strpos($r['msg'], 'Invalid parameters') !== false, $label . ' GET经_method伪装POST被拒绝');
    tl_check($session->get($tokenName) === $t0, $label . ' GET伪装POST不消费令牌');
    // 原始POST经 _method 伪装PUT
    $r = $runRaw('POST', $action, array_merge(['_method' => 'PUT'], $body));
    tl_check($r['code'] === 0 && strpos($r['msg'], 'Invalid parameters') !== false, $label . ' POST经_method伪装PUT被拒绝');
    tl_check(\TenantListCsrfState::$deletes === [] && \TenantListCsrfState::$saves === [], $label . ' POST伪装PUT无写入副作用');
    tl_check($session->get($tokenName) === $t0, $label . ' POST伪装PUT不消费令牌');
    // 原始POST经 X-HTTP-Method-Override 伪装PUT
    $r = $runRaw('POST', $action, $body, ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'PUT']);
    tl_check($r['code'] === 0 && strpos($r['msg'], 'Invalid parameters') !== false, $label . ' POST经Override伪装PUT被拒绝');
    tl_check($session->get($tokenName) === $t0, $label . ' POST头伪装PUT不消费令牌');
}

// ---------- 方法伪装拒绝：四控制器 del/multi 八个入口，拒绝后同一令牌真实POST仍可用 ----------
// Category
\TenantListCsrfState::reset();
$sessionM = new \TenantListTestSession();
$mt0 = \tenantListRenderIndex(Category::class, $sessionM)['view']->assigned['indexToken'];
tl_seed('tenant_category', ['id' => 101, 'name' => '类别101']);
tl_seed('tenant_category', ['id' => 102, 'name' => '类别102', 'status' => 'normal']);
tl_method_guard_checks(Category::class, TL_TOKEN_CATEGORY, $sessionM, $mt0, 'del', 101, 'M1 category/del 方法伪装');
tl_method_guard_checks(Category::class, TL_TOKEN_CATEGORY, $sessionM, $mt0, 'multi', 102, 'M2 category/multi 方法伪装');
$r = \tenantListRun(Category::class, $sessionM, 'POST', 'del', ['ids' => '101', TL_TOKEN_CATEGORY => $mt0], [], [], true);
tl_check($r['code'] === 1 && \TenantListCsrfState::$deletes === [['tenant_category', 101]], 'M1 category/del 伪装拒绝后同一令牌真实POST删除成功');
$mt1 = $sessionM->get(TL_TOKEN_CATEGORY);
$r = \tenantListRun(Category::class, $sessionM, 'POST', 'multi', ['ids' => '102', 'params' => 'status=hidden', TL_TOKEN_CATEGORY => $mt1], [], [], true);
tl_check($r['code'] === 1 && \TenantListCsrfState::$saves === [['tenant_category', 102, ['status' => 'hidden']]], 'M2 category/multi 刷新令牌真实POST更新成功');

// Rule
\TenantListCsrfState::reset();
$sessionM = new \TenantListTestSession();
$mt0 = \tenantListRenderIndex(Rule::class, $sessionM)['view']->assigned['indexToken'];
tl_seed('tenant_auth_rule', ['id' => 201, 'pid' => 0, 'ismenu' => 1, 'status' => 'normal', 'title' => '规则201']);
tl_seed('tenant_auth_rule', ['id' => 202, 'pid' => 0, 'ismenu' => 1, 'status' => 'normal', 'title' => '规则202']);
\util\Tree::instance()->init(array_values(\TenantListCsrfState::tableRows('tenant_auth_rule')));
tl_method_guard_checks(Rule::class, TL_TOKEN_RULE, $sessionM, $mt0, 'del', 201, 'M3 rule/del 方法伪装');
tl_method_guard_checks(Rule::class, TL_TOKEN_RULE, $sessionM, $mt0, 'multi', 202, 'M4 rule/multi 方法伪装');
$r = \tenantListRun(Rule::class, $sessionM, 'POST', 'del', ['ids' => '201', TL_TOKEN_RULE => $mt0], [], [], true);
$deletedIds = array_map(static function ($item) {
    return $item[1];
}, \TenantListCsrfState::$deletes);
tl_check($r['code'] === 1 && $deletedIds === [201], 'M3 rule/del 伪装拒绝后同一令牌真实POST删除成功');
$mt1 = $sessionM->get(TL_TOKEN_RULE);
$r = \tenantListRun(Rule::class, $sessionM, 'POST', 'multi', ['ids' => '202', 'params' => 'status=hidden', TL_TOKEN_RULE => $mt1], [], [], true);
tl_check($r['code'] === 1 && \TenantListCsrfState::$saves === [['tenant_auth_rule', 202, ['status' => 'hidden']]], 'M4 rule/multi 刷新令牌真实POST更新成功');

// Package
\TenantListCsrfState::reset();
$sessionM = new \TenantListTestSession();
$mt0 = \tenantListRenderIndex(Package::class, $sessionM)['view']->assigned['indexToken'];
tl_seed('tenant_package', ['id' => 301, 'name' => '套餐301']);
tl_seed('tenant_package', ['id' => 302, 'name' => '套餐302', 'status' => 'normal']);
tl_method_guard_checks(Package::class, TL_TOKEN_PACKAGE, $sessionM, $mt0, 'del', 301, 'M5 package/del 方法伪装');
tl_method_guard_checks(Package::class, TL_TOKEN_PACKAGE, $sessionM, $mt0, 'multi', 302, 'M6 package/multi 方法伪装');
$r = \tenantListRun(Package::class, $sessionM, 'POST', 'del', ['ids' => '301', TL_TOKEN_PACKAGE => $mt0], [], [], true);
tl_check($r['code'] === 1 && \TenantListCsrfState::$destroys === [301], 'M5 package/del 伪装拒绝后同一令牌真实POST删除成功');
$mt1 = $sessionM->get(TL_TOKEN_PACKAGE);
$r = \tenantListRun(Package::class, $sessionM, 'POST', 'multi', ['ids' => '302', 'params' => 'status=hidden', TL_TOKEN_PACKAGE => $mt1], [], [], true);
tl_check($r['code'] === 1 && \TenantListCsrfState::$saves === [['tenant_package', 302, ['status' => 'hidden']]], 'M6 package/multi 刷新令牌真实POST更新成功');

// Grant
\TenantListCsrfState::reset();
$sessionM = new \TenantListTestSession();
$mt0 = \tenantListRenderIndex(Grant::class, $sessionM)['view']->assigned['indexToken'];
tl_seed('tenant_rule_grant', ['id' => 401, 'shop_id' => 1, 'rule_id' => 40, 'status' => 'normal']);
tl_seed('tenant_rule_grant', ['id' => 402, 'shop_id' => 1, 'rule_id' => 42, 'status' => 'normal']);
tl_method_guard_checks(Grant::class, TL_TOKEN_GRANT, $sessionM, $mt0, 'del', 401, 'M7 grant/del 方法伪装');
tl_method_guard_checks(Grant::class, TL_TOKEN_GRANT, $sessionM, $mt0, 'multi', 402, 'M8 grant/multi 方法伪装');
$r = \tenantListRun(Grant::class, $sessionM, 'POST', 'del', ['ids' => '401', TL_TOKEN_GRANT => $mt0], [], [], true);
tl_check($r['code'] === 1 && \TenantListCsrfState::$deletes === [['tenant_rule_grant', 401]], 'M7 grant/del 伪装拒绝后同一令牌真实POST删除成功');
$mt1 = $sessionM->get(TL_TOKEN_GRANT);
$r = \tenantListRun(Grant::class, $sessionM, 'POST', 'multi', ['ids' => '402', 'params' => 'status=hidden', TL_TOKEN_GRANT => $mt1], [], [], true);
tl_check($r['code'] === 1 && \TenantListCsrfState::$saves === [['tenant_rule_grant', 402, ['status' => 'hidden']]], 'M8 grant/multi 刷新令牌真实POST更新成功');

$lines[] = '=== 断言结束: ' . $passed . ' 通过, ' . $failed . ' 失败 ===';
echo implode(PHP_EOL, $lines), PHP_EOL;
exit($failed > 0 ? 1 : 0);
