/**
 * 租户列表 CSRF 前端模拟验证（Node，不启动浏览器、不发真实请求）。
 * 以真实发布模块 require-table.js（Table.api.multi、事件实参）与 fast.js（Fast.api.ajax、fixurl、ajaxSetup）
 * 驱动四个页面 JS 与 listtoken.js，覆盖：
 * 1. 规则批量正常/隐藏（按钮无 data-action，action=undefined）与菜单开关（btn-change 传空 action）均走 multi_url 且注入本表命名令牌；
 * 2. 后续单条删除与批量删除（action=del 走 del_url）注入并保留原参数与回调；
 * 3. 失败轮换：成功/失败/HTTP级失败响应均从 __token__ 头刷新令牌，刷新值用于后续请求；
 * 4. 无关请求（排序 weigh、列表 index、外域、其他表地址）不注入也不回写；
 * 5. 按本表 del_url/multi_url 精确识别（含 data-url 指向 multi_url、带模块前缀地址），不凭 action 判断；
 * 6. 重复绑定守卫与缺令牌输入兜底。
 * 运行：node tests/tenant-list-csrf/js/test.js
 */
'use strict';

const path = require('path');
const {
    createEnv,
    createBare$,
    fakeElement,
    loadModule,
    TENANT_JS_DIR,
    PAGE_TOKEN_NAMES,
    bodyHasToken,
    countTokenOccurrences
} = require('./lib.js');

let passed = 0;
let failed = 0;
const lines = [];

function check(cond, desc) {
    if (cond) {
        passed++;
        lines.push('[PASS] ' + desc);
    } else {
        failed++;
        lines.push('[FAIL] ' + desc);
    }
}

function lastRequest(env) {
    return env.requests[env.requests.length - 1];
}

// 请求在 beforeSend 中被 fast.js fixurl 加上模块前缀，命中本表目标时两种形态等价
function urlIs(record, rawUrl) {
    return record.url === rawUrl || record.url === '/admin.php/' + rawUrl;
}

const PAGES = ['category', 'rule', 'package', 'grant'];

lines.push('=== 租户列表 CSRF 前端模拟验证（真实发布表格模块） ===');

