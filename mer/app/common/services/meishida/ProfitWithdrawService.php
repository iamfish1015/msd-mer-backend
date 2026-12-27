<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线「分润提现审批」服务（平台端 · fix wave 1 · W1-F）
// ----------------------------------------------------------------------
// 数据源：eb_meishida_withdraw（source='profit' 的角色分润提现单）。
// 旧 CRMEB 后台同源路径：app/controller/admin/meishida/Settlement.php
//   withdrawLst  → MeishidaWithdrawRepository::list()
//   withdrawAudit→ MeishidaWithdrawRepository::audit($id,$status,$adminId,$remark)
//                  通过=status 1（待打款），驳回=status 3（驳回）；余额语义不变：
//                  申请即软冻结（待审/待打款/已打款都计入已占用），驳回/取消自动释放；通过不搬资金。
//   withdrawPay  → MeishidaWithdrawRepository::pay($id,$adminId,$voucher,$remark)
//                  status 1 → 2（已打款），pay_channel=manual，pay_state=SUCCESS，pay_time 落库。
// 本服务只做「筛选 source=profit + 出参整形 + 解密收款账号 + 审计」，状态机与余额语义直接复用上述仓储。
// 安全：
//   · 完整收款账号只在 detail() 返回，且返回前必须先写审计 profit.withdraw.view_account（must=true，
//     写失败则抛错、不返回账号）；列表/其他任何地方只出现掩码。
//   · 解密走 RolePayoutRepository::revealForUid()（AES-256-GCM，密钥缺失/解密失败 → null，fail-closed）。
// 审计：profit.withdraw.view_account / profit.withdraw.decide / profit.withdraw.pay。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\MeishidaWithdrawRepository;
use app\common\repositories\meishida\RolePayoutRepository;
use app\common\services\v6\V6Support;
use app\common\services\v6write\V6WriteException;
use app\common\services\v6write\V6WriteSupport;
use think\exception\ValidateException;
use think\facade\Db;

class ProfitWithdrawService
{
    const T = 'meishida_withdraw';
    const SRC = 'profit';

    const ST_WAIT = MeishidaWithdrawRepository::STATUS_WAIT;           // 0
    const ST_APPROVED = MeishidaWithdrawRepository::STATUS_APPROVED;   // 1
    const ST_PAID = MeishidaWithdrawRepository::STATUS_PAID;           // 2
    const ST_REJECTED = MeishidaWithdrawRepository::STATUS_REJECTED;   // 3
    const ST_CANCELED = MeishidaWithdrawRepository::STATUS_CANCELED;   // 4

    const ST_TEXT = [
        0 => '待审核',
        1 => '待打款',
        2 => '已打款',
        3 => '已驳回',
        4 => '已取消',
    ];

    const ACCOUNT_TYPE_TEXT = [
        'bank' => '银行卡',
        'alipay' => '支付宝',
        'wechat' => '微信零钱',
    ];

    // ==================================================================
    // 读
    // ==================================================================

