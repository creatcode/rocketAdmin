'use strict';

/**
 * Node 模拟测试：加载真实附件页面 JS，验证列表单条/批量删除、归类提交独立 POST 令牌，
 * 响应头连续刷新令牌，选择弹窗真实调用不受影响且不污染全局 Fast.api/Table.api。
 * 运行：node tests/attachment-csrf/frontend.js
 */

var fs = require('fs');
var path = require('path');
var vm = require('vm');

var root = path.resolve(__dirname, '..', '..');

var results = [];
function assert(condition, name) {
    results.push([name, !!condition]);
    return !!condition;
}

function createHarness(file, tokenName, options) {
    options = options || {};
    var env = {
        tokenName: tokenName,
        tokenValue: 'token-initial',
        tokenPresent: options.tokenPresent !== false,
        categoryValue: 'image',
        selectedIds: [],
        ajaxCalls: [],
        layerOpens: [],
        layerCloses: [],
        confirms: [],
        refreshes: [],
        triggers: [],
        documentHandlers: [],
        tableConfigs: [],
        bindeventCalls: [],
        requireCalls: [],
        uploadBindings: [],
        buttonHandlers: [],
        tableOptions: {pk: 'id', extend: {}}
    };

    var tokenInput = {
        length: env.tokenPresent ? 1 : 0,
        val: function (value) {
            if (arguments.length) {
                env.tokenValue = value;
                return this;
            }
            return env.tokenPresent ? env.tokenValue : undefined;
        }
    };

    var noopChain = {
        on: function () { return noopChain; },
        off: function () { return noopChain; },
        find: function () { return noopChain; },
        data: function () { return noopChain; },
        trigger: function () { return noopChain; },
        val: function () { return ''; }
    };

    var table = {
        bootstrapTable: function (arg, extra) {
            if (arg && typeof arg === 'object') {
                env.tableConfigs.push(arg);
                return table;
            }
            if (arg === 'getOptions') {
                return env.tableOptions;
            }
            if (arg === 'refresh') {
                env.refreshes.push(extra || null);
                return table;
            }
            return table;
        },
        closest: function () { return noopChain; },
        on: function () { return table; },
        trigger: function (name) { env.triggers.push(name); return table; },
        data: function () { return table; }
    };

    var deleteButton = {
        off: function () { return deleteButton; },
        on: function (event, handler) {
            env.buttonHandlers.push({event: event, handler: handler});
            return deleteButton;
        }
    };

    var documentStub = {
        on: function (event, selector, handler) {
            env.documentHandlers.push({event: event, selector: selector, handler: handler});
            return documentStub;
        },
        off: function () { return documentStub; }
    };

    var $ = function (selector) {
        if (selector === documentStub) {
            return documentStub;
        }
        if (typeof selector === 'string') {
            if (selector.indexOf('input[name=') === 0) {
                return tokenInput;
            }
            if (selector === '#table') {
                return table;
            }
            if (selector === '#toolbar .btn-del') {
                return deleteButton;
            }
            if (selector === "select[name='category']") {
                return {val: function () { return env.categoryValue; }};
            }
            if (selector.indexOf('.filter-type') === 0 || selector === '.btn-refresh' || selector === '#toolbar .faupload') {
                return noopChain;
            }
        }
        return noopChain;
    };
    $.fn = {bootstrapTable: {defaults: {extend: {}}}};
    $.extend = function () {
        var args = Array.prototype.slice.call(arguments);
        var target = args.shift() || {};
        args.forEach(function (source) {
            if (!source) {
                return;
            }
            Object.keys(source).forEach(function (key) {
                target[key] = source[key];
            });
        });
        return target;
    };
    $.each = function (items, callback) {
        if (Array.isArray(items)) {
            items.forEach(function (item, index) { callback(index, item); });
        } else if (items) {
            Object.keys(items).forEach(function (key) { callback(key, items[key]); });
        }
    };

    var originalDelEvent = function () {};
    var originalAjax = function (options, success, error) {
        var call = {};
        Object.keys(options || {}).forEach(function (key) {
            call[key] = options[key];
        });
        if (call.beforeSend) {
            call.beforeSend({always: function (callback) { call.early = callback; }});
        }
        call.success = success;
        call.error = error;
        env.ajaxCalls.push(call);
        return {};
    };
    var originalMulti = function () {};

    var tableApi = {
        init: function (def) {
            if (def && def.extend) {
                $.fn.bootstrapTable.defaults.extend = $.extend({}, $.fn.bootstrapTable.defaults.extend, def.extend);
                env.tableOptions.extend = $.fn.bootstrapTable.defaults.extend;
            }
        },
        bindevent: function (t) {
            env.bindeventCalls.push(t);
        },
        selectedids: function () {
            return env.selectedIds.slice();
        },
        events: {
            operate: {
                'click .btn-delone': originalDelEvent,
                'click .btn-editone': function () {}
            }
        },
        formatter: {
            label: function () {},
            operate: function () {},
            text: function () {},
            search: function () {},
            datetime: function () {},
            normal: function () {},
            status: function () {}
        },
        multi: originalMulti
    };
    var tableModule = {api: tableApi};

    var fast = {
        api: {
            ajax: originalAjax,
            escape: function (value) { return value; },
            fixurl: function (url) { return url; },
            close: function () {}
        }
    };

    var layer = {
        alert: function (message) { env.alertMessage = message; },
        open: function (opts) {
            env.layerOpens.push(opts);
            return env.layerOpens.length;
        },
        close: function (index) {
            env.layerCloses.push(index);
        },
        confirm: function (msg, opts, cb) {
            env.confirms.push({msg: msg, opts: opts, cb: cb});
        }
    };

    var sandbox = {
        $: $,
        document: documentStub,
        console: console,
        Config: {categoryList: {image: 'Image'}},
        Template: function () { return '<select name="category"></select>'; },
        Layer: layer,
        Fast: fast,
        Table: tableModule,
        Backend: {api: {query: function () { return 'false'; }}},
        Form: {},
        require: function (deps, callback) {
            env.requireCalls.push(deps);
            if (Array.isArray(deps) && deps.indexOf('upload') !== -1 && typeof callback === 'function') {
                callback({api: {upload: function (element) { env.uploadBindings.push(element); }}});
            }
        },
        __: function (text) { return text; },
        window: {}
    };
    vm.createContext(sandbox);

    var controller = null;
    sandbox.define = function (deps, factory) {
        controller = factory(sandbox.$, undefined, sandbox.Backend, sandbox.Form, sandbox.Table);
    };
    var source = fs.readFileSync(file, 'utf8');
    vm.runInContext(source, sandbox, {filename: file});

    return {
        env: env,
        controller: controller,
        sandbox: sandbox,
        source: source,
        originalAjax: originalAjax,
        originalMulti: originalMulti,
        originalDelEvent: originalDelEvent,
        tokenInput: tokenInput,
        table: table,
        deleteButton: deleteButton
    };
}

