'use strict';

/**
 * Node 模拟回归测试：加载真实 backend/auth/group.js 与 tenant/auth/tenant_auth_group.js，
 * 验证角色权限树异步加载乱序响应、延迟 ready.jstree 就绪、旧实例迟到回调、异常 data 拒绝、
 * 加载中/失败保存拦截、空选择语义、失败重试、重复绑定、上下级联动与弹窗关闭清理。
 * 运行：node tests/role-rules/roletree-async-test.js
 */

var path = require('path');
var root = path.resolve(__dirname, '..', '..');

var results = [];

// 记录单项断言结果
function assert(condition, name) {
    results.push([name, !!condition]);
    if (!condition) {
        console.error('[FAIL] ' + name);
    }
    return !!condition;
}

// 创建轻量 DOM/事件元素桩
function createNode(tag, className) {
    var node = {
        tag: tag || 'div',
        className: className || '',
        textContent: '',
        children: [],
        text: function (value) {
            if (typeof value === 'undefined') {
                return node.textContent;
            }
            node.textContent = String(value);
            return node;
        },
        append: function (child) {
            node.children.push(child);
            return node;
        }
    };
    return node;
}

// 递归提取容器内纯文本
function collectText(node) {
    if (typeof node === 'string') {
        return node;
    }
    if (!node) {
        return '';
    }
    var parts = [];
    if (node.textContent) {
        parts.push(node.textContent);
    }
    if (Array.isArray(node.children)) {
        node.children.forEach(function (child) {
            parts.push(collectText(child));
        });
    }
    return parts.join('');
}

// 在容器中查找指定类名节点
function findByClass(nodes, cls) {
    for (var i = 0; i < nodes.length; i++) {
        var item = nodes[i];
        if (!item || typeof item === 'string') {
            continue;
        }
        if (item.className && item.className.split(/\s+/).indexOf(cls) > -1) {
            return item;
        }
        if (Array.isArray(item.children)) {
            var nested = findByClass(item.children, cls);
            if (nested) {
                return nested;
            }
        }
    }
    return null;
}

// 解析 jQuery 风格事件名与多级命名空间（如 ready.jstree.roletree）
function parseEventSpec(spec) {
    var parts = spec.split('.');
    var type = parts[0] || '';
    var namespaces = parts.slice(1).filter(Boolean);
    return {type: type, namespaces: namespaces};
}

