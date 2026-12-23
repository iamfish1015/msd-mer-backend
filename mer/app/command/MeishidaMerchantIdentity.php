<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 商户身份打通 —— 巡检 / 自愈 / 冲突清单（CLI，默认只读）
// +----------------------------------------------------------------------
// | 用法：
// |   php think msd:merchant-identity check            # 只读巡检：回填率/冲突/一店一店主/覆盖缺口
// |   php think msd:merchant-identity conflict         # 只读：输出待人工确认清单（不含手机号）
// |   php think msd:merchant-identity heal             # 预演：缺 owner admin 行的商户要补几行
// |   php think msd:merchant-identity heal --apply     # 真写：补建缺失的 owner admin 行（幂等）
// |
// | 说明：历史数据 SQL 回填（按手机号匹配 uid）以 02-DDL与迁移.sql §4 为准，本命令只做
// |       「执行后巡检」与「事后自愈」，避免两处逻辑漂移；表中不含任何手机号/凭据。
// +----------------------------------------------------------------------

namespace app\command;

use app\common\services\meishida\MerchantUidBindService;
use think\console\Command;
use think\console\Input;
use think\console\input\Argument;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

class MeishidaMerchantIdentity extends Command
{
    protected function configure()
    {
        $this->setName('msd:merchant-identity')
            ->addArgument('action', Argument::OPTIONAL, 'check|conflict|heal', 'check')
            ->addOption('apply', null, Option::VALUE_NONE, 'heal 时真正写库（缺省只预演）')
            ->addOption('mer-id', null, Option::VALUE_REQUIRED, '只处理指定商户', 0)
            ->setDescription('每食达：商户身份打通巡检（uid 回填率 / 冲突清单 / 自愈）');
    }

    protected function execute(Input $input, Output $output)
    {
        $action = (string)$input->getArgument('action');
        $merId  = (int)$input->getOption('mer-id');
        $apply  = (bool)$input->getOption('apply');

        switch ($action) {
            case 'check':
                $result = $this->check($merId);
                break;
            case 'conflict':
                $result = $this->conflict();
                break;
            case 'heal':
                $result = $this->heal($merId, $apply);
                break;
            default:
                $result = ['ok' => false, 'msg' => '未知动作：' . $action . '（可用 check|conflict|heal）'];
        }

        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        return 0;
    }

    // ---------------------------------------------------------------
    // 巡检（只读）
    // ---------------------------------------------------------------
    private function check(int $merId): array
    {
        $data = [
            'ok'            => true,
            'generated_at'  => date('Y-m-d H:i:s'),
            'columns'       => $this->columns(),
            'admin'         => $this->adminStats($merId),
            'staff_owner'   => $this->ownerStats($merId),
            'conflict'      => $this->conflictStats(),
            'coverage_gap'  => $this->coverageGap($merId),
        ];
        return $data;
    }

    private function columns(): array
    {
        $rows = Db::query(
            'SELECT table_name, column_name FROM information_schema.columns
             WHERE table_schema=DATABASE()
               AND ((table_name=? AND column_name=?)
                 OR (table_name=? AND column_name IN (?,?)))',
            ['eb_merchant_admin', 'uid', 'eb_meishida_merchant_staff', 'role_key', 'is_owner']
        );
        return array_map(function ($r) {
            return (string)($r['table_name'] ?? $r['TABLE_NAME']) . '.' . (string)($r['column_name'] ?? $r['COLUMN_NAME']);
        }, $rows);
    }

    private function adminStats(int $merId): array
    {
        $aliveMer = Db::name('merchant')->where('is_del', 0)->column('mer_id');
        $aliveMer = array_map('intval', $aliveMer ?: []);

        $q = Db::name('merchant_admin')->where('is_del', 0);
        $rows = $q->field('merchant_admin_id,mer_id,uid,level')->select()->toArray();

        $total = count($rows);
        $bound = 0;
        $aliveTotal = 0;
        $aliveBound = 0;
        foreach ($rows as $r) {
            $isAlive = in_array((int)$r['mer_id'], $aliveMer, true);
            if ((int)($r['uid'] ?? 0) > 0) {
                $bound++;
                if ($isAlive) {
                    $aliveBound++;
                }
            }
            if ($isAlive) {
                $aliveTotal++;
            }
        }
        return [
            'alive_total'     => $total,
            'alive_uid_bound' => $bound,
            'inbiz_total'     => $aliveTotal,
            'inbiz_uid_bound' => $aliveBound,
            'rate_all'        => $total > 0 ? round($bound / $total, 4) : 0,
            'rate_inbiz'      => $aliveTotal > 0 ? round($aliveBound / $aliveTotal, 4) : 0,
        ];
    }

