<?php
// Native 支付通道测试：验证 1001067690 + AppID 绑定是否正常（不经过小程序）
$mchid  = '1001067690';
$appid  = 'wxe2421b0a7054400c';
$serial = '562949E22BF62EF1F06DCF6FD92D0EE24E09BC2F';
$keyRel = '/uploads/0/attach/20261128/89ffff4f7c1cff9290d2007596d69a34.pem';
$keyPath = '/var/www/public' . $keyRel;

if (!is_file($keyPath)) {
    echo "PRIVATE_KEY_NOT_FOUND: {$keyPath}\n";
    exit(1);
}

$outTradeNo = 'NT' . time();
$body = json_encode([
    'appid'        => $appid,
    'mchid'        => $mchid,
    'description'  => '支付通道测试',
    'out_trade_no' => $outTradeNo,
    'notify_url'   => 'https://mer.simadongpin.com/api/order/notify',
    'amount'       => ['total' => 1, 'currency' => 'CNY'],
], JSON_UNESCAPED_UNICODE);

$urlPath   = '/v3/pay/transactions/native';
$url       = 'https://api.mch.weixin.qq.com' . $urlPath;
$timestamp = time();
$nonce     = bin2hex(random_bytes(16));
$message   = "POST\n{$urlPath}\n{$timestamp}\n{$nonce}\n{$body}\n";
$privateKey = file_get_contents($keyPath);
$ok = openssl_sign($message, $signature, $privateKey, OPENSSL_ALGO_SHA256);
if (!$ok) {
    echo "SIGN_FAILED: " . openssl_error_string() . "\n";
    exit(1);
}
$auth = 'WECHATPAY2-SHA256-RSA2048 mchid="' . $mchid . '",nonce_str="' . $nonce
      . '",signature="' . base64_encode($signature) . '",timestamp="' . $timestamp
      . '",serial_no="' . $serial . '"';

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $body,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json',
        'Accept: application/json',
        'Authorization: ' . $auth,
    ],
    CURLOPT_TIMEOUT        => 20,
]);
$res  = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err  = curl_error($ch);
curl_close($ch);

echo "OUT_TRADE_NO={$outTradeNo}\n";
echo "HTTP={$code}\n";
if ($err) echo "CURL_ERR={$err}\n";
echo "RESP={$res}\n";

$j = json_decode((string)$res, true);
if (isset($j['code_url'])) {
    echo "\nCODE_URL_OK\n";
    echo "QR=" . urlencode($j['code_url']) . "\n";
}
