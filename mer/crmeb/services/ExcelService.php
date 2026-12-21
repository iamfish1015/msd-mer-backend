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

namespace crmeb\services;

use app\common\dao\merchant\MerchantMemberLevelDao;
use app\common\model\delivery\DeliveryServiceWithdraw;
use app\common\repositories\delivery\DeliveryServiceBillRepository;
use app\common\repositories\delivery\DeliveryServiceWithdrawRepository;
use app\common\repositories\merchant\MerchantMemberStatisticsRepository;
use app\common\repositories\store\order\StoreImportDeliveryRepository;
use app\common\repositories\store\order\StoreOrderProfitsharingRepository;
use app\common\repositories\store\order\StoreOrderRepository;
use app\common\repositories\store\ExcelRepository;
use app\common\repositories\store\order\StoreRefundOrderRepository;
use app\common\repositories\store\StoreActivityRelatedRepository;
use app\common\repositories\system\financial\FinancialRepository;
use app\common\repositories\system\form\FormRepository;
use app\common\repositories\system\merchant\FinancialRecordRepository;
use app\common\repositories\system\merchant\MerchantIntentionRepository;
use app\common\repositories\user\UserBillRepository;
use app\common\repositories\user\UserExtractRepository;
use app\common\repositories\user\UserFieldsRepository;
use app\common\repositories\user\UserInfoRepository;
use app\common\repositories\user\UserLabelRepository;
use app\common\repositories\user\UserRepository;
use app\common\repositories\user\UserVisitRepository;
use think\Exception;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;

class ExcelService
{

    public  $paytype = [0 => '余额', 1 => '微信', 2 => '微信', 3 => '微信', 4 => '支付宝', 5 => '支付宝', 6 => '微信', 7 => '线下支付', 8 => '微信', 9 => '支付宝', 10 => '购物金'];
    public function getAll($data)
    {
        set_time_limit(0);
        ini_set('memory_limit', '-1');
        $this->{$data['type']}($data['where'], $data['excel_id']);
    }

    /**
     * 导出操作
     * @param $id
     * @param $path
     * @param $header
     * @param $title
     * @param array $export
     * @param string $filename
     * @param array $end
     * @param string $suffix
     * @author Qinii
     * @day 3/17/21
     */
    public function export($id, $path, $header, $title, $export = [], $filename = '', $end = [], $suffix = 'xlsx')
    {
        try {
            $_path = SpreadsheetExcelService::instance()
                ->createOrActive($id)
                ->setExcelHeader($header, count($title['mark']) + 2)
                ->setExcelTile($title)
                ->setExcelContent($export)
                ->setExcelEnd($end)
                ->excelSave($filename, $suffix, $path);

            app()->make(ExcelRepository::class)->update($id, [
                'name' => $filename . '.' . $suffix,
                'status' => 1,
                'path' => '/' . $_path
            ]);
        } catch (Exception $exception) {
            app()->make(ExcelRepository::class)->update($id, [
                'name' => $filename . '.' . $suffix,
                'status' => 2,
                'message' => $exception->getMessage()
            ]);
        }
    }

    /**
     * 搜索记录导出
     * @param array $where
     * @param int $id
     * @author xaboy
     * @day 6/10/21
     */
    public function searchLog(array $where, int $page, int $limit)
    {
        $header = ['序号', '用户ID', '用户昵称', '用户类型', '搜索词', '搜索时间', '首次访问时间'];
        $user_type = [
            'h5' => 'H5',
            'wechat' => '公众号',
            'routine' => '小程序',
        ];
        $export = [];
        $title = [];
        $query = app()->make(UserVisitRepository::class)->search($where)->with(['user' => function ($query) {
            $query->field('uid,nickname,avatar,user_type,create_time');
        }]);
        $count = $query->count();
        $logs = $query->page($page, $limit)->select();
        foreach ($logs as $log) {
            $export[] = [
                $log['user_visit_id'],
                $log['user'] ? $log['user']['uid'] : '未登录',
                $log['user'] ? $log['user']['nickname'] : '未知',
                $log['user'] ? ($user_type[$log['user']['user_type']] ?? $log['user']['user_type']) : '未知',
                $log['content'],
                $log['create_time'],
                $log['user'] ? $log['user']['create_time'] : '未知',
            ];
        }
        $filename = '搜索记录_' . date('YmdHis');
        $foot = [];
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }

