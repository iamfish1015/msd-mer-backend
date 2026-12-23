<?php
// +----------------------------------------------------------------------
// | 每食达 · 商户自定义角色服务（2026-12-20）
// +----------------------------------------------------------------------
// | 目标：商户可以「自定义下级员工的权限」，不再只能选 5 个平台模板。
// |
// | 数据模型（最小改动）：
// |   eb_meishida_merchant_role
// |     mer_id     0 = 平台模板（5 条，全局只读，可复制）；>0 = 该商户自定义
// |     is_template 1 = 平台模板 / 0 = 商户自定义（DDL 01 新增列，兼容未执行）
// |     role_key    唯一键 uk_mer_key(mer_id, role_key)；自定义键规则 c_<mer>_<seq>
// |     perms_json  角色权限码集（只存「可授予且非红线」的码）
// |     status/is_del/is_preset/is_owner 沿用既有列
// |     created_by/updated_by 操作人 merchant_admin_id（DDL 01 新增列）
// |
// | 铁律：
// |   1) 红线 6 码（MerchantPermService::RED_LINE_CODES）永不写入任何角色/员工 — 直接 400 拒绝整单，不静默丢弃；
// |   2) 未知码 400；__ALL__ 400；非可授予码 400；
// |   3) 平台模板（mer_id=0 / is_template=1）只读：改/删 → 403 TEMPLATE_READONLY，只能 copy-template；
// |   4) 跨商户 role_key → 404（不泄漏别家店是否存在该键）；
// |   5) 角色被员工占用时：删除 → 400 ROLE_IN_USE；编辑权限 → 只同步「没被单独微调过」的员工
// |      （perms_json 与该角色旧码集完全一致的员工），逐员工 perm_version+1；被微调过的员工保持原样；
// |   6) 判权仍以员工 perms_json 为唯一真源（本服务只维护「角色=预填模板」与默认继承关系）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\facade\Db;

class MerchantRoleService
{
    public const ROLE = 'meishida_merchant_role';
    public const STAFF = 'meishida_merchant_staff';

    /** 单商户自定义角色上限（防刷；超过返回 400 ROLE_LIMIT） */
    public const MAX_CUSTOM_ROLES = 20;

    /** 自定义 role_key 前缀（平台模板永不使用 c_ 前缀） */
    public const CUSTOM_PREFIX = 'c_';

    /** DDL 列就绪 memo（每请求只查一次 information_schema） */
    private static array $colMemo = [];

    private function perm(): MerchantPermService
    {
        return app()->make(MerchantPermService::class);
    }

    // ==================================================================
    // 读：列表 / 模板 / 单条
    // ==================================================================

    /**
     * 商户端角色总表：平台模板（可复制）+ 本店自定义角色（可编辑/删除）
     * @return array{platform_templates:array,custom_roles:array,summary:array,red_line:array,grantable_codes:array}
     */
    public function listForMerchant(int $merId): array
    {
        $templates = [];
        $custom = [];
        foreach ($this->allRows($merId) as $row) {
            $item = $this->present($row, $merId);
            if ($item['is_template'] === 1) {
                // 平台模板永远归属平台（mer_id=0）；防御：别家店的行不可能被读到
                $templates[] = $item;
            } else {
                $custom[] = $item;
            }
        }
        // 平台模板排序：店主模板在最前，其余按 id 升序（与旧 UI 一致）
        usort($templates, static function ($a, $b) {
            return [$b['is_owner'], $a['sort']] <=> [$a['is_owner'], $b['sort']];
        });
        usort($custom, static function ($a, $b) {
            return $a['sort'] <=> $b['sort'];
        });
        $codes = MerchantPermService::CATALOG;
        $red = MerchantPermService::RED_LINE_CODES;
        $grantable = $this->perm()->grantableCodes();
        $domains = [];
        foreach ($codes as $c) $domains[$c['domain']] = true;
        return [
            'platform_templates' => $templates,
            'custom_roles' => $custom,
            'summary' => [
                'templates' => count($templates),
                'custom' => count($custom),
                'total' => count($templates) + count($custom),
                'max_custom' => self::MAX_CUSTOM_ROLES,
                'codes' => count($codes),
                'domains' => count($domains),
                'red_line' => count($red),
                'grantable' => count($grantable),
            ],
            'red_line' => array_values($red),
            'grantable_codes' => $grantable,
        ];
    }

