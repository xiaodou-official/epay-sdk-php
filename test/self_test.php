<?php

declare(strict_types=1);

/**
 * 金标向量自检（附录 A；不需要任何密钥）。运行：php test/self_test.php
 */

require __DIR__ . '/../src/EpaySign.php';
require __DIR__ . '/../src/EpayClient.php';

use Xiaodou\Epay\EpayClient;
use Xiaodou\Epay\EpaySign;

$failures = 0;

function check(string $name, mixed $actual, mixed $expected): void
{
    global $failures;
    if ($actual === $expected) {
        echo '✔ ' . $name . PHP_EOL;

        return;
    }
    ++$failures;
    echo '✘ ' . $name . PHP_EOL;
    echo '    expected: ' . var_export($expected, true) . PHP_EOL;
    echo '    actual:   ' . var_export($actual, true) . PHP_EOL;
}

$KEY = '0123456789abcdef0123456789abcdef';
$PID = '10001234';

// A-1 建单（V1 标准，type=alipay）
$buildV1 = [
    'money' => '1.10', 'name' => 'VIP会员', 'notify_url' => 'https://shop.example.com/notify',
    'out_trade_no' => 'T202610130001', 'pid' => $PID, 'return_url' => 'https://shop.example.com/return', 'type' => 'alipay',
];
$v1SignString = 'money=1.10&name=VIP会员&notify_url=https://shop.example.com/notify&out_trade_no=T202610130001'
    . '&pid=10001234&return_url=https://shop.example.com/return&type=alipay';
$v1Sign = '7c0825574d041c39e7910b7fc91ab8e0';

// A-2 出站通知（标准形态）
$notifyV1 = [
    'money' => '1.10', 'name' => 'VIP会员', 'out_trade_no' => 'T202610130001', 'pid' => $PID,
    'trade_no' => 'op_9f2k7qw3zp5m8t1y4b6n0r2d4h', 'trade_status' => 'TRADE_SUCCESS', 'type' => 'alipay',
];
$notifySignString = 'money=1.10&name=VIP会员&out_trade_no=T202610130001&pid=10001234'
    . '&trade_no=op_9f2k7qw3zp5m8t1y4b6n0r2d4h&trade_status=TRADE_SUCCESS&type=alipay';
$notifySign = '846f28e3b628efa5126a7a75fe30587f';

// A-3 建单（面板式：无 type、sign_type 不入签名、money 浮点写法）
$buildPanel = [
    'money' => '1.1', 'name' => 'T202610130002', 'notify_url' => 'https://shop.example.com/notify',
    'out_trade_no' => 'T202610130002', 'pid' => $PID, 'return_url' => 'https://shop.example.com/return',
];
$panelSignString = 'money=1.1&name=T202610130002&notify_url=https://shop.example.com/notify&out_trade_no=T202610130002'
    . '&pid=10001234&return_url=https://shop.example.com/return';
$panelSign = '47e459706498516d14494b08c7d44c22';

check('A-1 签名串', EpaySign::buildCanonicalSignString($buildV1), $v1SignString);
check('A-1 签名', EpaySign::computeSign($buildV1, $KEY), $v1Sign);
check('A-2 签名串', EpaySign::buildCanonicalSignString($notifyV1), $notifySignString);
check('A-2 签名', EpaySign::computeSign($notifyV1, $KEY), $notifySign);
$signedNotify = array_merge($notifyV1, ['sign' => $notifySign]);
check('A-2 验签', EpaySign::verifySign($signedNotify, $KEY), ['ok' => true]);
check('A-3 签名串', EpaySign::buildCanonicalSignString($buildPanel), $panelSignString);
check('A-3 签名', EpaySign::computeSign($buildPanel, $KEY), $panelSign);

// 验签容错
check('A-2 大写 hex 验签', EpaySign::verifySign(array_merge($notifyV1, ['sign' => strtoupper($notifySign)]), $KEY), ['ok' => true]);
$tampered = array_merge($notifyV1, ['money' => '99.99', 'sign' => $notifySign]);
check('篡改必败', EpaySign::verifySign($tampered, $KEY)['reason'] ?? null, 'SIGN_MISMATCH');
check('缺签名', EpaySign::verifySign($notifyV1, $KEY)['reason'] ?? null, 'SIGN_MISSING');

// buildOrderParams 与向量互证
$client = new EpayClient();
$params = $client->buildOrderParams([
    'gateway' => 'https://pay.example.com', 'pid' => $PID, 'secret' => $KEY,
    'out_trade_no' => 'T202610130001', 'name' => 'VIP会员', 'money' => '1.10', 'type' => 'alipay',
    'notify_url' => 'https://shop.example.com/notify', 'return_url' => 'https://shop.example.com/return',
]);
check('buildOrderParams 签名＝A-1', $params['sign'], $v1Sign);
check('buildOrderParams sign_type', $params['sign_type'], 'MD5');
$noType = $client->buildOrderParams([
    'gateway' => 'https://pay.example.com', 'pid' => $PID, 'secret' => $KEY,
    'out_trade_no' => 'T202610130002', 'money' => '1.1',
    'notify_url' => 'https://shop.example.com/notify', 'return_url' => 'https://shop.example.com/return',
]);
check('面板式签名＝A-3', $noType['sign'], $panelSign);
check('submitUrl 前缀', str_starts_with(
    $client->buildSubmitUrl(['gateway' => 'https://pay.example.com/', 'pid' => $PID, 'secret' => $KEY,
        'out_trade_no' => 'T202610130001', 'name' => 'VIP会员', 'money' => '1.10', 'type' => 'alipay',
        'notify_url' => 'https://shop.example.com/notify']),
    'https://pay.example.com/submit.php?'
), true);
check('notifyAck', $client->notifyAck(), 'success');

// fail-closed 参数族
$base = ['gateway' => 'https://pay.example.com', 'pid' => $PID, 'secret' => $KEY,
    'out_trade_no' => 'T1', 'money' => '1.00', 'notify_url' => 'https://s.example.com/n'];
$expectCode = static function (callable $fn): string {
    try {
        $fn();

        return 'NO_THROW';
    } catch (\InvalidArgumentException $e) {
        // 消息形如 "[CODE] 说明"；仅用标准字符串函数（mbstring 非默认扩展）
        $msg = $e->getMessage();
        $start = strpos($msg, '[');
        $end = strpos($msg, ']');

        return ($start === false || $end === false) ? $msg : substr($msg, $start + 1, $end - $start - 1);
    }
};
check('qqpay 拒绝', $expectCode(static fn () => $client->buildOrderParams(array_merge($base, ['type' => 'qqpay']))), 'TYPE_UNSUPPORTED');
check('http 通知地址拒绝', $expectCode(static fn () => $client->buildOrderParams(array_merge($base, ['notify_url' => 'http://s.example.com/n']))), 'NOTIFY_URL_INVALID');
check('三位小数拒绝', $expectCode(static fn () => $client->buildOrderParams(array_merge($base, ['money' => '1.000']))), 'MONEY_INVALID');
check('pid 首位 0 拒绝', $expectCode(static fn () => $client->buildOrderParams(array_merge($base, ['pid' => '01234567']))), 'PID_INVALID');

echo $failures === 0 ? 'ALL PASS' : ($failures . ' FAILURES');
echo PHP_EOL;
exit($failures === 0 ? 0 : 1);