    /**
     * 分润提现列表（source='profit'）。
     * @param array $filters status(空/all/0-4/pending|approved|paid|rejected|canceled), keyword
     * @return array{list:array,total:int,page:int,pageSize:int,counts:array}
     */
    public function lst(array $filters, int $page, int $pageSize): array
    {
        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        $status = $this->parseStatus($filters['status'] ?? '');
        $keyword = trim((string)($filters['keyword'] ?? ''));

        $build = function () use ($keyword) {
            $q = Db::name(self::T)->alias('a')->leftJoin('user u', 'u.uid = a.uid')
                ->where('a.source', self::SRC);
            if ($keyword !== '') {
                $like = '%' . addcslashes($keyword, '%_\\') . '%';
                $isDigits = ctype_digit($keyword);
                $q->where(function ($w) use ($keyword, $like, $isDigits) {
                    $w->where('a.withdraw_sn', 'like', $like)
                        ->whereOr('u.nickname', 'like', $like)
                        ->whereOr('u.real_name', 'like', $like)
                        ->whereOr('u.phone', 'like', $like)
                        ->whereOr('a.account_info', 'like', $like);
                    if ($isDigits) {
                        $w->whereOr('a.uid', (int)$keyword);
                    }
                });
            }
            return $q;
        };

        $countQ = $build();
        if ($status !== null) {
            $countQ->where('a.status', $status);
        }
        $total = (int)$countQ->count();

        $rows = $build();
        if ($status !== null) {
            $rows->where('a.status', $status);
        }
        $rows = $rows->field('a.*,u.nickname,u.real_name,u.phone')
            ->order('a.withdraw_id desc')->page($page, $pageSize)->select()->toArray();

        $list = [];
        foreach ($rows as $r) {
            $list[] = $this->shapeRow($r, false);
        }

        return [
            'list' => $list,
            'total' => $total,
            'page' => $page,
            'pageSize' => $pageSize,
            'counts' => $this->counts($keyword),
        ];
    }

    /**
     * 分润提现详情 + 完整收款账号（每次查看写审计 profit.withdraw.view_account，must=true）。
     * 审计失败 → 抛 V6WriteException，不返回账号。
     */
    public function detail(int $id, array $operator): array
    {
        if ($id <= 0) {
            throw new ValidateException('缺少提现单 ID');
        }
        $row = $this->findProfitRow($id);
        if (!$row) {
            throw new ValidateException('分润提现单不存在');
        }
        $user = Db::name('user')->where('uid', (int)$row['uid'])
            ->field('uid,nickname,real_name,phone')->find() ?: [];
        $merged = array_merge($row, [
            'nickname' => $user['nickname'] ?? '',
            'real_name' => $user['real_name'] ?? '',
            'phone' => $user['phone'] ?? '',
        ]);

        $withdraw = $this->shapeRow($merged, true);

        // 解密当前默认收款账户（仅此接口；列表/日志一律不出现明文）
        $acct = $this->revealAccount((int)$row['uid']);

        $account = null;
        $degraded = [];
        if ($acct === null) {
            $degraded[] = 'withdraw.payout_account_unavailable';
        } else {
            $account = [
                'account_id' => (int)$acct['account_id'],
                'account_type' => (string)$acct['account_type'],
                'account_type_text' => (string)$acct['account_type_text'],
                'holder_name' => (string)$acct['holder_name'],
                'account_no' => (string)$acct['account_no'],
                'bank_name' => (string)$acct['bank_name'],
                'account_masked' => (string)$acct['account_masked'],
                'updated_at' => (string)$acct['updated_at'],
            ];
        }
        // 申请后收款账户被改过？提现单只落掩码（account_info），与当前账户掩码核对不一致 → 提示财务先核对
        $matches = null;
        if ($acct !== null) {
            $masked = (string)$acct['account_masked'];
            $applied = (string)($row['account_info'] ?? '');
            $matches = ($masked !== '' && mb_strpos($applied, $masked) !== false);
            if (!$matches) {
                $degraded[] = 'withdraw.account_changed_after_apply';
            }
        }

        // 必须先写审计再返回（must=true：审计写失败 → 抛错回滚，不返回账号）
        $this->auditViewAccount($row, $acct, $operator);

        return [
            'withdraw' => $withdraw,
            'account' => $account,
            'account_decrypted' => $account !== null,
            'account_matches_apply' => $matches,
            'degraded' => $degraded,
        ];
    }

    // ==================================================================
    // 写
    // ==================================================================

