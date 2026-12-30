<?php

/**
 * 登录/退出表单独立令牌断言套件（隔离桩环境，真实 Request/Session 令牌、模板与验证器）。
 * 覆盖：同浏览器六表单交错开页互不覆盖、跨用/默认令牌/旧令牌/缺失/错误体+正确请求头/仅查询串拒绝且无副作用、
 *       失败刷新可重试、原始与有效方法均须 POST、GET 退出仅确认、普通注册与改密默认令牌不受影响。
 * 运行：E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/auth-form-tokens/run.php
 */

require __DIR__ . '/bootstrap.php';

use app\admin\controller\Index as AdminIndex;
use app\tenant\controller\Index as TenantIndex;
use app\index\controller\User as MemberUser;

/**
 * 各认证动作配置与独立会话键
 */
function authActions()
{
    return [
        'admin_login'   => [
            'class' => AdminIndex::class, 'method' => 'login', 'kind' => 'admin',
            'key' => '__token_admin_index_login__',
            'data' => ['username' => 'admin', 'password' => 'secret'],
        ],
        'admin_logout'  => [
            'class' => AdminIndex::class, 'method' => 'logout', 'kind' => 'admin',
            'key' => '__token_admin_index_logout__',
            'data' => [],
        ],
        'tenant_login'  => [
            'class' => TenantIndex::class, 'method' => 'login', 'kind' => 'tenant',
            'key' => '__token_tenant_index_login__',
            'data' => ['username' => 'tadmin', 'password' => 'secret'],
        ],
        'tenant_logout' => [
            'class' => TenantIndex::class, 'method' => 'logout', 'kind' => 'tenant',
            'key' => '__token_tenant_index_logout__',
            'data' => [],
        ],
        'member_login'  => [
            'class' => MemberUser::class, 'method' => 'login', 'kind' => 'member',
            'key' => '__token_index_user_login__',
            'data' => ['account' => 'alice', 'password' => 'secret'],
        ],
        'member_logout' => [
            'class' => MemberUser::class, 'method' => 'logout', 'kind' => 'member',
            'key' => '__token_index_user_logout__',
            'data' => [],
        ],
    ];
}

/**
 * 发起认证动作 POST 请求
 */
function authPost($actionKey, array $post, $auth = null, array $opts = [])
{
    $actions = authActions();
    $info = $actions[$actionKey];
    $server = $opts['server'] ?? [];
    if (isset($opts['referer'])) {
        $server['HTTP_REFERER'] = $opts['referer'];
    } elseif ($info['method'] === 'logout' && !array_key_exists('referer', $opts)) {
        $server['HTTP_REFERER'] = 'http://localhost/index/logout';
    }
    return authFormRun(
        $info['class'],
        $info['method'],
        $opts['rawMethod'] ?? 'POST',
        $post,
        $opts['get'] ?? [],
        $opts['headers'] ?? [],
        $server,
        $opts['ajax'] ?? true,
        $auth
    );
}

/**
 * 携带默认业务字段与令牌发起动作请求
 */
function authPostWithToken($actionKey, $token, $auth = null, array $opts = [])
{
    $actions = authActions();
    $post = $actions[$actionKey]['data'];
    if ($token !== null) {
        $post['__token__'] = $token;
    }
    return authPost($actionKey, $post, $auth, $opts);
}

/**
 * 打开表单 GET 页面并返回隐藏域令牌
 */
function authOpenForm($actionKey, $auth = null)
{
    $actions = authActions();
    $info = $actions[$actionKey];
    $result = authFormRun($info['class'], $info['method'], 'GET', [], [], [], [], false, $auth);
    return ['result' => $result, 'token' => authFormHiddenToken($result['html'])];
}

/**
 * 读取指定动作当前会话令牌
 */
function authSessionToken($actionKey)
{
    $actions = authActions();
    return authFormSessionToken($actions[$actionKey]['key']);
}

/**
 * 从失败响应中提取刷新令牌
 */
function authResponseNewToken($actionKey, $res)
{
    $actions = authActions();
    $data = is_array($res['data']) ? $res['data'] : [];
    if ($actions[$actionKey]['method'] === 'login') {
        return isset($data['token']) ? (string)$data['token'] : '';
    }
    foreach (['__token__', 'token'] as $field) {
        if (isset($data[$field]) && is_string($data[$field]) && $data[$field] !== '') {
            return $data[$field];
        }
    }
    foreach ($res['headers'] as $name => $value) {
        if (strtolower((string)$name) === '__token__') {
            return is_array($value) ? (string)($value[0] ?? '') : (string)$value;
        }
    }
    return '';
}

/**
 * 断言响应为拒绝且认证、日志、事件无副作用
 */
