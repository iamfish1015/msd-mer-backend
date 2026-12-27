<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线：角色参与人收款账户（uid 维度，保存 / 读取，账号加密存储）
// ----------------------------------------------------------------------
// | Task 5（2026-12-27）。Ruling 3 结论：
// |   · 现有 WithdrawController（meishida/withdraw/apply）只把收款信息明文写到
// |     eb_meishida_withdraw.account_info（每笔提现单一份），没有「保存的收款账户」；
// |   · 现有 eb_meishida_settle_account（V6SettleAccountService）是商户维度（mer_id），
// |     不能承载角色参与人（uid 维度）→ 新建 eb_meishida_role_payout_account（uid 维度）；
// |   · 账号加密沿用 V6SettleAccountService 同一套算法与密钥：
// |     AES-256-GCM（12 字节 IV + 16 字节 tag，base64(iv|tag|cipher)），密钥 .env MSD_FINANCE_ACCOUNT_KEY；
// |     密钥缺失 → fail-closed（抛异常，不落明文）。
// | 铁律：
// |   1) 回读只返回 account_last4 + account_masked（V6FinanceSupport::maskAccount），
// |      完整账号 / 密文 / 哈希 / 完整姓名不出参；
// |   2) 每个 uid 每种收款方式一行（uk_uid_type），is_default=1 时清掉同 uid 其它默认；
// |   3) 只有持有至少一个生效分润角色绑定的账号可读可写（activeRoleKeys，fail-closed）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\v6\finance\V6FinanceSupport;
use app\common\services\v6write\V6WriteSupport;
use think\exception\ValidateException;
use think\facade\Db;

class RolePayoutRepository
{
    const TABLE = 'meishida_role_payout_account';

    /** 收款方式（与 withdraw/acount_type 文案对齐） */
    const TYPES = [
        'bank' => '银行卡',
        'alipay' => '支付宝',
        'wechat' => '微信',
    ];

    /** 不是个人分润角色的 role_key（平台内部账 / 商户留存段） */
    const EXCLUDED_ROLES = ['platform', 'merchant'];

    const HOLDER_MAX = 32;
    const BANK_MAX = 64;
    const ACC_MIN = 2;
    const ACC_MAX = 64;

    private const CIPHER = 'aes-256-gcm';
    private const IV_LEN = 12;
    private const TAG_LEN = 16;

    // ==================================================================
    // 一、资格：是否持有至少一个生效分润角色（fail-closed）
    // ==================================================================

