<?php
// +----------------------------------------------------------------------
// | 每食达二开：入驻营业执照 OCR 识别
// | 路由：POST /api/meishida/join/ocr-license
// | 鉴权：join_token；每个 uid 每小时限 30 次；识别结果缓存 24 小时
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\JoinTokenService;
use app\common\services\meishida\TencentOcrService;
use crmeb\basic\BaseController;
use think\exception\ValidateException;
use think\facade\Cache;

class JoinOcrController extends BaseController
{
    const HOUR_LIMIT = 30;

    public function license()
    {
        $auth = $this->auth();
        $this->rateLimit((int)$auth['uid']);

        $image = trim((string)$this->request->param('image', ''));
        if ($image === '') {
            throw new ValidateException('请先上传营业执照图片');
        }
        if (!preg_match('#^https://([a-z0-9-]+\.)*simadongpin\.com/#i', $image)) {
            throw new ValidateException('营业执照图片地址不合法');
        }

        $cacheKey = 'msd_join_ocr_license_' . md5($image);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return app('json')->success($cached);
        }

        $result = app()->make(TencentOcrService::class)->recognizeLicense($image);
        Cache::set($cacheKey, $result, 86400);
        return app('json')->success($result);
    }

    private function auth(): array
    {
        $token = (string)$this->request->header('x-join-token', '');
        if ($token === '') $token = (string)$this->request->param('join_token', '');
        if ($token === '') $token = (string)$this->request->post('join_token', '');
        return app()->make(JoinTokenService::class)->resolve(trim($token));
    }

    private function rateLimit(int $uid): void
    {
        $key = 'msd_join_ocr_' . $uid . '_' . date('YmdH');
        $count = (int)Cache::get($key, 0);
        if ($count >= self::HOUR_LIMIT) {
            throw new ValidateException('营业执照识别太频繁，请稍后再试');
        }
        Cache::set($key, $count + 1, 3600);
    }
}
