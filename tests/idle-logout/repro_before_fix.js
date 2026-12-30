'use strict';

/**
 * 复现修复前问题（先复现再修复）：
 * 空闲自动登出代码查找 #logout_submit，但实际退出确认表单为 form#logout-form，
 * 导致自动登出从不提交 POST、会话未注销即跳登录页（假退出）。
 * 运行：node tests/idle-logout/repro_before_fix.js
 * 注：修复后本脚本应显示 [FAIL]，输出仅作修复前历史记录（见 repro_before_fix.out.txt）。
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.join(__dirname, '..', '..');
// 源码统一按 LF 处理，兼容 CRLF 换行
const source = fs.readFileSync(path.join(root, 'public', 'assets', 'js', 'backend', 'index.js'), 'utf8').replace(/\r\n/g, '\n');
const template = fs.readFileSync(path.join(root, 'app', 'admin', 'view', 'index', 'logout.html'), 'utf8').replace(/\r\n/g, '\n');

// 截取自动登出代码块（自注释起至 login 控制器前）
const start = source.indexOf('// 无操作自动登出');
const endMark = source.indexOf('login: function', start);
const seg = start === -1 || endMark === -1 ? '' : source.slice(start, endMark);
const cut = seg.lastIndexOf('\n\n        },');
const block = cut === -1 ? '' : seg.slice(0, cut);
if (!block) {
    console.error('[FAIL] 未能截取自动登出代码块');
    process.exit(1);
}

const results = [];
const assert = (condition, name) => {
    results.push([name, !!condition]);
    return !!condition;
};

// 与生产 $.parseHTML(html)（keepScripts=false）一致：剥离脚本节点后解析元素树
const VOID_TAGS = new Set(['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr']);

function MiniEl(tagName, attrs) {
    this.tagName = tagName.toLowerCase();
    this.attrs = attrs || {};
    this.children = [];
    this.parentNode = null;
}

// 模拟原生表单元素的原生 submit()：仅记录调用
const submits = [];
MiniEl.prototype.submit = function () {
    submits.push(this);
};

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
    for (const n of nodes) {
        if (n instanceof MiniEl) {
            n.parentNode = el;
            el.children.push(n);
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
MiniSet.prototype.attr = function (obj) {
    const el = this.elems[0];
    if (el) {
        for (const k in obj) {
            el.attrs[k.toLowerCase()] = obj[k];
        }
    }
    return this;
};
MiniSet.prototype.hide = function () {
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
MiniSet.prototype.val = function () {
    const el = this.elems[0];
    return el ? el.attrs['value'] : undefined;
};
MiniSet.prototype.on = function () {
    return this;
};
MiniSet.prototype.each = function () {
    return this;
};

// 按真实模板渲染 GET 退出确认页（ThinkPHP 标签以等效内容替换）
const issuedToken = 'token-issued-by-get';
const rendered = template
    .replace(/\{\$authToken\}/g, issuedToken)
    .replace(/\{:__\('([^']+)'\)\}/g, '$1')
    .replace(/\{include[^}]*\}/g, '')
    .replace(/\{__CDN__\}/g, '');

// 模板中存在当次令牌确认表单，但不存在代码查找的 #logout_submit
const parsedTop = parseNodes(rendered);
const realForm = parsedTop.reduce((found, node) => found || findById(node, 'logout-form'), null);
const findTokenInput = function (form) {
    if (!form) {
        return null;
    }
    for (const c of form.children) {
        if (c.tagName === 'input' && (c.attrs.name || '') === '__token__') {
            return c;
        }
        const found = findTokenInput(c);
        if (found) {
            return found;
        }
    }
    return null;
};
const tokenInput = findTokenInput(realForm);
assert(rendered.indexOf('logout_submit') === -1, '复现：模板不含代码查找的 #logout_submit');
assert(!!realForm, '复现：模板实际确认表单为 #logout-form');
assert(!!tokenInput && tokenInput.attrs.value === issuedToken, '复现：表单含模板当次下发的 __token__ 隐藏输入');

const locationFake = { href: '' };
const storage = {
    store: {},
    setItem: function (k, v) { this.store[k] = String(v); },
    getItem: function (k) { return Object.prototype.hasOwnProperty.call(this.store, k) ? this.store[k] : null; },
    removeItem: function (k) { delete this.store[k]; }
};
const bodyFake = new MiniEl('body', {});
let scheduled = null;

function $(arg) {
    if (arg == null) {
        return new MiniSet([]);
    }
    if (typeof arg === 'string' && arg.charAt(0) === '<') {
        return new MiniSet(parseNodes(arg));
    }
    return new MiniSet([arg]);
}
$.parseHTML = function (html) {
    return parseNodes(html);
};
$.get = function (url, cb) {
    state.getUrl = url;
    state.successCb = cb;
    return {
        done: function () { return this; },
        fail: function () { return this; }
    };
};

const state = { getUrl: '', successCb: null };
const sandbox = {
    $: $,
    Config: { autoLogout: 60 },
    Backend: { api: { fixurl: function (p) { return '/admin.php/' + p; } } },
    document: {
        hidden: false,
        body: bodyFake,
        addEventListener: function () {}
    },
    window: { addEventListener: function () {} },
    sessionStorage: storage,
    localStorage: storage,
    location: locationFake,
    Date: { now: function () { return 1700000000000; } },
    setTimeout: function (fn, delay) { scheduled = { fn: fn, delay: delay }; return 1; },
    clearTimeout: function () {},
    setInterval: function () { return 2; }
};
vm.createContext(sandbox);
vm.runInContext(block, sandbox);

// 初始 resetIdle 已按 idleLimit 调度超时定时器，触发它模拟空闲超时
assert(!!scheduled && scheduled.delay === 60000, '空闲超时定时器按 idleLimit 调度');
scheduled.fn();
assert(state.getUrl === '/admin.php/index/logout', '空闲超时后向固定退出地址发起 GET');
if (state.successCb) {
    state.successCb(rendered);
}

// 修复前实际行为：找不到表单 → 不提交 POST、跳登录页（假退出）
assert(submits.length === 0, '复现：未提交任何 POST 表单（会话未注销）');
assert(storage.store.idleLogoutNotice === undefined, '复现：未写入 idleLogoutNotice 提示');
assert(locationFake.href === '/admin.php/index/login', '复现：直接跳转登录页（假退出路径）');

let failed = 0;
for (const [name, ok] of results) {
    console.log((ok ? '[PASS] ' : '[FAIL] ') + name);
    if (!ok) {
        failed++;
    }
}
console.log('TOTAL: ' + results.length + ', FAILED: ' + failed);
process.exit(failed > 0 ? 1 : 0);