function authAssertRejected($res, $auth, $actionKey, $desc)
{
    $actions = authActions();
    $kind = $actions[$actionKey]['kind'];
    $ok = $res['code'] === 0
        && $res['msg'] !== ''
        && count($auth->loginCalls) === 0
        && $auth->logoutCalls === 0
        && \AuthFormState::$adminLogTitles === []
        && \AuthFormState::$tenantLogTitles === []
        && !in_array($kind . '_login_after', \AuthFormState::$events, true)
        && !in_array($kind . '_logout_after', \AuthFormState::$events, true);
    authFormCheck($ok, $desc . ' 拒绝且无副作用');
}

/**
 * 断言会话中仅目标键被轮换，其余独立键与默认令牌保持不变
 */
function authAssertOtherTokensKeep(array $before, $targetKey, $defaultToken, $desc)
{
    $session = $GLOBALS['AuthFormSession'];
    $ok = true;
    foreach ($before as $key => $value) {
        if ($key === $targetKey || $key === '__token__') {
            continue;
        }
        if ($session->get($key) !== $value) {
            $ok = false;
            break;
        }
    }
    if ($defaultToken !== null && $session->get('__token__') !== $defaultToken) {
        $ok = false;
    }
    authFormCheck($ok, $desc . ' 其余表单令牌与默认令牌不变');
}

/**
 * 为六个动作写入随机独立令牌，返回键值映射
 */
function authSeedAllTokens(array $extra = [])
{
    $seed = $extra;
    foreach (authActions() as $info) {
        $seed[$info['key']] = bin2hex(random_bytes(32));
    }
    authFormReset($seed);
    return $seed;
}

// ==================== 1. 模板与交错开页 ====================
$defaultToken = bin2hex(random_bytes(16));
authFormReset(['__token__' => $defaultToken]);
$opened = [];
foreach (array_keys(authActions()) as $actionKey) {
    $form = authOpenForm($actionKey);
    $token = $form['token'];
    $opened[$actionKey] = $token;
    authFormCheck(strpos($form['result']['html'], 'name="__token__"') !== false, $actionKey . ' 模板保留 __token__ 隐藏字段');
    authFormCheck(strlen($token) === 64 && ctype_xdigit($token), $actionKey . ' 令牌为64位安全随机十六进制值');
    authFormCheck(authSessionToken($actionKey) === $token, $actionKey . ' 令牌写入自身独立会话键');
}
authFormCheck(count(array_unique($opened)) === 6, '六表单令牌两两不同');
$unchanged = true;
foreach ($opened as $actionKey => $token) {
    if (authSessionToken($actionKey) !== $token) {
        $unchanged = false;
    }
}
authFormCheck($unchanged, '交替打开六个表单后各自令牌均未被覆盖');
authFormCheck($GLOBALS['AuthFormSession']->get('__token__') === $defaultToken, '登录退出表单渲染不触碰默认 __token__');

// 交错提交：依次成功且互不影响
$remaining = $opened;
foreach (['admin_login', 'tenant_login', 'member_login'] as $actionKey) {
    $auth = new \AuthFormTestAuth();
    $res = authPostWithToken($actionKey, $remaining[$actionKey], $auth);
    $info = authActions()[$actionKey];
    authFormCheck($res['code'] === 1 && count($auth->loginCalls) === 1, $actionKey . ' 使用自有令牌登录成功');
    if ($info['kind'] !== 'member') {
        authFormCheck(in_array($info['kind'] . '_login_after', \AuthFormState::$events, true), $actionKey . ' 保留登录后事件');
    }
    unset($remaining[$actionKey]);
    $keep = true;
    foreach ($remaining as $otherKey => $otherToken) {
        if (authSessionToken($otherKey) !== $otherToken) {
            $keep = false;
        }
    }
    authFormCheck($keep, $actionKey . ' 成功不覆盖其他尚未提交的表单令牌');
    \AuthFormState::reset();
    $replayAuth = new \AuthFormTestAuth();
    $replay = authPostWithToken($actionKey, $opened[$actionKey], $replayAuth);
    authAssertRejected($replay, $replayAuth, $actionKey, $actionKey . ' 成功令牌重放');
}
foreach (['admin_logout', 'tenant_logout', 'member_logout'] as $actionKey) {
    \AuthFormState::reset();
    $auth = new \AuthFormTestAuth();
    $res = authPostWithToken($actionKey, $remaining[$actionKey], $auth);
    $info = authActions()[$actionKey];
    authFormCheck($res['code'] === 1 && $auth->logoutCalls === 1, $actionKey . ' 使用自有令牌退出成功');
    if ($info['kind'] === 'admin') {
        authFormCheck(in_array('admin_logout_after', \AuthFormState::$events, true) && \AuthFormState::$adminLogTitles === ['Logout'], $actionKey . ' 保留平台退出日志与事件');
    } elseif ($info['kind'] === 'tenant') {
        authFormCheck(in_array('tenant_logout_after', \AuthFormState::$events, true) && \AuthFormState::$tenantLogTitles === ['Logout'], $actionKey . ' 保留租户退出日志与事件');
    }
}
authFormCheck($GLOBALS['AuthFormSession']->get('__token__') === $defaultToken, '交错提交登录退出后默认 __token__ 保持不变');

