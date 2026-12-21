<?php
// +----------------------------------------------------------------------
// | 每食达：平台后台公告发布（D-591）
// | 路由：/sys/meishida/notice/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\services\meishida\NoticeCenterService;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class Notice extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function lst()
    {
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = min(50, max(1, (int)$this->request->param('limit', 20)));
        $count = (int)Db::name('meishida_notice_publish')->count();
        $rows = Db::name('meishida_notice_publish')->order('publish_id DESC')
            ->page($page, $limit)->select()->toArray();
        $typeMap = ['system' => '系统公告', 'activity' => '活动通知'];
        $audMap = ['all' => '全部用户', 'uid' => '指定用户'];
        $list = [];
        foreach ($rows as $r) {
            $list[] = [
                'publish_id' => (int)$r['publish_id'],
                'title' => (string)$r['title'],
                'type' => (string)$r['type'],
                'type_text' => $typeMap[$r['type']] ?? '公告',
                'audience' => (string)$r['audience'],
                'audience_text' => $audMap[$r['audience']] ?? '全部用户',
                'target_uid' => (int)$r['target_uid'],
                'user_count' => (int)$r['user_count'],
                'link' => (string)$r['link'],
                'create_time' => (string)$r['create_time'],
            ];
        }
        return app('json')->success(['count' => $count, 'list' => $list]);
    }

    public function create()
    {
        $title = trim((string)$this->request->param('title', ''));
        $content = trim((string)$this->request->param('content', ''));
        $type = (string)$this->request->param('type', 'system');
        $audience = (string)$this->request->param('audience', 'all');
        $targetUid = (int)$this->request->param('target_uid', 0);
        $link = trim((string)$this->request->param('link', ''));

        if ($title === '') return app('json')->fail('请填写公告标题');
        if (mb_strlen($title) > 100) return app('json')->fail('公告标题不能超过 100 字');
        if ($content === '') return app('json')->fail('请填写公告内容');
        if (mb_strlen($content) > 500) return app('json')->fail('公告内容不能超过 500 字');
        if (!in_array($type, ['system', 'activity'], true)) $type = 'system';
        if (!in_array($audience, ['all', 'uid'], true)) $audience = 'all';
        if ($audience === 'uid' && $targetUid <= 0) return app('json')->fail('请填写目标用户 UID');
        if ($link !== '' && strpos($link, '/') !== 0) $link = '/' . $link;

        $service = app()->make(NoticeCenterService::class);
        $count = 0;
        if ($audience === 'uid') {
            $service->push($targetUid, $type, $title, $content, $link);
            $count = 1;
        } else {
            $count = $service->publishAll($title, $content, $type, $link);
        }

        Db::name('meishida_notice_publish')->insert([
            'admin_id' => (int)$this->request->adminId(),
            'title' => mb_substr($title, 0, 100),
            'type' => $type,
            'content' => mb_substr($content, 0, 500),
            'link' => mb_substr($link, 0, 255),
            'audience' => $audience,
            'target_uid' => $audience === 'uid' ? $targetUid : 0,
            'user_count' => $count,
            'create_time' => date('Y-m-d H:i:s'),
        ]);

        return app('json')->success(['count' => $count], '发布成功，已发送 ' . $count . ' 人');
    }

    // ---------------------------------------------------------------------
    // P0-b：平台待办（v2 通知通道 platform 的落库载体，receiver_type='platform'）
    // 数据来源：eb_meishida_notice（NoticeDispatchService 第 6 步必发写入）
    // 权限：沿用本路由的 AdminAuthMiddleware；只看当前登录管理员的待办（uid=admin_id）
    // ---------------------------------------------------------------------

    /** 待办列表 */
    public function todoLst()
    {
        $adminId = (int)$this->request->adminId();
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = min(50, max(1, (int)$this->request->param('limit', 20)));
        $onlyUnread = (int)$this->request->param('unread', 0) === 1;
        if ($adminId <= 0) return app('json')->fail('请先登录');
        try {
            $base = function () use ($adminId, $onlyUnread) {
                $q = Db::name('meishida_notice')->where('receiver_type', 'platform')->where('uid', $adminId);
                if ($onlyUnread) $q->where('is_read', 0);
                return $q;
            };
            $count = (int)$base()->count();
            $rows = $base()->order('notice_id DESC')->page($page, $limit)->select()->toArray();
        } catch (\Throwable $e) {
            return app('json')->success(['count' => 0, 'unread' => 0, 'list' => [], 'not_ready' => true]);
        }
        $list = [];
        foreach ($rows as $r) {
            $list[] = [
                'notice_id' => (int)$r['notice_id'],
                'event_key' => (string)($r['event_key'] ?? ''),
                'category' => (string)($r['category'] ?? 'system'),
                'title' => (string)$r['title'],
                'content' => (string)$r['content'],
                'link' => (string)($r['link'] ?? ''),
                'biz_type' => (string)($r['biz_type'] ?? ''),
                'biz_id' => (string)($r['biz_id'] ?? ''),
                'priority' => (int)($r['priority'] ?? 1),
                'is_read' => (int)$r['is_read'],
                'create_time' => (string)$r['create_time'],
            ];
        }
        return app('json')->success(['count' => $count, 'unread' => (int)$this->todoUnread($adminId), 'list' => $list]);
    }

    /** 待办未读数（红点） */
    public function todoCount()
    {
        $adminId = (int)$this->request->adminId();
        if ($adminId <= 0) return app('json')->fail('请先登录');
        return app('json')->success([
            'unread' => $this->todoUnread($adminId),
            'enabled' => $this->todoChannelEnabled(),
        ]);
    }

    /** 待办已读（notice_id=0 表示全部已读） */
    public function todoRead()
    {
        $adminId = (int)$this->request->adminId();
        if ($adminId <= 0) return app('json')->fail('请先登录');
        $noticeId = (int)$this->request->param('notice_id', 0);
        try {
            $q = Db::name('meishida_notice')->where('receiver_type', 'platform')->where('uid', $adminId);
            if ($noticeId > 0) $q->where('notice_id', $noticeId);
            $q->update(['is_read' => 1, 'read_at' => date('Y-m-d H:i:s')]);
        } catch (\Throwable $e) {
            return app('json')->fail('标记已读失败：' . mb_substr($e->getMessage(), 0, 80));
        }
        return app('json')->success(['unread' => $this->todoUnread($adminId)]);
    }

    protected function todoUnread(int $adminId): int
    {
        if ($adminId <= 0) return 0;
        try {
            return (int)Db::name('meishida_notice')
                ->where('receiver_type', 'platform')->where('uid', $adminId)->where('is_read', 0)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /** 后台待办通道开关（msd_notify_v2_platform_todo_send） */
    protected function todoChannelEnabled(): bool
    {
        try {
            $v = Db::name('system_config_value')->where('config_key', 'msd_notify_v2_platform_todo_send')->where('mer_id', 0)->value('value');
            return (string)$v === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }
}