    /** 审批：approve=1 通过（status 0→1 待打款）；approve=0 驳回（status 0→3，remark 必填）。 */
    public function decide(int $id, int $approve, string $remark, array $operator): array
    {
        if ($id <= 0) {
            throw new ValidateException('缺少提现单 ID');
        }
        if ($approve !== 0 && $approve !== 1) {
            throw new ValidateException('approve 只能是 0（驳回）或 1（通过）');
        }
        $remark = trim($remark);
        if ($approve === 0 && $remark === '') {
            throw new ValidateException('驳回必须填写原因');
        }
        $remark = V6WriteSupport::cut($remark, 255);
        $adminId = (int)($operator['id'] ?? 0);
        $toStatus = $approve === 1 ? self::ST_APPROVED : self::ST_REJECTED;

        return Db::transaction(function () use ($id, $approve, $remark, $operator, $adminId, $toStatus) {
            $row = $this->findProfitRow($id, true);
            if (!$row) {
                throw new ValidateException('分润提现单不存在');
            }
            if ((int)$row['status'] !== self::ST_WAIT) {
                throw new ValidateException('该申请不在待审核状态');
            }
            $before = $this->auditSnapshot($row);
            /** @var MeishidaWithdrawRepository $repo */
            $repo = app()->make(MeishidaWithdrawRepository::class);
            // 与旧后台 Settlement::withdrawAudit 同一路径（软冻结口径不变：通过不搬资金，驳回自动释放占用）
            $repo->audit($id, $toStatus, $adminId, $remark, true);
            $fresh = $this->findProfitRow($id, false);
            $after = $this->auditSnapshot($fresh ?: array_merge($row, ['status' => $toStatus, 'admin_remark' => $remark]));
            $this->writeAudit('decide', $id, $before, $after, $operator,
                ($approve === 1 ? '通过' : '驳回') . '分润提现' . ($remark !== '' ? '：' . $remark : ''));

            return [
                'id' => $id,
                'withdraw_id' => $id,
                'approve' => $approve,
                'status' => $toStatus,
                'status_text' => self::ST_TEXT[$toStatus] ?? '',
                'remark' => $remark,
            ];
        });
    }

