/**
 * 租户列表 CSRF Node 模拟环境：
 * 以最小 jQuery/AMD/浏览器替身加载真实发布模块 fast.js、require-table.js、listtoken.js 与四个页面 JS，
 * 按真实调用链驱动 Table.api.multi → Fast.api.ajax → jQuery prefilter → ajaxComplete，不启动浏览器、不发网络请求。
 */
'use strict';

const fs = require('fs');
const path = require('path');

const ROOT = path.resolve(__dirname, '..', '..', '..');
const TENANT_JS_DIR = path.join(ROOT, 'public', 'assets', 'js', 'backend', 'tenant');

const PAGE_TOKEN_NAMES = {
    category: '__token_tenant_category_index__',
    rule: '__token_tenant_rule_index__',
    package: '__token_tenant_package_index__',
    grant: '__token_tenant_grant_index__'
};

/**
 * 模拟 jQuery.param：函数取返回值，null/undefined 序列化为空串，数组按 key[] 展开
 */
function paramLikeJquery(data) {
    const parts = [];
    const add = function (key, value) {
        if (typeof value === 'function') {
            value = value();
        }
        parts.push(encodeURIComponent(key) + '=' + encodeURIComponent(value == null ? '' : value));
    };
    Object.keys(data || {}).forEach(function (key) {
        const value = data[key];
        if (Array.isArray(value)) {
            value.forEach(function (item) {
                add(key + '[]', item);
            });
        } else {
            add(key, value);
        }
    });
    return parts.join('&');
}

/**
 * 深度合并，模拟 $.extend(true, target, ...)，仅处理普通对象
 */
function deepAssign(target) {
    for (let i = 1; i < arguments.length; i++) {
        const from = arguments[i];
        if (!from || typeof from !== 'object') {
            continue;
        }
        Object.keys(from).forEach(function (key) {
            const value = from[key];
            if (value && typeof value === 'object' && !Array.isArray(value)) {
                target[key] = deepAssign(target[key] && typeof target[key] === 'object' && !Array.isArray(target[key]) ? target[key] : {}, value);
            } else {
                target[key] = value;
            }
        });
    }
    return target;
}

/**
 * 通用链式替身：任意未知方法调用返回自身，data() 无参返回 undefined
 */
function chainStub() {
    const fn = function () {
        return proxy;
    };
    const baseVal = function () {
        if (arguments.length === 0) {
            return '';
        }
        return proxy;
    };
    const baseData = function () {
        if (arguments.length === 0) {
            return undefined;
        }
        return proxy;
    };
    const proxy = new Proxy(fn, {
        get: function (t, prop) {
            if (prop === 'length') {
                return 0;
            }
            if (prop === 'val') {
                return baseVal;
            }
            if (prop === 'data') {
                return baseData;
            }
            if (prop in t) {
                return t[prop];
            }
            return fn;
        },
        apply: function () {
            return proxy;
        }
    });
    return proxy;
}

/**
 * 构造最小 jQuery 替身：完整复刻 $.ajax 管线中与本验证相关的顺序
 * （合并 ajaxSetup → 对象 data 序列化 → prefilter → beforeSend → 记录请求 → 响应回调 → 全局 ajaxComplete）
 */
