<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 商户端商品批量（上下架 / 批量改价库存）
// +----------------------------------------------------------------------
// | 规则（2026-12-27 老板拍板）：
// |   · 商户可自行上架/下架，不需要平台审核；上架仍要过既有闸门（已通过 + 可售校验）
// |   · 批量改价：售价/库存即时生效；供货价仍走平台审核（复用现有 pending 通道）
// |   · mer_id 只认 token；跨店商品逐条 403，不泄漏对方商品信息
// |   · 批量上限 50/次（前端按 10/20/30 自选分批）
// |   · 单条失败不中断整批，逐条返回结果
// +----------------------------------------------------------------------

namespace app\common\services\v6write;

use app\common\services\meishida\AuditCodes;
use app\common\services\meishida\ProductManageService;
use app\common\services\meishida\ProductPublishGuardService;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class M6MerchantProductBatchService
{
    public const BATCH_MAX = 50;
    private const AUDIT_APPROVED = 3;
    private const AUDIT_PENDING = 1;

    /**
     * 单条上/下架。
     * @param array $params ['product_id','is_show'=>0|1,'reason']
     */
    public function shelf(array $params, array $ctx, int $merId): array
    {
        $pid = (int)($params['product_id'] ?? 0);
        $isShowRaw = $params['is_show'] ?? null;
        $reason = trim((string)($params['reason'] ?? ''));
        if ($pid <= 0) {
            throw new V6WriteException(400, 'PARAM_INVALID', '缺少商品 ID', ['field' => 'product_id']);
        }
        if (!is_scalar($isShowRaw) || !in_array((string)$isShowRaw, ['0', '1'], true)) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'is_show 只能是 0（下架）或 1（上架）', ['field' => 'is_show']);
        }
        $isShow = (int)$isShowRaw;
        $reason = V6WriteSupport::cut($reason, 200);

        $p = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
        if (!$p) {
            throw new V6WriteException(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $pid]);
        }
        if ((int)$p['mer_id'] !== $merId) {
            throw new V6WriteException(403, 'TENANT_MISMATCH', '该商品不属于当前店铺，无权操作', [
                'product_id' => $pid,
                'missing' => 'mer.scope',
            ]);
        }

        $reqMeta = V6WriteSupport::requestMeta();
        $operator = V6WriteSupport::merchantOperator($ctx);
        $opAdminId = (int)$operator['id'];
        $now = V6WriteSupport::now();
        $extBefore = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
        $before = [
            'is_show' => (int)($p['is_show'] ?? 0),
            'status' => (int)($p['status'] ?? 0),
            'audit_status' => $extBefore ? (int)($extBefore['audit_status'] ?? 0) : -1,
        ];

        try {
            $changed = Db::transaction(function () use ($pid, $isShow, $reason, $now, $merId, $operator, $reqMeta, $opAdminId, $before) {
                $fresh = Db::name('store_product')->where('product_id', $pid)->where('is_del', 0)->find();
                if (!$fresh) {
                    throw new V6WriteException(404, 'NOT_FOUND', '商品不存在或已删除', ['product_id' => $pid]);
                }
                if ((int)$fresh['mer_id'] !== $merId) {
                    throw new V6WriteException(403, 'TENANT_MISMATCH', '该商品不属于当前店铺，无权操作', [
                        'product_id' => $pid,
                        'missing' => 'mer.scope',
                    ]);
                }
                $ext = Db::name('meishida_product_ext')->where('product_id', $pid)->find() ?: [];
                $auditStatus = $ext ? (int)($ext['audit_status'] ?? 0) : -1;
                $currentShow = (int)($fresh['is_show'] ?? 0);
                if ($currentShow === $isShow) {
                    return false;
                }
                if ($isShow === 1) {
                    if ($auditStatus !== self::AUDIT_APPROVED) {
                        throw new V6WriteException(409, 'PRODUCT_NOT_APPROVED', '商品未通过审核，不能上架；请先提交并通过审核', [
                            'product_id' => $pid,
                            'audit_status' => $auditStatus,
                        ]);
                    }
                    try {
                        ProductPublishGuardService::assertSaleable($pid, $fresh, ProductPublishGuardService::SCENE_SHELF);
                    } catch (ValidateException $e) {
                        throw new V6WriteException(409, 'PRODUCT_NOT_SALEABLE', $e->getMessage(), ['product_id' => $pid]);
                    }
                    $affected = Db::name('store_product')
                        ->where('product_id', $pid)->where('is_del', 0)->where('is_show', 0)
                        ->update(['is_show' => 1, 'status' => 1, 'mer_status' => 1, 'is_used' => 1]);
                    if ((int)$affected === 0) {
                        throw new V6WriteException(409, 'PRODUCT_STATE_CHANGED', '商品状态已变化，请刷新后重试', ['product_id' => $pid]);
                    }
                } else {
                    $affected = Db::name('store_product')
                        ->where('product_id', $pid)->where('is_del', 0)->where('is_show', 1)
                        ->update(['is_show' => 0]);
                    if ((int)$affected === 0) {
                        throw new V6WriteException(409, 'PRODUCT_STATE_CHANGED', '商品状态已变化，请刷新后重试', ['product_id' => $pid]);
                    }
                }
                if ($ext) {
                    Db::name('meishida_product_ext')->where('product_id', $pid)->update(['update_time' => $now]);
                }
                $after = [
                    'is_show' => $isShow,
                    'status' => $isShow === 1 ? 1 : $before['status'],
                    'audit_status' => $auditStatus,
                ];
                V6WriteSupport::audit(
                    $isShow === 1 ? AuditCodes::PRODUCT_SHELF_ON : AuditCodes::PRODUCT_SHELF_OFF,
                    [
                        'target' => ['type' => 'product', 'id' => $pid, 'sn' => (string)($fresh['bar_code'] ?? '')],
                        'before' => $before,
                        'after' => $after,
                        'merchant_id' => $merId,
                        'remark' => ($isShow === 1 ? '商户自行上架商品' : '商户自行下架商品')
                            . ($isShow === 0 && $reason !== '' ? '：' . $reason : ''),
                    ],
                    array_merge($reqMeta, ['operator' => $operator, 'source' => AuditCodes::SRC_MERCHANT]),
                    ['domain' => 'product', 'module' => 'product', 'action' => $isShow === 1 ? 'shelf.on' : 'shelf.off'],
                    true
                );
                return true;
            });
        } catch (V6WriteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            try {
                Log::error('[m6productbatch] shelf fail pid=' . $pid . ': ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
            throw new V6WriteException(500, 'INTERNAL_ERROR', '处理失败，请稍后重试');
        }

        /** @var ProductManageService $mgr */
        $mgr = app()->make(ProductManageService::class);
        if ($changed) {
            $mgr->syncSpu($pid);
            $mgr->clearProductCache($pid);
        }
        $mgr->logAction($opAdminId, $isShow === 1 ? 'manage_shelf_on' : 'manage_shelf_off', $pid, [
            'is_show' => $isShow,
            'reason' => $isShow === 0 ? $reason : '',
            'changed' => $changed,
            'result' => $changed ? 'changed' : 'unchanged',
            'source' => 'merchant_self',
            'mer_id' => $merId,
        ]);

        $msg = $changed
            ? ($isShow === 1 ? '已上架' : '已下架')
            : ($isShow === 1 ? '商品已在售，无需重复上架' : '商品已是下架状态');

        return [
            'product_id' => $pid,
            'mer_id' => $merId,
            'is_show' => $isShow,
            'changed' => $changed ? 1 : 0,
            'message' => $msg,
        ];
    }

    /** 批量上/下架：逐条调用 shelf()，单条失败不中断 */
    public function shelfBatch(array $params, array $ctx, int $merId): array
    {
        $ids = $this->normalizeIds($params['ids'] ?? ($params['product_ids'] ?? []));
        if (!$ids) {
            throw new V6WriteException(400, 'PARAM_INVALID', '请先勾选商品', ['field' => 'ids']);
        }
        if (count($ids) > self::BATCH_MAX) {
            throw new V6WriteException(400, 'BATCH_TOO_LARGE', '单次最多处理 ' . self::BATCH_MAX . ' 件，请分批处理', [
                'field' => 'ids', 'limit' => self::BATCH_MAX, 'count' => count($ids),
            ]);
        }
        $isShowRaw = $params['is_show'] ?? null;
        if (!is_scalar($isShowRaw) || !in_array((string)$isShowRaw, ['0', '1'], true)) {
            throw new V6WriteException(400, 'PARAM_INVALID', 'is_show 只能是 0（下架）或 1（上架）', ['field' => 'is_show']);
        }
        $isShow = (int)$isShowRaw;
        $reason = trim((string)($params['reason'] ?? ''));

        $success = 0;
        $failed = 0;
        $changed = 0;
        $results = [];
        foreach ($ids as $id) {
            try {
                $r = $this->shelf(['product_id' => $id, 'is_show' => $isShow, 'reason' => $reason], $ctx, $merId);
                $success++;
                if (!empty($r['changed'])) $changed++;
                $results[] = [
                    'product_id' => $id,
                    'ok' => true,
                    'code' => 'OK',
                    'message' => (string)$r['message'],
                    'changed' => (int)$r['changed'],
                ];
            } catch (V6WriteException $e) {
                $failed++;
                $results[] = [
                    'product_id' => $id,
                    'ok' => false,
                    'code' => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                ];
            } catch (\Throwable $e) {
                $failed++;
                $results[] = ['product_id' => $id, 'ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试'];
            }
        }
        $op = $isShow === 1 ? '上架' : '下架';
        return [
            'total' => count($ids),
            'success' => $success,
            'failed' => $failed,
            'changed' => $changed,
            'is_show' => $isShow,
            'results' => $results,
            'message' => '已' . $op . ' ' . $success . ' 件' . ($failed > 0 ? '，' . $failed . ' 件未' . $op : ''),
        ];
    }

    /**
     * 批量改价 / 改库存 / 改供货价（统一字段，作用于所有勾选的单规格商品）。
     * 供货价走平台审核（update() 内部既有通道）；售价/库存即时生效。
     * @param array $params ['ids','price'?,'stock'?,'cost'?]
     */
    public function batchUpdate(array $params, array $ctx, int $merId): array
    {
        $ids = $this->normalizeIds($params['ids'] ?? ($params['product_ids'] ?? []));
        if (!$ids) {
            throw new V6WriteException(400, 'PARAM_INVALID', '请先勾选商品', ['field' => 'ids']);
        }
        if (count($ids) > self::BATCH_MAX) {
            throw new V6WriteException(400, 'BATCH_TOO_LARGE', '单次最多处理 ' . self::BATCH_MAX . ' 件，请分批处理', [
                'field' => 'ids', 'limit' => self::BATCH_MAX, 'count' => count($ids),
            ]);
        }
        $payload = [];
        $errors = [];
        if (array_key_exists('price', $params) && $params['price'] !== '' && $params['price'] !== null) {
            if (!is_numeric($params['price'])) $errors['price'] = '售价必须是数字';
            elseif ((float)$params['price'] < 0) $errors['price'] = '售价不能为负';
            else $payload['price'] = round((float)$params['price'], 2);
        }
        if (array_key_exists('stock', $params) && $params['stock'] !== '' && $params['stock'] !== null) {
            if (!is_numeric($params['stock'])) $errors['stock'] = '库存必须是数字';
            elseif ((int)$params['stock'] < 0) $errors['stock'] = '库存不能为负';
            else $payload['stock'] = (int)$params['stock'];
        }
        if (array_key_exists('cost', $params) && $params['cost'] !== '' && $params['cost'] !== null) {
            if (!is_numeric($params['cost'])) $errors['cost'] = '供货价必须是数字';
            elseif ((float)$params['cost'] <= 0) $errors['cost'] = '供货价必须大于 0 元';
            else $payload['cost'] = round((float)$params['cost'], 2);
        }
        if ($errors) {
            throw new V6WriteException(400, 'PARAM_INVALID', '参数校验未通过：' . implode('；', array_values($errors)), ['errors' => $errors]);
        }
        if (!$payload) {
            throw new V6WriteException(400, 'PARAM_INVALID', '请至少填写售价、库存、供货价中的一项', ['field' => 'body']);
        }
        // 2026-12-27 评审修复：批量调价/改库存/改供货价与前端「批量调价」按钮同权（product.price.edit），
        // 防止无改价权限的员工绕过页面直调接口改售价；路由 _perm 同步改为 product.price.edit。
        $permSvc = app()->make(\app\common\services\v6\V6MerchantContextService::class);
        if (!$permSvc->can($ctx, 'product.price.edit')) {
            throw new V6WriteException(403, 'PRICE_PERM_DENIED', '没有改价权限（需要权限码 product.price.edit）', [
                'missing' => 'product.price.edit',
            ]);
        }

        /** @var V6MerchantProductPublishService $svc */
        $svc = app()->make(V6MerchantProductPublishService::class);
        $success = 0;
        $failed = 0;
        $costPending = 0;
        $results = [];
        foreach ($ids as $id) {
            try {
                $ext = Db::name('meishida_product_ext')->where('product_id', $id)->find() ?: [];
                $auditStatus = $ext ? (int)($ext['audit_status'] ?? 0) : -1;
                if (!in_array($auditStatus, [self::AUDIT_PENDING, self::AUDIT_APPROVED], true)) {
                    throw new V6WriteException(409, 'PRODUCT_STATE_NOT_READY', '草稿/已驳回商品请到编辑页逐件修改', [
                        'product_id' => $id, 'audit_status' => $auditStatus,
                    ]);
                }
                $r = $svc->update($payload, $ctx, $merId, $id);
                $success++;
                $pend = !empty($r['cost_pending']);
                if ($pend) $costPending++;
                $results[] = [
                    'product_id' => $id,
                    'ok' => true,
                    'code' => 'OK',
                    'message' => (string)($r['message'] ?? '已保存'),
                    'cost_pending' => $pend ? 1 : 0,
                ];
            } catch (V6WriteException $e) {
                $failed++;
                $results[] = [
                    'product_id' => $id,
                    'ok' => false,
                    'code' => $e->getErrorCode(),
                    'message' => $e->getMessage(),
                ];
            } catch (\Throwable $e) {
                $failed++;
                $results[] = ['product_id' => $id, 'ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => '处理失败，请稍后重试'];
            }
        }

        // 批次汇总审计（逐条明细已由 update() 内部落审计）
        $operator = V6WriteSupport::merchantOperator($ctx);
        V6WriteSupport::audit(
            AuditCodes::PRODUCT_PRICE_BATCH,
            [
                'target' => ['type' => 'product_batch', 'id' => 0, 'sn' => ''],
                'before' => ['total' => count($ids)],
                'after' => [
                    'total' => count($ids), 'success' => $success, 'failed' => $failed,
                    'cost_pending' => $costPending, 'fields' => array_keys($payload),
                ],
                'merchant_id' => $merId,
                'remark' => '商户批量改价/库存：' . count($ids) . ' 件，成功 ' . $success . '，失败 ' . $failed,
            ],
            array_merge(V6WriteSupport::requestMeta(), ['operator' => $operator, 'source' => AuditCodes::SRC_MERCHANT]),
            [],
            false
        );

        $msg = '已保存 ' . $success . ' 件' . ($failed > 0 ? '，' . $failed . ' 件未保存' : '')
            . ($costPending > 0 ? '；其中 ' . $costPending . ' 件的供货价已提交平台审核' : '');
        return [
            'total' => count($ids),
            'success' => $success,
            'failed' => $failed,
            'cost_pending' => $costPending,
            'fields' => array_keys($payload),
            'results' => $results,
            'message' => $msg,
        ];
    }

    /** ids 归一：数组或 "1,2,3" 字符串；去重、去非法 */
    private function normalizeIds($raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) return [];
        $out = [];
        foreach ($raw as $v) {
            $n = (int)$v;
            if ($n > 0) $out[$n] = $n;
        }
        return array_values($out);
    }
}
