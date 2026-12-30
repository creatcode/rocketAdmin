<?php
// 使用项目指定 PHP 执行 tests/session/run.php，仅使用独占临时文件会话。
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/topthink/framework/src/helper.php';
require dirname(__DIR__, 2) . '/app/common.php';
require __DIR__ . '/headers.php';

use app\admin\service\UpgradeService;
use app\common\middleware\SessionInit;
use think\App;
use think\exception\HttpResponseException;
use think\Response;

// 模拟升级服务，供升级控制器并发测试注入耗时与结果。
class FakeUpgradeService extends UpgradeService
{
    public static $runHandler;
    public static $progressHandler;
    public static $historyRows = [];

    public function __construct()
    {
    }

    public function history(): array
    {
        return self::$historyRows;
    }

    public function run(string $expectedVersion): array
    {
        return (self::$runHandler)($expectedVersion);
    }

    public function progress(string $batch = '', string $after = ''): ?array
    {
        return (self::$progressHandler)($batch, $after);
    }
}

// 绕过模型鉴权并将升级服务替换为模拟实现的测试控制器。
class TestUpgradeController extends \app\admin\controller\system\Upgrade
{
    public function __construct($app)
    {
        $this->app = $app;
        $this->request = $app->request;
    }

    public function initialize()
    {
    }

    protected function createUpgradeService(): UpgradeService
    {
        return new FakeUpgradeService();
    }

    protected function success($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new HttpResponseException(Response::create(['code' => 1, 'msg' => (string)$msg, 'data' => $data], 'json', 200));
    }

    protected function error($msg = '', $url = null, $data = '', $wait = 3, array $header = []): void
    {
        throw new HttpResponseException(Response::create(['code' => 0, 'msg' => (string)$msg, 'data' => $data], 'json', 200));
    }
}

// 模拟重获锁后读取会话文件失败。
class FailingReadSessionInit extends SessionInit
{
    private $reads = 0;

    protected function readSessionFile()
    {
        $this->reads++;
        if ($this->reads >= 2) {
            throw new RuntimeException('session read failed');
        }
        return parent::readSessionFile();
    }
}

// 模拟令牌刷新后持久化会话失败。
class FailingPersistSessionInit extends SessionInit
{
    protected function writeSessionStore(): void
    {
        throw new RuntimeException('session write failed');
    }
}

$worker = isset($argv[1]);
$root = $worker ? $argv[1] : __DIR__ . '/runtime-' . bin2hex(random_bytes(8));
if (!$worker) {
    if (!mkdir($root, 0700)) {
        exit(1);
    }
    register_shutdown_function(static function () use ($root) {
        foreach (glob($root . '/*') as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        foreach (['session', 'session-locks'] as $subdir) {
            foreach (glob($root . '/' . $subdir . '/*') as $file) {
                unlink($file);
            }
            if (is_dir($root . '/' . $subdir)) {
                rmdir($root . '/' . $subdir);
            }
        }
        rmdir($root);
    });
}

// 创建独立请求，真实调用框架的文件会话和 Cookie 管理器。
function simulateSession(string $root, string $id, Closure $action, array $post = [], int $ttl = 3600, &$content = null, &$location = null, string $module = 'tenant', bool $bound = false, string $entry = '', &$cookies = null, array $get = [], string $middlewareClass = SessionInit::class, &$headers = null): array
{
    TestHeaderStore::reset();
    $app = new App($root);
    $app->http->name($module);
    $app->http->setBind($bound);
    $app->bind(['think\route\Url' => \think\app\Url::class]);
    $app->config->set(['type' => 'file', 'name' => 'SID', 'path' => $root . '/session',
        'expire' => $ttl, 'gc_probability' => 0], 'session');
    $request = $app->request->withCookie($id ? ['SID' => $id] : []);
    $app->config->set(['expire' => $ttl], 'cookie');
    $request->withServer(['REQUEST_METHOD' => $post ? 'POST' : 'GET'])->withPost($post)->withGet($get);
    if ($entry !== '') {
        // CLI 不会自动解析 Web 入口文件。
        $property = new ReflectionProperty($request, 'baseFile');
        $property->setAccessible(true);
        $property->setValue($request, $entry);
        $request->setUrl($entry . '/home');
    }
    $middleware = new $middlewareClass($app, $app->session);
    $response = $middleware->handle($request, static function () use ($action, $app) {
        $result = $action($app->session, $app);
        return $result instanceof Response ? $result : Response::create('ok');
    });
    $content = $response->getContent();
    $cookies = $app->cookie->getCookie();
    $location = $response->getHeader('Location');
    $headers = TestHeaderStore::all();
    $middleware->end($response);
    return [$response->getCode(), $app->cookie->getCookie()['SID'][0] ?? null];
}

// 校验失败时以非零状态终止。
function verifySession($condition, string $case): void
{
    if (!$condition) {
        throw new RuntimeException($case);
    }
    echo "PASS $case\n";
}

// 等待后台请求写入指定协调文件，超时返回失败。
function waitSessionFile(string $file, float $seconds = 5.0): bool
{
    $deadline = microtime(true) + $seconds;
    do {
        clearstatcache(true, $file);
        if (is_file($file)) {
            return true;
        }
        usleep(20000);
    } while (microtime(true) < $deadline);
    return false;
}

// 启动独立进程执行会话请求并等待就绪。
function startSessionWorker(string $root, string $id, string $mode = ''): array
{
    $command = [PHP_BINARY, __FILE__, $root, PHP_OS_FAMILY === 'Windows' ? strtoupper($id) : $id];
    if ($mode !== '') {
        $command[] = $mode;
    }
    $pipes = [];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    verifySession(is_resource($process), 'worker started ' . $mode);
    verifySession(trim((string)fgets($pipes[1])) === 'ready', 'worker ready ' . $mode);
    return [$process, $pipes];
}

// 读取后台请求结果并确认进程正常退出。
function finishSessionWorker(array $worker): array
{
    [$process, $pipes] = $worker;
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    verifySession($code === 0, 'worker exited cleanly ' . trim((string)$error));
    return json_decode((string)$output, true);
}

// 清理模拟耗时升级的进程间协调文件。
function resetUpgradeState(string $root): void
{
    @unlink($root . '/upgrade-state');
    @unlink($root . '/upgrade-release');
    @unlink($root . '/fake-upgrade-status.json');
}

// 发送 GET 请求并返回状态码、Cookie、响应内容与 Cookie 列表。
function sendSessionGet(string $root, string $id, Closure $action, array $get = []): array
{
    $content = null;
    $cookies = null;
    $location = null;
    $result = simulateSession($root, $id, $action, [], 3600, $content, $location, 'admin', false, '', $cookies, $get);
    return [$result[0], $result[1], $content, $cookies];
}

// 解析控制器 JSON 响应内容。
function decodeSessionJson($content)
{
    $data = is_string($content) ? json_decode($content, true) : null;
    return is_array($data) ? $data : null;
}

// 生成模拟升级状态。
function fakeUpgradeStatus(string $batch, string $state, string $message = ''): array
{
    return [
        'batch' => $batch, 'state' => $state, 'from_version' => '1.0.0', 'to_version' => '2.0.0',
        'sql_completed' => 0, 'sql_total' => 0, 'files_total' => 0, 'message' => $message, 'recoverable' => false,
    ];
}

// 写入模拟升级状态文件供 status 控制器查询。
function writeFakeUpgradeStatus(string $root, array $status): void
{
    file_put_contents($root . '/fake-upgrade-status.json', json_encode($status));
}

// 配置模拟升级服务的进度查询，支持按 after 找回未指定批次。
function useFakeUpgradeStatus(string $root): void
{
    FakeUpgradeService::$progressHandler = static function ($batch, $after) use ($root) {
        $file = $root . '/fake-upgrade-status.json';
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return null;
        }
        $status = json_decode((string)file_get_contents($file), true);
        if (!is_array($status)) {
            return null;
        }
        if ($batch !== '') {
            if ($status['batch'] !== $batch) {
                throw new RuntimeException('升级批次不存在。');
            }
            return $status;
        }
        if ($after !== '' && strcmp($status['batch'], $after) <= 0) {
            return null;
        }
        return $status;
    };
}