// 构建隔离的页面测试环境并加载真实控制器脚本
function createHarness(scriptRelPath, options) {
    options = options || {};
    var ajaxCalls = [];
    var toastrErrors = [];
    var submitCallback = null;
    var jstreeCalls = [];
    var instanceSeq = 0;

    var docHandlers = [];
    var winHandlers = [];
    var formHandlers = [];
    var treeHandlers = [];

    // 注册带多级命名空间的事件处理器
    function addHandler(list, events, selector, fn, once) {
        if (typeof selector === 'function') {
            once = fn;
            fn = selector;
            selector = null;
        }
        events.split(/\s+/).forEach(function (ev) {
            if (!ev) {
                return;
            }
            var parsed = parseEventSpec(ev);
            list.push({
                type: parsed.type,
                namespaces: parsed.namespaces,
                selector: selector,
                fn: fn,
                once: !!once
            });
        });
    }

    // 按事件名或多级命名空间移除事件处理器（需包含全部指定命名空间）
    function removeHandler(list, events) {
        events.split(/\s+/).forEach(function (ev) {
            if (!ev) {
                return;
            }
            var parsed = parseEventSpec(ev);
            for (var i = list.length - 1; i >= 0; i--) {
                var item = list[i];
                var typeMatch = !parsed.type || item.type === parsed.type;
                var nsMatch = parsed.namespaces.every(function (ns) {
                    return item.namespaces.indexOf(ns) > -1;
                });
                if (typeMatch && nsMatch) {
                    list.splice(i, 1);
                }
            }
        });
    }

    // 触发匹配事件处理器
    function triggerHandlers(list, type, selector, context, eventObj, extraArg) {
        var matched = list.slice().filter(function (item) {
            return item.type === type && item.selector === selector;
        });
        matched.forEach(function (item) {
            if (item.once) {
                var idx = list.indexOf(item);
                if (idx > -1) {
                    list.splice(idx, 1);
                }
            }
            item.fn.call(context, eventObj || {preventDefault: function () {}}, extraArg);
        });
    }

    var submitBtn = {
        length: 1,
        disabledProp: true,
        hasDisabledClass: true,
        prop: function (name, val) {
            if (name === 'disabled') {
                if (typeof val === 'undefined') {
                    return submitBtn.disabledProp;
                }
                submitBtn.disabledProp = !!val;
            }
            return submitBtn;
        },
        toggleClass: function (cls, state) {
            if (cls === 'disabled') {
                submitBtn.hasDisabledClass = !!state;
            }
            return submitBtn;
        },
        removeClass: function (cls) {
            if (cls === 'disabled') {
                submitBtn.hasDisabledClass = false;
            }
            return submitBtn;
        }
    };

    var rulesInput = {
        length: 1,
        value: typeof options.initialRules === 'string' ? options.initialRules : '',
        writeCount: 0,
        val: function (v) {
            if (typeof v === 'undefined') {
                return rulesInput.value;
            }
            rulesInput.value = String(v);
            rulesInput.writeCount++;
            return rulesInput;
        }
    };

    var pidSelect = {
        length: 1,
        _val: typeof options.initialPid !== 'undefined' ? options.initialPid : '1',
        _data: {
            id: options.rowId,
            pid: options.rowPid
        },
        val: function (v) {
            if (typeof v === 'undefined') {
                return pidSelect._val;
            }
            pidSelect._val = v;
            return pidSelect;
        },
        data: function (k) {
            return pidSelect._data[k];
        },
        trigger: function (type) {
            triggerHandlers(docHandlers, type, "select[name='row[pid]']", pidSelect);
            return pidSelect;
        },
        change: function () {
            return pidSelect.trigger('change');
        }
    };

    var checkAllBox = {
        length: 1,
        checked: false,
        prop: function (name, val) {
            if (name === 'checked') {
                if (typeof val === 'undefined') {
                    return checkAllBox.checked;
                }
                checkAllBox.checked = !!val;
            }
            return checkAllBox;
        }
    };

    var expandAllBox = {
        length: 1,
        checked: false,
        prop: function (name, val) {
            if (name === 'checked') {
                if (typeof val === 'undefined') {
                    return expandAllBox.checked;
                }
                expandAllBox.checked = !!val;
            }
            return expandAllBox;
        }
    };

    var bothBoxes = {
        length: 2,
        prop: function (name, val) {
            if (name === 'checked') {
                checkAllBox.checked = !!val;
                expandAllBox.checked = !!val;
            }
            return bothBoxes;
        }
    };

    var treeState = {
        mounted: false,
        ready: false,
        instance: null,
        data: null,
        selectedIds: [],
        nodesById: {},
        children: []
    };

    // 将待解析数据应用到树实例并触发 ready.jstree（模拟真实 jsTree Worker 完成后就绪）
    function emitTreeReady(targetInstance) {
        var inst = targetInstance || treeState.instance;
        if (inst && inst === treeState.instance && treeState.mounted) {
            treeState.ready = true;
            treeState.nodesById = {};
            treeState.selectedIds = [];
            if (Array.isArray(treeState.data)) {
                var parentMap = {};
                treeState.data.forEach(function (n) {
                    parentMap[String(n.id)] = n.parent ? String(n.parent) : '#';
                });
                treeState.data.forEach(function (n) {
                    var parents = [];
                    var cur = parentMap[String(n.id)];
                    while (cur && cur !== '#') {
                        parents.push(cur);
                        cur = parentMap[cur];
                    }
                    parents.push('#');
                    treeState.nodesById[String(n.id)] = {id: String(n.id), parents: parents};
                    if (n.state && n.state.selected) {
                        treeState.selectedIds.push(String(n.id));
                    }
                });
            }
        }
        triggerHandlers(treeHandlers, 'ready', null, treeview, {type: 'ready'}, {instance: inst});
    }

    var treeview = {
        length: 1,
        off: function (ev) {
            removeHandler(treeHandlers, ev);
            return treeview;
        },
        on: function (ev, fn) {
            addHandler(treeHandlers, ev, null, fn, false);
            return treeview;
        },
        one: function (ev, fn) {
            addHandler(treeHandlers, ev, null, fn, true);
            return treeview;
        },
        empty: function () {
            treeState.children = [];
            return treeview;
        },
        append: function (child) {
            treeState.children.push(child);
            return treeview;
        },
        jstree: function (arg) {
            jstreeCalls.push(arg);
            if (arg === true) {
                return treeState.mounted ? treeState.instance : false;
            }
            if (arg === 'destroy') {
                treeState.mounted = false;
                treeState.ready = false;
                treeState.instance = null;
                treeState.data = null;
                treeState.selectedIds = [];
                treeState.nodesById = {};
                return treeview;
            }
            if (arg === 'get_all_checked') {
                if (!treeState.mounted) {
                    return treeview;
                }
                // 未就绪前真实 jsTree 节点尚未解析完毕，get_selected 返回空数组
                var selected = treeState.ready ? treeState.selectedIds.slice() : [];
                var coreInst = {
                    get_selected: function () {
                        return selected;
                    },
                    get_node: function (id) {
                        return treeState.nodesById[String(id)] || {id: String(id), parents: ['#']};
                    }
                };
                return $.jstree.core.prototype.get_all_checked.call(coreInst, false);
            }
            if (arg === 'check_all') {
                if (treeState.mounted && treeState.ready && Array.isArray(treeState.data)) {
                    treeState.selectedIds = treeState.data.map(function (n) { return String(n.id); });
                }
                return treeview;
            }
            if (arg === 'uncheck_all') {
                if (treeState.mounted && treeState.ready) {
                    treeState.selectedIds = [];
                }
                return treeview;
            }
            if (arg === 'open_all' || arg === 'close_all') {
                return treeview;
            }
            if (arg && typeof arg === 'object' && arg.core) {
                treeState.mounted = true;
                treeState.ready = false;
                treeState.instance = {id: ++instanceSeq};
                treeState.data = arg.core.data;
                treeState.nodesById = {};
                treeState.selectedIds = [];
                return treeview;
            }
            return treeview;
        }
    };

    var formStub = {
        length: 1,
        off: function (ev) {
            removeHandler(formHandlers, ev);
            return formStub;
        },
        on: function (ev, sel, fn) {
            addHandler(formHandlers, ev, sel, fn, false);
            return formStub;
        }
    };

    var docStub = {
        off: function (ev) {
            removeHandler(docHandlers, ev);
            return docStub;
        },
        on: function (ev, sel, fn) {
            addHandler(docHandlers, ev, sel, fn, false);
            return docStub;
        }
    };

    var winStub = {
        off: function (ev) {
            removeHandler(winHandlers, ev);
            return winStub;
        },
        on: function (ev, fn) {
            addHandler(winHandlers, ev, null, fn, false);
            return winStub;
        }
    };

    var $ = function (selector, context) {
        if (selector === docStub) {
            return docStub;
        }
        if (selector === winStub) {
            return winStub;
        }
        if (selector === pidSelect) {
            return pidSelect;
        }
        if (selector === checkAllBox) {
            return checkAllBox;
        }
        if (selector === expandAllBox) {
            return expandAllBox;
        }
        if (selector === "form[role=form]") {
            return formStub;
        }
        if (selector === "select[name='row[pid]']") {
            return pidSelect;
        }
        if (selector === "#treeview") {
            return treeview;
        }
        if (selector === "input[name='row[rules]']") {
            return rulesInput;
        }
        if (selector === "#checkall") {
            return checkAllBox;
        }
        if (selector === "#expandall") {
            return expandAllBox;
        }
        if (selector === "#checkall, #expandall") {
            return bothBoxes;
        }
        if (typeof selector === 'string' && selector.indexOf('[type=submit]') > -1) {
            return submitBtn;
        }
        if (typeof selector === 'string' && selector.indexOf("option[value='") === 0) {
            var match = selector.match(/^option\[value='([^']*)'\]$/);
            var targetVal = match ? match[1] : '';
            return {
                prop: function (name, checked) {
                    if (name === 'selected' && checked && context === pidSelect) {
                        pidSelect._val = targetVal;
                    }
                    return this;
                },
                change: function () {
                    return pidSelect.trigger('change');
                }
            };
        }
        if (typeof selector === 'string' && selector.charAt(0) === '<') {
            var tagMatch = selector.match(/^<(\w+)/);
            var clsMatch = selector.match(/class="([^"]+)"/);
            return createNode(tagMatch ? tagMatch[1] : 'div', clsMatch ? clsMatch[1] : '');
        }
        return {
            length: 0,
            attr: function () { return this; },
            prop: function () { return this; },
            toggleClass: function () { return this; }
        };
    };

    $.jstree = {
        core: {prototype: {}},
        reference: function (el) {
            return (el === treeview && treeState.mounted) ? treeState.instance : null;
        }
    };
    $.isArray = Array.isArray;
    $.grep = function (arr, fn) {
        return arr.filter(function (v, i) { return fn(v, i, arr); });
    };
    $.map = function (arr, fn) {
        return arr.map(fn);
    };
    $.proxy = function (fn, ctx) {
        return fn.bind(ctx);
    };
    $.ajax = function (opts) {
        var record = {
            url: opts.url,
            type: opts.type,
            dataType: opts.dataType,
            data: opts.data,
            aborted: false,
            resolve: function (ret) {
                if (typeof opts.success === 'function') {
                    opts.success(ret);
                }
                if (typeof opts.complete === 'function') {
                    opts.complete(xhr, 'success');
                }
            },
            reject: function (errObj, textStatus, errorThrown) {
                if (typeof opts.error === 'function') {
                    opts.error(errObj, textStatus || 'error', errorThrown || '');
                }
                if (typeof opts.complete === 'function') {
                    opts.complete(xhr, textStatus || 'error');
                }
            }
        };
        var xhr = {
            abort: function () {
                record.aborted = true;
            }
        };
        record.xhr = xhr;
        ajaxCalls.push(record);
        return xhr;
    };

    global.document = docStub;
    global.window = winStub;
    global.__ = function (text) {
        return text;
    };

    var Backend = {
        api: {
            toastr: {
                error: function (msg) {
                    toastrErrors.push(msg);
                }
            }
        }
    };
    var Table = {
        api: {
            init: function () {},
            bindevent: function () {},
            formatter: {status: function () {}, operate: function () {}},
            events: {operate: {}}
        }
    };
    var Form = {
        api: {
            bindevent: function ($form, success, error, submit) {
                submitBtn.removeClass('disabled');
                submitCallback = submit;
            }
        }
    };

    var controller = null;
    global.define = function (deps, factory) {
        controller = factory($, undefined, Backend, Table, Form, undefined);
    };

    var fullPath = path.join(root, scriptRelPath);
    delete require.cache[require.resolve(fullPath)];
    require(fullPath);

    return {
        controller: controller,
        ajaxCalls: ajaxCalls,
        toastrErrors: toastrErrors,
        jstreeCalls: jstreeCalls,
        treeState: treeState,
        treeview: treeview,
        submitBtn: submitBtn,
        rulesInput: rulesInput,
        pidSelect: pidSelect,
        checkAllBox: checkAllBox,
        expandAllBox: expandAllBox,
        docHandlers: docHandlers,
        winHandlers: winHandlers,
        formHandlers: formHandlers,
        treeHandlers: treeHandlers,
        submit: function () {
            return submitCallback ? submitCallback.call(formStub) : true;
        },
        emitReady: function (inst) {
            emitTreeReady(inst);
        },
        switchPid: function (val) {
            pidSelect.val(val);
            pidSelect.trigger('change');
        },
        clickRetry: function () {
            triggerHandlers(docHandlers, 'click', '#treeview .btn-roletree-retry', {});
        },
        clickCheckAll: function (checked) {
            checkAllBox.prop('checked', checked);
            triggerHandlers(docHandlers, 'click', '#checkall', checkAllBox);
        },
        clickExpandAll: function (checked) {
            expandAllBox.prop('checked', checked);
            triggerHandlers(docHandlers, 'click', '#expandall', expandAllBox);
        },
        closeModal: function (mode) {
            if (mode === 'layer-close') {
                triggerHandlers(formHandlers, 'click', '.layer-close', formStub);
            } else {
                triggerHandlers(winHandlers, 'beforeunload', null, winStub);
            }
        },
        getTreeStatusText: function () {
            return treeState.children.map(collectText).join('');
        },
        hasRetryButton: function () {
            return !!findByClass(treeState.children, 'btn-roletree-retry');
        }
    };
}

