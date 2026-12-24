<?php

declare(strict_types=1);

namespace kernel\services\wechat\support;

use Closure;
use think\Response;

/**
 * 微信支付服务
 */
class WechatPayService
{
    protected WechatPayV3 $app;

    protected array $config;

    protected ?Closure $paidHandler = null;

    protected ?Closure $refundedHandler = null;

    protected string $name;

    public function __construct(string $name = 'default')
    {
        $this->name = $name;
        $this->config = WechatConfig::pay($name);
        $this->app = new WechatPayV3($this->config);
    }

    /** 校验微信支付路径中的单段业务标识，拒绝路径注入。 */
    private function pathSegment(string $value): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/D', $value)) {
            throw new \InvalidArgumentException('微信支付请求参数无效');
        }
        return $value;
    }

    /** 校验商户与路径后发送 V3 请求。 */
    private function request(string $method, string $path, array $data = []): array
    {
        if (!ctype_digit($this->merchantId()) || !preg_match('~^/v3/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+$~D', $path)) {
            throw new \InvalidArgumentException('微信支付商户或请求路径无效');
        }
        return $this->client()->request($method, $path, $data);
    }

    /**
     * 获取微信支付 V3 客户端；锁定依赖 EasyWeChat 5 无 Pay\Application，返回兼容子集适配器
     *
     * @return WechatPayV3
     */
    public function app(): WechatPayV3
    {
        return $this->app;
    }

    /**
     * 获取支付 HTTP 客户端
     *
     * @return mixed
     */
    public function client()
    {
        return $this->app->getClient();
    }

    /**
     * JSAPI 下单，公众号和小程序支付都可以使用
     *
     * @param array<string, mixed> $order 订单参数
     * @return array<string, mixed>
     */
    public function createJsapiOrder(array $order): array
    {
        return $this->request('POST', '/v3/pay/transactions/jsapi', $this->withNotifyUrl($order));
    }

    /**
     * 小程序下单并返回前端调起支付参数
     *
     * @param array<string, mixed> $order 订单参数
     * @return array<string, mixed>
     */
    public function createMiniAppOrder(array $order): array
    {
        $order['appid'] ??= $this->miniAppId();
        $result = $this->createJsapiOrder($order);
        $prepayId = (string) ($result['prepay_id'] ?? '');

        if ($prepayId === '') {
            throw new \RuntimeException('小程序下单未返回预支付标识');
        }
        return $this->buildMiniAppConfig($prepayId, $order['appid']);
    }

    /**
     * Native 扫码支付下单
     *
     * @param array<string, mixed> $order 订单参数
     * @return array<string, mixed>
     */
    public function createNativeOrder(array $order): array
    {
        return $this->request('POST', '/v3/pay/transactions/native', $this->withNotifyUrl($order));
    }

    /**
     * H5 支付下单
     *
     * @param array<string, mixed> $order 订单参数
     * @return array<string, mixed>
     */
    public function createH5Order(array $order): array
    {
        return $this->request('POST', '/v3/pay/transactions/h5', $this->withNotifyUrl($order));
    }

    /**
     * App 支付下单
     *
     * @param array<string, mixed> $order 订单参数
     * @return array<string, mixed>
     */
    public function createAppOrder(array $order): array
    {
        return $this->request('POST', '/v3/pay/transactions/app', $this->withNotifyUrl($order));
    }

    /**
     * 根据商户订单号查询订单
     *
     * @param string $outTradeNo 商户订单号
     * @return array<string, mixed>
     */
    public function queryOrderByOutTradeNo(string $outTradeNo): array
    {
        return $this->request('GET', '/v3/pay/transactions/out-trade-no/' . $this->pathSegment($outTradeNo), [
            'mchid' => $this->merchantId(),
        ]);
    }

    /**
     * 根据微信支付订单号查询订单
     *
     * @param string $transactionId 微信支付订单号
     * @return array<string, mixed>
     */
    public function queryOrderByTransactionId(string $transactionId): array
    {
        return $this->request('GET', '/v3/pay/transactions/id/' . $this->pathSegment($transactionId), [
            'mchid' => $this->merchantId(),
        ]);
    }

    /**
     * 关闭订单
     *
     * @param string $outTradeNo 商户订单号
     * @return array<string, mixed>
     */
    public function closeOrder(string $outTradeNo): array
    {
        return $this->request('POST', '/v3/pay/transactions/out-trade-no/' . $this->pathSegment($outTradeNo) . '/close', [
            'mchid' => $this->merchantId(),
        ]);
    }

    /**
     * 申请退款
     *
     * @param array<string, mixed> $refund 退款参数
     * @return array<string, mixed>
     */
    public function refund(array $refund): array
    {
        if (!isset($refund['notify_url']) && !empty($this->config['refund_notify_url'])) {
            $refund['notify_url'] = $this->config['refund_notify_url'];
        }

        return $this->request('POST', '/v3/refund/domestic/refunds', $refund);
    }

    /**
     * 根据商户退款单号查询退款
     *
     * @param string $outRefundNo 商户退款单号
     * @return array<string, mixed>
     */
    public function queryRefund(string $outRefundNo): array
    {
        return $this->request('GET', '/v3/refund/domestic/refunds/' . $this->pathSegment($outRefundNo));
    }

    /**
     * 构建公众号 JSAPI 支付参数
     *
     * @param string $prepayId 预支付交易会话 ID
     * @param string|null $appId 公众号 appid
     * @return array<string, mixed>
     */
    public function buildBridgeConfig(string $prepayId, ?string $appId = null): array
    {
        $appId = $appId ?: $this->appId();
        if ($prepayId === '' || $appId === '') {
            throw new \InvalidArgumentException('缺少应用或预支付标识');
        }
        $time = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $package = 'prepay_id=' . $prepayId;
        return [
            'appId' => $appId, 'timeStamp' => $time, 'nonceStr' => $nonce,
            'package' => $package, 'signType' => 'RSA',
            'paySign' => $this->app->sign("$appId\n$time\n$nonce\n$package\n"),
        ];
    }

    /**
     * 构建公众号 JSSDK 支付参数
     *
     * @param string $prepayId 预支付交易会话 ID
     * @param string|null $appId 公众号 appid
     * @return array<string, mixed>
     */
    public function buildSdkConfig(string $prepayId, ?string $appId = null): array
    {
        $params = $this->buildBridgeConfig($prepayId, $appId);
        $params['timestamp'] = $params['timeStamp'];
        unset($params['timeStamp']);
        return $params;
    }

    /**
     * 构建小程序支付参数
     *
     * @param string $prepayId 预支付交易会话 ID
     * @param string|null $appId 小程序 appid
     * @return array<string, mixed>
     */
    public function buildMiniAppConfig(string $prepayId, ?string $appId = null): array
    {
        return $this->buildBridgeConfig($prepayId, $appId ?: $this->miniAppId());
    }

    /**
     * 设置支付成功回调处理器
     *
     * @param callable $handler 处理器
     * @return $this
     */
    public function onPaid(callable $handler): self
    {
        $this->paidHandler = Closure::fromCallable($handler);

        return $this;
    }

    /**
     * 设置退款回调处理器
     *
     * @param callable $handler 处理器
     * @return $this
     */
    public function onRefunded(callable $handler): self
    {
        $this->refundedHandler = Closure::fromCallable($handler);

        return $this;
    }

    /**
     * 处理微信支付回调
     *
     * @return Response
     */
    public function serve(): Response
    {
        return $this->handleNotification(\GuzzleHttp\Psr7\ServerRequest::fromGlobals());
    }

    /** 验证并处理当前请求，允许独立测试原始签名报文。 */
    protected function handleNotification(\Psr\Http\Message\ServerRequestInterface $request): Response
    {
        [$event, $message] = $this->app->notification($request);
        if ($this->merchantId() === '' || (string) $message->mchid !== $this->merchantId()) {
            throw new \RuntimeException('微信支付商户不匹配');
        }
        $handler = null;
        if ($event === 'TRANSACTION.SUCCESS' && $message->trade_state === 'SUCCESS') {
            $handler = $this->paidHandler;
        } elseif (in_array($event, ['REFUND.SUCCESS', 'REFUND.ABNORMAL', 'REFUND.CLOSED'], true)) {
            $handler = $this->refundedHandler;
        }
        if (!$handler) {
            throw new \RuntimeException('未注册对应的微信支付通知处理器');
        }
        // 业务回调负责按交易或退款标识幂等落库，失败时不得确认成功。
        $result = $handler($message);
        if ($result instanceof \Psr\Http\Message\ResponseInterface) {
            return WechatResponse::toThink($result);
        }
        if ($result instanceof Response) {
            return $result;
        }
        if ($result === false) {
            throw new \RuntimeException('微信支付通知处理失败');
        }
        return response('', 204);
    }

    /**
     * 补齐默认支付回调地址
     *
     * @param array<string, mixed> $order 订单参数
     * @return array<string, mixed>
     */
    protected function withNotifyUrl(array $order): array
    {
        $order['mchid'] ??= $this->merchantId();
        $order['appid'] ??= $this->appId();
        if (!isset($order['notify_url']) && !empty($this->config['notify_url'])) {
            $order['notify_url'] = $this->config['notify_url'];
        }

        if ((string) $order['mchid'] !== $this->merchantId() || empty($order['appid']) || empty($order['notify_url'])) {
            throw new \InvalidArgumentException('微信支付下单配置不完整或商户不匹配');
        }
        return $order;
    }

    /**
     * 获取商户号
     *
     * @return string
     */
    protected function merchantId(): string
    {
        return (string) ($this->config['mch_id'] ?? '');
    }

    /**
     * 获取公众号 appid
     *
     * @return string
     */
    protected function appId(): string
    {
        return (string) ($this->config['app_id'] ?? '');
    }

    /**
     * 获取小程序 appid
     *
     * @return string
     */
    protected function miniAppId(): string
    {
        return (string) ($this->config['mini_app_id'] ?? $this->appId());
    }
}