    /**
     * 当前生效的分润角色 key 列表：role_binding(status=1,is_del=0) ∩ profit_role_type(status=1, 非 platform/merchant)
     * 任何查询异常 → 返回空数组（调用方按 403 拒绝），绝不降级放行。
     * @return string[]
     */
    public function activeRoleKeys(int $uid): array
    {
        if ($uid <= 0) return [];
        try {
            $allowed = Db::name('meishida_profit_role_type')->where('status', 1)
                ->whereNotIn('role_key', self::EXCLUDED_ROLES)->column('role_key');
            $allowed = array_values(array_filter(array_map('strval', (array)$allowed)));
            if (!$allowed) return [];
            $keys = [];
            $now = date('Y-m-d H:i:s');
            try {
                // W1-S3：与 ProfitAssignRepository::hasRoleBinding 同口径——校验绑定有效期（effective_from/to 可为空）
                $keys = Db::name('meishida_role_binding')->where('uid', $uid)
                    ->where('status', 1)->where('is_del', 0)
                    ->whereIn('role_key', $allowed)
                    ->where(function ($w) use ($now) {
                        $w->whereNull('effective_from')->whereOr('effective_from', '<=', $now);
                    })
                    ->where(function ($w) use ($now) {
                        $w->whereNull('effective_to')->whereOr('effective_to', '>=', $now);
                    })
                    ->column('role_key');
            } catch (\Throwable $e) {
                $keys = [];
            }
            // 专表角色兜底（与 IdentityConflictGuard::platformRoles 同源口径）：
            // 区域合伙人(province/city/district) / 团长(leader) / 服务商(service_provider) 若只有专表档案、无 role_binding 行，
            // 也能通过门禁；最终仍与 profit_role_type 生效白名单取交集（无白名单 → 空 → 403 fail-closed）。
            $extra = [];
            try {
                foreach ((array)Db::name('meishida_region_partner')->where('uid', $uid)
                    ->where('status', 1)->where('is_del', 0)->column('level') as $v) {
                    if ((string)$v !== '') $extra[] = (string)$v;
                }
            } catch (\Throwable $e) {
            }
            try {
                if (Db::name('meishida_leader_profile')->where('uid', $uid)
                    ->where('status', 1)->where('is_del', 0)->find()) {
                    $extra[] = 'leader';
                }
            } catch (\Throwable $e) {
            }
            try {
                if (Db::name('meishida_service_provider')->where('uid', $uid)
                    ->where('status', 1)->where('is_del', 0)->find()) {
                    $extra[] = 'service_provider';
                }
            } catch (\Throwable $e) {
            }
            $merged = array_values(array_unique(array_filter(array_map('strval', array_merge((array)$keys, $extra)))));
            return array_values(array_intersect($merged, $allowed));
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function hasActiveRole(int $uid): bool
    {
        return (bool)$this->activeRoleKeys($uid);
    }

    // ==================================================================
    // 二、读取（只给后四位 / 掩码）
    // ==================================================================

    /** @return array{configured:bool,accounts:array,updated_at:?string,note:string} */
    public function get(int $uid): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $rows = [];
        try {
            $rows = Db::name(self::TABLE)->where('uid', $uid)->where('status', 1)
                ->order('is_default desc, id asc')->select()->toArray();
        } catch (\Throwable $e) {
            $rows = [];
        }
        $accounts = [];
        $updatedAt = null;
        foreach ($rows as $r) {
            $view = $this->view($r);
            $accounts[] = $view;
            $u = (string)($view['updated_at'] ?? '');
            if ($u !== '' && ($updatedAt === null || strcmp($u, $updatedAt) > 0)) {
                $updatedAt = $u;
            }
        }
        return [
            'configured' => (bool)$accounts,
            'accounts' => $accounts,
            'updated_at' => $updatedAt,
            'note' => $accounts
                ? '账号只显示后四位与掩码，完整账号不在任何页面/接口回显（打款由平台财务按留档执行）'
                : '还没有保存收款账户：填写后平台打款将使用该账户',
        ];
    }

    // ==================================================================
    // 三、保存（新增 / 修改：加密落库，每 uid 每方式一行）
    // ==================================================================

    /**
     * @param array $in {account_type:bank|alipay|wechat, holder_name, bank_name?, account_no?, alipay?, wechat?, is_default?:0|1}
     */
    public function save(int $uid, array $in): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        // 纵深防御：仓储层自检角色门禁（控制器已先判 403；防止其它调用方绕过控制器直接写库）
        if (!$this->hasActiveRole($uid)) {
            throw new ValidateException('仅已开通分润角色的账号可使用收款信息');
        }
        $type = strtolower(trim((string)($in['account_type'] ?? '')));
        if (!isset(self::TYPES[$type])) {
            throw new ValidateException('请选择收款方式（bank 银行卡 / alipay 支付宝 / wechat 微信）');
        }
        $holder = trim((string)($in['holder_name'] ?? ''));
        if ($holder === '') throw new ValidateException('请填写收款人姓名');
        if (mb_strlen($holder) < 2) throw new ValidateException('收款人姓名至少 2 个字');
        if (mb_strlen($holder) > self::HOLDER_MAX) {
            throw new ValidateException('收款人姓名过长（≤' . self::HOLDER_MAX . ' 字）');
        }

        $bankName = '';
        if ($type === 'bank') {
            $bankName = trim((string)($in['bank_name'] ?? ''));
            if ($bankName === '') throw new ValidateException('请填写开户银行（例：招商银行杭州分行）');
            if (mb_strlen($bankName) > self::BANK_MAX) {
                throw new ValidateException('开户银行名称过长（≤' . self::BANK_MAX . ' 字）');
            }
            $accountNo = preg_replace('/\s+/', '', (string)($in['account_no'] ?? ''));
            if (!preg_match('/^\d{4,64}$/', (string)$accountNo)) {
                throw new ValidateException('银行卡号须为 4–64 位数字（可含空格，保存前去空格）');
            }
        } elseif ($type === 'alipay') {
            $accountNo = trim((string)($in['account_no'] ?? ($in['alipay'] ?? '')));
            if ($accountNo === '') throw new ValidateException('请填写支付宝账号');
            if (mb_strlen($accountNo) < self::ACC_MIN || mb_strlen($accountNo) > self::ACC_MAX) {
                throw new ValidateException('支付宝账号长度须 ' . self::ACC_MIN . '–' . self::ACC_MAX . ' 位');
            }
        } else {
            $accountNo = trim((string)($in['account_no'] ?? ($in['wechat'] ?? '')));
            if ($accountNo === '') throw new ValidateException('请填写微信号');
            if (mb_strlen($accountNo) < self::ACC_MIN || mb_strlen($accountNo) > self::ACC_MAX) {
                throw new ValidateException('微信号长度须 ' . self::ACC_MIN . '–' . self::ACC_MAX . ' 位');
            }
        }

        // 加密（密钥缺失 → fail-closed，绝不落明文）
        $key = $this->keyOrFail();
        $cipher = $this->encrypt((string)$accountNo, $key);
        $hash = hash('sha256', (string)$accountNo);
        $last4 = mb_substr((string)$accountNo, -4);
        $masked = (string)(V6FinanceSupport::maskAccount((string)$accountNo) ?? '');
        if ($masked === '' || $masked === $accountNo) {
            $masked = str_repeat('*', max(2, mb_strlen((string)$accountNo) - 4)) . $last4;
        }
        // 缺省（未传 / null / 空串）= 默认账户；显式 0 才不设默认（request->params() 会把缺省键填 null）
        $isDefaultRaw = $in['is_default'] ?? null;
        $isDefault = ($isDefaultRaw === null || $isDefaultRaw === '') ? 1 : ((int)$isDefaultRaw === 1 ? 1 : 0);
        $now = date('Y-m-d H:i:s');

        $rowId = Db::transaction(function () use ($uid, $type, $holder, $bankName, $cipher, $hash, $last4, $masked, $isDefault, $now) {
            $exist = Db::name(self::TABLE)->where('uid', $uid)->where('account_type', $type)->find();
            if ($isDefault === 1) {
                Db::name(self::TABLE)->where('uid', $uid)->where('account_type', '<>', $type)
                    ->update(['is_default' => 0, 'updated_at' => $now]);
            }
            $payload = [
                'holder_name' => $holder,
                'bank_name' => $bankName,
                'account_no_cipher' => $cipher,
                'account_no_hash' => $hash,
                'account_last4' => $last4,
                'account_masked' => mb_substr($masked, 0, 64),
                'is_default' => $isDefault,
                'status' => 1,
                'updated_at' => $now,
            ];
            if ($exist) {
                Db::name(self::TABLE)->where('id', (int)$exist['id'])->update($payload);
                return (int)$exist['id'];
            }
            $payload['uid'] = $uid;
            $payload['account_type'] = $type;
            $payload['remark'] = '';
            $payload['created_at'] = $now;
            return (int)Db::name(self::TABLE)->insertGetId($payload);
        });
        if ($rowId <= 0) throw new \RuntimeException('role payout account write failed');

        $fresh = Db::name(self::TABLE)->where('id', $rowId)->find();
        $view = $this->view((array)$fresh);
        // fix wave 3 · 01 S3-4：收款账户保存写审计（best-effort，不阻断保存；只落掩码视图，绝不含完整账号/密文）
        try {
            $rm = V6WriteSupport::requestMeta();
            V6WriteSupport::audit(
                'profit.payout_account.save',
                [
                    'target' => ['type' => 'meishida_role_payout_account', 'id' => $rowId, 'sn' => $type . '-' . $rowId],
                    'before' => [],
                    'after' => $view,
                    'merchant_id' => 0,
                    'module' => 'payout_account',
                    'action' => 'save',
                    'remark' => '保存角色收款账户（' . (self::TYPES[$type] ?? $type) . ' · 尾号 ' . $last4 . '）',
                ],
                [
                    'source' => 'api',
                    'operator' => ['type' => 'user', 'id' => $uid, 'account' => '', 'name' => '', 'role' => '', 'merchant_id' => 0],
                    'result' => 1,
                    'ip' => (string)($rm['ip'] ?? ''),
                    'ua' => (string)($rm['ua'] ?? ''),
                    'request_id' => (string)($rm['request_id'] ?? ''),
                ],
                ['domain' => 'profit', 'module' => 'payout_account', 'action' => 'save'],
                false
            );
        } catch (\Throwable $e) {
            // 审计 best-effort：失败不影响收款账户保存结果
        }
        return ['account' => $view, 'saved' => true];
    }