    private function ownerStats(int $merId): array
    {
        $q = Db::name('meishida_merchant_staff')->where('is_del', 0);
        if ($merId > 0) {
            $q->where('mer_id', $merId);
        }
        $rows = $q->field('id,mer_id,uid,role,role_key,is_owner')->select()->toArray();
        $multi = [];
        $owners = [];
        foreach ($rows as $r) {
            if ((int)$r['role'] !== 1) {
                continue;
            }
            $owners[(int)$r['mer_id']][] = (int)$r['uid'];
        }
        foreach ($owners as $m => $uids) {
            if (count($uids) > 1) {
                $multi[(string)$m] = $uids;
            }
        }
        return [
            'owner_rows'          => array_sum(array_map('count', $owners)),
            'merchant_with_owner' => count($owners),
            'multi_owner_mers'    => $multi,
        ];
    }

    private function conflictStats(): array
    {
        try {
            $rows = Db::name('v59_admin_uid_conflict')
                ->field('reason,merchant_alive,resolved,count(*) as c')
                ->group('reason,merchant_alive,resolved')
                ->select()->toArray();
            return ['table' => 'eb_v59_admin_uid_conflict', 'rows' => $rows];
        } catch (\Throwable $e) {
            return ['table' => 'eb_v59_admin_uid_conflict', 'rows' => [], 'note' => '冲突表尚未创建（02-DDL §5）'];
        }
    }

    /** 在营商户「有店主 staff 但缺 level=0 的 admin 行」→ 缺口（期望 0） */
    private function coverageGap(int $merId): array
    {
        $aliveMer = array_map('intval', Db::name('merchant')->where('is_del', 0)->column('mer_id') ?: []);
        $staff = Db::name('meishida_merchant_staff')
            ->where('is_del', 0)->where('role', 1)->where('uid', '>', 0)
            ->field('mer_id,uid')->select()->toArray();
        $gap = [];
        foreach ($staff as $s) {
            $m = (int)$s['mer_id'];
            if ($merId > 0 && $m !== $merId) {
                continue;
            }
            if (!in_array($m, $aliveMer, true)) {
                continue;
            }
            $hit = Db::name('merchant_admin')->where('mer_id', $m)->where('is_del', 0)
                ->where('level', 0)->count();
            if (!$hit) {
                $gap[] = ['mer_id' => $m, 'owner_uid' => (int)$s['uid']];
            }
        }
        return ['gap_count' => count($gap), 'gap' => $gap];
    }

    // ---------------------------------------------------------------
    // 冲突清单（只读，不含手机号）
    // ---------------------------------------------------------------
    private function conflict(): array
    {
        try {
            $rows = Db::name('v59_admin_uid_conflict')
                ->where('resolved', 0)
                ->field('mer_id,merchant_admin_id,reason,candidate_cnt,candidate_uids,suggestion_uid,merchant_alive')
                ->order('merchant_alive desc,mer_id asc')
                ->limit(500)->select()->toArray();
        } catch (\Throwable $e) {
            return ['ok' => false, 'msg' => '冲突表尚未创建，请先执行 02-DDL与迁移.sql §5'];
        }
        return [
            'ok'    => true,
            'count' => count($rows),
            'rows'  => $rows,
            'note'  => '在营品牌（merchant_alive=1）优先人工确认；确认后 UPDATE eb_merchant_admin SET uid=? WHERE merchant_admin_id=? 并置 resolved=1',
        ];
    }

    // ---------------------------------------------------------------
    // 自愈：补缺 owner admin 行（幂等；缺省只预演）
    // ---------------------------------------------------------------
    private function heal(int $merId, bool $apply): array
    {
        /** @var MerchantUidBindService $bind */
        $bind = app()->make(MerchantUidBindService::class);
        $gap = $this->coverageGap($merId);
        $done = [];
        foreach ($gap['gap'] as $g) {
            $m = (int)$g['mer_id'];
            $uid = (int)$g['owner_uid'];
            if (!$apply) {
                $done[] = ['mer_id' => $m, 'owner_uid' => $uid, 'action' => 'would_create_admin_row'];
                continue;
            }
            try {
                $admin = $bind->ensureAdminRow($m, $uid, 0, []);
                $done[] = [
                    'mer_id' => $m,
                    'owner_uid' => $uid,
                    'action' => 'created_or_reused',
                    'admin_id' => (int)($admin['merchant_admin_id'] ?? 0),
                    'created' => (bool)($admin['_created'] ?? false),
                ];
            } catch (\Throwable $e) {
                $done[] = ['mer_id' => $m, 'owner_uid' => $uid, 'action' => 'failed', 'msg' => $e->getMessage()];
            }
        }
        return [
            'ok'    => true,
            'apply' => $apply,
            'gap'   => $gap['gap_count'],
            'done'  => $done,
        ];
    }
}
