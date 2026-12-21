<?php
// +----------------------------------------------------------------------
// | 每食达 B3：操作员列表（仓/网点共享手机）
// | OWNER: b3-be-core
// | 路由：GET /api/meishida/logistics/operator/mine
// | 语义：按 X-Token 的 uid 返回启用中的操作员列表；
// |       若请求携带 X-Operator-No（或 X-Operator-Pin）→ 先按写接口同一口径校验 PIN/停用/归属
// |       （PIN 错 403 OPERATOR_PIN_INVALID；停用 403 OPERATOR_DISABLED；不存在/非本人 403 ROLE_DENIED；
// |        缺 PIN 403 OPERATOR_REQUIRED），校验通过再返回列表；
// |       不携带操作员头时只返回列表（供操作员选择页拉取，不校验 PIN）。
// |       无任何启用操作员 → 403 ROLE_DENIED（前端显示“未配置/已停用，请联系管理员”）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\LogisticsOperatorRepository;
use app\common\services\meishida\logistics\LogisticsAuthService;
use app\common\services\meishida\logistics\LogisticsErrorCode;
use app\common\services\meishida\logistics\LogisticsException;
use app\common\services\meishida\logistics\LogisticsResponse;
use crmeb\basic\BaseController;
use think\App;

class LogisticsOperatorController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /**
     * 我的操作员列表
     * 出参 data：{operators:[{operatorNo,name,role,org,stationCode}]}
     * 可选：携带 X-Operator-No + X-Operator-Pin 时，先校验该操作员（PIN/停用/归属），失败返回对应 403 错误码；
     * 通过后返回列表（含 operators 与 verifiedOperatorNo）。
     */
    public function mine()
    {
        try {
            /** @var LogisticsAuthService $auth */
            $auth = app()->make(LogisticsAuthService::class);
            $uid = $auth->tokenUid();
            // 操作员选择页 PIN 预校验：带操作员头时与写接口同一口径校验（向后兼容：不带头=只拉列表）
            $hasOperatorHeader = trim((string)$this->request->header('x-operator-no', '')) !== ''
                || trim((string)$this->request->header('x-operator-pin', '')) !== '';
            $verified = null;
            if ($hasOperatorHeader) {
                $verified = $auth->operator([], true);
            }
            /** @var LogisticsOperatorRepository $repo */
            $repo = app()->make(LogisticsOperatorRepository::class);
            $rows = $repo->byUid($uid, true);
            if (!$rows) {
                throw new LogisticsException(LogisticsErrorCode::ROLE_DENIED, '当前账号未配置启用中的履约操作员，请联系管理员');
            }
            $operators = [];
            foreach ($rows as $r) {
                $operators[] = [
                    'operatorNo' => (string)$r['operator_no'],
                    'name' => (string)$r['name'],
                    'role' => (string)$r['role'],
                    'org' => (string)$r['org'],
                    'stationCode' => (string)$r['station_code'],
                ];
            }
            $data = ['operators' => $operators];
            if ($verified) {
                $data['verifiedOperatorNo'] = (string)$verified['operator_no'];
                $data['verifiedRole'] = (string)$verified['role'];
            }
            return LogisticsResponse::ok($data);
        } catch (\Throwable $e) {
            return LogisticsResponse::fromException($e, 'operator/mine');
        }
    }
}