// 同一表单重新打开后旧令牌失效，新令牌可用（后台退出 GET 改为复用，单独覆盖）
foreach (['admin_login', 'tenant_login', 'member_login', 'tenant_logout', 'member_logout'] as $actionKey) {
    authFormReset(['__token__' => $defaultToken = bin2hex(random_bytes(16))]);
    $first = authOpenForm($actionKey);
    $second = authOpenForm($actionKey);
    authFormCheck($first['token'] !== $second['token'] && authSessionToken($actionKey) === $second['token'], $actionKey . ' 重新打开刷新自有令牌');
    \AuthFormState::reset();
    $oldAuth = new \AuthFormTestAuth();
    $oldRes = authPostWithToken($actionKey, $first['token'], $oldAuth);
    authAssertRejected($oldRes, $oldAuth, $actionKey, $actionKey . ' 同表单旧令牌重放');
    $refreshed = authResponseNewToken($actionKey, $oldRes);
    $newAuth = new \AuthFormTestAuth();
    $newRes = authPostWithToken($actionKey, $refreshed, $newAuth);
    authFormCheck($refreshed !== '' && $newRes['code'] === 1, $actionKey . ' 同表单失败刷新后可重试提交成功');
}

// ==================== 1.1 后台退出 GET 复用、双标签注销与登录身份隔离 ====================
authFormReset(['__token__' => $defaultToken = bin2hex(random_bytes(16))]);
$GLOBALS['AuthFormSession']->set('admin', ['id' => 7, 'token' => 'login-token-a']);
$reuseGetAuth = new \AuthFormTestAuth();
$reuseFirst = authFormRun(AdminIndex::class, 'logout', 'GET', [], [], [], [], false, $reuseGetAuth);
$reuseSecond = authOpenForm('admin_logout');
$firstToken = authFormHiddenToken($reuseFirst['html']);
authFormCheck($reuseFirst['type'] === 'view' && $reuseGetAuth->logoutCalls === 0, 'admin_logout GET 仅确认不退出');
authFormCheck($firstToken !== '' && $reuseSecond['token'] === $firstToken && authSessionToken('admin_logout') === $firstToken, 'admin_logout 同动作 GET 复用当前有效令牌');
authFormCheck($GLOBALS['AuthFormSession']->get('__token__') === $defaultToken, 'admin_logout GET 复用不触碰默认 __token__');

// 双标签：A GET → B GET → A POST → B POST，至少一次真实注销且旧令牌失效
authFormReset();
$GLOBALS['AuthFormSession']->set('admin', ['id' => 7, 'token' => 'login-token-a']);
$tabA = authOpenForm('admin_logout');
$tabB = authOpenForm('admin_logout');
authFormCheck($tabA['token'] !== '' && $tabA['token'] === $tabB['token'], '双标签 GET 共享同一有效退出令牌');
$authA = new \AuthFormTestAuth();
$authA->isLogin = true;
$authA->id = 7;
$authA->token = 'login-token-a';
$resA = authPostWithToken('admin_logout', $tabA['token'], $authA);
authFormCheck($resA['code'] === 1 && $authA->logoutCalls === 1, '双标签 A POST 使用共享令牌真实注销一次');
authFormCheck(in_array('admin_logout_after', \AuthFormState::$events, true) && \AuthFormState::$adminLogTitles === ['Logout'], '双标签 A POST 保留退出日志与事件');
$afterA = authSessionToken('admin_logout');
authFormCheck(is_string($afterA) && $afterA !== '' && $afterA !== $tabA['token'], '双标签 A 注销后旧令牌失效并轮换');
\think\facade\Session::delete('admin');
\AuthFormState::reset();
$authB = new \AuthFormTestAuth();
$resB = authPostWithToken('admin_logout', $tabB['token'], $authB);
authAssertRejected($resB, $authB, 'admin_logout', '双标签 B POST 旧令牌');
authFormCheck($authB->logoutCalls === 0, '双标签 B POST 旧令牌不再触发注销');

