'use strict';

/**
 * 隔离验证 index.js 全局清缓存点击逻辑：POST、动态令牌、刷新令牌、阻止重复点击。
 * 运行：node tests/admin-wipecache/index-js-test.js
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const sourcePath = path.join(__dirname, '..', '..', 'public', 'assets', 'js', 'backend', 'index.js');
const source = fs.readFileSync(sourcePath, 'utf8');
const start = source.indexOf('//清除缓存');
const end = source.indexOf('//全屏事件', start);
if (start === -1 || end === -1 || end <= start) {
    console.error('[FAIL] 未能定位清缓存代码块');
    process.exit(1);
}
const block = source.slice(start, end);

const results = [];
const assert = (condition, name) => {
    results.push([name, !!condition]);
    return !!condition;
};

const handlers = [];
const ajaxCalls = [];
const toastr = {
    success: function (msg) {
        this.successMessages.push(msg);
    },
    error: function (msg) {
        this.errorMessages.push(msg);
    },
    successMessages: [],
    errorMessages: []
};

function fakeJquery(arg) {
    if (arg && typeof arg.data === 'function') {
        return {
            data: function (name) {
                return arg.data(name);
            }
        };
    }
    return {
        on: function (event, selector, handler) {
            handlers.push({event: event, selector: selector, handler: handler});
            return this;
        }
    };
}
fakeJquery.ajax = function (options) {
    ajaxCalls.push(options);
    return {};
};

const context = {
    document: {},
    $: fakeJquery,
    Config: {
        wipecache: {
            tokenName: '__token_wipecache_0123456789abcdef0123456789abcdef__',
            token: 'token-initial'
        }
    },
    Toastr: toastr,
    __: function (key) {
        return key;
    }
};
vm.createContext(context);
vm.runInContext(block, context);

assert(handlers.length === 1, '注册一个清缓存点击处理器');
const registered = handlers[0] || {selector: '', handler: function () {}};
assert(registered.selector.indexOf('ul.wipecache li a') !== -1, '桌面下拉清缓存菜单命中点击处理器');
assert(registered.selector.indexOf('a.wipecache') !== -1, '移动端清缓存菜单命中点击处理器');

const element = {
    data: function (name) {
        return name === 'type' ? 'template' : undefined;
    }
};
const click = function () {
    return registered.handler.call(element);
};

const firstReturn = click();
assert(ajaxCalls.length === 1, '点击后发起一次清缓存请求');
const first = ajaxCalls[0] || {};
assert(first.url === 'ajax/wipecache', '请求地址保持 ajax/wipecache');
assert(first.type === 'POST', '请求方法为 POST');
assert(first.data && first.data.type === 'template', '提交所选缓存类型');
assert(first.data && first.data[context.Config.wipecache.tokenName] === 'token-initial', '提交随机命名字段与初始令牌');
assert(first.data && !Object.prototype.hasOwnProperty.call(first.data, 'type_token'), '不提交无关令牌字段');
assert(typeof first.complete === 'function', '请求包含 complete 回调用于刷新令牌与解锁');

const duplicateReturn = click();
assert(duplicateReturn === false && ajaxCalls.length === 1, '请求未完成时阻止重复点击');

const xhr = {
    getResponseHeader: function (name) {
        return name === '__token__' ? 'token-refreshed' : null;
    }
};
first.complete(xhr);
assert(typeof first.success === 'function', '保留原成功回调');
first.success({code: 1, msg: ''});
assert(toastr.successMessages.length === 1 && toastr.successMessages[0] === 'Wipe cache completed', '保留原成功提示逻辑');
assert(typeof first.error === 'function', '保留原失败回调');

click();
assert(ajaxCalls.length === 2, '请求完成后允许再次点击');
const second = ajaxCalls[1] || {};
assert(second.data && second.data[context.Config.wipecache.tokenName] === 'token-refreshed', '后续请求使用响应头刷新后的令牌');

second.complete({getResponseHeader: function () { return null; }});
second.error();
assert(toastr.errorMessages.length === 1 && toastr.errorMessages[0] === 'Network error', '保留原网络错误提示逻辑');

// 无响应头令牌时保持原令牌并可继续请求
click();
assert(ajaxCalls.length === 3, '无响应头令牌时仍可继续点击');
const third = ajaxCalls[2] || {};
assert(third.data && third.data[context.Config.wipecache.tokenName] === 'token-refreshed', '无响应头令牌时保留上次令牌');

let failed = 0;
for (const [name, ok] of results) {
    console.log((ok ? '[PASS] ' : '[FAIL] ') + name);
    if (!ok) {
        failed++;
    }
}
console.log('TOTAL: ' + results.length + ', FAILED: ' + failed);
process.exit(failed > 0 ? 1 : 0);