function createJquery() {
    const prefilters = [];
    const setupSettings = {};
    const requests = [];
    const docHandlers = {};
    const inputs = new Map();
    const docToken = {__isDocumentToken: true};
    docToken.body = {};

    const docCollection = {
        length: 1,
        on: function (ev, fn) {
            docHandlers[ev] = (docHandlers[ev] || []).concat(fn);
            return docCollection;
        },
        off: function () {
            return docCollection;
        },
        ajaxComplete: function (fn) {
            return docCollection.on('ajaxComplete', fn);
        }
    };

    function inputFor(name) {
        if (!inputs.has(name)) {
            inputs.set(name, {
                length: 1,
                value: '',
                val: function (v) {
                    if (arguments.length === 0) {
                        return this.value;
                    }
                    this.value = String(v);
                    return this;
                }
            });
        }
        return inputs.get(name);
    }

    const bootstrapTablePlugin = function () {};
    bootstrapTablePlugin.Constructor = {prototype: {}};
    bootstrapTablePlugin.defaults = {};
    bootstrapTablePlugin.columnDefaults = {};
    bootstrapTablePlugin.locales = {'zh-CN': {}, 'en-US': {}};

    const $ = function (sel) {
        if (sel === docToken) {
            return docCollection;
        }
        if (sel && typeof sel === 'object' && sel.__dataAttrs) {
            const attrs = sel.__dataAttrs;
            return {
                length: 1,
                data: function (key) {
                    return arguments.length === 0 ? Object.assign({}, attrs) : attrs[key];
                }
            };
        }
        // TP6 的 HTTP 错误提示通过临时 div 将消息转义为 HTML。
        if (sel === '<div>') {
            return {
                text: function (value) {
                    const escaped = String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
                    return {html: function () { return escaped; }};
                }
            };
        }
        if (typeof sel === 'string') {
            const inputMatch = sel.match(/^input\[name='([^']+)'\]$/);
            if (inputMatch) {
                return inputFor(inputMatch[1]);
            }
            if (sel === '#table' && tableRegistry['#table']) {
                return tableRegistry['#table'];
            }
        }
        return chainStub();
    };
    const tableRegistry = {};
    $.setTableStub = function (selector, stub) {
        tableRegistry[selector] = stub;
    };
    $.docToken = docToken;

    $.fn = {bootstrapTable: bootstrapTablePlugin};
    $.fn.extend = function (obj) {
        Object.assign($.fn, obj);
        return $.fn;
    };
    $.extend = function () {
        const args = Array.prototype.slice.call(arguments);
        if (args[0] === true) {
            return deepAssign.apply(null, args.slice(1));
        }
        const target = args.shift() || {};
        args.forEach(function (from) {
            Object.keys(from || {}).forEach(function (key) {
                target[key] = from[key];
            });
        });
        return target;
    };
    $.each = function (obj, cb) {
        if (Array.isArray(obj)) {
            obj.forEach(function (value, index) {
                cb.call(obj, index, value);
            });
        } else if (obj && (typeof obj === 'object' || typeof obj === 'function')) {
            Object.keys(obj).forEach(function (key) {
                cb.call(obj, key, obj[key]);
            });
        }
        return obj;
    };
    $.grep = function (arr, cb) {
        return arr.filter(function (value, index) {
            return cb(value, index) !== false;
        });
    };
    $.map = function (arr, cb) {
        const out = [];
        arr.forEach(function (value, index) {
            const one = cb(value, index);
            if (Array.isArray(one)) {
                out.push.apply(out, one);
            } else if (one != null) {
                out.push(one);
            }
        });
        return out;
    };
    $.proxy = function (fn, ctx) {
        return fn.bind(ctx);
    };
    $.noop = function () {};
    $.isArray = Array.isArray;
    $.isFunction = function (value) {
        return typeof value === 'function';
    };
    $.param = paramLikeJquery;
    $.jstree = {core: {prototype: {}}};

    $.ajaxSetup = function (settings) {
        Object.assign(setupSettings, settings);
    };
    $.ajaxPrefilter = function (fn) {
        prefilters.push(fn);
    };
    $.ajax = function (options) {
        // 与 jQuery 一致：全局 ajaxSetup 合并进请求配置
        const s = Object.assign({}, setupSettings, options);
        s.type = String(s.type || 'GET').toUpperCase();
        // jQuery 在应用 prefilter 前把对象 data 序列化为字符串（undefined 值序列化为空串）
        if (s.data && typeof s.data === 'object' && s.processData !== false) {
            s.data = paramLikeJquery(s.data);
        }
        const originalOptions = Object.assign({}, options);
        const failureHandlers = [];
        // beforeSend 在 prefilter 之后执行（fast.js 在此把相对地址修复为带模块前缀地址）
        const xhr = {
            readyState: 1,
            status: 0,
            responseJSON: null,
            responseText: '',
            setRequestHeader: function () {},
            getResponseHeader: function () {
                return null;
            },
            abort: function () {},
            done: function () {
                return xhr;
            },
            fail: function (fn) {
                failureHandlers.push(fn);
                return xhr;
            },
            always: function () {
                return xhr;
            }
        };
        prefilters.forEach(function (fn) {
            fn.call({}, s, originalOptions, xhr);
        });
        if (typeof s.beforeSend === 'function' && s.beforeSend.call({}, xhr, s) === false) {
            return xhr;
        }
        const record = {
            failureHandlers: failureHandlers,
            settings: s,
            url: s.url,
            data: s.data,
            type: s.type,
            xhr: xhr,
            responded: false
        };
        requests.push(record);
        xhr.__record = record;
        return xhr;
    };

    return {
        $: $,
        requests: requests,
        docHandlers: docHandlers,
        docToken: docToken,
        inputs: inputs,
        setupSettings: setupSettings
    };
}

/**
 * 构造表格元素替身：bootstrapTable 支持"配置对象/getOptions/refresh"三种真实用法，
 * on/trigger 提供事件记录，供 Table.api.multi 成功回调中的 uncheckbox/refresh 断言使用
 */