// 登录身份变更：重新登录保留旧会话数据，但身份指纹变化后旧令牌被拒绝
authFormReset();
$identitySession = $GLOBALS['AuthFormSession'];
$identitySession->set('admin', ['id' => 7, 'token' => 'login-token-a']);
$identityForm = authOpenForm('admin_logout');
$identitySession->set('admin', ['id' => 7, 'token' => 'login-token-b']);
$identityAuth = new \AuthFormTestAuth();
$identityRes = authPostWithToken('admin_logout', $identityForm['token'], $identityAuth);
authAssertRejected($identityRes, $identityAuth, 'admin_logout', 'admin_logout 登录身份变更后旧令牌');
$identityNew = authResponseNewToken('admin_logout', $identityRes);
authFormCheck($identityNew !== '' && $identityNew !== $identityForm['token'] && authSessionToken('admin_logout') === $identityNew, 'admin_logout 身份变更拒绝后刷新绑定新身份的令牌');
$identityGet = authOpenForm('admin_logout');
authFormCheck($identityGet['token'] === $identityNew, 'admin_logout 身份变更后 GET 复用新身份令牌');
$identityOkAuth = new \AuthFormTestAuth();
$identityOk = authPostWithToken('admin_logout', $identityNew, $identityOkAuth);
authFormCheck($identityOk['code'] === 1 && $identityOkAuth->logoutCalls === 1, 'admin_logout 新身份使用刷新令牌退出成功');

authFormReset();
$GLOBALS['AuthFormSession']->set('admin', ['id' => 7, 'token' => 'login-token-c']);
$beforeChange = authOpenForm('admin_logout');
$GLOBALS['AuthFormSession']->set('admin', ['id' => 8, 'token' => 'login-token-d']);
$afterChange = authOpenForm('admin_logout');
authFormCheck($afterChange['token'] !== $beforeChange['token'] && authSessionToken('admin_logout') === $afterChange['token'], 'admin_logout 登录身份变更后 GET 重新生成令牌');

// 同一浏览器切换账号或重新登录后，旧退出表单不能结束新登录态。
foreach (['tenant_logout', 'member_logout'] as $actionKey) {
    foreach ([[8, 'first'], [7, 'second']] as [$id, $credential]) {
        authFormReset();
        $first = new \AuthFormTestAuth();
        $first->id = 7;
        $first->token = 'first';
        $oldForm = authOpenForm($actionKey, $first);
        $current = new \AuthFormTestAuth();
        $current->id = $id;
        $current->token = $credential;
        $denied = authPostWithToken($actionKey, $oldForm['token'], $current);
        authAssertRejected($denied, $current, $actionKey, $actionKey . ' 身份切换后拒绝旧退出表单');
        $retry = authPostWithToken($actionKey, authResponseNewToken($actionKey, $denied), $current);
        authFormCheck($retry['code'] === 1 && $current->logoutCalls === 1, $actionKey . ' 当前身份仅退出一次');
    }
}

// ==================== 2. 跨用与默认令牌拒绝 ====================
$actions = authActions();
foreach ($actions as $sourceKey => $sourceInfo) {
    foreach ($actions as $targetKey => $targetInfo) {
        if ($sourceKey === $targetKey) {
            continue;
        }
        $seed = authSeedAllTokens(['__token__' => $defaultToken = bin2hex(random_bytes(16))]);
        $before = $GLOBALS['AuthFormSession']->all();
        $auth = new \AuthFormTestAuth();
        $res = authPostWithToken($targetKey, $seed[$actions[$sourceKey]['key']], $auth);
        authAssertRejected($res, $auth, $targetKey, $sourceKey . ' 令牌用于 ' . $targetKey);
        $newToken = authResponseNewToken($targetKey, $res);
        authFormCheck($newToken !== '' && $newToken !== $seed[$targetInfo['key']] && authSessionToken($targetKey) === $newToken, $targetKey . ' 拒绝后刷新目标动作令牌');
        authAssertOtherTokensKeep($before, $targetInfo['key'], $defaultToken, $sourceKey . '->' . $targetKey);
    }
}
// 真实页面令牌跨用：后开页面令牌不能反向通过先开表单
authFormReset();
$adminForm = authOpenForm('admin_login');
$tenantForm = authOpenForm('tenant_login');
$crossAuth = new \AuthFormTestAuth();
$crossRes = authPostWithToken('admin_login', $tenantForm['token'], $crossAuth);
authAssertRejected($crossRes, $crossAuth, 'admin_login', '后开租户登录令牌提交平台登录');
authFormCheck(authSessionToken('tenant_login') === $tenantForm['token'], '跨用拒绝不破坏租户令牌');
// 默认 __token__ 不能作为认证表单令牌
foreach ($actions as $targetKey => $targetInfo) {
    $seed = authSeedAllTokens(['__token__' => $defaultToken = bin2hex(random_bytes(16))]);
    $auth = new \AuthFormTestAuth();
    $res = authPostWithToken($targetKey, $defaultToken, $auth);
    authAssertRejected($res, $auth, $targetKey, '默认__token__用于' . $targetKey);
    authFormCheck($GLOBALS['AuthFormSession']->get('__token__') === $defaultToken, $targetKey . ' 拒绝默认令牌后默认键保持不变');
}