// 调用测试升级控制器并捕获其响应异常。
function invokeUpgradeController($app, Closure $action)
{
    $controller = new TestUpgradeController($app);
    try {
        $result = $action($controller);
    } catch (HttpResponseException $e) {
        return $e->getResponse();
    } catch (\Throwable $e) {
        return Response::create('', 'html', 500);
    }
    return $result instanceof Response ? $result : Response::create('', 'html', 500);
}

// 发送真实的升级 status GET 控制器请求。
function statusUpgradeRequest(string $root, string $id, array $get, &$captured = null): array
{
    $captured = null;
    $action = static function ($session, $app) use ($root, &$captured) {
        useFakeUpgradeStatus($root);
        $captured = $session->all();
        return invokeUpgradeController($app, static function ($controller) {
            return $controller->status();
        });
    };
    $result = sendSessionGet($root, $id, $action, $get);
    return [$result[0], $result[1], $result[2]];
}

// 创建含管理员身份和待刷新令牌的会话，可选闪存和临近续期的持久 Cookie 时间戳。
function createUpgradeSession(string $root, int $adminId, bool $withFlash = false, bool $oldCookie = false): string
{
    $sessionId = '';
    [, $sessionId] = simulateSession($root, '', static function ($session) use ($adminId, $withFlash) {
        $session->set('admin.id', $adminId);
        $session->set('__token__', 'old-token');
        if ($withFlash) {
            $session->flash('notice', 'hello');
        }
    });
    if ($oldCookie) {
        simulateSession($root, $sessionId, static function ($session) {
            $session->set('__cookie_issued_at', time() - 2000);
        });
    }
    return $sessionId;
}

// 在独立进程中执行升级控制器 run 并模拟耗时、失败或读会话失败。
function upgradeWorkerAction(string $root, string $mode, $session, $app)
{
    $batch = '20261227000001';
    FakeUpgradeService::$historyRows = [];
    if ($mode === 'upgrade-fail-slow') {
        FakeUpgradeService::$runHandler = static function () use ($root, $batch) {
            writeFakeUpgradeStatus($root, fakeUpgradeStatus($batch, 'downloading'));
            $deadline = microtime(true) + 3;
            while (microtime(true) < $deadline) {
                clearstatcache(true, $root . '/upgrade-release');
                if (is_file($root . '/upgrade-release')) {
                    break;
                }
                usleep(20000);
            }
            $failed = fakeUpgradeStatus($batch, 'failed', '模拟升级失败');
            writeFakeUpgradeStatus($root, $failed);
            FakeUpgradeService::$historyRows = [$failed];
            throw new RuntimeException('模拟升级失败');
        };
    } elseif ($mode === 'upgrade-fail' || $mode === 'upgrade-fail-nobatch') {
        FakeUpgradeService::$runHandler = static function () use ($root, $batch, $mode) {
            if ($mode === 'upgrade-fail') {
                $failed = fakeUpgradeStatus($batch, 'failed', '模拟升级失败');
                writeFakeUpgradeStatus($root, $failed);
                FakeUpgradeService::$historyRows = [$failed];
            }
            throw new RuntimeException('模拟升级失败');
        };
    } else {
        FakeUpgradeService::$runHandler = static function () use ($root, $batch) {
            writeFakeUpgradeStatus($root, fakeUpgradeStatus($batch, 'downloading'));
            $deadline = microtime(true) + 3;
            while (microtime(true) < $deadline) {
                clearstatcache(true, $root . '/upgrade-release');
                if (is_file($root . '/upgrade-release')) {
                    break;
                }
                usleep(20000);
            }
            $done = fakeUpgradeStatus($batch, 'done');
            writeFakeUpgradeStatus($root, $done);
            FakeUpgradeService::$historyRows = [$done];
            return ['batch' => $batch, 'state' => 'done'];
        };
    }
    return invokeUpgradeController($app, static function ($controller) {
        return $controller->run();
    });
}

if ($worker) {
    $mode = $argv[3] ?? '';
    echo "ready\n";
    flush();
    $upgradeMode = strpos($mode, 'upgrade-') === 0;
    $post = $upgradeMode ? ['__token__' => 'old-token', 'version' => '2.0.0'] : [];
    $middlewareClass = SessionInit::class;
    if ($mode === 'upgrade-readfail') {
        $middlewareClass = FailingReadSessionInit::class;
    } elseif ($mode === 'upgrade-persistfail') {
        $middlewareClass = FailingPersistSessionInit::class;
    }
    $content = null;
    $cookies = null;
    $location = null;
    $headers = null;
    $response = simulateSession($root, $argv[2], static function ($session, $app) use ($root, $mode) {
        if (strpos($mode, 'upgrade-') === 0) {
            return upgradeWorkerAction($root, $mode, $session, $app);
        }
        if ($mode === 'queued-write') {
            $session->set('writes', $session->get('writes', 0) + 1);
            return;
        }
        if ($mode === 'logout') {
            $session->delete('tenant');
            return;
        }
        if ($mode === '') {
            $session->set('late', true);
            return;
        }
        $middleware = $app->request->middleware(SessionInit::class);
        if ($mode === 'fail') {
            try {
                $middleware->suspendLock(static function () {
                    usleep(100000);
                    throw new RuntimeException('upgrade failed');
                });
            } catch (RuntimeException $e) {
                $session->set('failure_message', $e->getMessage());
            }
            $session->set('after_failure', true);
            return;
        }
        if ($mode === 'fail-uncaught') {
            $middleware->suspendLock(static function () {
                throw new RuntimeException('uncaught upgrade failure');
            });
            return;
        }
        if ($mode === 'slow' || $mode === 'slow-headers') {
            $middleware->suspendLock(static function () use ($root) {
                file_put_contents($root . '/upgrade-state', 'downloading');
                $deadline = microtime(true) + 3;
                while (microtime(true) < $deadline) {
                    clearstatcache(true, $root . '/upgrade-release');
                    if (is_file($root . '/upgrade-release')) {
                        break;
                    }
                    usleep(20000);
                }
                file_put_contents($root . '/upgrade-state', 'done');
            });
            $session->set('late_write', true);
        }
    }, $post, 3600, $content, $location, $upgradeMode ? 'admin' : 'tenant', false, '', $cookies, [], $middlewareClass, $headers);
    if ($upgradeMode) {
        echo json_encode([$response[0], $response[1], $content, $headers]);
    } elseif ($mode === 'slow-headers') {
        echo json_encode([$response[0], $response[1], null, $headers]);
    } else {
        echo json_encode($response);
    }
    exit;
}

