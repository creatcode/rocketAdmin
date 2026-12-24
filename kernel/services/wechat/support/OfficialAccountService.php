<?php

declare(strict_types=1);

namespace kernel\services\wechat\support;

use Closure;
use stdClass;
use EasyWeChat\Kernel\Messages;
use EasyWeChat\OfficialAccount\Application;
use think\Response;

/**
 * 公众号服务
 */
class OfficialAccountService
{
    protected Application $app;

    protected ?Closure $messageHandler = null;

    protected ?Closure $eventHandler = null;

    protected bool $serverRegistered = false;

    protected string $name;

    public function __construct(string $name = 'default')
    {
        $this->name = $name;
        $this->app = new Application(WechatConfig::officialAccount($name));
    }

    /**
     * 获取 EasyWeChat 公众号应用实例
     *
     * @return Application
     */
    public function app(): Application
    {
        return $this->app;
    }

    /**
     * 设置普通消息处理器
     *
     * @param callable $handler 处理器
     * @return $this
     */
    public function onMessage(callable $handler): self
    {
        $this->messageHandler = Closure::fromCallable($handler);

        return $this;
    }

    /**
     * 设置事件消息处理器
     *
     * @param callable $handler 处理器
     * @return $this
     */
    public function onEvent(callable $handler): self
    {
        $this->eventHandler = Closure::fromCallable($handler);

        return $this;
    }

    /**
     * 处理公众号服务器推送
     *
     * @return Response
     */
    public function serve(): Response
    {
        $server = $this->app->server;

        if (!$this->serverRegistered) {
            $server->push(function ($message) {
                $reply = $this->dispatch((object)$message);
                if (!is_array($reply)) {
                    return $reply;
                }
                switch ($reply['MsgType'] ?? '') {
                    case 'text':
                        return new Messages\Text($reply['Content']);
                    case 'image':
                        return new Messages\Image($reply['Image']['MediaId']);
                    case 'voice':
                        return new Messages\Voice($reply['Voice']['MediaId']);
                    case 'video':
                        $video = $reply['Video'];
                        return new Messages\Video($video['MediaId'], [
                            'title' => $video['Title'] ?? '',
                            'description' => $video['Description'] ?? '',
                            'thumb_media_id' => $video['ThumbMediaId'] ?? '',
                        ]);
                    case 'news':
                        return new Messages\News(array_map(static function ($item) {
                            return new Messages\NewsItem([
                                'title' => $item['Title'], 'description' => $item['Description'],
                                'url' => $item['Url'], 'image' => $item['PicUrl'],
                            ]);
                        }, $reply['Articles']));
                    default:
                        throw new \InvalidArgumentException('不支持的微信回复消息类型');
                }
            });
            $this->serverRegistered = true;
        }

        return WechatResponse::toThink($server->serve());
    }

    /**
     * 创建自定义菜单
     *
     * @param array<int, array<string, mixed>> $buttons 菜单按钮
     * @return array<string, mixed>
     */
    public function createMenu(array $buttons): array
    {
        return $this->app->menu->create($buttons);
    }

    /**
     * 获取自定义菜单
     *
     * @return array<string, mixed>
     */
    public function getMenu(): array
    {
        return $this->app->menu->list();
    }

    /**
     * 删除自定义菜单
     *
     * @return array<string, mixed>
     */
    public function deleteMenu(): array
    {
        return $this->app->menu->delete();
    }

    /**
     * 获取用户基本信息
     *
     * @param string $openid 用户 openid
     * @param string $lang 返回语言
     * @return array<string, mixed>
     */
    public function getUser(string $openid, string $lang = 'zh_CN'): array
    {
        return $this->app->user->get($openid, $lang);
    }

    /**
     * 获取用户列表
     *
     * @param string|null $nextOpenid 下一个 openid
     * @return array<string, mixed>
     */
    public function getUsers(?string $nextOpenid = null): array
    {
        return $this->app->user->list($nextOpenid);
    }

