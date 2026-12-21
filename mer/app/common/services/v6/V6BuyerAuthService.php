<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 平台端「买家认证审核」BFF（C 域 w2-be-cert）
// |   GET  /v6/api/merchant/buyer-auth/list    买家采购资质认证列表
// |   POST /v6/api/merchant/buyer-auth/decide  通过（写 eb_user.customer_type）/ 驳回
// +----------------------------------------------------------------------
// | 复用既有买家认证审核链路（只读学习，不改老 /admin）：
// |   BuyerAuthRepository::adminList   列表（status/customer_type/keyword，待审优先）
// |   BuyerAuthRepository::adminAudit  审核（通过写 eb_user.customer_type + 站内通知）
// |   OperationLogRepository           写 msd_operation_log（operator/before-after/结果）
// | 表：eb_meishida_buyer_auth（status 0待审/1通过/2驳回）、eb_user.customer_type
// | 纪律：手机号脱敏；缺数据 null + degraded；写操作幂等；不改老链路行为
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\BuyerAuthRepository;
use app\common\repositories\meishida\OperationLogRepository;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;

class V6BuyerAuthService
{
    /** 状态口径（与老链路一致） */
    public const STATUS_MAP = BuyerAuthRepository::STATUS_TEXT;

    public const ACTIONS = ['approve' => 1, 'pass' => 1, 'reject' => 2, 'refuse' => 2];

    public const IDEMPOTENT_TTL = 300;

    public function caliber(): array
    {
        return [
            'status' => '0 待审核 / 1 已通过 / 2 已驳回（eb_meishida_buyer_auth.status）',
            'customer_type' => 'restaurant 餐饮门店 / chain 餐饮连锁 / canteen 食堂集采 / wholesale 二批渠道（与 D-034 档位价枚举一致）',
            'approve' => '通过时写 eb_user.customer_type（老链路同源），买家端登录后自动命中对应客户类型档位价',
            'reject' => '驳回归因必填（商户端/买家端可见），可重新提交',
            'phone' => '手机号仅脱敏返回，不返回完整号码',
            // W2-2：双图证据口径
            'images' => '门头照 shopfront_image + 营业执照 license_image 两张都必传；缺一即材料缺失',
            'approve_gate' => '材料缺失（两图缺一）禁止通过 → 400 MATERIAL_MISSING；请驳回让买家补齐（审核端绝不放宽）',
            'reject_code' => '驳回原因枚举见 reject_reasons（落 fetch fail_code），fail_msg 保留自由补充说明',
            // W3-1：旧客户端 / 历史数据口径
            'legacy_client' => '旧版小程序（请求体不含 shopfront_image 字段）：提交放行落库 + fail_code=MATERIAL_MISSING + fail_msg=待补充门头照（旧版小程序提交）；审核端仍禁止通过',
            'history_data' => '存量 shopfront_image 为空的历史数据：列表/详情展示「未提供（历史数据）」，不报错、不批量回填',
        ];
    }

    // ==================================================================
    // 列表
    // ==================================================================

