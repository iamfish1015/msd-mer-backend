<?php
// +----------------------------------------------------------------------
// | 每食达二开：站内消息中心 API（D-585 统一入口；P0 路由收敛 1.0.267）
// | 路由：/api/meishida/notice/*（UserTokenMiddleware）
// | 说明：合并原 D-585（lst/unread/read）与 D-452（summary/lst/read/:id/read-all）
// |       两组同前缀路由为一组；lst 返回「超集字段」，旧页面/旧版小程序仍兼容：
// |       旧字段：notice_id,type,type_text,title,content,link,is_read,time,count
// |       新字段：unread,status,time_text,category,jump_path,event_key,read_at,priority
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\NoticeRepository;
use crmeb\basic\BaseController;
use think\App;

class NoticeController extends BaseController
{
    protected $repository;

    public function __construct(App $app, NoticeRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 消息列表（统一入口；返回旧字段 + 新字段超集） */
    public function lst()
    {
        $uid = (int)$this->request->uid();
        $page = (int)$this->request->param('page', 1);
        $limit = (int)$this->request->param('limit', 20);
        $data = $this->repository->lst($uid, $page, $limit);
        $data['unread'] = $this->repository->unread($uid);
        $data['page'] = max(1, $page);
        $data['limit'] = min(50, max(1, $limit));
        return app('json')->success($data);
    }

    /** 未读数（消息 tab 角标；兼容旧 /notice/unread） */
    public function unread()
    {
        return app('json')->success(['count' => $this->repository->unread((int)$this->request->uid())]);
    }

    /** 未读汇总（兼容旧 D-452 /notice/summary） */
    public function summary()
    {
        return app('json')->success(['unread' => $this->repository->unread((int)$this->request->uid())]);
    }

    /** 标记已读：notice_id>0 单条；notice_id=0 全部（兼容旧 D-585 /notice/read） */
    public function read()
    {
        $uid = (int)$this->request->uid();
        $id = (int)$this->request->param('notice_id', 0);
        if ($id <= 0) $id = (int)$this->request->param('id', 0);
        $updated = $this->repository->markRead($uid, $id);
        return app('json')->success([
            'updated' => $updated,
            'notice_id' => $id,
            'unread' => $this->repository->unread($uid),
        ]);
    }

    /** 标记单条已读（兼容旧 D-452 POST /notice/read/:id） */
    public function readById($id)
    {
        $uid = (int)$this->request->uid();
        $id = (int)$id;
        $updated = $this->repository->markRead($uid, $id);
        return app('json')->success([
            'notice_id' => $id,
            'updated' => $updated,
            'unread' => $this->repository->unread($uid),
        ]);
    }

    /** 全部已读（兼容旧 D-452 POST /notice/read-all） */
    public function readAll()
    {
        $uid = (int)$this->request->uid();
        $updated = $this->repository->markRead($uid, 0);
        return app('json')->success(['updated' => $updated, 'unread' => 0]);
    }
}
