<?php

declare(strict_types=1);

namespace Xiaodou\Epay;

/**
 * 易支付协议（MD5 签名家族）客户端——建单 / 查单 / 通知验签。
 *
 * 三个端点（路径由网关决定，路径名是协议家族约定）：
 *   submit.php  表单收单（页面跳转）
 *   mapi.php    程序化收单（API 返回支付信息）
 *   api.php     查询：act=order 查订单、act=query 查流水
 *
 * 约束（与服务端一致）：pid 8 位数字；金额元为单位最多两位小数；
 * notify_url / return_url 必须 https；type 仅 alipay / wxpay；
 * 出站不含空值；通知回执＝HTTP 2xx 且响应体 success（大小写不敏感）。
 */
final class EpayClient
{
    /** 通知确认应答体。 */
    public const NOTIFY_ACK = 'success';

    public const MONEY_PATTERN = '/^\d+(?:\.\d{1,2})?$/';
    public const PID_PATTERN = '/^[1-9]\d{7}$/';

    private const SUPPORTED_TYPES = ['alipay', 'wxpay'];

    /**
     * 构造签名后的建单参数（submit.php / mapi.php 通用）。
     * 出站形态与服务端一致：不含空值字段；sign_type=MD5 在参数里、但不参与签名。
     *
     * @param array{gateway:string,pid:string,secret:string,out_trade_no:string,name?:string,money:string,type?:string,notify_url:string,return_url?:string} $order
     *
     * @return array<string, string>
     */
    public function buildOrderParams(array $order): array
    {
        $this->assertCommonOrderFields($order);
        $params = [
            'pid' => (string) $order['pid'],
            'out_trade_no' => (string) $order['out_trade_no'],
            'name' => (string) ($order['name'] ?? $order['out_trade_no']),
            'money' => (string) $order['money'],
            'notify_url' => (string) $order['notify_url'],
            'type' => (string) ($order['type'] ?? ''),
            'sign_type' => 'MD5',
            'sign' => '',
        ];
        if (!empty($order['return_url'])) {
            $params['return_url'] = (string) $order['return_url'];
        }
        $params['sign'] = EpaySign::computeSign($params, (string) $order['secret']);

        return $params;
    }

    /** submit.php 跳转收单：返回带签名参数的完整 URL（GET 形态）。 */
    public function buildSubmitUrl(array $order): string
    {
        $params = $this->buildOrderParams($order);
        $base = $this->gatewayBase((string) $order['gateway']);
        $query = http_build_query(array_filter($params, static fn ($v) => $v !== ''));

        return $base . '/submit.php?' . $query;
    }

    /** mapi.php 程序化收单，返回网关 JSON 应答（解码后的数组，字段以网关文档为准）。 */
    public function mapiCreateOrder(array $order): array
    {
        $params = $this->buildOrderParams($order);
        $base = $this->gatewayBase((string) $order['gateway']);

        return $this->postForm($base . '/mapi.php', array_filter($params, static fn ($v) => $v !== ''));
    }

    /** api.php 查订单（act=order）。查询参数与表单体同键同值镜像（兼容面既支持）。 */
    public function queryOrder(string $gateway, string $pid, string $secret, string $outTradeNo): array
    {
        $base = $this->gatewayBase($gateway);
        $params = [
            'act' => 'order',
            'pid' => $pid,
            'out_trade_no' => $outTradeNo,
            'sign_type' => 'MD5',
            'sign' => '',
        ];
        $params['sign'] = EpaySign::computeSign($params, $secret);

        return $this->postForm($base . '/api.php', $params);
    }

    /**
     * 验证异步通知（notify）。$params 为 URL 解码后的通知参数映射。
     * 状态字段 trade_status === 'TRADE_SUCCESS' 才是支付成功；验签通过 ≠ 支付成功，
     * 拿到 trade_no 后建议主动 queryOrder 核对再发货。
     *
     * @param array<string, string> $params
     *
     * @return array{ok: bool, reason?: string, paid?: bool, trade_no?: ?string, out_trade_no?: ?string, money?: ?string}
     */
    public function verifyNotify(array $params, string $secret): array
    {
        $sign = EpaySign::verifySign($params, $secret);
        if (!$sign['ok']) {
            return $sign;
        }
        $paid = ($params['trade_status'] ?? '') === 'TRADE_SUCCESS';

        return [
            'ok' => true,
            'paid' => $paid,
            'trade_no' => $params['trade_no'] ?? null,
            'out_trade_no' => $params['out_trade_no'] ?? null,
            'money' => $params['money'] ?? null,
        ];
    }

    /** 通知应答体：HTTP 2xx + success 即确认收到，其他形态网关会按失败重投。 */
    public function notifyAck(): string
    {
        return self::NOTIFY_ACK;
    }

    /**
     * @param array<string, string> $order
     */
    private function assertCommonOrderFields(array $order): void
    {
        if (preg_match(self::PID_PATTERN, (string) ($order['pid'] ?? '')) !== 1) {
            throw new \InvalidArgumentException('[PID_INVALID] pid 必须是 8 位数字（首位非 0）');
        }
        if (empty($order['secret'])) {
            throw new \InvalidArgumentException('[SECRET_MISSING] 缺少商户密钥 secret');
        }
        if (preg_match(self::MONEY_PATTERN, (string) ($order['money'] ?? '')) !== 1) {
            throw new \InvalidArgumentException('[MONEY_INVALID] money 必须是元为单位的正数，最多两位小数（如 1.10）');
        }
        if (!str_starts_with((string) ($order['notify_url'] ?? ''), 'https://')) {
            throw new \InvalidArgumentException('[NOTIFY_URL_INVALID] notify_url 必须 https');
        }
        $returnUrl = (string) ($order['return_url'] ?? '');
        if ($returnUrl !== '' && !str_starts_with($returnUrl, 'https://')) {
            throw new \InvalidArgumentException('[RETURN_URL_INVALID] return_url 必须 https');
        }
        $type = (string) ($order['type'] ?? '');
        if ($type !== '' && !in_array($type, self::SUPPORTED_TYPES, true)) {
            throw new \InvalidArgumentException('[TYPE_UNSUPPORTED] type 仅支持 alipay / wxpay；QQ 钱包不在协议面支持范围内');
        }
    }

    private function gatewayBase(string $gateway): string
    {
        $base = rtrim($gateway, '/');
        if (!str_starts_with($base, 'https://')) {
            throw new \InvalidArgumentException('[GATEWAY_INVALID] gateway 必须是 https 网关基址');
        }

        return $base;
    }

    /**
     * @param array<string, string> $params
     *
     * @return array<string, mixed>
     */
    private function postForm(string $url, array $params): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => http_build_query($params),
                'timeout' => 15,
            ],
        ]);
        $body = file_get_contents($url, false, $context);
        if ($body === false) {
            throw new \RuntimeException('[GATEWAY_HTTP_ERROR] 网关请求失败');
        }
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('[GATEWAY_HTTP_ERROR] 网关应答不是 JSON');
        }

        return $decoded;
    }
}
