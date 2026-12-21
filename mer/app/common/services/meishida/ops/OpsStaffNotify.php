<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 派单/审批 通知（骨架）
// | 状态：**未部署**
// | 现状（诚实口径）：
// |   · 站内通知表/订阅消息模板在生产已有（V5 通知体系），但「骑手端 App 推送」没有核实的接口；
// |   · 本类只做「事件 → 一条待发通知记录」的组装，发送动作打 TODO，并写日志便于对账；
// |   · 绝不在这里拼微信 access_token / 短信签名（凭据不进代码）。
// | 事件：dispatch（派单给配送员）/ audit_approve / audit_reject / status_off
// +----------------------------------------------------------------------

namespace app\common\services\meishida\ops;

use think\facade\Log;

class OpsStaffNotify
{
    const EVENTS = ['dispatch', 'audit_approve', 'audit_reject', 'status_off'];

    /**
     * 组装并「落一条待发通知」
     * @param string $event dispatch|audit_approve|audit_reject|status_off
     * @param array  $staff 人员行（至少 staff_id/staff_no/staff_name/uid）
     * @param array  $extra 事件附加（batch_no/orders/remark 等）
     * @return array 组装结果（前端不直接用；给日志/联调用）
     */
    public function notify(string $event, array $staff, array $extra = []): array
    {
        if (!in_array($event, self::EVENTS, true)) {
            $event = 'dispatch';
        }
        $payload = [
            'event' => $event,
            'staff_id' => (int)($staff['staff_id'] ?? 0),
            'staff_no' => (string)($staff['staff_no'] ?? ''),
            'staff_name_masked' => OpsStaffData::maskName((string)($staff['staff_name'] ?? '')),
            'uid' => (int)($staff['uid'] ?? 0),
            'title' => $this->title($event),
            'content' => $this->content($event, $staff, $extra),
            'extra' => [
                'batch_no' => (string)($extra['batch_no'] ?? ''),
                'order_cnt' => (int)($extra['order_cnt'] ?? 0),
                'remark' => (string)($extra['remark'] ?? ''),
            ],
            'queued_at' => date('Y-m-d H:i:s'),
            'sent' => false,
            'channel' => 'todo:wechat_subscribe',
        ];

        try {
            // TODO(窗口确认 G-12)：接入通知仓库（站内通知/订阅消息模板）后，把下面这行换成
            //   app()->make(NoticeRepository::class)->push($payload['uid'], 'ops_staff', $payload)
            // 现网没有核实过该仓库方法签名，先只落日志，避免部署当天「类不存在」500。
            Log::info('[v59-ops-staff-notify] ' . json_encode($payload, JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            // 通知失败不影响派单主流程
        }

        return $payload;
    }

    private function title(string $event): string
    {
        switch ($event) {
            case 'audit_approve':
                return '配送员申请已通过';
            case 'audit_reject':
                return '配送员申请未通过';
            case 'status_off':
                return '账号已停用';
            default:
                return '您有新的配送任务';
        }
    }

    private function content(string $event, array $staff, array $extra): string
    {
        $name = (string)($staff['staff_name'] ?? '');
        switch ($event) {
            case 'audit_approve':
                return $name . ' 的平台审批已通过，可以开始接单。';
            case 'audit_reject':
                return $name . ' 的申请未通过：' . ((string)($extra['remark'] ?? '') !== '' ? (string)$extra['remark'] : '请补充材料后重新提交');
            case 'status_off':
                return $name . ' 的账号已停用，如有疑问请联系平台运营。';
            default:
                $batch = (string)($extra['batch_no'] ?? '');
                $cnt = (int)($extra['order_cnt'] ?? 0);
                return '批次 ' . ($batch !== '' ? $batch : '—') . ' 已派给您，共 ' . $cnt . ' 单，请及时接单出库。';
        }
    }
}