// ==================== 3. 缺失/查询串/请求头/错误体+正确头/数组令牌 ====================
foreach ($actions as $targetKey => $targetInfo) {
    $seed = authSeedAllTokens(['__token__' => $defaultToken = bin2hex(random_bytes(16))]);
    $token = $seed[$targetInfo['key']];

    $auth = new \AuthFormTestAuth();
    $res = authPostWithToken($targetKey, null, $auth);
    authAssertRejected($res, $auth, $targetKey, $targetKey . ' 缺失POST体令牌');
    $newToken = authResponseNewToken($targetKey, $res);
    authFormCheck($newToken !== '' && authSessionToken($targetKey) === $newToken, $targetKey . ' 缺失令牌失败后刷新令牌');
    authAssertOtherTokensKeep($seed, $targetInfo['key'], $defaultToken, $targetKey . ' 缺失');

    $auth = new \AuthFormTestAuth();
    $res = authPostWithToken($targetKey, null, $auth, ['get' => ['__token__' => $seed[$targetInfo['key']]]]);
    authAssertRejected($res, $auth, $targetKey, $targetKey . ' 仅查询串令牌');
    authAssertOtherTokensKeep($seed, $targetInfo['key'], $defaultToken, $targetKey . ' 查询串');

    $auth = new \AuthFormTestAuth();
    $res = authPostWithToken($targetKey, null, $auth, ['headers' => ['x-csrf-token' => $seed[$targetInfo['key']]]]);
    authAssertRejected($res, $auth, $targetKey, $targetKey . ' 仅正确请求头令牌');
    authAssertOtherTokensKeep($seed, $targetInfo['key'], $defaultToken, $targetKey . ' 仅请求头');

    $auth = new \AuthFormTestAuth();
    $res = authPostWithToken($targetKey, 'wrong-body-token', $auth, ['headers' => ['x-csrf-token' => $seed[$targetInfo['key']]]]);
    authAssertRejected($res, $auth, $targetKey, $targetKey . ' 错误体令牌+正确请求头');
    authAssertOtherTokensKeep($seed, $targetInfo['key'], $defaultToken, $targetKey . ' 错误体头');

    $auth = new \AuthFormTestAuth();
    $res = authPostWithToken($targetKey, [$seed[$targetInfo['key']]], $auth);
    authAssertRejected($res, $auth, $targetKey, $targetKey . ' 数组格式令牌');
}

// ==================== 4. 旧令牌与失败刷新重试 ====================
foreach ($actions as $targetKey => $targetInfo) {
    authFormReset(['__token__' => $defaultToken = bin2hex(random_bytes(16))]);
    $form = authOpenForm($targetKey);
    $old = $form['token'];
    $auth = new \AuthFormTestAuth();
    $res = authPostWithToken($targetKey, 'stale-token', $auth);
    authAssertRejected($res, $auth, $targetKey, $targetKey . ' 错误令牌失败');
    $refreshed = authResponseNewToken($targetKey, $res);
    authFormCheck($refreshed !== '' && $refreshed !== $old && authSessionToken($targetKey) === $refreshed, $targetKey . ' 失败响应返回并保存刷新令牌');
    authFormCheck($GLOBALS['AuthFormSession']->get('__token__') === $defaultToken, $targetKey . ' 失败刷新不触碰默认 __token__');

    if ($targetInfo['method'] === 'login') {
        $authFail = new \AuthFormTestAuth();
        $authFail->loginResult = false;
        $authFail->error = 'Bad credentials';
        $fail = authPostWithToken($targetKey, $refreshed, $authFail);
        authFormCheck($fail['code'] === 0 && $fail['msg'] === 'Bad credentials' && count($authFail->loginCalls) === 1, $targetKey . ' 凭据错误仍保留原认证错误信息');
        $retryToken = authResponseNewToken($targetKey, $fail);
        authFormCheck($retryToken !== '' && $retryToken !== $refreshed && authSessionToken($targetKey) === $retryToken, $targetKey . ' 凭据错误后刷新令牌');
        \AuthFormState::reset();
        $oldReplayAuth = new \AuthFormTestAuth();
        $oldReplay = authPostWithToken($targetKey, $refreshed, $oldReplayAuth);
        authAssertRejected($oldReplay, $oldReplayAuth, $targetKey, $targetKey . ' 刷新后旧令牌重放');
        $latestToken = authResponseNewToken($targetKey, $oldReplay);
        $retryAuth = new \AuthFormTestAuth();
        $ok = authPostWithToken($targetKey, $latestToken, $retryAuth);
        authFormCheck($ok['code'] === 1 && count($retryAuth->loginCalls) === 1, $targetKey . ' 使用刷新令牌重试登录成功');
    } else {
        $retryAuth = new \AuthFormTestAuth();
        $retry = authPostWithToken($targetKey, $refreshed, $retryAuth);
        authFormCheck($retry['code'] === 1 && $retryAuth->logoutCalls === 1, $targetKey . ' 使用刷新令牌重试退出成功');
        \AuthFormState::reset();
        $oldAuth = new \AuthFormTestAuth();
        $oldRes = authPostWithToken($targetKey, $refreshed, $oldAuth);
        authAssertRejected($oldRes, $oldAuth, $targetKey, $targetKey . ' 退出成功后旧令牌重放');
    }
}