    /**
     * 导出订单
     * @param array $where
     * @param int $id
     * @author Qinii
     * @day 2020-08-10
     */
    public function order(array $where, int $page, int $limit)
    {
        //订单状态（0：待发货；1：待收货；2：待评价；3：已完成； 9: 拼团中 10:  待付尾款 11:尾款超时未付 -1：已退款）
        $statusType = [0 => '待发货', 1 => '待收货', 2 => '待评价', 3 => '已完成', 9 => '拼团中', 10 => '待付尾款', 11 => '尾款超时未付', -1
        => '已退款'];
        $make = app()->make(StoreOrderRepository::class);
        $status = $where['status'];
        $del = $where['mer_id'] > 0 ? 0 : null;
        unset($where['status']);
        $query = $make->search($where, $del)->where($make->getOrderType($status))->with([
            'orderProduct',
            'merchant' => function ($query) {
                return $query->field('mer_id,mer_name');
            },
            'user',
            'spread',
            'take'
        ])->order('order_id ASC');
        $count = $query->count();
        $list = $query->page($page, $limit)->select()->append(['refund_price']);
        $export = [];
        foreach ($list as $item) {
            $product = [];
            foreach ($item['orderProduct'] as $value) {
                $cartInfo = $value['cart_info'] ?? [];
                $productInfo = $cartInfo['product'] ?? [];
                $productAttr = $cartInfo['productAttr'] ?? [];
                $product[] = [
                    $productInfo['store_name'] ?? '',
                    $productAttr['sku'] ?? '无',
                    $value['product_num'] . ' ' . $value['unit_name'],
                    $productAttr['price'] ?? '',
                    $productAttr['cost'] ?? '',
                    (int)($value['refund_num'] ?? 0),
                ];
            }
            $one = [
                $item['merchant']['mer_name'],
                $item['order_sn'],
                $item['paid'] ? ($statusType[$item['status']] ?? '无') : '未支付',
                $item['order_type'] ? '核销订单' : (($item['is_virtual'] = 4) ? '预约订单':'普通订单'),
                $item['spread']['nickname'] ?? '无',
                $item['user']['nickname'] ?? $item['uid'],
                $product,
                $item['coupon_price'],
                $item['pay_postage'],
                $item['pay_price'],
                $item['refund_price'],
                $item['real_name'],
                $item['user_phone'],
                $item['user_address'] ?: '',
                $item['delivery_id'] ?: '',
                $item['create_time'],
                $this->paytype[$item['pay_type']],
                $item['paid'] ? '已支付' : '未支付',
                $item['take']['city_name'] ?? '',
                $item['remark'] ?: '',
                $item['is_del'] ? '是' : '否',
                json_encode($item['order_extend'] ?? '', JSON_UNESCAPED_UNICODE),
            ];
            $export[] = $one;
        }
        $header = ['商户名称', '订单编号', '订单状态', '订单类型', '推广人', '用户信息', '商品名称', '商品规格', '商品数量', '商品价格', '商品成本价', '退款数量','优惠', '实付邮费(元)', '实付金额(元)', '已退款金额(元)', '收货人', '收货人电话', '收货地址', '物流/电话', '下单时间', '支付方式', '支付状态', '自提点/服务点','商家备注', '是否删除','系统表单信息'];
        $filename = '订单列表_' . date('YmdHis');
        $title = ['订单列表', '导出时间：' . date('Y-m-d H:i:s', time())];
        $foot = '';
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }


    /**
     * 导出订单
     * @param array $where
     * @param int $id
     * @author Qinii
     * @day 2020-08-10
     */
    public function pointsOrder(array $where, int $page, int $limit)
    {
        //订单状态（0：待发货；1：待收货；2：待评价；3：已完成； 9: 拼团中 10:  待付尾款 11:尾款超时未付 -1：已退款）
        $statusType = [0 => '待发货', 1 => '待收货', 2 => '待评价', 3 => '已完成', 9 => '拼团中', 10 => '待付尾款', 11 => '尾款超时未付', -1 => '已退款',];
        $paytype = [0 => '余额', 1 => '微信', 2 => '小程序', 3 => 'H5', 4 => '支付宝', 5 => '支付宝扫码', 6 => '微信扫码', 7 => '线下支付', 8 => '微信扫码枪支付', 9 => '支付宝扫码枪支付', 10 => '购物金'];
        $make = app()->make(StoreOrderRepository::class);
//        $status = $where['status'];
//        unset($where['status']);
        if ($where['status'] == -10) {
            unset($where['status']);
            $where['is_del'] = 1;
        }
        $query = $make->searchAll($where, 0, 1)->with([
            'orderProduct',
            'user',
        ])->order('order_id ASC');
        $count = $query->count();
        $list = $query->page($page, $limit)->select();
        $export = [];
        foreach ($list as $item) {
            $product = [];
            foreach ($item['orderProduct'] as $value) {
                $cartInfo = $value['cart_info'] ?? [];
                $productInfo = $cartInfo['product'] ?? [];
                $productAttr = $cartInfo['productAttr'] ?? [];
                $product[] = [
                    $productInfo['store_name'] ?? '',
                    $productAttr['sku'] ?? '无',
                    $value['product_num'] . ' ' . $value['unit_name'],
                    $productAttr['price'] ?? ''
                ];
            }
            $one = [
                $item['order_sn'],
                $item['is_del'] ? '用户已删除' : ($item['paid'] ? ($statusType[$item['status']] ?? '无') : '未支付'),
                $item['user']['nickname'] ?? $item['uid'],
                $product,
                $item['integral'],
                $item['pay_postage'],
                $value['product_price'],
                $item['real_name'],
                $item['user_phone'],
                $item['user_address'] ?: '',
                $item['delivery_id'] ?: '',
                $item['create_time'],
                $paytype[$item['pay_type']],
                $item['paid'] ? '已支付' : '未支付',
                $item['remark'] ?: '',
                $item['is_system_del'] ? '是' : '否',
            ];
            $export[] = $one;
        }
        $header = ['订单编号', '订单状态', '用户信息', '商品名称', '商品规格', '商品数量', '商品价格', '兑换积分', '实付邮费(元)', '实付金额(元)', '收货人', '收货人电话', '收货地址', '物流/电话', '下单时间', '支付方式', '支付状态', '商家备注', '后台是否删除'];
        $filename = '积分订单列表_' . date('YmdHis');
        $title = ['积分订单列表', '导出时间：' . date('Y-m-d H:i:s', time())];
        $foot = '';
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }


