<?php
// +----------------------------------------------------------------------
// | 每食达二开：小程序行情接口（D-487，阶段 6）
// | 鉴权：D-393 强制登录；三口径分列，不混算
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\MarketPriceRepository;
use app\common\repositories\meishida\MarketHeatRepository;
use app\common\repositories\meishida\MarketBoardRepository;
use app\common\repositories\meishida\MarketReportRepository;
use app\common\repositories\meishida\MarketDishRepository;
use app\common\repositories\meishida\MarketAnalysisRepository;

class MarketController extends BaseController
{
    protected $repository;
    protected $heatRepository;
    protected $boardRepository;
    protected $reportRepository;
    protected $dishRepository;
    protected $analysisRepository;

    public function __construct(App $app, MarketPriceRepository $repository, MarketHeatRepository $heatRepository, MarketBoardRepository $boardRepository, MarketReportRepository $reportRepository, MarketDishRepository $dishRepository, MarketAnalysisRepository $analysisRepository)
    {
        parent::__construct($app);
        $this->repository = $repository;
        $this->heatRepository = $heatRepository;
        $this->boardRepository = $boardRepository;
        $this->reportRepository = $reportRepository;
        $this->dishRepository = $dishRepository;
        $this->analysisRepository = $analysisRepository;
    }

    private function loginUid(): int
    {
        $user = null;
        try {
            $user = $this->request->userInfo();
        } catch (\Throwable $e) {
            $user = null;
        }
        $uid = (int)(is_array($user) ? ($user['uid'] ?? 0) : (is_object($user) ? ($user->uid ?? 0) : 0));
        if ($uid <= 0) throw new \think\exception\ValidateException('请先登录');
        return $uid;
    }

    /** 行情概览：按口径返回 10 个品类最新价与涨跌 */
    public function overview()
    {
        $this->loginUid();
        $type = (string)$this->request->param('type', 'origin');
        return app('json')->success($this->repository->overview($type));
    }

    /** 走势：按最新记录的规格+市场回溯 */
    public function trend()
    {
        $this->loginUid();
        $cateId = (int)$this->request->param('market_cate_id', 0);
        if ($cateId <= 0) throw new \think\exception\ValidateException('请选择行情品类');
        $type = (string)$this->request->param('type', 'origin');
        $days = (int)$this->request->param('days', 30);
        return app('json')->success($this->repository->trend($cateId, $type, $days));
    }

    /** 品类洞察：热度 + 三口径最新价（D-489） */
    public function insight()
    {
        $this->loginUid();
        $cateId = (int)$this->request->param('market_cate_id', 0);
        if ($cateId <= 0) throw new \think\exception\ValidateException('请选择行情品类');
        $days = (int)$this->request->param('days', 30);
        $data = $this->heatRepository->insight($cateId, $days);
        $data['prices'] = $this->repository->priceSummary($cateId);
        return app('json')->success($data);
    }

    /** 行情大盘：覆盖度/供需/品种结构/地域（D-491） */
    public function board()
    {
        $this->loginUid();
        $days = (int)$this->request->param('days', 7);
        return app('json')->success($this->boardRepository->board($days));
    }

    /** 榜单：price_up / price_down / trade（D-491） */
    public function rank()
    {
        $this->loginUid();
        $type = (string)$this->request->param('type', 'price_up');
        $days = (int)$this->request->param('days', 7);
        return app('json')->success($this->boardRepository->rank($type, $days));
    }

    /** 行情周报/月报（D-493 / F6） */
    public function report()
    {
        $this->loginUid();
        $period = (string)$this->request->param('period', 'week');
        return app('json')->success($this->reportRepository->report($period));
    }

    /** 菜品优先模型 v1：菜品→主食材行情（D-495 / F8） */
    public function dishes()
    {
        $this->loginUid();
        return app('json')->success($this->dishRepository->dishes());
    }

    /** 行情分析规则版（D-497 / F4） */
    public function analysis()
    {
        $this->loginUid();
        $period = (string)$this->request->param('period', 'week');
        return app('json')->success($this->analysisRepository->analyze($period));
    }
}
