<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端订单批量备注
// |   POST /v6/api/order/remark/batch   _perm order.remark.edit
// +----------------------------------------------------------------------
// | 规则：
// |   · 对选中订单逐单把备注追加到订单的「平台备注」（eb_store_order.admin_mark）
// |   · 每条追加带时间与操作人：`[2026-12-27 11:20 平台备注 账号] 内容`
// |   · 原有备注保留；总长超 500 字时该单失败并说明原因（不截断、不覆盖）
// |   · 单条失败不中断整批，逐条返回结果
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\meishida\AuditCodes;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteSupport;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Db;

class OrderRemark extends BaseController
{
    private const BATCH_MAX = 50;
    private const REMARK_MAX = 200;
    private const STORE_MAX = 500;

    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** POST /v6/api/order/remark/batch */
    public function batch()
    {
        $admin = (array)$this->request->adminInfo();
        $adminId = (int)$this->request->adminId();

        $raw = $this->request->param('order_ids', $this->request->param('ids', []));
        if (!is_array($raw)) {
            $raw = array_filter(array_map('trim', explode(',', (string)$raw)), static function ($v) {
                return $v !== '';
            });
        }
        $ids = [];
        foreach ($raw as $v) {
            $n = (int)$v;
            if ($n > 0) $ids[$n] = $n;
        }
        $ids = array_values($ids);
        if (!$ids) {
            return V6Support::err(400, 'PARAM_INVALID', '请选择要备注的订单', ['field' => 'order_ids']);
        }
        if (count($ids) > self::BATCH_MAX) {
            return V6Support::err(400, 'BATCH_TOO_LARGE', '单次最多备注 ' . self::BATCH_MAX . ' 单，请分批处理', [
                'limit' => self::BATCH_MAX, 'count' => count($ids),
            ]);
        }
        $remark = trim((string)$this->request->param('remark', ''));
        if ($remark === '') {
            return V6Support::err(400, 'PARAM_INVALID', '请填写备注内容', ['field' => 'remark']);
        }
        $len = mb_strlen($remark, 'UTF-8');
        if ($len > self::REMARK_MAX) {
            return V6Support::err(400, 'PARAM_INVALID', '备注内容不超过 ' . self::REMARK_MAX . ' 字', ['field' => 'remark', 'max_length' => self::REMARK_MAX]);
        }

        $operator = V6WriteSupport::platformOperator($admin, $adminId);
        $reqMeta = V6WriteSupport::requestMeta();
        $meta = ['operator_type' => 'platform_admin', 'operator_id' => $adminId, 'mer_id' => 0];
        $params = ['order_ids' => $ids, 'remark' => $remark];

        $res = V6WriteSupport::run('order.remark.batch', 'platform', $params, $meta, function () use ($ids, $remark, $operator, $reqMeta, $adminId) {
            $stamp = date('Y-m-d H:i', (int)strtotime(V6WriteSupport::now()));
            $account = trim((string)($operator['account'] ?? ''));
            $note = '[' . $stamp . ' 平台备注' . ($account !== '' ? ' ' . $account : '') . '] ' . $remark;
            $results = [];
            $success = 0;
            $failed = 0;
            foreach ($ids as $id) {
                try {
                    // 2026-12-27 评审修复：加行锁读改写（并发两批备注不互相覆盖），过滤已删订单，审计 must=true 与更新同事务
                    $rowResult = null;
                    Db::transaction(function () use ($id, $note, $remark, $operator, $reqMeta, &$rowResult) {
                        $o = Db::name('store_order')->where('order_id', $id)->where('is_del', 0)->where('is_system_del', 0)
                            ->field('order_id,order_sn,admin_mark')->lock(true)->find();
                        if (!$o) {
                            $rowResult = ['order_id' => $id, 'ok' => false, 'code' => 'ORDER_NOT_FOUND', 'message' => '订单不存在或已删除'];
                            return;
                        }
                        $old = trim((string)($o['admin_mark'] ?? ''));
                        $new = $old === '' ? $note : $old . '；' . $note;
                        if (mb_strlen($new, 'UTF-8') > self::STORE_MAX) {
                            $rowResult = [
                                'order_id' => $id, 'order_sn' => (string)$o['order_sn'], 'ok' => false,
                                'code' => 'ORDER_REMARK_FULL',
                                'message' => '该订单备注已满（接近 500 字），无法继续追加，请到订单详情整理后再试',
                            ];
                            return;
                        }
                        Db::name('store_order')->where('order_id', $id)->where('is_del', 0)->update(['admin_mark' => $new]);
                        V6WriteSupport::audit(
                            AuditCodes::ORDER_REMARK,
                            [
                                'target' => ['type' => 'order', 'id' => $id, 'sn' => (string)$o['order_sn']],
                                'before' => ['admin_mark' => $old],
                                'after' => ['admin_mark' => $new],
                                'merchant_id' => 0,
                                'remark' => '平台批量备注：' . V6WriteSupport::cut($remark, 80),
                            ],
                            array_merge($reqMeta, ['operator' => $operator, 'source' => AuditCodes::SRC_PLATFORM]),
                            [],
                            true
                        );
                        $rowResult = [
                            'order_id' => $id, 'order_sn' => (string)$o['order_sn'], 'ok' => true,
                            'code' => 'OK', 'message' => '已追加备注',
                        ];
                    });
                    if (is_array($rowResult) && !empty($rowResult['ok'])) $success++;
                    else $failed++;
                    $results[] = $rowResult;
                } catch (\Throwable $e) {
                    $failed++;
                    $results[] = ['order_id' => $id, 'ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试'];
                }
            }
            return ['data' => [
                'total' => count($ids),
                'success' => $success,
                'failed' => $failed,
                'remark' => $remark,
                'results' => $results,
                'message' => '已为 ' . $success . ' 单追加备注' . ($failed > 0 ? '，' . $failed . ' 单未成功' : ''),
            ]];
        });

        $body = (array)($res['body'] ?? []);
        if (!empty($res['replayed'])) {
            $body['replayed'] = true;
        }
        return json($body, (int)($res['http'] ?? 200));
    }
}
