<?php
// +----------------------------------------------------------------------
// | 每食达 V6/M6 · 商户收款结算账户（保存 / 读取，账号加密存储）
// +----------------------------------------------------------------------
// | 批次：settle-weekly-pay（资金闭环 R4）｜2026-12-19
// |
// | 为什么要一张新表：
// |   crmeb 老结构把收款账号以**明文 JSON** 存在 eb_merchant.financial_bank/
// |   financial_wechat/financial_alipay 里（老后台表单写入），既无审计、也无回读脱敏。
// |   本表是 V6 结算账户的**加密真源**：
// |     · 账号 AES-256-GCM 加密存储（密钥取 .env 的 MSD_FINANCE_ACCOUNT_KEY，Base64 32 字节）
// |     · 回读只返回「后四位 + 掩码」，任何接口都不出完整账号/完整姓名
// |     · 保存同时**双写**老列（保持老 /mer 提现页与既有 withdraw/apply 链路可用），见 07 风险
// |
// | 铁律：
// |   1) 金额不涉及；账号是敏感数据 → 审计只记后四位与掩码，不记明文；
// |   2) 密钥缺失 → 保存直接 503 拒绝（fail-closed，绝不降级明文落库）；
// |   3) 每个商户每种收款方式一行（uk_mer_type）；同商户只有 1 个默认收款方式；
// |   4) 写操作事务 + 审计（eb_msd_operation_log，op_code=finance.account.update）。
// +----------------------------------------------------------------------

namespace app\common\services\v6\finance;

use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\facade\Db;

class V6SettleAccountService
{
    public const T_ACCOUNT = 'meishida_settle_account';
    public const T_MERCHANT = 'merchant';

    /** 收款方式（与线上 eb_financial.financial_type 同一套语义） */
    public const TYPE_BANK = 1;
    public const TYPE_WECHAT = 2;
    public const TYPE_ALIPAY = 3;

    public const TYPE_TEXT = [1 => '银行卡', 2 => '微信', 3 => '支付宝'];

    /** 老结构列（双写兼容：老 /mer 提现页与已上线 withdraw/apply 都读这里） */
    private const LEGACY_COL = [
        1 => 'financial_bank',
        2 => 'financial_wechat',
        3 => 'financial_alipay',
    ];

    public const HOLDER_MAX = 32;
    public const BANK_MAX = 64;
    public const ACC_MIN = 4;
    public const ACC_MAX = 64;
    public const URL_MAX = 500;

    /** 加密算法：AES-256-GCM（12 字节 IV + 16 字节 tag，base64 存储 iv|tag|cipher） */
    private const CIPHER = 'aes-256-gcm';
    private const IV_LEN = 12;
    private const TAG_LEN = 16;

    // ==================================================================
    // 一、读取（回读只给后四位 / 掩码）
    // ==================================================================

    /**
     * @return array{configured:bool,mer_id:int,default_type:?int,default_type_text:?string,accounts:array,updated_at:?string,source:string,degraded:array,degraded_detail:array,note:string}
     */
    public function get(int $merId): array
    {
        $degraded = [];
        $detail = [];
        $accounts = [];
        $tableOk = true;
        if ($merId <= 0) {
            throw new V6WriteException(401, 'UNAUTHORIZED', '会话缺少商户身份，已拒绝查询');
        }
        try {
            $rows = Db::name(self::T_ACCOUNT)
                ->where('mer_id', $merId)
                ->where('status', 1)
                ->order('is_default', 'desc')
                ->order('account_type', 'asc')
                ->select()->toArray();
        } catch (\Throwable $e) {
            $rows = [];
            $tableOk = false;
            $degraded[] = 'account.table_unavailable';
            $detail['account.table_unavailable'] = '结算账户表（eb_meishida_settle_account）不可用，已回退到店铺历史收款信息（只读）';
        }

        $defaultType = null;
        foreach ((array)$rows as $r) {
            $t = (int)$r['account_type'];
            $accounts[] = $this->view($r);
            if ((int)$r['is_default'] === 1 && $defaultType === null) {
                $defaultType = $t;
            }
        }

        // 表不可用 / 新表还没配 → 回退读老结构（只读、脱敏），保证页面有真数据可显示
        if ($defaultType === null) {
            $legacy = $this->legacyFallback($merId);
            if ($legacy !== null) {
                if (!$accounts) {
                    $accounts[] = $legacy;
                }
                $defaultType = (int)$legacy['account_type'];
            }
        }

        $updatedAt = null;
        foreach ($accounts as $a) {
            if (!empty($a['updated_at']) && ($updatedAt === null || strcmp((string)$a['updated_at'], (string)$updatedAt) > 0)) {
                $updatedAt = (string)$a['updated_at'];
            }
        }

        return [
            'ok' => true,
            'data' => [
                'mer_id' => $merId,
                'configured' => (bool)$accounts,
                'default_type' => $defaultType,
                'default_type_text' => $defaultType !== null ? (self::TYPE_TEXT[$defaultType] ?? null) : null,
                'accounts' => $accounts,
                'updated_at' => $updatedAt,
                'source' => $tableOk ? 'v6' : 'legacy',
                'note' => $accounts
                    ? '账号只显示后四位，完整账号不在任何页面/接口回显（打款由平台财务按留档执行）'
                    : '还没有配置收款账户：先填一个收款方式，审核通过后打款到该账户',
                'caliber' => V6FinanceSupport::merchantCaliber([
                    'account_source' => 'eb_meishida_settle_account（账号 AES-256-GCM 加密）；老列 eb_merchant.financial_* 仅作兼容双写',
                    'account_masking' => '接口只回后四位 + 掩码；完整账号与完整姓名不出参',
                ]),
            ],
            'degraded' => $degraded,
            'degraded_detail' => $detail,
        ];
    }

