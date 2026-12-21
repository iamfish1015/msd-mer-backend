<?php
// +----------------------------------------------------------------------
// | 每食达 P0 · 商户 PC 账号 uid 补绑（幂等；默认 dry-run，不清空/不覆盖）
// +----------------------------------------------------------------------
// | 背景：eb_merchant_admin.uid 为空时，商户端「发布商品」会 403 MISSING_MERCHANT_IDENTITY。
// |  代码层已做店主主账号兼容（identity-publish-fix 方案 A），本命令是数据层辅助（方案 B）：
// |  按「账号手机号 = eb_user.phone 唯一命中」把 uid 补绑到 level=0 的店主 PC 账号上，
// |  并（仅 --apply 时）幂等补建该店店主 staff 行；匹配不到 / 不唯一 / 有冲突的一律只报告，不猜。
// |
// | 用法：
// |   php think msd:bind-merchant-admin-uid                 # 只读预演（默认）：输出清单与统计
// |   php think msd:bind-merchant-admin-uid --mer-id=43     # 只看某商户
// |   php think msd:bind-merchant-admin-uid --apply         # 真正补绑（仅 auto_bind 行；幂等）
// |
// | 红线：
// |   · 不打印完整手机号/密码（一律 138****1234 形态）；不新建 eb_user、不改密码、不解禁停用账号；
// |   · 已有 uid 的账号绝不改绑（交给人工）；非 level=0 的账号不碰；
// |   · 默认 dry-run：没有 --apply 时零写入。
// +----------------------------------------------------------------------

namespace app\command;

use app\common\services\meishida\MerchantUidBindService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use think\facade\Log;

class MeishidaBindMerchantAdminUid extends Command
{
    protected function configure()
    {
        $this->setName('msd:bind-merchant-admin-uid')
            ->addOption('apply', null, Option::VALUE_NONE, '真正写库（缺省只预演，不写任何数据）')
            ->addOption('mer-id', null, Option::VALUE_REQUIRED, '只处理指定商户', 0)
            ->addOption('limit', null, Option::VALUE_REQUIRED, '最多扫描多少行（默认 500）', 500)
            ->setDescription('每食达 P0：商户 PC 账号 uid 补绑（按手机号唯一匹配；默认 dry-run）');
    }

    protected function execute(Input $input, Output $output)
    {
        $apply = (bool)$input->getOption('apply');
        $merId = (int)$input->getOption('mer-id');
        $limit = max(1, (int)$input->getOption('limit'));

        $result = $this->doBind($apply, $merId, $limit);
        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return 0;
    }

    // =================================================================