    /** 平台模板（mer_id=0 / is_template=1），店主模板 excluded 时可传 $excludeOwner */
    public function templates(bool $excludeOwner = false): array
    {
        $out = [];
        foreach ($this->allRows(0) as $row) {
            $item = $this->present($row, 0);
            if ($item['is_template'] !== 1) continue;
            if ($excludeOwner && $item['is_owner'] === 1) continue;
            $out[] = $item;
        }
        usort($out, static function ($a, $b) {
            return [$b['is_owner'], $a['sort']] <=> [$a['is_owner'], $b['sort']];
        });
        return $out;
    }

    /** 本店自定义角色 */
    public function customRoles(int $merId): array
    {
        $out = [];
        foreach ($this->allRows($merId) as $row) {
            $item = $this->present($row, $merId);
            if ($item['is_template'] === 0 && (int)$item['mer_id'] === $merId) $out[] = $item;
        }
        usort($out, static function ($a, $b) { return $a['sort'] <=> $b['sort']; });
        return $out;
    }

    /** 按 role_key 取角色（先本店自定义，再平台模板） */
    public function findByKey(int $merId, string $roleKey): ?array
    {
        $roleKey = trim($roleKey);
        if ($roleKey === '') return null;
        if ($merId > 0) {
            $row = Db::name(self::ROLE)->where('mer_id', $merId)->where('role_key', $roleKey)->where('is_del', 0)->find();
            if ($row) return $this->present($row, $merId);
        }
        $row = Db::name(self::ROLE)->where('mer_id', 0)->where('role_key', $roleKey)->where('is_del', 0)->find();
        return $row ? $this->present($row, $merId) : null;
    }

    // ==================================================================
    // 写：保存（新增 / 编辑）
    // ==================================================================

    /**
     * @param array $in ['role_key'=>?, 'name'=>?, 'intro'=>?, 'perms'=>[], 'status'=>0|1]
     * @return array{role:array,synced_staff:int,created:bool}
     * @throws \app\common\services\v6write\V6WriteException
     */
    public function save(int $merId, array $in, int $operatorId, string $operatorType = 'merchant_admin'): array
    {
        if ($merId <= 0) {
            throw $this->err(400, 'MERCHANT_SCOPE_INVALID', '品牌参数错误');
        }
        $roleKey = strtolower(trim((string)($in['role_key'] ?? '')));
        $row = null;
        if ($roleKey !== '') {
            // 平台模板只读：先判模板，再判本店自定义
            $tpl = Db::name(self::ROLE)->where('mer_id', 0)->where('role_key', $roleKey)->where('is_del', 0)->find();
            if ($tpl) {
                throw $this->err(403, 'TEMPLATE_READONLY', '平台预置模板不能直接修改；如需微调，请先「复制为自定义角色」', [
                    'role_key' => $roleKey, 'missing' => 'role.custom',
                ]);
            }
            $row = Db::name(self::ROLE)->where('mer_id', $merId)->where('role_key', $roleKey)->where('is_del', 0)->find();
            if (!$row) {
                throw $this->err(404, 'ROLE_NOT_FOUND', '角色不存在或已删除，请刷新后重试', ['role_key' => $roleKey]);
            }
            if ($this->isPlatformRow($row)) {
                throw $this->err(403, 'TEMPLATE_READONLY', '平台预置模板不能直接修改；请先「复制为自定义角色」', ['role_key' => $roleKey]);
            }
        }

        // 名称
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') {
            if (!$row) throw $this->err(400, 'ROLE_NAME_REQUIRED', '请填写角色名称', ['field' => 'name']);
            $name = (string)($row['name'] ?? '');
        }
        $nameLen = mb_strlen($name);
        if ($nameLen > 16) {
            throw $this->err(400, 'ROLE_NAME_TOO_LONG', '角色名称最多 16 个字', ['field' => 'name', 'length' => $nameLen]);
        }
        $this->assertNameUnique($merId, $name, (int)($row['id'] ?? 0));

        // 权限：严格逐码校验（红线/未知/不可授予 → 整单拒绝）
        $oldPerms = $row ? $this->decodeStrict((string)($row['perms_json'] ?? '')) : [];
        if (array_key_exists('perms', $in) && $in['perms'] !== null) {
            $perms = $this->normalizePermsStrict($in['perms']);
        } else {
            $perms = $oldPerms;
        }

