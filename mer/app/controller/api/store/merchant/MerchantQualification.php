<?php

// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------

namespace app\controller\api\store\merchant;

use app\common\repositories\system\merchant\MerchantQualificationRepository;
use crmeb\basic\BaseController;
use think\App;

class MerchantQualification extends BaseController
{
    protected $repository;

    public function __construct(App $app, MerchantQualificationRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        $categoryIds = $this->request->param('category_ids', []);
        if (is_string($categoryIds)) {
            $categoryIds = $categoryIds === '' ? [] : explode(',', $categoryIds);
        }
        $categoryIds = array_values(array_unique(array_filter(array_map('intval', (array)$categoryIds))));
        $filterCategory = (int)$this->request->param('filter_category', 0) === 1;

        $merchantCategoryId = (int)$this->request->param('merchant_category_id', 0);
        if ($filterCategory && $merchantCategoryId > 0) {
            $categoryIds = $this->repository->getApplicableCategoryIds($merchantCategoryId, $categoryIds);
        }

        return app('json')->success($this->repository->getApplyList($categoryIds, $filterCategory));
    }
}
