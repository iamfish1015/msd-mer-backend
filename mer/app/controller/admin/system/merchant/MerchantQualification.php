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

namespace app\controller\admin\system\merchant;

use app\common\repositories\system\merchant\MerchantQualificationRepository;
use app\validate\admin\MerchantQualificationValidate;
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
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['keyword', 'status', 'category_id']);
        return app('json')->success($this->repository->getList($where, $page, $limit));
    }

    public function create(MerchantQualificationValidate $validate)
    {
        $data = $this->checkParams($validate);
        $data['create_admin_id'] = $this->request->adminId();
        $data['update_admin_id'] = $data['create_admin_id'];
        $this->repository->create($data);
        return app('json')->success('添加成功');
    }

    public function update($id, MerchantQualificationValidate $validate)
    {
        if (!$this->repository->exists($id)) return app('json')->fail('数据不存在');
        $data = $this->checkParams($validate);
        $data['update_admin_id'] = $this->request->adminId();
        $this->repository->update($id, $data);
        return app('json')->success('编辑成功');
    }

    public function detail($id)
    {
        $data = $this->repository->get($id);
        if (!$data) return app('json')->fail('数据不存在');
        $data = $data->toArray();
        $data['example_images'] = $this->decodeArray($data['example_images']);
        $data['category_ids'] = array_map('intval', $this->decodeArray($data['category_ids']));
        return app('json')->success($data);
    }

    public function delete($id)
    {
        if (!$this->repository->exists($id)) return app('json')->fail('数据不存在');
        $this->repository->delete($id);
        return app('json')->success('删除成功');
    }

    public function switchStatus($id)
    {
        if (!$this->repository->exists($id)) return app('json')->fail('数据不存在');
        $status = $this->request->param('status', 0) == 1 ? 1 : 0;
        $this->repository->update($id, ['status' => $status, 'update_admin_id' => $this->request->adminId()]);
        return app('json')->success('修改成功');
    }

    private function checkParams(MerchantQualificationValidate $validate): array
    {
        $data = $this->request->params([
            'qualification_name',
            ['example_images', []],
            ['category_ids', []],
            ['status', 1],
            ['sort', 0]
        ]);
        $validate->check($data);
        $data['category_ids'] = $this->repository->normalizeCategoryIds($data['category_ids']);
        $data['example_images'] = array_values(array_filter(array_map('strval', $data['example_images'])));
        $data['example_images'] = json_encode($data['example_images'], JSON_UNESCAPED_UNICODE);
        $data['category_ids'] = json_encode($data['category_ids'], JSON_UNESCAPED_UNICODE);
        return $data;
    }

    private function decodeArray($value): array
    {
        if (is_array($value)) return $value;
        if (!$value) return [];
        $data = json_decode($value, true);
        return is_array($data) ? $data : [];
    }
}