[, $id] = simulateSession($root, '', static function ($session) {
    $session->set('admin.id', 7);
    $session->flash('notice', 'ok');
});
verifySession(strlen($id) === 32, 'new cookie');
[, $cookie] = simulateSession($root, $id, static function ($session) {
    verifySession($session->get('notice') === 'ok', 'flash saved once');
});
verifySession($cookie === null, 'ordinary responses omit stale cookie');

[, $newId] = simulateSession($root, $id, static function ($session) use ($root, $id, &$process, &$pipes) {
    verifySession(!$session->has('notice'), 'flash expired');
    $process = proc_open([PHP_BINARY, __FILE__, $root, PHP_OS_FAMILY === 'Windows' ? strtoupper($id) : $id], [1 => ['pipe', 'w']], $pipes);
    verifySession(trim(fgets($pipes[1])) === 'ready', 'parallel worker started');
    usleep(150000);
    verifySession(proc_get_status($process)['running'], 'parallel request waits');
    $session->regenerate(true);
    $session->set('tenant.id', 9);
});
$late = stream_get_contents($pipes[1]);
fclose($pipes[1]);
verifySession(proc_close($process) === 0 && json_decode($late, true) === [409, null], 'retired request rejected without cookie');
verifySession($newId && $id !== $newId && !is_file($root . '/session/sess_' . $id), 'old session removed');
simulateSession($root, $newId, static function ($session) use ($root, &$logoutWorker) {
    verifySession($session->get('admin.id') === 7 && $session->get('tenant.id') === 9, 'both identities persisted before redirect');
    $session->set('notice_saved', true);
    $pipes = [];
    $process = proc_open([PHP_BINARY, __FILE__, $root, PHP_OS_FAMILY === 'Windows' ? strtoupper($session->getId()) : $session->getId(), 'logout'], [1 => ['pipe', 'w']], $pipes);
    verifySession(trim(fgets($pipes[1])) === 'ready', 'logout request started');
    usleep(150000);
    verifySession(proc_get_status($process)['running'], 'logout waits for ordinary request');
    $logoutWorker = [$process, $pipes[1]];
});
[$logout, $output] = $logoutWorker;
$reply = stream_get_contents($output);
fclose($output);
verifySession(proc_close($logout) === 0 && json_decode($reply, true) === [200, null], 'logout completes without reissuing ID');
try {
    simulateSession($root, $newId, static function () {
        throw new RuntimeException('expected');
    });
} catch (RuntimeException $e) {
    verifySession($e->getMessage() === 'expected', 'exception propagated');
}
simulateSession($root, $newId, static function ($session) {
    verifySession($session->get('notice_saved') === true, 'earlier request state preserved');
    verifySession(!$session->has('tenant') && $session->get('admin.id') === 7, 'logout preserved after exception');
});

// 模拟浏览器未收到轮换响应，恢复入口不得执行原业务请求。
$blocked = static function () {
    throw new RuntimeException('Unexpected controller execution');
};
$expired = simulateSession($root, $id, $blocked, [], 3600, $body);
verifySession($expired === [409, null] && preg_match('/name="__session_restart" value="([a-f0-9]{64})"/', $body, $matches), 'retired ID offers explicit restart');
$restart = ['__session_restart' => $matches[1]];
verifySession(simulateSession($root, $id, $blocked, ['__session_restart' => 'invalid']) === [409, null], 'invalid restart rejected');
verifySession(simulateSession($root, $newId, $blocked, $restart) === [409, null], 'stale form cannot replace current cookie');
[$status, $fresh] = simulateSession($root, $id, $blocked, $restart, 3600, $body, $location);
verifySession($location === '/tenant/index/login', 'recovery goes to tenant login');
verifySession($status === 303 && $fresh && $fresh !== $id && $fresh !== $newId, 'restart creates unrelated ID');
verifySession(simulateSession($root, $id, $blocked, $restart) === [409, null], 'replayed restart rejected');
[$status, $extraCookie] = simulateSession($root, $fresh, static function ($session) {
    verifySession($session->get('tenant_autologin_blocked') === true, 'recovery blocks tenant auto-login');
    verifySession(!$session->has('admin') && !$session->has('tenant'), 'no identity copied on restart');
});
verifySession($status === 200 && $extraCookie === null, 'restart cookie remains stable on login page');
foreach ([
    ['admin', false, '/admin/index/login', ['keeplogin']],
    ['index', false, '/index/user/login', ['token', 'uid']],
    ['tenant', true, '/index/login', []],
    ['admin', true, '/index/login', ['keeplogin']],
    ['index', true, '/user/login', ['token', 'uid']],
] as [$module, $bound, $route, $removed]) {
    simulateSession($root, $id, $blocked, [], 3600, $body);
    preg_match('/name="__session_restart" value="([a-f0-9]{64})"/', $body, $match);
    [$code] = simulateSession($root, $id, $blocked, ['__session_restart' => $match[1]], 3600, $body, $location,
        $module, $bound, '/fixture/index.php', $cookies);
    verifySession($code === 303 && $location === '/fixture/index.php' . $route, $module . ' entry preserved');
    unset($cookies['SID']);
    verifySession(array_keys($cookies) === $removed, $module . ' only clears its own credentials');
    foreach ($cookies as $cookie) {
        verifySession($cookie[0] === '' && $cookie[1] < time(), $module . ' expired credential');
    }
}
[, $short] = simulateSession($root, '', static function ($session) {
    $session->set('admin.id', 8);
}, [], 60);
simulateSession($root, $short, static function ($session) {
    $session->set('__cookie_issued_at', time() - 35);
}, [], 60);
[$status, $renewed] = simulateSession($root, $short, static function ($session) use ($root, $short, &$queued) {
    $session->set('writes', 1);
    $queued = startSessionWorker($root, $short, 'queued-write');
    usleep(150000);
    verifySession(proc_get_status($queued[0])['running'], 'write queued before cookie renewal');
    verifySession($session->get('admin.id') === 8, 'active session preserves identity');
}, [], 60);
verifySession($renewed && $renewed !== $short, 'persistent cookie renews with rotated ID');
verifySession(finishSessionWorker($queued) === [200, null], 'queued write follows renewal without issuing cookie');
simulateSession($root, $renewed, static function ($session) {
    verifySession($session->get('writes') === 2 && $session->get('admin.id') === 8, 'both writes applied once to renewed identity');
});
verifySession(!is_file($root . '/session/sess_' . $short), 'queued write never restores old session');
verifySession(simulateSession($root, $short, $blocked) === [409, null], 'renewal blocks old response');

