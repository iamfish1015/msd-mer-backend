<?php
// +----------------------------------------------------------------------
// | 每食达二开：腾讯云 OCR 营业执照识别
// | 文档：https://cloud.tencent.com/document/product/866/36215
// | 接口：BizLicenseOCR（文字识别 OCR / 卡证识别 / 营业执照识别）
// | 配置：.env 中 TENCENT_OCR_SECRET_ID、TENCENT_OCR_SECRET_KEY
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\exception\ValidateException;
use think\facade\Log;

class TencentOcrService
{
    const ENDPOINT = 'ocr.tencentcloudapi.com';
    const SERVICE = 'ocr';
    const ACTION = 'BizLicenseOCR';
    const VERSION = '2018-11-19';
    const REGION = 'ap-guangzhou';
    const MAX_IMAGE_BYTES = 5242880; // 5MB

    /**
     * 识别营业执照：传入本站图片 URL，返回结构化字段
     */
    public function recognizeLicense(string $imageUrl): array
    {
        $image = $this->fetchImage($imageUrl);
        return $this->recognizeLicenseBinary($image);
    }

    /**
     * 识别营业执照：直接传入图片二进制（后台压缩包导入用）
     */
    public function recognizeLicenseBinary(string $image): array
    {
        $secretId = trim((string)(env('TENCENT_OCR_SECRET_ID', '') ?: ''));
        $secretKey = trim((string)(env('TENCENT_OCR_SECRET_KEY', '') ?: ''));
        if ($secretId === '' || $secretKey === '') {
            throw new ValidateException('OCR 服务未配置，请手动填写营业执照信息');
        }
        if ($image === '') {
            throw new ValidateException('营业执照图片为空，请重新上传');
        }
        if (strlen($image) > self::MAX_IMAGE_BYTES) {
            $image = $this->compressImage($image);
        }
        if (strlen($image) > self::MAX_IMAGE_BYTES) {
            throw new ValidateException('营业执照图片超过 5MB，请压缩后重新上传');
        }

        $payload = json_encode(['ImageBase64' => base64_encode($image)], JSON_UNESCAPED_UNICODE);
        if ($payload === false) {
            throw new ValidateException('营业执照图片处理失败，请重试');
        }

        $response = $this->request($payload, $secretId, $secretKey);
        $resp = is_array($response['Response'] ?? null) ? $response['Response'] : [];
        if (!empty($resp['Error'])) {
            Log::warning('tencent ocr license failed: ' . json_encode($resp['Error'], JSON_UNESCAPED_UNICODE));
            $msg = (string)($resp['Error']['Message'] ?? '请稍后重试');
            throw new ValidateException('营业执照识别失败：' . $msg);
        }

        return [
            'name' => (string)($resp['Name'] ?? ''),
            'credit_code' => (string)($resp['RegNum'] ?? ''),
            'legal_person' => (string)($resp['Person'] ?? ''),
            'address' => (string)($resp['Address'] ?? ''),
            'capital' => (string)($resp['Capital'] ?? ''),
            'business' => (string)($resp['Business'] ?? ''),
            'type' => (string)($resp['Type'] ?? ''),
            'period' => (string)($resp['Period'] ?? ''),
            'raw' => $resp,
        ];
    }

    /** 大于 5MB 的图片用 GD 等比压缩，避免 OCR 接口拒绝 */
    private function compressImage(string $bytes): string
    {
        if (!function_exists('imagecreatefromstring')) {
            return $bytes;
        }
        $img = @imagecreatefromstring($bytes);
        if (!$img) {
            return $bytes;
        }
        $w = (int)imagesx($img);
        $h = (int)imagesy($img);
        if ($w <= 0 || $h <= 0) {
            imagedestroy($img);
            return $bytes;
        }
        $scale = min(1, 2400 / max($w, $h));
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));
        $canvas = imagecreatetruecolor($nw, $nh);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $nw, $nh, $white);
        imagecopyresampled($canvas, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        $out = '';
        for ($q = 85; $q >= 40; $q -= 15) {
            ob_start();
            imagejpeg($canvas, null, $q);
            $out = (string)ob_get_clean();
            if (strlen($out) <= self::MAX_IMAGE_BYTES) break;
        }
        imagedestroy($canvas);
        imagedestroy($img);
        return $out !== '' ? $out : $bytes;
    }

    /** 下载本站图片（限制域名，防止 SSRF） */
    private function fetchImage(string $url): string
    {
        if (!preg_match('#^https://([a-z0-9-]+\.)*simadongpin\.com/#i', $url)) {
            throw new ValidateException('营业执照图片地址不合法');
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT => 'meishida-join-ocr/1.0',
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false || $code !== 200) {
            Log::warning('join ocr fetch image failed: ' . $code . ' ' . $err);
            throw new ValidateException('营业执照图片读取失败，请重新上传');
        }
        if (strlen($body) > self::MAX_IMAGE_BYTES) {
            throw new ValidateException('营业执照图片超过 5MB，请压缩后重新上传');
        }
        return $body;
    }

    /** 调用腾讯云 OCR（TC3-HMAC-SHA256 签名，不依赖 SDK） */
    private function request(string $payload, string $secretId, string $secretKey): array
    {
        $timestamp = time();
        $date = gmdate('Y-m-d', $timestamp);
        $host = self::ENDPOINT;
        $action = strtolower(self::ACTION);
        $contentType = 'application/json; charset=utf-8';
        $canonicalHeaders = "content-type:" . $contentType . "\n"
            . "host:" . $host . "\n"
            . "x-tc-action:" . $action . "\n";
        $signedHeaders = 'content-type;host;x-tc-action';
        $hashedPayload = hash('sha256', $payload);
        $canonicalRequest = "POST\n/\n\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $hashedPayload;

        $credentialScope = $date . '/' . self::SERVICE . '/tc3_request';
        $stringToSign = "TC3-HMAC-SHA256\n" . $timestamp . "\n" . $credentialScope . "\n" . hash('sha256', $canonicalRequest);
        $secretDate = hash_hmac('sha256', $date, 'TC3' . $secretKey, true);
        $secretService = hash_hmac('sha256', self::SERVICE, $secretDate, true);
        $secretSigning = hash_hmac('sha256', 'tc3_request', $secretService, true);
        $signature = hash_hmac('sha256', $stringToSign, $secretSigning);
        $authorization = 'TC3-HMAC-SHA256 Credential=' . $secretId . '/' . $credentialScope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;

        $headers = [
            'Authorization: ' . $authorization,
            'Content-Type: ' . $contentType,
            'Host: ' . $host,
            'X-TC-Action: ' . self::ACTION,
            'X-TC-Version: ' . self::VERSION,
            'X-TC-Timestamp: ' . $timestamp,
            'X-TC-Region: ' . ((string)(env('TENCENT_OCR_REGION', '') ?: self::REGION)),
        ];

        $ch = curl_init('https://' . $host . '/');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false || $code !== 200) {
            Log::warning('tencent ocr http failed: ' . $code . ' ' . $err);
            throw new ValidateException('OCR 服务暂时不可用，请稍后重试');
        }
        $data = json_decode((string)$body, true);
        if (!is_array($data)) {
            Log::warning('tencent ocr bad response: ' . mb_substr((string)$body, 0, 300));
            throw new ValidateException('OCR 返回格式异常，请稍后重试');
        }
        return $data;
    }
}