function headerXhr(token) {
    return {
        getResponseHeader: function (name) {
            return name === '__token__' ? token : null;
        }
    };
}

function fakeEvent() {
    return {
        prevented: false,
        stopped: false,
        preventDefault: function () { this.prevented = true; },
        stopPropagation: function () { this.stopped = true; }
    };
}

function testPage(config) {
    var label = config.label;
    var tokenName = config.tokenName;
    var harness = createHarness(config.file, tokenName, {});
    var env = harness.env;
    var sandbox = harness.sandbox;

    assert(harness.source.indexOf('Fast.api.ajax =') === -1, label + '页面 JS 不覆盖全局 Fast.api.ajax');
    assert(harness.source.indexOf('Table.api.multi =') === -1, label + '页面 JS 不覆盖全局 Table.api.multi');

    var fastApiKeysBefore = Object.keys(sandbox.Fast.api).sort().join(',');
    var tableEventsKeysBefore = Object.keys(sandbox.Table.api.events.operate).sort().join(',');
    assert(typeof harness.controller.index === 'function' && typeof harness.controller.select === 'function', label + '页面 JS 暴露 index/select 入口');

    harness.controller.index();

    // 全局引用与共享事件对象未被修改
    assert(sandbox.Fast.api.ajax === harness.originalAjax, label + 'index 不替换 Fast.api.ajax');
    assert(sandbox.Table.api.multi === harness.originalMulti, label + 'index 不替换 Table.api.multi');
    assert(sandbox.Table.api.events.operate['click .btn-delone'] === harness.originalDelEvent, label + 'index 不修改共享 operate 事件对象');
    assert(Object.keys(sandbox.Fast.api).sort().join(',') === fastApiKeysBefore, label + 'index 不给 Fast.api 增加全局标记');
    assert(Object.keys(sandbox.Table.api.events.operate).sort().join(',') === tableEventsKeysBefore, label + 'index 不给共享事件增加字段');
    assert(env.tableConfigs.length === 1, label + '列表表格初始化一次');
    assert(env.bindeventCalls.length === 1, label + '调用共享表格事件绑定一次');

    var columns = env.tableConfigs[0].columns[0];
    var operateColumn = null;
    columns.forEach(function (column) {
        if (column.field === 'operate') {
            operateColumn = column;
        }
    });
    assert(operateColumn !== null, label + '列表包含 operate 列');
    var rowDeleteHandler = operateColumn && operateColumn.events ? operateColumn.events['click .btn-delone'] : null;
    assert(typeof rowDeleteHandler === 'function' && rowDeleteHandler !== harness.originalDelEvent, label + '单条删除使用页面独立令牌处理器');

    assert(env.buttonHandlers.length === 1, label + '批量删除绑定一个直接点击处理器');
    var toolbarHandler = env.buttonHandlers.length ? env.buttonHandlers[0].handler : null;
    assert(typeof toolbarHandler === 'function' && env.buttonHandlers[0].event.indexOf('attachmentDelete') !== -1, label + '批量删除绑定命名空间点击处理器');

    var classifyHandler = null;
    env.documentHandlers.forEach(function (item) {
        if (item.selector === '.btn-classify') {
            classifyHandler = item.handler;
        }
    });
    assert(typeof classifyHandler === 'function', label + '归类按钮绑定点击处理器');

    // 批量删除：提交 POST + 独立令牌，响应头刷新令牌
    env.selectedIds = ['1', '2'];
    var batchEvent = fakeEvent();
    toolbarHandler.call({}, batchEvent);
    assert(batchEvent.prevented && batchEvent.stopped, label + '批量删除阻止默认行为与冒泡');
    assert(env.confirms.length === 1, label + '批量删除弹出确认框');
    env.confirms[0].cb(11);
    assert(env.layerCloses.indexOf(11) !== -1, label + '批量删除确认后关闭提示层');
    assert(env.ajaxCalls.length === 1, label + '批量删除发起一次请求');
    var batchCall = env.ajaxCalls[0] || {};
    assert(batchCall.url === config.delUrl, label + '批量删除请求保留原路由');
    assert(String(batchCall.type).toLowerCase() === 'post', label + '批量删除使用 POST');
    assert(batchCall.url.indexOf('?') === -1 && batchCall.url.indexOf(tokenName) === -1, label + '批量删除不在 URL 携带令牌');
    assert(batchCall.data && batchCall.data.action === 'del' && batchCall.data.ids === '1,2', label + '批量删除保留 action/ids 参数');
    assert(batchCall.data && batchCall.data[tokenName] === 'token-initial', label + '批量删除提交独立命名字段令牌');
    assert(batchCall.data && typeof batchCall.data.__token__ === 'undefined', label + '批量删除不提交标准表单令牌');
    assert(typeof batchCall.complete === 'function' && typeof batchCall.success === 'function', label + '批量删除保留 complete/success 回调');
    batchCall.complete(headerXhr('token-refreshed-1'));
    assert(harness.tokenInput.val() === 'token-refreshed-1', label + '批量删除按响应头刷新令牌');
    batchCall.success({code: 1});
    assert(env.triggers.indexOf('uncheckbox') !== -1 && env.refreshes.length === 1, label + '批量删除成功后取消勾选并刷新表格');

    // 单条删除：使用最新令牌并再次刷新
    var rowEvent = fakeEvent();
    rowDeleteHandler.call({}, rowEvent, null, {id: 5}, 0);
    assert(rowEvent.prevented && rowEvent.stopped, label + '单条删除阻止默认行为与冒泡');
    assert(env.confirms.length === 2, label + '单条删除弹出确认框');
    env.confirms[1].cb(12);
    assert(env.layerCloses.indexOf(12) !== -1, label + '单条删除确认后关闭提示层');
    assert(env.ajaxCalls.length === 2, label + '单条删除发起一次请求');
    var rowCall = env.ajaxCalls[1] || {};
    assert(rowCall.url === config.delUrl && String(rowCall.type).toLowerCase() === 'post', label + '单条删除保持 POST 与原路由');
    assert(rowCall.data && rowCall.data.action === 'del' && rowCall.data.ids === '5', label + '单条删除提交目标附件ID');
    assert(rowCall.data && rowCall.data[tokenName] === 'token-refreshed-1', label + '单条删除复用响应头刷新的令牌');
    rowCall.complete(headerXhr('token-refreshed-2'));
    assert(harness.tokenInput.val() === 'token-refreshed-2', label + '单条删除按响应头再次刷新令牌');
    rowCall.success({code: 1});
    assert(env.refreshes.length === 2, label + '单条删除成功后刷新表格');

    // 再次单条删除，验证连续刷新闭环
    var rowEvent2 = fakeEvent();
    rowDeleteHandler.call({}, rowEvent2, null, {id: 7}, 0);
    env.confirms[2].cb(13);
    var rowCall2 = env.ajaxCalls[2] || {};
    assert(rowCall2.data && rowCall2.data.ids === '7' && rowCall2.data[tokenName] === 'token-refreshed-2', label + '连续单条删除使用最新刷新令牌');
    rowCall2.complete(headerXhr('token-refreshed-3'));
    assert(harness.tokenInput.val() === 'token-refreshed-3', label + '连续删除持续刷新令牌');

    // 归类：提交独立令牌并根据响应头刷新
    env.selectedIds = ['3', '4'];
    env.categoryValue = 'image';
    classifyHandler.call({});
    assert(env.layerOpens.length === 1, label + '归类弹出分类选择框');
    var classifyOpen = env.layerOpens[0];
    assert(typeof classifyOpen.yes === 'function', label + '归类确认按钮绑定提交回调');
    classifyOpen.yes(2, {});
    assert(env.ajaxCalls.length === 4, label + '归类发起一次请求');
    var classifyCall = env.ajaxCalls[3] || {};
    assert(classifyCall.url === config.classifyUrl, label + '归类请求保留原路由');
    assert(String(classifyCall.type).toLowerCase() === 'post', label + '归类使用 POST');
    assert(classifyCall.data && classifyCall.data.category === 'image' && classifyCall.data.ids === '3,4', label + '归类保留 category/ids 参数');
    assert(classifyCall.data && classifyCall.data[tokenName] === 'token-refreshed-3', label + '归类提交独立命名字段令牌');
    assert(classifyCall.data && typeof classifyCall.data.__token__ === 'undefined', label + '归类不提交标准表单令牌');
    assert(typeof classifyCall.complete === 'function', label + '归类包含令牌刷新回调');
    classifyCall.complete(headerXhr('token-classified'));
    assert(harness.tokenInput.val() === 'token-classified', label + '归类按响应头刷新令牌');
    classifyCall.success({});
    assert(env.layerCloses.indexOf(2) !== -1 && env.refreshes.length === 3, label + '归类成功后关闭弹窗并刷新表格');

    // 归类后继续批量删除，确认使用归类响应刷新后的令牌
    env.selectedIds = ['9'];
    toolbarHandler.call({}, fakeEvent());
    env.confirms[3].cb(14);
    var afterClassifyCall = env.ajaxCalls[4] || {};
    assert(afterClassifyCall.data && afterClassifyCall.data.ids === '9' && afterClassifyCall.data[tokenName] === 'token-classified', label + '归类后删除使用最新令牌');

    // 选择弹窗真实调用：无列表令牌输入时仍可初始化、上传和选择，不绑定删除处理器
    var selectHarness = createHarness(config.file, tokenName, {tokenPresent: false});
    selectHarness.controller.select();
    assert(selectHarness.env.tableConfigs.length === 1, label + '选择弹窗初始化表格一次');
    assert(selectHarness.env.tableConfigs[0].url === config.selectUrl, label + '选择弹窗列表请求指向 select 路由');
    assert(selectHarness.env.uploadBindings.length === 1, label + '选择弹窗绑定上传入口');
    assert(selectHarness.env.buttonHandlers.length === 0, label + '选择弹窗不绑定列表删除处理器');
    assert(selectHarness.sandbox.Fast.api.ajax === selectHarness.originalAjax, label + '选择弹窗不替换 Fast.api.ajax');
    assert(selectHarness.sandbox.Table.api.multi === selectHarness.originalMulti, label + '选择弹窗不替换 Table.api.multi');
}

