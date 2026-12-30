<?php
/**
 * 回收站生成模板（recyclebin.stub）隔离校验：内存模板替换对照，不执行真实生成命令。
 * 校验四个生成入口（TP6/TP8 × 平台 command/租户 tenantcommand）生成的回收站页面：
 * 已移除无 ID 的“清空全部”（btn-destroyall）按钮；按选中 ID 永久删除、按选中 ID 还原、
 * 全部还原、权限判断（$auth->check）与表格 data-operate-* 属性均保留。
 * 不加载 .env、不连接数据库、不产生任何真实删除，仅读取模板文件并做字符串替换。
 *
 * TP6: E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/recycle-stubs/run.php
 * TP8: E:\phpstudy_pro\Extensions\php\php8.0.2nts\php.exe tests/recycle-stubs/run.php
 */

$root = dirname(__DIR__, 2);

$total = 0;
$failures = 0;

/**
 * 断言并记录用例结果。
 */
function assertCase($name, $condition)
{
    global $total, $failures;
    $total++;
    echo ($condition ? 'PASS' : 'FAIL') . '  ' . $name . PHP_EOL;
    if (!$condition) {
        $failures++;
    }
}

/**
 * 模拟 Crud::getReplacedStub 的占位符替换（回收站模板仅使用标量 controllerUrl）。
 */
function renderStub($stubPath, $controllerUrl)
{
    $stub = file_get_contents($stubPath);
    return str_replace(['{%controllerUrl%}'], [$controllerUrl], $stub);
}

$ownRepo = basename($root);
$labels = ['rocket-admin' => 'TP6', 'tp8-fastadmin' => 'TP8'];
if (!isset($labels[$ownRepo])) {
    fwrite(STDERR, "无法识别仓库目录: {$root}\n");
    exit(1);
}
$ownLabel = $labels[$ownRepo];
$siblingLabel = $ownLabel === 'TP6' ? 'TP8' : 'TP6';
$siblingRoot = dirname($root) . DIRECTORY_SEPARATOR . ($ownRepo === 'rocket-admin' ? 'tp8-fastadmin' : 'rocket-admin');

$entries = [
    $ownLabel . ' 平台 command'          => $root . '/app/admin/command/Crud/stubs/recyclebin.stub',
    $ownLabel . ' 租户 tenantcommand'    => $root . '/app/admin/tenantcommand/Crud/stubs/recyclebin.stub',
    $siblingLabel . ' 平台 command'      => $siblingRoot . '/app/admin/command/Crud/stubs/recyclebin.stub',
    $siblingLabel . ' 租户 tenantcommand' => $siblingRoot . '/app/admin/tenantcommand/Crud/stubs/recyclebin.stub',
];

$controllerUrl = 'user/user';
$rendered = [];

echo '=== 回收站生成模板 recyclebin.stub 隔离校验 ===' . PHP_EOL;

foreach ($entries as $label => $stubPath) {
    assertCase("[{$label}] 模板文件存在且可读", is_file($stubPath));
    if (!is_file($stubPath)) {
        continue;
    }
    $raw = file_get_contents($stubPath);
    $html = renderStub($stubPath, $controllerUrl);
    $rendered[$label] = $html;

    assertCase("[{$label}] 已移除无 ID 的清空全部按钮（btn-destroyall）", strpos($html, 'btn-destroyall') === false);
    assertCase("[{$label}] 已移除 Destroy all 文案", strpos($html, 'Destroy all') === false);
    assertCase("[{$label}] 占位符 {%controllerUrl%} 已全部替换", strpos($html, '{%controllerUrl%}') === false && strpos($html, $controllerUrl) !== false);
    assertCase("[{$label}] 保留按选中 ID 永久删除按钮（btn-multi data-action=destroy）", strpos($html, 'btn-danger btn-multi') !== false && strpos($html, 'data-action="destroy"') !== false && strpos($html, $controllerUrl . '/destroy') !== false);
    assertCase("[{$label}] 保留按选中 ID 还原按钮（btn-multi data-action=restore）", strpos($html, 'btn-info btn-multi') !== false && strpos($html, 'data-action="restore"') !== false && strpos($html, $controllerUrl . '/restore') !== false);
    assertCase("[{$label}] 保留全部还原按钮（btn-restoreall）", strpos($html, 'btn-restoreall') !== false && strpos($html, 'Restore all') !== false);
    assertCase("[{$label}] 保留 destroy 权限判断（auth->check 两处）", substr_count($html, "\$auth->check('" . $controllerUrl . "/destroy')") === 2);
    assertCase("[{$label}] 保留 restore 权限判断（auth->check 三处）", substr_count($html, "\$auth->check('" . $controllerUrl . "/restore')") === 3);
    assertCase("[{$label}] 保留表格 data-operate-destroy / data-operate-restore", strpos($html, 'data-operate-destroy') !== false && strpos($html, 'data-operate-restore') !== false);
    assertCase("[{$label}] 模板保留 CRLF 换行", substr_count($raw, "\n") === substr_count($raw, "\r\n"));
    assertCase("[{$label}] 模板为合法 UTF-8", preg_match('//u', $raw) === 1);
}

// 四份生成结果两两对照：同一占位符输入下必须逐字节一致。
$names = array_keys($rendered);
for ($i = 0; $i < count($names); $i++) {
    for ($j = $i + 1; $j < count($names); $j++) {
        assertCase("[对照] {$names[$i]} 与 {$names[$j]} 生成结果一致", $rendered[$names[$i]] === $rendered[$names[$j]]);
    }
}

echo '=== 结果：' . ($total - $failures) . '/' . $total . ' 通过，' . $failures . ' 失败 ===' . PHP_EOL;
exit($failures > 0 ? 1 : 0);