    /**
     * 流水记录导出
     * @param array $where
     * @param int $id
     * @author Qinii
     * @day 2020-08-10
     */
    public function financial(array $where, int $page, int $limit)
    {
        $_key = [
            'mer_accoubts' => '财务对账',
            'sys_accoubts' => '财务对账',
            'refund_order' => '退款订单',
            'brokerage_one' => '一级分佣',
            'brokerage_two' => '二级分佣',
            'refund_brokerage_one' => '返还一级分佣',
            'refund_brokerage_two' => '返还二级分佣',
            'order' => '订单支付',
            'order_platform_coupon' => '平台优惠券补贴',
            'refund_platform_coupon' => '退回平台优惠券',
            'order_svip_coupon' => '付费会员卷',
            'refund_svip_coupon' => '退回付费会员卷',
            'points_order_true' => '积分订单入账',
            'svip' => '支付会员费',
        ];
        $make = app()->make(FinancialRecordRepository::class);
        $query = $make->search($where)->with([
            'merchant',
            'orderInfo',
            'refundOrder',
            'userOrder'
        ]);

        $header = ['商户名称', '交易流水单号', '类型', '总订单号', '订单号/退款单号', '用户名', '用户ID', '交易类型','支付方式','第三方交易单号', '收入/支出', '金额',
            '创建时间'];
        $title = [
            '流水列表',
            '生成时间:' . date('Y-m-d H:i:s', time())
        ];
        $export = [];
        $count = $query->count();
        $list = $query->order('create_time DESC')->page($page, $limit)->select();

        foreach ($list as $v) {
            $wx = (substr($v['order_sn'], 0, 2) === 'wx');
            $orderInfo = $v['orderInfo'] ?? [];
            $groupOrder = $orderInfo['groupOrder'] ?? [];

            $group_order_sn = $wx && $v['financial_type'] != 'svip'
                ? ($groupOrder['group_order_sn'] ?? '')
                : '';
            $paytype = $v['financial_type'] == 'order' && isset($orderInfo['pay_type'])
                ? ($this->paytype[$orderInfo['pay_type']] ?? '')
                : '';
            $transaction_id = $wx
                ? ($orderInfo['transaction_id'] ?? '')
                : '';

            $export[] = [
                $v['merchant']['mer_name'] ?? ($v['mer_id'] ? '未知商户' : '平台'),
                $v['financial_record_sn'],
                $wx ? ($v['financial_type'] == 'svip' ? '付费会员单' : '订单') : '退款单',
                $group_order_sn,
                $v['order_sn'],
                $v['user_info'],
                $v['user_id'],
                $_key[$v['financial_type']],
                $paytype,
                $transaction_id,
                $v['financial_pm'] ? '收入' : '支出',
                ($v['financial_pm'] ? '+ ' : '- ') . $v['number'],
                $v['create_time'],
            ];

        }

        $filename = '流水列表_' . date('YmdHis');
        $foot = [];
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }

    /**
     * 获取待发货订单 发货信息
     * @param array $where
     * @param int $id
     * @author Qinii
     * @day 3/13/21
     */
    public function delivery(array $where, int $page, int $limit)
    {
        $make = app()->make(StoreOrderRepository::class);
        $where['order_type'] = 0;
        $where['is_del'] = 0;
        $where['filter_product'] = 1;
        $query = $make->search($where)->with(['orderProduct'])->order('order_id ASC');
        $header = ['序号', '订单编号', '物流公司', '物流编码', '物流单号', '发货地址', '用户信息', '手机号', '商品信息', '支付时间','用户备注'];
        $title = [
            '批量发货单',
            '生成时间:' . date('Y-m-d H:i:s', time()).   '物流编码在：[ 设置 => 物流公司 ] 菜单中查看',
        ];
        $filename = '批量发货单_' . date('YmdHis');
        $export = [];
        $count = $query->count();
        $data = $query->page($page, $limit)->select();
        foreach ($data as $k => $item) {
            $product = '';
            foreach ($item['orderProduct'] as $value) {
                $product = $product . $value['cart_info']['product']['store_name'] . '【' . $value['cart_info']['productAttr']['sku'] . '】【' . $value['refund_num'] . '】' . PHP_EOL;
            }
            $export[] = [
                $k + 1,
                $item['order_sn'] ?? '',
                '',
                $item['delivery_name'] ?? "",
                $item['delivery_id'] ?? "",
                $item['user_address'] ?? "",
                $item['real_name'] ?? '',
                $item['user_phone'] ?? '',
                $product,
                $item['pay_time'] ?? '',
                $item['mark'] ?? '',
            ];
        }

        $foot = [];
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }

    /**
     * 导出 发货导入记录
     * @param array $where
     * @param int $id
     * @author Qinii
     * @day 3/17/21
     */
    public function importDelivery(array $where, int $page, int $limit)
    {
        $make = app()->make(StoreImportDeliveryRepository::class);
        $query = $make->getSearch($where)->order('create_time ASC');
        $title = [
            '发货记录',
            '生成时间:' . date('Y-m-d H:i:s', time())
        ];
        $header = ['订单编号', '物流公司', '物流单号', '发货状态', '备注'];
        $filename = '发货单记录_' . date('YmdHis');
        $export = [];
        $count = $query->count();
        $data = $query->page($page, $limit)->select();
        foreach ($data as $item) {
            $export[] = [
                $item['order_sn'],
                $item['delivery_name'],
                $item['delivery_id'],
                $item['status'],
                $item['mark'],
            ];
        }
        $foot = [];
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }

    /**
     * 平台/商户 导出日月账单信息
     * @param array $where
     * @param int $id
     * @author Qinii
     * @day 3/25/21
     */
    public function exportFinancial(array $where, int $page, int $limit)
    {
        /*
           order 收入 公共 新订单
           brokerage_one 支出 公共 一级佣金
           brokerage_two 支出 公共 二级佣金
           order_charge 支出 商户 手续费
           order_true 支出 平台 商户入账
           refund_order 支出 公共 退款
           refund_brokerage_one 收入 公共 返还一级佣金
           refund_brokerage_two 收入 公共 返还二级佣金
           refund_charge 收入 商户 返还手续费
           refund_true 收入 平台 商户返还入账
           presell 收入 公共 新订单
           presell_charge 支出 商户 手续费
           presell_true 支出 平台 商户入账
        */

        $financialType = [
            'order' => '订单支付',
            'presell' => '预售订单（尾款）',
            'brokerage_one' => '一级佣金',
            'brokerage_two' => '二级佣金',
            'order_charge' => '手续费',
            'order_true' => '商户入账',
            'refund_order' => '退款',
            'refund_charge' => '返还手续费',
            'refund_true' => '商户返还入账',
            'presell_charge' => '预售订单（手续费）',
            'presell_true' => '商户入账',
            'refund_brokerage_one' => '返还一级佣金',
            'refund_brokerage_two' => '返还二级佣金',
            'mer_presell' => '预售订单（总额）',
            'order_presell' => '预售订单（定金）',
            'refund_platform_coupon' => '退回优惠券补贴',
            'order_platform_coupon' => '优惠券补贴',
            'order_svip_coupon' => '付费会员卷',
            'refund_svip_coupon' => '退回付费会员卷',
            'points_order_true' => '积分订单入账',
            'svip' => '购买付费会员入账',
        ];
        $sys_pm_1 = ['order', 'presell', 'order_charge', 'order_presell', 'presell_charge', 'refund_brokerage_one', 'refund_brokerage_two', 'points_order_true','svip'];
        $mer_pm_1 = ['order', 'presell', 'refund_charge', 'refund_brokerage_one', 'refund_brokerage_two', 'mer_presell', 'order_platform_coupon'];
        $date_ = $where['date'];
        unset($where['date']);
        $make = app()->make(FinancialRecordRepository::class);

        $query = $make->search($where)->with(['orderInfo', 'refundOrder', 'merchant.merchantCategory']);

        if ($where['type'] == 1) {
            $title_ = '日账单';
            $start_date = $date_ . ' 00:00:00';
            $end_date = $date_ . ' 23:59:59';
            $query->whereDay('create_time', $date_);
        } else {
            $title_ = '月账单';
            $start_date = (date('Y-m-01', strtotime($date_)));
            $end_date = date('Y-m-d', strtotime("$start_date +1 month -1 day"));
            $query->whereMonth('create_time', $date_);
        }
        $income = $make->countIncome($where['type'], $where, $date_);
        $expend = $make->countExpend($where['type'], $where, $date_);
        $charge = bcsub($income['number'], $expend['number'], 2);
        $filename = $title_ . '(' . $date_ . ')' . time();
        $export = [];
        $count = $query->count();
        $i = 1;
        //平台
        if (!$where['is_mer']) {
            $header = ['商户类别', '商户分类', '商户名称', '总订单号', '订单编号','支付方式', '交易流水号', '交易时间','第三方交易单号', '对方信息', '交易类型', '收支金额', '备注'];
            $list = $query->page($page, $limit)->order('financial_record_id DESC')->select();
            foreach ($list as $value) {
                $merchant = $value['merchant'] ?? [];
                $merchantCategory = $merchant['merchantCategory'] ?? [];
                $orderInfo = $value['orderInfo'] ?? [];
                $export[] = [
                    $merchant ? (($merchant['is_trader'] ?? 0) ? '自营' : '非自营') : '平台',
                    $merchantCategory['category_name'] ?? '平台',
                    $merchant['mer_name'] ?? '平台',
                    $orderInfo->groupOrder->group_order_sn ?? '无数据',
                    $value['order_sn'],
                    isset($orderInfo['pay_type']) ? ($this->paytype[$orderInfo['pay_type']] ?? '') : '',
                    $value['financial_record_sn'],
                    $value['create_time'],
                    $orderInfo['transaction_id'] ?? '',
                    $value['user_info'],
                    $financialType[$value['financial_type']],
                    (in_array($value['financial_type'], $sys_pm_1) ? '+' : '-') . $value['number'],
                    ''
                ];
            }

            $foot = [
                '合计：平台应入账手续费 ' . $charge,
                '收入合计： ' . '订单支付' . $income['count'] . '笔,' . '实际支付金额共:' . $income['number'] . '元',
                '支出合计： ' . '佣金支出' . $expend['count_brokerage'] . '笔,支出金额：' . $expend['number_brokerage'] . '元；商户入账支出' . $expend['count_order'] . '笔，支出金额：' . $expend['number_order'] . '元；退款手续费' . $expend['count_charge'] . '笔，支出金额' . $expend['number_charge'] .'元；线下商户已收款' .$expend['count_offline']. '笔,金额:'.$expend['number_offline'] . '元；合计支出' . $expend['number'],
            ];
            //商户
        } else {
            $header = ['序号', '总订单号', '子订单编号', '交易流水号', '交易时间','支付方式', '对方信息', '交易类型','第三方交易单号', '收支金额', '备注'];
            $mer_name = '';
            $list = $query->page($page, $limit)->order('financial_record_id DESC')->select();
            foreach ($list as $value) {
                $orderInfo = $value['orderInfo'] ?? [];
                $groupOrder = $orderInfo['groupOrder'] ?? [];
                $merchant = $value['merchant'] ?? [];

                $export[] = [
                    $i,
                    $groupOrder['group_order_sn'] ?? '无数据',
                    $orderInfo['order_sn'] ?? '',
                    $value['financial_record_sn'],
                    $orderInfo['create_time'] ?? '',
                    isset($orderInfo['pay_type']) ? ($this->paytype[$orderInfo['pay_type']] ?? '') : '',
                    $value['user_info'],
                    $financialType[$value['financial_type']],
                    $orderInfo['transaction_id'] ?? '',
                    (in_array($value['financial_type'], $mer_pm_1) ? '+' : '-') . $value['number'],
                    ''
                ];
                $i++;
                $mer_name = $mer_name ?: ($merchant['mer_name'] ?? '');
            }
            $count_brokeage = $expend['count_brokerage'] + $expend['count_refund_brokerage'];
            $number_brokeage = bcsub($expend['number_brokerage'], $expend['number_refund_brokerage'], 2);
            $count_charge = $expend['count_charge'] + $expend['count_order_charge'];
            $number_charge = bcsub($expend['number_order_charge'], $expend['number_charge'], 2);
            $foot = [
                '合计：商户应入金额 ' . $charge,
                '收入合计： ' . '订单支付' . $income['count'] . '笔,' . '实际支付金额共:' . $income['number'] . '元;线下收入' . $income['count_offline'] . '笔,金额:' . $income['number_offline'] . '元',
                '支出合计： ' . '佣金支出' . $count_brokeage . '笔,支出金额：' . $number_brokeage . '元；退款' . $expend['count_refund'] . '笔，支出金额:' . $expend['number_refund'] . '元；平台手续费' . $count_charge . '笔，支出金额：' . $number_charge . '元；合计支出金额：' . $expend['number'] . '元；',
            ];
            $mer_name = '商户名称:' . $mer_name;
        }

        $title = [
            $title_,
            $mer_name ?? '平台',
            '结算账期：【' . $start_date . '】至【' . $end_date . '】',
            '生成时间:' . date('Y-m-d H:i:s', time())
        ];
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }

    /**
     * 退款单导出
     * @param array $where
     * @param int $id
     * @author Qinii
     * @day 6/10/21
     */
    public function refundOrder(array $where, int $page, int $limit)
    {
        $query = app()->make(StoreRefundOrderRepository::class)->search($where)
            ->where('is_system_del', 0)->with([
                'order' => function ($query) {
                    $query->field('order_id,order_sn,activity_type,real_name,user_address');
                },
                'refundProduct.product',
                'user' => function ($query) {
                    $query->field('uid,nickname,phone');
                },
                'merchant' => function ($query) {
                    $query->field('mer_id,mer_name');
                },
            ])->order('create_time DESC');

        $title = [
            '退款订单',
            '生成时间:' . date('Y-m-d H:i:s', time())
        ];
        $header = ['商户名称', '退款单号', '申请时间', '最新更新时间', '退款金额', '退货件量', '退货商品信息', '退款类型', '订单状态', '拒绝理由', '退货人', '退货地址', '相关订单号', '退货物流公司', '退货物流单号', '备注'];
        $filename = '退款订单' . time();

        $status = [
            0 => '待审核',
            1 => '待退货',
            2 => '待收货',
            3 => '已退款',
            4 => '平台介入',
            -1 => '审核未通过',
            -2 => '退款失败',
            -10 => '用户取消',
        ];
        $count = $query->count();
        $data = $query->page($page, $limit)->select()->toArray();

        $export = [];
        foreach ($data as $datum) {
            $product = '';
            foreach ($datum['refundProduct'] as $value) {
                $refundProduct = $value['product'] ?? [];
                $cartInfo = $refundProduct['cart_info'] ?? [];
                $productInfo = $cartInfo['product'] ?? [];
                $product .= '【' . ($productInfo['product_id'] ?? '') . '】' . ($productInfo['store_name'] ?? '') . '*' . ($value['refund_num'] ?? 0) . ($productInfo['unit_name'] ?? '') . PHP_EOL;
            }
            $export[] = [
                $datum['merchant']['mer_name'] ?? '',
                $datum['refund_order_sn'],
                $datum['create_time'],
                $datum['status_time'] ?? ' ',
                $datum['refund_price'],
                $datum['refund_num'],
                $product,
                ($datum['refund_type'] == 1) ? '仅退款' : '退款退货',
                $status[$datum['status']] ?? '',
                $datum['fail_message']?? '',
                $datum['order']['real_name'] ?? '',
                $datum['order']['user_address']?? '',
                $datum['order']['order_sn']?? '',
                $datum['delivery_type']?? '',
                $datum['delivery_id'] ?? '',
                $datum['mark'],
            ];
        }
        $foot = '';
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }

    /**
     * 积分日志导出
     * @param $where
     * @param $id
     * @author Qinii
     * @day 6/10/21
     */
    public function integralLog($where, int $page, int $limit)
    {
        $title = [
            '积分日志',
            '生成时间:' . date('Y-m-d H:i:s', time())
        ];
        $header = ['用户ID', '用户昵称', '积分标题', '变动积分', '当前积分余额', '备注', '时间'];
        $filename = '积分日志' . time();
        $export = [];
        $query = app()->make(UserBillRepository::class)->searchJoin($where)->order('a.create_time DESC');
        $count = $query->count();
        $list = $query->page($page, $limit)->select();
        foreach ($list as $item) {
            $export[] = [
                $item['uid'],
                $item['nickname'],
                $item['title'],
                $item['number'],
                $item['balance'],
                $item['mark'],
                $item['create_time'],
            ];
        }
        $foot = '';
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }

    public function intention($where, int $page, int $limit)
    {
        $title = [
            '申请列表',
            '生成时间:' . date('Y-m-d H:i:s', time())
        ];
        $header = ['商户姓名', '联系方式', '备注', '店铺名称', '店铺分类', '时间'];
        $filename = '申请列表' . time();
        $export = [];
        $query = app()->make(MerchantIntentionRepository::class)->search($where)->with(['merchantCategory', 'merchantType'])->order('a.create_time DESC');
        $count = $query->count();
        $list = $query->page($page, $limit)->select();
        foreach ($list as $item) {
            $export[] = [
                $item['name'],
                $item['phone'],
                $item['mark'],
                $item['mer_name'],
                $item['category_name'],
                $item['create_time'],
            ];
        }
        $foot = '';
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }

    /**
     * 转账记录
     * @param array $where
     * @param int $id
     * @author Qinii
     * @day 9/28/21
     */
    public function financialLog(array $where, int $page, int $limit)
    {
        $title = [
            '转账记录',
            '生成时间:' . date('Y-m-d H:i:s', time())
        ];
        $header = ['商户名称', '申请时间', '转账金额', '到账状态', '审核状态', '拒绝理由', '商户余额', '转账信息'];
        $filename = '转账记录_' . time();
        $export = [];
        $query = app()->make(FinancialRepository::class)->search($where)->with('merchant');
        $count = $query->count();
        $list = $query->page($page, $limit)->select();
        foreach ($list as $item) {
            $account = is_object($item->financial_account) ? $item->financial_account : new \stdClass();
            switch ($item->financial_type) {
                case 1:
                    $acount = '姓名：' . ($account->name ?? '') . PHP_EOL;
                    $acount .= '银行名称：' . ($account->bank ?? '') . PHP_EOL;
                    $acount .= '银行卡号：' . ($account->bank_code ?? '');
                    break;
                case 2:
                    $acount = '姓名：' . ($account->name ?? '') . PHP_EOL;
                    $acount .= '微信号：' . ($account->wechat ?? '') . PHP_EOL;
                    $acount .= '收款二维码地址：' . ($account->wechat_code ?? '');
                    break;
                case 3:
                    $acount = '姓名：' . ($account->name ?? '') . PHP_EOL;
                    $acount .= '支付宝号：' . ($account->alipay ?? '') . PHP_EOL;
                    $acount .= '收款二维码地址：' . ($account->alipay_code ?? '');
                    break;
                default:
                    $acount = '';
            }
            $export[] = [
                $item->merchant->mer_name,
                $item->create_time,
                $item->extract_money,
                $item->financial_status == 1 ? '已转账' : '未转账',
                $item->status == 1 ? '通过' : ($item->status == 0 ? '待审核' : '拒绝'),
                $item->refusal,
                $item->mer_money,
                $acount,
            ];

        }
        $foot = '';
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }

    /**
     * 用户提现申请
     * @param array $where
     * @param int $id
     * @author Qinii
     * @day 9/28/21
     */
    public function extract(array $where, int $page, int $limit)
    {
        $title = [
            '提现申请',
            '生成时间:' . date('Y-m-d H:i:s', time())
        ];
        $type = [
            '银行卡',
            '微信',
            '支付宝',
            '微信零钱',
            '提现到余额'
        ];
        $header = ['用户名', '用户UID', '提现金额', '余额', '审核状态', '拒绝理由', '提现方式', '转账信息'];
        $filename = '提现申请_' . time();
        $path = 'extract';
        $export = [];
        $query = app()->make(UserExtractRepository::class)->search($where)->with(['user' => function ($query) {
            // 关联查询用户信息，只获取 uid, avatar, nickname 三个字段
            $query->field('uid,avatar,nickname');
        }]);;
        $count = $query->count();
        $list = $query->page($page, $limit)->select();
        foreach ($list as $item) {
            $acount = '';
            if ($item->extract_type == 0) {
                $acount .= '银行地址：' . $item->bank_address . PHP_EOL;
                $acount .= '银行卡号：' . $item->bank_code;
            }
            if ($item->extract_type == 1 || $item->extract_type == 3) {
                $acount .= '微信号：' . $item->wechat . PHP_EOL;
                $acount .= '收款二维码地址：' . $item->extract_pic;
            }
            if ($item->extract_type == 2) {
                $acount .= '支付宝号：' . $item->alipay_code . PHP_EOL;
                $acount .= '收款二维码地址：' . $item->extract_pic;
            }
            $export[] = [
                $item->user->nickname,
                $item->uid,
                $item->extract_price,
                $item->balance,
                $item->status == 1 ? '通过' : ($item->status == 0 ? '待审核' : '拒绝'),
                $item->fail_msg,
                $type[$item->extract_type],
                $acount,
            ];
        }
        $foot = '';
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }

    /**
     * 导出配送员提现申请。
     */
    public function deliveryServiceWithdraw(array $where): array
    {
        $data = app()->make(DeliveryServiceWithdrawRepository::class)->getExportList($where);
        $header = [
            '提现单号', '配送员', '配送员手机号', '用户UID', '用户昵称', '提现金额', '状态',
            '收款方式', '收款信息', '打款流水号', '审核说明', '提现备注', '申请时间', '审核时间', '打款时间',
        ];
        $export = [];
        foreach ($data['list'] as $item) {
            $paymentInfo = $item->payment_info;
            if (is_array($paymentInfo)) {
                $paymentInfo = implode(',', array_values($paymentInfo));
            }
            $export[] = [
                $item->withdraw_sn,
                $item->service_name,
                $item->service_phone,
                $item->uid,
                $item->nickname,
                $item->amount,
                DeliveryServiceWithdraw::STATUS_TEXT[(int)$item->status] ?? (string)$item->status,
                DeliveryServiceWithdraw::PAYMENT_METHOD_TEXT[(int)$item->payment_method] ?? (string)$item->payment_method,
                (string)$paymentInfo,
                $item->payment_sn,
                $item->audit_reason,
                $item->remark,
                $item->create_time,
                $item->audit_time,
                $item->pay_time,
            ];
        }

        return [
            'count' => $data['count'],
            'header' => $header,
            'title' => ['平台配送员提现记录', '生成时间:' . date('Y-m-d H:i:s')],
            'export' => $export,
            'foot' => '',
            'filename' => '平台配送员提现记录_' . date('YmdHis'),
        ];
    }