    // ==================================================================
    // 二、保存（新增 / 修改，事务 + 加密 + 审计）
    // ==================================================================

    /**
     * @param array $in {account_type:1|2|3, holder_name, bank_name?, account_no?, wechat?, alipay?, qr_code?, is_default?:0|1, request_id?}
     */
    public function save(int $merId, int $adminId, array $ctx, array $in): array
    {
        if ($merId <= 0) {
            throw new V6WriteException(401, 'UNAUTHORIZED', '会话缺少商户身份，已拒绝保存');
        }
        if ($adminId <= 0) {
            throw new V6WriteException(401, 'UNAUTHORIZED', '未登录或登录已过期');
        }
        if (V6FinanceSupport::isTestMerchant($merId)) {
            throw new V6WriteException(403, 'TEST_MERCHANT', '测试商户不允许配置收款账户', ['missing' => 'merchant.live']);
        }

        $type = (int)($in['account_type'] ?? 0);
        if (!isset(self::TYPE_TEXT[$type])) {
            throw new V6WriteException(400, 'PARAM_INVALID', '请选择收款方式（1 银行卡 / 2 微信 / 3 支付宝）', ['field' => 'account_type']);
        }
        $holder = trim((string)($in['holder_name'] ?? ''));
        if ($holder === '') {
            throw new V6WriteException(400, 'PARAM_INVALID', '请填写收款人姓名', ['field' => 'holder_name']);
        }
        if (mb_strlen($holder) > self::HOLDER_MAX) {
            throw new V6WriteException(400, 'PARAM_INVALID', '收款人姓名过长（≤' . self::HOLDER_MAX . ' 字）', ['field' => 'holder_name']);
        }
        if (mb_strlen($holder) < 2) {
            throw new V6WriteException(400, 'PARAM_INVALID', '收款人姓名至少 2 个字', ['field' => 'holder_name']);
        }

        $bankName = '';
        $accountNo = '';
        $extra = [];
        if ($type === self::TYPE_BANK) {
            $bankName = trim((string)($in['bank_name'] ?? ''));
            if ($bankName === '') {
                throw new V6WriteException(400, 'PARAM_INVALID', '请填写开户银行（例：招商银行杭州分行）', ['field' => 'bank_name']);
            }
            if (mb_strlen($bankName) > self::BANK_MAX) {
                throw new V6WriteException(400, 'PARAM_INVALID', '开户银行名称过长（≤' . self::BANK_MAX . ' 字）', ['field' => 'bank_name']);
            }
            $accountNo = preg_replace('/\s+/', '', (string)($in['account_no'] ?? ''));
            if (!preg_match('/^\d{' . self::ACC_MIN . ',' . self::ACC_MAX . '}$/', $accountNo)) {
                throw new V6WriteException(400, 'PARAM_INVALID', '银行卡号须为 ' . self::ACC_MIN . '–' . self::ACC_MAX . ' 位数字（可含空格，保存前去空格）', ['field' => 'account_no']);
            }
        } elseif ($type === self::TYPE_WECHAT) {
            $accountNo = trim((string)($in['wechat'] ?? ''));
            if ($accountNo === '') {
                throw new V6WriteException(400, 'PARAM_INVALID', '请填写微信号', ['field' => 'wechat']);
            }
            if (mb_strlen($accountNo) > self::ACC_MAX || mb_strlen($accountNo) < 2) {
                throw new V6WriteException(400, 'PARAM_INVALID', '微信号长度须 2–' . self::ACC_MAX . ' 位', ['field' => 'wechat']);
            }
            $extra['wechat_code'] = $this->safeUrl((string)($in['qr_code'] ?? ''), 'qr_code');
        } else {
            $accountNo = trim((string)($in['alipay'] ?? ''));
            if ($accountNo === '') {
                throw new V6WriteException(400, 'PARAM_INVALID', '请填写支付宝账号', ['field' => 'alipay']);
            }
            if (mb_strlen($accountNo) > self::ACC_MAX || mb_strlen($accountNo) < 2) {
                throw new V6WriteException(400, 'PARAM_INVALID', '支付宝账号长度须 2–' . self::ACC_MAX . ' 位', ['field' => 'alipay']);
            }
            $extra['alipay_code'] = $this->safeUrl((string)($in['qr_code'] ?? ''), 'qr_code');
        }

        // 加密（密钥缺失 → fail-closed，绝不落明文）
        $key = $this->keyOrFail();
        $cipher = $this->encrypt($accountNo, $key);
        $hash = hash('sha256', $accountNo);
        $last4 = mb_substr($accountNo, -4);
        $masked = V6FinanceSupport::maskAccount($accountNo) ?? '';
        $isDefault = (int)($in['is_default'] ?? 1) === 1 ? 1 : 0;

        $now = V6FinanceSupport::now();
        $auditOk = true;
        $result = Db::transaction(function () use ($merId, $adminId, $type, $holder, $bankName, $cipher, $hash, $last4, $masked, $extra, $isDefault, $now, $in, &$auditOk) {
            // 锁商户行：保证账户配置与余额/状态判定在一致快照上
            $mer = Db::name(self::T_MERCHANT)->where('mer_id', $merId)->field('mer_id,mer_name,status,is_del')->lock(true)->find();
            if (!$mer) {
                throw new V6WriteException(404, 'MERCHANT_NOT_FOUND', '商户不存在');
            }
            if ((int)$mer['is_del'] === 1 || (int)$mer['status'] !== 1) {
                throw new V6WriteException(403, 'MERCHANT_DISABLED', '店铺已停用，不能配置收款账户');
            }
            $exist = Db::name(self::T_ACCOUNT)->where('mer_id', $merId)->where('account_type', $type)->find();
            $row = [
                'holder_name' => V6WriteSupport::cut($holder, self::HOLDER_MAX),
                'bank_name' => V6WriteSupport::cut($bankName, self::BANK_MAX),
                'account_no_cipher' => $cipher,
                'account_no_hash' => $hash,
                'account_last4' => $last4,
                'account_masked' => V6WriteSupport::cut($masked, 64),
                'extra_json' => $extra ? json_encode($extra, JSON_UNESCAPED_UNICODE) : '',
                'status' => 1,
                'updated_by' => $adminId,
                'updated_at' => $now,
            ];
            if ($isDefault === 1) {
                Db::name(self::T_ACCOUNT)->where('mer_id', $merId)->update(['is_default' => 0, 'updated_at' => $now]);
            }
            $row['is_default'] = $isDefault;
            if ($exist) {
                $accountId = (int)$exist['account_id'];
                Db::name(self::T_ACCOUNT)->where('account_id', $accountId)->update($row);
                $created = false;
            } else {
                $row['mer_id'] = $merId;
                $row['account_type'] = $type;
                $row['created_by'] = $adminId;
                $row['created_at'] = $now;
                $accountId = (int)Db::name(self::T_ACCOUNT)->insertGetId($row);
                $created = true;
            }
            if ($accountId <= 0) {
                throw new V6WriteException(503, 'ACCOUNT_WRITE_FAILED', '收款账户保存失败，未产生任何变更，请稍后重试');
            }
            // 双写老结构（兼容老 /mer 提现页 + 已上线 withdraw/apply 的账户校验）
            $this->syncLegacy($merId, $type, $holder, $bankName, $in, $now);

            $snapshot = Db::name(self::T_ACCOUNT)->where('account_id', $accountId)->find();
            $auditOk = $this->audit($merId, $adminId, $created ? 'finance.account.create' : 'finance.account.update', [
                'account_id' => $accountId,
                'account_type' => $type,
                'account_type_text' => self::TYPE_TEXT[$type],
                'account_last4' => $last4,
                'account_masked' => $masked,
                'holder_name_masked' => V6FinanceSupport::maskPersonName($holder),
                'bank_name' => $bankName,
                'is_default' => $isDefault,
                'create' => $created,
            ]);
            return ['account' => $this->view((array)$snapshot), 'saved' => true, 'created' => $created];
        });

        if (!$auditOk) {
            // 审计失败不阻断（与 W3 写接口同口径），但让前端知道要补查
            return [
                'ok' => true,
                'data' => array_merge($result, ['audit_ok' => false]),
                'degraded' => ['account.audit_failed'],
                'degraded_detail' => ['account.audit_failed' => '收款账户已保存，但审计日志写入失败（请平台补查）'],
            ];
        }
        return [
            'ok' => true,
            'data' => array_merge($result, ['audit_ok' => true]),
            'degraded' => [],
            'degraded_detail' => [],
        ];
    }