    /** 仅供服务端内部核对/未来代付链路使用；任何接口都不回完整账号 */
    public function decrypt(string $cipherText, string $key): ?string
    {
        $raw = base64_decode($cipherText, true);
        if ($raw === false || strlen($raw) <= self::IV_LEN + self::TAG_LEN) return null;
        $iv = substr($raw, 0, self::IV_LEN);
        $tag = substr($raw, self::IV_LEN, self::TAG_LEN);
        $cipher = substr($raw, self::IV_LEN + self::TAG_LEN);
        $plain = openssl_decrypt($cipher, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        return $plain === false ? null : $plain;
    }

    // ==================================================================
    // 内部
    // ==================================================================

    /** 脱敏视图：不含密文 / 哈希 / 完整账号 / 完整姓名 */
    private function view(array $r): array
    {
        $t = (string)($r['account_type'] ?? '');
        return [
            'id' => (int)($r['id'] ?? 0),
            'account_type' => $t,
            'account_type_text' => self::TYPES[$t] ?? $t,
            'holder_name_masked' => (string)(V6FinanceSupport::maskPersonName((string)($r['holder_name'] ?? '')) ?? ''),
            'bank_name' => (string)($r['bank_name'] ?? ''),
            'account_last4' => (string)($r['account_last4'] ?? ''),
            'account_masked' => (string)($r['account_masked'] ?? ''),
            'is_default' => (int)($r['is_default'] ?? 0) === 1,
            'status' => (int)($r['status'] ?? 1),
            'updated_at' => (string)($r['updated_at'] ?? ''),
        ];
    }

    /** 加密密钥：.env MSD_FINANCE_ACCOUNT_KEY（Base64，解码后 ≥32 字节）；缺失 → fail-closed */
    private function keyOrFail(): string
    {
        $raw = trim((string)env('MSD_FINANCE_ACCOUNT_KEY', ''));
        $key = $raw === '' ? false : base64_decode($raw, true);
        if ($key === false || strlen($key) < 32) {
            throw new \RuntimeException('MSD_FINANCE_ACCOUNT_KEY missing');
        }
        return substr($key, 0, 32);
    }

    private function encrypt(string $plain, string $key): string
    {
        $iv = random_bytes(self::IV_LEN);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LEN);
        if ($cipher === false || strlen($tag) !== self::TAG_LEN) {
            throw new \RuntimeException('role payout account encrypt failed');
        }
        return base64_encode($iv . $tag . $cipher);
    }
}