// ==================== 5. 原始与有效方法均须 POST；GET 仅确认 ====================
foreach ($actions as $targetKey => $targetInfo) {
    $seed = authSeedAllTokens(['__token__' => $seedDefault = bin2hex(random_bytes(32))]);
    $token = $seed[$targetInfo['key']];
    // GET 只渲染确认/表单，不执行登录退出，不改其他令牌
    $auth = new \AuthFormTestAuth();
    $getRes = authPost($targetKey, [], $auth, ['rawMethod' => 'GET', 'ajax' => true]);
    authFormCheck($getRes['type'] === 'view' && $auth->loginCalls === [] && $auth->logoutCalls === 0, $targetKey . ' GET 仅返回表单不提交');
    authFormCheck(authFormHiddenToken($getRes['html']) !== '' && authFormHiddenToken($getRes['html']) === authSessionToken($targetKey), $targetKey . ' GET 表单令牌与独立会话键一致');
    authAssertOtherTokensKeep($seed, $targetInfo['key'], $seedDefault, $targetKey . ' GET');

    // 原始 POST + _method=GET（有效 GET）不得提交
    $auth = new \AuthFormTestAuth();
    $post = $targetInfo['data'] + ['_method' => 'GET', '__token__' => $token];
    $res = authPost($targetKey, $post, $auth, ['rawMethod' => 'POST', 'ajax' => true]);
    authFormCheck($res['type'] === 'view' && $auth->loginCalls === [] && $auth->logoutCalls === 0 && !in_array($targetInfo['kind'] . '_login_after', \AuthFormState::$events, true) && !in_array($targetInfo['kind'] . '_logout_after', \AuthFormState::$events, true), $targetKey . ' 原始POST+有效GET不提交');

    // 原始 POST + 覆盖头 GET（有效 GET）不得提交
    $auth = new \AuthFormTestAuth();
    $post = $targetInfo['data'] + ['__token__' => $token];
    $res = authPost($targetKey, $post, $auth, ['rawMethod' => 'POST', 'server' => ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'GET'], 'ajax' => true]);
    authFormCheck($res['type'] === 'view' && $auth->loginCalls === [] && $auth->logoutCalls === 0, $targetKey . ' 原始POST+覆盖头GET不提交');

    // 原始 GET + _method=POST（有效 POST）不得提交；同时写入默认令牌验证不会回退旧校验
    authFormReset([$targetInfo['key'] => $token, '__token__' => $token]);
    $auth = new \AuthFormTestAuth();
    $post = $targetInfo['data'] + ['_method' => 'POST', '__token__' => $token];
    $res = authPost($targetKey, $post, $auth, ['rawMethod' => 'GET', 'ajax' => true]);
    authFormCheck($res['type'] === 'view' && count($auth->loginCalls) === 0 && $auth->logoutCalls === 0 && !in_array($targetInfo['kind'] . '_login_after', \AuthFormState::$events, true) && !in_array($targetInfo['kind'] . '_logout_after', \AuthFormState::$events, true), $targetKey . ' 原始GET+有效POST不提交');

    // 原始 GET + 覆盖头 POST（有效 POST）不得提交
    authFormReset([$targetInfo['key'] => $token, '__token__' => $token]);
    $auth = new \AuthFormTestAuth();
    $post = $targetInfo['data'] + ['__token__' => $token];
    $res = authPost($targetKey, $post, $auth, ['rawMethod' => 'GET', 'server' => ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'POST'], 'ajax' => true]);
    authFormCheck($res['type'] === 'view' && count($auth->loginCalls) === 0 && $auth->logoutCalls === 0, $targetKey . ' 原始GET+覆盖头POST不提交');
}