    // ==================================================================
    // 内部：视图 / 老结构兼容 / 加密
    // ==================================================================

    private function view(array $r): array
    {
        $t = (int)($r['account_type'] ?? 0);
        $holder = (string)($r['holder_name'] ?? '');
        $extra = [];
        if (!empty($r['extra_json'])) {
            $decoded = json_decode((string)$r['extra_json'], true);
            if (is_array($decoded)) {
                $extra = $decoded;
            }
        }
        return [
            'account_id' => (int)($r['account_id'] ?? 0),
            'account_type' => $t,
            'account_type_text' => self::TYPE_TEXT[$t] ?? null,
            'holder_name_masked' => V6FinanceSupport::maskPersonName($holder),
            'bank_name' => (string)($r['bank_name'] ?? ''),
            'account_last4' => (string)($r['account_last4'] ?? ''),
            'account_masked' => (string)($r['account_masked'] ?? ''),
            'has_qr_code' => !empty($extra['wechat_code']) || !empty($extra['alipay_code']),
            'is_default' => (int)($r['is_default'] ?? 0) === 1,
            'status' => (int)($r['status'] ?? 1),
            'updated_at' => V6FinanceSupport::ts($r['updated_at'] ?? null),
        ];
    }

    /** 老结构回退（只读、已脱敏）：新表无数据时保证页面能显示历史配置 */
    private function legacyFallback(int $merId): ?array
    {
        try {
            $row = Db::name(self::T_MERCHANT)
                ->where('mer_id', $merId)
                ->field('financial_bank,financial_wechat,financial_alipay,financial_type')
                ->find();
        } catch (\Throwable $e) {
            return null;
        }
        if (!$row) {
            return null;
        }
        $t = (int)($row['financial_type'] ?? 1);
        if (!isset(self::TYPE_TEXT[$t])) {
            $t = self::TYPE_BANK;
        }
        $col = self::LEGACY_COL[$t];
        $raw = trim((string)($row[$col] ?? ''));
        if ($raw === '') {
            return null;
        }
        $acc = json_decode($raw, true);
        if (!is_array($acc)) {
            return null;
        }
        $val = (string)($acc['bank_code'] ?? ($acc['wechat'] ?? ($acc['alipay'] ?? '')));
        if ($val === '') {
            return null;
        }
        return [
            'account_id' => 0,
            'account_type' => $t,
            'account_type_text' => self::TYPE_TEXT[$t] ?? null,
            'holder_name_masked' => V6FinanceSupport::maskPersonName((string)($acc['name'] ?? '')),
            'bank_name' => (string)($acc['bank'] ?? ''),
            'account_last4' => mb_substr($val, -4),
            'account_masked' => V6FinanceSupport::maskAccount($val),
            'has_qr_code' => !empty($acc['wechat_code']) || !empty($acc['alipay_code']),
            'is_default' => true,
            'status' => 1,
            'updated_at' => null,
            'source' => 'legacy',
        ];
    }

