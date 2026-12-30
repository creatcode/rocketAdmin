'use strict';

/**
 * 隔离验证 index.js 无操作自动登出与登录页提示：
 * Controller.index 完整执行（含 Config.referer + 存储异常首屏写入）、GET 确认页取当次 __token__、
 * 对固定同源退出地址 AJAX POST、仅服务端明确成功后写提示并跳登录、失败/异常安全回退确认页、
 * 超时仅触发一次、防重复、跨标签续期保留、POST 失败后登录页无误报及模板/动态加载契约。
 * 运行：node tests/idle-logout/index-js-test.js
 * 服务端退出令牌契约由 tests/auth-form-tokens/run.php 覆盖，清缓存行为由 tests/admin-wipecache 覆盖。
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.join(__dirname, '..', '..');
// 源码统一按 LF 处理，兼容 CRLF 换行
const source = fs.readFileSync(path.join(root, 'public', 'assets', 'js', 'backend', 'index.js'), 'utf8').replace(/\r\n/g, '\n');
const template = fs.readFileSync(path.join(root, 'app', 'admin', 'view', 'index', 'logout.html'), 'utf8').replace(/\r\n/g, '\n');

const results = [];
const assert = (condition, name) => {
    results.push([name, !!condition]);
    return !!condition;
};

// ==================== 迷你 DOM：与生产 $.parseHTML(html)（keepScripts=false）语义一致 ====================
const VOID_TAGS = new Set(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr']);
// 事件绑定记录；createEnv/createFullEnv 时重置
const SIM = { bindings: [] };

function MiniEl(tagName, attrs) {
    this.tagName = tagName.toLowerCase();
    this.attrs = attrs || {};
    this.children = [];
    this.parentNode = null;
    this.style = {};
    this._data = {};
}

function parseNodes(html) {
    const src = String(html)
        .replace(/<!--[\s\S]*?-->/g, '')
        .replace(/<script\b[^>]*>[\s\S]*?<\/script\s*>/gi, '')
        .replace(/<!DOCTYPE[^>]*>/gi, '');
    const top = [];
    const stack = [];
    const re = /<\/([a-zA-Z][a-zA-Z0-9-]*)\s*>|<([a-zA-Z][a-zA-Z0-9-]*)((?:\s+[^\s=<>\/]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]*))?)*)\s*\/?>|([^<]+)/g;
    let m;
    while ((m = re.exec(src)) !== null) {
        if (m[1]) {
            for (let i = stack.length - 1; i >= 0; i--) {
                if (stack[i].tagName === m[1].toLowerCase()) {
                    stack.length = i;
                    break;
                }
            }
        } else if (m[2]) {
            const attrs = {};
            const attrRe = /([^\s=<>\/]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]*)))?/g;
            let am;
            while ((am = attrRe.exec(m[3] || '')) !== null) {
                attrs[am[1].toLowerCase()] = am[2] !== undefined ? am[2] : am[3] !== undefined ? am[3] : am[4] !== undefined ? am[4] : '';
            }
            const el = new MiniEl(m[2], attrs);
            const parent = stack.length ? stack[stack.length - 1] : null;
            if (parent) {
                el.parentNode = parent;
                parent.children.push(el);
            } else {
                top.push(el);
            }
            if (!VOID_TAGS.has(el.tagName) && !/\/\s*>$/.test(m[0])) {
                stack.push(el);
            }
        }
        // 文本节点忽略
    }
    return top;
}

function findById(el, id) {
    for (const c of el.children) {
        if ((c.attrs.id || '') === id) {
            return c;
        }
        const found = findById(c, id);
        if (found) {
            return found;
        }
    }
    return null;
}

function findBySelector(el, selector) {
    const idMatch = selector.match(/^#([\w-]+)$/);
    if (idMatch) {
        const found = findById(el, idMatch[1]);
        return found ? [found] : [];
    }
    const ta = selector.match(/^([a-zA-Z]+)\[([^=\]]+)="([^\]]*)"\]$/);
    if (ta) {
        const out = [];
        (function walk(node) {
            for (const c of node.children) {
                if (c.tagName === ta[1].toLowerCase() && (c.attrs[ta[2].toLowerCase()] || '') === ta[3]) {
                    out.push(c);
                }
                walk(c);
            }
        })(el);
        return out;
    }
    return [];
}

function MiniSet(elems) {
    this.elems = elems || [];
    this.length = this.elems.length;
}
MiniSet.prototype.append = function (nodes) {
    const el = this.elems[0];
    if (el) {
        for (const n of nodes) {
            if (n instanceof MiniEl) {
                n.parentNode = el;
                el.children.push(n);
            }
        }
    }
    return this;
};
MiniSet.prototype.find = function (selector) {
    const out = [];
    for (const el of this.elems) {
        out.push.apply(out, findBySelector(el, String(selector)));
    }
    return new MiniSet(out);
};
MiniSet.prototype.attr = function (name, value) {
    const el = this.elems[0];
    if (!el) {
        return arguments.length >= 2 ? this : undefined;
    }
    if (name && typeof name === 'object') {
        for (const k in name) {
            el.attrs[k.toLowerCase()] = name[k];
        }
        return this;
    }
    if (arguments.length >= 2) {
        el.attrs[String(name).toLowerCase()] = value;
        return this;
    }
    return el.attrs[String(name).toLowerCase()];
};
MiniSet.prototype.val = function (value) {
    const el = this.elems[0];
    if (!el) {
        return arguments.length >= 1 ? this : undefined;
    }
    if (arguments.length >= 1) {
        el.attrs.value = value;
        return this;
    }
    return el.attrs.value;
};
MiniSet.prototype.data = function (name, value) {
    const el = this.elems[0];
    if (!el) {
        return arguments.length >= 2 ? this : undefined;
    }
    if (typeof name === 'object') {
        Object.assign(el._data, name);
        return this;
    }
    if (arguments.length >= 2) {
        el._data[name] = value;
        return this;
    }
    return el._data[name];
};
MiniSet.prototype.css = function () {
    return this;
};
MiniSet.prototype.html = function (value) {
    const el = this.elems[0];
    if (!el) {
        return arguments.length >= 1 ? this : '';
    }
    if (arguments.length >= 1) {
        el.children = parseNodes(String(value));
        return this;
    }
    return el.children.map(c => c.attrs.value || '').join('');
};
MiniSet.prototype.text = function (value) {
    return arguments.length >= 1 ? this : '';
};
MiniSet.prototype.width = function (value) {
    return arguments.length >= 1 ? this : 0;
};
MiniSet.prototype.outerWidth = function () {
    return 0;
};
MiniSet.prototype.addClass = function () {
    return this;
};
MiniSet.prototype.removeClass = function () {
    return this;
};
MiniSet.prototype.toggleClass = function () {
    return this;
};
MiniSet.prototype.hasClass = function () {
    return false;
};
MiniSet.prototype.prop = function (name, value) {
    return arguments.length >= 2 ? this : false;
};
MiniSet.prototype.css = function () {
    return this;
};
MiniSet.prototype.remove = function () {
    return this;
};
MiniSet.prototype.prepend = function () {
    return this;
};
MiniSet.prototype.clone = function () {
    const el = this.elems[0];
    return new MiniSet(el ? [new MiniEl(el.tagName, Object.assign({}, el.attrs))] : []);
};
MiniSet.prototype.parent = function () {
    const el = this.elems[0];
    return new MiniSet(el && el.parentNode ? [el.parentNode] : []);
};
MiniSet.prototype.siblings = function () {
    return new MiniSet([]);
};
MiniSet.prototype.parents = function () {
    return new MiniSet([]);
};
MiniSet.prototype.closest = function () {
    return new MiniSet([]);
};
MiniSet.prototype.trigger = function () {
    return this;
};
MiniSet.prototype.resize = function () {
    return this;
};
MiniSet.prototype.addtabs = function (options) {
    if (this._env) {
        this._env.addtabsInitCalls++;
    }
    return this;
};
MiniSet.prototype.refreshAddtabs = function () {
    return this;
};
MiniSet.prototype.is = function () {
    return false;
};
MiniSet.prototype.filter = function () {
    return new MiniSet([]);
};
MiniSet.prototype.not = function () {
    return this;
};
MiniSet.prototype.first = function () {
    return new MiniSet(this.elems.slice(0, 1));
};
MiniSet.prototype.last = function () {
    return new MiniSet(this.elems.slice(-1));
};
MiniSet.prototype.hide = function () {
    const el = this.elems[0];
    if (el) {
        el.style.display = 'none';
    }
    return this;
};
MiniSet.prototype.appendTo = function (target) {
    const el = this.elems[0];
    if (el && target) {
        el.parentNode = target;
        target.children.push(el);
    }
    return this;
};
MiniSet.prototype.get = function (i) {
    return this.elems[i];
};
MiniSet.prototype.submit = function () {
    if (this._env) {
        this._env.submits.push(this);
    }
};
MiniSet.prototype.on = function (events, a, b) {
    const handler = typeof a === 'function' ? a : b;
    for (const el of this.elems) {
        SIM.bindings.push({ target: el, events: String(events).split(' '), handler: handler });
    }
    return this;
};
MiniSet.prototype.each = function (fn) {
    for (let i = 0; i < this.elems.length; i++) {
        fn(i, this.elems[i]);
    }
    return this;
};

// ==================== 可控时钟：按墙钟剩余量调度，支持检查到期时间 ====================
function FakeClock() {
    this.now = 1700000000000;
    this.seq = 0;
    this.timers = new Map();
}
FakeClock.prototype.setTimeout = function (fn, delay) {
    const id = ++this.seq;
    this.timers.set(id, { fn: fn, due: this.now + Math.max(delay || 0, 0), interval: 0 });
    return id;
};
FakeClock.prototype.clearTimeout = function (id) {
    this.timers.delete(id);
};
FakeClock.prototype.setInterval = function (fn, delay) {
    const id = ++this.seq;
    this.timers.set(id, { fn: fn, due: this.now + (delay || 0), interval: delay || 0 });
    return id;
};
FakeClock.prototype.advance = function (ms) {
    const target = this.now + ms;
    for (;;) {
        let next = null;
        for (const [id, t] of this.timers) {
            if (t.due <= target && (!next || t.due < next.t.due)) {
                next = { id: id, t: t };
            }
        }
        if (!next) {
            break;
        }
        this.now = Math.max(this.now, next.t.due);
        if (next.t.interval) {
            next.t.due = this.now + next.t.interval;
        } else {
            this.timers.delete(next.id);
        }
        next.t.fn();
    }
    this.now = target;
};

function makeStorage(throwOnWrite, throwOnRead) {
    const store = {};
    return {
        setCalls: 0,
        setItem: function (k, v) {
            this.setCalls++;
            if (throwOnWrite) {
                throw new Error('SecurityError');
            }
            store[k] = String(v);
        },
        getItem: function () {
            if (throwOnRead) {
                throw new Error('SecurityError');
            }
            return Object.prototype.hasOwnProperty.call(store, arguments[0]) ? store[arguments[0]] : null;
        },
        removeItem: function (k) {
            delete store[k];
        },
        store: store
    };
}

// 按真实模板渲染 GET 退出确认页（ThinkPHP 标签以等效内容替换）
function renderTemplate(tokenValue) {
    return template
        .replace(/\{\$authToken\}/g, tokenValue)
        .replace(/\{:__\('([^']+)'\)\}/g, '$1')
        .replace(/\{include[^}]*\}/g, '')
        .replace(/\{__CDN__\}/g, '');
}

// 记录跳转瞬间的会话提示状态，验证提示仅在成功后且跳转前写入
function makeLocation(env) {
    let href = '';
    return {
        get href() {
            return href;
        },
        set href(value) {
            href = String(value);
            const storage = env.sessionStorage;
            const notice = storage && storage.store && Object.prototype.hasOwnProperty.call(storage.store, 'idleLogoutNotice')
                ? storage.store.idleLogoutNotice
                : undefined;
            env.navigations.push({ href: href, notice: notice });
        }
    };
}

function makeJquery(env) {
    const makeSet = function (elems) {
        const set = new MiniSet(elems);
        set._env = env;
        return set;
    };
    const jQuery = function (arg) {
        if (arg == null) {
            return makeSet([]);
        }
        if (typeof arg === 'function') {
            return makeSet([]);
        }
        if (typeof arg === 'string') {
            if (arg.charAt(0) === '<') {
                return makeSet(parseNodes(arg));
            }
            const idMatch = arg.match(/^#([\w-]+)$/);
            if (idMatch && env.elements && env.elements[idMatch[1]]) {
                return makeSet([env.elements[idMatch[1]]]);
            }
            return makeSet([]);
        }
        return makeSet([arg]);
    };
    jQuery.parseHTML = function (html) {
        return parseNodes(html);
    };
    jQuery.get = function (url, cb) {
        const xhr = {
            doneFns: [],
            failFns: [],
            done: function (f) { this.doneFns.push(f); return this; },
            fail: function (f) { this.failFns.push(f); return this; }
        };
        env.gets.push({ url: url, cb: cb, xhr: xhr });
        return xhr;
    };
    jQuery.ajax = function (options) {
        if (env.ajaxThrows) {
            throw new Error('AjaxError');
        }
        env.ajaxs.push({ options: options });
        return {
            done: function () { return this; },
            fail: function () { return this; }
        };
    };
    jQuery.each = function (arr, fn) {
        if (Array.isArray(arr)) {
            for (let i = 0; i < arr.length; i++) {
                if (fn(i, arr[i]) === false) {
                    break;
                }
            }
        }
        return arr;
    };
    return jQuery;
}

function prepareEnv(opts, full) {
    opts = opts || {};
    SIM.bindings.length = 0;
    const clock = new FakeClock();
    const env = {
        clock: clock,
        gets: [],
        ajaxs: [],
        ajaxThrows: !!opts.ajaxThrows,
        documentListeners: {},
        windowListeners: {},
        bindings: SIM.bindings,
        submits: [],
        navigations: [],
        location: { href: '' },
        body: new MiniEl('body', {}),
        elements: {},
        alerts: [],
        bindevents: [],
        addtabsCalls: [],
        addtabsInitCalls: 0,
        sessionStorage: makeStorage(
            opts.sessionStorageWriteThrows !== undefined ? opts.sessionStorageWriteThrows : !!opts.sessionStorageThrows,
            opts.sessionStorageReadThrows !== undefined ? opts.sessionStorageReadThrows : !!opts.sessionStorageThrows
        ),
        localStorage: makeStorage(false, !!opts.localStorageReadThrows)
    };
    if (opts.notice !== undefined) {
        env.sessionStorage.store.idleLogoutNotice = opts.notice;
    }
    if (opts.lastlogin !== undefined) {
        env.localStorage.store.lastlogin = opts.lastlogin;
    }
    env.location = makeLocation(env);
    env.document = {
        hidden: false,
        body: env.body,
        addEventListener: function (type, fn, listenerOpts) {
            (env.documentListeners[type] = env.documentListeners[type] || []).push({ fn: fn, opts: listenerOpts });
        }
    };
    env.window = {
        addEventListener: function (type, fn) {
            (env.windowListeners[type] = env.windowListeners[type] || []).push(fn);
        }
    };
    if (full) {
        env.elements = {
            'profile-img': new MiniEl('img', { id: 'profile-img' }),
            'profile-name': new MiniEl('input', { id: 'profile-name' }),
            'login-form': new MiniEl('form', { id: 'login-form' })
        };
    }
    const jQuery = makeJquery(env);
    const clockDate = { now: function () { return clock.now; } };
    env.sandbox = {
        $: jQuery,
        Config: {
            autoLogout: 60,
            referer: opts.referer || null,
            cookie: { prefix: '' },
            site: { cdnurl: '', version: '1.0.0' },
            wipecache: opts.wipecache || null
        },
        Backend: {
            api: {
                fixurl: function (p) { return '/admin.php/' + p; },
                cdnurl: function (p) { return p; },
                addtabs: function (url) { env.addtabsCalls.push(url); }
            }
        },
        Fast: { config: { toastr: {} } },
        Form: {
            api: {
                bindevent: function (form, successFn, failFn) {
                    env.bindevents.push({ form: form, successFn: successFn, failFn: failFn });
                }
            }
        },
        Layer: {
            alert: function (msg, alertOpts) {
                env.alerts.push({ msg: msg, opts: alertOpts });
            }
        },
        __: function (key) { return key; },
        document: env.document,
        window: env.window,
        sessionStorage: env.sessionStorage,
        localStorage: env.localStorage,
        location: env.location,
        Date: clockDate,
        setTimeout: function (fn, delay) { return clock.setTimeout(fn, delay); },
        clearTimeout: function (id) { clock.clearTimeout(id); },
        setInterval: function (fn, delay) { return clock.setInterval(fn, delay); }
    };
    env.jQuery = jQuery;
    return env;
}

// ==================== 沙盒环境：截取自动登出代码块 ====================
const blockStart = source.indexOf('// 无操作自动登出');
const endMark = source.indexOf('login: function', blockStart);
const seg = blockStart === -1 || endMark === -1 ? '' : source.slice(blockStart, endMark);
const cut = seg.lastIndexOf('\n\n        },');
const block = cut === -1 ? '' : seg.slice(0, cut);
if (!block) {
    console.error('[FAIL] 未能截取自动登出代码块');
    process.exit(1);
}

const noticeStart = source.indexOf('// 超时自动退出后在登录页说明原因');
const noticeEnd = source.indexOf('var lastlogin', noticeStart);
const noticeBlock = noticeStart === -1 || noticeEnd === -1 ? '' : source.slice(noticeStart, noticeEnd);
if (!noticeBlock) {
    console.error('[FAIL] 未能截取登录页提示代码块');
    process.exit(1);
}

function createEnv(opts) {
    const env = prepareEnv(opts, false);
    vm.createContext(env.sandbox);
    vm.runInContext(block, env.sandbox);
    return env;
}

// 完整加载 index.js 模块并调用工厂，获得可执行的 Controller.index / Controller.login
function createFullEnv(opts) {
    const env = prepareEnv(opts, true);
    let captured = null;
    env.sandbox.define = function (deps, factory) {
        captured = { deps: deps, factory: factory };
    };
    vm.createContext(env.sandbox);
    vm.runInContext(source, env.sandbox);
    if (!captured || typeof captured.factory !== 'function') {
        console.error('[FAIL] 未能完整加载 index.js 模块');
        process.exit(1);
    }
    env.controller = captured.factory(
        env.sandbox.$,
        undefined,
        env.sandbox.Backend,
        undefined,
        undefined,
        env.sandbox.Form
    );
    return env;
}

function resolveGet(env, index, payload) {
    const get = env.gets[index];
    get.cb(payload);
    get.xhr.doneFns.forEach(function (f) { f(payload); });
}

function rejectGet(env, index) {
    env.gets[index].xhr.failFns.forEach(function (f) { f(); });
}

function resolveAjax(env, index, payload) {
    const ajax = env.ajaxs[index];
    if (ajax && ajax.options && typeof ajax.options.success === 'function') {
        ajax.options.success(payload);
    }
}

function rejectAjax(env, index) {
    const ajax = env.ajaxs[index];
    if (ajax && ajax.options && typeof ajax.options.error === 'function') {
        ajax.options.error();
    }
}

function fireMousemove(env) {
    env.bindings.filter(function (b) { return b.events.indexOf('mousemove') !== -1; })[0].handler();
}

function activeTimers(env) {
    return Array.from(env.clock.timers.values()).filter(function (t) { return !t.interval; });
}

// ==================== A. 静态契约：模板与源码 ====================
assert(template.indexOf('id="logout-form"') !== -1, 'A1 模板确认表单为 form#logout-form');
assert(/<input[^>]*name="__token__"[^>]*value="\{\$authToken\}"/.test(template), 'A2 模板退出令牌取当次下发的 $authToken');
assert(/<form[^>]*id="logout-form"[^>]*method="POST"/.test(template) && template.indexOf("history.back()") !== -1, 'A3 模板 POST 表单保留人工确认（GET 退出仅确认）');
assert(source.indexOf(".find('#logout-form')") !== -1 && source.indexOf('#logout_submit') === -1, 'A4 JS 查找 #logout-form 且不再引用 #logout_submit');
assert(block.indexOf('input[name="__token__"]') !== -1, 'A5 JS 校验表单内当次 __token__ 后再提交');
assert(block.indexOf('$.ajax(') !== -1 && block.indexOf("type: 'POST'") !== -1 && block.indexOf('location.href = logoutUrl') !== -1, 'A6 JS 以 AJAX POST 注销并保留确认页安全回退');

// ==================== B. 动态加载契约 ====================
let captured = null;
const loadSandbox = { define: function (deps, factory) { captured = { deps: deps, factory: factory }; } };
vm.createContext(loadSandbox);
vm.runInContext(source, loadSandbox);
const controller = captured && typeof captured.factory === 'function' ? captured.factory() : null;
assert(!!captured && Array.isArray(captured.deps) && captured.deps.indexOf('jquery') !== -1, 'B1 define 依赖与工厂函数完整保留');
assert(!!controller && typeof controller.index === 'function' && typeof controller.login === 'function', 'B2 模块动态加载后返回 index/login 控制器');

// ==================== C. 正常自动登出（GET 取令牌 → AJAX POST → 服务端明确成功后才提示并跳登录） ====================
const issuedToken = 'token-issued-by-get';
const envC = createEnv();
const initialIdle = activeTimers(envC);
assert(initialIdle.length === 1 && initialIdle[0].due === envC.clock.now + 60000, 'C1 初始按 idleLimit 调度空闲定时器');
envC.clock.advance(60000);
assert(envC.gets.length === 1 && envC.gets[0].url === '/admin.php/index/logout', 'C2 空闲超时向固定退出地址发起一次 GET');
resolveGet(envC, 0, renderTemplate(issuedToken));
assert(envC.ajaxs.length === 1 && envC.submits.length === 0, 'C3 取到确认令牌后仅发起一次 AJAX POST、不自动提交原生表单');
const cAjax = envC.ajaxs[0] ? envC.ajaxs[0].options : {};
assert(cAjax.url === '/admin.php/index/logout' && String(cAjax.type).toUpperCase() === 'POST', 'C4 AJAX 以 POST 提交到固定同源退出地址');
assert(envC.sessionStorage.store.idleLogoutNotice === undefined && envC.location.href === '', 'C5 服务端明确成功前不写 idleLogoutNotice、不跳转（不误报）');
assert(cAjax.data && cAjax.data.__token__ === issuedToken && cAjax.dataType === 'json' && cAjax.cache === false, 'C6 AJAX 仅携带 GET 确认页当次下发的 __token__ 于 POST 体');
resolveAjax(envC, 0, { code: 1, msg: 'Logout successful', url: '/admin.php/index/login' });
const cNav = envC.navigations[envC.navigations.length - 1];
assert(envC.sessionStorage.store.idleLogoutNotice === '1' && envC.location.href === '/admin.php/index/login', 'C7 服务端明确成功后写入退出提示并跳转登录页');
assert(!!cNav && cNav.href === '/admin.php/index/login' && cNav.notice === '1', 'C8 写入提示发生在跳转登录页之前');

// ==================== D. 错误与安全回退（不误报已退出） ====================
function assertSafeFallback(env, label) {
    assert(env.submits.length === 0, label + ' 不提交任何表单');
    assert(env.ajaxs.length === 0, label + ' 不发起注销 AJAX POST');
    assert(env.sessionStorage.store.idleLogoutNotice === undefined, label + ' 不写入退出提示（不误报已退出）');
    assert(env.location.href === '/admin.php/index/logout', label + ' 跳转安全确认页而非登录页');
}

const envD1 = createEnv();
envD1.clock.advance(60000);
resolveGet(envD1, 0, '<!DOCTYPE html><html><head><title>Login</title></head><body><form id="login-form"><input name="__token__" value="login-token"><button type="submit">Login</button></form></body></html>');
assertSafeFallback(envD1, 'D1 响应为登录页（无退出表单）时');

const envD2 = createEnv();
envD2.clock.advance(60000);
resolveGet(envD2, 0, { code: 0, msg: 'Token verification error' });
assertSafeFallback(envD2, 'D2 响应为 JSON 对象（非字符串）时');

const envD3 = createEnv();
envD3.clock.advance(60000);
resolveGet(envD3, 0, renderTemplate(''));
assertSafeFallback(envD3, 'D3 表单缺令牌（__token__ 为空）时');

const envD4 = createEnv();
envD4.clock.advance(60000);
rejectGet(envD4, 0);
assertSafeFallback(envD4, 'D4 GET 网络失败时');

const envD5 = createEnv();
envD5.clock.advance(60000);
resolveGet(envD5, 0, '<html><body></body></html>');
assertSafeFallback(envD5, 'D5 响应无表单时');
// 回退后继续空闲超时，不得再次发起请求
fireMousemove(envD5);
envD5.clock.advance(60000);
assert(envD5.gets.length === 1 && envD5.ajaxs.length === 0, 'D6 回退后重复触发不再发起请求（仅一次）');

// 服务端拒绝/网络异常/异常响应均落到确认页且不误报
const envD7 = createEnv();
envD7.clock.advance(60000);
resolveGet(envD7, 0, renderTemplate(issuedToken));
resolveAjax(envD7, 0, { code: 0, msg: 'Token verification error' });
assert(envD7.ajaxs.length === 1 && envD7.sessionStorage.store.idleLogoutNotice === undefined && envD7.location.href === '/admin.php/index/logout', 'D7 POST 返回 code=0 时落到确认页且不写提示');

const envD8 = createEnv();
envD8.clock.advance(60000);
resolveGet(envD8, 0, renderTemplate(issuedToken));
rejectAjax(envD8, 0);
assert(envD8.sessionStorage.store.idleLogoutNotice === undefined && envD8.location.href === '/admin.php/index/logout', 'D8 POST 网络失败时落到确认页且不写提示');

const envD9 = createEnv();
envD9.clock.advance(60000);
resolveGet(envD9, 0, renderTemplate(issuedToken));
resolveAjax(envD9, 0, null);
assert(envD9.sessionStorage.store.idleLogoutNotice === undefined && envD9.location.href === '/admin.php/index/logout', 'D9 POST 返回空响应时落到确认页且不写提示');

const envD10 = createEnv();
envD10.clock.advance(60000);
resolveGet(envD10, 0, renderTemplate(issuedToken));
resolveAjax(envD10, 0, { code: '1' });
assert(envD10.sessionStorage.store.idleLogoutNotice === undefined && envD10.location.href === '/admin.php/index/logout', 'D10 POST 返回非明确成功码时落到确认页且不写提示');

const envD11 = createEnv({ ajaxThrows: true });
envD11.clock.advance(60000);
resolveGet(envD11, 0, renderTemplate(issuedToken));
assert(envD11.sessionStorage.store.idleLogoutNotice === undefined && envD11.location.href === '/admin.php/index/logout', 'D11 AJAX 抛出异常时落到确认页且不写提示');

// POST 失败后登录页无误报（复刻登录页提示逻辑）
const alertsD11 = (function () {
    const alerts = [];
    const sandbox = {
        sessionStorage: envD11.sessionStorage,
        Layer: { alert: function (msg, opts) { alerts.push({ msg: msg, opts: opts }); } },
        __: function (k) { return k; }
    };
    vm.createContext(sandbox);
    vm.runInContext(noticeBlock, sandbox);
    return alerts;
})();
assert(alertsD11.length === 0, 'D12 POST 失败后登录页不出现自动退出提示');

// ==================== E. 防重复触发与超时仅一次 ====================
const envE1 = createEnv();
envE1.clock.advance(60000);
fireMousemove(envE1);
envE1.clock.advance(60000);
(envE1.documentListeners.visibilitychange || []).forEach(function (l) { l.fn(); });
envE1.clock.advance(0);
assert(envE1.gets.length === 1, 'E1 超时后活动/回前台竞态下 GET 仅一次');
resolveGet(envE1, 0, renderTemplate(issuedToken));
assert(envE1.ajaxs.length === 1 && envE1.submits.length === 0, 'E2 AJAX POST 仅一次且不自动提交表单');
resolveAjax(envE1, 0, { code: 1 });
envE1.clock.advance(120000);
fireMousemove(envE1);
(envE1.windowListeners.storage || []).forEach(function (l) { l({ key: 'idleActivity' }); });
assert(envE1.gets.length === 1 && envE1.ajaxs.length === 1 && envE1.navigations.length === 1, 'E3 超时成功后后续活动/存储事件不再重复请求或导航');

const envE4 = createEnv();
envE4.clock.advance(60000);
envE4.clock.advance(120000);
assert(envE4.gets.length === 1 && envE4.ajaxs.length === 0, 'E4 GET 未返回前重复计时不重复发起请求');
resolveGet(envE4, 0, renderTemplate(issuedToken));
rejectAjax(envE4, 0);
envE4.clock.advance(120000);
assert(envE4.gets.length === 1 && envE4.ajaxs.length === 1 && envE4.location.href === '/admin.php/index/logout', 'E5 回退确认页后不再重试或跳登录');

const envE6 = createEnv({ sessionStorageThrows: true });
envE6.clock.advance(60000);
resolveGet(envE6, 0, renderTemplate(issuedToken));
assert(envE6.ajaxs.length === 1, 'E6 sessionStorage 不可用时仍完成一次 AJAX POST');
resolveAjax(envE6, 0, { code: 1 });
assert(envE6.location.href === '/admin.php/index/login' && envE6.sessionStorage.store.idleLogoutNotice === undefined, 'E7 sessionStorage 写提示抛错不影响成功跳登录');

// ==================== F. 保留的空闲与跨标签行为 ====================
const envF1 = createEnv();
envF1.clock.advance(50000);
(envF1.windowListeners.storage || []).forEach(function (l) { l({ key: 'idleActivity' }); });
envF1.clock.advance(55000);
assert(envF1.gets.length === 0, 'F1 其它标签页活动后续期（10.5 秒空闲不登出）');
assert(envF1.localStorage.setCalls === 1, 'F2 storage 同步只重置本地、不再广播写 idleActivity');
envF1.clock.advance(6000);
assert(envF1.gets.length === 1, 'F3 其它标签页停止活动后仍按新空闲时限触发');

const envF4 = createEnv();
const dueBefore = activeTimers(envF4)[0].due;
fireMousemove(envF4);
let dueAfter = activeTimers(envF4)[0].due;
assert(dueAfter === dueBefore, 'F4 1 秒节流内重复活动不重建定时器');
envF4.clock.advance(2000);
fireMousemove(envF4);
dueAfter = activeTimers(envF4)[0].due;
assert(dueAfter === envF4.clock.now + 60000, 'F5 节流窗口外的活动重建定时器');

const envF6 = createEnv();
envF6.clock.advance(70000);
assert(envF6.gets.length === 1, 'F6 空闲超时立即触发（后台冻结期间不重复计时）');
const scrollListener = (envF6.documentListeners.scroll || [])[0];
const wheelListener = (envF6.documentListeners.wheel || [])[0];
assert(!!scrollListener && scrollListener.opts === true && !!wheelListener && !!wheelListener.opts && wheelListener.opts.passive === true, 'F7 内部容器滚动以捕获/passive 监听保留');
const mouseBinding = envF6.bindings.filter(function (b) { return b.events.indexOf('pointerdown') !== -1; })[0];
assert(!!mouseBinding && mouseBinding.events.join(',') === 'mousemove,pointerdown,keydown', 'F8 pointerdown 事件绑定保留');
assert(envF6.clock.timers.size >= 1 && Array.from(envF6.clock.timers.values()).some(function (t) { return t.interval === 2000; }), 'F9 iframe 活动扫描定时器保留');

const envF10 = createEnv();
for (let i = 0; i < 3; i++) {
    envF10.clock.advance(40000);
    (envF10.windowListeners.storage || []).forEach(function (l) { l({ key: 'idleActivity' }); });
}
assert(envF10.gets.length === 0, 'F10 跨标签持续续期期间不触发退出');
envF10.clock.advance(60000);
assert(envF10.gets.length === 1, 'F11 跨标签续期停止后按最后活动时间触发一次');

// ==================== G. 完整 Controller.login 执行与退出提示 ====================
const envG1 = createFullEnv({ notice: '1' });
envG1.controller.login();
assert(envG1.alerts.length === 1 && envG1.alerts[0].msg === 'Logged out automatically due to inactivity' && envG1.alerts[0].opts.title === 'Session timeout', 'G1 有退出提示时登录页弹窗说明原因');
assert(envG1.sessionStorage.getItem('idleLogoutNotice') === null, 'G2 提示仅展示一次（已清除）');
assert(envG1.bindevents.length === 1 && envG1.elements['login-form']._data['validator-options'], 'G3 登录页完整执行绑定表单事件与校验配置');

const envG4 = createFullEnv({ sessionStorageThrows: true });
let g4Threw = false;
try {
    envG4.controller.login();
} catch (e) {
    g4Threw = true;
}
assert(!g4Threw && envG4.alerts.length === 0 && envG4.bindevents.length === 1, 'G4 sessionStorage 不可用时登录页静默跳过提示且完整执行');

const envG5 = createFullEnv({ lastlogin: JSON.stringify({ avatar: 'avatar.png', username: 'admin' }) });
envG5.controller.login();
assert(envG5.elements['profile-img'].attrs.src === 'avatar.png' && envG5.elements['profile-name'].attrs.value === 'admin', 'G5 登录页完整执行回填上次登录信息');

const envG6 = createFullEnv({ localStorageReadThrows: true });
let g6Threw = false;
try {
    envG6.controller.login();
} catch (e) {
    g6Threw = true;
}
assert(!g6Threw && envG6.alerts.length === 0 && envG6.bindevents.length === 1, 'G6 localStorage 读异常时登录页静默跳过上次登录回填并完整执行');

// ==================== H. 清缓存不受影响（行为回归由 tests/admin-wipecache 覆盖） ====================
const wcStart = source.indexOf('//清除缓存');
const wcEnd = source.indexOf('//全屏事件', wcStart);
const wipecache = wcStart === -1 || wcEnd === -1 ? '' : source.slice(wcStart, wcEnd);
assert(wipecache.indexOf("url: 'ajax/wipecache'") !== -1 && wipecache.indexOf("type: 'POST'") !== -1, 'H1 清缓存仍向 ajax/wipecache 提交 POST');
assert(wipecache.indexOf('wipecachePending') !== -1 && wipecache.indexOf("getResponseHeader('__token__')") !== -1, 'H2 清缓存防重复点击与响应头刷新令牌保留');
assert(wipecache.indexOf('logout') === -1, 'H3 清缓存代码块不含退出逻辑');

// ==================== I. 完整 Controller.index 执行、首屏写入与存储异常 ====================
const envI1 = createFullEnv();
let i1Threw = false;
try {
    envI1.controller.index();
} catch (e) {
    i1Threw = true;
}
assert(!i1Threw, 'I1 Controller.index 完整执行不抛错');
const i1Timers = activeTimers(envI1);
assert(i1Timers.length === 1 && i1Timers[0].due === envI1.clock.now + 60000, 'I2 Controller.index 首屏调度空闲超时定时器一次');
assert(envI1.localStorage.store.idleActivity === String(envI1.clock.now), 'I3 Controller.index 首屏写入空闲活动时间');
assert(envI1.sessionStorage.setCalls === 0 && envI1.sessionStorage.store.idleLogoutNotice === undefined, 'I4 首屏不写入退出提示');
assert(envI1.addtabsInitCalls === 1 && envI1.addtabsCalls.length === 0, 'I5 Controller.index 初始化 tabs 且无 referer 时不额外跳转');

// Config.referer 为真且 sessionStorage 读取 addtabs 抛错：不得中断首屏初始化和定时器
const envI6 = createFullEnv({ referer: '/admin.php/general/config', sessionStorageReadThrows: true });
let i6Threw = false;
try {
    envI6.controller.index();
} catch (e) {
    i6Threw = true;
}
assert(!i6Threw, 'I6 Config.referer 为真且读取 addtabs 抛错时 Controller.index 不中断');
assert(envI6.addtabsCalls.length === 1 && envI6.addtabsCalls[0] === '/admin.php/general/config', 'I7 addtabs 读取失败时回退按 referer 打开页面');
const i6Timers = activeTimers(envI6);
assert(i6Timers.length === 1 && i6Timers[0].due === envI6.clock.now + 60000, 'I8 存储读异常后仍完成首屏空闲定时器写入');
assert(envI6.localStorage.store.idleActivity === String(envI6.clock.now), 'I9 存储读异常时首屏活动时间仍写入本地存储');
assert(envI6.sessionStorage.store.idleLogoutNotice === undefined, 'I10 存储读异常时首屏不误写退出提示');

// 存储读异常后继续超时，自动退出流程仍可执行
envI6.clock.advance(60000);
assert(envI6.gets.length === 1 && envI6.gets[0].url === '/admin.php/index/logout', 'I11 存储读异常后空闲超时正常发起退出 GET');
resolveGet(envI6, 0, renderTemplate(issuedToken));
assert(envI6.ajaxs.length === 1 && envI6.ajaxs[0].options.type === 'POST' && envI6.ajaxs[0].options.data.__token__ === issuedToken, 'I12 存储读异常后仍以 AJAX POST 提交确认令牌');
resolveAjax(envI6, 0, { code: 1 });
assert(envI6.sessionStorage.store.idleLogoutNotice === '1' && envI6.location.href === '/admin.php/index/login', 'I13 存储读异常后服务端成功仍写提示并跳登录');

// sessionStorage 读写均异常时完整执行、超时一次并安全落确认页
const envI14 = createFullEnv({ referer: '/admin.php/general/config', sessionStorageThrows: true });
let i14Threw = false;
try {
    envI14.controller.index();
} catch (e) {
    i14Threw = true;
}
assert(!i14Threw && activeTimers(envI14).length === 1, 'I14 sessionStorage 完全不可用时 Controller.index 仍完成首屏定时器写入');
envI14.clock.advance(60000);
fireMousemove(envI14);
(envI14.documentListeners.visibilitychange || []).forEach(function (l) { l.fn(); });
assert(envI14.gets.length === 1, 'I15 完整控制器超时后活动/回前台竞态下仅发起一次 GET');
resolveGet(envI14, 0, renderTemplate(issuedToken));
assert(envI14.ajaxs.length === 1 && envI14.sessionStorage.store.idleLogoutNotice === undefined, 'I16 完整控制器仅发起一次 AJAX POST 且成功前不写提示');
resolveAjax(envI14, 0, { code: 0 });
assert(envI14.location.href === '/admin.php/index/logout' && envI14.sessionStorage.store.idleLogoutNotice === undefined, 'I17 POST 失败后完整控制器落到确认页不误报');
envI14.clock.advance(120000);
assert(envI14.gets.length === 1 && envI14.ajaxs.length === 1, 'I18 POST 失败后超时不重复发起退出请求');
// POST 失败后进入登录页：完整 Controller.login 执行且无误报
envI14.controller.login();
assert(envI14.alerts.length === 0, 'I19 POST 失败后完整登录页执行不出现误报提示');

// 完整 Controller.index 下跨标签续期保留
const envI20 = createFullEnv();
envI20.controller.index();
envI20.clock.advance(50000);
(envI20.windowListeners.storage || []).forEach(function (l) { l({ key: 'idleActivity' }); });
envI20.clock.advance(55000);
assert(envI20.gets.length === 0, 'I20 完整控制器下其它标签页活动续期不登出');
envI20.clock.advance(6000);
assert(envI20.gets.length === 1, 'I21 完整控制器下跨标签续期结束后按新时限触发');

// localStorage 读取异常同样不得中断首屏空闲定时器
const envI22 = createFullEnv({ localStorageReadThrows: true });
let i22Threw = false;
try {
    envI22.controller.index();
} catch (e) {
    i22Threw = true;
}
assert(!i22Threw && activeTimers(envI22).length === 1 && activeTimers(envI22)[0].due === envI22.clock.now + 60000, 'I22 localStorage 读异常时 Controller.index 仍完成首屏定时器写入');

// 使用实际插件的委托点击处理器，模拟首屏已有选项卡，隔离布局计算。
function verifyTabStorage(file, blocked) {
    let script = fs.readFileSync(path.join(root, 'public/assets', file), 'utf8');
    if (file.endsWith('.min.js')) {
        const end = script.indexOf(',define("addtabs"');
        script = '(' + script.slice(script.lastIndexOf('function(t){t.fn.addtabs=', end), end) + ')';
    }
    const env = createFullEnv({sessionStorageWriteThrows: blocked});
    let click, activated = 0;
    const tab = {
        length: 1,
        on(event, selector, fn) {
            if (selector === '[addtabs]') click = fn;
            return this;
        },
        attr(key) { return {url: '/dashboard', addtabs: '1', title: 'Home'}[key]; },
        prop() { return '<a addtabs="1">Home</a>'; },
        is() { return false; }, data() {}, height() { return 800; }, resize() {},
        find() { return this; }, removeClass() {}, refreshAddtabs() {},
        addClass(name) { if (name === 'active') activated++; }
    };
    const jquery = Object.assign(() => tab, {fn: {}, extend: Object.assign});
    vm.runInNewContext(script, {jQuery: jquery, window: {}, history: {}, document: {}, sessionStorage: env.sessionStorage});
    const saved = MiniSet.prototype.addtabs;
    const trigger = MiniSet.prototype.trigger;
    try {
        MiniSet.prototype.addtabs = function (options) {
            jquery.fn.addtabs.call(tab, options);
            return this;
        };
        MiniSet.prototype.trigger = function (event) {
            if (click && event === 'click') {
                const handler = click;
                click = null;
                handler.call(tab, {});
            }
            return trigger.apply(this, arguments);
        };
        env.controller.index();
    } finally {
        MiniSet.prototype.addtabs = saved;
        MiniSet.prototype.trigger = trigger;
    }
    const label = file + ' blocked=' + blocked;
    assert(env.sessionStorage.setCalls === 1 && activated === 2, label + ' 首屏点击激活选项卡');
    assert(activeTimers(env).some(t => t.due === env.clock.now + 60000), label + ' 空闲计时器');
    assert((env.windowListeners.storage || []).length > 0, label + ' 跨标签监听');
}
for (const file of ['libs/fastadmin-addtabs/jquery.addtabs.js', 'js/require-backend.min.js', 'js/require-tenant.min.js']) {
    for (const blocked of [false, true]) verifyTabStorage(file, blocked);
}

let failed = 0;
for (const [name, ok] of results) {
    console.log((ok ? '[PASS] ' : '[FAIL] ') + name);
    if (!ok) {
        failed++;
    }
}
console.log('TOTAL: ' + results.length + ', FAILED: ' + failed);
process.exit(failed > 0 ? 1 : 0);
