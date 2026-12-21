<?php
// +----------------------------------------------------------------------
// | 每食达 B3：买家签收 / 轨迹（B6）
// | OWNER: b3-be-flow-b
// | 路由：POST /api/meishida/logistics/sign、GET /api/meishida/logistics/trace
// | 鉴权：UserTokenMiddleware（登录用户）；平台代签可带平台操作员头（X-Operator-No/Pin，role=platform）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\logistics\LogisticsAuthService;
use app\common\services\meishida\logistics\LogisticsConfigService;
use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use app\common\services\meishida\logistics\LogisticsResponse;
use app\common\repositories\meishida\LogisticsTraceRepository;
use app\common\services\meishida\logistics\LogisticsStateService;
use app\common\services\meishida\logistics\QrService;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class LogisticsBuyerController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /**
     * 签收（正常/异常签收）
     * 入参：{qrContent?, orderSn?, orderId?, signType:'scan'|'confirm'|'exception', photos?:[], exception?:{type,description,evidence}, operatorNo?}
     * 出参：{nodeId,orderSn,signedAt,afterSale:{windowHours:48,deadline},orderStatus:2,verifyTime,logisticsStatus:'signed',signType,alreadyDone,exception,legacySigned}
     * 说明：
     *   - scan：必须带 qrContent（signQr / 单据码，QrService::verify 验签，不要求与库内旧 payload 一致）；
     *   - confirm：可不带 qrContent，须带 orderSn 或 orderId；
     *   - exception：异常签收（shortage/damaged/temp/wrong_item）→ 写 signed + status=2 + 异常单（冻结）；拒收不走本接口。
     */
    public function sign()
    {
        try {
            app()->make(LogisticsConfigService::class)->requireEnabled();
            $input = $this->request->param();
            /** @var LogisticsAuthService $auth */
            $auth = app()->make(LogisticsAuthService::class);
            /** @var QrService $qr */
            $qr = app()->make(QrService::class);

            $qrContent = trim((string)($input['qrContent'] ?? ''));
            $orderSn = '';
            if ($qrContent !== '') {
                $info = $qr->verify($qrContent);
                if ($info['type'] === 'batch') {
                    throw new LogisticsException(LogisticsErrorCode::QR_INVALID, '签收请扫订单码/签收码，不支持批次码');
                }
                if ($info['type'] === 'order') {
                    $orderSn = (string)$info['bizId'];
                } else {
                    $tag = Db::name('msd_logistics_tag')->where('tag_no', $info['bizId'])->find();
                    if (!$tag) {
                        throw new LogisticsException(LogisticsErrorCode::TAG_NOT_FOUND, '标签未登记（订单尚未打单）');
                    }
                    $orderSn = (string)$tag['order_sn'];
                }
            }
            if ($orderSn === '') {
                $orderSn = trim((string)($input['orderSn'] ?? ($input['order_sn'] ?? '')));
            }
            if ($orderSn === '' && !empty($input['orderId'])) {
                $orderSn = (string)Db::name('store_order')->where('order_id', (int)$input['orderId'])->value('order_sn');
            }
            if ($orderSn === '') {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少订单标识（扫码签收请传 qrContent；确认签收请传 orderSn 或 orderId）');
            }

            // 操作人：带平台操作员头 → 平台代签；否则当前登录用户=买家
            $opNo = trim((string)$this->request->header('x-operator-no', ''));
            if ($opNo !== '') {
                $op = $auth->operator(['platform']);
                $actor = [
                    'role' => 'platform',
                    'uid' => (int)$op['uid'],
                    'operator_no' => (string)$op['operator_no'],
                    'name' => (string)$op['name'],
                    'org' => (string)($op['org'] ?? ''),
                    'operator' => $op,
                ];
            } else {
                $uid = $auth->tokenUid();
                if ($uid <= 0) {
                    throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '请先登录');
                }
                $actor = ['role' => 'buyer', 'uid' => $uid];
            }

            $data = app()->make(LogisticsStateService::class)->onSigned($orderSn, [
                'input' => $input,
                'actor' => $actor,
            ]);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'sign');
        }
    }

    /**
     * 轨迹：?orderSn=...（买家本人/本商户/履约操作员/平台）
     * 数据权限与脱敏在 LogisticsTraceRepository 内二次校验；旧订单回退旧轨迹（legacy=true + legacyTrack）。
     */
    public function trace()
    {
        try {
            $orderSn = trim((string)$this->request->param('orderSn', $this->request->param('order_sn', '')));
            if ($orderSn === '') {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 orderSn', ['field' => 'orderSn']);
            }
            /** @var LogisticsAuthService $auth */
            $auth = app()->make(LogisticsAuthService::class);
            $opNo = trim((string)$this->request->header('x-operator-no', ''));
            if ($opNo !== '') {
                $op = $auth->operator(['warehouse', 'courier', 'platform']);
                $role = (string)$op['role'];
                $viewer = [
                    'uid' => (int)$op['uid'],
                    'role' => $role,
                    'mer_id' => 0,
                    'station_code' => (string)($op['station_code'] ?? ''),
                    'mask_phone' => $role !== 'platform',
                    'can_see_receipt' => in_array($role, ['warehouse', 'platform'], true),
                    'can_see_settle' => $role === 'platform',
                    'can_see_full_phone' => $role === 'platform',
                    'operator' => $op,
                ];
            } else {
                $uid = $auth->tokenUid();
                if ($uid <= 0) {
                    throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '请先登录');
                }
                $order = Db::name('store_order')->where('order_sn', $orderSn)
                    ->field('order_id,order_sn,uid,mer_id')->find();
                if (!$order) {
                    throw new LogisticsException(LogisticsErrorCode::ORDER_NOT_FOUND, '订单不存在：' . $orderSn, ['orderSn' => $orderSn]);
                }
                if ((int)$order['uid'] === $uid) {
                    $viewer = [
                        'uid' => $uid,
                        'role' => 'buyer',
                        'mer_id' => 0,
                        'mask_phone' => true,
                        'can_see_receipt' => false,
                        'can_see_settle' => false,
                        'can_see_full_phone' => false,
                    ];
                } else {
                    $staff = Db::name('meishida_merchant_staff')->where('uid', $uid)
                        ->where('mer_id', (int)$order['mer_id'])->where('is_del', 0)->find();
                    if ($staff) {
                        $viewer = [
                            'uid' => $uid,
                            'role' => 'merchant',
                            'mer_id' => (int)$order['mer_id'],
                            'mask_phone' => true,
                            'can_see_receipt' => false,
                            'can_see_settle' => false,
                            'can_see_full_phone' => false,
                        ];
                    } else {
                        $anyStaff = (int)Db::name('meishida_merchant_staff')->where('uid', $uid)->where('is_del', 0)->count();
                        if ($anyStaff > 0) {
                            throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '只能查看本商户订单', ['orderSn' => $orderSn]);
                        }
                        throw new LogisticsException(LogisticsErrorCode::SIGN_NOT_OWNER, '只能查看本人订单', ['orderSn' => $orderSn]);
                    }
                }
            }
            $data = app()->make(LogisticsTraceRepository::class)->trace($orderSn, $viewer);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'trace');
        }
    }
}