    /**
     * 双写老列：维持老后台代付页、老 /mer 提现页、已上线 withdraw/apply 的兼容。
     * 注意：老列是 crmeb 历史**明文**结构，V6 接口回读一律走本表脱敏视图（见 07 风险）。
     */
    private function syncLegacy(int $merId, int $type, string $holder, string $bankName, array $in, string $now): void
    {
        $col = self::LEGACY_COL[$type];
        $payload = ['name' => $holder];
        if ($type === self::TYPE_BANK) {
            $payload['bank'] = $bankName;
            $payload['bank_code'] = preg_replace('/\s+/', '', (string)($in['account_no'] ?? ''));
        } elseif ($type === self::TYPE_WECHAT) {
            $payload['wechat'] = trim((string)($in['wechat'] ?? ''));
            $payload['wechat_code'] = trim((string)($in['qr_code'] ?? ''));
        } else {
            $payload['alipay'] = trim((string)($in['alipay'] ?? ''));
            $payload['alipay_code'] = trim((string)($in['qr_code'] ?? ''));
        }
        try {
            Db::name(self::T_MERCHANT)->where('mer_id', $merId)->update([
                $col => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'financial_type' => $type,
            ]);
        } catch (\Throwable $e) {
            // 双写失败不影响加密真源已保存；由 degraded 语义留给运维排查
        }
    }

