<?php
// 会员权限规则大小写兼容测试：以真实 Auth::check 配内存规则夹具，覆盖改名前后、匿名、未授权、模块、操作、停用、空列表与默认 URI 等场景
require __DIR__ . '/bootstrap.php';

//被测子类：仅覆写规则数据来源并支持强制登录态，check 逻辑保持真实实现
class MemberRuleCaseAuth extends \app\common\library\Auth
{
    //内存规则夹具，字段与真实 UserRule 查询结果一致
    public array $fixtureRules = [];

    //强制设置登录态，绕过令牌与会员表
    public function forceLogined(bool $logined): void
    {
        $this->_logined = $logined;
    }

    //覆写规则来源：仅保留启用规则，等价真实查询的 status=normal 过滤
    public function getRuleList()
    {
        $enabled = [];
        foreach ($this->fixtureRules as $rule) {
            if ($rule['status'] === 'normal') {
                $enabled[] = $rule;
            }
        }
        return $enabled;
    }
}

//构造一条规则夹具
function make_rule($name, $status = 'normal')
{
    return ['id' => 1, 'pid' => 0, 'name' => $name, 'title' => '演示', 'ismenu' => 0, 'status' => $status];
}

$ruleNormal = [make_rule('api/demo/test3')];
$ruleUpper = [make_rule('API/DEMO/TEST3')];
$ruleMixed = [make_rule('Api/Demo/Test3')];

$cases = [
    ['name' => '改名前小写规则名放行', 'rules' => $ruleNormal, 'logined' => true, 'path' => 'demo/test3', 'module' => 'api', 'expect' => true],
    ['name' => '改名后全大写规则名放行', 'rules' => $ruleUpper, 'logined' => true, 'path' => 'demo/test3', 'module' => 'api', 'expect' => true],
    ['name' => '改名后混合大小写规则名放行', 'rules' => $ruleMixed, 'logined' => true, 'path' => 'demo/test3', 'module' => 'api', 'expect' => true],
    ['name' => '请求路径大写规则小写放行', 'rules' => $ruleNormal, 'logined' => true, 'path' => 'DEMO/TEST3', 'module' => 'api', 'expect' => true],
    ['name' => '点号路径大写规则放行', 'rules' => $ruleUpper, 'logined' => true, 'path' => 'demo.test3', 'module' => 'api', 'expect' => true],
    ['name' => '匿名未登录拒绝', 'rules' => $ruleNormal, 'logined' => false, 'path' => 'demo/test3', 'module' => 'api', 'expect' => false],
    ['name' => '组内无此规则拒绝', 'rules' => [make_rule('api/other/index')], 'logined' => true, 'path' => 'demo/test3', 'module' => 'api', 'expect' => false],
    ['name' => '请求属其他模块拒绝', 'rules' => $ruleNormal, 'logined' => true, 'path' => 'demo/test3', 'module' => 'index', 'expect' => false],
    ['name' => '规则属其他模块拒绝', 'rules' => [make_rule('index/demo/test3')], 'logined' => true, 'path' => 'demo/test3', 'module' => 'api', 'expect' => false],
    ['name' => '不同操作拒绝', 'rules' => $ruleNormal, 'logined' => true, 'path' => 'demo/test4', 'module' => 'api', 'expect' => false],
    ['name' => '停用规则拒绝', 'rules' => [make_rule('api/demo/test3', 'hidden')], 'logined' => true, 'path' => 'demo/test3', 'module' => 'api', 'expect' => false],
    ['name' => '空规则列表拒绝', 'rules' => [], 'logined' => true, 'path' => 'demo/test3', 'module' => 'api', 'expect' => false],
    ['name' => '默认URI经setRequestUri放行', 'rules' => $ruleNormal, 'logined' => true, 'path' => null, 'module' => 'api', 'requestUri' => 'demo/test3', 'expect' => true],
    ['name' => '默认URI默认模块放行', 'rules' => $ruleNormal, 'logined' => true, 'path' => null, 'module' => null, 'requestUri' => 'demo/test3', 'currentModule' => 'api', 'expect' => true],
    ['name' => '默认模块大写规则名放行', 'rules' => $ruleUpper, 'logined' => true, 'path' => null, 'module' => null, 'requestUri' => 'demo/test3', 'currentModule' => 'api', 'expect' => true],
    ['name' => '子串规则不放行', 'rules' => [make_rule('api/demo')], 'logined' => true, 'path' => 'demo/test3', 'module' => 'api', 'expect' => false],
    ['name' => '超集规则不放行', 'rules' => [make_rule('api/demo/test33')], 'logined' => true, 'path' => 'demo/test3', 'module' => 'api', 'expect' => false],
    ['name' => '通配符规则不放行', 'rules' => [make_rule('api/*')], 'logined' => true, 'path' => 'demo/test3', 'module' => 'api', 'expect' => false],
    ['name' => '前缀片段规则不放行', 'rules' => [make_rule('api/demo/tes')], 'logined' => true, 'path' => 'demo/test3', 'module' => 'api', 'expect' => false],
    ['name' => '规则原值保持不变', 'rules' => $ruleMixed, 'logined' => true, 'path' => 'demo/test3', 'module' => 'api', 'expect' => true, 'expectRuleName' => 'Api/Demo/Test3'],
];

$pass = 0;
$fail = 0;
foreach ($cases as $case) {
    $GLOBALS['__member_rule_case_module'] = $case['currentModule'] ?? '';
    $auth = new MemberRuleCaseAuth();
    $auth->fixtureRules = $case['rules'];
    $auth->forceLogined($case['logined']);
    if (isset($case['requestUri'])) {
        $auth->setRequestUri($case['requestUri']);
    }
    $result = $auth->check($case['path'], $case['module']);
    $ok = ($result === $case['expect']);
    //附加断言：check 不得改变规则原值
    if ($ok && isset($case['expectRuleName'])) {
        $kept = $auth->getRuleList();
        $ok = (!empty($kept) && $kept[0]['name'] === $case['expectRuleName']);
    }
    if ($ok) {
        $pass++;
        echo "[PASS] {$case['name']}\n";
    } else {
        $fail++;
        $got = var_export($result, true);
        echo "[FAIL] {$case['name']} 期望=" . var_export($case['expect'], true) . " 实际={$got}\n";
    }
}

echo "结果：通过 {$pass} / 失败 {$fail} / 共 " . count($cases) . "\n";
exit($fail > 0 ? 1 : 0);