    /** 登记打款：status 1（待打款）→ 2（已打款），可带备注/凭证号。 */
    public function pay(int $id, string $remark, string $voucher, array $operator): array
    {
        if ($id <= 0) {
            throw new ValidateException('缺少提现单 ID');
        }
        $remark = V6WriteSupport::cut(trim($remark), 255);
        $voucher = V6WriteSupport::cut(trim($voucher), 255);
        $adminId = (int)($operator['id'] ?? 0);

        return Db::transaction(function () use ($id, $remark, $voucher, $operator, $adminId) {
            $row = $this->findProfitRow($id, true);
            if (!$row) {
                throw new ValidateException('分润提现单不存在');
            }
            if ((int)$row['status'] !== self::ST_APPROVED) {
                throw new ValidateException('请先审核通过再登记打款');
            }
            $before = $this->auditSnapshot($row);
            /** @var MeishidaWithdrawRepository $repo */
            $repo = app()->make(MeishidaWithdrawRepository::class);
            // 与旧后台 Settlement::withdrawPay 同一路径（status=2, pay_channel=manual, pay_state=SUCCESS）
            $repo->pay($id, $adminId, $voucher, $remark, true);
            $fresh = $this->findProfitRow($id, false);
            $after = $this->auditSnapshot($fresh ?: array_merge($row, ['status' => self::ST_PAID]));
            $this->writeAudit('pay', $id, $before, $after, $operator,
                '分润提现登记已打款' . ($remark !== '' ? '：' . $remark : ''));

            return [
                'id' => $id,
                'withdraw_id' => $id,
                'status' => self::ST_PAID,
                'status_text' => self::ST_TEXT[self::ST_PAID],
                'pay_time' => (string)($fresh['pay_time'] ?? ''),
                'remark' => $remark,
            ];
        });
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function parseStatus($raw): ?int
    {
        $s = strtolower(trim((string)$raw));
        if ($s === '' || $s === 'all') {
            return null;
        }
        $alias = [
            'pending' => self::ST_WAIT, 'wait' => self::ST_WAIT, '待审核' => self::ST_WAIT,
            'approved' => self::ST_APPROVED, '待打款' => self::ST_APPROVED,
            'paid' => self::ST_PAID, '已打款' => self::ST_PAID,
            'rejected' => self::ST_REJECTED, '已驳回' => self::ST_REJECTED,
            'canceled' => self::ST_CANCELED, 'cancelled' => self::ST_CANCELED, '已取消' => self::ST_CANCELED,
        ];
        if (isset($alias[$s])) {
            return $alias[$s];
        }
        if (in_array($s, ['0', '1', '2', '3', '4'], true)) {
            return (int)$s;
        }
        throw new ValidateException('status 仅支持 0待审核 / 1待打款 / 2已打款 / 3已驳回 / 4已取消 / all');
    }

    /**
     * 解密该 uid 当前默认有效收款账户（eb_meishida_role_payout_account，AES-256-GCM）。
     * 复用 RolePayoutRepository::decrypt()；密钥 .env MSD_FINANCE_ACCOUNT_KEY（Base64，≥32 字节）。
     * 无账户 / 密钥缺失 / 解密失败 → null（fail-closed）。仅 detail() 可调用，调用前必须已写审计。
     * @return array|null
     */
    private function revealAccount(int $uid): ?array
    {
        if ($uid <= 0) {
            return null;
        }
        try {
            $row = Db::name(RolePayoutRepository::TABLE)->where('uid', $uid)->where('status', 1)
                ->order('is_default desc, id asc')->find();
            if (!$row) {
                return null;
            }
            $cipher = (string)($row['account_no_cipher'] ?? '');
            if ($cipher === '') {
                return null;
            }
            $rawKey = trim((string)env('MSD_FINANCE_ACCOUNT_KEY', ''));
            $key = $rawKey === '' ? false : base64_decode($rawKey, true);
            if ($key === false || strlen($key) < 32) {
                return null;
            }
            /** @var RolePayoutRepository $payout */
            $payout = app()->make(RolePayoutRepository::class);
            $plain = $payout->decrypt($cipher, substr($key, 0, 32));
            if ($plain === null || $plain === '') {
                return null;
            }
            $t = (string)($row['account_type'] ?? '');
            return [
                'account_id' => (int)($row['id'] ?? 0),
                'account_type' => $t,
                'account_type_text' => (string)(RolePayoutRepository::TYPES[$t] ?? $t),
                'holder_name' => (string)($row['holder_name'] ?? ''),
                'account_no' => (string)$plain,
                'bank_name' => (string)($row['bank_name'] ?? ''),
                'account_masked' => (string)($row['account_masked'] ?? ''),
                'updated_at' => (string)($row['updated_at'] ?? ''),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** 按来源过滤：只允许操作 source='profit' 的提现单 */
    private function findProfitRow(int $id, bool $forUpdate = false): ?array
    {
        $q = Db::name(self::T)->where('withdraw_id', $id)->where('source', self::SRC);
        if ($forUpdate) {
            $q->lock(true);
        }
        $row = $q->find();
        return $row ?: null;
    }

    /** 列表行 / 详情基础字段（仅掩码，绝不含完整账号） */
    private function shapeRow(array $r, bool $detail): array
    {
        $uid = (int)($r['uid'] ?? 0);
        $name = trim((string)($r['real_name'] ?? ''));
        if ($name === '') {
            $name = trim((string)($r['nickname'] ?? ''));
        }
        if ($name === '') {
            $name = '用户' . $uid;
        }
        $st = (int)($r['status'] ?? 0);
        $type = (string)($r['account_type'] ?? '');
        $out = [
            'withdraw_id' => (int)($r['withdraw_id'] ?? 0),
            'withdraw_sn' => (string)($r['withdraw_sn'] ?? ''),
            'uid' => $uid,
            'uid_name' => V6WriteSupport::cut($name, 64),
            'phone_masked' => V6Support::maskPhone((string)($r['phone'] ?? '')),
            'source' => (string)($r['source'] ?? ''),
            'amount' => number_format((float)($r['amount'] ?? 0), 2, '.', ''),
            'amount_cents' => (int)round((float)($r['amount'] ?? 0) * 100),
            'fee' => number_format((float)($r['fee'] ?? 0), 2, '.', ''),
            'tax' => number_format((float)($r['tax'] ?? 0), 2, '.', ''),
            'net_amount' => number_format((float)($r['net_amount'] ?? 0), 2, '.', ''),
            'net_amount_cents' => (int)round((float)($r['net_amount'] ?? 0) * 100),
            'status' => $st,
            'status_text' => self::ST_TEXT[$st] ?? ('状态' . $st),
            'account_type' => $type,
            'account_type_text' => self::ACCOUNT_TYPE_TEXT[$type] ?? $type,
            'account_info_masked' => (string)($r['account_info'] ?? ''),
            'remark' => (string)($r['remark'] ?? ''),
            'create_time' => $r['create_time'] ?? null,
            'audit_time' => $r['audit_time'] ?? null,
            'pay_time' => $r['pay_time'] ?? null,
        ];
        if ($detail) {
            $out['wallet_type'] = (string)($r['wallet_type'] ?? '');
            $out['admin_id'] = (int)($r['admin_id'] ?? 0);
            $out['admin_remark'] = (string)($r['admin_remark'] ?? '');
            $out['pay_channel'] = (string)($r['pay_channel'] ?? '');
            $out['pay_state'] = (string)($r['pay_state'] ?? '');
            $out['pay_voucher'] = (string)($r['pay_voucher'] ?? '');
            $out['update_time'] = $r['update_time'] ?? null;
        }
        return $out;
    }

    /** 各状态计数（source=profit；按 keyword 过滤，不受 status 筛选影响） */
    private function counts(string $keyword): array
    {
        $q = Db::name(self::T)->alias('a')->leftJoin('user u', 'u.uid = a.uid')->where('a.source', self::SRC);
        if ($keyword !== '') {
            $like = '%' . addcslashes($keyword, '%_\\') . '%';
            $isDigits = ctype_digit($keyword);
            $q->where(function ($w) use ($keyword, $like, $isDigits) {
                $w->where('a.withdraw_sn', 'like', $like)
                    ->whereOr('u.nickname', 'like', $like)
                    ->whereOr('u.real_name', 'like', $like)
                    ->whereOr('u.phone', 'like', $like)
                    ->whereOr('a.account_info', 'like', $like);
                if ($isDigits) {
                    $w->whereOr('a.uid', (int)$keyword);
                }
            });
        }
        $rows = $q->field('a.status, COUNT(*) AS c')->group('a.status')->select()->toArray();
        $by = [0 => 0, 1 => 0, 2 => 0, 3 => 0, 4 => 0];
        foreach ($rows as $r) {
            $s = (int)$r['status'];
            if (isset($by[$s])) {
                $by[$s] = (int)$r['c'];
            }
        }
        $all = array_sum($by);
        return [
            'all' => $all,
            '0' => $by[0], '1' => $by[1], '2' => $by[2], '3' => $by[3], '4' => $by[4],
            'pending' => $by[0],
            'approved' => $by[1],
            'paid' => $by[2],
            'rejected' => $by[3],
            'canceled' => $by[4],
        ];
    }

    /** 审计快照：只有单号/金额/状态，绝不写收款账号（明文或掩码） */
    private function auditSnapshot(array $r): array
    {
        return [
            'withdraw_id' => (int)($r['withdraw_id'] ?? 0),
            'withdraw_sn' => (string)($r['withdraw_sn'] ?? ''),
            'uid' => (int)($r['uid'] ?? 0),
            'amount' => number_format((float)($r['amount'] ?? 0), 2, '.', ''),
            'status' => (int)($r['status'] ?? 0),
            'status_text' => self::ST_TEXT[(int)($r['status'] ?? 0)] ?? '',
            'account_type' => (string)($r['account_type'] ?? ''),
            'pay_channel' => (string)($r['pay_channel'] ?? ''),
            'pay_state' => (string)($r['pay_state'] ?? ''),
            'admin_remark' => (string)($r['admin_remark'] ?? ''),
        ];
    }

    /** 查看完整收款账号审计（must=true：写失败抛错，调用方不得继续返回账号） */
    private function auditViewAccount(array $row, ?array $acct, array $operator): void
    {
        $rm = V6WriteSupport::requestMeta();
        $opt = [
            'source' => AuditCodes::SRC_PLATFORM,
            'operator' => $operator,
            'result' => AuditCodes::RESULT_OK,
            'ip' => $rm['ip'],
            'ua' => $rm['ua'],
            'request_id' => $rm['request_id'],
        ];
        $accountNo = $acct !== null ? (string)$acct['account_no'] : '';
        $after = [
            'withdraw_id' => (int)($row['withdraw_id'] ?? 0),
            'withdraw_sn' => (string)($row['withdraw_sn'] ?? ''),
            'uid' => (int)($row['uid'] ?? 0),
            'account_decrypted' => $acct !== null,
            'account_type' => $acct !== null ? (string)$acct['account_type'] : (string)($row['account_type'] ?? ''),
            // 审计只留后四位，绝不落完整账号
            'account_last4' => mb_strlen($accountNo) > 4 ? mb_substr($accountNo, -4) : '',
        ];
        try {
            V6WriteSupport::audit(
                'profit.withdraw.view_account',
                [
                    'target' => ['type' => 'meishida_withdraw', 'id' => (int)($row['withdraw_id'] ?? 0), 'sn' => (string)($row['withdraw_sn'] ?? '')],
                    'before' => [],
                    'after' => $after,
                    'merchant_id' => 0,
                    'module' => 'withdraw',
                    'action' => 'view_account',
                    'remark' => '查看分润提现完整收款账号（withdraw_id=' . (int)($row['withdraw_id'] ?? 0) . '）',
                ],
                $opt,
                ['domain' => 'profit', 'module' => 'withdraw', 'action' => 'view_account'],
                true
            );
        } catch (V6WriteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new V6WriteException(500, 'AUDIT_WRITE_FAILED', '操作审计写入失败，已拒绝返回收款账号，请稍后重试');
        }
    }

    private function writeAudit(
        string $action,
        int $id,
        array $before,
        array $after,
        array $operator,
        string $remark
    ): void {
        $rm = V6WriteSupport::requestMeta();
        $opt = [
            'source' => AuditCodes::SRC_PLATFORM,
            'operator' => $operator,
            'result' => AuditCodes::RESULT_OK,
            'ip' => $rm['ip'],
            'ua' => $rm['ua'],
            'request_id' => $rm['request_id'],
        ];
        $sn = (string)($after['withdraw_sn'] ?? ($before['withdraw_sn'] ?? ''));
        try {
            V6WriteSupport::audit(
                'profit.withdraw.' . $action,
                [
                    'target' => ['type' => 'meishida_withdraw', 'id' => $id, 'sn' => $sn],
                    'before' => $before,
                    'after' => $after,
                    'merchant_id' => 0,
                    'module' => 'withdraw',
                    'action' => $action,
                    'remark' => V6WriteSupport::cut($remark, 255),
                ],
                $opt,
                ['domain' => 'profit', 'module' => 'withdraw', 'action' => $action],
                true
            );
        } catch (V6WriteException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new V6WriteException(500, 'AUDIT_WRITE_FAILED', '操作审计写入失败，已回滚本次操作，请稍后重试');
        }
    }
}
