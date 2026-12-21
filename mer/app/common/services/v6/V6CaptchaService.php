<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 图形验证码（站内自建，4 位数字 / 160x48 / 缓存 300s）
// +----------------------------------------------------------------------
// | 为什么不用 AJ-Captcha：/mer/ajcaptcha 历史上偶发 400，一旦挂了用户会被
// | 「请滑动滑块验证」锁 15 分钟（lead 2026-12-18 明确要求换成站内图形码）。
// | 复用 /api/captcha 已上线的可读图实现思路（品牌蓝/浅底/无扭曲），但：
// |   1) 缓存键独立 v6_captcha_{key}，TTL 300s，一次校验即删（一次性）
// |   2) 不改任何旧接口/旧缓存键，旧 /api/captcha、/mer/ajcaptcha 行为不变
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use Gregwar\Captcha\CaptchaBuilder;
use think\facade\Cache;

class V6CaptchaService
{
    public const TTL = 300;
    public const PREFIX = 'v6_captcha_';

    /**
     * 生成验证码
     * @param string $scope platform|merchant（缓存键隔离，防跨端复用）
     * @return array{key:string,image_base64:string,mime:string,expires_in:int}
     */
    public function create(string $scope): array
    {
        $scope = $scope === 'merchant' ? 'merchant' : 'platform';
        $phrase = (string)random_int(1000, 9999);
        $key = $scope . '_' . bin2hex(random_bytes(12));
        Cache::set(self::PREFIX . $key, $phrase, self::TTL);
        return [
            'key' => $key,
            'image_base64' => $this->render($phrase),
            'mime' => 'image/png',
            'expires_in' => self::TTL,
            'scope' => $scope,
        ];
    }

    /**
     * 校验并消耗验证码（一次性；无论成败都删除，防暴力重试同一张图）
     * @return string ''=通过；否则返回失败码 captcha_invalid / captcha_expired
     */
    public function verify(string $key, string $code): string
    {
        $key = trim($key);
        $code = trim($code);
        if ($key === '') {
            return 'captcha_required';
        }
        $cacheKey = self::PREFIX . $key;
        try {
            $expect = Cache::get($cacheKey);
        } catch (\Throwable $e) {
            return 'captcha_expired';
        }
        if ($expect === null || $expect === false || $expect === '') {
            return 'captcha_expired';
        }
        // 一次性：先删后比，避免同码多次尝试
        try {
            Cache::delete($cacheKey);
        } catch (\Throwable $e) {
        }
        if (!hash_equals((string)$expect, $code)) {
            return 'captcha_invalid';
        }
        return '';
    }

    /** 渲染 160x48 品牌蓝数字图（FreeType 缺失时退回 Gregwar 纯文字图） */
    private function render(string $phrase): string
    {
        $width = 160;
        $height = 48;
        $font = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
        if (!function_exists('imagettftext') || !is_file($font)) {
            $builder = new CaptchaBuilder($phrase);
            $builder->setIgnoreAllEffects(true);
            $builder->setMaxAngle(0);
            $builder->setMaxOffset(0);
            return $builder->inline();
        }

        $image = imagecreatetruecolor($width, $height);
        $background = imagecolorallocate($image, 244, 247, 252);
        imagefilledrectangle($image, 0, 0, $width, $height, $background);

        $dotColor = imagecolorallocate($image, 198, 211, 238);
        for ($i = 0; $i < 10; $i++) {
            imagefilledellipse($image, random_int(8, $width - 8), random_int(6, $height - 6), random_int(2, 4), random_int(2, 4), $dotColor);
        }
        $lineColor = imagecolorallocate($image, 213, 223, 246);
        imagesetthickness($image, 1);
        imageline($image, random_int(0, 24), random_int(8, $height - 8), $width - random_int(0, 24), random_int(8, $height - 8), $lineColor);

        $textColor = imagecolorallocate($image, 1, 77, 195);
        $fontSize = 32;
        $spacing = 2;
        $chars = str_split($phrase);
        $boxes = [];
        $textWidth = 0;
        foreach ($chars as $char) {
            $box = imagettfbbox($fontSize, 0, $font, $char);
            $boxes[] = $box;
            $textWidth += $box[2] - $box[0];
        }
        $textWidth += $spacing * (count($chars) - 1);
        $phraseBox = imagettfbbox($fontSize, 0, $font, $phrase);
        $top = min($phraseBox[5], $phraseBox[7]);
        $bottom = max($phraseBox[1], $phraseBox[3]);
        $baseline = (int)round(($height - ($bottom - $top)) / 2 - $top);
        $x = (int)round(($width - $textWidth) / 2);
        foreach ($chars as $i => $char) {
            $jitter = ($i % 2 === 0) ? 1 : -1;
            imagettftext($image, $fontSize, 0, $x, $baseline + $jitter, $textColor, $font, $char);
            $x += ($boxes[$i][2] - $boxes[$i][0]) + $spacing;
        }

        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);
        return 'data:image/png;base64,' . base64_encode($png);
    }
}
