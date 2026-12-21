<?php

namespace app\common\validate;

use think\exception\ValidateException;

class EntryIdentity
{
    public static function checkBusinessLicense($images): void
    {
        if (!is_array($images)) {
            throw new ValidateException('请上传营业执照及行业相关资质证明图片');
        }
        foreach ($images as $image) {
            if (is_string($image) && trim($image) !== '') {
                return;
            }
        }
        throw new ValidateException('请上传营业执照及行业相关资质证明图片');
    }

    public static function check(array $extend, bool $allowPersonal): void
    {
        $types = $allowPersonal ? ['个人', '企业', '个体工商户'] : ['企业', '个体工商户'];
        if (!in_array($extend['主体类型'] ?? null, $types, true)) {
            throw new ValidateException('请选择有效的主体类型');
        }
        if (empty($extend['身份证人像面']) || !is_string($extend['身份证人像面'])) {
            throw new ValidateException('请上传身份证人像面');
        }
        if (empty($extend['身份证国徽面']) || !is_string($extend['身份证国徽面'])) {
            throw new ValidateException('请上传身份证国徽面');
        }
    }
}