testPage({
    label: '平台附件',
    file: path.join(root, 'public', 'assets', 'js', 'backend', 'general', 'attachment.js'),
    tokenName: '__token_general_attachment_index__',
    delUrl: 'general.attachment/del',
    classifyUrl: 'general.attachment/classify',
    selectUrl: 'general.attachment/select'
});

testPage({
    label: '租户附件',
    file: path.join(root, 'public', 'assets', 'js', 'tenant', 'general', 'tenant_attachment.js'),
    tokenName: '__token_general_tenant_attachment_index__',
    delUrl: 'general.tenant_attachment/del',
    classifyUrl: 'general.tenant_attachment/classify',
    selectUrl: 'general.tenant_attachment/select'
});

function openIndexPage(config) {
    var harness = createHarness(config.file, config.tokenName, {});
    var env = harness.env;
    harness.controller.index();
    var rowDeleteHandler = null;
    env.tableConfigs[0].columns[0].forEach(function (column) {
        if (column.field === 'operate' && column.events && typeof column.events['click .btn-delone'] === 'function') {
            rowDeleteHandler = column.events['click .btn-delone'];
        }
    });
    var classifyHandler = null;
    env.documentHandlers.forEach(function (item) {
        if (item.selector === '.btn-classify') {
            classifyHandler = item.handler;
        }
    });
    return {
        harness: harness,
        env: env,
        rowDeleteHandler: rowDeleteHandler,
        toolbarHandler: env.buttonHandlers[0] ? env.buttonHandlers[0].handler : null,
        classifyHandler: classifyHandler
    };
}

