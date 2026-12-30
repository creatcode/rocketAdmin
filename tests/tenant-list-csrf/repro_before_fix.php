<?php

/**
 * 修复前复现：平台后台租户列表 del/multi 仅校验 POST，未校验任何 CSRF 令牌。
 * 修复后运行本脚本将显示“已修复”，用于留存原始漏洞证据。
 * 说明：所有输出在末尾统一打印，避免 CLI 下先输出后 header() 触发告警。
 * 运行：E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/tenant-list-csrf/repro_before_fix.php
 */

require __DIR__ . '/bootstrap.php';

use app\admin\controller\tenant\Category;
use app\admin\controller\tenant\Rule;

$lines = [];
$lines[] = '=== 修复前复现（隔离桩环境，不触碰真实数据） ===';

// 场景1：无任何令牌的 POST 直接删除租户类别
\TenantListCsrfState::reset();
$session = new \TenantListTestSession();
$session->set(TL_TOKEN_CATEGORY, 'seed-token-that-page-holds');
tl_seed('tenant_category', ['id' => 11, 'name' => '测试类别']);
tl_seed('tenant_category', ['id' => 12, 'name' => '测试类别2']);
$result = \tenantListRun(Category::class, $session, 'POST', 'del', ['ids' => '11'], [], [], true, new \TenantListFakeAuth(true));
$deleted = \TenantListCsrfState::$deletes;
if ($result['code'] === 1 && in_array(['tenant_category', 11], $deleted, true)) {
    $lines[] = '[漏洞成立] POST tenant.category/del 无令牌 => code=1，记录11已被删除: ' . json_encode($deleted, JSON_UNESCAPED_UNICODE);
} elseif ($result['code'] === 0 && strpos($result['msg'], 'Token') !== false) {
    $lines[] = '[已修复] POST tenant.category/del 无令牌 => 拒绝: ' . $result['msg'] . '，删除记录: ' . json_encode($deleted, JSON_UNESCAPED_UNICODE);
} else {
    $lines[] = '[异常] code=' . var_export($result['code'], true) . ' msg=' . $result['msg'] . ' deletes=' . json_encode($deleted, JSON_UNESCAPED_UNICODE);
}

// 场景2：无任何令牌的 POST 直接批量修改租户规则状态（继承自公共 trait 的 multi 入口）
\TenantListCsrfState::reset();
$session2 = new \TenantListTestSession();
$session2->set(TL_TOKEN_RULE, 'seed-token-that-page-holds');
tl_seed('tenant_auth_rule', ['id' => 21, 'pid' => 0, 'ismenu' => 1, 'status' => 'normal', 'title' => '规则21']);
$result2 = \tenantListRun(Rule::class, $session2, 'POST', 'multi', ['ids' => '21', 'params' => 'status=hidden'], [], [], true, new \TenantListFakeAuth(true));
if ($result2['code'] === 1 && \TenantListCsrfState::$saves) {
    $lines[] = '[漏洞成立] POST tenant.rule/multi 无令牌 => code=1，批量更新: ' . json_encode(\TenantListCsrfState::$saves, JSON_UNESCAPED_UNICODE);
} elseif ($result2['code'] === 0 && strpos($result2['msg'], 'Token') !== false) {
    $lines[] = '[已修复] POST tenant.rule/multi 无令牌 => 拒绝: ' . $result2['msg'] . '，更新记录: ' . json_encode(\TenantListCsrfState::$saves, JSON_UNESCAPED_UNICODE);
} else {
    $lines[] = '[异常] code=' . var_export($result2['code'], true) . ' msg=' . $result2['msg'] . ' saves=' . json_encode(\TenantListCsrfState::$saves, JSON_UNESCAPED_UNICODE);
}

$lines[] = '=== 复现结束 ===';
echo implode(PHP_EOL, $lines), PHP_EOL;