    /**
     * @return array{data:array,degraded:array}
     */
    public function listAuth(array $params): array
    {
        [$page, $pageSize] = $params['page'];
        $degraded = [];

        /** @var BuyerAuthRepository $repo */
        $repo = app()->make(BuyerAuthRepository::class);
        $where = [
            'status' => $params['status'] ?? '',
            'customer_type' => $params['customer_type'] ?? '',
            'keyword' => $params['keyword'] ?? '',
        ];

        $res = null;
        try {
            $res = $repo->adminList($where, $page, $pageSize);
        } catch (\Throwable $e) {
            $degraded[] = 'buyer_auth.list';
        }

        if ($res === null) {
            return [
                'data' => V6Support::pageEnvelope([], 0, $page, $pageSize, [
                    'status_map' => self::STATUS_MAP,
                    'types' => [],
                    'caliber' => $this->caliber(),
                ]),
                'degraded' => $degraded,
            ];
        }

        $list = [];
        foreach ((array)($res['list'] ?? []) as $row) {
            $item = $row;
            $item['id'] = (int)($row['id'] ?? 0);
            $item['uid'] = (int)($row['uid'] ?? 0);
            $item['status'] = (int)($row['status'] ?? 0);
            $item['status_text'] = self::STATUS_MAP[$item['status']] ?? '未知';
            $item['contact_phone_masked'] = V6Support::maskPhone((string)($row['contact_phone'] ?? ''));
            $item['contact_phone_tail'] = $this->phoneTail((string)($row['contact_phone'] ?? ''));
            $item['user_phone_masked'] = V6Support::maskPhone((string)($row['user_phone'] ?? ''));
            $item['phone_full_returned'] = false;
            // W2-2：两张凭证图原样返回（审核员对照判真伪）；缺图明确标记，禁止前端「静默通过」
            $item['shopfront_image'] = (string)($row['shopfront_image'] ?? '');
            $item['license_image'] = (string)($row['license_image'] ?? '');
            $item['images'] = [
                'shopfront_image' => $item['shopfront_image'],
                'license_image' => $item['license_image'],
                'both_uploaded' => ($item['shopfront_image'] !== '' && $item['license_image'] !== '') ? 1 : 0,
            ];
            $item['material_complete'] = ($item['images']['both_uploaded'] === 1) ? 1 : 0;
            // W3-1：空门头照不报错，返回占位展示文案（旧版小程序提交 / 历史数据 / 已驳回缺图）
            $item['shopfront_image_display'] = (string)($row['shopfront_image_display'] ?? ($item['shopfront_image'] !== '' ? $item['shopfront_image'] : BuyerAuthRepository::LEGACY_IMAGE_DISPLAY));
            $item['license_image_display'] = (string)($row['license_image_display'] ?? ($item['license_image'] !== '' ? $item['license_image'] : BuyerAuthRepository::LEGACY_IMAGE_DISPLAY));
            $item['legacy_client'] = (int)($row['legacy_client'] ?? 0);
            $item['material_missing'] = array_values((array)($row['material_missing'] ?? []));
            // W3-1：仅「待审 + 材料齐全」才可点通过；缺门头照的文案点明旧版小程序来源（后端仍有 adminAudit 硬校验）
            $item['can_approve'] = ($item['status'] === 0 && !$item['material_missing']) ? 1 : 0;
            $item['approve_block_reason'] = ($item['status'] === 0 && $item['material_missing'])
                ? $repo->approveBlockReason($item['material_missing'], $item['legacy_client'])
                : null;
            unset($item['contact_phone'], $item['user_phone'], $item['audit_uid']);
            $list[] = $item;
        }

        $counts = $this->statusCounts();

        return [
            'data' => V6Support::pageEnvelope($list, (int)($res['count'] ?? 0), $page, $pageSize, [
                'status_map' => self::STATUS_MAP,
                'status_counts' => $counts,
                'types' => $res['types'] ?? [],
                'reject_reasons' => $repo->rejectReasons(),
                'caliber' => $this->caliber(),
            ]),
            'degraded' => $degraded,
        ];
    }

    // ==================================================================
    // 决策：通过 / 驳回
    // ==================================================================