    /**
     * 导出平台配送员资金流水。
     */
    public function deliveryServiceBill(array $where, int $deliveryType): array
    {
        $data = app()->make(DeliveryServiceBillRepository::class)->getManageExportList($where, $deliveryType);
        $header = [
            '流水单号', '配送员', '配送员手机号', '用户UID', '用户昵称', '订单号', '商户ID',
            '流水类型', '收支类型', '金额', '状态', '标题', '备注', '创建时间',
        ];
        $export = [];
        foreach ($data['list'] as $item) {
            $export[] = [
                $item->bill_sn,
                $item->service_name,
                $item->service_phone,
                $item->uid,
                $item->nickname,
                $item->order_sn,
                $item->mer_id,
                DeliveryServiceBillRepository::BILL_TYPE_TEXT[$item->bill_type] ?? (string)$item->bill_type,
                DeliveryServiceBillRepository::PM_TEXT[(int)$item->pm] ?? (string)$item->pm,
                $item->amount,
                DeliveryServiceBillRepository::STATUS_TEXT[(int)$item->status] ?? (string)$item->status,
                $item->title,
                $item->mark,
                $item->create_time,
            ];
        }

        return [
            'count' => $data['count'],
            'header' => $header,
            'title' => ['平台配送员资金流水', '生成时间:' . date('Y-m-d H:i:s')],
            'export' => $export,
            'foot' => '',
            'filename' => '平台配送员资金流水_' . date('YmdHis'),
        ];
    }

    /**
     * 分账管理
     * @param array $where
     * @param int $id
     * @author Qinii
     * @day 9/28/21
     */
    public function profitsharing(array $where, int $page, int $limit)
    {
        $title = [
            '分账明细',
            '生成时间:' . date('Y-m-d H:i:s', time())
        ];
        $header = ['订单编号', '商户名称', '订单类型', '状态', '分账时间', '订单金额'];
        $filename = '分账明细_' . time();
        $export = [];
        $query = app()->make(StoreOrderProfitsharingRepository::class)->search($where)->with('order', 'merchant')->order('create_time DESC');
        $count = $query->count();
        $list = $query->page($page, $limit)->select();
        foreach ($list as $item) {
            $info = '分账金额：' . $item->profitsharing_price . PHP_EOL;
            if (isset($item->profitsharing_price) && $item->profitsharing_price > 0) $info .= '退款金额：' . $item->profitsharing_refund . PHP_EOL;
            $info .= '分账对象：' . ($item->object_name ?: $item->receiver_account) . PHP_EOL;
            $info .= '实际接收方：' . $item->receiver_account . PHP_EOL;
            $info .= '商户保留金额：' . $item->getMerchantPrice();
            $export[] = [
                $item->order->order_sn ?? '',
                $item->merchant->mer_name,
                $item->typeName,
                $item->statusName,
                $item->profitsharing_time,
                $info
            ];
        }
        $foot = '';
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }

    /**
     * 资金记录
     * @param array $where
     * @param int $id
     * @author Qinii
     * @day 9/28/21
     */
    public function bill(array $where, int $page, int $limit)
    {
        $title = [
            '资金记录',
            '生成时间:' . date('Y-m-d H:i:s', time())
        ];
        $header = ['用户ID', '昵称', '金额', '明细类型', '备注', '时间'];
        $filename = '资金记录_' . time();
        $export = [];
        $query = app()->make(UserBillRepository::class)
            ->searchJoin($where)->order('a.create_time DESC');
        $count = $query->count();
        $list = $query->page($page, $limit)->select();
        foreach ($list as $item) {
            $export[] = [
                $item->uid,
                $item->user->nickname ?? '',
                $item->number,
                $item->title,
                $item->mark,
                $item->create_time,
            ];
        }
        $export = array_reverse($export);
        $foot = '';
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }


    /**
     * 导出商户会员客户数据
     */
    public function merchantMemberCustomer(int $merId, array $where, int $page, int $limit): array
    {
        $data = app()->make(MerchantMemberStatisticsRepository::class)->customerList($merId, $where, $page, $limit);
        $levelNames = app()->make(MerchantMemberLevelDao::class)->search()
            ->where('mer_id', $merId)
            ->where('is_del', 0)
            ->column('name', 'level');
        $identityNames = [
            'member' => '会员用户',
            'consumer' => '消费用户',
            'normal' => '普通用户',
        ];
        $export = [];
        foreach ($data['list'] as $item) {
            $export[] = [
                $item['uid'],
                $item['nickname'],
                $item['phone'] ?: '无',
                $identityNames[$item['user_identity']] ?? '未知',
                $levelNames[$item['level']] ?? $item['level'] . '级',
                $item['principal'],
                $item['gift'],
                $item['shopping_credits_balance'],
                (int)$item['freeze_status'] === 1 ? '冻结' : '正常',
                implode('、', $item['label'] ?? []),
                $item['join_time'],
            ];
        }

        return [
            'count' => $data['count'],
            'header' => ['用户ID', '昵称', '手机号码', '用户身份', '会员等级', '本金余额', '赠送余额', '购物金总余额', '冻结状态', '用户标签', '入会时间'],
            'title' => ['会员客户列表', '导出时间：' . date('Y-m-d H:i:s')],
            'export' => $export,
            'foot' => '',
            'filename' => '会员客户列表_' . date('YmdHis'),
        ];
    }