    /**
     * 发送模板消息
     *
     * @param array<string, mixed> $message 模板消息内容
     * @return array<string, mixed>
     */
    public function sendTemplateMessage(array $message): array
    {
        return $this->app->template_message->send($message);
    }

    /**
     * 获取网页授权对象
     *
     * 服务入口返回兼容旧调用 user()/getOriginal() 的包装器；直接使用 app()->oauth 仍为原生 Provider。
     *
     * @return OAuthCompatibilityProvider
     */
    public function oauth()
    {
        return new OAuthCompatibilityProvider($this->app->oauth);
    }

    /**
     * 获取带 access_token 的 HTTP 客户端
     *
     * @return mixed
     */
    public function client(): \EasyWeChat\Kernel\BaseClient
    {
        return new \EasyWeChat\Kernel\BaseClient($this->app);
    }

    /**
     * 分发公众号消息
     *
     * @param stdClass $message 微信消息
     * @return array<string, mixed>|string
     */
    protected function dispatch(stdClass $message)
    {
        if ($message->MsgType === 'event') {
            return $this->handleEvent($message);
        }

        return $this->handleMessage($message);
    }

    /**
     * 处理普通消息
     *
     * @param stdClass $message 微信消息
     * @return array<string, mixed>|string
     */
    protected function handleMessage(stdClass $message)
    {
        if ($this->messageHandler !== null) {
            return ($this->messageHandler)($message);
        }

        $replies = [
            'text' => '收到文字消息', 'image' => '收到图片消息', 'voice' => '收到语音消息',
            'video' => '收到视频消息', 'location' => '收到坐标消息', 'link' => '收到链接消息',
        ];
        return isset($replies[$message->MsgType]) ? WechatMessage::text($replies[$message->MsgType]) : '';
    }

    /**
     * 处理事件消息
     *
     * @param stdClass $message 微信消息
     * @return array<string, mixed>|string
     */
    protected function handleEvent(stdClass $message)
    {
        if ($this->eventHandler !== null) {
            return ($this->eventHandler)($message);
        }

        $replies = ['subscribe' => '欢迎关注', 'scan' => '欢迎回来'];
        $event = strtolower((string)$message->Event);
        return isset($replies[$event]) ? WechatMessage::text($replies[$event]) : '';
    }
}

/**
 * 公众号 OAuth 兼容包装器，补齐旧版 user()/getCode() 调用且不改 vendor。
 */
class OAuthCompatibilityProvider implements \Overtrue\Socialite\Contracts\ProviderInterface
{
    /** @var \Overtrue\Socialite\Contracts\ProviderInterface */
    protected $provider;

    protected array $parameters = [];

    /** 保存被包装的 Socialite Provider。 */
    public function __construct(\Overtrue\Socialite\Contracts\ProviderInterface $provider)
    {
        $this->provider = $provider;
    }

    /** 兼容旧调用 user($token)，无 token 时从参数或请求读取 code。 */
    public function user($token = null): \Overtrue\Socialite\User
    {
        if (!empty($token)) {
            if (is_object($token) && method_exists($token, 'getToken')) {
                $token = $token->getToken();
            }

            return $this->wrapUser($this->provider->userFromToken((string) $token));
        }

        return $this->wrapUser($this->provider->userFromCode($this->getCode()));
    }

    /** 从 with() 参数或当前请求读取 OAuth 回调 code。 */
    protected function getCode(): string
    {
        $code = $this->parameters['code'] ?? null;

        if (empty($code) && isset($_GET['code'])) {
            $code = $_GET['code'];
        }

        if (empty($code) && isset($_REQUEST['code'])) {
            $code = $_REQUEST['code'];
        }

        if (empty($code)) {
            throw new \Overtrue\Socialite\Exceptions\InvalidArgumentException('Code is required.');
        }

        return (string) $code;
    }

