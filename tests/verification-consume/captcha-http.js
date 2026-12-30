// node tests/verification-consume/captcha-http.js <对应版本 php.exe>
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {once} = require('node:events');
const fs = require('node:fs');
const path = require('node:path');
const net = require('node:net');

// 通过真实 HTTP 和 Cookie 检查图片生成、跨请求校验与一次性消费。
async function run() {
    const socket = net.createServer().listen(0, '127.0.0.1');
    await once(socket, 'listening');
    const host = '127.0.0.1:' + socket.address().port;
    await new Promise(resolve => socket.close(resolve));
    const cwd = fs.mkdtempSync(path.join(require('node:os').tmpdir(), 'fa-captcha-'));
    const tp8 = fs.existsSync('数据库.sql');
    const invalid = tp8 ? 'Captcha is incorrect' : '验证码不正确';
    const frequent = tp8 ? 'Requests are too frequent' : '发送频繁';
    const args = tp8 ? ['-d', 'extension=php_pdo_sqlite.dll'] : [];
    const proc = spawn(process.argv[2], [...args, '-S', host, path.join(__dirname, 'captcha-router.php')],
        {cwd, env: {...process.env, FA_CAPTCHA_TEST: cwd}, stdio: ['ignore', 'ignore', 'pipe']});
    try {
        await once(proc.stderr, 'data');
        proc.stderr.resume();
        const base = 'http://' + host;
        const image = await fetch(base + '/common/captcha');
        assert.match(image.headers.get('content-type') || '', /^image\//);
        assert.ok((await image.arrayBuffer()).byteLength > 500);
        const cookie = image.headers.get('set-cookie').split(';')[0];
        assert.ok(cookie.startsWith('FA_TEST='));
        // 只比较业务提示，避免输出 Cookie 和会话信息。
        async function check(captcha, session, message) {
            const result = await fetch(base + '/ems/send', {method: 'POST', headers: {cookie: session},
                body: new URLSearchParams({email: 'sample@example.org', event: 'register', captcha})});
            assert.equal((await result.json()).msg, message);
        }
        await check('aaaa', '', invalid);
        await check('bbbb', cookie, invalid);
        await check('aaaa', cookie, frequent);
        await check('aaaa', cookie, invalid);
        for (const route of ['sms/send', 'sms/check', 'ems/send', 'ems/check', 'validate/check_sms_correct', 'validate/check_ems_correct']) {
            for (const event of [{event: 'x'}, {'event[]': 'register'}]) {
                const result = await fetch(base + '/' + route, {method: 'POST',
                    body: new URLSearchParams({email: 'sample@example.org', mobile: '13800000000', captcha: '123456', ...event})});
                assert.equal((await result.json()).msg, tp8 || route.startsWith('validate/') ? 'Invalid event' : '事件名称错误');
                if (route !== 'ems/send') {
                    assert.equal(result.headers.has('set-cookie'), false);
                }
            }
        }
        console.log('PASS: HTTP image, cookie, isolation, error, acceptance, replay, 12 invalid events');
    } finally {
        if (proc.exitCode === null && proc.signalCode === null) {
            const closed = once(proc, 'close');
            proc.kill();
            await closed;
        }
        fs.rmSync(cwd, {recursive: true, force: true});
    }
}
run().catch(error => { console.error(error.message); process.exitCode = 1; });