function respond(call, mode, token) {
    if (mode === 'success') {
        if (typeof call.success === 'function') {
            call.success({code: 1, msg: 'ok', data: null});
        }
    } else if (typeof call.error === 'function') {
        call.error({status: mode === 'network' ? 500 : 200, statusText: mode === 'network' ? 'Internal Server Error' : 'OK'});
    }
    if (typeof call.complete === 'function') {
        call.complete(headerXhr(token));
    }
}

function lastModal(env) {
    return env.layerOpens[env.layerOpens.length - 1];
}

function lastConfirm(env) {
    return env.confirms[env.confirms.length - 1];
}

function testSubmissionGuards(config) {
    var label = config.label + '[并发]';
    var page = openIndexPage(config);
    var env = page.env;

    // 批量删除慢请求期间重复回车/点击确认
    env.selectedIds = ['1', '2'];
    page.toolbarHandler.call({}, fakeEvent());
    lastConfirm(env).cb(21);
    lastConfirm(env).cb(21);
    lastConfirm(env).cb(21);
    assert(env.ajaxCalls.length === 1, label + '慢请求期间重复触发批量删除确认只发送一次');
    assert(env.layerCloses.length === 1, label + '重复触发批量删除确认不重复关闭提示层');
    respond(env.ajaxCalls[0], 'success', 'token-slow-batch');
    assert(env.refreshes.length === 1, label + '慢请求完成后仅刷新一次表格');

    // 批量删除完成后关闭动画期间调用旧回调，不得再次成功提交
    lastConfirm(env).cb(21);
    assert(env.ajaxCalls.length === 1, label + '批量删除旧回调在完成后不能再次提交');
    assert(env.layerCloses.length === 1, label + '批量删除旧回调不重复关闭提示层');

    // 单条删除慢请求重复触发，以及快速完成后的旧回调
    page.rowDeleteHandler.call({}, fakeEvent(), null, {id: 5}, 0);
    var singleConfirm = lastConfirm(env);
    singleConfirm.cb(22);
    singleConfirm.cb(22);
    assert(env.ajaxCalls.length === 2, label + '慢请求期间重复触发单条删除确认只发送一次');
    assert(env.ajaxCalls[1].data && env.ajaxCalls[1].data.ids === '5', label + '单条删除请求目标正确');
    assert(env.ajaxCalls[1].data[config.tokenName] === 'token-slow-batch', label + '单条删除使用刷新后的令牌');
    respond(env.ajaxCalls[1], 'success', 'token-slow-single');
    assert(env.refreshes.length === 2, label + '单条删除慢请求完成后刷新一次表格');
    singleConfirm.cb(22);
    assert(env.ajaxCalls.length === 2, label + '单条删除旧回调在完成后不能再次提交');

    // 归类慢请求重复触发，以及成功后关闭动画期间的旧回调
    env.selectedIds = ['3', '4'];
    env.categoryValue = 'image';
    page.classifyHandler.call({});
    var modal = lastModal(env);
    modal.yes(31, {});
    modal.yes(31, {});
    assert(env.ajaxCalls.length === 3, label + '归类慢请求期间重复回车只发送一次');
    assert(env.ajaxCalls[2].data && env.ajaxCalls[2].data[config.tokenName] === 'token-slow-single', label + '归类使用刷新后的令牌');
    respond(env.ajaxCalls[2], 'success', 'token-slow-classify');
    assert(env.layerCloses.indexOf(31) !== -1, label + '归类成功关闭弹窗');
    modal.yes(31, {});
    assert(env.ajaxCalls.length === 3, label + '归类成功后关闭动画期间旧回调不能再次提交');
}

