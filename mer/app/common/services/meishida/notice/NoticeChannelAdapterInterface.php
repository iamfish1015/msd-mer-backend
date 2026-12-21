<?php
// +----------------------------------------------------------------------
// | 每食达二开：通知通道适配器接口（P0 · 1.0.267）
// | send() 返回：['status'=>string,'errcode'=>int,'error'=>string,'payload'=>array]
// | 约定：适配器内部必须吞掉异常（或抛出由 NoticeDispatchService 统一兜底），
// |       绝不阻断业务主流程；payload 只放脱敏摘要（禁止手机号/openid/证件号）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\notice;

interface NoticeChannelAdapterInterface
{
    /** 通道标识：subscribe / sms / platform / popup */
    public function channel(): string;

    /**
     * @param array $event    事件字典行（normalize 后）
     * @param array $receiver ['type'=>'user'|'platform','uid'=>int,'mer_id'=>int,'account'=>string]
     * @param array $ctx      事件变量（模板白名单内）
     * @param string $dedupeKey 幂等键（含 receiver 后缀）
     * @param string $bizId   业务 ID
     * @return array{status:string,errcode:int,error:string,payload:array}
     */
    public function send(array $event, array $receiver, array $ctx, string $dedupeKey, string $bizId): array;
}
