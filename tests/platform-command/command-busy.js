'use strict';

/**
 * Node 模拟确认回调测试：加载真实 command.js，验证再次执行的页面级忙碌状态
 * 仅覆盖重复确认回调、不同按钮、发送异常与请求完成释放，不发起真实请求。
 * 运行：node tests/platform-command/command-busy.js
 */

var path = require('path');
var root = path.resolve(__dirname, '..', '..');

var results = [];
function assert(condition, name) {
    results.push([name, !!condition]);
    return !!condition;
}

// ---- 模拟浏览器环境 ----
var tokenValue = 'list-token-initial';
var tokenInput = {
    length: 1,
    val: function (value) {
        if (typeof value !== 'undefined') {
            tokenValue = value;
            return tokenInput;
        }
        return tokenValue;
    }
};

function FakeButton(url) {
    this._url = url;
}
// 返回历史行中只读的命令文本。
FakeButton.prototype.closest = function () {
    var button = this;
    return {find: function () { return {first: function () { return {val: function () { return button.command || ''; }}; }}; }};
};
FakeButton.prototype.attr = function () {
    return this._url;
};

var clickHandler = null;
var documentStub = {
    off: function () { return documentStub; },
    on: function (event, selector, handler) {
        clickHandler = handler;
        return documentStub;
    }
};
global.document = documentStub;
var tableStub = {
    bootstrapTable: function () {}
};

var ajaxCalls = [];
var confirmCallbacks = [];
global.Layer = {
    confirm: function (message, callback) {
        confirmCallbacks.push(callback);
    },
    close: function () {},
    alert: function () {}
};
global.Fast = {
    api: {
        ajax: function (options, success, error) {
            ajaxCalls.push({url: options.url, data: options.data, success: success, error: error, complete: options.complete});
        }
    }
};
global.__ = function (text) {
    return text;
};

var $ = function (selector) {
    if (selector === documentStub) {
        return documentStub;
    }
    if (selector === '#table') {
        return tableStub;
    }
    if (typeof selector === 'string' && selector.indexOf("input[name='__token_command_index__']") === 0) {
        return tokenInput;
    }
    if (selector === "input[name='__token_tenant_command_index__']") {
        return tokenInput;
    }
    if (typeof selector === 'string' && selector.indexOf('<textarea') === 0) {
        return {
            // 模拟通过文本节点写入结果。
            text: function (value) {
                this.value = value;
                return this;
            },
            // 记录实际写入的文本。
            prop: function () {
                return this.value;
            }
        };
    }
    if (selector instanceof FakeButton) {
        return selector;
    }
    return {};
};
$.fn = {
    bootstrapTable: {
        defaults: {
            extend: {
                index_url: 'command/index'
            }
        }
    }
};

// ---- 加载真实 command.js ----
var controller = null;
global.define = function (deps, factory) {
    var tableApi = {
        init: function () {},
        bindevent: function () {},
        formatter: {
            search: function () {}, datetime: function () {}, status: function () {}, operate: function () {}, normal: function () {}
        },
        events: {operate: {}}
    };
    controller = factory($, undefined, {}, {api: tableApi}, {}, {});
};
require(path.join(root, 'public', 'assets', 'js', 'backend', 'command.js'));

assert(typeof controller.index === 'function', 'command.js 以 AMD 规范加载成功');
controller.index();
assert(clickHandler !== null, '再次执行点击处理器已绑定');

function click(button) {
    clickHandler.call(button, {preventDefault: function () {}, stopPropagation: function () {}});
}

var buttonA = new FakeButton('command/execute/ids/1');
var buttonB = new FakeButton('command/execute/ids/2');

// 1. 重复确认回调仅发送一次 POST
click(buttonA);
assert(confirmCallbacks.length === 1, '首次点击弹出确认框');
confirmCallbacks[0](1);
confirmCallbacks[0](1);
assert(ajaxCalls.length === 1, '重复确认回调仅发送一次 POST');
assert(ajaxCalls[0].url === 'command/execute/ids/1' && ajaxCalls[0].data['__token_command_index__'] === 'list-token-initial', '请求携带当前列表令牌');

// 2. 请求进行中页面级忙碌状态拦截不同按钮
click(buttonB);
assert(confirmCallbacks.length === 1, '忙碌期间另一按钮不弹出新的确认框');