function testRetryAndCrossEntry(config) {
    var label = config.label + '[重试/竞争]';
    var page = openIndexPage(config);
    var env = page.env;

    // 归类业务失败、网络错误后保持弹窗开启，用刷新令牌重试
    env.selectedIds = ['3', '4'];
    env.categoryValue = 'image';
    page.classifyHandler.call({});
    var modal = lastModal(env);
    modal.yes(41, {});
    var first = env.ajaxCalls[0] || {};
    assert(env.ajaxCalls.length === 1 && first.data[config.tokenName] === 'token-initial', label + '归类首次提交使用初始令牌');
    respond(first, 'failure', 'token-after-fail');
    assert(env.layerCloses.length === 0 && env.ajaxCalls.length === 1, label + '归类业务失败不关闭弹窗');
    assert(page.harness.tokenInput.val() === 'token-after-fail', label + '归类业务失败后令牌刷新');

    modal.yes(41, {});
    var second = env.ajaxCalls[1] || {};
    assert(env.ajaxCalls.length === 2, label + '归类业务失败后可在原弹窗重试');
    assert(second.data && second.data[config.tokenName] === 'token-after-fail', label + '归类重试使用业务失败刷新的新令牌');
    respond(second, 'network', 'token-after-net');
    assert(env.layerCloses.length === 0 && env.ajaxCalls.length === 2, label + '归类网络错误不关闭弹窗');
    assert(page.harness.tokenInput.val() === 'token-after-net', label + '归类网络错误后令牌刷新');

    modal.yes(41, {});
    var third = env.ajaxCalls[2] || {};
    assert(env.ajaxCalls.length === 3, label + '归类网络错误后可再次重试');
    assert(third.data && third.data[config.tokenName] === 'token-after-net', label + '归类二次重试使用网络错误刷新的令牌');
    respond(third, 'success', 'token-after-classify');
    assert(env.layerCloses.indexOf(41) !== -1, label + '归类成功后关闭原弹窗');
    modal.yes(41, {});
    assert(env.ajaxCalls.length === 3, label + '归类成功后旧回调不重复提交');

    // 跨入口并行：归类未完成时，单条/批量删除确认不得发送
    page.classifyHandler.call({});
    var modal2 = lastModal(env);
    modal2.yes(42, {});
    var pending = env.ajaxCalls[3] || {};
    assert(env.ajaxCalls.length === 4 && pending.data[config.tokenName] === 'token-after-classify', label + '跨入口归类使用最新令牌');

    page.rowDeleteHandler.call({}, fakeEvent(), null, {id: 8}, 0);
    var rowConfirm = lastConfirm(env);
    rowConfirm.cb(43);
    assert(env.ajaxCalls.length === 4, label + '归类未完成时单条删除确认不发送');

    env.selectedIds = ['9'];
    page.toolbarHandler.call({}, fakeEvent());
    var batchConfirm = lastConfirm(env);
    batchConfirm.cb(44);
    assert(env.ajaxCalls.length === 4, label + '归类未完成时批量删除确认不发送');

    // 归类失败释放忙碌后，原删除确认可用刷新令牌提交
    respond(pending, 'failure', 'token-cross');
    rowConfirm.cb(43);
    assert(env.ajaxCalls.length === 5, label + '跨入口释放后原单条删除确认可提交');
    var rowRetry = env.ajaxCalls[4] || {};
    assert(rowRetry.data && rowRetry.data.ids === '8' && rowRetry.data[config.tokenName] === 'token-cross', label + '跨入口释放后单条删除使用刷新令牌');
    respond(rowRetry, 'success', 'token-cross-done');

    // 成功后新开确认使用最新令牌
    page.rowDeleteHandler.call({}, fakeEvent(), null, {id: 10}, 0);
    var newConfirm = lastConfirm(env);
    newConfirm.cb(45);
    var newCall = env.ajaxCalls[5] || {};
    assert(env.ajaxCalls.length === 6, label + '成功后仍可新开单条删除确认');
    assert(newCall.data && newCall.data.ids === '10' && newCall.data[config.tokenName] === 'token-cross-done', label + '新开确认使用最新令牌');

    // 删除失败后确认关闭，可新开确认重试
    respond(newCall, 'failure', 'token-del-fail');
    assert(env.layerCloses.indexOf(45) !== -1, label + '删除失败原确认已关闭');
    page.rowDeleteHandler.call({}, fakeEvent(), null, {id: 11}, 0);
    var reopenConfirm = lastConfirm(env);
    reopenConfirm.cb(46);
    var reopenCall = env.ajaxCalls[6] || {};
    assert(env.ajaxCalls.length === 7, label + '删除失败后可新开确认重试');
    assert(reopenCall.data && reopenCall.data.ids === '11' && reopenCall.data[config.tokenName] === 'token-del-fail', label + '删除重试使用失败响应刷新的令牌');
    respond(reopenCall, 'success', 'token-del-ok');

    // 删除请求未完成时归类不得发送，释放后同一归类弹窗可用最新令牌提交
    page.rowDeleteHandler.call({}, fakeEvent(), null, {id: 12}, 0);
    var blockingConfirm = lastConfirm(env);
    blockingConfirm.cb(48);
    var blockingCall = env.ajaxCalls[7] || {};
    assert(env.ajaxCalls.length === 8, label + '阻塞用删除请求已发送');
    page.classifyHandler.call({});
    var modal3 = lastModal(env);
    modal3.yes(49, {});
    assert(env.ajaxCalls.length === 8, label + '删除未完成时归类不发送');
    respond(blockingCall, 'success', 'token-del-block-done');
    modal3.yes(49, {});
    var classifyAfter = env.ajaxCalls[8] || {};
    assert(env.ajaxCalls.length === 9, label + '删除释放后归类弹窗可发送');
    assert(classifyAfter.data && classifyAfter.data.ids === '9' && classifyAfter.data[config.tokenName] === 'token-del-block-done', label + '删除释放后归类使用刷新令牌');
    respond(classifyAfter, 'success', 'token-del-final');
}