// 恰逢续期时撤销身份，等待中的写请求不能继承新会话。
simulateSession($root, $renewed, static function ($session) {
    $session->set('__cookie_issued_at', time() - 35);
}, [], 60);
[, $signedOut] = simulateSession($root, $renewed, static function ($session) use ($root, $renewed, &$waiting) {
    $waiting = startSessionWorker($root, $renewed, 'queued-write');
    usleep(150000);
    verifySession(proc_get_status($waiting[0])['running'], 'write waits during logout at renewal');
    $session->delete('admin');
}, [], 60);
verifySession($signedOut && $signedOut !== $renewed && finishSessionWorker($waiting) === [409, null],
    'logout at renewal rejects previously queued write');
simulateSession($root, $signedOut, static function ($session) {
    verifySession(!$session->has('admin') && $session->get('writes') === 2, 'rejected write has no side effects');
});

// 隔离模拟耗时升级：释放锁期间同会话轮询可见中间状态且不阻塞升级请求。
resetUpgradeState($root);
[, $upgradeId] = simulateSession($root, '', static function ($session) {
    $session->set('admin.id', 71);
    $session->set('tenant.id', 72);
});
$slow = startSessionWorker($root, $upgradeId, 'slow');
verifySession(waitSessionFile($root . '/upgrade-state'), 'slow upgrade entered suspended phase');
$polled = null;
[$pollCode, $pollCookie] = simulateSession($root, $upgradeId, static function ($session) use (&$polled) {
    $polled = [$session->get('admin.id'), $session->get('tenant.id')];
});
verifySession($pollCode === 200 && $pollCookie === null && $polled === [71, 72], 'status polling completes during suspended upgrade');
verifySession(file_get_contents($root . '/upgrade-state') === 'downloading', 'status observed intermediate upgrade state');
verifySession(proc_get_status($slow[0])['running'], 'upgrade still running when status returned');
file_put_contents($root . '/upgrade-release', '1');
verifySession(finishSessionWorker($slow) === [200, null], 'upgrade completes after lock reacquired without stale cookie');
simulateSession($root, $upgradeId, static function ($session) {
    verifySession($session->get('admin.id') === 71 && $session->get('tenant.id') === 72, 'identity preserved across suspended upgrade');
    verifySession($session->get('late_write') === true, 'upgrade session write persisted after polling');
});

// 锁释放期间操作失败后重新持锁，会话仍可正常读写。
$failed = startSessionWorker($root, $upgradeId, 'fail');
verifySession(finishSessionWorker($failed) === [200, null], 'failed suspended upgrade returns normal response');
simulateSession($root, $upgradeId, static function ($session) {
    verifySession($session->get('admin.id') === 71, 'identity preserved after suspended failure');
    verifySession($session->get('failure_message') === 'upgrade failed', 'suspended failure propagated to caller');
    verifySession($session->get('after_failure') === true, 'session writable after suspended failure');
});
$crashed = startSessionWorker($root, $upgradeId, 'fail-uncaught');
[$crashProcess, $crashPipes] = $crashed;
stream_get_contents($crashPipes[1]);
stream_get_contents($crashPipes[2]);
fclose($crashPipes[1]);
fclose($crashPipes[2]);
verifySession(proc_close($crashProcess) !== 0, 'uncaught suspended failure exits nonzero');
simulateSession($root, $upgradeId, static function ($session) {
    verifySession($session->get('admin.id') === 71, 'lock released after uncaught suspended failure');
});

// 锁释放期间会话被撤销，旧请求恢复后不得写回身份或下发旧 Cookie。
resetUpgradeState($root);
[, $revokedId] = simulateSession($root, '', static function ($session) {
    $session->set('admin.id', 81);
    $session->set('tenant.id', 82);
});
$revoking = startSessionWorker($root, $revokedId, 'slow');
verifySession(waitSessionFile($root . '/upgrade-state'), 'revoked slow upgrade entered suspended phase');
verifySession(simulateSession($root, $revokedId, static function ($session) {
    $session->delete('admin');
    $session->delete('tenant');
}) === [200, null], 'concurrent logout revokes identity');
$revokedContent = file_get_contents($root . '/session/sess_' . $revokedId);
file_put_contents($root . '/upgrade-release', '1');
verifySession(finishSessionWorker($revoking) === [409, null], 'stale request rejected after revocation without old cookie');
verifySession(file_get_contents($root . '/session/sess_' . $revokedId) === $revokedContent, 'revoked session unchanged by stale request');
simulateSession($root, $revokedId, static function ($session) {
    verifySession(!$session->has('admin') && !$session->has('tenant'), 'revoked identity not restored');
    verifySession(!$session->has('late_write'), 'stale request state not saved after revocation');
});

// 锁释放期间会话轮换，旧请求不得覆盖新会话或下发旧 ID。
resetUpgradeState($root);
[, $rotatingId] = simulateSession($root, '', static function ($session) {
    $session->set('admin.id', 91);
});
$rotating = startSessionWorker($root, $rotatingId, 'slow');
verifySession(waitSessionFile($root . '/upgrade-state'), 'rotating slow upgrade entered suspended phase');
[, $rotatedId] = simulateSession($root, $rotatingId, static function ($session) {
    $session->regenerate(true);
    $session->set('admin.id', 92);
});
verifySession($rotatedId && $rotatedId !== $rotatingId, 'concurrent rotation issues new ID');
file_put_contents($root . '/upgrade-release', '1');
verifySession(finishSessionWorker($rotating) === [409, null], 'stale request rejected after rotation without old cookie');
verifySession(!is_file($root . '/session/sess_' . $rotatingId), 'old session file not recreated after rotation');
simulateSession($root, $rotatedId, static function ($session) {
    verifySession($session->get('admin.id') === 92, 'new session identity preserved after stale response');
    verifySession(!$session->has('late_write'), 'stale request state not saved after rotation');
});