    /**
     * 导出用户数据
     * @param array $where
     * @param int $page
     * @param int $limit
     * @return array
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     *
     * @date 2023/09/27
     * @author yyw
     */
    public function user(array $where, int $page, int $limit, $viewSearch = [])
    {
        $userRepository = app()->make(UserRepository::class);
        $query = $userRepository->search($where, $viewSearch)->with([
            'spread' => function ($query) {
                $query->with([
                    'spread' => function ($query) {
                        $query->field('uid,nickname,spread_uid');
                    }
                ])->field('uid,nickname,spread_uid');
            },
            'member' => function ($query) {
                $query->field('user_brokerage_id,brokerage_level,brokerage_name,brokerage_icon');
            },
            'group', 'getUserFields']);
        $count = $query->count();
        $list = $query->page($page, $limit)->select()->toArray();

        $header = ['用户ID', '昵称', '手机号码', '真实姓名', '性别', '用户账号', '用户生日', '推广员', '用户状态','付费会员','积分','余额','用户地址', '用户等级','成长值', '用户标签', '用户分组', '推广人', '上级推广人', '注册时间', '登录时间', '备注'];
        $filename = '用户列表_' . date('YmdHis');
        $title = ['用户列表', '导出时间：' . date('Y-m-d H:i:s', time())];
        $foot = '';
        $export = [];
        $userLabelRepository = app()->make(UserLabelRepository::class);
        /** @var UserInfoRepository $userInfoRepository */
        $userInfoRepository = app()->make(UserInfoRepository::class);

        $extend_info_fields = [];
        $extend_infos = $userInfoRepository->query(['is_used' => 1, 'is_default' => 0])->order('sort ASC')->select()->toArray();
        foreach ($extend_infos as $extend_info) {
            $header[] = $extend_info['title'];
            $extend_info_fields[$extend_info['field']] = $extend_info;
        }
        foreach ($list as $user) {
            $one = [
                $user['uid'],
                $user['nickname'],
                $user['phone'] ?: '无',
                $user['real_name'] ?: '无',
                ['保密', '男', '女'][$user['sex']] ?? '未知',
                $user['account'] ?: '无',
                $user['birthday'] ?: '无',
                ['否', '是'][$user['is_promoter']] ?? '未知',
                ['禁止', '正常'][$user['status']] ?? '未知',
                ['否', '是'][$user['is_svip'] > 0 ? 1 : 0] ?? '未知',
                $user['integral'],
                $user['now_money'],
                $user['addres'] ?: '无',
                $user['member']['brokerage_name'] ?? '无',
                $user['member_value'],
                count($user['label_id']) ? implode(',', $userLabelRepository->labels($user['label_id'])) : '无',
                $user['group']['group_name'] ?? '无',
                $user['spread']['nickname'] ?? '无',
                $user['spread']['spread']['nickname'] ?? '无',
                $user['create_time'],
                $user['last_time'],
                $user['mark'] ?: '无',
            ];
            foreach ($extend_info_fields as $field => $extend_info) {
                if (!empty($user['getUserFields'][$field])) {
                    if ($extend_info['type'] == 'radio') {
                        $one[] = $extend_info['content'][$user['getUserFields'][$field]];
                    } else {
                        $one[] = $user['getUserFields'][$field];
                    }
                } else {
                    $one[] = '无';
                }

            }
            $export[] = $one;
        }
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }

    /**
     *  导出用户提交的表单信息
     * @param $header
     * @param $info
     * @param $where
     * @param $page
     * @param $limit
     * @return array
     * @author Qinii
     * @day 2023/10/9
     */
    public function userForm($header, $info, $where, $page, $limit)
    {
        $storeActivityRelatedRepository = app()->make(StoreActivityRelatedRepository::class);
        $filename = '活动信息列表_' . date('YmdHis');
        $title = ['活动信息列表', '导出时间：' . date('Y-m-d H:i:s', time())];
        $foot = '';
        $export = [];
        $data = $storeActivityRelatedRepository->getList($where, $page, $limit);
        $count = $data['count'];
        //'活动名称','用户ID', '昵称', '手机号码'
        foreach ($data['list']->toArray() as $datum) {
            $_export = [
                $datum['activity']['activity_id'] ?? '',
                $datum['activity']['activity_name'] ?? '',
                $datum['uid'] ?? '0',
                $datum['nickname'] ?? '无',
                $datum['phone'] ?? '无',
            ];
            foreach ($info as $key) {
                $line_data = $datum['value'][$key] ?? '';
                if (is_array($line_data)) {
                    $line_data = implode(',', $line_data);
                }
                array_push($_export, $line_data);
            }
            $_export[] = $datum['create_time'];
            $export[] = $_export;
        }
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }

    public function userFormLst($where, $page, $limit)
    {
        $storeActivityRelatedRepository = app()->make(storeActivityRelatedRepository::class);
        $query = $storeActivityRelatedRepository->search($where)->with([
            'user' => function ($query) {
                $query->field('uid,nickname,avatar,phone');
            }
        ]);
        $count = $query->count();
        $list = $query->order('id DESC')->page($page, $limit)->select();
        $cache_key = json_encode($where);
        $keys = $list[0]['keys'] ?? [];
        if (!$header = Cache::get($cache_key)) {
            $header = ['用户昵称/ID', '手机号'];
            if ($keys) {
                foreach ($keys as $key) {
                    $header[] = $key['label'];
                }
            }
            $header[] = '创建时间';
            Cache::set($cache_key, $header, 1800);
        }

        $export = [];
        foreach ($list as $item) {
            $_export = [
                $item['nickname'] . '/' . $item['uid'],
                $item['phone'],
            ];
            foreach ($keys as $key) {
                $line_data = $item['value'][$key['key']] ?? '';
                if (is_array($line_data)) {
                    $line_data = implode('-', $line_data);
                }
                array_push($_export, $line_data);
            }
            array_push($_export, $item['create_time']);
            $export[] = $_export;
        }

        $filename = '活动记录列表_' . date('YmdHis');
        $title = ['活动记录列表', '导出时间：' . date('Y-m-d H:i:s', time())];
        $foot = '';
        return compact('count', 'header', 'title', 'export', 'foot', 'filename');
    }
}