// 3. 请求完成（含响应头刷新令牌）后释放忙碌状态
ajaxCalls[0].complete({getResponseHeader: function (name) {
    return name === '__token__' ? 'list-token-refreshed' : null;
}});
assert(tokenInput.val() === 'list-token-refreshed', '请求完成后使用响应头刷新列表令牌');

// 首次响应快于弹窗关闭动画，旧回调仍只能提交一次。
confirmCallbacks[0](1);
assert(ajaxCalls.length === 1, '响应完成后旧确认框不能使用刷新令牌再次提交');
click(buttonA);
confirmCallbacks[1](1);
assert(ajaxCalls.length === 2 && ajaxCalls[1].data['__token_command_index__'] === 'list-token-refreshed', '释放忙碌后可再次发送且携带刷新后的令牌');
ajaxCalls[1].complete({getResponseHeader: function () {
    return null;
}});

// 4. 无响应头令牌的异常响应同样释放忙碌状态
click(buttonB);
confirmCallbacks[2](1);
assert(ajaxCalls.length === 3, '异常响应场景仍可发起新请求');
ajaxCalls[2].complete({getResponseHeader: function () {
    return null;
}});

// 5. 发送本身抛出异常时释放忙碌状态并向上抛出
var thrown = null;
global.Fast.api.ajax = function () {
    throw new Error('send-failed');
};
click(buttonA);
try {
    confirmCallbacks[3](1);
} catch (e) {
    thrown = e;
}
assert(thrown && thrown.message === 'send-failed', '发送异常向上抛出且确认回调不吞掉异常');
assert(ajaxCalls.length === 3, '发送异常时不产生额外请求');
// 恢复正常 ajax 后验证忙碌状态已释放，可再次提交
global.Fast.api.ajax = function (options, success, error) {
    ajaxCalls.push({url: options.url, data: options.data, success: success, error: error, complete: options.complete});
};
click(buttonA);
confirmCallbacks[4](1);
assert(ajaxCalls.length === 4, '发送异常后忙碌状态已释放可再次提交');
ajaxCalls[3].complete({getResponseHeader: function () {
    return null;
}});

// 6. 平台和租户重跑共享成功、失败回调行为。
var dialogs = [];
var refreshCount = 0;
// 收集弹窗数据。
Layer.alert = function (body, options) {
    dialogs.push({body: body, title: options.title});
};
// 统计历史列表刷新次数。
tableStub.bootstrapTable = function (action) {
    if (action === 'refresh') {
        refreshCount++;
    }
};
// 提供租户按钮确认文本。
FakeButton.prototype.data = function () {
    return '';
};
// 验证命令失败与普通请求失败分别由弹窗和通用错误提示处理。
function checkResult(call, label) {
    var count = dialogs.length;
    var refresh = refreshCount;
    assert(call.error(null, {code: 0}) !== false && dialogs.length === count, label + '无命令输出时保留通用错误提示');
    assert(call.error({result: 'failed text'}, {code: 0}) === false, label + '失败结果只提示一次');
    assert(dialogs[count].body === 'failed text' && dialogs[count].title === 'Operation failed', label + '显示失败标题与输出');
    call.success({result: 'ok'}, {code: 1});
    assert(dialogs[count + 1].body === 'ok' && dialogs[count + 1].title === '执行结果', label + '显示成功输出');
    assert(refreshCount === refresh + 2, label + '执行成功或失败都刷新历史');
    call.error({result: 'Build Successed!'}, {code: 0, msg: '结果保存失败'});
    assert(dialogs[count + 2].body === '结果保存失败\n\nBuild Successed!' && dialogs[count + 2].title === 'Operation failed', label + '结果保存失败须先展示原因再展示输出');
}
checkResult(ajaxCalls[3], '平台');
require(path.join(root, 'public', 'assets', 'js', 'backend', 'tenant', 'command.js'));
controller.index();
click(new FakeButton('tenant.command/reexecute/ids/1'));
confirmCallbacks[5](1);
checkResult(ajaxCalls[4], '租户');
ajaxCalls[4].complete({getResponseHeader: function () { return 'refreshed-tenant'; }});
assert(tokenInput.val() === 'refreshed-tenant', '租户重跑后刷新独立令牌');

var failed = 0;
results.forEach(function (item) {
    if (!item[1]) {
        failed++;
    }
    console.log((item[1] ? '[PASS] ' : '[FAIL] ') + item[0]);
});
console.log('TOTAL: ' + results.length + ', FAILED: ' + failed);
process.exit(failed > 0 ? 1 : 0);
