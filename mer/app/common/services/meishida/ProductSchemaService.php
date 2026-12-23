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
     * 2026-12-23 老板口径：必填只留 3 项（保质期/储存温度/包装图）→ 旧端只发得出保质期
     * （旧端无 storage 键、包装图是「建议上传」通道），故旧口径只留「保质期」，
     * 不能把 storage/packaging_image 加进来，否则旧端恒被拦。
     */
    public function legacyRequiredComplianceFields(): array
    {
        return ['shelf_life'];
    }

    /**
     * P0-2 预包装合规必填字段（提交审核强制；存草稿不拦）
     * 2026-12-23 老板口径（最终）：必填 2 项=保质期(shelf_life)/储存温度(storage→ext.storage_temp)；
     *   其余全部选填：包装图/品种/品牌/产品标准证号/执行标准/生产商/生产许可证号(SC)/净含量/产地/包冰率/箱规
     *   （字段仍落库/回显/展示，不删字段/表列；选填缺失不拦提交、不进缺项统计、不问责）。
     *   产品标准证号 standard_no 与 执行标准 exec_standard 视为同一件事，任一有值即算已填。
     *   进口单证仍按 is_import=1 条件必填（见 conditionalRequiredFields）。
     *   兼容：旧 1.0.272 客户端 payload 无 storage 键，调用方按 legacy 口径（仅保质期）放行。
     * 依据《食品安全法》预包装食品标签要求。
     */
    public function requiredComplianceFields(): array
    {
        return ['shelf_life', 'storage'];
    }

    /**
     * 合并显示/合并判空的同义字段组（组内任一有值 = 已填；展示只出一行）。
     * standard_no（产品标准证号）与 exec_standard（执行标准）是同一件事：生产库 628 条里
     * 51 条填了 standard_no、131 条填了 exec_standard，只填 exec_standard 的有 80 条、
     * 只填 standard_no 的 0 条 —— 所以按 standard_no 单字段判空会对那 80 条永远误报「没填产品标准证号」。
     * @return array<string,string[]> 主字段 => 同义字段（主字段优先取主字段值）
     */
    public function complianceAliasGroups(): array
    {
        return [
            'exec_standard' => ['exec_standard', 'standard_no'],
            'standard_no' => ['standard_no', 'exec_standard'],
        ];
    }

    /** 同义换算：给定字段值表，返回「该字段按同义组兜底后」的值（无同义组则原值） */
    public function aliasValue(string $key, array $values): string
    {
        foreach (($this->complianceAliasGroups()[$key] ?? [$key]) as $k) {
            $v = trim((string)($values[$k] ?? ''));
            if ($v !== '') return $v;
        }
        return '';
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

    /** 由 ext 行归一为外部 compliance 值（2 必填 + 选填 + 条件项；storage 取 storage_temp） */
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
            'standard_no' => $ext['standard_no'] ?? '',
            'variety' => $ext['variety'] ?? '',
            'brand_name' => $ext['brand_name'] ?? '',
            'glaze_rate' => $ext['glaze_rate'] ?? '',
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

    /** 判空（同义组内的字段一律按「组内任一有值 = 已填」判；见 complianceAliasGroups） */
    private function isEmptyForKey(string $key, array $values): bool
    {
        if (!isset($this->complianceAliasGroups()[$key])) {
            return $this->isEmptyValue($values[$key] ?? null);
        }
        return $this->aliasValue($key, $values) === '';
    }

    /**
     * 提交审核前必填校验：核心 4 项 + 预包装合规必填 2 项（legacy=true 时仅保质期 1 项）+ 条件必填（进口单证）。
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
            if ($this->isEmptyForKey($k, $values)) {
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
            if ($this->isEmptyForKey($k, $values)) {
                $missing[] = $conf['fields'][$k]['name'] ?? $k;
            }
        }
        return $missing;
    }

    /**
     * 缺失字段按组返回（key 维度）：core=核心必填 / compliance=合规必填 2 项（legacy=true 时仅保质期 1 项）/ conditional=条件必填
     * 供「存量商品合规白名单」判断：仅 compliance 缺失时可豁免，core/conditional 缺失仍拦。
     * 2026-12-23：compliance=保质期/储存温度（包装图、净含量、产地、生产商、SC、执行标准/产品标准证号、品种、品牌等全部选填，不参与缺项判断/不拦提交）。
     */
    public function missingRequiredGroups(array $values, bool $legacyFour = false): array
    {
        $groups = ['core' => [], 'compliance' => [], 'conditional' => []];
        $requiredCompliance = $legacyFour ? $this->legacyRequiredComplianceFields() : $this->requiredComplianceFields();
        foreach ($this->requiredCoreFields() as $k) {
            if ($this->isEmptyForKey($k, $values)) {
                $groups['core'][] = $k;
            }
        }
        foreach ($requiredCompliance as $k) {
            if ($this->isEmptyForKey($k, $values)) {
                $groups['compliance'][] = $k;
            }
        }
        foreach ($this->conditionalRequiredFields($values) as $k) {
            if ($this->isEmptyForKey($k, $values)) {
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