    /**
     * @return array{ok:bool,http:int,code:string,message:string,data:array,degraded:array}
     */
    public function decide(int $id, string $action, array $input, array $admin, string $requestId = ''): array
    {
        $status = self::ACTIONS[strtolower(trim($action))] ?? 0;
        if ($status === 0) {
            return $this->fail(400, 'PARAM_INVALID', 'action 非法：仅支持 approve / reject', ['field' => 'action']);
        }
        if ($id <= 0) {
            return $this->fail(400, 'PARAM_INVALID', '缺少认证申请 id', ['field' => 'id']);
        }
        $adminId = (int)($admin['admin_id'] ?? 0);
        $account = (string)($admin['account'] ?? 'admin');
        $reason = mb_substr(trim((string)($input['reason'] ?? $input['fail_msg'] ?? '')), 0, 255);
        $customerType = strtolower(trim((string)($input['customer_type'] ?? '')));
        // W2-2：驳回原因枚举码（reason_code / fail_code 任一；缺省 other，兼容老前端自由文本）
        $reasonCode = strtolower(trim((string)($input['reason_code'] ?? $input['fail_code'] ?? '')));

        if ($status === 2 && $reason === '') {
            return $this->fail(400, 'PARAM_INVALID', '驳回必须填写原因（买家端可见）', ['field' => 'reason']);
        }
        if ($status === 2) {
            if ($reasonCode === '') {
                $reasonCode = 'other';
            } elseif (!isset(BuyerAuthRepository::REJECT_REASONS[$reasonCode])) {
                return $this->fail(400, 'PARAM_INVALID', '驳回原因码非法', [
                    'field' => 'reason_code',
                    'accepted' => array_keys(BuyerAuthRepository::REJECT_REASONS),
                ]);
            }
        } else {
            $reasonCode = '';
        }

        // 幂等
        $fingerprint = trim($requestId) !== ''
            ? 'req_' . substr(sha1(trim($requestId)), 0, 24)
            : 'fp_' . substr(sha1(json_encode([$id, $status, $reason, $customerType, $adminId])), 0, 24);
        $cacheKey = 'v6:merchant:buyer_auth:decide:' . $id . ':' . $fingerprint;
        $cached = $this->cacheGet($cacheKey);
        if (is_array($cached) && !empty($cached['data'])) {
            $data = $cached['data'];
            $data['idempotent_replay'] = true;
            return ['ok' => true, 'http' => 200, 'code' => 'OK',
                'message' => (string)($cached['message'] ?? '已处理（幂等回放）'), 'data' => $data, 'degraded' => []];
        }

        $before = Db::name('meishida_buyer_auth')->where('id', $id)->find();
        if (!$before) {
            return $this->fail(404, 'NOT_FOUND', '认证申请不存在', ['id' => $id]);
        }
        $beforeSnapshot = [
            'status' => (int)$before['status'],
            'status_text' => self::STATUS_MAP[(int)$before['status']] ?? '未知',
            'customer_type' => (string)($before['customer_type'] ?? ''),
            'shopfront_image' => (string)($before['shopfront_image'] ?? ''),
            'license_image' => (string)($before['license_image'] ?? ''),
            'material_complete' => (trim((string)($before['shopfront_image'] ?? '')) !== ''
                && trim((string)($before['license_image'] ?? '')) !== '') ? 1 : 0,
            // W3-1：旧客户端提交标记（提交端写入 MATERIAL_MISSING）
            'legacy_client' => ((string)($before['fail_code'] ?? '') === BuyerAuthRepository::FAIL_CODE_MATERIAL_MISSING) ? 1 : 0,
        ];

        /** @var BuyerAuthRepository $repo */
        $repo = app()->make(BuyerAuthRepository::class);
        try {
            $res = $repo->adminAudit($adminId, $id, $status, $reason, $customerType, $reasonCode);
        } catch (ValidateException $e) {
            [$http, $code] = $this->classifyThrowable($e);
            $this->oplog($adminId, $account, 'buyer_auth_' . ($status === 1 ? 'approve' : 'reject') . '_failed', $id,
                mb_substr($e->getMessage(), 0, 240), [
                    'operator' => ['admin_id' => $adminId, 'account' => $account],
                    'before' => $beforeSnapshot, 'after' => null,
                    'result' => ['ok' => false, 'code' => $code, 'message' => $e->getMessage()],
                ]);
            $errData = ['id' => $id, 'from_status' => $beforeSnapshot['status'], 'legacy_client' => $beforeSnapshot['legacy_client']];
            if ($status === 1 && $code === 'MATERIAL_MISSING') {
                // W3-1：通过被材料缺失拦截时，给出可执行建议（审核端绝不放宽的提示）
                $errData['approve_block_reason'] = $e->getMessage();
                $errData['hint'] = '该申请不允许通过：请按驳回处理（原因码建议 shopfront_missing），让商户更新小程序后重新提交或由平台代传';
            }
            return $this->fail($http, $code, $e->getMessage(), $errData);
        } catch (\Throwable $e) {
            $this->oplog($adminId, $account, 'buyer_auth_error', $id, '买家认证审核异常', [
                'operator' => ['admin_id' => $adminId, 'account' => $account],
                'before' => $beforeSnapshot, 'after' => null,
                'result' => ['ok' => false, 'code' => 'INTERNAL_ERROR'],
            ]);
            return $this->fail(500, 'INTERNAL_ERROR', '买家认证审核异常，请稍后重试', ['id' => $id]);
        }

        $after = Db::name('meishida_buyer_auth')->where('id', $id)->find();
        $user = Db::name('user')->where('uid', (int)($before['uid'] ?? 0))->field('uid,customer_type')->find();
        $afterSnapshot = [
            'status' => (int)($after['status'] ?? 0),
            'status_text' => self::STATUS_MAP[(int)($after['status'] ?? 0)] ?? '未知',
            'customer_type' => (string)($after['customer_type'] ?? ''),
            'fail_code' => (string)($after['fail_code'] ?? ''),
            'audit_time' => (string)($after['audit_time'] ?? ''),
        ];

        $this->oplog($adminId, $account, 'buyer_auth_' . ($status === 1 ? 'approve' : 'reject'), $id,
            $reason !== '' ? $reason : ($status === 1 ? '买家认证通过' : '买家认证驳回'), [
                'operator' => ['admin_id' => $adminId, 'account' => $account],
                'before' => $beforeSnapshot, 'after' => $afterSnapshot,
                'result' => ['ok' => true, 'code' => 'OK'],
            ]);

        $data = [
            'id' => $id,
            'uid' => (int)($before['uid'] ?? 0),
            'action' => $status === 1 ? 'approve' : 'reject',
            'from_status' => $beforeSnapshot['status'],
            'from_status_text' => $beforeSnapshot['status_text'],
            'to_status' => $afterSnapshot['status'],
            'to_status_text' => $afterSnapshot['status_text'],
            'customer_type' => $afterSnapshot['customer_type'],
            'customer_type_text' => self::customerTypeText($afterSnapshot['customer_type']),
            'user_customer_type' => (string)($user['customer_type'] ?? ''),
            'fail_msg' => $status === 2 ? $reason : '',
            'fail_code' => $status === 2 ? (string)($afterSnapshot['fail_code'] ?? '') : '',
            'fail_code_text' => $status === 2
                ? (BuyerAuthRepository::REJECT_REASONS[(string)($afterSnapshot['fail_code'] ?? '')] ?? '')
                : '',
            'images' => [
                'shopfront_image' => (string)($after['shopfront_image'] ?? ''),
                'license_image' => (string)($after['license_image'] ?? ''),
                'both_uploaded' => (trim((string)($after['shopfront_image'] ?? '')) !== ''
                    && trim((string)($after['license_image'] ?? '')) !== '') ? 1 : 0,
            ],
            // W3-1：空图占位展示（不报错）
            'shopfront_image_display' => trim((string)($after['shopfront_image'] ?? '')) !== ''
                ? (string)$after['shopfront_image'] : BuyerAuthRepository::LEGACY_IMAGE_DISPLAY,
            'legacy_client' => $beforeSnapshot['legacy_client'],
            'reject_reasons' => $repo->rejectReasons(),
            'audit_time' => $afterSnapshot['audit_time'],
            'audit' => [
                'operator' => ['admin_id' => $adminId, 'account' => $account],
                'before' => $beforeSnapshot,
                'after' => $afterSnapshot,
                'operation_log' => 'msd_operation_log',
            ],
            'idempotent_replay' => false,
            'decided_at' => date('Y-m-d H:i:s'),
        ];

        $this->cacheSet($cacheKey, ['message' => '审核完成', 'data' => $data]);

        return ['ok' => true, 'http' => 200, 'code' => 'OK', 'message' => '审核完成', 'data' => $data, 'degraded' => []];
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function customerTypeText(string $type): string
    {
        $map = BuyerAuthRepository::CUSTOMER_TYPES;
        return $map[$type] ?? '';
    }

    private function statusCounts(): ?array
    {
        try {
            $q = Db::name('meishida_buyer_auth');
            return [
                'pending' => (int)(clone $q)->where('status', 0)->count(),
                'approved' => (int)(clone $q)->where('status', 1)->count(),
                'rejected' => (int)(clone $q)->where('status', 2)->count(),
                // W3-1：待审且缺门头照（旧客户端提交 / 历史待审）数量，部署后用于盯「旧客户端流入」
                'pending_material_missing' => (int)(clone $q)->where('status', 0)->where('shopfront_image', '')->count(),
                'all' => (int)(clone $q)->count(),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function phoneTail(string $phone): string
    {
        $p = preg_replace('/\D/', '', $phone);
        return strlen($p) >= 4 ? substr($p, -4) : '';
    }

    private function cacheGet(string $key)
    {
        try {
            return Cache::get($key);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function cacheSet(string $key, array $value): void
    {
        try {
            Cache::set($key, $value, self::IDEMPOTENT_TTL);
        } catch (\Throwable $e) {
        }
    }

    private function oplog(int $adminId, string $account, string $action, int $targetId, string $remark, $after): void
    {
        try {
            app()->make(OperationLogRepository::class)->record($adminId, $account, 'buyer_auth', $action, $targetId, $remark, $after);
        } catch (\Throwable $e) {
        }
    }

    private function classifyThrowable(\Throwable $e): array
    {
        $msg = (string)$e->getMessage();
        if (mb_strpos($msg, '不存在') !== false) return [404, 'NOT_FOUND'];
        if (mb_strpos($msg, BuyerAuthRepository::FAIL_CODE_MATERIAL_MISSING) !== false) return [400, 'MATERIAL_MISSING'];
        if (mb_strpos($msg, '材料缺失') !== false) return [400, 'MATERIAL_MISSING'];
        if (mb_strpos($msg, '驳回原因码非法') !== false) return [400, 'PARAM_INVALID'];
        if (mb_strpos($msg, '驳回原因') !== false) return [400, 'PARAM_INVALID'];
        if (preg_match('/不在待审核|状态/u', $msg)) return [409, 'STATE_CONFLICT'];
        return [400, 'PARAM_INVALID'];
    }

    private function fail(int $http, string $code, string $message, array $data = []): array
    {
        return ['ok' => false, 'http' => $http, 'code' => $code, 'message' => $message, 'data' => $data, 'degraded' => []];
    }
}
