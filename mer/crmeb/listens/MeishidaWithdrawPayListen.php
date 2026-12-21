<?php
// +----------------------------------------------------------------------
// | 每食达二开：微信商家转账回调写入提现单（D-629）
// +----------------------------------------------------------------------

namespace crmeb\listens;

use app\common\repositories\meishida\MeishidaWithdrawRepository;
use crmeb\interfaces\ListenerInterface;

class MeishidaWithdrawPayListen implements ListenerInterface
{
    public function handle($data): void
    {
        $notify = $data['data'] ?? $data;
        if (!is_array($notify)) return;
        $outBillNo = (string)($notify['out_bill_no'] ?? '');
        $state = (string)($notify['state'] ?? '');
        if ($outBillNo === '' || $state === '') return;
        app()->make(MeishidaWithdrawRepository::class)->syncPayState($outBillNo, $state, $notify);
    }
}
