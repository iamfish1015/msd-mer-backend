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

namespace app\common\dao\system\merchant;

use app\common\dao\BaseDao;
use app\common\model\BaseModel;
use app\common\model\system\merchant\MerchantQualification;
use think\db\BaseQuery;

class MerchantQualificationDao extends BaseDao
{
    protected function getModel(): string
    {
        return MerchantQualification::class;
    }

    public function search(array $where = []): BaseQuery
    {
        $query = MerchantQualification::getDB()->order('sort DESC,qualification_id DESC');
        if (!empty($where['keyword'])) {
            $query->whereLike('qualification_name', '%' . $where['keyword'] . '%');
        }
        if (isset($where['status']) && $where['status'] !== '') {
            $query->where('status', (int)$where['status']);
        }
        if (isset($where['category_id']) && $where['category_id'] !== '') {
            $query->whereRaw("JSON_CONTAINS(category_ids, '" . (int)$where['category_id'] . "')");
        }
        return $query;
    }
}