function testSyncException(config) {
    var label = config.label + '[同步异常]';
    var page = openIndexPage(config);
    var env = page.env;
    var savedAjax = page.harness.sandbox.Fast.api.ajax;

    // 归类同步异常后释放忙碌状态，可重试
    env.selectedIds = ['1'];
    page.classifyHandler.call({});
    var modal = lastModal(env);
    var thrown = false;
    page.harness.sandbox.Fast.api.ajax = function () {
        throw new Error('sync boom');
    };
    try {
        modal.yes(51, {});
    } catch (e) {
        thrown = true;
    }
    assert(thrown, label + '归类同步异常向调用方抛出');
    page.harness.sandbox.Fast.api.ajax = savedAjax;
    modal.yes(51, {});
    var retryClassify = env.ajaxCalls[0] || {};
    assert(env.ajaxCalls.length === 1, label + '归类同步异常后忙碌状态释放可重试');
    assert(retryClassify.data && retryClassify.data[config.tokenName] === 'token-initial', label + '归类同步异常重试使用当前令牌');
    respond(retryClassify, 'success', 'token-sync-done');

    // 删除同步异常后释放忙碌状态，原确认可重试
    page.rowDeleteHandler.call({}, fakeEvent(), null, {id: 20}, 0);
    var confirm = lastConfirm(env);
    thrown = false;
    page.harness.sandbox.Fast.api.ajax = function () {
        throw new Error('sync boom');
    };
    try {
        confirm.cb(52);
    } catch (e) {
        thrown = true;
    }
    assert(thrown, label + '删除同步异常向调用方抛出');
    page.harness.sandbox.Fast.api.ajax = savedAjax;
    confirm.cb(52);
    var retryDelete = env.ajaxCalls[1] || {};
    assert(env.ajaxCalls.length === 2, label + '删除同步异常后忙碌状态释放可重试');
    assert(retryDelete.data && retryDelete.data.ids === '20' && retryDelete.data[config.tokenName] === 'token-sync-done', label + '删除同步异常重试使用最新令牌');
    respond(retryDelete, 'success', 'token-sync-end');
    confirm.cb(52);
    assert(env.ajaxCalls.length === 2, label + '删除成功后旧确认回调不再提交');
}

