<?php
// +----------------------------------------------------------------------
// | 每食达 B3：网点/配送员送达扫码（B6）
// | OWNER: b3-be-flow-b
// | 路由：POST /api/meishida/logistics/deliver
// | 入参：{qrContent,photos:[],location:{lat,lng},receiverName?,receiverPhone?,temperature?,deliveredAt?}
// | 出参：{nodeId,orderSn,deliveredAt,onTime,deadline,signQr,logisticsStatus:'delivered',alreadyDone,warnings}
// | 说明：先扫码层 assert（验签+与库一致性），再 onDelivered；未交接 409、缺照片/定位 422、超时 overdue 不冻结。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\logistics\LogisticsAuthService;
use app\common\services\meishida\logistics\LogisticsConfigService;
use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use app\common\services\meishida\logistics\LogisticsResponse;
use app\common\services\meishida\logistics\LogisticsStateService;
use app\common\services\meishida\logistics\QrService;
use crmeb\basic\BaseController;
use think\App;

class LogisticsCourierController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 送达扫码（courier 操作员；照片+定位必填；超时 overdue 不冻结） */
    public function deliver()
    {
        try {
            app()->make(LogisticsConfigService::class)->requireEnabled();
            /** @var LogisticsAuthService $auth */
            $auth = app()->make(LogisticsAuthService::class);
            $op = $auth->operator(['courier', 'platform'], true);
            $input = $this->request->param();
            $qrContent = trim((string)($input['qrContent'] ?? ''));
            if ($qrContent === '') {
                throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '缺少 qrContent（送达请扫单据码）', ['field' => 'qrContent']);
            }
            /** @var QrService $qr */
            $qr = app()->make(QrService::class);
            try {
                $info = $qr->assert($qrContent, 'order');
            } catch (LogisticsException $e) {
                if ($e->getErrCode() === LogisticsErrorCode::TAG_NOT_FOUND) {
                    throw new LogisticsException(
                        LogisticsErrorCode::NODE_OUT_OF_ORDER,
                        '订单尚未打单/交邮政，不能送达',
                        ['currentStatus' => '', 'requiredStatus' => ['handed', 'delivering']]
                    );
                }
                throw $e;
            }
            $orderSn = (string)($info['orderSn'] ?? '');
            if ($orderSn === '') $orderSn = (string)($info['bizId'] ?? '');
            $data = app()->make(LogisticsStateService::class)->onDelivered($orderSn, [
                'input' => $input,
                'operator' => $op,
                'role' => (string)($op['role'] ?? 'courier'),
            ]);
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'deliver');
        }
    }
}
