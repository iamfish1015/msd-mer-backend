<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端售后处置（同意 / 拒绝）
// |   POST /m6/api/refund/decide         _perm after_sale.audit
// |   POST /m6/api/refund/decide/batch   批量处置（≤50 条/次）  _perm after_sale.audit
// +----------------------------------------------------------------------
// | 幂等：X-Idempotency-Key（或 idempotency_key / request_id）；同键重放返回首次响应 + replayed:true。
// | 资金：复用 AfterSaleRepository::auditByMerchant → 既有微信退款链路，本控制器不写资金逻辑。
// | 越权红线：mer_id 只取 token；跨店 403（在幂等账本之前拦），不存在 404 同构。
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\repositories\meishida\AfterSaleRepository;
use app\common\services\v6\M6RefundDecideService;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class RefundDecide extends BaseController
{
    /** 批量处置上限（前端按 10/20/30 自选分批；服务端封顶 50） */
    private const BATCH_MAX = 50;

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /m6/api/refund/decide */
    public function decide()
    {
        $ctx = (array)$this->request->v6Merchant();
        $merId = (int)$this->request->merId();
        if ($merId <= 0 || empty($ctx['ok'])) {
            return json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401);
        }

        $all = (array)$this->request->param();
        $params = [
            'after_sale_id' => (int)($all['after_sale_id'] ?? ($all['refund_id'] ?? ($all['id'] ?? 0))),
            'decision' => (string)($all['decision'] ?? ''),
            'approved_amount' => $all['approved_amount'] ?? null,
            'reason' => (string)($all['reason'] ?? ''),
        ];

        /** @var M6RefundDecideService $svc */
        $svc = app()->make(M6RefundDecideService::class);
        $res = $svc->decide($ctx, $merId, $params);

        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }

    /**
     * POST /m6/api/refund/decide/batch
     * 入参：ids[]（售后单 ID）、decision=agree|refuse、reason、approved_amount?、dry_run?、request_id?
     * 逐条处置（单条失败不中断），逐条结果；每条内部各自走幂等 / 审计 / 资金链路。
     */
    public function batch()
    {
        $ctx = (array)$this->request->v6Merchant();
        $merId = (int)$this->request->merId();
        if ($merId <= 0 || empty($ctx['ok'])) {
            return json(V6WriteSupport::errBody(401, 'UNAUTHORIZED', '未登录或登录已过期'), 401);
        }

        $ids = $this->batchIds();
        if (!$ids) {
            return V6Support::err(400, 'PARAM_INVALID', '请选择要处置的售后单', ['field' => 'ids']);
        }
        if (count($ids) > self::BATCH_MAX) {
            return V6Support::err(400, 'BATCH_TOO_LARGE', '单次最多批量处置 ' . self::BATCH_MAX . ' 单，请分批处理', [
                'limit' => self::BATCH_MAX, 'count' => count($ids),
            ]);
        }

        $decision = strtolower(trim((string)$this->request->param('decision', '')));
        if ($decision === 'reject') $decision = 'refuse';
        $reason = trim((string)$this->request->param('reason', ''));
        $approvedRaw = $this->request->param('approved_amount', null);
        if (!in_array($decision, ['agree', 'refuse'], true)) {
            return V6Support::err(400, 'PARAM_INVALID', 'decision 仅支持 agree / refuse', ['field' => 'decision']);
        }
        if ($decision === 'refuse' && mb_strlen($reason, 'UTF-8') < 4) {
            return V6Support::err(400, 'PARAM_INVALID', '驳回必须填写原因（至少 4 个字）', ['field' => 'reason', 'min_length' => 4]);
        }
        if (mb_strlen($reason, 'UTF-8') > 255) {
            return V6Support::err(400, 'PARAM_INVALID', '原因不超过 255 字', ['field' => 'reason']);
        }
        $approved = null;
        if ($decision === 'agree' && $approvedRaw !== null && $approvedRaw !== '') {
            if (!is_numeric($approvedRaw)) {
                return V6Support::err(400, 'PARAM_INVALID', 'approved_amount 必须为数字', ['field' => 'approved_amount']);
            }
            $approved = round((float)$approvedRaw, 2);
            if ($approved <= 0) {
                return V6Support::err(400, 'PARAM_INVALID', '核定金额要大于 0；留空 = 按申请金额', ['field' => 'approved_amount']);
            }
        }

        if ((int)$this->request->param('dry_run', 0) === 1) {
            return V6Support::ok($this->batchDryRun($ids, $merId));
        }

        $clientKey = trim((string)$this->request->header('x-idempotency-key', ''));
        if ($clientKey === '') $clientKey = trim((string)$this->request->param('request_id', ''));
        $batchKey = 'mrb-' . substr(md5($clientKey !== '' ? $clientKey : uniqid('', true)), 0, 14);
        $origHeaders = $this->request->header();
        if (!is_array($origHeaders)) $origHeaders = [];

        $op = V6WriteSupport::merchantOperator($ctx);
        $meta = ['operator_type' => $op['type'], 'operator_id' => $op['id'], 'mer_id' => $merId];
        $idemParams = ['ids' => $ids, 'decision' => $decision, 'reason' => $reason, 'approved_amount' => $approved];
        $res = V6WriteSupport::run('refund.audit.decide.batch', 'merchant', $idemParams, $meta, function () use ($ids, $ctx, $merId, $decision, $reason, $approved, $batchKey, $origHeaders) {
            /** @var M6RefundDecideService $svc */
            $svc = app()->make(M6RefundDecideService::class);
            $results = [];
            $success = 0;
            $failed = 0;
            try {
                foreach ($ids as $id) {
                    // 每条独立幂等键：同批重试同一单不会重复退款
                    $this->request->withHeader(array_merge($origHeaders, ['x-idempotency-key' => $batchKey . '-' . $id]));
                    try {
                        $one = $svc->decide($ctx, $merId, [
                            'after_sale_id' => $id,
                            'decision' => $decision,
                            'approved_amount' => $approved,
                            'reason' => $reason,
                        ]);
                        $http = (int)($one['http'] ?? 200);
                        $body = (array)($one['body'] ?? []);
                        $ok = $http < 400 && (int)($body['status'] ?? 0) === 200;
                        if ($ok) {
                            $success++;
                            $results[] = [
                                'after_sale_id' => $id, 'ok' => true, 'code' => 'OK',
                                'message' => '已' . ($decision === 'agree' ? '同意' : '拒绝'),
                                'data' => $body['data'] ?? null,
                            ];
                        } else {
                            $failed++;
                            $results[] = [
                                'after_sale_id' => $id, 'ok' => false,
                                'code' => (string)($body['code'] ?? 'ERROR'),
                                'message' => (string)($body['message'] ?? '处理失败'),
                            ];
                        }
                    } catch (\Throwable $e) {
                        $failed++;
                        $results[] = ['after_sale_id' => $id, 'ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试'];
                    }
                }
            } finally {
                $this->request->withHeader($origHeaders);
            }
            $verb = $decision === 'agree' ? '同意' : '拒绝';
            return ['data' => [
                'total' => count($ids),
                'success' => $success,
                'failed' => $failed,
                'decision' => $decision,
                'results' => $results,
                'message' => '已' . $verb . ' ' . $success . ' 单' . ($failed > 0 ? '，' . $failed . ' 单未处理' : ''),
            ]];
        });

        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }

    /** 批量处置预检（只读，不写任何库） */
    private function batchDryRun(array $ids, int $merId): array
    {
        $rows = [];
        try {
            $rows = Db::name(AfterSaleRepository::TABLE)->whereIn('id', $ids)
                ->field('id,mer_id,status,is_del')->select()->toArray();
        } catch (\Throwable $e) {
            $rows = [];
        }
        $byId = [];
        foreach ($rows as $r) $byId[(int)$r['id']] = $r;
        $statusText = [1 => '待审核', 2 => '已同意', 3 => '已拒绝', 4 => '已撤销'];
        $results = [];
        $okCount = 0;
        $badCount = 0;
        foreach ($ids as $id) {
            $r = $byId[$id] ?? null;
            if (!$r || (int)($r['is_del'] ?? 0) === 1) {
                $badCount++;
                $results[] = ['after_sale_id' => $id, 'ok' => false, 'code' => 'REFUND_NOT_FOUND', 'message' => '售后单不存在'];
                continue;
            }
            if ((int)$r['mer_id'] !== $merId) {
                $badCount++;
                $results[] = ['after_sale_id' => $id, 'ok' => false, 'code' => 'CROSS_TENANT_DENIED', 'message' => '无权操作其他店铺的售后单'];
                continue;
            }
            if ((int)$r['status'] !== 1) {
                $badCount++;
                $results[] = [
                    'after_sale_id' => $id, 'ok' => false, 'code' => 'REFUND_STATE_INVALID',
                    'message' => '该工单' . ($statusText[(int)$r['status']] ?? '已处理') . '，不能重复处置',
                ];
                continue;
            }
            $okCount++;
            $results[] = ['after_sale_id' => $id, 'ok' => true, 'code' => 'OK', 'message' => '可处置'];
        }
        return [
            'total' => count($ids),
            'success' => $okCount,
            'failed' => $badCount,
            'dry_run' => 1,
            'results' => $results,
        ];
    }

    private function batchIds(): array
    {
        $raw = $this->request->param('ids', []);
        if (!is_array($raw)) {
            $raw = array_filter(array_map('trim', explode(',', (string)$raw)), static function ($v) {
                return $v !== '';
            });
        }
        $out = [];
        foreach ($raw as $v) {
            $n = (int)$v;
            if ($n > 0) $out[$n] = $n;
        }
        return array_values($out);
    }
}
