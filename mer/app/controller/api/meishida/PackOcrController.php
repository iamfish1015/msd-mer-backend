<?php
// +----------------------------------------------------------------------
// | 每食达 L2 AI 录入助手：包装图参数提取（商户小程序「发布商品」页专用）
// | 路由：POST /api/meishida/pack/extract（UserTokenMiddleware 登录）
// | 入参：images[]（http(s) 图片 URL 数组，1-5 张；兼容 image_url 单张）
// | 返回：{status:200,data:{enabled:false}}                    AI 总开关关闭
// |       {status:200,data:{enabled:true,failed:true,msg:...}}  调用失败/超时/频控
// |       {status:200,data:{enabled:true,failed:false,fields:{...}}}
// | 红线：AI 侧任何异常都不抛 500；只有参数缺失/非法才走常规 400 校验失败
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\PackExtractService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class PackOcrController extends BaseController
{
    /** 单次最多图片数（与需求 1-5 张一致） */
    const MAX_IMAGES = 5;

    /** @var PackExtractService */
    protected $service;

    public function __construct(App $app, PackExtractService $service)
    {
        parent::__construct($app);
        $this->service = $service;
    }

    /** POST /api/meishida/pack/extract */
    public function extract()
    {
        $images = $this->images();
        if (!$images) {
            throw new ValidateException('请上传 1-' . self::MAX_IMAGES . ' 张包装图');
        }
        return app('json')->success($this->service->extract((int)$this->request->uid(), $images));
    }

    /**
     * 归一化入参：兼容 JSON 数组 / JSON 字符串 / 单张 image_url；
     * 只接受 http(s) 地址，去重，最多 MAX_IMAGES 张。
     */
    private function images(): array
    {
        $raw = $this->request->param('images', []);
        if ($raw === null || $raw === '' || $raw === []) {
            $raw = $this->request->param('image_url', '');
        }
        if (is_string($raw)) {
            $text = trim($raw);
            $decoded = json_decode($text, true);
            $raw = is_array($decoded) ? $decoded : ($text === '' ? [] : [$text]);
        }
        $images = [];
        foreach ((array)$raw as $url) {
            if (is_array($url)) continue;
            $url = trim((string)$url);
            if ($url === '' || mb_strlen($url) > 500) continue;
            if (!preg_match('#^https?://#i', $url)) continue;
            if (in_array($url, $images, true)) continue;
            $images[] = $url;
            if (count($images) >= self::MAX_IMAGES) break;
        }
        return $images;
    }
}
