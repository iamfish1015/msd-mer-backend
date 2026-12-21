<?php
// +----------------------------------------------------------------------
// | 每食达二开：入驻资质证件（按类型）
// | 说明：营业执照/身份证正反面必填；食品经营许可证与 SC 生产许可证二选一；其余选填。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\exception\ValidateException;

class JoinQualificationService
{
    const MAX_TOTAL = 60;

    /** 资质类型定义：required=true 必填；group=food 表示组内至少一项 */
    public function types(): array
    {
        return [
            'license' => ['label' => '营业执照', 'required' => true, 'max' => 1, 'group' => ''],
            'id_front' => ['label' => '法人身份证正面', 'required' => true, 'max' => 1, 'group' => ''],
            'id_back' => ['label' => '法人身份证反面', 'required' => true, 'max' => 1, 'group' => ''],
            'food_license' => ['label' => '食品经营许可证', 'required' => false, 'max' => 1, 'group' => 'food'],
            'food_filing' => ['label' => '仅销售预包装食品经营者备案信息采集表', 'required' => false, 'max' => 1, 'group' => 'food'],
            'sc_license' => ['label' => 'SC生产许可证', 'required' => false, 'max' => 1, 'group' => 'food'],
            'cold_chain_proof' => ['label' => '工厂/冷库/冷链证明', 'required' => false, 'max' => 10, 'group' => ''],
            'brand_auth' => ['label' => '商标授权书/品牌授权', 'required' => false, 'max' => 10, 'group' => ''],
            'test_report' => ['label' => '商品检测报告', 'required' => false, 'max' => 10, 'group' => ''],
            'import_docs' => ['label' => '进口报关单/检疫证明', 'required' => false, 'max' => 10, 'group' => ''],
            'other' => ['label' => '其他资质', 'required' => false, 'max' => 10, 'group' => ''],
        ];
    }

    public function labels(): array
    {
        $out = [];
        foreach ($this->types() as $key => $t) $out[$key] = $t['label'];
        return $out;
    }

    /**
     * 清洗资质：只接受已知类型、URL 白名单、数量上限；返回 ['license'=>['url'], ...]
     */
    public function clean($raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $types = $this->types();
        $out = [];
        $total = 0;
        foreach ($types as $key => $t) {
            $list = $raw[$key] ?? [];
            $list = is_array($list) ? $list : [];
            $urls = [];
            foreach ($list as $u) {
                $u = is_string($u) ? trim($u) : '';
                if ($u === '') continue;
                if (!preg_match('/\.simadongpin\.com$/i', (string)parse_url($u, PHP_URL_HOST))) {
                    throw new ValidateException($t['label'] . '地址不合法，请重新上传');
                }
                if (!in_array($u, $urls, true)) $urls[] = $u;
            }
            if (count($urls) > (int)$t['max']) {
                throw new ValidateException($t['label'] . '最多上传 ' . (int)$t['max'] . ' 张');
            }
            if ($urls) {
                $out[$key] = $urls;
                $total += count($urls);
            }
        }
        if ($total > self::MAX_TOTAL) {
            throw new ValidateException('资质图片最多 ' . self::MAX_TOTAL . ' 张');
        }
        return $out;
    }

    /**
     * 必填校验
     * $relaxed=true：仅校验营业执照、身份证正反面，其余资质允许后补；用于提交入驻申请
     * $relaxed=false：保留完整必填校验；用于审核等严格场景
     */
    public function validateRequired(array $quals, string $merType = '', bool $relaxed = false): void
    {
        // 2026-12-10：仅营业执照 + 法人身份证正反面必填；食品/冷链/授权/检测/SC 均改为可后补
        $keys = ['license', 'id_front', 'id_back'];
        foreach ($keys as $key) {
            if (empty($quals[$key])) {
                throw new ValidateException('请上传' . $this->types()[$key]['label']);
            }
        }
    }

    /** 展平所有资质 URL */
    public function flatten(array $quals): array
    {
        $out = [];
        foreach ($quals as $list) {
            foreach ((array)$list as $u) {
                if (is_string($u) && $u !== '' && !in_array($u, $out, true)) $out[] = $u;
            }
        }
        return $out;
    }

    /** 资质完整度 0-100，用于评分 */
    public function score(array $quals): int
    {
        $score = 0;
        if (!empty($quals['license'])) $score += 25;
        if (!empty($quals['id_front'])) $score += 15;
        if (!empty($quals['id_back'])) $score += 15;
        if (!empty($quals['food_license']) || !empty($quals['food_filing']) || !empty($quals['sc_license'])) $score += 15;
        if (!empty($quals['cold_chain_proof'])) $score += 10;
        if (!empty($quals['brand_auth'])) $score += 10;
        if (!empty($quals['test_report'])) $score += 10;
        return min(100, $score);
    }

    /** 必填缺项列表，供规则引擎返回结构化问题；$relaxed=true 时仅返回营业执照和身份证 */
    public function missingRequired(array $quals, string $merType = '', bool $relaxed = false): array
    {
        $missing = [];
        // 2026-12-10：仅营业执照 + 身份证正反面必填
        foreach (['license', 'id_front', 'id_back'] as $key) {
            if (empty($quals[$key])) {
                $missing[] = ['field' => 'qualifications.' . $key, 'code' => 'required', 'message' => '请上传' . $this->types()[$key]['label'], 'severity' => 'high'];
            }
        }
        return $missing;
    }

    /** 可后补资质缺项，提交时作为提醒，不阻断 */
    public function missingDeferred(array $quals, string $merType = ''): array
    {
        $missing = [];
        if (empty($quals['food_license']) && empty($quals['food_filing']) && empty($quals['sc_license'])) {
            $missing[] = ['field' => 'qualifications.food', 'code' => 'deferred', 'message' => '食品经营许可证/备案/SC 未上传，初审前补充', 'severity' => 'high'];
        }
        if ($merType === '品牌方/工厂' && empty($quals['sc_license'])) {
            $missing[] = ['field' => 'qualifications.sc_license', 'code' => 'deferred', 'message' => '品牌方/工厂 SC 生产许可证未上传，初审前补充', 'severity' => 'high'];
        }
        foreach ([
            'cold_chain_proof' => '工厂/冷库/冷链证明',
            'brand_auth' => '商标授权书/品牌授权',
            'test_report' => '商品检测报告',
        ] as $key => $label) {
            if (empty($quals[$key])) {
                $missing[] = ['field' => 'qualifications.' . $key, 'code' => 'deferred', 'message' => $label . '未上传，上架前补充', 'severity' => 'medium'];
            }
        }
        return $missing;
    }
}
