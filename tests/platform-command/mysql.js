// node tests/platform-command/mysql.js [MySQL目录] [PHP程序]，仅使用临时实例。
'use strict';
const fs = require('fs');
const path = require('path');
const os = require('os');
const net = require('net');
const {spawn, spawnSync} = require('child_process');
const {once} = require('events');

const base = path.resolve(process.argv[2] || 'E:/phpstudy_pro/Extensions/MySQL5.7.26');
const root = path.resolve(__dirname, '../..');
const version = fs.existsSync(path.join(root, 'rocketadmin.sql')) ? '7.4.3' : '8.0.2';
const php = process.argv[3] || 'E:/phpstudy_pro/Extensions/php/php' + version + 'nts/php.exe';
const mysql = path.join(base, 'bin', 'mysqld.exe');
const temp = path.resolve(os.tmpdir());
const work = fs.mkdtempSync(path.join(temp, 'fa-history-'));
const data = path.join(work, 'data');

// 只为测试子进程申请本地回环端口。
async function getPort() {
    const server = net.createServer();
    server.listen(0, '127.0.0.1');
    await once(server, 'listening');
    const port = server.address().port;
    server.close();
    await once(server, 'close');
    return port;
}

// 初始化全新数据目录，测试完成后仅清理本次生成的目录。
async function run() {
    const port = await getPort();
    const options = {cwd: work, windowsHide: true, stdio: 'ignore'};
    const args = ['--no-defaults', '--basedir=' + base, '--datadir=' + data, '--secure-file-priv=NULL',
        '--log-error=' + path.join(work, 'mysqld.log'), '--pid-file=' + path.join(work, 'mysqld.pid'),
        '--bind-address=127.0.0.1', '--port=' + port, '--skip-log-bin', '--performance-schema=OFF',
        '--innodb-buffer-pool-size=32M', '--character-set-server=utf8mb4', '--collation-server=utf8mb4_unicode_ci'];
    const info = spawnSync(mysql, ['--no-defaults', '--version'], {windowsHide: true, encoding: 'utf8'});
    if (info.status !== 0) throw new Error('无法识别 MySQL 程序');
    if (/\b8\./.test(info.stdout)) {
        args.push('--mysqlx=0', '--no-monitor');
        // 工作站 PHP 7.4.3 的 mysqlnd 不支持 8.0.12 默认握手，仅调整本次临时实例。
        if (version === '7.4.3' && /\b8\.0\.12\b/.test(info.stdout)) {
            args.push('--default-authentication-plugin=mysql_native_password');
        }
    }
    const init = spawnSync(mysql, [...args, '--initialize-insecure'], {...options, timeout: 60000});
    if (init.status !== 0) throw new Error('临时数据库初始化失败');
    const child = spawn(mysql, args, options);
    const closed = once(child, 'close');
    try {
        const result = spawnSync(php, [path.join(__dirname, 'mysql.php'), work, String(port), String(child.pid)],
            {cwd: work, windowsHide: true, stdio: 'inherit', timeout: 60000});
        if (result.status !== 0) throw new Error('MySQL 集成验证失败');
    } finally {
        const timer = setTimeout(() => child.kill(), 5000);
        await closed;
        clearTimeout(timer);
    }
}

run().catch(error => {
    console.error(error.message);
    process.exitCode = 1;
}).finally(() => {
    if (path.dirname(work) === temp && /^fa-history-[a-z0-9]+$/i.test(path.basename(work))) {
        fs.rmSync(work, {recursive: true, force: true, maxRetries: 5, retryDelay: 300});
    }
});
