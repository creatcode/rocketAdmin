<?php

namespace app\common\middleware;

use Closure;
use RuntimeException;
use think\Response;
use think\response\View;

/**
 * 同一文件会话的读改写在同一把锁内完成，避免旧请求恢复已撤销的身份。
 */
class SessionInit extends \think\middleware\SessionInit
{
    /** 当前请求持有的文件会话锁句柄 */
    private $lock;
    /** 核心会话目录 */
    private $sessionDir = '';
    /** 当前会话初始 ID，用于定位续期轮换链 */
    private $initialId = '';
    /** 当前会话文件路径，用于检测并发请求是否改写会话 */
    private $sessionFile = '';
    /** 续期轮换标记路径 */
    private $renewalFile = '';
    /** 锁释放期间会话被撤销、身份变更或状态无法确认，旧响应不得写回或下发旧 ID */
    private $stale = false;
    /** 锁释放期间会话由同身份持久 Cookie 续期轮换 */
    private $renewed = false;

    /** 串行处理共享会话，先渲染模板中的令牌，再保存并发送新会话 ID。 */
    public function handle($request, Closure $next): Response
    {
        $session = $this->session;
        $request->withMiddleware([self::class => $this]);
        if ($session->getConfig('type', 'file') !== 'file') {
            return parent::handle($request, $next);
        }

        $name = $session->getName();
        $cookie = $request->cookie($name);
        $param = $session->getConfig('var_session_id');
        $id = $param ? $request->request($param) ?: $cookie : $cookie;
        $session->setId(is_string($id) ? $id : null);
        $initial = $session->getId();
        $this->initialId = $initial;
        $path = rtrim($session->getConfig('path'), '/\\');
        $this->sessionDir = $path;
        // 分桶锁放在驱动垃圾回收目录外，避免持锁期间锁文件被删除。
        $directory = $path . '-locks';
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('无法创建会话锁目录');
        }
        // Windows 文件系统中大小写不同的 ID 可能指向同一个会话文件。
        $key = $this->sessionKey($initial);
        $this->sessionFile = $this->sessionFilePath($initial);
        $this->renewalFile = $path . '/renewed_' . $key;
        $this->lock = $this->openLock($directory, $key);
        try {
            $queued = false;
            if (!flock($this->lock, LOCK_EX | LOCK_NB, $blocked)) {
                // 只允许在旧会话仍有效时已经排队的请求跟随正常续期。
                $queued = $blocked && $cookie === $initial && !$this->retiredActive($initial);
                if (!$blocked || !flock($this->lock, LOCK_EX)) {
                    throw new RuntimeException('无法获取会话锁');
                }
            }
            $retired = $path . '/retired_' . $key;
            if ($this->retiredActive($initial)) {
                $target = $queued ? $this->followRenewals($initial) : null;
                if ($target === null) {
                    return $this->restartResponse($request, $retired);
                }
                // 切换锁之前尚未执行控制器，避免同时持有两把分桶锁。
                $key = $this->sessionKey($target);
                $nextLock = $this->openLock($directory, $key);
                fclose($this->lock);
                $this->lock = $nextLock;
                if (!flock($this->lock, LOCK_EX)) {
                    throw new RuntimeException('无法获取续期会话锁');
                }
                $this->sessionFile = $this->sessionFilePath($target);
                if ($this->retiredActive($target) || $this->readSessionFile() === null) {
                    return Response::create('会话已更新，请刷新页面', 'html', 409);
                }
                $session->setId($target);
                // 由完成续期的响应下发 Cookie，排队请求不能再次下发。
                $this->initialId = $target;
                $initial = $target;
                $cookie = $target;
                $this->renewalFile = $path . '/renewed_' . $key;
                $retired = $path . '/retired_' . $key;
            }
            if ($request->post('__session_restart', null, null) !== null) {
                return Response::create('会话已更新，请刷新页面', 'html', 409);
            }
            $session->init();
            $identities = [$session->get('admin'), $session->get('tenant')];
            $lifetime = $this->cookieLifetime();
            $issued = (int)$session->get('__cookie_issued_at', 0);
            $request->withSession($session);
            $response = $next($request);
            if ($this->stale) {
                return $this->staleResponse($request, $retired);
            }
            $response->setSession($session);
            if ($response instanceof View) {
                $response->getContent();
            }
            if ($this->renewed) {
                // 续期轮换已由并发请求完成并发送新 Cookie，旧请求只返回操作结果。
                return $response;
            }
            // 持久 Cookie 在半个有效期后随新 ID 续期，不重新下发并发请求持有的旧 ID。
            $renew = false;
            if ($lifetime > 0 && $cookie === $initial && $initial === $session->getId()
                && (!$issued || time() - $issued >= max(1, intdiv($lifetime, 2)))) {
                // 登录、退出或代入改变身份时不提供可跟随的续期标记。
                $renew = $identities === [$session->get('admin'), $session->get('tenant')];
                $session->regenerate(true);
            }
            $current = $session->getId();
            if ($initial !== $current) {
                if (file_put_contents($retired, bin2hex(random_bytes(32)), LOCK_EX) === false) {
                    throw new RuntimeException('无法记录会话轮换');
                }
                if ($renew && file_put_contents($this->renewalFile, $current, LOCK_EX) === false) {
                    throw new RuntimeException('无法记录会话续期');
                }
            }
            if ($lifetime > 0 && $cookie !== $current) {
                $session->set('__cookie_issued_at', time());
            }
            $this->saveSession();
            // 普通响应不得重复发送旧 ID，否则网络延迟会使浏览器回退。
            if ($cookie !== $current) {
                $this->app->cookie->set($name, $current, $lifetime);
            }
            return $response;
        } finally {
            fclose($this->lock);
            $this->lock = null;
        }
    }

    /** 打开指定会话所属的分桶锁。 */
    private function openLock(string $directory, string $key)
    {
        $lock = fopen($directory . '/' . substr($key, 0, 3) . '.lock', 'c');
        if (!$lock) {
            throw new RuntimeException('无法打开会话锁');
        }
        return $lock;
    }

    /** 将当前内存会话持久化到磁盘，不消费闪存，失败时禁止旧请求写回。 */
    public function persistSession(): void
    {
        if (!$this->lock) {
            return;
        }
        try {
            $this->writeSessionStore();
        } catch (\Throwable $e) {
            $this->stale = true;
            throw $e;
        }
    }

    /** 释放当前请求的文件会话锁执行耗时操作，结束后重新持锁并核对会话变化。 */
    public function suspendLock(Closure $callback)
    {
        if (!$this->lock || $this->stale) {
            return $callback();
        }
        try {
            $snapshot = $this->readSessionFile();
        } catch (\Throwable $e) {
            $this->stale = true;
            throw $e;
        }
        $snapshotData = $this->session->all();
        if (!flock($this->lock, LOCK_UN)) {
            $this->stale = true;
            throw new RuntimeException('无法释放会话锁');
        }
        try {
            return $callback();
        } finally {
            try {
                if (!flock($this->lock, LOCK_EX)) {
                    throw new RuntimeException('无法重新获取会话锁');
                }
                $this->reconcileSession($snapshot, $snapshotData);
            } catch (\Throwable $e) {
                $this->stale = true;
                throw $e;
            }
        }
    }

    /** 核对锁释放期间的会话变化，区分正常闪存/续期与撤销或身份失效。 */
    private function reconcileSession($snapshot, array $snapshotData): void
    {
        if ($this->retiredActive($this->initialId)) {
            $target = $this->followRenewals($this->initialId);
            $data = $target !== null ? $this->readSessionData($target) : null;
            if ($target === null || $data === null || $this->retiredActive($target)
                || $this->normalizeSessionData($data) !== $this->normalizeSessionData($snapshotData)) {
                $this->stale = true;
                return;
            }
            $this->renewed = true;
            $this->syncTokenHeader($snapshotData, $data);
            return;
        }
        if ($this->readSessionFile() === $snapshot) {
            return;
        }
        $current = $this->readSessionData($this->initialId);
        if ($current === null || $this->normalizeSessionData($current) !== $this->normalizeSessionData($snapshotData)) {
            $this->stale = true;
            return;
        }
        // 仅闪存或续期时间戳等正常变化，采用磁盘上的最新数据避免写回旧闪存。
        $this->session->setData($current);
        // 当前请求早于并发写入，不能在结束保存时消费后来创建的闪存。
        if (!empty($current['__flash__']['__current__'])) {
            $this->session->reflash();
        }
        $this->syncTokenHeader($snapshotData, $current);
    }

    /** 同步已下发的默认表单令牌响应头到最新会话，令牌缺失时移除旧头。 */
    private function syncTokenHeader(array $snapshotData, array $latestData): void
    {
        $previous = $snapshotData['__token__'] ?? null;
        if (!is_string($previous) || $previous === '' || headers_sent()) {
            return;
        }
        $header = $this->responseTokenHeader();
        if ($header === null || !hash_equals($previous, $header)) {
            return;
        }
        $latest = $latestData['__token__'] ?? null;
        if (is_string($latest) && $latest !== '') {
            if (!hash_equals($previous, $latest)) {
                header('__token__:' . $latest, true);
            }
            return;
        }
        header_remove('__token__');
    }

    /** 读取当前响应已设置的默认表单令牌头值，未设置时返回 null。 */
    private function responseTokenHeader()
    {
        foreach (headers_list() as $header) {
            $parts = explode(':', (string)$header, 2);
            if (count($parts) === 2 && strcasecmp(trim($parts[0]), '__token__') === 0) {
                return trim($parts[1]);
            }
        }
        return null;
    }

    /** 忽略闪存、已知表单令牌和 Cookie 续期时间戳后比较会话身份及业务数据。 */
    private function normalizeSessionData(array $data): array
    {
        unset($data['__cookie_issued_at'], $data['__token__']);
        // 只排除已知表单令牌，退出身份标记及其他业务键仍须完全一致。
        foreach ([
            '__token_command_index__', '__token_config_delete__', '__token_general_attachment_index__',
            '__token_general_tenant_attachment_index__', '__token_tenant_category_index__',
            '__token_tenant_command_index__', '__token_tenant_config_group_index__',
            '__token_tenant_config_index__', '__token_tenant_grant_index__',
            '__token_tenant_package_index__', '__token_tenant_rule_index__',
            '__token_tenant_shop_directlogin__', '__token_tenant_shop_index__',
        ] as $key) {
            unset($data[$key]);
            if (in_array($key, ['__token_general_attachment_index__', '__token_general_tenant_attachment_index__',
                '__token_tenant_category_index__', '__token_tenant_rule_index__',
                '__token_tenant_grant_index__', '__token_tenant_package_index__'], true)) {
                unset($data[$key . '_pages']);
            }
        }
        $cacheToken = $data['wipecache_token_name'] ?? null;
        if (is_string($cacheToken) && preg_match('/^__token_wipecache_[a-f0-9]{32}__$/D', $cacheToken)) {
            unset($data[$cacheToken], $data['wipecache_token_name']);
        }
        $flash = $data['__flash__'] ?? [];
        unset($data['__flash__']);
        if (is_array($flash)) {
            foreach (['__current__', '__next__'] as $part) {
                $keys = $flash[$part] ?? [];
                foreach (is_array($keys) ? $keys : [] as $key) {
                    if (is_string($key) && $key !== '') {
                        \think\helper\Arr::forget($data, $key);
                    }
                }
            }
        }
        return $data;
    }

    /** 沿持久 Cookie 续期轮换标记查找当前有效会话 ID，缺少标记时返回 null。 */
    private function followRenewals(string $id)
    {
        $expire = (int)$this->session->getConfig('expire');
        $seen = [];
        $result = null;
        for ($hop = 0; $hop < 8; $hop++) {
            if (isset($seen[$id])) {
                return null;
            }
            $seen[$id] = true;
            $marker = $this->sessionDir . '/renewed_' . $this->sessionKey($id);
            clearstatcache(true, $marker);
            if (!is_file($marker)) {
                return $result;
            }
            if ((int)filemtime($marker) < time() - $expire) {
                return null;
            }
            $next = trim((string)file_get_contents($marker));
            if (!preg_match('/^[a-zA-Z0-9]{32}$/D', $next)) {
                return null;
            }
            $result = $id = $next;
        }
        return null;
    }

    /** 判断指定会话 ID 是否处于有效轮换标记保护期。 */
    private function retiredActive(string $id): bool
    {
        $file = $this->sessionDir . '/retired_' . $this->sessionKey($id);
        clearstatcache(true, $file);
        return is_file($file) && filemtime($file) >= time() - $this->session->getConfig('expire');
    }

    /** 计算会话 ID 对应的锁与轮换标记键。 */
    private function sessionKey(string $id): string
    {
        return hash('sha256', PHP_OS_FAMILY === 'Windows' ? strtolower($id) : $id);
    }

    /** 按框架文件驱动规则定位指定 ID 的会话文件。 */
    private function sessionFilePath(string $id): string
    {
        $prefix = (string)$this->session->getConfig('prefix', '');
        $path = rtrim($this->session->getConfig('path'), '/\\');
        return $path . ($prefix !== '' ? DIRECTORY_SEPARATOR . $prefix : '') . DIRECTORY_SEPARATOR . 'sess_' . $id;
    }

    /** 读取磁盘上的原始会话内容，用于判断锁释放期间会话是否被改写。 */
    protected function readSessionFile()
    {
        clearstatcache(true, $this->sessionFile);
        if (!is_file($this->sessionFile)) {
            return null;
        }
        $content = file_get_contents($this->sessionFile);
        if ($content === false) {
            throw new RuntimeException('无法读取会话文件');
        }
        return $content;
    }

    /** 读取指定 ID 会话文件并解析为数据数组，文件缺失时返回 null。 */
    private function readSessionData(string $id)
    {
        $file = $this->sessionFilePath($id);
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return null;
        }
        $store = $this->sessionStore();
        $handler = $this->storeHandler($store);
        $content = $handler->read($id);
        if ($content === false) {
            throw new RuntimeException('无法读取会话文件');
        }
        if ($content === '') {
            return [];
        }
        $method = new \ReflectionMethod(get_class($store), 'unserialize');
        $method->setAccessible(true);
        return (array)$method->invoke($store, $content);
    }

    /** 取得框架会话驱动实例。 */
    private function sessionStore()
    {
        $method = new \ReflectionMethod(get_class($this->session), 'driver');
        $method->setAccessible(true);
        return $method->invoke($this->session);
    }

    /** 读取会话存储的底层处理器。 */
    private function storeHandler($store)
    {
        $property = new \ReflectionProperty(get_class($store), 'handler');
        $property->setAccessible(true);
        return $property->getValue($store);
    }

    /** 校验写入会话存储并回读确认，失败时抛出异常。 */
    protected function writeSessionStore(): void
    {
        $store = $this->sessionStore();
        $handler = $this->storeHandler($store);
        $id = $this->session->getId();
        $data = $this->session->all();
        if (empty($data)) {
            if (!$handler->delete($id)) {
                clearstatcache(true, $this->sessionFilePath($id));
                if (is_file($this->sessionFilePath($id))) {
                    throw new RuntimeException('无法保存会话数据');
                }
            }
            return;
        }
        $method = new \ReflectionMethod(get_class($store), 'serialize');
        $method->setAccessible(true);
        $content = (string)$method->invoke($store, $data);
        if (!$handler->write($id, $content) || $handler->read($id) !== $content) {
            throw new RuntimeException('无法保存会话数据');
        }
    }

    /** 清除本请求闪存并校验保存会话，替代不检查写结果的 Store::save。 */
    private function saveSession(): void
    {
        $this->session->clearFlashData();
        $this->writeSessionStore();
    }

    /** 并发请求已撤销、轮换或无法确认会话状态时拒绝旧响应，不保存也不下发旧 ID。 */
    private function staleResponse($request, string $retired): Response
    {
        if (function_exists('header_remove') && !headers_sent()) {
            header_remove('__token__');
        }
        clearstatcache(true, $retired);
        if (is_file($retired) && filemtime($retired) >= time() - $this->session->getConfig('expire')) {
            return $this->restartResponse($request, $retired);
        }
        return Response::create('会话已更新，请刷新页面', 'html', 409);
    }

    /** 沿用当前版本的 Cookie 有效期配置。 */
    private function cookieLifetime(): int
    {
        return (int)$this->app->config->get('cookie.expire', 0);
    }

    /** 仅允许持有过期 Cookie 的浏览器主动创建空会话，不重放原请求。 */
    private function restartResponse($request, string $retired): Response
    {
        $nonce = file_get_contents($retired);
        $token = $request->post('__session_restart', null, null);
        $headers = ['Cache-Control' => 'no-store', 'X-Frame-Options' => 'SAMEORIGIN'];
        if (!is_string($nonce) || !preg_match('/^[a-f0-9]{64}$/D', $nonce)) {
            throw new RuntimeException('无法读取会话轮换标记');
        }
        if ($request->method(true) === 'POST' && $request->isPost() && is_string($token)
            && hash_equals($nonce, $token)) {
            if (file_put_contents($retired, bin2hex(random_bytes(32)), LOCK_EX) === false) {
                throw new RuntimeException('无法更新会话轮换标记');
            }
            $this->session->setId();
            // 恢复页不能借用同浏览器其他租户保留的登录凭据。
            $this->session->set(\app\tenant\library\AdminAuth::AUTOLOGIN_BLOCKED_SESSION_KEY, true);
            $this->session->set('__cookie_issued_at', time());
            $this->saveSession();
            $this->app->cookie->set($this->session->getName(), $this->session->getId(), $this->cookieLifetime());
            // 只清除当前应用会自动采用的凭据，保留其他应用的保持登录设置。
            $application = $this->app->http->getName();
            if ($application === 'admin') {
                $this->app->cookie->delete('keeplogin');
            } elseif ($application === 'index') {
                $this->app->cookie->delete('token');
                $this->app->cookie->delete('uid');
            }
            $login = $application === 'index' ? 'user/login' : 'index/login';
            $headers['Location'] = $this->app->route->buildUrl($login)->suffix(false)->build();
            return Response::create('', 'html', 303)->header($headers);
        }
        $html = '<meta charset="utf-8"><p>会话已更新，请刷新页面。若仍无法访问，请重新登录。</p>'
            . '<form method="post"><input type="hidden" name="__session_restart" value="' . $nonce . '">'
            . '<button type="submit">重新登录</button></form>';
        return Response::create($html, 'html', 409)->header($headers);
    }

    /** 文件会话已在响应前保存，重复保存会提前消费闪存数据。 */
    public function end(Response $response): void
    {
        if ($this->session->getConfig('type', 'file') !== 'file') {
            parent::end($response);
        }
    }
}
