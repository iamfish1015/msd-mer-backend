<?php

// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------


namespace app\common\model\store\order;

use app\common\model\BaseModel;
use app\common\model\system\merchant\Merchant;
use app\common\model\user\User;
use think\exception\ValidateException;

class StoreOrderProfitsharing extends BaseModel
{

    const TYPE_NAME = ['order' => '订单支付', 'presell' => '尾款支付'];

    const STATUS_NAME = [2 => '分账中', 1 => '已分账', 0 => '待分账',  -1 => '已退款', -2 => '退款失败'];

    public static function tablePk(): string
    {
        return 'profitsharing_id';
    }

    public static function tableName(): string
    {
        return 'store_order_profitsharing';
    }

    public function getTypeNameAttr()
    {
        return self::TYPE_NAME[$this->getAttr('type')];
    }

    public function getStatusNameAttr()
    {
        return self::STATUS_NAME[$this->status];
    }

    public function order()
    {
        return $this->hasOne(StoreOrder::class, 'order_id', 'order_id');
    }

    public function merchant()
    {
        return $this->hasOne(Merchant::class, 'mer_id', 'mer_id');
    }

    public function getProfitsharingParmas($is_combine)
    {
        $order = $this->order;
        $merchantModel = $this->merchant;
        $receivers = [];
        foreach ($this->profitsharingRows() as $row) {
            if (
                (string)$row->object_type === 'brokerage'
                && (int)$row->object_id > 0
                && trim((string)$row->object_name) === ''
            ) {
                $realName = trim((string)User::getDB()
                    ->where('uid', (int)$row->object_id)
                    ->value('real_name'));
                if ($realName !== '') {
                    $row->object_name = $realName;
                    $row->save();
                }
            }

            $amount = bcsub((string)$row->profitsharing_price, (string)$row->profitsharing_refund, 2);
            if (bccomp($amount, '0', 2) <= 0) {
                continue;
            }

            $receiverType = trim((string)$row->receiver_type);
            $receiverAccount = trim((string)$row->receiver_account);
            if ($receiverType === 'MERCHANT_ID' && trim((string)systemConfig('wechat_service_merid')) === '') {
                throw new ValidateException('微信平台商户号未配置，无法发起平台分账');
            }
            if ($receiverType === '' || $receiverAccount === '') {
                throw new ValidateException(sprintf(
                    '分账接收方信息不完整：记录 %d 缺少接收方类型或账号',
                    (int)$row->profitsharing_id
                ));
            }

            $key = $receiverType . ':' . $receiverAccount;
            $description = match ((string)$row->object_type) {
                'delivery_service' => '订单配送费',
                'brokerage' => '订单推广佣金',
                default => '平台分账',
            };
            if (!isset($receivers[$key])) {
                $receivers[$key] = [
                    'type' => $receiverType,
                    'account' => $receiverAccount,
                    'amount' => 0,
                    'description' => $description,
                    'name' => (string)$row->receiver_name,
                ];
            }
            $receivers[$key]['amount'] += (int)bcmul($amount, '100', 0);
            if ($receivers[$key]['name'] === '' && $row->receiver_name) {
                $receivers[$key]['name'] = (string)$row->receiver_name;
            }
        }

        return [
            'transaction_id' => $this->transaction_id,
            // 收付通使用 sub_mchid；服务商普通支付使用 applyment_id。
            // 收付通单子降级为服务商普通支付时，wechat_service_tool=0，
            // 此时仍应使用商户 sub_mchid，而不是不存在的 applyment_id。
            'sub_mchid' => $is_combine == 1
                ? (string)($merchantModel->sub_mchid ?? '')
                : ((int)systemConfig('wechat_service_tool') === 1
                    ? (string)($merchantModel->applyment_id ?? '')
                    : (string)($merchantModel->sub_mchid ?? '')),
            'out_order_no' => $this->profitsharing_sn,
            'account' => (int)($order->pay_type ?? 0) === 2 ? 'routine' : 'default',
            'receivers' => array_values($receivers),
        ];
    }

    /** 获取同一次微信分账请求的全部对象记录。 */
    public function profitsharingRows()
    {
        $query = self::getDB()->order('profitsharing_id ASC');
        if ((string)$this->profitsharing_sn !== '') {
            $query->where('profitsharing_sn', $this->profitsharing_sn);
        } else {
            $query->where('profitsharing_id', $this->profitsharing_id);
        }
        $rows = $query->select();
        return count($rows) > 0 ? $rows : [$this];
    }

    /** 获取本次分账尚需分出的金额。 */
    public function getProfitsharingAmount(): string
    {
        $amount = '0.00';
        foreach ($this->profitsharingRows() as $row) {
            $remaining = bcsub((string)$row->profitsharing_price, (string)$row->profitsharing_refund, 2);
            if (bccomp($remaining, '0', 2) > 0) {
                $amount = bcadd($amount, $remaining, 2);
            }
        }
        return $amount;
    }

    /** 获取订单分账后商户保留的原始金额。 */
    public function getMerchantPrice(): string
    {
        $order = $this->order;
        if (!$order) {
            return '0.00';
        }
        // 使用原始分账金额计算订单初始的商户留存金额，避免退款后按剩余金额重复计算。
        $profitsharingPrice = '0.00';
        foreach ($this->profitsharingRows() as $row) {
            $profitsharingPrice = bcadd($profitsharingPrice, (string)$row->profitsharing_price, 2);
        }
        $merchantPrice = bcsub((string)$order->pay_price, $profitsharingPrice, 2);
        return bccomp($merchantPrice, '0', 2) > 0 ? $merchantPrice : '0.00';
    }

    public function getProfitsharingFinishParmas($is_combine)
    {
        $merchant = $this->merchant;
        return [
            'sub_mchid' => $is_combine == 1
                ? (string)($merchant->sub_mchid ?? '')
                : ((int)systemConfig('wechat_service_tool') === 1
                    ? (string)($merchant->applyment_id ?? '')
                    : (string)($merchant->sub_mchid ?? '')),
            'transaction_id' => $this->transaction_id,
            'out_order_no' => $this->profitsharing_sn,
            'account' => (int)($this->order->pay_type ?? 0) === 2 ? 'routine' : 'default',
            'description' => '订单分账',
        ];
    }
}
