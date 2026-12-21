<?php

// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------

namespace app\common\model\system\merchant;

use app\common\model\BaseModel;
use app\common\model\circle\Circle;
use app\common\model\user\User;

class MerchantIntention extends BaseModel
{
    /**
     * @return string
     * @author xaboy
     * @day 2020-03-30
     */
    public static function tablePk(): string
    {
        return 'mer_intention_id';
    }

    /**
     * @return string
     * @author xaboy
     * @day 2020-03-30
     */
    public static function tableName(): string
    {
        return 'merchant_intention';
    }

    public function setImagesAttr($value)
    {
        return implode(',', $value);
    }

    public function getImagesAttr($value)
    {
        return $value ? explode(',', $value) : [];
    }

    public function setMerProductTypeAttr($value)
    {
        return is_array($value) ? json_encode($value) : $value;
    }

    public function getMerProductTypeAttr($value)
    {
        return $value ? json_decode($value, true) : [];
    }

    public function setPlatformCategoryAttr($value)
    {
        return is_array($value) ? json_encode($value) : $value;
    }

    public function getPlatformCategoryAttr($value)
    {
        return $value ? json_decode($value, true) : [];
    }

    public function setQualificationAttr($value)
    {
        return is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value;
    }

    public function getQualificationAttr($value)
    {
        return $value ? json_decode($value, true) : [];
    }

    public function setExtendAttr($value)
    {
        return is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value;
    }

    public function getExtendAttr($value)
    {
        return $value ? (json_decode($value, true) ?: []) : [];
    }

    public function merchantCategory()
    {
        return $this->hasOne(MerchantCategory::class, 'merchant_category_id', 'merchant_category_id')->bind(['category_name']);
    }

    public function merchantType()
    {
        return $this->hasOne(MerchantType::class, 'mer_type_id', 'mer_type_id')->bind(['type_name']);
    }

    public function user()
    {
        return $this->hasOne(User::class, 'uid', 'uid')->field('uid, nickname, phone, avatar');
    }

    public function circle()
    {
        return $this->hasMany(Circle::class, 'circle_id', 'circle_id')
            ->field('circle_id, name, circle_agent_id, commission_type, commission_rate, level, status')
            ->append(['merchant_count'], true);
    }
}
