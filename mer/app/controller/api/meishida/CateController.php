<?php
// +----------------------------------------------------------------------
// | 每食达 P0-E：商品分类 v3 C 端接口
// | 路由：GET  /api/meishida/cate/tree      分类导航树（公开，缓存 5 分钟）
// |       GET  /api/meishida/cate/map       旧分类 → 新分类映射（迁移期，缓存 60 秒）
// |       POST /api/meishida/cate/classify  关键词判定（登录，60 次/小时；AI 留位 P1）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\CateDefRepository;
use app\common\services\meishida\MeishidaAiService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Cache;

class CateController extends BaseController
{
    /** 分类判定限频（每小时） */
    const CLASSIFY_LIMIT = 60;

    protected $repository;
    protected $aiService;

    public function __construct(App $app, CateDefRepository $repository, MeishidaAiService $aiService)
    {
        parent::__construct($app);
        $this->repository = $repository;
        $this->aiService = $aiService;
    }

    /** 分类导航树（游客可浏览；缓存 300 秒，后台写操作后清缓存） */
    public function tree()
    {
        return app('json')->success($this->repository->tree());
    }

    /** 迁移期旧 cate_id 映射（可选 old_id 只取单条） */
    public function map()
    {
        $oldId = (int)$this->request->param('old_id', 0);
        return app('json')->success($this->repository->map($oldId));
    }

    /**
     * 商品分类判定：先关键词打分（阈值 0.6），命中不足落 99/9901。
     * 入参 title 必填、image/mer_id/desc 可选（image/mer_id 阶段 1 不参与打分，仅留位）。
     */
    public function classify()
    {
        $title = trim((string)$this->request->param('title', ''));
        $desc = trim((string)$this->request->param('desc', ''));
        if ($title === '') throw new ValidateException('请填写商品标题');
        if (mb_strlen($title) > 255) throw new ValidateException('商品标题不超过 255 字');
        if (mb_strlen($desc) > 500) $desc = mb_substr($desc, 0, 500);

        // 限频：登录按 uid，游客按 IP（后台「AI 判定测试」复用本接口，见 api/meishidaCate.js）
        $uid = 0;
        try {
            if ((bool)$this->request->isLogin()) $uid = (int)$this->request->uid();
        } catch (\Throwable $e) {
            $uid = 0;
        }
        $bucket = $uid > 0 ? (string)$uid : 'ip' . substr(md5((string)$this->request->ip()), 0, 10);
        $hourKey = 'msd_cate_cls_hour_' . $bucket . '_' . date('YmdH');
        $used = (int)Cache::get($hourKey, 0);
        if ($used >= self::CLASSIFY_LIMIT) throw new ValidateException('分类判定太频繁，请稍后再试');
        Cache::set($hourKey, $used + 1, 3600);

        $result = $this->repository->classifyByKeywords($title, $desc);
        $result['ai_available'] = $this->aiService->enabled();

        // P1 AI 留位（不新建客户端，复用 MeishidaAiService）：
        // 当 $result['confidence'] < 0.6 且 image 非空且 ai_available 为真时，
        // 调 vision()/chat() 返回 {l1,l2,confidence,reason}，校验编码在启用树内后覆盖结果，
        // 并写 msd_cate_ai_log（source=ai）。P0 只做关键词+兜底，不发起 AI 请求。
        return app('json')->success($result);
    }
}
