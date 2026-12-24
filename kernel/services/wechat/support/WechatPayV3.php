<?php

declare(strict_types=1);

namespace kernel\services\wechat\support;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/** EasyWeChat 5 没有支付 V3 客户端，独立账号不改动 Yansongda 的全局配置。 */
final class WechatPayV3
{
    private array $config;
    private ClientInterface $http;

    /** 可注入隔离的 HTTP 传输。 */
    public function __construct(array $config, ?ClientInterface $http = null)
    {
        $this->config = $config;
        $this->http = $http ?? new Client();
    }

    /** 支持本地证书文件和 PEM 内容。 */
    private function pem(string $value): string
    {
        if (strpos($value, '-----BEGIN ') === 0) {
            return $value;
        }
        if (!is_file($value) || !is_readable($value)) {
            throw new RuntimeException('微信支付证书或密钥不可用');
        }
        return file_get_contents($value);
    }

    /** 使用当前商户私钥签署请求或调起参数。 */
    public function sign(string $content): string
    {
        if (!openssl_sign($content, $signature, $this->pem($this->config['private_key'] ?? ''), OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('微信支付签名失败');
        }
        return base64_encode($signature);
    }

    /** 验证响应或通知的时间窗口、平台证书和原始报文签名。 */
    public function verify(MessageInterface $message): void
    {
        $time = $message->getHeaderLine('Wechatpay-Timestamp');
        $nonce = $message->getHeaderLine('Wechatpay-Nonce');
        $serial = $message->getHeaderLine('Wechatpay-Serial');
        $signature = base64_decode($message->getHeaderLine('Wechatpay-Signature'), true);
        if (!ctype_digit($time) || abs(time() - (int) $time) > 300 || !$signature || $nonce === '' || $serial === '') {
            throw new RuntimeException('微信支付签名头无效');
        }
        $content = "$time\n$nonce\n" . $message->getBody() . "\n";
        foreach ($this->config['platform_certs'] ?? [] as $id => $cert) {
            $pem = $this->pem($cert);
            if (is_int($id) && $id >= 0 && $id < count($this->config['platform_certs'])) {
                $id = openssl_x509_parse($pem)['serialNumberHex'] ?? '';
            }
            if ((string) $id === $serial && openssl_verify($content, $signature, $pem, OPENSSL_ALGO_SHA256) === 1) {
                return;
            }
        }
        throw new RuntimeException('微信支付验签失败');
    }

    /** 签名并发送请求，返回已验签的原始响应。 */
    private function send(string $method, string $path, array $data = []): ResponseInterface
    {
        $mch = $this->config['mch_id'] ?? '';
        if (!ctype_digit((string) $mch) || !preg_match('~^/v3/[a-zA-Z0-9_/-]+$~D', $path) || !in_array($method, ['GET', 'POST'], true)) {
            throw new \InvalidArgumentException('微信支付商户或请求参数无效');
        }
        $serial = openssl_x509_parse($this->pem($this->config['certificate'] ?? ''))['serialNumberHex'] ?? '';
        if (!$serial || empty($this->config['platform_certs'])) {
            throw new RuntimeException('微信支付证书配置不完整');
        }
        $body = $method === 'POST' ? json_encode($data, JSON_THROW_ON_ERROR) : '';
        if ($method === 'GET' && $data) {
            $path .= '?' . http_build_query($data, '', '&', PHP_QUERY_RFC3986);
        }
        $time = time();
        $nonce = bin2hex(random_bytes(16));
        $sign = $this->sign("$method\n$path\n$time\n$nonce\n$body\n");
        $auth = sprintf('WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",timestamp="%s",serial_no="%s",signature="%s"', $mch, $nonce, $time, $serial, $sign);
        $response = $this->http->request($method, 'https://api.mch.weixin.qq.com' . $path, [
            'headers' => ['Authorization' => $auth, 'Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'body' => $body, 'timeout' => 15, 'allow_redirects' => false, 'http_errors' => false,
        ]);
        $this->verify($response);
        return $response;
    }

    /** 签名内容与发送的路径、查询串和 JSON 字节保持一致。 */
    public function request(string $method, string $path, array $data = []): array
    {
        $response = $this->send($method, $path, $data);
        if ($response->getStatusCode() === 204) {
            return [];
        }
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? $decoded : [];
    }

    /** 返回兼容 EasyWeChat 支付工具集常用方法的适配器。 */
    public function getUtils(): WechatPayUtils
    {
        return new WechatPayUtils(
            $this,
            (string) ($this->config['mch_id'] ?? ''),
            (string) ($this->config['v2_secret_key'] ?? '')
        );
    }

    /** 返回兼容 EasyWeChat app()->getClient() 的客户端入口。 */
    public function getClient(): self
    {
        return $this;
    }

    /** 兼容 EasyWeChat 客户端的 GET 调用，返回响应包装对象。 */
    public function get(string $path, array $options = []): WechatPayResponse
    {
        if (array_key_exists('query', $options)) {
            if (count($options) !== 1 || !is_array($options['query'])) {
                throw new \InvalidArgumentException('暂不支持自定义微信支付请求选项');
            }
            $query = $options['query'];
        } else {
            $query = $options;
        }
        return new WechatPayResponse($this->send('GET', $path, $query));
    }

    /** 兼容 EasyWeChat 客户端的 JSON POST 调用，返回响应包装对象。 */
    public function postJson(string $path, array $data = [], array $options = []): WechatPayResponse
    {
        if ($options) {
            throw new \InvalidArgumentException('暂不支持自定义微信支付请求选项');
        }
        return new WechatPayResponse($this->send('POST', $path, $data));
    }

    /** 验签后使用 Yansongda 的 AES-GCM 实现解密 V3 通知。 */
    public function notification(MessageInterface $request): array
    {
        $this->verify($request);
        $event = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $resource = $event['resource'] ?? [];
        $secret = $this->config['secret_key'] ?? '';
        $cipher = base64_decode($resource['ciphertext'] ?? '', true);
        if (strlen($secret) !== 32 || ($resource['algorithm'] ?? '') !== 'AEAD_AES_256_GCM'
            || !$cipher || strlen($cipher) <= 16 || empty($resource['nonce']) || empty($event['event_type'])) {
            throw new RuntimeException('微信支付通知参数无效');
        }
        $data = \Yansongda\Pay\decrypt_wechat_resource_aes_256_gcm($cipher, $secret, $resource['nonce'], $resource['associated_data'] ?? '');
        return [$event['event_type'], new \EasyWeChat\Kernel\Support\Collection($data)];
    }
}

/** 兼容 EasyWeChat 支付 HTTP 客户端的响应包装。 */
final class WechatPayResponse
{
    private ResponseInterface $response;

    /** 保存已验签的原始响应。 */
    public function __construct(ResponseInterface $response)
    {
        $this->response = $response;
    }

    /** 返回解析后的响应数组，兼容 EasyWeChat Response::toArray(false)。 */
    public function toArray(bool $throw = true): array
    {
        $status = $this->response->getStatusCode();
        if ($throw && $status >= 300) {
            throw new RuntimeException('微信支付请求失败，HTTP ' . $status, $status);
        }
        if ($status === 204) {
            return [];
        }
        $decoded = json_decode((string) $this->response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? $decoded : [];
    }

    /** 返回 HTTP 状态码。 */
    public function getStatusCode(): int
    {
        return $this->response->getStatusCode();
    }

    /** 返回原始响应体。 */
    public function getBody(): string
    {
        return (string) $this->response->getBody();
    }

    /** 返回指定响应头。 */
    public function getHeaderLine(string $name): string
    {
        return $this->response->getHeaderLine($name);
    }

    /** 返回底层 PSR-7 响应。 */
    public function toPsrResponse(): ResponseInterface
    {
        return $this->response;
    }
}

/** 兼容 EasyWeChat 支付工具集的常用参数构建方法。 */
final class WechatPayUtils
{
    private WechatPayV3 $client;

    private string $mchId;

    private string $v2SecretKey;

    /** 保存支付客户端与兼容签名配置。 */
    public function __construct(WechatPayV3 $client, string $mchId, string $v2SecretKey)
    {
        $this->client = $client;
        $this->mchId = $mchId;
        $this->v2SecretKey = $v2SecretKey;
    }

    /** 构建公众号 JSAPI 支付参数。 */
    public function buildBridgeConfig(string $prepayId, string $appId, string $signType = 'RSA'): array
    {
        $params = [
            'appId' => $appId,
            'timeStamp' => (string) time(),
            'nonceStr' => bin2hex(random_bytes(16)),
            'package' => 'prepay_id=' . $prepayId,
            'signType' => $signType,
        ];
        if ($signType !== 'RSA') {
            $params['paySign'] = $this->createV2Signature($params);
        } else {
            $params['paySign'] = $this->client->sign(
                $params['appId'] . "\n" . $params['timeStamp'] . "\n" . $params['nonceStr'] . "\n" . $params['package'] . "\n"
            );
        }
        return $params;
    }

    /** 构建公众号 JSSDK 支付参数。 */
    public function buildSdkConfig(string $prepayId, string $appId, string $signType = 'RSA'): array
    {
        $params = $this->buildBridgeConfig($prepayId, $appId, $signType);
        $params['timestamp'] = $params['timeStamp'];
        unset($params['timeStamp']);
        return $params;
    }

    /** 构建小程序支付参数。 */
    public function buildMiniAppConfig(string $prepayId, string $appId, string $signType = 'RSA'): array
    {
        return $this->buildBridgeConfig($prepayId, $appId, $signType);
    }

    /** 构建 App 支付参数。 */
    public function buildAppConfig(string $prepayId, string $appId): array
    {
        $params = [
            'appid' => $appId,
            'partnerid' => (int) $this->mchId,
            'prepayid' => $prepayId,
            'noncestr' => bin2hex(random_bytes(16)),
            'timestamp' => time(),
            'package' => 'Sign=WXPay',
        ];
        $params['sign'] = $this->client->sign(
            $params['appid'] . "\n" . $params['timestamp'] . "\n" . $params['noncestr'] . "\n" . $params['prepayid'] . "\n"
        );
        return $params;
    }

    /** 生成 V2 MD5/HMAC-SHA256 签名。 */
    private function createV2Signature(array $params): string
    {
        if ($this->v2SecretKey === '') {
            throw new RuntimeException('缺少微信支付 v2 密钥');
        }
        ksort($params);
        $params['key'] = $this->v2SecretKey;
        $message = urldecode(http_build_query($params));
        $signature = ($params['signType'] ?? '') === 'HMAC-SHA256'
            ? hash_hmac('sha256', $message, $this->v2SecretKey)
            : md5($message);
        return strtoupper($signature);
    }
}
