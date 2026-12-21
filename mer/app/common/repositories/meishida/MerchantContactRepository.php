<?php

// +----------------------------------------------------------------------
// | 每食达：商户对外联系方式 + 联系行为日志
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MerchantContactRepository
{
    const CONTACT = 'merchant_contact';
    const LOG = 'meishida_contact_log';

    public function get(int $merId): array
    {
        $row = Db::name(self::CONTACT)->where('mer_id', $merId)->find();
        $mer = Db::name('merchant')->where('mer_id', $merId)->field('mer_id,mer_name,mer_phone')->find() ?: [];
        if (!$row) {
            $row = [
                'mer_id' => $merId,
                'contact_phone' => (string)($mer['mer_phone'] ?? ''),
                'contact_wechat' => '',
                'wechat_qr' => '',
                'service_time' => '',
                'is_show' => 1,
            ];
        }
        $row['mer_name'] = (string)($mer['mer_name'] ?? '');
        return $row;
    }

    public function save(int $merId, array $data): array
    {
        $phone = trim((string)($data['contact_phone'] ?? ''));
        $wechat = trim((string)($data['contact_wechat'] ?? ''));
        $qr = trim((string)($data['wechat_qr'] ?? ''));
        $serviceTime = trim((string)($data['service_time'] ?? ''));
        $isShow = (int)($data['is_show'] ?? 1) === 1 ? 1 : 0;

        if ($phone !== '' && !preg_match('/^[0-9+\-\s]{5,30}$/', $phone)) {
            throw new ValidateException('联系电话格式不正确');
        }
        if (mb_strlen($wechat) > 60) throw new ValidateException('微信号过长');
        if (mb_strlen($qr) > 255) throw new ValidateException('二维码地址过长');
        if (mb_strlen($serviceTime) > 100) throw new ValidateException('服务时段过长');

        $now = date('Y-m-d H:i:s');
        $row = [
            'mer_id' => $merId,
            'contact_phone' => $phone,
            'contact_wechat' => $wechat,
            'wechat_qr' => $qr,
            'service_time' => $serviceTime,
            'is_show' => $isShow,
            'update_time' => $now,
        ];
        $exists = Db::name(self::CONTACT)->where('mer_id', $merId)->find();
        if ($exists) {
            Db::name(self::CONTACT)->where('mer_id', $merId)->update($row);
        } else {
            $row['create_time'] = $now;
            Db::name(self::CONTACT)->insert($row);
        }
        return $this->get($merId);
    }

    /** 买家端只读：未展示或无联系方式时返回 available=false */
    public function forBuyer(int $merId): array
    {
        $row = $this->get($merId);
        $available = (int)$row['is_show'] === 1
            && ((string)$row['contact_phone'] !== '' || (string)$row['contact_wechat'] !== '' || (string)$row['wechat_qr'] !== '');
        return [
            'mer_id' => $merId,
            'mer_name' => (string)$row['mer_name'],
            'contact_phone' => $available ? (string)$row['contact_phone'] : '',
            'contact_wechat' => $available ? (string)$row['contact_wechat'] : '',
            'wechat_qr' => $available ? (string)$row['wechat_qr'] : '',
            'service_time' => $available ? (string)$row['service_time'] : '',
            'available' => $available,
        ];
    }

    public function log(int $merId, int $uid, string $scene, string $action, int $orderId, string $ip, string $userAgent): void
    {
        // supply/apply：货源详情「申请查看联系方式」留痕（P0 合规，与买家端同一张日志表）
        $scenes = ['shop', 'detail', 'chat', 'out_of_city', 'order', 'supply'];
        $actions = ['view', 'call', 'copy_wechat', 'show_qr', 'apply'];
        if ($merId <= 0 || !in_array($scene, $scenes, true) || !in_array($action, $actions, true)) return;
        Db::name(self::LOG)->insert([
            'mer_id' => $merId,
            'uid' => $uid,
            'scene' => $scene,
            'action' => $action,
            'order_id' => max(0, $orderId),
            'ip' => $ip,
            'user_agent' => mb_substr($userAgent, 0, 255),
            'create_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /** 买家是否已对该供应商（商户）提交过货源联系申请（货源详情是否可看完整号码） */
    public function hasSupplyApply(int $uid, int $merId): bool
    {
        if ($uid <= 0 || $merId <= 0) return false;
        return (bool)Db::name(self::LOG)
            ->where('mer_id', $merId)->where('uid', $uid)
            ->where('scene', 'supply')->where('action', 'apply')
            ->count();
    }

    public function logs(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::LOG)->alias('l')
            ->leftJoin('merchant m', 'm.mer_id = l.mer_id');
        if (!empty($where['mer_id'])) $query->where('l.mer_id', (int)$where['mer_id']);
        if (!empty($where['uid'])) $query->where('l.uid', (int)$where['uid']);
        if (!empty($where['order_id'])) $query->where('l.order_id', (int)$where['order_id']);
        if (!empty($where['scene'])) $query->where('l.scene', (string)$where['scene']);
        if (!empty($where['action'])) $query->where('l.action', (string)$where['action']);
        if (!empty($where['start_time'])) $query->where('l.create_time', '>=', (string)$where['start_time']);
        if (!empty($where['end_time'])) $query->where('l.create_time', '<=', (string)$where['end_time']);

        $count = (clone $query)->count();
        $list = $query->field('l.*,m.mer_name')
            ->order('l.log_id desc')
            ->page($page, $limit)
            ->select()->toArray();
        return ['count' => $count, 'list' => $list];
    }
}