        // 状态
        $status = 1;
        if (array_key_exists('status', $in) && $in['status'] !== null) {
            $status = (int)$in['status'] === 0 ? 0 : 1;
        } elseif ($row) {
            $status = (int)($row['status'] ?? 1) === 0 ? 0 : 1;
        }

        $intro = mb_substr(trim((string)($in['intro'] ?? '')), 0, 120);
        $now = date('Y-m-d H:i:s');
        $syncCount = 0;

        if (!$row) {
            // 新增：生成 c_<mer>_<seq>，mer_id 落本店
            $customCount = (int)Db::name(self::ROLE)->where('mer_id', $merId)->where('is_del', 0)->count();
            if ($customCount >= self::MAX_CUSTOM_ROLES) {
                throw $this->err(400, 'ROLE_LIMIT', '本品牌自定义角色最多 ' . self::MAX_CUSTOM_ROLES . ' 个，请先删除不用的角色', [
                    'limit' => self::MAX_CUSTOM_ROLES,
                ]);
            }
            $roleKey = $this->nextRoleKey($merId);
            $payload = [
                'mer_id' => $merId,
                'role_key' => $roleKey,
                'name' => $name,
                'intro' => $intro,
                'perms_json' => json_encode($perms, JSON_UNESCAPED_UNICODE),
                'is_preset' => 0,
                'is_owner' => 0,
                'status' => $status,
                'is_del' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ];
            if ($this->colReady('is_template')) $payload['is_template'] = 0;
            if ($this->colReady('created_by')) $payload['created_by'] = $operatorId;
            if ($this->colReady('updated_by')) $payload['updated_by'] = $operatorId;
            Db::name(self::ROLE)->insert($payload);
            $created = true;
        } else {
            if (!$this->isSameMerchantRow($row, $merId)) {
                throw $this->err(404, 'ROLE_NOT_FOUND', '角色不存在或已删除', ['role_key' => $roleKey]);
            }
            $payload = [
                'name' => $name,
                'intro' => $intro,
                'perms_json' => json_encode($perms, JSON_UNESCAPED_UNICODE),
                'status' => $status,
                'update_time' => $now,
            ];
            if ($this->colReady('updated_by')) $payload['updated_by'] = $operatorId;
            Db::name(self::ROLE)->where('id', (int)$row['id'])->update($payload);
            // 角色权限变了：同步「未被单独微调」的员工（perms_json 与该角色旧码集一致的）
            if ($this->canonical($oldPerms) !== $this->canonical($perms)) {
                $syncCount = $this->syncBoundStaff($merId, $roleKey, $oldPerms, $perms, $operatorId);
            }
            $created = false;
        }

        $fresh = $this->findByKey($merId, $roleKey);
        $this->audit($merId, $operatorId, $operatorType, $created ? 'role.create' : 'role.update',
            ($created ? '新建角色 ' : '修改角色 ') . $roleKey . ' · ' . $name . ' · 权限 ' . count($perms) . ' 项'
            . ($syncCount > 0 ? ' · 同步员工 ' . $syncCount . ' 人' : ''));