    private function doBind(bool $apply, int $merId, int $limit): array
    {
        $rows = $this->candidates($merId, $limit);
        $summary = [
            'scanned' => count($rows),
            'auto_bindable' => 0,
            'applied' => 0,
            'failed' => 0,
            'need_manual' => 0,
            'skipped_non_owner' => 0,
            'skipped_shop_closed' => 0,
            'skipped_disabled' => 0,
        ];
        $out = [];

        /** @var MerchantUidBindService $bindSvc */
        $bindSvc = app()->make(MerchantUidBindService::class);

        foreach ($rows as $r) {
            $adminId = (int)$r['merchant_admin_id'];
            $rowMerId = (int)$r['mer_id'];
            $level = (int)$r['level'];
            $item = [
                'merchant_admin_id' => $adminId,
                'mer_id' => $rowMerId,
                'account' => $this->maskAccount((string)($r['account'] ?? '')),
                'level' => $level,
                'uid_now' => (int)($r['uid'] ?? 0),
                'status' => (int)($r['status'] ?? 0),
                'phone_masked' => $this->maskPhone((string)($r['phone'] ?? '')),
                'phone_source' => 'admin',
                'matched_uid' => 0,
                'staff_exists' => 0,
                'action' => 'manual',
                'reason' => '',
            ];

            // 1) 只处理店主主账号；员工账号不碰（fail-closed）
            if ($level !== 0) {
                $summary['skipped_non_owner']++;
                $item['reason'] = '非店主主账号（level>0），不在本命令范围';
                $out[] = $item;
                continue;
            }
            // 2) 商户已删除/停用：绑定无意义（登录仍会被拒），只报告
            $merchant = Db::name('merchant')->where('mer_id', $rowMerId)
                ->field('mer_id,mer_name,is_del,status,mer_phone')->find() ?: [];
            $shopOpen = !empty($merchant) && (int)$merchant['is_del'] === 0 && (int)$merchant['status'] === 1;
            $item['mer_name'] = (string)($merchant['mer_name'] ?? '');
            if (empty($merchant) || (int)($merchant['is_del'] ?? 1) !== 0) {
                $summary['skipped_shop_closed']++;
                $item['reason'] = '店铺已删除，绑定 uid 无实际收益（登录仍被拒）';
                $out[] = $item;
                continue;
            }
            if (!$shopOpen) {
                $summary['skipped_disabled']++;
                $item['reason'] = '店铺未营业（status!=1），绑定 uid 无实际收益';
                $out[] = $item;
                continue;
            }
            if ((int)($r['status'] ?? 0) !== 1) {
                $summary['skipped_disabled']++;
                $item['reason'] = 'PC 账号已停用，不擅自解禁';
                $out[] = $item;
                continue;
            }

            // 3) 手机号：优先账号自身手机号；账号没填才把店铺联系电话作为「人工线索」，不自动绑
            $phone = trim((string)($r['phone'] ?? ''));
            if ($phone === '') {
                $hint = trim((string)($merchant['mer_phone'] ?? ''));
                $item['phone_source'] = 'merchant_contact';
                $item['phone_masked'] = $this->maskPhone($hint);
                $item['reason'] = $hint !== ''
                    ? 'PC 账号手机号为空；店铺联系电话仅作人工核对线索（不自动绑定）'
                    : 'PC 账号与店铺均无手机号，需人工核实后绑定';
                $summary['need_manual']++;
                $out[] = $item;
                continue;
            }

            // 4) eb_user.phone 唯一命中才自动绑；0/多条都交人工
            $matches = Db::name('user')->where('phone', $phone)->field('uid')->select()->toArray();
            $uids = array_values(array_unique(array_map(static fn($x) => (int)$x['uid'], $matches)));
            if (count($uids) === 0) {
                $item['reason'] = '按手机号在 eb_user 未匹配到用户，需人工核实';
                $summary['need_manual']++;
                $out[] = $item;
                continue;
            }
            if (count($uids) > 1) {
                $item['reason'] = '同一手机号命中多个 eb_user（' . count($uids) . ' 个），不猜，需人工确认';
                $summary['need_manual']++;
                $out[] = $item;
                continue;
            }
            $uid = $uids[0];
            $item['matched_uid'] = $uid;

            // 5) 同店已有该 uid 的其它 PC 账号 → 人工（避免一店两行同 uid 造成身份歧义）
            $dup = (int)Db::name('merchant_admin')->where('mer_id', $rowMerId)->where('uid', $uid)
                ->where('is_del', 0)->where('merchant_admin_id', '<>', $adminId)->count();
            if ($dup > 0) {
                $item['reason'] = '同店已存在该 uid 的其它 PC 账号，需人工决定绑定/停用';
                $summary['need_manual']++;
                $out[] = $item;
                continue;
            }

            // 6) 店主 staff 行是否存在（不存在则在 --apply 时幂等补建；这是既有身份打通口径）
            $staffExists = (int)Db::name('meishida_merchant_staff')
                ->where('mer_id', $rowMerId)->where('uid', $uid)->where('is_del', 0)->count() > 0;
            $item['staff_exists'] = $staffExists ? 1 : 0;
            $item['action'] = 'auto_bind';
            $item['reason'] = $staffExists
                ? '手机号唯一命中，可自动补绑 uid'
                : '手机号唯一命中，可自动补绑 uid 并补建店主 staff 行';
            $summary['auto_bindable']++;

            if (!$apply) {
                $out[] = $item;
                continue;
            }

            // 7) 真正写库（幂等；只补空 uid；不覆盖已有 uid）
            try {
                if (!$staffExists) {
                    $bindSvc->ensureOwnerStaff($rowMerId, $uid, ['scene' => MerchantUidBindService::SCENE_BACKFILL]);
                }
                $res = $bindSvc->bindAdminUid($adminId, $rowMerId, $uid, 0, ['scene' => MerchantUidBindService::SCENE_BACKFILL]);
                $afterUid = (int)Db::name('merchant_admin')->where('merchant_admin_id', $adminId)->value('uid');
                if ($afterUid !== $uid) {
                    $item['action'] = 'failed';
                    $item['reason'] .= '（回读 uid=' . $afterUid . '，未达预期）';
                    $summary['failed']++;
                } else {
                    $item['action'] = 'applied';
                    $item['uid_now'] = $afterUid;
                    $item['staff_exists'] = 1;
                    $summary['applied']++;
                }
                try {
                    Log::info('[msd:bind-merchant-admin-uid] bound', [
                        'merchant_admin_id' => $adminId,
                        'mer_id' => $rowMerId,
                        'uid' => $uid,
                        'staff_created' => !$staffExists,
                        'conflict' => (bool)($res['_conflict'] ?? false),
                    ]);
                } catch (\Throwable $ignore) {
                }
            } catch (\Throwable $e) {
                $item['action'] = 'failed';
                $item['reason'] .= '（写入失败：' . mb_substr($e->getMessage(), 0, 80) . '）';
                $summary['failed']++;
            }
            $out[] = $item;
        }

        return [
            'ok' => true,
            'apply' => $apply,
            'generated_at' => date('Y-m-d H:i:s'),
            'db' => (string)(Db::query('SELECT DATABASE() d')[0]['d'] ?? ''),
            'summary' => $summary,
            'rows' => $out,
            'notes' => [
                '默认 dry-run：未加 --apply 时本命令不写任何表。',
                '已有 uid 的账号绝不改绑（只补空 uid）；非 level=0 账号不处理。',
                '手机号不唯一/匹配不到/同店 uid 冲突 → 只报告交人工，不猜。',
            ],
        ];
    }

    /** uid 为空或 0、且未删除的 PC 账号 */
    private function candidates(int $merId, int $limit): array
    {
        $q = Db::name('merchant_admin')
            ->where('is_del', 0)
            ->whereRaw('(uid IS NULL OR uid = 0)');
        if ($merId > 0) {
            $q->where('mer_id', $merId);
        }
        return $q->field('merchant_admin_id,mer_id,uid,account,phone,level,status,real_name')
            ->order('mer_id', 'asc')->order('merchant_admin_id', 'asc')
            ->limit($limit)->select()->toArray();
    }

    private function maskPhone(string $s): string
    {
        $s = trim($s);
        if ($s === '') return '';
        if (preg_match('/^(\d{3})\d{4,8}(\d{4})$/', $s, $m)) {
            return $m[1] . '****' . $m[2];
        }
        return mb_substr($s, 0, 2) . '****';
    }

    /** account 可能是手机号 → 同规则脱敏；非手机号账号原样（内部代号，非凭据） */
    private function maskAccount(string $s): string
    {
        $s = trim($s);
        if ($s !== '' && preg_match('/^\d{11}$/', $s)) {
            return $this->maskPhone($s);
        }
        return $s;
    }
}
