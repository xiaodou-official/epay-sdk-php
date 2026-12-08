<?php

declare(strict_types=1);

namespace Xiaodou\Epay;

/**
 * 易支付协议（MD5 签名家族）V1 签名/验签——PHP 8+，仅标准库 hash 函数。
 *
 * 统一口径（与协议服务端一致，附录 A 金标向量可复算）：
 *   参数（URL 解码后的原值）→ 剔除 sign / sign_type / 空值 →
 *   键名 ASCII 升序 → `k=v` 以 `&` 拼接 → **直接接密钥**（无分隔符）→
 *   md5 小写十六进制。
 *
 * 中文按 UTF-8 参与 md5；传输层负责 URL 编码，签名串里一律是原值。
 */
final class EpaySign
{
    /** 验签结果：["ok" => bool, "reason" => ?string]。reason ∈ SIGN_MISSING / SIGN_MALFORMED / SIGN_MISMATCH */
    public const SIGN_PATTERN = '/^[0-9a-fA-F]{32}$/';

    /**
     * 构造 V1 签名串。$params 为 URL 解码后的原值映射（值一律 string）。
     *
     * @param array<string, string> $params
     */
    public static function buildCanonicalSignString(array $params): string
    {
        $parts = [];
        foreach ($params as $key => $value) {
            if ($key === 'sign' || $key === 'sign_type') {
                continue;
            }
            if ($value === '' || $value === null) {
                continue;
            }
            $parts[$key] = $value;
        }
        ksort($parts, SORT_STRING);
        $segments = [];
        foreach ($parts as $key => $value) {
            $segments[] = $key . '=' . $value;
        }

        return implode('&', $segments);
    }

    /** 计算签名（32 位小写 hex）。 */
    public static function computeSign(array $params, string $secret): string
    {
        $input = self::buildCanonicalSignString($params) . $secret;

        return hash('md5', $input); // 协议家族规定的 MD5，非安全用途
    }

    /**
     * 验签，返回结构化结果而非抛错。比较用恒定时间（hash_equals），
     * 两侧先归一为小写，不泄漏差异位置。
     *
     * @param array<string, string> $params
     *
     * @return array{ok: bool, reason?: string}
     */
    public static function verifySign(array $params, string $secret): array
    {
        $received = $params['sign'] ?? null;
        if (!is_string($received) || $received === '') {
            return ['ok' => false, 'reason' => 'SIGN_MISSING'];
        }
        if (preg_match(self::SIGN_PATTERN, $received) !== 1) {
            return ['ok' => false, 'reason' => 'SIGN_MALFORMED'];
        }
        if ($secret === '') {
            return ['ok' => false, 'reason' => 'SIGN_MISMATCH'];
        }
        $expected = self::computeSign($params, $secret);
        if (!hash_equals(strtolower($expected), strtolower($received))) {
            return ['ok' => false, 'reason' => 'SIGN_MISMATCH'];
        }

        return ['ok' => true];
    }
}