    /** 为新 API 返回的用户对象补齐 getOriginal() 兼容方法。 */
    protected function wrapUser(\Overtrue\Socialite\User $user): \Overtrue\Socialite\User
    {
        if ($user instanceof OAuthCompatibilityUser || method_exists($user, 'getOriginal')) {
            return $user;
        }

        try {
            $provider = $user->getProvider() ?: $this->provider;
        } catch (\Throwable $e) {
            $provider = $this->provider;
        }

        return new OAuthCompatibilityUser($user->getAttributes(), $provider);
    }

    /** 兼容新 API：按授权码获取用户。 */
    public function userFromCode(string $code): \Overtrue\Socialite\User
    {
        return $this->wrapUser($this->provider->userFromCode($code));
    }

    /** 兼容新 API：按访问令牌获取用户。 */
    public function userFromToken(string $token): \Overtrue\Socialite\User
    {
        return $this->wrapUser($this->provider->userFromToken($token));
    }

    /** 代理授权跳转地址生成。 */
    public function redirect(?string $redirectUrl = null): string
    {
        return $this->provider->redirect($redirectUrl);
    }

    /** 代理授权码换取 token 的请求。 */
    public function tokenFromCode(string $code): array
    {
        return $this->provider->tokenFromCode($code);
    }

    /** 代理默认参数并保持链式调用。 */
    public function with(array $parameters): \Overtrue\Socialite\Contracts\ProviderInterface
    {
        $this->parameters = $parameters;
        $this->provider->with($parameters);

        return $this;
    }

    /** 代理回调地址设置并保持链式调用。 */
    public function withRedirectUrl(string $redirectUrl): \Overtrue\Socialite\Contracts\ProviderInterface
    {
        $this->provider->withRedirectUrl($redirectUrl);

        return $this;
    }

    /** 代理 state 设置并保持链式调用。 */
    public function withState(string $state): \Overtrue\Socialite\Contracts\ProviderInterface
    {
        $this->provider->withState($state);

        return $this;
    }

    /** 代理授权范围设置并保持链式调用。 */
    public function scopes(array $scopes): \Overtrue\Socialite\Contracts\ProviderInterface
    {
        $this->provider->scopes($scopes);

        return $this;
    }

    /** 代理 scope 分隔符设置并保持链式调用。 */
    public function withScopeSeparator(string $scopeSeparator): \Overtrue\Socialite\Contracts\ProviderInterface
    {
        $this->provider->withScopeSeparator($scopeSeparator);

        return $this;
    }

    /** 代理 Guzzle 配置设置并保持链式调用。 */
    public function setGuzzleOptions(array $config = []): \Overtrue\Socialite\Contracts\ProviderInterface
    {
        $this->provider->setGuzzleOptions($config);

        return $this;
    }

    /** 代理读取 Socialite 配置。 */
    public function getConfig(): \Overtrue\Socialite\Config
    {
        return $this->provider->getConfig();
    }

    /** 代理获取 HTTP 客户端。 */
    public function getHttpClient(): \GuzzleHttp\Client
    {
        return $this->provider->getHttpClient();
    }

    /** 代理读取客户端 ID。 */
    public function getClientId(): ?string
    {
        return $this->provider->getClientId();
    }

    /** 代理读取客户端密钥。 */
    public function getClientSecret(): ?string
    {
        return $this->provider->getClientSecret();
    }

    /** 代理读取 Guzzle 配置。 */
    public function getGuzzleOptions(): array
    {
        return $this->provider->getGuzzleOptions();
    }

    /** 代理刷新令牌调用。 */
    public function refreshToken(string $refreshToken)
    {
        return $this->provider->refreshToken($refreshToken);
    }

    /** 兜底代理 Provider 其余方法，链式返回包装器。 */
    public function __call(string $name, array $arguments)
    {
        $result = $this->provider->$name(...$arguments);

        return $result === $this->provider ? $this : $result;
    }
}

/**
 * 兼容 Socialite 旧调用的用户对象，保留原有 User 类型和 toArray() 语义。
 */
class OAuthCompatibilityUser extends \Overtrue\Socialite\User
{
    /** 兼容旧调用 getOriginal()，等价于 getRaw()。 */
    public function getOriginal(): array
    {
        return $this->getRaw();
    }
}
