<?php
// +----------------------------------------------------------------------
// | 每食达 P0：归属人资格校验（lookup/owners 预检 与 merchant-owner/save 保存共用）
// | 口径（方案 §4.4）：
// |  - 省/市：region_partner(status=1,is_del=0,合作期覆盖今日) 硬校验；缺 role_binding 仅 warning；
// |           商户城市未维护/不覆盖仅 warning（P0，不硬拦截）。
// |  - 服务商：service_provider 档案 或 role_binding(service_provider) 生效即合格；缺档案/缺绑定/仅他商户绑定仅 warning。
// |  - 通用：用户必须存在且 status=1；非平台 owner_uid>0；该商户已有生效归属/归属人为该商户员工给 warning。
// |  - 平台直营：恒合格，无需归属人（owner_uid=0）。
// | 注意：本服务只读数据库 + 纯计算；不写库、不下发手机号，错误文案不出现表名/DDL/开关 key。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class OwnerQualificationService
{
    /**
     * 校验某用户是否可作为指定归属类型的归属人。
     * @param string $ownerType province|city|service_provider|platform
     * @param int $uid 归属人 UID（平台直营传 0）
     * @param int $merId 目标商户（可选；用于区域覆盖/已有归属/员工冲突告警）
     * @param array|null $user 已加载的用户行（uid/status/real_name/nickname），避免重复查询
     * @return array{qualified:bool,qualified_reason:string,owner_type:string,region:array,profile:array,warnings:array}
     */
    public function check(string $ownerType, int $uid, int $merId = 0, ?array $user = null): array
    {
        if (!isset(OwnershipMeta::OWNER_TYPE_LABELS[$ownerType])) {
            throw new ValidateException('归属类型不合法');
        }
        $base = [
            'qualified' => false,
            'qualified_reason' => '',
            'owner_type' => $ownerType,
            'region' => ['level' => '', 'name' => '', 'cities' => []],
            'profile' => self::emptyProfile(),
            'warnings' => [],
        ];
        if ($ownerType === 'platform') {
            if ($uid > 0) {
                $base['qualified_reason'] = '平台直营无需选择归属人';
                return $base;
            }
            $base['qualified'] = true;
            $base['profile']['status'] = 1;
            return $base;
        }
        if ($uid <= 0) {
            $base['qualified_reason'] = '请选择归属人';
            return $base;
        }
        $user = $user ?: $this->loadUser($uid);
        if (!$user) {
            $base['qualified_reason'] = '归属人不存在，请重新选择';
            return $base;
        }
        if ((int)($user['status'] ?? 0) !== 1) {
            $base['qualified_reason'] = '该用户已停用，不可作为归属人';
            return $base;
        }

        if ($ownerType === 'province' || $ownerType === 'city') {
            $res = $this->qualifyRegion($ownerType, $uid);
        } else {
            $res = $this->qualifyServiceProvider($uid, $merId);
        }
        $base['qualified'] = (bool)$res['qualified'];
        $base['qualified_reason'] = (string)$res['qualified_reason'];
        $base['region'] = $res['region'];
        $base['profile'] = $res['profile'];
        $warnings = array_merge($res['warnings'], $this->contextWarnings($ownerType, $uid, $merId, $res['region']));
        $base['warnings'] = array_values(array_unique(array_filter($warnings, function ($w) {
            return $w !== '';
        })));
        return $base;
    }

    /** 空档案结构（始终包含两类归属档案键，前端可按类型读取） */
    public static function emptyProfile(): array
    {
        return [
            'partner_id' => 0,
            'rate' => 0,
            'start_time' => null,
            'end_time' => null,
            'status' => 0,
            'provider_id' => 0,
            'name' => '',
            'effective_from' => null,
            'effective_to' => null,
        ];
    }

    /** 辖区是否覆盖城市（纯函数，供单测；只做文本包含 + 去"市"后缀） */
    public function regionCoversCity(string $regionName, array $cities, string $city): bool
    {
        $city = trim($city);
        if ($city === '') return false;
        $variants = [$city];
        $bare = preg_replace('/市$/u', '', $city);
        if ($bare !== '' && $bare !== $city) $variants[] = $bare;
        $haystack = trim($regionName) . ' ' . implode(',', $cities);
        foreach ($variants as $v) {
            if ($v !== '' && mb_strpos($haystack, $v) !== false) return true;
        }
        return false;
    }

    // ------------------------------------------------------------------
    // 省/市合伙人
    // ------------------------------------------------------------------
    private function qualifyRegion(string $ownerType, int $uid): array
    {
        $typeName = OwnershipMeta::ownerTypeName($ownerType);
        $rows = Db::name('meishida_region_partner')->where('uid', $uid)->where('level', $ownerType)
            ->where('is_del', 0)->order('partner_id desc')->select()->toArray();
        $active = null;
        foreach ($rows as $row) {
            if ((int)$row['status'] === 1 && $this->inDateTimeWindow($row['start_time'] ?? null, $row['end_time'] ?? null)) {
                $active = $row;
                break;
            }
        }
        if (!$active) {
            $reason = $rows
                ? $this->regionStopReason($rows[0], $typeName)
                : '该用户尚未开通' . $typeName . '资格：请先在「区域合伙人」开通';
            return ['qualified' => false, 'qualified_reason' => $reason,
                'region' => ['level' => '', 'name' => '', 'cities' => []],
                'profile' => self::emptyProfile(), 'warnings' => []];
        }
        $cities = $this->parseCities($active, $ownerType);
        $region = ['level' => $ownerType, 'name' => (string)$active['region_name'], 'cities' => $cities];
        $profile = self::emptyProfile();
        $profile['partner_id'] = (int)$active['partner_id'];
        $profile['rate'] = (float)$active['rate'];
        $profile['start_time'] = $this->nullableDate($active['start_time'] ?? null);
        $profile['end_time'] = $this->nullableDate($active['end_time'] ?? null);
        $profile['status'] = (int)$active['status'];

        $warnings = [];
        $bindings = Db::name('meishida_role_binding')->where('uid', $uid)->where('role_key', $ownerType)
            ->where('mer_id', 0)->where('is_del', 0)->select()->toArray();
        $hasActiveBinding = false;
        foreach ($bindings as $b) {
            if ((int)$b['status'] === 1 && $this->inDateTimeWindow($b['effective_from'] ?? null, $b['effective_to'] ?? null)) {
                $hasActiveBinding = true;
                break;
            }
        }
        if (!$hasActiveBinding) {
            $warnings[] = '该' . $typeName . '缺少对应的角色绑定，建议在「区域合伙人」重新保存以同步';
        }
        return ['qualified' => true, 'qualified_reason' => '', 'region' => $region,
            'profile' => $profile, 'warnings' => $warnings];
    }

    private function regionStopReason(array $row, string $typeName): string
    {
        if ((int)$row['status'] !== 1) return '该用户的' . $typeName . '资格已停用';
        $start = $row['start_time'] ?? null;
        $end = $row['end_time'] ?? null;
        if ($start && strtotime((string)$start) && strtotime((string)$start) > time()) {
            return '该用户的' . $typeName . '合作尚未开始（生效时间 ' . substr((string)$start, 0, 10) . '）';
        }
        if ($end && strtotime((string)$end) && strtotime((string)$end) < time()) {
            return '该用户的' . $typeName . '合作已到期（到期日 ' . substr((string)$end, 0, 10) . '）';
        }
        return '该用户的' . $typeName . '资格当前不可用';
    }

    private function parseCities(array $row, string $ownerType): array
    {
        $raw = trim((string)($row['city_names'] ?? ''));
        $cities = $raw === '' ? [] : preg_split('/[,，、;；\s]+/u', $raw, -1, PREG_SPLIT_NO_EMPTY);
        $cities = array_values(array_filter(array_map('trim', $cities ?: []), function ($c) {
            return $c !== '';
        }));
        $regionName = trim((string)($row['region_name'] ?? ''));
        if ($ownerType === 'city' && $regionName !== '' && !in_array($regionName, $cities, true)) {
            array_unshift($cities, $regionName);
        }
        return $cities;
    }

    // ------------------------------------------------------------------
    // 服务商
    // ------------------------------------------------------------------
    private function qualifyServiceProvider(int $uid, int $merId): array
    {
        $profileRow = Db::name('meishida_service_provider')->where('uid', $uid)
            ->where('is_del', 0)->order('provider_id desc')->find();
        $profileActive = $profileRow
            && (int)$profileRow['status'] === 1
            && $this->inDateWindow($profileRow['effective_from'] ?? null, $profileRow['effective_to'] ?? null);

        $bindingRows = Db::name('meishida_role_binding')->where('uid', $uid)
            ->where('role_key', 'service_provider')->where('is_del', 0)
            ->order('id desc')->select()->toArray();
        $activeBindings = [];
        foreach ($bindingRows as $b) {
            if ((int)$b['status'] === 1 && $this->inDateTimeWindow($b['effective_from'] ?? null, $b['effective_to'] ?? null)) {
                $activeBindings[] = $b;
            }
        }

        $qualified = $profileActive || count($activeBindings) > 0;
        $reason = '';
        if (!$qualified) {
            if ($profileRow && (int)$profileRow['status'] !== 1) {
                $reason = '该用户的服务商资格已停用';
            } elseif ($profileRow && !$this->inDateWindow($profileRow['effective_from'] ?? null, $profileRow['effective_to'] ?? null)) {
                $reason = '该用户的服务商合作期不在有效期内';
            } elseif ($bindingRows) {
                $reason = '该用户的服务商资格已停用或已到期';
            } else {
                $reason = '未开通服务商资格：请先在「角色入驻审核」通过，或在「服务商管理」补录';
            }
        }

        $warnings = [];
        if ($profileActive && !$activeBindings) {
            $warnings[] = '该服务商仅有服务商档案，缺少角色绑定，建议在「服务商管理」或「角色入驻审核」同步';
        }
        if (!$profileActive && $activeBindings) {
            $warnings[] = '该服务商仅有角色绑定，未在服务商管理建档，建议补录';
        }
        if ($merId > 0 && $activeBindings) {
            $eligible = 0;
            foreach ($activeBindings as $b) {
                if ((int)$b['mer_id'] === 0 || (int)$b['mer_id'] === $merId) {
                    $eligible++;
                }
            }
            if ($eligible === 0) {
                $warnings[] = '该服务商仅在其它商户有绑定记录，请确认是否可服务当前商户';
            }
        }
        if ($profileActive && $profileRow && !empty($profileRow['effective_to'])) {
            $to = substr((string)$profileRow['effective_to'], 0, 10);
            $ts = strtotime($to);
            if ($ts !== false && $ts >= strtotime(date('Y-m-d')) && $ts <= strtotime('+30 days')) {
                $warnings[] = '服务商合作将于 ' . $to . ' 到期，请确认';
            }
        }

        $profile = self::emptyProfile();
        if ($profileRow) {
            $profile['provider_id'] = (int)$profileRow['provider_id'];
            $profile['name'] = (string)($profileRow['name'] ?? '');
            $profile['status'] = (int)$profileRow['status'];
            $profile['effective_from'] = $this->nullableDate($profileRow['effective_from'] ?? null);
            $profile['effective_to'] = $this->nullableDate($profileRow['effective_to'] ?? null);
        }
        return ['qualified' => $qualified, 'qualified_reason' => $reason,
            'region' => ['level' => '', 'name' => '', 'cities' => []],
            'profile' => $profile, 'warnings' => $warnings];
    }

    // ------------------------------------------------------------------
    // 商户上下文告警（区域覆盖 / 已有归属 / 员工自归自）
    // ------------------------------------------------------------------
    private function contextWarnings(string $ownerType, int $uid, int $merId, array $region): array
    {
        $warnings = [];
        if ($merId > 0) {
            $merchant = Db::name('merchant')->where('mer_id', $merId)
                ->field('mer_id,mer_name,mer_city,is_del,status,mer_state')->find();
            if (!$merchant || (int)$merchant['is_del'] !== 0) {
                return ['商户不存在或已删除，无法完成归属'];
            }
            if ($ownerType === 'province' || $ownerType === 'city') {
                $city = trim((string)($merchant['mer_city'] ?? ''));
                if ($city === '') {
                    $warnings[] = '商户城市未维护，暂时无法校验区域覆盖范围';
                } elseif (!$this->regionCoversCity((string)($region['name'] ?? ''), (array)($region['cities'] ?? []), $city)) {
                    $warnings[] = '该归属人辖区（' . (string)($region['name'] ?? '') . '）未覆盖商户所在城市（' . $city . '），请确认区域范围';
                }
            }
            $existing = Db::name('meishida_merchant_owner')->where('mer_id', $merId)
                ->where('status', 1)->where('is_del', 0)->order('owner_id desc')->find();
            if ($existing) {
                $euid = (int)$existing['owner_uid'];
                $label = OwnershipMeta::ownerTypeName((string)$existing['owner_type']);
                if ($euid > 0) {
                    $eu = $this->loadUser($euid);
                    $label .= ' ' . OwnershipMeta::userLabel($euid,
                        (string)($eu['real_name'] ?? ''), (string)($eu['nickname'] ?? ''));
                }
                if ((string)$existing['owner_type'] !== $ownerType || $euid !== $uid) {
                    $warnings[] = '该商户当前已有生效归属：' . $label . '；保存后将执行转移（需填写转移原因）';
                } else {
                    $warnings[] = '该商户当前归属即为该归属人，保存将更新备注信息';
                }
            }
            $isStaff = Db::name('meishida_merchant_staff')->where('mer_id', $merId)
                ->where('uid', $uid)->where('is_del', 0)->count();
            if ($isStaff) {
                $warnings[] = '该用户同时是该商户员工，请确认不存在自归自';
            }
        }
        return $warnings;
    }

    // ------------------------------------------------------------------
    // 工具
    // ------------------------------------------------------------------
    public function loadUser(int $uid): array
    {
        if ($uid <= 0) return [];
        $row = Db::name('user')->where('uid', $uid)
            ->field('uid,status,nickname,real_name')->find();
        return $row ?: [];
    }

    private function nullableDate($value): ?string
    {
        $value = trim((string)$value);
        if ($value === '' || $value === '0000-00-00' || strpos($value, '0000-00-00') === 0) return null;
        return $value;
    }

    /** 日期字段窗口（date/datetime 均按日期比较，含当日） */
    private function inDateWindow($from, $to): bool
    {
        $today = date('Y-m-d');
        $from = $this->nullableDate($from);
        $to = $this->nullableDate($to);
        if ($from !== null && substr($from, 0, 10) > $today) return false;
        if ($to !== null && substr($to, 0, 10) < $today) return false;
        return true;
    }

    /** 时间字段窗口（datetime；含起止时刻） */
    private function inDateTimeWindow($from, $to): bool
    {
        $now = time();
        $from = $this->nullableDate($from);
        $to = $this->nullableDate($to);
        if ($from !== null) {
            $ts = strtotime($from);
            if ($ts !== false && $ts > $now) return false;
        }
        if ($to !== null) {
            $ts = strtotime($to);
            if ($ts !== false && $ts < $now) return false;
        }
        return true;
    }
}
