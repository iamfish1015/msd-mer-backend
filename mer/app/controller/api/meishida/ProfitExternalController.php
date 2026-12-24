<?php
// +----------------------------------------------------------------------
// | 每食达 · 小程序 API · 「对外合作线」职人端（/api/meishida/profit/external）
// |
// | 文件：app/controller/api/meishida/ProfitExternalController.php
// | 路由：route/api/meishidaProfitExternal.php（route/api.php 自动 include 本目录；UserTokenMiddleware 显式挂载）
// |
// | 口径（老板 2026-12-21）：小程序里职人打开「我的合作」要**一眼分清两条线**——
// |   · 品牌联盟线（蓝 🤝）：平台规则、固定 40/50/10、圈内商户
// |   · 对外合作线（橙 🔗）：商户自设比例、外部商户找上门签的合作
// | 本接口只出「对外合作线」的数据 + 两条线对照表；品牌联盟线由联盟接口出，两卡片并列展示。
// |
// | 红线：只读本人（staff_uid = token uid），不接受前端传 uid；表未部署 → 空列表 + degraded，不报 500。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\ProfitExternalConfig;
use app\common\repositories\meishida\ProfitExternalRepository;
use app\common\repositories\meishida\ProfitExternalRules;
use crmeb\basic\BaseController;
use think\App;

class ProfitExternalController extends BaseController
{
    /** @var ProfitExternalRepository */
    private $repo;

    public function __construct(App $app, ProfitExternalRepository $repo)
    {
        parent::__construct($app);
        $this->repo = $repo;
    }

    private function uid(): int
    {
        return (int)$this->request->uid();
    }

    /**
     * GET /api/meishida/profit/external
     * 我的对外合作（职人看）：summary + list + 两条线对照 + 区间配置
     */
    public function index()
    {
        $uid = $this->uid();
        if ($uid <= 0) {
            return json(['status' => 403, 'code' => 'UNAUTHORIZED', 'message' => '请先登录'], 403);
        }
        $res = $this->repo->staffList($uid);
        $data = [
            'line_type' => ProfitExternalRules::LINE_EXTERNAL,
            'line_text' => ProfitExternalRules::LINE_TEXT[ProfitExternalRules::LINE_EXTERNAL],
            'icon'      => '🔗',
            'color'     => 'orange',
            'summary'   => $res['summary'],
            'list'      => $res['list'],
            'total'     => $res['total'],
            // 2026-12-25：两条线对照文案中性化（不出现「商户」「平台允许区间」字样/数值）
            'lines'     => array_map(static function (array $row): array {
                $isExt = (int)$row['line_type'] === ProfitExternalRules::LINE_EXTERNAL;
                return [
                    'line_type' => $row['line_type'],
                    'title' => $row['title'],
                    'icon' => $row['icon'],
                    'color' => $row['color'],
                    'who_rules' => str_replace('商户', '品牌', (string)$row['who_rules']),
                    'rates' => $isExt ? '品牌自设比例（平台审核）' : '平台统一固定比例（由平台统一发布）',
                    'partner' => str_replace('商户', '品牌', (string)$row['partner']),
                    'how_bind' => str_replace('商户', '品牌', (string)$row['how_bind']),
                ];
            }, ProfitExternalRules::twoLineTable()),
            // 2026-12-25 敏感信息收口：职人端只下发「是否开通对外合作线」，不再下发平台允许区间
            // （职人分成 / 平台抽成 / 品牌最少留存等区间常量属平台与品牌内部口径）
            'config'    => ['enabled' => (bool)(ProfitExternalConfig::payload()['enabled'] ?? true)],
            'tips'      => [
                '对外合作是品牌与你洽谈的合作，比例由品牌设定并经平台审核',
                '审核通过 + 合作生效后，你推广的订单才按这个比例分润',
                '和「品牌联盟」不是一条线：联盟是平台统一规则，对外合作是品牌自设',
            ],
        ];
        return json([
            'status' => 200,
            'code'   => 'OK',
            'message' => 'success',
            'data'   => $data,
            'degraded' => (array)($res['degraded'] ?? []),
        ]);
    }

    /** GET /api/meishida/profit/external/detail?id= —— 单条合作详情（本人） */
    public function detail()
    {
        $uid = $this->uid();
        if ($uid <= 0) {
            return json(['status' => 403, 'code' => 'UNAUTHORIZED', 'message' => '请先登录'], 403);
        }
        $id = (int)$this->request->param('id', 0);
        $row = $id > 0 ? $this->repo->find($id) : null;
        if (!$row || (int)$row['staff_uid'] !== $uid) {
            return json(['status' => 404, 'code' => 'NOT_FOUND', 'message' => '这条合作不存在，或不属于你'], 404);
        }
        return json(['status' => 200, 'code' => 'OK', 'message' => 'success', 'data' => $row]);
    }
}