for (const page of PAGES) {
    const tokenName = PAGE_TOKEN_NAMES[page];
    const prefix = page + ': ';
    const env = createEnv(page);

    // 页面 index() 真实执行：Table.api.init 写入 defaults.extend，绑定列表令牌
    check(typeof env.Controller.index === 'function', prefix + '模块真实加载并暴露 index()');
    env.Controller.index();
    check(env.$.fn.bootstrapTable.defaults.extend.del_url === 'tenant.' + page + '/del'
        && env.$.fn.bootstrapTable.defaults.extend.multi_url === 'tenant.' + page + '/multi',
        prefix + '真实 init 后 defaults.extend 携带本表 del_url/multi_url');

    // 1. 批量正常（require-table 的 btn-multi 处理器实参：data-action 缺失 → action=undefined，data-params 来自按钮）
    env.Table.api.multi(undefined, ['40', '41'], env.table, fakeElement({params: 'status=normal'}));
    let req = lastRequest(env);
    check(urlIs(req, 'tenant.' + page + '/multi'), prefix + '批量正常（action=undefined）走本表 multi_url');
    check(bodyHasToken(req, tokenName, 'page-token-v1'), prefix + '批量正常（action=undefined）POST体注入本表命名令牌');
    check(req.data.indexOf('ids=40%2C41') !== -1 && req.data.indexOf('params=status%3Dnormal') !== -1,
        prefix + '批量正常保留 ids/params 原参数');

    // 2. 批量隐藏（同一按钮组，action 同样 undefined）
    env.Table.api.multi(undefined, ['40'], env.table, fakeElement({params: 'status=hidden'}));
    check(env.requests.length === 1, prefix + '第二次操作等待首个响应');
    env.respond(req, {json: {code: 0}, headers: {'__token__': 'retry-1'}});
    req = lastRequest(env);
    check(env.requests.length === 2 && req.data.indexOf('params=status%3Dhidden') !== -1, prefix + '失败后只发送一次排队操作');
    check(urlIs(req, 'tenant.' + page + '/multi') && bodyHasToken(req, tokenName, 'retry-1'),
        prefix + '批量隐藏（action=undefined）走 multi_url 并注入令牌');

    // 3. 菜单开关（require-table 的 btn-change 处理器实参：无 data-action → 传空 action）
    env.Table.api.multi('', ['40'], env.table, fakeElement({params: 'ismenu=0'}));
    check(env.requests.length === 2, prefix + '开关等待正在执行的批量操作');
    env.respond(req, {status: 500, headers: {'__token__': 'retry-2'}});
    req = lastRequest(env);
    check(urlIs(req, 'tenant.' + page + '/multi'), prefix + '菜单开关（空action）走本表 multi_url');
    check(bodyHasToken(req, tokenName, 'retry-2'), prefix + '菜单开关（空action）POST体注入本表命名令牌');
    check(req.data.indexOf('params=ismenu%3D0') !== -1, prefix + '菜单开关保留 params 原参数');

    // 成功响应：保留回调（表格刷新）并按 __token__ 头刷新令牌
    env.respond(req, {json: {code: 1, msg: '', data: null}, headers: {'__token__': 'rotated-token-1'}});
    check(env.tokenInput.val() === 'rotated-token-1', prefix + '成功响应后令牌已从 __token__ 头刷新');
    check(env.table.__calls.refresh === 1, prefix + '成功回调保留（表格刷新被触发）');

    // 4. 单条删除（btn-delone 处理器实参：action=del 走 del_url），使用刷新后的令牌
    env.Table.api.multi('del', '40', env.table, fakeElement({}));
    req = lastRequest(env);
    check(urlIs(req, 'tenant.' + page + '/del'), prefix + '单条删除走本表 del_url');
    check(bodyHasToken(req, tokenName, 'rotated-token-1'), prefix + '单条删除注入刷新后的令牌');
    // 失败轮换：失败响应同样携带新令牌并刷新页面值
    env.respond(req, {json: {code: 0, msg: 'Token verification error'}, headers: {'__token__': 'rotated-token-2'}});
    check(env.tokenInput.val() === 'rotated-token-2', prefix + '失败轮换后令牌仍被刷新（可恢复重试）');
    check(env.table.__calls.refresh === 1, prefix + '失败时表格不刷新（错误回调保留）');

    // 5. 批量删除（toolbar btn-del 处理器实参：ids 数组 join 后发出）
    env.Table.api.multi('del', ['40', '42'], env.table, fakeElement({}));
    req = lastRequest(env);
    check(urlIs(req, 'tenant.' + page + '/del') && bodyHasToken(req, tokenName, 'rotated-token-2'),
        prefix + '批量删除走 del_url 并注入最新令牌');
    env.respond(req, {json: {code: 1, msg: '', data: null}, headers: {'__token__': 'rotated-token-3'}});
    check(env.tokenInput.val() === 'rotated-token-3' && env.table.__calls.refresh === 2,
        prefix + '批量删除成功后令牌刷新且表格刷新');

    // 6. HTTP级失败（非200响应）同样回写 __token__ 头新令牌
    env.Fast.api.ajax({url: 'tenant.' + page + '/del', data: {action: 'del', ids: '40'}}, function () {}, function () {});
    req = lastRequest(env);
    env.respond(req, {status: 500, json: {msg: 'server error'}, headers: {'__token__': 'rotated-token-4'}});
    check(env.tokenInput.val() === 'rotated-token-4', prefix + 'HTTP级失败响应也回写新令牌');

    // 7. 无关请求不注入且不回写
    // 排序（require-table dragEnd 的真实请求形态）
    env.Fast.api.ajax({
        url: 'tenant.' + page + '/weigh',
        data: {ids: '40,41', changeid: 40, pid: '', field: 'weigh', orderway: 'desc', table: 'tenant_auth_rule', pk: 'id'}
    }, function () {}, function () {});
    req = lastRequest(env);
    check(!bodyHasToken(req, tokenName, env.tokenInput.val()), prefix + '排序请求（weigh）不注入令牌');
    env.respond(req, {json: {code: 1, msg: '', data: null}, headers: {'__token__': 'should-not-apply'}});
    check(env.tokenInput.val() === 'rotated-token-4', prefix + '排序响应不回写令牌');
    // 列表AJAX与搜索
    env.Fast.api.ajax({url: 'tenant.' + page + '/index', data: {sort: 'weigh', order: 'desc', search: 'x'}}, function () {}, function () {});
    req = lastRequest(env);
    check(!bodyHasToken(req, tokenName, env.tokenInput.val()), prefix + '列表AJAX请求不注入令牌');
    env.respond(req, {json: {code: 1, msg: '', data: null}, headers: {'__token__': 'should-not-apply'}});
    check(env.tokenInput.val() === 'rotated-token-4', prefix + '列表AJAX响应不回写令牌');
    // 路径中的 & 不能充当查询串起始符。
    env.Fast.api.ajax({url: 'tenant.' + page + '/del&extra=1', data: {ids: '1'}});
    req = lastRequest(env);
    check(!bodyHasToken(req, tokenName, 'rotated-token-4'), prefix + '相似路径不注入令牌');
    env.respond(req, {json: {code: 1}, headers: {'__token__': 'should-not-apply'}});
    check(env.tokenInput.val() === 'rotated-token-4', prefix + '相似路径不回写令牌');
    env.Fast.api.ajax({url: 'tenant.' + page + '/del?x=1&y=2', data: {ids: '1'}});
    check(bodyHasToken(lastRequest(env), tokenName, 'rotated-token-4'), prefix + '合法查询串仍注入令牌');
    env.respond(lastRequest(env), {json: {code: 0}});
    // 外域与绝对地址
    env.Fast.api.ajax({url: 'http://evil.example/tenant.' + page + '/del', data: {ids: '1'}}, function () {}, function () {});
    check(!bodyHasToken(lastRequest(env), tokenName, env.tokenInput.val()), prefix + '外域同名路径不注入令牌');
    // 其他表的 del/multi 地址（本页令牌仅限本表目标）
    env.Fast.api.ajax({url: 'tenant.other/del', data: {action: 'del', ids: '1'}}, function () {}, function () {});
    check(!bodyHasToken(lastRequest(env), tokenName, env.tokenInput.val()), prefix + '其他表 del 地址不注入本页令牌');
    env.respond(lastRequest(env), {json: {code: 1}, headers: {'__token__': 'should-not-apply'}});
    check(env.tokenInput.val() === 'rotated-token-4', prefix + '其他表响应不回写本页令牌');

    // 8. 按URL识别而非action：自定义 data-url 指向 multi_url 时照常注入（action=del 也不受影响）
    env.Table.api.multi('del', '40', env.table, fakeElement({url: 'tenant.' + page + '/multi'}));
    req = lastRequest(env);
    check(urlIs(req, 'tenant.' + page + '/multi') && bodyHasToken(req, tokenName, 'rotated-token-4'),
        prefix + 'data-url 指向 multi_url 时按URL注入（不凭action）');
    env.respond(req, {json: {code: 0}});
    // 带 fixurl 模块前缀的地址同样命中本表目标
    env.Fast.api.ajax({url: '/admin.php/tenant.' + page + '/del', data: {action: 'del', ids: '40'}}, function () {}, function () {});
    check(bodyHasToken(lastRequest(env), tokenName, 'rotated-token-4'), prefix + '带模块前缀的本表地址同样注入令牌');
    env.respond(lastRequest(env), {json: {code: 1}, headers: {'__token__': 'rotated-token-5'}});

    // 9. 重复绑定守卫：第二次绑定返回 false，请求体中令牌只出现一次
    check(env.ListToken.bindTableToken(tokenName) === false, prefix + '重复绑定返回 false');
    env.Table.api.multi('del', '40', env.table, fakeElement({}));
    req = lastRequest(env);
    check(bodyHasToken(req, tokenName, 'rotated-token-5') && countTokenOccurrences(req, tokenName) === 1,
        prefix + '重复绑定后令牌仍只注入一次');
    env.respond(req, {json: {code: 1}, headers: {'__token__': 'rotated-token-6'}});

    // 连续两次开关和删除必须逐条完成，不能因无关响应提前出队。
    const before = env.requests.length;
    env.Table.api.multi('', ['13'], env.table, fakeElement({params: 'ismenu=0'}));
    const first = lastRequest(env);
    env.Table.api.multi('', ['14'], env.table, fakeElement({params: 'ismenu=1'}));
    env.Table.api.multi('del', ['15'], env.table, fakeElement({}));
    check(env.requests.length === before + 1 && bodyHasToken(first, tokenName, 'rotated-token-6'), prefix + '三次快速操作仅首个请求在途');
    env.Fast.api.ajax('tenant.' + page + '/index', function () {}, function () {});
    env.respond(lastRequest(env), {json: {code: 1}, headers: {'__token__': 'ignore'}});
    check(env.requests.length === before + 2, prefix + '无关请求不解除等待');
    env.respond(first, {json: {code: 1}, headers: {'__token__': 'next-1'}});
    req = lastRequest(env);
    check(env.requests.length === before + 3 && req.data.includes('ids=14') && bodyHasToken(req, tokenName, 'next-1'), prefix + '第二个开关使用新令牌');
    env.respond(req, {json: {code: 1}, headers: {'__token__': 'next-2'}});
    req = lastRequest(env);
    check(env.requests.length === before + 4 && req.data.includes('ids=15') && bodyHasToken(req, tokenName, 'next-2'), prefix + '删除按顺序使用新令牌');
    env.respond(req, {json: {code: 1}, headers: {'__token__': 'next-3'}});
    check(env.requests.length === before + 4 && env.tokenInput.val() === 'next-3', prefix + '队列结束没有重放');

    // 10. 原始字符串 options 形态的请求透传（listtoken 不改写 Fast.api.ajax，字符串 url 不属本表目标则不注入）
    const passthrough = env.Fast.api.ajax('tenant.' + page + '/index', function () {}, function () {});
    check(env.requests.length > 0 && lastRequest(env).responded === false, prefix + '字符串 options 正常进入请求管线');
    env.respond(lastRequest(env), {json: {code: 1}, headers: {'__token__': 'should-not-apply'}});
    check(env.tokenInput.val() === 'next-3', prefix + '字符串 options 的非本表地址不回写令牌');
    check(typeof passthrough.done === 'function', prefix + '请求返回 jqXHR 形态对象（回调能力保留）');
}