// ==================== 6. 原验证规则、登录态与退出 Referer ====================
foreach (['admin_login', 'tenant_login'] as $actionKey) {
    $seed = authSeedAllTokens(['__token__' => $defaultToken = bin2hex(random_bytes(16))]);
    $auth = new \AuthFormTestAuth();
    $post = ['username' => 'ab', 'password' => 'secret', '__token__' => $seed[authActions()[$actionKey]['key']]];
    $res = authPost($actionKey, $post, $auth);
    authFormCheck($res['code'] === 0 && $res['msg'] !== '' && count($auth->loginCalls) === 0, $actionKey . ' 保留用户名长度验证规则');
    $newToken = authResponseNewToken($actionKey, $res);
    authFormCheck($newToken !== '' && authSessionToken($actionKey) === $newToken, $actionKey . ' 表单验证失败刷新令牌');

    $seed = authSeedAllTokens(['__token__' => $defaultToken = bin2hex(random_bytes(16))]);
    $auth = new \AuthFormTestAuth();
    $post = ['username' => 'admin', 'password' => '12', '__token__' => $seed[authActions()[$actionKey]['key']]];
    $res = authPost($actionKey, $post, $auth);
    authFormCheck($res['code'] === 0 && $res['msg'] !== '' && count($auth->loginCalls) === 0, $actionKey . ' 保留密码长度验证规则');

    \think\facade\Config::set(['login_captcha' => true], 'rocket');
    $seed = authSeedAllTokens(['__token__' => $defaultToken = bin2hex(random_bytes(16))]);
    $auth = new \AuthFormTestAuth();
    $post = ['username' => 'admin', 'password' => 'secret', '__token__' => $seed[authActions()[$actionKey]['key']]];
    $res = authPost($actionKey, $post, $auth);
    \think\facade\Config::set(['login_captcha' => false], 'rocket');
    authFormCheck($res['code'] === 0 && $res['msg'] !== '' && count($auth->loginCalls) === 0, $actionKey . ' 保留验证码必填验证规则');

    // 已登录状态直接提示，不再尝试登录
    $loggedAuth = new \AuthFormTestAuth();
    $loggedAuth->isLogin = true;
    $res = authFormRun(authActions()[$actionKey]['class'], 'login', 'GET', [], [], [], [], true, $loggedAuth);
    authFormCheck($res['code'] === 1 && count($loggedAuth->loginCalls) === 0, $actionKey . ' 保留已登录状态判断');
}

// 会员登录保留账号/密码验证规则
$seed = authSeedAllTokens(['__token__' => $defaultToken = bin2hex(random_bytes(16))]);
$auth = new \AuthFormTestAuth();
$res = authPost('member_login', ['account' => 'a', 'password' => 'secret', '__token__' => $seed[authActions()['member_login']['key']]], $auth);
authFormCheck($res['code'] === 0 && $res['msg'] !== '' && count($auth->loginCalls) === 0, '会员登录保留账号长度验证规则');
$refreshed = authResponseNewToken('member_login', $res);
authFormCheck($refreshed !== '' && authSessionToken('member_login') === $refreshed, '会员登录验证失败刷新令牌');

$seed = authSeedAllTokens(['__token__' => $defaultToken = bin2hex(random_bytes(16))]);
$auth = new \AuthFormTestAuth();
$res = authPost('member_login', ['account' => 'alice', 'password' => '123', '__token__' => $seed[authActions()['member_login']['key']]], $auth);
authFormCheck($res['code'] === 0 && $res['msg'] !== '' && count($auth->loginCalls) === 0, '会员登录保留密码长度验证规则');

$loggedAuth = new \AuthFormTestAuth();
$loggedAuth->id = 9;
$res = authFormRun(MemberUser::class, 'login', 'GET', [], [], [], [], true, $loggedAuth);
authFormCheck($res['code'] === 1 && count($loggedAuth->loginCalls) === 0, '会员登录保留已登录状态判断');

// 会员退出保留 Referer 校验
$seed = authSeedAllTokens(['__token__' => $defaultToken = bin2hex(random_bytes(16))]);
$auth = new \AuthFormTestAuth();
$res = authPost('member_logout', ['__token__' => $seed[authActions()['member_logout']['key']]], $auth, ['referer' => '']);
authFormCheck($res['code'] === 0 && $auth->logoutCalls === 0, '会员退出缺少 Referer 被拒绝');
$auth = new \AuthFormTestAuth();
$res = authPost('member_logout', ['__token__' => $seed[authActions()['member_logout']['key']]], $auth, ['referer' => 'http://evil.example/index/logout']);
authFormCheck($res['code'] === 0 && $auth->logoutCalls === 0, '会员退出跨站 Referer 被拒绝');

