<?php
// +----------------------------------------------------------------------
// | 商品字段 Schema 服务（单一真源读取 + 角色过滤）
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

class ProductSchemaService
{
    /** 返回给前端的完整 schema（按角色裁剪 admin_only / platform_only） */
    public function forRole(bool $isPlatform, bool $canCost): array
    {
        $conf = config('product_schema');
        $fields = [];
        foreach ($conf['fields'] as $key => $f) {
            if (!empty($f['admin_only']) && !$canCost) {
                continue;
            }
            $fields[$key] = $f;
        }
        $columns = [];
        foreach ($conf['columns'] as $key => $c) {
            if (!empty($c['admin_only']) && !$canCost) {
                continue;
            }
            if (!empty($c['platform_only']) && !$isPlatform) {
                continue;
            }
            $columns[$key] = $c;
        }
        return ['groups' => $conf['groups'], 'fields' => $fields, 'columns' => $columns];
    }

    public function fieldRule(string $key): ?array
    {
        $conf = config('product_schema');
        return $conf['fields'][$key] ?? null;
    }

    /** 通用层必填字段（P0 强制） */
    public function requiredCoreFields(): array
    {
        // 提交硬性必填：名称 / 类目 / 售价 / 库存（主图在控制器单独校验）；其余为完整度项
        return ['store_name', 'cate_id', 'price', 'stock'];
    }

    /**
     * 旧 1.0.272 客户端（无 storage 键）兼容口径。
     * 2026-12-20 老板拍板：产地/生产商改选填 → 旧口径同步只留「净含量/保质期」
     * （旧端不发 storage 键，不能把贮存条件加进来，否则旧端恒被拦；旧 4 必填已无人需要）。
     */
    public function legacyRequiredComplianceFields(): array
    {
        return ['net_content', 'shelf_life'];
    }

    /**
     * P0-2 预包装合规必填字段（提交审核强制；存草稿不拦）
     * 2026-12-20 老板拍板口径 3+：必填 3 项=净含量/保质期/贮存条件(storage→ext.storage_temp)；
     *   选填（建议填写）5 项=产地/生产商/生产许可证号（SC）/执行标准(exec_standard)/包装图（包装图保留「建议上传」语义：
     *   缺失不拦提交，审核端可据此要求商户补图；字段仍落库/回显/展示，不删字段/表列）。
     *   进口单证仍按 is_import=1 条件必填（见 conditionalRequiredFields）。
     *   兼容：旧 1.0.272 客户端 payload 无 storage/exec_standard 键，调用方按 legacy 口径（净含量/保质期）放行。
     * 依据《食品安全法》预包装食品标签要求。
     */
    public function requiredComplianceFields(): array
    {
        return ['net_content', 'shelf_life', 'storage'];
    }

    /** 外部合规 key → ext 列映射（storage → storage_temp；其余同名；用于读写/回填/DTO） */
    public function complianceColumnMap(): array
    {
        return [
            'net_content' => 'net_content',
            'shelf_life' => 'shelf_life',
            'origin' => 'origin',
            'producer' => 'producer',
            'storage' => 'storage_temp',
            'exec_standard' => 'exec_standard',
            'license_no' => 'license_no',
            'packaging_image' => 'packaging_image',
            'is_import' => 'is_import',
            'import_docs' => 'import_docs',
            'box_spec' => 'box_spec',
        ];
    }

    /** 由 ext 行归一为外部 compliance 值（3 必填 + 选填 + 条件项；storage 取 storage_temp） */
    public function complianceValuesFromExt(array $ext): array
    {
        $isImport = (int)($ext['is_import'] ?? 0) === 1 ? 1 : 0;
        return [
            'net_content' => $ext['net_content'] ?? '',
            'shelf_life' => $ext['shelf_life'] ?? '',
            'origin' => $ext['origin'] ?? '',
            'producer' => $ext['producer'] ?? '',
            'storage' => $ext['storage_temp'] ?? '',
            'license_no' => $ext['license_no'] ?? '',
            'exec_standard' => $ext['exec_standard'] ?? '',
            'packaging_image' => $ext['packaging_image'] ?? '',
            'box_spec' => $ext['box_spec'] ?? '',
            'is_import' => $isImport,
            'import_docs' => $ext['import_docs'] ?? '',
        ];
    }

