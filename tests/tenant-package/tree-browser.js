// 在项目根目录运行 node tests/tenant-package/tree-browser.js，可用 EDGE_BIN 指定浏览器。
// 使用真实 jQuery、jsTree 和页面脚本，仅替换请求、提示和表单提交回调。
'use strict';

const {spawn} = require('child_process');
const fs = require('fs');
const os = require('os');
const path = require('path');
const edge = process.env.EDGE_BIN || 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe';
const assets = path.resolve(__dirname, '../../public/assets');
const temp = path.resolve(os.tmpdir());
const profile = fs.mkdtempSync(path.join(temp, 'fa-tree-'));
const browser = spawn(edge, [
    '--headless=new', '--disable-extensions', '--disable-background-networking', '--disable-sync',
    '--no-first-run', '--no-default-browser-check', '--user-data-dir=' + profile, '--remote-debugging-pipe', 'about:blank'
], {windowsHide: true, stdio: ['ignore', 'ignore', 'ignore', 'pipe', 'pipe']});
const pending = new Map();
let serial = 0;
let buffer = '';
const timeout = setTimeout(() => {
    console.error('浏览器测试超时');
    process.exitCode = 1;
    browser.kill();
}, 30000);

browser.once('error', error => {
    console.error(error.message);
    process.exitCode = 1;
});
browser.once('close', code => {
    clearTimeout(timeout);
    if (code !== 0 || !finished) process.exitCode = 1;
    if (path.dirname(profile) === temp && path.basename(profile).startsWith('fa-tree-')) {
        fs.rmSync(profile, {force: true, recursive: true, maxRetries: 6, retryDelay: 300});
    }
});

// 仅通过子进程管道与本次创建的无头浏览器通信。
function call(method, params = {}, sessionId) {
    return new Promise((resolve, reject) => {
        const id = ++serial;
        pending.set(id, {resolve, reject});
        browser.stdio[3].write(JSON.stringify({id, method, params, sessionId}) + '\0');
    });
}

browser.stdio[4].setEncoding('utf8').on('data', chunk => {
    buffer += chunk;
    let end;
    while ((end = buffer.indexOf('\0')) >= 0) {
        const message = JSON.parse(buffer.slice(0, end));
        buffer = buffer.slice(end + 1);
        const request = pending.get(message.id);
        if (!request) continue;
        pending.delete(message.id);
        if (message.error) request.reject(new Error(message.error.message));
        else request.resolve(message.result);
    }
});

// 准备与套餐和角色表单一致的关键字段。
function prepare(isPackage) {
    const fields = isPackage ? '<input name="rules_unchanged" value="0">' :
        '<select name="row[pid]" data-id="3" data-pid="1"><option>1</option><option>2</option></select>';
    document.body.innerHTML = '<form role="form">' + fields +
        '<input type="hidden" name="row[rules]" ' + (isPackage ? 'disabled' : '') + '>' +
        '<div id="treeview" data-id="3"></div><input id="checkall" type="checkbox">' +
        '<input id="expandall" type="checkbox"><div class="layer-footer"><button type="submit">save</button></div></form>';
    window.__ = key => key;
    window.requests = [];
    window.define = (deps, factory) => {
        const backend = {api: {toastr: {error: () => {}}}};
        const form = {api: {bindevent: (el, success, failure, submit) => { window.send = submit; }}};
        window.controller = factory(jQuery, null, backend, null, form);
    };
    $.ajax = options => {
        requests.push(options);
        return {abort: () => {}};
    };
}

// 分别在请求中、接口已返回及 jsTree 就绪后尝试保存。
async function exercise(isPackage) {
    const results = {};
    const tree = $('#treeview');
    const input = $('input[name="row[rules]"]');
    controller.edit();
    results.loading = send() === false;
    if (isPackage) {
        requests[0].error({statusText: 'error'});
        results.failed = send() === false;
        tree.find('button').trigger('click');
    } else {
        $('select').val('2').trigger('change');
        requests[0].success({code: 1, data: []});
        results.stale = send() === false;
    }
    const ready = new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error('未收到 ready.jstree')), 4000);
        tree.one('ready.jstree', () => {
            clearTimeout(timer);
            setTimeout(resolve, 0);
        });
    });
    requests[1].success({code: 1, data: [
        {id: 1, parent: '#', text: 'Sales'},
        {id: 2, parent: 1, text: 'Orders', state: {selected: true}}
    ]});
    results.beforeReady = send() === false;
    await ready;
    results.ready = send() === true && !input.prop('disabled') && input.val().split(',').sort().join(',') === '1,2';
    if (isPackage) results.preserve = $('[name=rules_unchanged]').val() === '1';
    tree.jstree('uncheck_all');
    results.clear = send() === true && input.val() === '' && (!isPackage || $('[name=rules_unchanged]').val() === '0');
    return results;
}

// 每个模块使用独立空白页，避免文档级事件互相影响。
async function testPage(moduleName) {
    const {targetId} = await call('Target.createTarget', {url: 'about:blank'});
    const {sessionId} = await call('Target.attachToTarget', {targetId, flatten: true});
    // 在空白页中执行本地脚本并转交脚本异常。
    async function evaluate(expression) {
        const response = await call('Runtime.evaluate', {expression, returnByValue: true, awaitPromise: true}, sessionId);
        if (response.exceptionDetails) {
            throw new Error(response.exceptionDetails.exception?.description || response.exceptionDetails.text);
        }
        return response.result.value;
    }
    // 从当前仓库加载实际资源。
    function load(file) {
        return evaluate(fs.readFileSync(path.join(assets, file), 'utf8') + '\n;true');
    }
    const isPackage = moduleName === 'backend/tenant/package';
    await load('libs/jquery/dist/jquery.min.js');
    await load('libs/jstree/dist/jstree.min.js');
    await evaluate('(' + prepare + ')(' + isPackage + ')');
    await load('js/' + moduleName + '.js');
    const results = await evaluate('(' + exercise + ')(' + isPackage + ')');
    console.log(moduleName, JSON.stringify(results));
    if (Object.values(results).includes(false)) process.exitCode = 1;
    await call('Target.closeTarget', {targetId});
}

// 按页面运行并检查浏览器是否提前退出。
async function run() {
    console.log((await call('Browser.getVersion')).product);
    for (const page of ['backend/tenant/package', 'backend/auth/group', 'tenant/auth/tenant_auth_group']) {
        await testPage(page);
    }
    finished = true;
}

let finished = false;
run().catch(error => {
    console.error(error.message.slice(0, 500));
    process.exitCode = 1;
}).finally(() => call('Browser.close').catch(() => browser.kill()));
