<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家认证申请与审核（A2 / D-428）
// | 认证等级：1 主体认证 / 2 食品资质 / 3 冷链认证 / 4 实地认证
// | 规则：仅商家管理员（staff role=1）可提交；等级逐级递增不可跳级；
// |       同一商家同时只能有一条待审申请；驳回可重新提交；
// |       审核通过只升不降，并同步 eb_meishida_merchant_ext
// |       （cert_level / cert_verified_at / site_verified / subject_type）。
// | 红线：不读写 cost/资金/保证金字段；vip_flag 不自动改（运营口径 D-391）。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MerchantCertRepository
{
    const CERT = 'meishida_merchant_cert';
    const EXT = 'meishida_merchant_ext';
    const STAFF = 'meishida_merchant_staff';

    const LEVELS = [
        1 => '主体认证',
        2 => '食品资质',
        3 => '冷链认证',
        4 => '实地认证',
    ];

    /** 各等级可提交的材料键（白名单，未知键丢弃） */
    const MATERIAL_KEYS = [
        1 => ['license', 'legal_id', 'bank_account'],
        2 => ['food_license', 'food_filing', 'sc_license', 'food_scope'],
        3 => ['cold_storage', 'cold_truck'],
        4 => ['site_photos', 'site_contact', 'site_address'],
    ];

    /** 各等级必填材料组：组内任一键有值即可，所有组都必须满足 */
    const REQUIRED = [
        1 => [['license'], ['legal_id']],
        2 => [['food_license', 'food_filing', 'sc_license']],
        3 => [['cold_storage'], ['cold_truck']],
        4 => [['site_photos']],
    ];

    const REQUIRED_MSG = [
        1 => '请上传营业执照与法人/经营者身份证',
        2 => '请上传食品经营许可证或 SC 生产许可证',
        3 => '请上传冷库证明与冷链车证明',
        4 => '请上传实地照片',
    ];

    public function submit(int $uid, array $payload): array
    {
        $staff = $this->staff($uid, true, (int)($payload['mer_id'] ?? 0));
        $merId = (int)$staff['mer_id'];
        $level = (int)($payload['apply_level'] ?? 0);
        if (!isset(self::LEVELS[$level])) throw new ValidateException('认证等级错误');

        $ext = Db::name(self::EXT)->where('mer_id', $merId)->find() ?: [];
        $current = (int)($ext['cert_level'] ?? 0);
        if ($level <= $current) throw new ValidateException('当前认证等级已满足，无需申请');
        if ($level > $current + 1) throw new ValidateException('请先完成 L' . ($current + 1) . ' ' . self::LEVELS[$current + 1] . '认证');

        $pending = Db::name(self::CERT)->where('mer_id', $merId)->where('status', 0)->find();
        if ($pending) throw new ValidateException('已有待审核的认证申请');

        $subjectType = (int)($payload['subject_type'] ?? ($ext['subject_type'] ?? 2));
        if (!in_array($subjectType, [1, 2], true)) throw new ValidateException('主体类型错误');
        $materials = $this->sanitizeMaterials($payload['materials'] ?? [], $level);
        $this->requireMaterials($level, $materials);
        $remark = trim((string)($payload['remark'] ?? ''));
        if (mb_strlen($remark) > 255) throw new ValidateException('备注不超过 255 字');

        $id = (int)Db::name(self::CERT)->insertGetId([
            'mer_id' => $merId,
            'uid' => $uid,
            'apply_level' => $level,
            'subject_type' => $subjectType,
            'materials' => json_encode($materials, JSON_UNESCAPED_UNICODE),
            'remark' => $remark,
            'status' => 0,
            'fail_msg' => '',
            'auditor' => '',
            'audit_time' => null,
        ]);
        return ['cert_id' => $id, 'mer_id' => $merId, 'apply_level' => $level, 'status' => 0];
    }

    public function mine(int $uid, int $merIdHint = 0): array
    {
        $staff = $this->staff($uid, false, $merIdHint);
        $merId = (int)$staff['mer_id'];
        $ext = Db::name(self::EXT)->where('mer_id', $merId)->find() ?: [];
        $current = (int)($ext['cert_level'] ?? 0);
        $next = $current < 4 ? $current + 1 : 0;

        $rows = Db::name(self::CERT)->where('mer_id', $merId)->order('cert_id DESC')->select()->toArray();
        $latestByLevel = [];
        foreach ($rows as $row) {
            $lv = (int)$row['apply_level'];
            if (!isset($latestByLevel[$lv])) $latestByLevel[$lv] = $row;
        }

        $levels = [];
        for ($lv = 1; $lv <= 4; $lv++) {
            $state = 'locked';
            if ($lv <= $current) {
                $state = 'done';
            } elseif ($lv === $current + 1) {
                $state = 'next';
                if (isset($latestByLevel[$lv])) {
                    $st = (int)$latestByLevel[$lv]['status'];
                    if ($st === 0) $state = 'pending';
                    elseif ($st === 2) $state = 'rejected';
                }
            } elseif (isset($latestByLevel[$lv]) && (int)$latestByLevel[$lv]['status'] === 0) {
                $state = 'pending';
            }
            $levels[] = [
                'level' => $lv,
                'name' => self::LEVELS[$lv],
                'state' => $state,
                'can_apply' => $lv === $current + 1 && ($state === 'next' || $state === 'rejected'),
            ];
        }

        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->decorate($row);
        }

        $verifiedAt = (int)($ext['cert_verified_at'] ?? 0);
        return [
            'mer_id' => $merId,
            'current' => [
                'cert_level' => $current,
                'cert_level_name' => self::LEVELS[$current] ?? '未认证',
                'next_level' => $next,
                'next_level_name' => $next ? self::LEVELS[$next] : '已完成最高等级',
                'materials_required' => $next ? self::REQUIRED[$next] : [],
                'subject_type' => (int)($ext['subject_type'] ?? 2),
                'site_verified' => (int)($ext['site_verified'] ?? 0),
                'vip_flag' => (int)($ext['vip_flag'] ?? 0),
                'cert_verified_at' => $verifiedAt > 0 ? date('Y-m-d H:i:s', $verifiedAt) : '',
            ],
            'levels' => $levels,
            'count' => count($list),
            'list' => $list,
        ];
    }

    public function detail(int $uid, int $id, int $merIdHint = 0): array
    {
        $staff = $this->staff($uid, false, $merIdHint);
        $row = Db::name(self::CERT)->where('cert_id', $id)->where('mer_id', (int)$staff['mer_id'])->find();
        if (!$row) throw new ValidateException('认证申请不存在');
        return $this->decorate($row);
    }

    public function approve(int $certId, string $auditor = 'cli'): array
    {
        return Db::transaction(function () use ($certId, $auditor) {
            $cert = Db::name(self::CERT)->where('cert_id', $certId)->find();
            if (!$cert) throw new ValidateException('认证申请不存在');
            if ((int)$cert['status'] !== 0) throw new ValidateException('当前状态不能审核');

            $merId = (int)$cert['mer_id'];
            $level = (int)$cert['apply_level'];
            if (!isset(self::LEVELS[$level])) throw new ValidateException('认证等级错误');
            $ext = Db::name(self::EXT)->where('mer_id', $merId)->find() ?: [];
            $current = (int)($ext['cert_level'] ?? 0);
            if ($level <= $current) throw new ValidateException('当前认证等级已满足');
            if ($level > $current + 1) throw new ValidateException('认证等级不连续，请先通过 L' . ($current + 1));

            $now = time();
            $siteVerified = $level === 4 ? 1 : (int)($ext['site_verified'] ?? 0);
            $extRow = [
                'cert_level' => $level,
                'cert_verified_at' => $now,
                'site_verified' => $siteVerified,
                'subject_type' => (int)$cert['subject_type'],
                'update_time' => $now,
            ];
            if ($ext) {
                Db::name(self::EXT)->where('mer_id', $merId)->update($extRow);
            } else {
                $extRow['mer_id'] = $merId;
                $extRow['vip_flag'] = 0;
                $extRow['vip_since'] = 0;
                $extRow['selling_point_limit'] = 4;
                $extRow['remark'] = '';
                Db::name(self::EXT)->insert($extRow);
            }

            Db::name(self::CERT)->where('cert_id', $certId)->update([
                'status' => 1,
                'fail_msg' => '',
                'auditor' => $auditor,
                'audit_time' => date('Y-m-d H:i:s'),
            ]);

            app()->make(MerchantNoticeRepository::class)->push(
                (int)$cert['uid'],
                $merId,
                'cert',
                '认证已通过',
                'L' . $level . ' ' . self::LEVELS[$level] . ' 已通过，店铺主页与商品卡将展示对应认证标识。'
            );

            return [
                'cert_id' => $certId,
                'mer_id' => $merId,
                'cert_level' => $level,
                'cert_level_name' => self::LEVELS[$level],
                'site_verified' => $siteVerified,
            ];
        });
    }

    public function reject(int $certId, string $failMsg, string $auditor = 'cli'): array
    {
        $cert = Db::name(self::CERT)->where('cert_id', $certId)->find();
        if (!$cert) throw new ValidateException('认证申请不存在');
        if ((int)$cert['status'] !== 0) throw new ValidateException('当前状态不能审核');
        $failMsg = trim($failMsg);
        if ($failMsg === '') $failMsg = '材料不符合要求，请补充后重新提交';
        if (mb_strlen($failMsg) > 255) throw new ValidateException('驳回原因不超过 255 字');
        Db::name(self::CERT)->where('cert_id', $certId)->update([
            'status' => 2,
            'fail_msg' => $failMsg,
            'auditor' => $auditor,
            'audit_time' => date('Y-m-d H:i:s'),
        ]);
        app()->make(MerchantNoticeRepository::class)->push(
            (int)$cert['uid'],
            (int)$cert['mer_id'],
            'cert',
            '认证申请被驳回',
            $failMsg
        );
        return ['cert_id' => $certId, 'mer_id' => (int)$cert['mer_id'], 'status' => 2, 'fail_msg' => $failMsg];
    }

    /**
     * 商户员工身份 + 归属店（scope-batch2，2026-12-20）
     *
     * 原实现 `order('role ASC, id ASC')` 取「第一条有效绑定」：一账号多店时
     * （uid18 = mer43 店主 + mer46 role=1/is_owner=0，且 mer46 行 id 更小）会稳定落到 mer46，
     * 于是 cert/apply（**写**）、cert/mine、cert/detail 全部读写别家店的认证申请。
     * 现统一委托 MerchantProductRepository::scopedStaffRow()（fail-closed，与 scope-batch 同源）：
     *   显式 mer_id > 唯一绑定 > 唯一店主店 > 否则 400 MERCHANT_AMBIGUOUS。
     * 契约保持：无绑定仍抛「您还不是商家员工」；写路径的 role=1 强校验不变（未放宽）。
     */
    private function staff(int $uid, bool $write, int $merIdHint = 0): array
    {
        try {
            $row = app()->make(MerchantProductRepository::class)->scopedStaffRow($uid, $merIdHint);
        } catch (ValidateException $e) {
            if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw $e;
            }
            throw new ValidateException('您还不是品牌员工');
        }
        if ($write && (int)$row['role'] !== 1) throw new ValidateException('仅品牌管理员可提交认证');
        return $row;
    }

    private function sanitizeMaterials($raw, int $level): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) return [];
        $allowed = array_flip(self::MATERIAL_KEYS[$level]);
        $out = [];
        foreach ($raw as $key => $value) {
            $key = trim((string)$key);
            if (!isset($allowed[$key])) continue;
            if (is_array($value)) {
                $arr = [];
                foreach ($value as $v) {
                    if (!is_scalar($v)) continue;
                    $v = trim((string)$v);
                    if ($v === '' || mb_strlen($v) > 500) continue;
                    $arr[] = $v;
                    if (count($arr) >= 9) break;
                }
                if ($arr) $out[$key] = $arr;
            } else {
                if (!is_scalar($value)) continue;
                $v = trim((string)$value);
                if ($v !== '' && mb_strlen($v) <= 500) $out[$key] = $v;
            }
        }
        if (strlen((string)json_encode($out, JSON_UNESCAPED_UNICODE)) > 8000) {
            throw new ValidateException('认证材料过多');
        }
        return $out;
    }

    private function requireMaterials(int $level, array $materials): void
    {
        foreach (self::REQUIRED[$level] as $group) {
            $has = false;
            foreach ($group as $key) {
                if (!empty($materials[$key])) { $has = true; break; }
            }
            if (!$has) throw new ValidateException(self::REQUIRED_MSG[$level]);
        }
    }

    private function decodeMaterials($value): array
    {
        if (!is_string($value) || $value === '') return [];
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function decorate(array $row): array
    {
        $level = (int)$row['apply_level'];
        $status = (int)$row['status'];
        $row['apply_level'] = $level;
        $row['level_name'] = self::LEVELS[$level] ?? '';
        $row['subject_type'] = (int)$row['subject_type'];
        $row['status'] = $status;
        $row['status_text'] = $status === 1 ? '已通过' : ($status === 2 ? '已驳回' : '待审核');
        $row['materials'] = $this->decodeMaterials($row['materials'] ?? '');
        return $row;
    }
}