[{
    label: '平台附件',
    file: path.join(root, 'public', 'assets', 'js', 'backend', 'general', 'attachment.js'),
    tokenName: '__token_general_attachment_index__',
    delUrl: 'general.attachment/del',
    classifyUrl: 'general.attachment/classify',
    selectUrl: 'general.attachment/select'
}, {
    label: '租户附件',
    file: path.join(root, 'public', 'assets', 'js', 'tenant', 'general', 'tenant_attachment.js'),
    tokenName: '__token_general_tenant_attachment_index__',
    delUrl: 'general.tenant_attachment/del',
    classifyUrl: 'general.tenant_attachment/classify',
    selectUrl: 'general.tenant_attachment/select'
}].forEach(function (config) {
    ['success', 'error'].forEach(function (mode) {
        var page = openIndexPage(config);
        var env = page.env;
        env.selectedIds = ['3'];
        env.categoryValue = 'image';
        page.classifyHandler.call({});
        var modal = lastModal(env);
        modal.yes(70, {});
        var call = env.ajaxCalls[0];
        var xhr = headerXhr('next');
        if (call.early) {
            call.early(mode === 'success' ? {} : xhr, mode, mode === 'success' ? xhr : 'error');
        }
        env.refreshes.push = function () { throw new Error('UI'); };
        try {
            if (mode === 'success') {
                call.success({});
            } else {
                throw new Error('UI');
            }
        } catch (e) {
            assert(e.message === 'UI', config.label + '模拟界面异常');
        }
        if (mode === 'success') {
            assert(env.layerCloses.indexOf(70) !== -1, config.label + '刷新异常仍关闭成功的归类弹窗');
        }
        page.toolbarHandler.call({}, fakeEvent());
        lastConfirm(env).cb(71);
        assert(env.ajaxCalls.length === 2 && env.ajaxCalls[1].data[config.tokenName] === 'next', config.label + mode + '界面异常后可用新令牌');
    });
    var expired = openIndexPage(config);
    expired.env.selectedIds = ['3'];
    expired.toolbarHandler.call({}, fakeEvent());
    lastConfirm(expired.env).cb(72);
    var response = headerXhr('ignored');
    response.responseJSON = {data: {list_page_expired: true}};
    expired.env.ajaxCalls[0].complete(response);
    assert(expired.env.tokenValue === '' && expired.env.alertMessage === 'Please reload this page', config.label + '过期页面丢弃令牌并提示重载');
    testSubmissionGuards(config);
    testRetryAndCrossEntry(config);
    testSyncException(config);
});

var failed = 0;
results.forEach(function (item) {
    console.log((item[1] ? '[PASS] ' : '[FAIL] ') + item[0]);
    if (!item[1]) {
        failed++;
    }
});
console.log('TOTAL: ' + results.length + ', FAILED: ' + failed);
process.exit(failed > 0 ? 1 : 0);