// ==================== 6.1 后台首页与登录完整执行 ====================
\think\facade\Config::set(['auto_logout' => 30], 'rocket');
\AuthFormTestView::$skipTemplate = true;
$indexAuth = new \AuthFormTestAuth();
$indexRes = authFormRun(AdminIndex::class, 'index', 'GET', [], [], [], [], false, $indexAuth);
$refreshAuth = new \AuthFormTestAuth();
$refreshRes = authFormRun(AdminIndex::class, 'index', 'POST', ['action' => 'refreshmenu'], [], [], [], true, $refreshAuth);
\AuthFormTestView::$skipTemplate = false;
\think\facade\Config::set(['auto_logout' => 0], 'rocket');
authFormCheck($indexRes['type'] === 'view' && $indexRes['thrown'] === false && strlen($indexRes['html']) > 0, '后台首页 index 完整执行并渲染模板');
$indexConfig = $indexRes['view']->config;
authFormCheck(($indexConfig['autoLogout'] ?? null) === 30 && isset($indexConfig['cookie']['prefix']), '后台首页 index 写入 autoLogout 与 cookie 配置');
authFormCheck(!isset($indexConfig['wipecache']), '普通角色后台首页不暴露清缓存配置');
authFormCheck($refreshRes['code'] === 1 && is_array($refreshRes['data']) && array_key_exists('menulist', $refreshRes['data']) && array_key_exists('navlist', $refreshRes['data']), '后台首页 POST refreshmenu 执行返回菜单数据');

authFormReset();
$loginForm = authOpenForm('admin_login');
$loginAuth = new \AuthFormTestAuth();
$loginRes = authPostWithToken('admin_login', $loginForm['token'], $loginAuth);
authFormCheck($loginRes['code'] === 1 && count($loginAuth->loginCalls) === 1 && $loginAuth->loginCalls[0][0] === 'admin', '后台登录 GET→POST 完整执行成功');

// ==================== 7. 注册/改密默认令牌不受影响 ====================
$default = bin2hex(random_bytes(32));
authFormReset(['__token__' => $default]);
foreach (['admin_login', 'tenant_login', 'member_login', 'admin_logout', 'tenant_logout', 'member_logout'] as $actionKey) {
    $opened = authOpenForm($actionKey);
    $auth = new \AuthFormTestAuth();
    $post = authActions()[$actionKey]['data'];
    $post['__token__'] = $opened['token'];
    authPost($actionKey, $post, $auth);
    authFormCheck($GLOBALS['AuthFormSession']->get('__token__') === $default, $actionKey . ' 正常流程不改写默认 __token__');
}
$postRequest = authFormRequest($GLOBALS['AuthFormSession'], 'POST', ['__token__' => $default]);
authFormCheck($postRequest->checkToken('__token__', $postRequest->post()) === true, '默认 __token__ 仍可供注册/改密表单校验');

// 改密场景验证器继续使用默认令牌
$default2 = bin2hex(random_bytes(32));
authFormReset(['__token__' => $default2]);
$changeRequest = authFormRequest($GLOBALS['AuthFormSession'], 'POST', ['__token__' => $default2]);
\think\Container::getInstance()->instance('request', $changeRequest);
$validator = new \app\index\validate\User();
$changeOk = $validator->scene('changepwd')->check([
    'oldpassword'   => 'oldpass1',
    'newpassword'   => 'newpass1',
    'renewpassword' => 'newpass1',
    '__token__'     => $default2,
]);
authFormCheck($changeOk === true, '改密验证场景默认令牌校验保持可用');

// 注册/改密模板继续使用默认 token_field；登录/退出模板固定 __token__ 隐藏域
$root = $GLOBALS['AuthFormRoot'];
$registerHtml = file_get_contents($root . '/app/index/view/user/register.html');
$changepwdHtml = file_get_contents($root . '/app/index/view/user/changepwd.html');
authFormCheck(strpos($registerHtml, '{:token_field()}') !== false, '注册模板仍使用默认 token_field');
authFormCheck(strpos($changepwdHtml, '{:token_field()}') !== false, '改密模板仍使用默认 token_field');
foreach (['app/admin/view/index/login.html', 'app/admin/view/index/logout.html', 'app/tenant/view/index/login.html', 'app/tenant/view/index/logout.html', 'app/index/view/user/login.html', 'app/index/view/user/logout.html'] as $file) {
    $source = (string)file_get_contents($root . '/' . $file);
    authFormCheck(strpos($source, 'name="__token__"') !== false && strpos($source, '{:token_field()}') === false, $file . ' 使用固定 __token__ 字段');
}
$ruleProperty = new \ReflectionProperty(\app\index\validate\User::class, 'rule');
$ruleProperty->setAccessible(true);
$rules = $ruleProperty->getValue(new \app\index\validate\User());
authFormCheck(strpos($rules['password'], 'token:') !== false && strpos($rules['oldpassword'], 'token:') !== false, '验证器保留注册/改密字段的 token 规则');

// ==================== 8. 控制器不公开令牌方法 ====================
foreach ([AdminIndex::class, TenantIndex::class, MemberUser::class] as $class) {
    $reflection = new \ReflectionClass($class);
    $public = [];
    foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->getDeclaringClass()->getName() === $class && preg_match('/token|csrf/i', $method->getName())) {
            $public[] = $method->getName();
        }
    }
    authFormCheck($public === [], $class . ' 不公开控制器令牌方法');
}

exit(authFormSummary());