// 针对单个角色组脚本执行完整异步权限树回归套件
function runSuite(label, scriptRelPath, expectedUrl) {
    // 1. 首载：加载中与 success 返回但 ready.jstree 未触发前均阻止保存；ready.jstree 后允许保存
    var h1 = createHarness(scriptRelPath, {initialPid: '1', rowId: '5', rowPid: '1', initialRules: '10,11'});
    h1.controller.edit();
    assert(h1.ajaxCalls.length === 1 && h1.ajaxCalls[0].url === expectedUrl, label + ' 首载发起正确的 roletree 请求');
    assert(h1.submitBtn.disabledProp === true && h1.submitBtn.hasDisabledClass === true, label + ' 首载加载中禁用提交按钮');
    assert(h1.submit() === false, label + ' 首载加载中提交被拦截');
    assert(h1.rulesInput.writeCount === 0 && h1.rulesInput.value === '10,11', label + ' 加载中拦截不改写 row[rules]');
    assert(h1.toastrErrors[h1.toastrErrors.length - 1] === '权限树正在加载中，请稍候再提交', label + ' 加载中提交提示加载中');

    var jstreeCallsBeforeCheckAll = h1.jstreeCalls.length;
    h1.clickCheckAll(true);
    h1.clickExpandAll(true);
    assert(h1.jstreeCalls.length === jstreeCallsBeforeCheckAll, label + ' 加载中点击全选/展开不操作未就绪树');

    var externalReadyFired = 0;
    h1.treeview.one('ready.jstree', function () {
        externalReadyFired++;
    });

    h1.ajaxCalls[0].resolve({
        code: 1,
        data: [
            {id: '10', parent: '#', text: 'Parent', state: {selected: false}},
            {id: '11', parent: '10', text: 'Child', state: {selected: true}}
        ]
    });
    // 关键回归：success 收到 JSON 后、ready.jstree 尚未触发前仍不可提交（防 Worker 未完成清空权限）
    assert(h1.treeState.mounted === true && h1.treeState.ready === false, label + ' success 后树已挂载但尚未 ready.jstree');
    assert(h1.submitBtn.disabledProp === true && h1.submit() === false, label + ' success 后 ready.jstree 前提交被拦截');
    assert(h1.rulesInput.writeCount === 0 && h1.rulesInput.value === '10,11', label + ' ready.jstree 前拦截不清空 row[rules]');

    h1.emitReady();
    assert(externalReadyFired === 1, label + ' 销毁旧树仅解绑 .roletree 命名空间，不误删外部 ready.jstree 监听');
    assert(h1.submitBtn.disabledProp === false && h1.submitBtn.hasDisabledClass === false, label + ' ready.jstree 触发后启用提交按钮');
    assert(h1.submit() === true && h1.rulesInput.value === '11,10', label + ' ready.jstree 后提交写入包含父级的选中节点');

    // 2. 正常空选择语义：用户清空勾选或父级返回合法空数组 [] 且 ready.jstree 后均允许正常保存空权限
    h1.clickCheckAll(false);
    assert(h1.submit() === true && h1.rulesInput.value === '', label + ' 已就绪树清空勾选后允许保存空权限');

    h1.switchPid('2');
    h1.ajaxCalls[1].resolve({code: 1, data: []});
    assert(h1.submit() === false, label + ' 合法空数组 [] 在 ready.jstree 前仍拦截提交');
    h1.emitReady();
    assert(Array.isArray(h1.treeState.data) && h1.treeState.data.length === 0, label + ' 接口返回空数组 [] 时按数组渲染');
    assert(h1.submit() === true && h1.rulesInput.value === '', label + ' 空权限树 ready.jstree 后允许提交空规则');

    // 3. 连续切换 + 旧请求迟到 + 旧实例迟到 ready.jstree：均不得覆盖新树或提前放行提交
    h1.switchPid('3');
    var reqPid3 = h1.ajaxCalls[2];
    assert(h1.treeState.mounted === false && h1.submitBtn.disabledProp === true, label + ' 切换上级时立即销毁旧树并禁用提交');
    assert(h1.submit() === false, label + ' 切换加载中提交被拦截');

    // 模拟 pid=3 返回并创建旧实例 instPid3（尚未 ready.jstree），紧接着切换到 pid=4
    reqPid3.resolve({
        code: 1,
        data: [{id: '30', parent: '#', text: 'StaleRoot', state: {selected: true}}]
    });
    var instPid3 = h1.treeState.instance;
    assert(h1.submit() === false, label + ' pid=3 尚未 ready 时仍禁止提交');

    h1.switchPid('4');
    var reqPid4 = h1.ajaxCalls[3];
    // pid=3 的旧实例迟到触发 ready.jstree，此时 pid=4 仍在请求中
    h1.emitReady(instPid3);
    assert(h1.submitBtn.disabledProp === true && h1.submit() === false, label + ' 旧实例在切换后迟到 ready.jstree 不得放行提交');

    // pid=4 返回并创建新实例 instPid4（尚未 ready.jstree）
    reqPid4.resolve({
        code: 1,
        data: [{id: '40', parent: '#', text: 'NewRoot', state: {selected: true}}]
    });
    var instPid4 = h1.treeState.instance;
    assert(h1.submit() === false, label + ' pid=4 收到数据但 ready.jstree 前仍拦截提交');

    // 在 instPid4 就绪前，旧实例 instPid3 再次伪造迟到 ready.jstree：必须忽略且不能消费掉新实例监听
    h1.emitReady(instPid3);
    assert(h1.submitBtn.disabledProp === true && h1.submit() === false, label + ' 旧实例在新实例就绪前迟到 ready.jstree 被忽略');

    // 新实例 instPid4 真正触发 ready.jstree
    h1.emitReady(instPid4);
    assert(h1.treeState.mounted === true && h1.submitBtn.disabledProp === false, label + ' 新实例 ready.jstree 后树就绪且可提交');

    var toastrCountAfterPid4 = h1.toastrErrors.length;
    var renderCountBeforeStale = h1.jstreeCalls.length;
    // 旧请求迟到成功/业务失败/abort/网络失败
    reqPid3.resolve({code: 1, data: [{id: '31', parent: '#', text: 'StaleAgain', state: {selected: true}}]});
    reqPid3.resolve({code: 0, msg: 'stale business error'});
    reqPid3.reject({statusText: 'abort'}, 'abort', '');
    reqPid3.reject({statusText: 'Internal Server Error'}, 'error', 'Internal Server Error');

    assert(h1.jstreeCalls.length === renderCountBeforeStale, label + ' 旧请求迟到成功/失败均不重建或销毁当前树');
    assert(h1.toastrErrors.length === toastrCountAfterPid4, label + ' 旧请求迟到失败或 abort 不弹出错误提示');
    assert(h1.submit() === true && h1.rulesInput.value === '40', label + ' 旧请求与旧实例迟到后仍提交最新树的权限');

    // 连续快速切换未返回请求时中止前一个 XHR
    h1.switchPid('7');
    var reqPid7 = h1.ajaxCalls[4];
    h1.switchPid('8');
    var reqPid8 = h1.ajaxCalls[5];
    assert(reqPid7.aborted === true, label + ' 连续切换时中止前一个在途请求');
    reqPid8.resolve({code: 1, data: [{id: '80', parent: '#', text: 'Pid8', state: {selected: true}}]});
    h1.emitReady();
    assert(h1.submit() === true && h1.rulesInput.value === '80', label + ' 连续切换后最新请求就绪可正常提交');

    // 4. code=1 但缺失 data、null、空字符串、非数组对象/字符串：必须全部拒绝并阻断提交
    var badPayloads = [
        {name: '缺失 data', ret: {code: 1}},
        {name: 'data 为 null', ret: {code: 1, data: null}},
        {name: 'data 为空字符串', ret: {code: 1, data: ''}},
        {name: 'data 为对象', ret: {code: 1, data: {id: 1}}},
        {name: 'data 为字符串', ret: {code: 1, data: '1,2'}}
    ];
    badPayloads.forEach(function (item) {
        h1.switchPid('9');
        var reqBad = h1.ajaxCalls[h1.ajaxCalls.length - 1];
        reqBad.resolve(item.ret);
        assert(h1.treeState.mounted === false && h1.submitBtn.disabledProp === true, label + ' code=1 ' + item.name + ' 时拒绝渲染并禁用提交');
        assert(h1.hasRetryButton() === true && h1.submit() === false, label + ' code=1 ' + item.name + ' 时阻断提交并提供重试');
    });

    // 5. 最新请求失败（业务失败 / 网络失败）阻断提交并支持原地重试恢复
    h1.switchPid('6');
    var reqFailBiz = h1.ajaxCalls[h1.ajaxCalls.length - 1];
    reqFailBiz.resolve({code: 0, msg: '父组别不能是它的子组别'});
    assert(h1.treeState.mounted === false && h1.submitBtn.disabledProp === true, label + ' 最新请求业务失败后树未挂载且提交禁用');
    assert(h1.hasRetryButton() === true && h1.getTreeStatusText().indexOf('父组别不能是它的子组别') > -1, label + ' 业务失败渲染错误提示与重试按钮');
    assert(h1.submit() === false, label + ' 业务失败后提交被拦截，不保存空权限');

    // 点击重试按钮原地重发同 pid 请求，并模拟网络失败（无 message 字段）
    h1.clickRetry();
    var reqRetryNetErr = h1.ajaxCalls[h1.ajaxCalls.length - 1];
    assert(reqRetryNetErr && reqRetryNetErr.data.pid === '6', label + ' 点击重试按当前上级重新发起请求');
    reqRetryNetErr.reject({}, 'error', '');
    assert(typeof h1.toastrErrors[h1.toastrErrors.length - 1] === 'string' && h1.toastrErrors[h1.toastrErrors.length - 1].length > 0, label + ' 网络异常无 message 时提示兜底文案而非 undefined');
    assert(h1.submit() === false, label + ' 网络失败后提交仍被拦截');

    // 再次重试并等待 ready.jstree 成功恢复
    h1.clickRetry();
    var reqRetryOk = h1.ajaxCalls[h1.ajaxCalls.length - 1];
    reqRetryOk.resolve({
        code: 1,
        data: [{id: '60', parent: '#', text: 'Recovered', state: {selected: true}}]
    });
    assert(h1.submit() === false, label + ' 重试返回数据但 ready.jstree 前仍拦截提交');
    h1.emitReady();
    assert(h1.treeState.mounted === true && h1.submitBtn.disabledProp === false, label + ' 重试 ready.jstree 后恢复权限树与提交按钮');
    assert(h1.submit() === true && h1.rulesInput.value === '60', label + ' 重试恢复后正常提交权限');

    // 6. 上下级联动：选择自身为上级时回退至原 pid 并加载原 pid 权限树
    var ajaxLenBeforeSelf = h1.ajaxCalls.length;
    h1.switchPid('5');
    assert(h1.pidSelect.val() === '1', label + ' 选择自身为上级时回退到原 pid');
    assert(h1.ajaxCalls.length === ajaxLenBeforeSelf + 1 && h1.ajaxCalls[ajaxLenBeforeSelf].data.pid === '1', label + ' 选择自身时不请求自身 pid 而加载回退后的 pid');
    assert(h1.toastrErrors[h1.toastrErrors.length - 1] === 'Can not change the parent to self', label + ' 选择自身时提示原错误文案');
    h1.ajaxCalls[ajaxLenBeforeSelf].resolve({code: 1, data: [{id: '12', parent: '#', text: 'Orig', state: {selected: true}}]});
    h1.emitReady();
    assert(h1.submit() === true && h1.rulesInput.value === '12', label + ' 回退加载并 ready.jstree 后可正常提交');

    // 7. 重复绑定 bindevent：先清理前一次请求与事件监听，不产生重复处理器
    var ajaxLenBeforeRebind = h1.ajaxCalls.length;
    h1.controller.edit();
    assert(h1.ajaxCalls.length === ajaxLenBeforeRebind + 1, label + ' 重复 bindevent 仅发起一次新首载请求');
    assert(h1.docHandlers.filter(function (item) { return item.type === 'change'; }).length === 1, label + ' 重复 bindevent 后 change 监听不重复累积');
    h1.ajaxCalls[h1.ajaxCalls.length - 1].resolve({code: 1, data: [{id: '15', parent: '#', text: 'Rebound', state: {selected: true}}]});
    h1.emitReady();
    assert(h1.submit() === true && h1.rulesInput.value === '15', label + ' 重复 bindevent 就绪后可正常提交');

    // 8. 关闭弹窗：中止在途请求、清理监听并忽略关闭后迟到的响应/错误/ready.jstree
    var h2 = createHarness(scriptRelPath, {initialPid: '1'});
    h2.controller.add();
    var inflight = h2.ajaxCalls[0];
    h2.closeModal('beforeunload');
    assert(inflight.aborted === true, label + ' 弹窗关闭时中止在途 roletree 请求');
    assert(h2.docHandlers.length === 0 && h2.winHandlers.length === 0 && h2.formHandlers.length === 0 && h2.treeHandlers.length === 0, label + ' 弹窗关闭后清理全部命名空间事件绑定');

    var toastrBeforeLate = h2.toastrErrors.length;
    inflight.resolve({code: 1, data: [{id: '99', parent: '#', text: 'Ghost', state: {selected: true}}]});
    inflight.reject({message: 'late error'}, 'error', 'late error');
    assert(h2.treeState.mounted === false && h2.toastrErrors.length === toastrBeforeLate, label + ' 弹窗关闭后迟到成功/失败回调均被忽略');

    // 9. add 场景下无 data-id 且下拉为空值时不误触发“选择自身”
    var h3 = createHarness(scriptRelPath, {initialPid: null});
    h3.controller.add();
    assert(h3.toastrErrors.indexOf('Can not change the parent to self') === -1, label + ' add 页无 data-id 且空值时不误判为选择自身');
    h3.closeModal('layer-close');
    assert(h3.ajaxCalls[0].aborted === true, label + ' 点击 .layer-close 同样中止在途请求并清理');
}

runSuite('平台角色组', 'public/assets/js/backend/auth/group.js', 'auth.group/roletree');
runSuite('租户角色组', 'public/assets/js/tenant/auth/tenant_auth_group.js', 'auth.tenant_auth_group/roletree');

var failed = 0;
results.forEach(function (item) {
    if (!item[1]) {
        failed++;
    }
});
console.log('TOTAL: ' + results.length + ', PASSED: ' + (results.length - failed) + ', FAILED: ' + failed);
process.exit(failed > 0 ? 1 : 0);
