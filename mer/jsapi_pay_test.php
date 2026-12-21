<?php
$env = parse_ini_file('/var/www/.env', true);
$db = $env['DATABASE'] ?? [];
$pdo = new PDO("mysql:host={$db['HOSTNAME']};port={$db['HOSTPORT']};dbname={$db['DATABASE']};charset=utf8mb4",
    $db['USERNAME'], $db['PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

// uid=2 → wechat_user_id → routine_openid
$wxId = (int)$pdo->query("SELECT wechat_user_id FROM eb_user WHERE uid=2")->fetchColumn();
$openid = (string)$pdo->query("SELECT routine_openid FROM eb_wechat_user WHERE wechat_user_id={$wxId}")->fetchColumn();
echo "WX_ID={$wxId} OPENID=" . ($openid ? substr($openid,0,12).'...' : 'NOT_FOUND') . "\n";
if (!$openid) exit(1);

$mchid  = '1001067690';
$appid  = 'wxe2421b0a7054400c';
$serial = '562949E22BF62EF1F06DCF6FD92D0EE24E09BC2F';
$keyPath = '/var/www/public/uploads/0/attach/20261128/89ffff4f7c1cff9290d2007596d69a34.pem';

$outTradeNo = 'JS' . time();
$body = json_encode([
    'appid' => $appid, 'mchid' => $mchid,
    'description' => 'JSAPI通道测试',
    'out_trade_no' => $outTradeNo,
    'notify_url' => 'https://mer.simadongpin.com/api/order/notify',
    'amount' => ['total' => 1, 'currency' => 'CNY'],
    'payer' => ['openid' => $openid],
], JSON_UNESCAPED_UNICODE);

$urlPath = '/v3/pay/transactions/jsapi';
$url = 'https://api.mch.weixin.qq.com' . $urlPath;
$ts = time(); $nonce = bin2hex(random_bytes(16));
$msg = "POST\n{$urlPath}\n{$ts}\n{$nonce}\n{$body}\n";
openssl_sign($msg, $sig, file_get_contents($keyPath), OPENSSL_ALGO_SHA256);
$auth = 'WECHATPAY2-SHA256-RSA2048 mchid="'.$mchid.'",nonce_str="'.$nonce
      .'",signature="'.base64_encode($sig).'",timestamp="'.$ts.'",serial_no="'.$serial.'"';

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'Authorization: ' . $auth],
    CURLOPT_TIMEOUT => 20,
]);
$res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);

echo "OUT_TRADE_NO={$outTradeNo}\nHTTP={$code}\nRESP={$res}\n";