// 身份失效后，不能将排队的删除和状态变更交给新账号执行。
for (const page of PAGES) {
    const env = createEnv(page);
    env.Controller.index();
    env.Table.api.multi('del', '91', env.table, fakeElement({}));
    env.Table.api.multi(undefined, ['92'], env.table, fakeElement({params: 'status=hidden'}));
    env.Table.api.multi('del', '93', env.table, fakeElement({}));
    check(env.requests.length === 1, page + ': 切号时只发出首个请求');
    env.respond(env.requests[0], {
        json: {code: 0, msg: 'Please refresh the page', data: {list_page_expired: true}},
        headers: {'__token__': 'other-account'}
    });
    check(env.requests.length === 1 && env.tokenInput.val() === '', page + ': 清空待处理操作并丢弃响应中的其他身份令牌');
    env.Table.api.multi('del', '94', env.table, fakeElement({}));
    check(env.requests.length === 1, page + ': 旧页面刷新前不能再写入');
    env.Fast.api.ajax('tenant.' + page + '/index', function () {}, function () {});
    check(env.requests.length === 2 && urlIs(lastRequest(env), 'tenant.' + page + '/index'), page + ': 不阻塞其他请求');

    const retired = createEnv(page);
    retired.Controller.index();
    const messages = [];
    retired.Backend.api.toastr.error = function (msg) { messages.push(msg); };
    retired.Table.api.multi('del', '95', retired.table, fakeElement({}));
    retired.Table.api.multi('del', '96', retired.table, fakeElement({}));
    retired.respond(retired.requests[0], {status: 409, statusText: 'Conflict'});
    check(messages.length === 1 && messages[0] === 'Please reload this page', page + ': 首次 409 立即提示重新加载且只提示一次');
    check(retired.requests.length === 1 && retired.tokenInput.val() === '', page + ': 会话已轮换时丢弃排队操作');
    retired.Fast.api.ajax('tenant.' + page + '/index');
    retired.respond(lastRequest(retired), {status: 409, statusText: 'Conflict'});
    check(messages.length === 2 && messages[1] === 'Conflict', page + ': 无关请求的 409 提示保持原样');
}

// ---------- 缺令牌输入兜底：模板未渲染令牌字段时不绑定、不注册注入器 ----------
lines.push('=== 缺令牌输入兜底 ===');
for (const page of PAGES) {
    const tokenName = PAGE_TOKEN_NAMES[page];
    const bareHelper = loadModule(path.join(TENANT_JS_DIR, 'listtoken.js'), {
        'jquery': createBare$(),
        'backend': {api: {}},
        'table': {api: {}}
    }, {});
    check(bareHelper.bindTableToken(tokenName) === false, page + ': 页面缺令牌输入时不绑定不包装');
}

// ---------- 未配置 del/multi 地址时不绑定 ----------
{
    const env = createEnv('category');
    check(env.ListToken.bindTableToken(env.tokenName) === false, '未配置 del/multi 地址时不绑定');
}

lines.push('=== 前端模拟结束: ' + passed + ' 通过, ' + failed + ' 失败 ===');
console.log(lines.join('\n'));
process.exit(failed > 0 ? 1 : 0);