// 真实 run/status 接入：令牌刷新先落盘，解锁期间状态可见在途进度与未识别批次。
resetUpgradeState($root);
$runId = createUpgradeSession($root, 61);
$slowRun = startSessionWorker($root, $runId, 'upgrade-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'upgrade run entered suspended phase');
$captured = null;
[$statusCode, $statusCookie, $statusBody] = statusUpgradeRequest($root, $runId, ['batch' => '', 'after' => '0'], $captured);
$statusJson = decodeSessionJson($statusBody);
verifySession($statusCode === 200 && $statusCookie === null && is_array($statusJson)
    && $statusJson['batch'] === '20261227000001' && $statusJson['state'] === 'downloading',
    'in-flight status discovers batch by after');
verifySession(isset($captured['__token__']) && $captured['__token__'] !== 'old-token'
    && strlen($captured['__token__']) === 64 && $captured['admin']['id'] === 61,
    'refreshed token persisted before unlock');
[$knownCode, , $knownBody] = statusUpgradeRequest($root, $runId, ['batch' => '20261227000001']);
$knownJson = decodeSessionJson($knownBody);
verifySession($knownCode === 200 && is_array($knownJson)
    && $knownJson['batch'] === '20261227000001' && $knownJson['state'] === 'downloading',
    'in-flight status recognized by known batch');
verifySession(proc_get_status($slowRun[0])['running'], 'upgrade run still running after in-flight status');
file_put_contents($root . '/upgrade-release', '1');
[$runCode, $runCookie, $runBody] = finishSessionWorker($slowRun);
$runJson = decodeSessionJson($runBody);
verifySession($runCode === 200 && $runCookie === null && is_array($runJson)
    && $runJson['code'] === 1 && $runJson['data']['batch'] === '20261227000001',
    'upgrade run returns success after in-flight status');
[$doneCode, $doneCookie, $doneBody] = statusUpgradeRequest($root, $runId, ['batch' => '', 'after' => '0'], $doneCaptured);
$doneJson = decodeSessionJson($doneBody);
verifySession($doneCode === 200 && $doneCookie === null && is_array($doneJson)
    && $doneJson['state'] === 'done' && $doneCaptured['admin']['id'] === 61,
    'final status visible after run success');

// 正常闪存消费：status GET 消费闪存不应覆盖 run 最终结果或复活已消费闪存。
resetUpgradeState($root);
$flashId = createUpgradeSession($root, 62, true);
$flashRun = startSessionWorker($root, $flashId, 'upgrade-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'flash upgrade run entered suspended phase');
$flashCaptured = null;
[$flashStatus, $flashStatusCookie, $flashBody] = statusUpgradeRequest($root, $flashId, ['batch' => '', 'after' => '0'], $flashCaptured);
verifySession($flashCaptured['notice'] === 'hello', 'status request read pre-existing flash');
verifySession($flashStatus === 200 && $flashStatusCookie === null, 'status request consumes flash during suspended run');
file_put_contents($root . '/upgrade-release', '1');
[$flashRunCode, $flashRunCookie, $flashRunBody] = finishSessionWorker($flashRun);
$flashRunJson = decodeSessionJson($flashRunBody);
verifySession($flashRunCode === 200 && $flashRunCookie === null && is_array($flashRunJson)
    && $flashRunJson['code'] === 1 && $flashRunJson['data']['state'] === 'done',
    'upgrade run result preserved after flash consumption');
simulateSession($root, $flashId, static function ($session) {
    verifySession(!$session->has('notice'), 'consumed flash not restored by stale run response');
    verifySession($session->get('admin.id') === 62, 'identity preserved after flash consumption');
});

// 升级请求开始后才产生的闪存应留给下一次请求。
resetUpgradeState($root);
$newFlashId = createUpgradeSession($root, 65);
$newFlashRun = startSessionWorker($root, $newFlashId, 'upgrade-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'new flash run entered suspended phase');
simulateSession($root, $newFlashId, static function ($session) {
    $session->flash('notice', 'created during upgrade');
});
file_put_contents($root . '/upgrade-release', '1');
[$newFlashCode, $newFlashCookie] = finishSessionWorker($newFlashRun);
verifySession($newFlashCode === 200 && $newFlashCookie === null, 'concurrent flash preserves run response');
simulateSession($root, $newFlashId, static function ($session) {
    verifySession($session->get('notice') === 'created during upgrade', 'next request reads concurrent flash');
});
simulateSession($root, $newFlashId, static function ($session) {
    verifySession(!$session->has('notice'), 'concurrent flash expires after one request');
});

// 正常持久 Cookie 续期轮换：status GET 换代后旧 run 结果仍返回且不下发旧 Cookie。
resetUpgradeState($root);
$renewId = createUpgradeSession($root, 63, false, true);
$renewRun = startSessionWorker($root, $renewId, 'upgrade-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'renewal upgrade run entered suspended phase');
$renewCaptured = null;
[$renewStatus, $renewedId, $renewBody] = statusUpgradeRequest($root, $renewId, ['batch' => '', 'after' => '0'], $renewCaptured);
verifySession($renewStatus === 200 && $renewedId && $renewedId !== $renewId, 'status renews persistent cookie with new ID');
verifySession($renewCaptured['__token__'] !== 'old-token' && strlen($renewCaptured['__token__']) === 64,
    'renewed session retains refreshed token');
file_put_contents($root . '/upgrade-release', '1');
[$renewRunCode, $renewRunCookie, $renewRunBody] = finishSessionWorker($renewRun);
$renewRunJson = decodeSessionJson($renewRunBody);
verifySession($renewRunCode === 200 && $renewRunCookie === null && is_array($renewRunJson)
    && $renewRunJson['code'] === 1 && $renewRunJson['data']['state'] === 'done',
    'run result preserved after normal cookie renewal');
verifySession(!is_file($root . '/session/sess_' . $renewId), 'old session not recreated after normal renewal');
[$renewDoneCode, $renewDoneCookie, $renewDoneBody] = statusUpgradeRequest($root, $renewedId, ['batch' => '', 'after' => '0'], $renewDoneCaptured);
$renewDoneJson = decodeSessionJson($renewDoneBody);
verifySession($renewDoneCode === 200 && $renewDoneCookie === null && is_array($renewDoneJson)
    && $renewDoneJson['state'] === 'done' && $renewDoneCaptured['admin']['id'] === 63,
    'new session continues after normal renewal');
verifySession($renewedId && $renewDoneCaptured['__token__'] === $renewCaptured['__token__'],
    'new session retains refreshed token after renewal');

// 真实 run 失败：返回已创建批次并可由 status 查询失败现场。
resetUpgradeState($root);
$failId = createUpgradeSession($root, 64);
$failWorker = startSessionWorker($root, $failId, 'upgrade-fail');
[$failCode, $failCookie, $failBody] = finishSessionWorker($failWorker);
$failJson = decodeSessionJson($failBody);
verifySession($failCode === 200 && $failCookie === null && is_array($failJson)
    && $failJson['code'] === 0 && strpos($failJson['msg'], '模拟升级失败') !== false
    && $failJson['data']['batch'] === '20261227000001', 'upgrade failure returns batch identity');
[$failStatus, $failStatusCookie, $failStatusBody] = statusUpgradeRequest($root, $failId, ['batch' => '20261227000001']);
$failStatusJson = decodeSessionJson($failStatusBody);
verifySession($failStatus === 200 && $failStatusCookie === null && is_array($failStatusJson)
    && $failStatusJson['state'] === 'failed', 'failed status visible after run failure');

// 批次未识别时失败：返回空批次供前端停止轮询并展示错误。
resetUpgradeState($root);
$noBatchId = createUpgradeSession($root, 65);
$noBatchWorker = startSessionWorker($root, $noBatchId, 'upgrade-fail-nobatch');
[$noBatchCode, $noBatchCookie, $noBatchBody] = finishSessionWorker($noBatchWorker);
$noBatchJson = decodeSessionJson($noBatchBody);
verifySession($noBatchCode === 200 && $noBatchCookie === null && is_array($noBatchJson)
    && $noBatchJson['code'] === 0 && $noBatchJson['data']['batch'] === '',
    'failure without batch reports empty batch');

// 重获锁后读取会话失败且并发撤销：不得把旧内存身份写回。
resetUpgradeState($root);
$readFailId = createUpgradeSession($root, 66);
$readFailWorker = startSessionWorker($root, $readFailId, 'upgrade-readfail');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'read-fail run entered suspended phase');
verifySession(simulateSession($root, $readFailId, static function ($session) {
    $session->delete('admin');
    $session->set('revoked', true);
}) === [200, null], 'concurrent revocation during read-fail run');
$revokedBefore = file_get_contents($root . '/session/sess_' . $readFailId);
file_put_contents($root . '/upgrade-release', '1');
[$readFailCode, $readFailCookie] = finishSessionWorker($readFailWorker);
verifySession($readFailCode === 409 && $readFailCookie === null, 'read failure after reacquire rejects old response');
verifySession(file_get_contents($root . '/session/sess_' . $readFailId) === $revokedBefore, 'read failure leaves revoked session unchanged');
simulateSession($root, $readFailId, static function ($session) {
    verifySession(!$session->has('admin') && $session->get('revoked') === true, 'read failure does not restore revoked identity');
});

// 令牌刷新会话持久化失败：不执行升级、不下发成功响应或旧 Cookie。
resetUpgradeState($root);
$persistFailId = createUpgradeSession($root, 67);
$persistFailWorker = startSessionWorker($root, $persistFailId, 'upgrade-persistfail');
[$persistFailCode, $persistFailCookie] = finishSessionWorker($persistFailWorker);
verifySession($persistFailCode === 409 && $persistFailCookie === null, 'token persist failure rejects response without cookie');
verifySession(!is_file($root . '/fake-upgrade-status.json'), 'token persist failure does not run upgrade service');
$persistStatusCaptured = null;
[$persistStatus, , $persistStatusBody] = statusUpgradeRequest($root, $persistFailId, ['batch' => '', 'after' => '0'], $persistStatusCaptured);
verifySession($persistStatus === 200 && $persistStatusBody === 'null' && $persistStatusCaptured['__token__'] === 'old-token',
    'token persist failure leaves old session token untouched');

// 真实耗时 run 期间撤销：旧响应仍被拒绝且不恢复身份。
resetUpgradeState($root);
$runRevokeId = createUpgradeSession($root, 68);
$runRevokeWorker = startSessionWorker($root, $runRevokeId, 'upgrade-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'revocation run entered suspended phase');
verifySession(simulateSession($root, $runRevokeId, static function ($session) {
    $session->delete('admin');
    $session->set('revoked', true);
}) === [200, null], 'concurrent logout during real run');
file_put_contents($root . '/upgrade-release', '1');
[$runRevokeCode, $runRevokeCookie] = finishSessionWorker($runRevokeWorker);
verifySession($runRevokeCode === 409 && $runRevokeCookie === null, 'revoked real run rejected without old cookie');
simulateSession($root, $runRevokeId, static function ($session) {
    verifySession(!$session->has('admin') && $session->get('revoked') === true, 'revoked real run keeps logout');
});

// 锁释放期间同身份另一表单刷新默认令牌：升级成功响应保留且采用最新令牌。
resetUpgradeState($root);
$formTokenId = createUpgradeSession($root, 69);
$formTokenRun = startSessionWorker($root, $formTokenId, 'upgrade-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'form token run entered suspended phase');
$refreshedToken = str_repeat('a', 64);
verifySession(simulateSession($root, $formTokenId, static function ($session) use ($refreshedToken) {
    verifySession($session->get('admin.id') === 69, 'concurrent form keeps same identity');
    $session->set('__token__', $refreshedToken);
    $session->set('__token_tenant_shop_index__', 'shop-new');
    $session->set('__token_general_attachment_index__', 'attachment-new');
    $session->set('__token_general_attachment_index___pages', ['identity' => 'admin', 'tokens' => ['page-1']]);
    $session->set('__token_general_tenant_attachment_index___pages', ['identity' => 'tenant', 'tokens' => ['page-2']]);
    $session->set('__token_config_delete__', 'config-del');
}) === [200, null], 'same-identity form refreshes default token');
file_put_contents($root . '/upgrade-release', '1');
[$formTokenCode, $formTokenCookie, $formTokenBody, $formTokenHeaders] = finishSessionWorker($formTokenRun);
$formTokenJson = decodeSessionJson($formTokenBody);
verifySession($formTokenCode === 200 && $formTokenCookie === null && is_array($formTokenJson)
    && $formTokenJson['code'] === 1 && $formTokenJson['data']['state'] === 'done',
    'upgrade success preserved after concurrent form token refresh');
verifySession(is_array($formTokenHeaders) && ($formTokenHeaders['__token__'] ?? null) === $refreshedToken
    && $formTokenHeaders['__token__'] !== 'old-token', 'success response token header matches latest session token');
simulateSession($root, $formTokenId, static function ($session) use ($refreshedToken) {
    verifySession($session->get('__token__') === $refreshedToken, 'latest form token retained after upgrade');
    verifySession($session->get('__token_tenant_shop_index__') === 'shop-new', 'latest shop token retained');
    verifySession($session->get('__token_general_attachment_index__') === 'attachment-new', 'latest attachment token retained');
    verifySession($session->get('__token_general_attachment_index___pages.tokens') === ['page-1'], 'platform attachment pool retained');
    verifySession($session->get('__token_general_tenant_attachment_index___pages.tokens') === ['page-2'], 'tenant attachment pool retained');
    verifySession($session->get('__token_config_delete__') === 'config-del', 'configuration deletion token retained');
    verifySession($session->get('admin.id') === 69, 'identity retained after concurrent form token refresh');
});
$formFollowChecked = null;
verifySession(simulateSession($root, $formTokenId, static function ($session, $app) use (&$formFollowChecked) {
    $formFollowChecked = $app->request->checkToken('__token__', $app->request->post());
}, ['__token__' => $formTokenHeaders['__token__']]) === [200, null], 'follow-up request accepts success header token');
verifySession($formFollowChecked === true, 'success header token validates subsequent operation');

// 释放锁期间同身份刷新令牌并完成后续业务写入：两者均保留。
resetUpgradeState($root);
$lateTokenId = createUpgradeSession($root, 75);
$lateTokenRun = startSessionWorker($root, $lateTokenId, 'slow');
verifySession(waitSessionFile($root . '/upgrade-state'), 'late token run entered suspended phase');
$lateToken = str_repeat('b', 64);
verifySession(simulateSession($root, $lateTokenId, static function ($session) use ($lateToken) {
    $session->set('__token__', $lateToken);
}) === [200, null], 'concurrent same-identity token refresh during slow callback');
file_put_contents($root . '/upgrade-release', '1');
verifySession(finishSessionWorker($lateTokenRun) === [200, null], 'slow callback succeeds after concurrent token refresh');
simulateSession($root, $lateTokenId, static function ($session) use ($lateToken) {
    verifySession($session->get('__token__') === $lateToken, 'latest token kept together with suspended write');
    verifySession($session->get('late_write') === true && $session->get('admin.id') === 75,
        'suspended business write preserved after token refresh');
});

// 令牌命名空间中的退出身份标记不能当作可忽略的表单令牌。
resetUpgradeState($root);
$logoutMarkerId = createUpgradeSession($root, 76);
$markerRun = startSessionWorker($root, $logoutMarkerId, 'upgrade-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'logout marker run suspended');
simulateSession($root, $logoutMarkerId, static function ($session) {
    $session->set('__token_admin_index_logout_identity__', 'identity-changed');
});
file_put_contents($root . '/upgrade-release', '1');
verifySession(finishSessionWorker($markerRun)[0] === 409, 'logout identity marker still invalidates stale response');

// 令牌刷新同时伴随业务数据变化：仍拒绝旧升级响应。
resetUpgradeState($root);
$bizChangeId = createUpgradeSession($root, 76);
$bizChangeRun = startSessionWorker($root, $bizChangeId, 'upgrade-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'business change run entered suspended phase');
$bizToken = str_repeat('c', 64);
verifySession(simulateSession($root, $bizChangeId, static function ($session) use ($bizToken) {
    $session->set('__token__', $bizToken);
    $session->set('business.flag', 'changed');
}) === [200, null], 'concurrent token refresh with business change persists');
file_put_contents($root . '/upgrade-release', '1');
[$bizChangeCode, $bizChangeCookie] = finishSessionWorker($bizChangeRun);
verifySession($bizChangeCode === 409 && $bizChangeCookie === null, 'business change with token refresh still rejects old response');
simulateSession($root, $bizChangeId, static function ($session) use ($bizToken) {
    verifySession($session->get('__token__') === $bizToken && $session->get('business.flag') === 'changed'
        && $session->get('admin.id') === 76, 'business change not overwritten by stale upgrade response');
});

// 令牌刷新同时伴随身份变化：仍拒绝旧升级响应。
resetUpgradeState($root);
$identityChangeId = createUpgradeSession($root, 77);
$identityChangeRun = startSessionWorker($root, $identityChangeId, 'upgrade-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'identity change run entered suspended phase');
$identityToken = str_repeat('d', 64);
verifySession(simulateSession($root, $identityChangeId, static function ($session) use ($identityToken) {
    $session->set('__token__', $identityToken);
    $session->set('admin.id', 78);
}) === [200, null], 'concurrent token refresh with identity change persists');
file_put_contents($root . '/upgrade-release', '1');
[$identityChangeCode, $identityChangeCookie, , $identityChangeHeaders] = finishSessionWorker($identityChangeRun);
verifySession($identityChangeCode === 409 && $identityChangeCookie === null, 'identity change with token refresh still rejects old response');
verifySession(is_array($identityChangeHeaders) && !array_key_exists('__token__', $identityChangeHeaders),
    'identity change 409 removes existing token header');
simulateSession($root, $identityChangeId, static function ($session) use ($identityToken) {
    verifySession($session->get('__token__') === $identityToken && $session->get('admin.id') === 78,
        'changed identity preserved after stale upgrade response');
});

// 令牌刷新同时伴随撤销登录：仍拒绝旧升级响应且不恢复身份。
resetUpgradeState($root);
$revokeTokenId = createUpgradeSession($root, 79);
$revokeTokenRun = startSessionWorker($root, $revokeTokenId, 'upgrade-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'revocation token run entered suspended phase');
$revokeToken = str_repeat('e', 64);
verifySession(simulateSession($root, $revokeTokenId, static function ($session) use ($revokeToken) {
    $session->set('__token__', $revokeToken);
    $session->delete('admin');
}) === [200, null], 'concurrent token refresh with logout persists');
file_put_contents($root . '/upgrade-release', '1');
[$revokeTokenCode, $revokeTokenCookie, , $revokeTokenHeaders] = finishSessionWorker($revokeTokenRun);
verifySession($revokeTokenCode === 409 && $revokeTokenCookie === null, 'logout with token refresh still rejects old response');
verifySession(is_array($revokeTokenHeaders) && !array_key_exists('__token__', $revokeTokenHeaders),
    'revocation 409 removes existing token header');
simulateSession($root, $revokeTokenId, static function ($session) use ($revokeToken) {
    verifySession($session->get('__token__') === $revokeToken && !$session->has('admin'),
        'revoked identity not restored by stale upgrade response');
});

// 正常持久 Cookie 续期同时刷新令牌：旧升级响应保留且新会话保留最新令牌。
resetUpgradeState($root);
$renewTokenId = createUpgradeSession($root, 83, false, true);
$renewTokenRun = startSessionWorker($root, $renewTokenId, 'upgrade-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'renewal token run entered suspended phase');
$renewToken = str_repeat('f', 64);
$renewConcurrentCaptured = null;
[$renewConcurrentCode, $renewTokenId2] = simulateSession($root, $renewTokenId, static function ($session) use ($renewToken, &$renewConcurrentCaptured) {
    $session->set('__token__', $renewToken);
    $renewConcurrentCaptured = $session->get('admin.id');
});
verifySession($renewConcurrentCode === 200 && $renewConcurrentCaptured === 83
    && $renewTokenId2 && $renewTokenId2 !== $renewTokenId, 'concurrent form renews persistent cookie with token refresh');
file_put_contents($root . '/upgrade-release', '1');
[$renewTokenCode, $renewTokenCookie, $renewTokenBody, $renewTokenHeaders] = finishSessionWorker($renewTokenRun);
$renewTokenJson = decodeSessionJson($renewTokenBody);
verifySession($renewTokenCode === 200 && $renewTokenCookie === null && is_array($renewTokenJson)
    && $renewTokenJson['code'] === 1 && $renewTokenJson['data']['state'] === 'done',
    'upgrade success preserved after cookie renewal with token refresh');
verifySession(is_array($renewTokenHeaders) && ($renewTokenHeaders['__token__'] ?? null) === $renewToken,
    'renewal success response token header matches latest renewed session token');
simulateSession($root, $renewTokenId2, static function ($session) use ($renewToken) {
    verifySession($session->get('__token__') === $renewToken && $session->get('admin.id') === 83,
        'renewed session keeps latest form token and identity');
});
$renewFollowChecked = null;
verifySession(simulateSession($root, $renewTokenId2, static function ($session, $app) use (&$renewFollowChecked) {
    $renewFollowChecked = $app->request->checkToken('__token__', $app->request->post());
}, ['__token__' => $renewTokenHeaders['__token__']]) === [200, null], 'renewed follow-up request accepts header token');
verifySession($renewFollowChecked === true, 'renewal header token validates subsequent operation');

// 升级失败异常响应同样同步最新令牌头，后续操作可使用新令牌。
resetUpgradeState($root);
$failTokenId = createUpgradeSession($root, 84);
$failTokenRun = startSessionWorker($root, $failTokenId, 'upgrade-fail-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'fail token run entered suspended phase');
$failRefreshToken = str_repeat('1', 64);
verifySession(simulateSession($root, $failTokenId, static function ($session) use ($failRefreshToken) {
    $session->set('__token__', $failRefreshToken);
}) === [200, null], 'concurrent same-identity token refresh before upgrade failure');
file_put_contents($root . '/upgrade-release', '1');
[$failTokenCode, $failTokenCookie, $failTokenBody, $failTokenHeaders] = finishSessionWorker($failTokenRun);
$failTokenJson = decodeSessionJson($failTokenBody);
verifySession($failTokenCode === 200 && $failTokenCookie === null && is_array($failTokenJson)
    && $failTokenJson['code'] === 0 && ($failTokenJson['data']['batch'] ?? '') === '20261227000001',
    'upgrade failure response preserved after concurrent token refresh');
verifySession(is_array($failTokenHeaders) && ($failTokenHeaders['__token__'] ?? null) === $failRefreshToken
    && $failTokenHeaders['__token__'] !== 'old-token', 'error response token header matches latest session token');
simulateSession($root, $failTokenId, static function ($session) use ($failRefreshToken) {
    verifySession($session->get('__token__') === $failRefreshToken && $session->get('admin.id') === 84,
        'failure response leaves latest token and identity intact');
});
$failFollowChecked = null;
verifySession(simulateSession($root, $failTokenId, static function ($session, $app) use (&$failFollowChecked) {
    $failFollowChecked = $app->request->checkToken('__token__', $app->request->post());
}, ['__token__' => $failTokenHeaders['__token__']]) === [200, null], 'failing upgrade follow-up accepts refreshed header token');
verifySession($failFollowChecked === true, 'refreshed token from error response validates subsequent operation');

// 并发消费默认令牌后令牌不存在：升级仍返回成功，移除旧令牌头且不回写旧值或暴露无关令牌。
resetUpgradeState($root);
$consumeId = createUpgradeSession($root, 85);
$otherToken = str_repeat('2', 64);
simulateSession($root, $consumeId, static function ($session) use ($otherToken) {
    $session->set('__token_other__', $otherToken);
    $session->set('unrelated_business', 'kept');
});
$consumeRun = startSessionWorker($root, $consumeId, 'upgrade-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'token consumption run entered suspended phase');
verifySession(simulateSession($root, $consumeId, static function ($session) {
    $session->delete('__token__');
}) === [200, null], 'concurrent same-identity consumption deletes default token');
file_put_contents($root . '/upgrade-release', '1');
[$consumeCode, $consumeCookie, $consumeBody, $consumeHeaders] = finishSessionWorker($consumeRun);
$consumeJson = decodeSessionJson($consumeBody);
verifySession($consumeCode === 200 && $consumeCookie === null && is_array($consumeJson)
    && $consumeJson['code'] === 1 && $consumeJson['data']['state'] === 'done',
    'upgrade success preserved after concurrent token consumption');
verifySession(is_array($consumeHeaders) && !array_key_exists('__token__', $consumeHeaders),
    'consumed default token header removed without exposing unrelated tokens');
simulateSession($root, $consumeId, static function ($session) use ($otherToken) {
    verifySession(!$session->has('__token__') && $session->get('__token_other__') === $otherToken
        && $session->get('unrelated_business') === 'kept' && $session->get('admin.id') === 85,
        'consumed token not restored while unrelated session data retained');
});

// 续期同时消费默认令牌：成功响应移除旧令牌头，新会话不回写旧令牌。
resetUpgradeState($root);
$renewConsumeId = createUpgradeSession($root, 86, false, true);
$renewConsumeRun = startSessionWorker($root, $renewConsumeId, 'upgrade-slow');
verifySession(waitSessionFile($root . '/fake-upgrade-status.json'), 'renewal consumption run entered suspended phase');
[$renewConsumeCode, $renewConsumeId2] = simulateSession($root, $renewConsumeId, static function ($session) {
    $session->delete('__token__');
});
verifySession($renewConsumeCode === 200 && $renewConsumeId2 && $renewConsumeId2 !== $renewConsumeId,
    'concurrent consumption renews persistent cookie without default token');
file_put_contents($root . '/upgrade-release', '1');
[$renewConsumeRunCode, $renewConsumeCookie, $renewConsumeBody, $renewConsumeHeaders] = finishSessionWorker($renewConsumeRun);
$renewConsumeJson = decodeSessionJson($renewConsumeBody);
verifySession($renewConsumeRunCode === 200 && $renewConsumeCookie === null && is_array($renewConsumeJson)
    && $renewConsumeJson['code'] === 1 && $renewConsumeJson['data']['state'] === 'done',
    'upgrade success preserved after renewal with token consumption');
verifySession(is_array($renewConsumeHeaders) && !array_key_exists('__token__', $renewConsumeHeaders),
    'renewal consumption removes old token header');
simulateSession($root, $renewConsumeId2, static function ($session) {
    verifySession(!$session->has('__token__') && $session->get('admin.id') === 86,
        'renewed session does not restore consumed token');
});
verifySession(!is_file($root . '/session/sess_' . $renewConsumeId), 'old session removed after renewal consumption');

// 未下发令牌头的请求刷新会话后不得新增令牌头暴露。
resetUpgradeState($root);
$noHeaderId = createUpgradeSession($root, 87);
$noHeaderRun = startSessionWorker($root, $noHeaderId, 'slow-headers');
verifySession(waitSessionFile($root . '/upgrade-state'), 'headerless run entered suspended phase');
$noHeaderToken = str_repeat('3', 64);
verifySession(simulateSession($root, $noHeaderId, static function ($session) use ($noHeaderToken) {
    $session->set('__token__', $noHeaderToken);
}) === [200, null], 'concurrent token refresh during headerless request');
file_put_contents($root . '/upgrade-release', '1');
[$noHeaderCode, $noHeaderCookie, $noHeaderContent, $noHeaderHeaders] = finishSessionWorker($noHeaderRun);
verifySession($noHeaderCode === 200 && $noHeaderCookie === null && $noHeaderContent === null,
    'headerless request completes successfully after token refresh');
verifySession(is_array($noHeaderHeaders) && !array_key_exists('__token__', $noHeaderHeaders),
    'headerless response does not add token header');
simulateSession($root, $noHeaderId, static function ($session) use ($noHeaderToken) {
    verifySession($session->get('__token__') === $noHeaderToken && $session->get('late_write') === true,
        'headerless request keeps refreshed token and suspended write');
});

