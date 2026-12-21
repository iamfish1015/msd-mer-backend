<?php
// +----------------------------------------------------------------------
// | 每食达 V5：PC 商户端站内通知（列表/单条已读/全部已读）
// | 路由：GET /mer/meishida/notice/lst、POST /mer/meishida/notice/read/:id、POST /mer/meishida/notice/read-all
// | 说明：PC 无既有 meishida_notice 接口（现有 /merchant/station/notice 为 CRMEB 公告，非本表），
// |       故补最小通知接口；行结构与小程序 /api/meishida/notice/lst 超集一致，另加 id 别名与 pc_link。
// | 口径：商户归属（店主/在职员工 uid 且 本店通知/平台通知 mer_id=0），只读本店，不串店。
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\NoticeRepository;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class Notice extends BaseController
{
    protected $repository;

    public function __construct(App $app, NoticeRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    private function merId(): int
    {
        $merId = (int)$this->request->merId();
        if ($merId <= 0) throw new ValidateException('商户参数错误');
        return $merId;
    }

    public function lst()
    {
        $merId = $this->merId();
        $page = (int)$this->request->param('page', 1);
        $limit = (int)$this->request->param('limit', 20);
        return app('json')->success($this->repository->lstForMerchant($merId, $page, $limit));
    }

    public function read($id)
    {
        $merId = $this->merId();
        $id = (int)$id;
        $updated = $this->repository->markReadForMerchant($merId, $id);
        return app('json')->success([
            'notice_id' => $id,
            'updated' => $updated,
            'unread' => $this->repository->unreadForMerchant($merId),
        ]);
    }

    public function readAll()
    {
        $merId = $this->merId();
        $updated = $this->repository->markReadForMerchant($merId, 0);
        return app('json')->success(['updated' => $updated, 'unread' => 0]);
    }
}