function createTableStub($) {
    const handlers = {};
    const calls = {refresh: 0, trigger: []};
    let tableOptions = null;
    const stub = {
        length: 1,
        bootstrapTable: function (arg) {
            if (arg && typeof arg === 'object') {
                // 与真实插件一致：以 defaults 为基础合并传入配置生成表格自身配置
                tableOptions = deepAssign({}, $.fn.bootstrapTable.defaults, arg);
                return stub;
            }
            if (arg === 'getOptions') {
                return tableOptions || deepAssign({}, $.fn.bootstrapTable.defaults);
            }
            if (arg === 'refresh') {
                calls.refresh++;
            }
            return stub;
        },
        on: function (ev, fn) {
            handlers[ev] = (handlers[ev] || []).concat(fn);
            return stub;
        },
        off: function () {
            return stub;
        },
        trigger: function (ev) {
            calls.trigger.push(ev);
            (handlers[ev] || []).forEach(function (fn) {
                fn();
            });
            return stub;
        },
        attr: function () {
            return stub;
        },
        data: function () {
            return undefined;
        },
        closest: function () {
            return chainStub();
        },
        __calls: calls
    };
    return stub;
}

/**
 * 构造真实处理器传入的元素替身：$(element).data() 返回 data-* 属性集合
 */
function fakeElement(dataAttrs) {
    return {__dataAttrs: dataAttrs || {}};
}

/**
 * 加载一个真实 AMD 模块：deps 由 stubs 提供，sandbox 键作为模块可见的全局名
 */
function loadModule(file, stubs, sandbox) {
    let factory = null;
    const deps = [];
    function define(deps_, factory_) {
        deps.push(...deps_);
        factory = factory_;
    }
    define.amd = true;
    const amdRequire = function (names, cb) {
        if (typeof names === 'string') {
            throw new Error('不支持按名加载: ' + names);
        }
        if (typeof cb === 'function') {
            cb(names.map(function (name) {
                return stubs[name] || {};
            }));
        }
    };
    const code = fs.readFileSync(file, 'utf8');
    const names = ['define', 'require'].concat(Object.keys(sandbox || {}));
    const values = [define, amdRequire].concat(Object.keys(sandbox || {}).map(function (key) {
        return sandbox[key];
    }));
    const run = new Function(...names, code);
    run.apply(null, values);
    const args = deps.map(function (dep) {
        if (!(dep in stubs)) {
            throw new Error('缺少依赖替身: ' + dep);
        }
        return stubs[dep];
    });
    return factory(...args);
}

/**
 * 构造页面运行环境：加载真实 fast.js、require-table.js、listtoken.js 与指定页面 JS
 */