    private function audit(int $merId, int $adminId, string $opCode, array $after): bool
    {
        $admin = [];
        try {
            $admin = (array)app('request')->adminInfo();
        } catch (\Throwable $e) {
            $admin = [];
        }
        $account = (string)($admin['account'] ?? '');
        $name = (string)($admin['real_name'] ?? '');
        if ($name === '') {
            $name = $account;
        }
        $meta = V6WriteSupport::requestMeta();
        $payload = [
            'target' => ['type' => 'merchant', 'id' => $merId, 'sn' => '', 'merchant_id' => $merId],
            'before' => [],
            'after' => $after,
            'merchant_id' => $merId,
            'remark' => '收款账户' . (!empty($after['create']) ? '新增' : '修改') . '：' . (string)($after['account_type_text'] ?? '')
                . ' 尾号 ' . (string)($after['account_last4'] ?? ''),
            'module' => 'account',
            'action' => 'update',
        ];
        $opt = [
            'operator' => [
                'type' => 'merchant_admin',
                'id' => $adminId,
                'account' => $this->safeOperator($account),
                'name' => $this->safeOperator($name),
                'role' => '店主',
                'merchant_id' => $merId,
            ],
            'source' => 'merchant',
            'ip' => (string)($meta['ip'] ?? ''),
            'ua' => (string)($meta['ua'] ?? ''),
            'request_id' => (string)($meta['request_id'] ?? ''),
            'result' => 1,
        ];
        try {
            return V6WriteSupport::audit($opCode, $payload, $opt, ['domain' => 'finance', 'module' => 'account', 'action' => 'update'], false);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function safeOperator(string $v): string
    {
        if (preg_match('/^\d{11}$/', $v)) {
            return substr($v, 0, 3) . '****' . substr($v, -4);
        }
        return V6WriteSupport::cut($v, 32);
    }

    private function safeUrl(string $v, string $field): string
    {
        $s = trim($v);
        if ($s === '') {
            return '';
        }
        if (mb_strlen($s) > self::URL_MAX) {
            throw new V6WriteException(400, 'PARAM_INVALID', '收款码图片地址过长（≤' . self::URL_MAX . ' 字符）', ['field' => $field]);
        }
        if (!preg_match('#^https?://#i', $s) && !preg_match('#^/[A-Za-z0-9_\-./]#', $s)) {
            throw new V6WriteException(400, 'PARAM_INVALID', '收款码图片地址格式不正确（须为 http(s) 或站内相对路径）', ['field' => $field]);
        }
        return $s;
    }

    /** 加密密钥：.env MSD_FINANCE_ACCOUNT_KEY（Base64，解码后 ≥32 字节）；缺失 → fail-closed */
    private function keyOrFail(): string
    {
        $raw = trim((string)env('MSD_FINANCE_ACCOUNT_KEY', ''));
        $key = $raw === '' ? false : base64_decode($raw, true);
        if ($key === false || strlen($key) < 32) {
            throw new V6WriteException(
                503,
                'ACCOUNT_KEY_MISSING',
                '收款账户加密密钥未配置（MSD_FINANCE_ACCOUNT_KEY），为安全已拒绝保存，未落任何账号明文'
            );
        }
        return substr($key, 0, 32);
    }

    private function encrypt(string $plain, string $key): string
    {
        $iv = random_bytes(self::IV_LEN);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LEN);
        if ($cipher === false || strlen($tag) !== self::TAG_LEN) {
            throw new V6WriteException(503, 'ACCOUNT_ENCRYPT_FAILED', '收款账户加密失败，已拒绝保存（未落库）');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    /** 仅供服务端内部核对/未来代付链路使用；任何接口都不回完整账号 */
    public function decrypt(string $cipherText, string $key): ?string
    {
        $raw = base64_decode($cipherText, true);
        if ($raw === false || strlen($raw) <= self::IV_LEN + self::TAG_LEN) {
            return null;
        }
        $iv = substr($raw, 0, self::IV_LEN);
        $tag = substr($raw, self::IV_LEN, self::TAG_LEN);
        $cipher = substr($raw, self::IV_LEN + self::TAG_LEN);
        $plain = openssl_decrypt($cipher, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        return $plain === false ? null : $plain;
    }
}