    /**
     * 条件必填字段：schema required=2 且 trigger 命中（如 import_docs ← is_import=1）
     * @param array $values 当前字段值（含 is_import 等触发字段）
     */
    public function conditionalRequiredFields(array $values): array
    {
        $conf = config('product_schema');
        $out = [];
        foreach ($conf['fields'] as $key => $f) {
            if ((int)($f['required'] ?? 0) !== 2 || empty($f['trigger']) || !is_array($f['trigger'])) {
                continue;
            }
            $hit = true;
            foreach ($f['trigger'] as $tk => $tv) {
                $cur = $values[$tk] ?? null;
                if (is_int($tv) || is_bool($tv)) {
                    if ((int)$cur !== (int)$tv) { $hit = false; break; }
                } elseif ((string)$cur !== (string)$tv) {
                    $hit = false; break;
                }
            }
            if ($hit) $out[] = $key;
        }
        return $out;
    }

    /** 值是否为空（null / 空串 / 空数组） */
    private function isEmptyValue($v): bool
    {
        if (is_array($v)) {
            foreach ($v as $item) {
                if (trim((string)$item) !== '') return false;
            }
            return true;
        }
        return $v === null || trim((string)$v) === '';
    }

    /**
     * 提交审核前必填校验：核心 4 项 + 预包装合规必填 3 项（legacy=true 时净含量/保质期 2 项）+ 条件必填（进口单证）。
     * @return string[] 缺失字段的中文名（空数组=通过）
     */
    public function missingRequiredFields(array $values, bool $legacyFour = false): array
    {
        $conf = config('product_schema');
        $requiredCompliance = $legacyFour ? $this->legacyRequiredComplianceFields() : $this->requiredComplianceFields();
        $keys = array_merge(
            $this->requiredCoreFields(),
            $requiredCompliance,
            $this->conditionalRequiredFields($values)
        );
        $missing = [];
        foreach (array_unique($keys) as $k) {
            if ($this->isEmptyValue($values[$k] ?? null)) {
                $missing[] = $conf['fields'][$k]['name'] ?? $k;
            }
        }
        return $missing;
    }

    /**
     * 仅合规必填校验（商户小程序 publish / PC 提交共用）
     * @param bool $legacyFour true=旧 1.0.272 客户端兼容（无 storage 键，按旧 4 项+条件项）
     * @return string[] 缺失字段的中文名（空数组=通过）
     */
    public function missingComplianceFields(array $values, bool $legacyFour = false): array
    {
        $conf = config('product_schema');
        $requiredCompliance = $legacyFour ? $this->legacyRequiredComplianceFields() : $this->requiredComplianceFields();
        $keys = array_merge($requiredCompliance, $this->conditionalRequiredFields($values));
        $missing = [];
        foreach (array_unique($keys) as $k) {
            if ($this->isEmptyValue($values[$k] ?? null)) {
                $missing[] = $conf['fields'][$k]['name'] ?? $k;
            }
        }
        return $missing;
    }

    /**
     * 缺失字段按组返回（key 维度）：core=核心必填 / compliance=合规必填 3 项（legacy=true 时净含量/保质期 2 项）/ conditional=条件必填
     * 供「存量商品合规白名单」判断：仅 compliance 缺失时可豁免，core/conditional 缺失仍拦。
     * 2026-12-20 3+：compliance=净含量/保质期/贮存条件（产地/生产商/SC/执行标准/包装图选填，不参与缺项判断/不拦提交）。
     */
    public function missingRequiredGroups(array $values, bool $legacyFour = false): array
    {
        $groups = ['core' => [], 'compliance' => [], 'conditional' => []];
        $requiredCompliance = $legacyFour ? $this->legacyRequiredComplianceFields() : $this->requiredComplianceFields();
        foreach ($this->requiredCoreFields() as $k) {
            if ($this->isEmptyValue($values[$k] ?? null)) {
                $groups['core'][] = $k;
            }
        }
        foreach ($requiredCompliance as $k) {
            if ($this->isEmptyValue($values[$k] ?? null)) {
                $groups['compliance'][] = $k;
            }
        }
        foreach ($this->conditionalRequiredFields($values) as $k) {
            if ($this->isEmptyValue($values[$k] ?? null)) {
                $groups['conditional'][] = $k;
            }
        }
        return $groups;
    }

    /** 字段 key → 中文名（校验提示 / 白名单留痕用） */
    public function fieldName(string $key): string
    {
        $conf = config('product_schema');
        return (string)($conf['fields'][$key]['name'] ?? $key);
    }
}