function createEnv(pageName) {
    const tokenName = PAGE_TOKEN_NAMES[pageName];
    if (!tokenName) {
        throw new Error('未知页面: ' + pageName);
    }
    const jq = createJquery();
    const $ = jq.$;
    const tokenInput = $("input[name='" + tokenName + "']");
    tokenInput.val('page-token-v1');

    const table = createTableStub($);
    $.setTableStub('#table', table);

    // 模块可见的浏览器全局：window 自引用使 window.Layer 等写回同一沙箱
    const sandbox = {};
    sandbox.window = sandbox;
    sandbox.self = sandbox;
    sandbox.document = jq.docToken;
    sandbox.location = {href: '/admin.php/tenant.' + pageName + '/index'};
    sandbox.navigator = {userAgent: 'node-sim'};
    sandbox.localStorage = {
        getItem: function () {
            return null;
        },
        setItem: function () {},
        removeItem: function () {}
    };
    sandbox.Config = {
        modulename: 'admin',
        moduleurl: '/admin.php',
        language: 'zh-cn',
        controllername: 'tenant.' + pageName,
        actionname: 'index',
        site: {cdnurl: ''},
        upload: {cdnurl: '', thumbstyle: ''},
        statusList: {normal: '正常', hidden: '隐藏'},
        packagedata: {},
        durationTypeList: {}
    };
    sandbox.__ = function (name) {
        return name;
    };

    const layerStub = {
        config: function () {},
        load: function () {
            return 1;
        },
        close: function () {},
        confirm: function () {},
        open: function () {},
        alert: function () {},
        photos: function () {},
        setTop: function () {},
        getChildFrame: function () {
            return [];
        }
    };
    const toastrStub = {
        options: {},
        success: function () {},
        error: function () {},
        warning: function () {}
    };

    // 真实 fast.js
    const Fast = loadModule(path.join(ROOT, 'public', 'assets', 'js', 'fast.js'), {
        'jquery': $,
        'bootstrap': undefined,
        'toastr': toastrStub,
        'layer': layerStub,
        'lang': {}
    }, sandbox);
    sandbox.Fast = Fast;

    // 真实 require-table.js
    const Table = loadModule(path.join(ROOT, 'public', 'assets', 'js', 'require-table.js'), {
        'jquery': $,
        'bootstrap': undefined,
        'moment': function () {
            return {format: function () {
                return '2026-01-01';
            }};
        },
        'moment/locale/zh-cn': {},
        'bootstrap-table': {},
        'bootstrap-table-lang': {},
        'bootstrap-table-export': {},
        'bootstrap-table-commonsearch': {},
        'bootstrap-table-template': {},
        'bootstrap-table-jumpto': {},
        'bootstrap-table-fixed-columns': {}
    }, sandbox);
    sandbox.Table = Table;

    const Backend = {
        api: {
            refreshmenu: function () {},
            toastr: toastrStub
        },
        controller: {}
    };
    const Form = {api: {bindevent: function () {}}};

    // 真实 listtoken.js
    const ListToken = loadModule(path.join(TENANT_JS_DIR, 'listtoken.js'), {
        'jquery': $,
        'backend': Backend,
        'table': Table
    }, sandbox);

    // 真实页面 JS
    const pageStubs = {
        'jquery': $,
        'bootstrap': undefined,
        'backend': Backend,
        'table': Table,
        'form': Form,
        'template': {},
        'jstree': {},
        'backend/tenant/listtoken': ListToken
    };
    const Controller = loadModule(path.join(TENANT_JS_DIR, pageName + '.js'), pageStubs, sandbox);

    /**
     * 完成一次请求：按真实顺序触发 Fast.api.ajax 的 success/error 选项回调与全局 ajaxComplete
     */
    function respond(record, options) {
        const opts = options || {};
        const headers = {};
        Object.keys(opts.headers || {}).forEach(function (name) {
            headers[String(name).toLowerCase()] = opts.headers[name];
        });
        record.xhr.status = typeof opts.status === 'number' ? opts.status : 200;
        record.xhr.statusText = opts.statusText || '';
        record.xhr.getResponseHeader = function (name) {
            const value = headers[String(name).toLowerCase()];
            return typeof value === 'undefined' ? null : value;
        };
        if (typeof opts.json !== 'undefined') {
            record.xhr.responseJSON = opts.json;
            record.xhr.responseText = JSON.stringify(opts.json);
        }
        record.responded = true;
        if (record.xhr.status === 200 && typeof record.settings.success === 'function') {
            record.settings.success(typeof opts.json !== 'undefined' ? opts.json : {code: 1, msg: '', data: null});
        } else if (record.xhr.status !== 200) {
            // jQuery 先执行 prefilter 中注册的 fail，再进入 options.error。
            record.failureHandlers.forEach(function (fn) { fn(record.xhr); });
            if (typeof record.settings.error === 'function') {
                record.settings.error(record.xhr);
            }
        }
        (jq.docHandlers.ajaxComplete || []).slice().forEach(function (fn) {
            fn({type: 'ajaxComplete'}, record.xhr, record.settings);
        });
    }

    return {
        $: $,
        Fast: Fast,
        Table: Table,
        Form: Form,
        Backend: Backend,
        ListToken: ListToken,
        Controller: Controller,
        tokenName: tokenName,
        tokenInput: tokenInput,
        table: table,
        requests: jq.requests,
        respond: respond,
        sandbox: sandbox,
        loadModule: function (file, stubs) {
            return loadModule(file, stubs, sandbox);
        }
    };
}

/**
 * 极简 jQuery 替身（无令牌输入框场景）：验证缺令牌输入时不绑定不包装
 */
function createBare$() {
    const jq = function () {
        return {length: 0, val: function () {
            return '';
        }};
    };
    jq.extend = Object.assign;
    return jq;
}

/**
 * 判断请求体是否携带指定令牌值
 */
function bodyHasToken(record, tokenName, tokenValue) {
    return typeof record.data === 'string'
        && record.data.indexOf(encodeURIComponent(tokenName) + '=' + encodeURIComponent(tokenValue)) !== -1;
}

/**
 * 统计请求体中令牌字段出现次数
 */
function countTokenOccurrences(record, tokenName) {
    if (typeof record.data !== 'string') {
        return 0;
    }
    return record.data.split(encodeURIComponent(tokenName) + '=').length - 1;
}

module.exports = {
    ROOT: ROOT,
    TENANT_JS_DIR: TENANT_JS_DIR,
    PAGE_TOKEN_NAMES: PAGE_TOKEN_NAMES,
    createEnv: createEnv,
    createBare$: createBare$,
    fakeElement: fakeElement,
    loadModule: loadModule,
    createTableStub: createTableStub,
    bodyHasToken: bodyHasToken,
    countTokenOccurrences: countTokenOccurrences
};