        return ['role' => $fresh ?: [], 'synced_staff' => $syncCount, 'created' => $created];
    }

    // ==================================================================
    // 写：删除
    // ==================================================================

    /** @return array{role_key:string,deleted:bool} */
    public function delete(int $merId, string $roleKey, int $operatorId, string $operatorType = 'merchant_admin'): array
    {
        if ($merId <= 0) throw $this->err(400, 'MERCHANT_SCOPE_INVALID', '品牌参数错误');
        $roleKey = strtolower(trim($roleKey));
        if ($roleKey === '') throw $this->err(400, 'ROLE_KEY_REQUIRED', '请选择要删除的角色');
        $tpl = Db::name(self::ROLE)->where('mer_id', 0)->where('role_key', $roleKey)->where('is_del', 0)->find();
        if ($tpl) {
            throw $this->err(403, 'TEMPLATE_READONLY', '平台预置模板不能删除', ['role_key' => $roleKey]);
        }
        $row = Db::name(self::ROLE)->where('mer_id', $merId)->where('role_key', $roleKey)->where('is_del', 0)->find();
        if (!$row) throw $this->err(404, 'ROLE_NOT_FOUND', '角色不存在或已删除', ['role_key' => $roleKey]);
        if ($this->isPlatformRow($row)) {
            throw $this->err(403, 'TEMPLATE_READONLY', '平台预置模板不能删除', ['role_key' => $roleKey]);
        }
        $used = $this->countStaff($merId, $roleKey);
        if ($used > 0) {
            throw $this->err(400, 'ROLE_IN_USE', '还有 ' . $used . ' 名员工在用这个角色，请先把他们改成别的角色', [
                'role_key' => $roleKey, 'staff_count' => $used,
            ]);
        }
        $payload = ['is_del' => 1, 'update_time' => date('Y-m-d H:i:s')];
        if ($this->colReady('updated_by')) $payload['updated_by'] = $operatorId;
        Db::name(self::ROLE)->where('id', (int)$row['id'])->update($payload);
        $this->audit($merId, $operatorId, $operatorType, 'role.delete', '删除角色 ' . $roleKey . ' · ' . (string)($row['name'] ?? ''));
        return ['role_key' => $roleKey, 'deleted' => true];
    }

    // ==================================================================
    // 写：复制平台模板 → 本店自定义
    // ==================================================================

    /**
     * @param string $templateKey 平台模板 role_key（operator/service/warehouse/viewer 等）
     * @param string $name 省略时自动「<模板名>（自定义）」并去重
     * @return array{role:array,created:bool,synced_staff:int,from_template:string}
     */
    public function copyTemplate(int $merId, string $templateKey, string $name, int $operatorId, string $operatorType = 'merchant_admin'): array
    {
        if ($merId <= 0) throw $this->err(400, 'MERCHANT_SCOPE_INVALID', '品牌参数错误');
        $templateKey = strtolower(trim($templateKey));
        if ($templateKey === '') throw $this->err(400, 'TEMPLATE_KEY_REQUIRED', '请选择要复制的平台模板');
        $tpl = Db::name(self::ROLE)->where('mer_id', 0)->where('role_key', $templateKey)->where('is_del', 0)->find();
        if (!$tpl) {
            // DB 缺行时用代码常量兜底（与 MerchantPermService::PRESET_ROLES 一致）
            $preset = MerchantPermService::PRESET_ROLES[$templateKey] ?? null;
            if (!$preset) throw $this->err(404, 'TEMPLATE_NOT_FOUND', '平台模板不存在，请刷新后重试', ['template' => $templateKey]);
            $tpl = [
                'role_key' => $templateKey,
                'name' => (string)$preset['name'],
                'intro' => (string)$preset['intro'],
                'perms_json' => json_encode($preset['perms'], JSON_UNESCAPED_UNICODE),
            ];
        }
        $tplPerms = $this->decodeStrict((string)($tpl['perms_json'] ?? ''));
        if (in_array(MerchantPermService::ALL, $tplPerms, true)) $tplPerms = $this->perm()->grantableCodes();
        $tplPerms = $this->filterGrantable($tplPerms);
        $baseName = trim((string)($tpl['name'] ?? $templateKey));
        $name = trim($name);
        if ($name === '') $name = $this->uniqueName($merId, $baseName . '（自定义）', 0);
        $res = $this->save($merId, [
            'role_key' => '',
            'name' => $name,
            // 说明不继承模板 intro：平台模板的 intro 是运营文案（且历史库存在个别编码异常），
            // 复制出来让店主自己写更干净（保存后可在「编辑角色」里补）。
            'intro' => '',
            'perms' => $tplPerms,
            'status' => 1,
        ], $operatorId, $operatorType);
        $res['from_template'] = $templateKey;
        $this->audit($merId, $operatorId, $operatorType, 'role.copy',
            '复制模板 ' . $templateKey . ' → ' . (string)($res['role']['role_key'] ?? '') . ' · ' . $name);
        return $res;
    }

    // ==================================================================
    // 权限目录（前端渲染权限树用）
    // ==================================================================

    public function catalog(): array
    {
        $domains = [];
        foreach (MerchantPermService::CATALOG as $code => $info) {
            $d = (string)$info['domain'];
            if (!isset($domains[$d])) {
                $domains[$d] = ['domain' => $d, 'domain_name' => (string)$info['domain_name'], 'codes' => []];
            }
            $red = MerchantPermService::isRedLine($code);
            $domains[$d]['codes'][] = [
                'code' => $code,
                'name' => (string)$info['name'],
                'grantable' => !$red && !empty($info['grantable']),
                'red_line' => $red,
                'high_sensitive' => !empty($info['high_sensitive']),
                'phase' => (string)($info['phase'] ?? ''),
                'scope' => (string)($info['scope'] ?? ''),
                'landing' => (string)($info['landing'] ?? ''),
            ];
        }
        $grantable = $this->perm()->grantableCodes();
        return [
            'domains' => array_values($domains),
            'total' => count(MerchantPermService::CATALOG),
            'domain_count' => count($domains),
            'grantable_count' => count($grantable),
            'red_line' => array_values(MerchantPermService::RED_LINE_CODES),
            'default_staff_perms' => array_values(MerchantPermService::DEFAULT_STAFF_PERMS),
            'grantable_codes' => $grantable,
        ];
    }

    // ==================================================================
    // 内部：行读取 / 呈现 / 校验 / 同步
    // ==================================================================

    /** 本店可见行（平台模板 mer_id=0 + 本店自定义 mer_id=$merId），过滤软删 */
    private function allRows(int $merId): array
    {
        try {
            $q = Db::name(self::ROLE)->where('is_del', 0);
            if ($merId > 0) {
                $q->where(function ($qq) use ($merId) {
                    $qq->where('mer_id', 0)->whereOr('mer_id', $merId);
                });
            } else {
                $q->where('mer_id', 0);
            }
            return $q->order('id asc')->select()->toArray();
        } catch (\Throwable $e) {
            // 表未建（极早期环境）：回落代码常量，保证页面不 500
            return [];
        }
    }

    private function isPlatformRow(array $row): bool
    {
        if ((int)($row['mer_id'] ?? 0) === 0) return true;
        if ($this->colReady('is_template') && (int)($row['is_template'] ?? 0) === 1) return true;
        return (int)($row['is_preset'] ?? 0) === 1;
    }

    private function isSameMerchantRow(array $row, int $merId): bool
    {
        return (int)($row['mer_id'] ?? 0) === $merId && !$this->isPlatformRow($row);
    }

    /** DB 行 → 前端结构（权限已过滤为「可授予且非红线」；平台模板附 can_copy） */
    private function present(array $row, int $merId): array
    {
        $roleKey = (string)($row['role_key'] ?? '');
        $isTemplate = $this->isPlatformRow($row) ? 1 : 0;
        $perms = $this->decodeStrict((string)($row['perms_json'] ?? ''));
        if (in_array(MerchantPermService::ALL, $perms, true)) $perms = $this->perm()->grantableCodes();
        $perms = $this->filterGrantable($perms);
        $isOwner = (int)($row['is_owner'] ?? 0) === 1 || $roleKey === 'owner';
        $status = (int)($row['status'] ?? 1) === 0 ? 0 : 1;
        $staffCount = $isTemplate ? 0 : $this->countStaff($merId, $roleKey);
        return [
            'id' => (int)($row['id'] ?? 0),
            'role_key' => $roleKey,
            'name' => (string)($row['name'] ?? $roleKey),
            'intro' => (string)($row['intro'] ?? ''),
            'perms' => $perms,
            'perm_count' => count($perms),
            'is_template' => $isTemplate,
            'is_preset' => (int)($row['is_preset'] ?? 0),
            'is_owner' => $isOwner ? 1 : 0,
            'mer_id' => (int)($row['mer_id'] ?? 0),
            'status' => $status,
            'staff_count' => $staffCount,
            // 平台模板：可复制成自定义；商户自定义：可编辑/删除（有员工占用时删除被拒）
            'can_copy' => $isTemplate === 1 ? 1 : 0,
            'can_edit' => $isTemplate === 0 ? 1 : 0,
            'can_delete' => $isTemplate === 0 && $staffCount === 0 ? 1 : 0,
            'editable' => $isTemplate === 0 ? 1 : 0,
            'created_by' => (int)($row['created_by'] ?? 0),
            'updated_by' => (int)($row['updated_by'] ?? 0),
            'create_time' => (string)($row['create_time'] ?? ''),
            'update_time' => (string)($row['update_time'] ?? ''),
            'sort' => (int)($row['id'] ?? 0),
        ];
    }

    /** 严格校验：未知码/红线码/不可授予码/__ALL__ → 400 整单拒绝 */
    public function normalizePermsStrict($raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            throw $this->err(400, 'PERM_INVALID', '权限清单格式不正确（应为权限码数组）', ['field' => 'perms']);
        }
        $ok = [];
        $red = [];
        $unknown = [];
        foreach ($raw as $c) {
            $c = is_string($c) ? trim($c) : '';
            if ($c === '') continue;
            if ($c === MerchantPermService::ALL) { $red[] = $c; continue; }
            if (!isset(MerchantPermService::CATALOG[$c])) { $unknown[] = $c; continue; }
            $grantable = !empty(MerchantPermService::CATALOG[$c]['grantable']);
            if (MerchantPermService::isRedLine($c) || !$grantable) { $red[] = $c; continue; }
            if (!in_array($c, $ok, true)) $ok[] = $c;
        }
        if ($red) {
            $names = [];
            foreach (array_values(array_unique($red)) as $c) {
                $names[] = $c === MerchantPermService::ALL ? '全部权限标记' : (string)(MerchantPermService::CATALOG[$c]['name'] ?? $c);
            }
            throw $this->err(400, 'PERM_NOT_ALLOWED', '这些权限只有店主能持有（红线），不能授予员工或角色：' . implode('、', $names), [
                'codes' => array_values(array_unique($red)),
                'reason' => 'red_line',
                'grantable_codes' => $this->perm()->grantableCodes(),
            ]);
        }
        if ($unknown) {
            throw $this->err(400, 'PERM_UNKNOWN', '有不认识的权限码，请刷新页面后重试：' . implode('、', array_slice(array_values(array_unique($unknown)), 0, 8)), [
                'codes' => array_values(array_unique($unknown)),
            ]);
        }
        return $ok;
    }

    private function filterGrantable(array $perms): array
    {
        $out = [];
        foreach ($perms as $c) {
            if (!is_string($c) || !isset(MerchantPermService::CATALOG[$c])) continue;
            if (MerchantPermService::isRedLine($c)) continue;
            if (empty(MerchantPermService::CATALOG[$c]['grantable'])) continue;
            if (!in_array($c, $out, true)) $out[] = $c;
        }
        return $out;
    }

    private function decodeStrict(string $json): array
    {
        if (trim($json) === '') return [];
        $d = json_decode($json, true);
        return is_array($d) ? array_values(array_filter($d, 'is_string')) : [];
    }

    private function canonical(array $perms): string
    {
        $p = array_values(array_unique($perms));
        sort($p);
        return implode('|', $p);
    }

    /** 同名去重（平台模板 + 本店自定义，同为「商户可见名字空间」） */
    private function assertNameUnique(int $merId, string $name, int $selfId): void
    {
        try {
            $q = Db::name(self::ROLE)->where('is_del', 0)->where('name', $name);
            if ($merId > 0) {
                $q->where(function ($qq) use ($merId) {
                    $qq->where('mer_id', 0)->whereOr('mer_id', $merId);
                });
            } else {
                $q->where('mer_id', 0);
            }
            if ($selfId > 0) $q->where('id', '<>', $selfId);
            $hit = $q->find();
        } catch (\Throwable $e) {
            $hit = null;
        }
        if ($hit) {
            throw $this->err(400, 'ROLE_NAME_DUPLICATE', '已有同名角色「' . $name . '」，请换个名字', [
                'field' => 'name', 'name' => $name, 'exists_role_key' => (string)($hit['role_key'] ?? ''),
            ]);
        }
    }

    /** 自动命名去重：<base> → <base> 2 → <base> 3（总长不超过 16 字） */
    private function uniqueName(int $merId, string $base, int $selfId): string
    {
        $name = mb_substr($base, 0, 16);
        $i = 1;
        while ($i <= 99) {
            try {
                $q = Db::name(self::ROLE)->where('is_del', 0)->where('name', $name);
                if ($merId > 0) {
                    $q->where(function ($qq) use ($merId) {
                        $qq->where('mer_id', 0)->whereOr('mer_id', $merId);
                    });
                } else {
                    $q->where('mer_id', 0);
                }
                if ($selfId > 0) $q->where('id', '<>', $selfId);
                $exists = $q->find();
            } catch (\Throwable $e) {
                $exists = null;
            }
            if (!$exists) return $name;
            $i++;
            $suffix = ' ' . $i;
            $name = mb_substr($base, 0, 16 - mb_strlen($suffix)) . $suffix;
        }
        return mb_substr($base . ' ' . mt_rand(10, 99), 0, 16);
    }

    /** 自定义 role_key 生成：c_<mer_id>_<seq>（seq 从 1 递增，全表唯一） */
    private function nextRoleKey(int $merId): string
    {
        $prefix = self::CUSTOM_PREFIX . $merId . '_';
        $keys = [];
        try {
            $keys = Db::name(self::ROLE)->where('mer_id', $merId)->whereLike('role_key', $prefix . '%')->column('role_key');
        } catch (\Throwable $e) {
            $keys = [];
        }
        $max = 0;
        $set = [];
        foreach ((array)$keys as $k) {
            $k = (string)$k;
            $set[$k] = true;
            if (preg_match('/^' . preg_quote($prefix, '/') . '(\d+)$/', $k, $m)) {
                $max = max($max, (int)$m[1]);
            }
        }
        $seq = $max + 1;
        $key = $prefix . $seq;
        while (isset($set[$key])) {
            $seq++;
            $key = $prefix . $seq;
        }
        return $key;
    }

    public function countStaff(int $merId, string $roleKey): int
    {
        if ($merId <= 0 || $roleKey === '') return 0;
        try {
            return (int)Db::name(self::STAFF)
                ->where('mer_id', $merId)->where('role_key', $roleKey)->where('is_del', 0)->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 角色权限变更 → 同步「未被单独微调」的员工：
     * 只更新 perms_json 与旧码集完全一致（顺序无关）的员工行，perm_version+1，写变更流水。
     * @return int 实际同步人数
     */
    private function syncBoundStaff(int $merId, string $roleKey, array $oldPerms, array $newPerms, int $operatorId): int
    {
        $oldCanonical = $this->canonical($oldPerms);
        $now = date('Y-m-d H:i:s');
        $newJson = json_encode($newPerms, JSON_UNESCAPED_UNICODE);
        $count = 0;
        try {
            $rows = Db::name(self::STAFF)
                ->where('mer_id', $merId)->where('role_key', $roleKey)->where('is_del', 0)
                ->field('id,uid,perms_json,role')->select()->toArray();
        } catch (\Throwable $e) {
            return 0;
        }
        foreach ($rows as $sr) {
            if ((int)($sr['role'] ?? 0) === 1) continue; // 店主行永不动
            if ($this->canonical($this->decodeStrict((string)($sr['perms_json'] ?? ''))) !== $oldCanonical) continue;
            try {
                Db::name(self::STAFF)->where('id', (int)$sr['id'])->update([
                    'perms_json' => $newJson,
                    'perm_version' => Db::raw('perm_version + 1'),
                    'perm_update_time' => $now,
                    'perm_operator' => $operatorId,
                ]);
                $count++;
                $this->perm()->tryLog($merId, (int)$sr['uid'], 'perm', $operatorId,
                    '角色改权同步 · ' . $roleKey . ' · ' . count($oldPerms) . '→' . count($newPerms) . ' 项');
            } catch (\Throwable $e) {
                // 单行失败不影响其余员工（下次保存会再次同步）
            }
        }
        // 角色改权同步进了员工行 → 请求内权限快照立即失效（下一次判权/回读用新码集）
        if ($count > 0) $this->perm()->forgetMemo();
        return $count;
    }

    /** DDL 列是否已就绪（未执行 DDL 时降级：不写这些列，读时用 is_preset/mer_id 判定） */
    private function colReady(string $col): bool
    {
        if (array_key_exists($col, self::$colMemo)) return self::$colMemo[$col];
        try {
            $c = Db::query(
                "SELECT COUNT(*) AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'eb_" . self::ROLE . "' AND column_name = ?",
                [$col]
            );
            $ready = (int)($c[0]['c'] ?? 0) > 0;
        } catch (\Throwable $e) {
            $ready = false;
        }
        self::$colMemo[$col] = $ready;
        return $ready;
    }

    /** 统一审计（复用 eb_meishida_staff_log；失败不阻断主流程） */
    private function audit(int $merId, int $operatorId, string $operatorType, string $action, string $reason): void
    {
        try {
            Db::name('meishida_staff_log')->insert([
                'mer_id' => $merId,
                'uid' => 0,
                'role' => 0,
                'action' => mb_substr($action, 0, 16),
                'operator_type' => mb_substr($operatorType, 0, 16),
                'operator_uid' => $operatorId,
                'reason' => mb_substr($reason, 0, 255),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            // 留���失败不影响业务
        }
    }

    private function err(int $http, string $code, string $msg, array $data = []): \app\common\services\v6write\V6WriteException
    {
        return new \app\common\services\v6write\V6WriteException($http, $code, $msg, $data ?: null);
    }
}
