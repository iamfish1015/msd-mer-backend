<?php
// +----------------------------------------------------------------------
// | 每食达二开：D-566 平台业务员（小程序买家 token）
// | 路由：/api/meishida/platform-staff/*
// | 权限：申请/我的/推广码 登录即可（推广码仅审核通过后可建）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaInviteRepository;
use app\common\repositories\meishida\PlatformStaffRepository;
use crmeb\basic\BaseController;
use think\App;

class PlatformStaffController extends BaseController
{
    protected $repository;
    protected $invite;

    public function __construct(App $app, PlatformStaffRepository $repository, MeishidaInviteRepository $invite)
    {
        parent::__construct($app);
        $this->repository = $repository;
        $this->invite = $invite;
    }

    /** 我的平台业务员状态 */
    public function my()
    {
        return app('json')->success($this->repository->my((int)$this->request->uid()));
    }

    /** 申请成为平台业务员 */
    public function apply()
    {
        $data = $this->request->params(['phone', 'real_name', 'apply_remark']);
        return app('json')->success('申请已提交，等待平台审核', $this->repository->apply((int)$this->request->uid(), $data));
    }

    /** 我的推广码列表 */
    public function codes()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status', 'keyword']);
        $where['staff_uid'] = (int)$this->request->uid();
        $where['create_type'] = 'platform';
        return app('json')->success($this->invite->listCodes($where, $page, $limit));
    }

    /** 生成推广码 */
    public function code()
    {
        $data = $this->request->params(['code', 'max_uses', 'start_time', 'end_time']);
        $ret = $this->invite->createPlatformCode((int)$this->request->uid(), $data);
        return app('json')->success('推广码已创建', $ret);
    }

    /** 推广码小程序码图（D-568，仅码归属人可取） */
    public function codeImage()
    {
        $codeId = (int)$this->request->param('code_id', 0);
        if ($codeId <= 0) throw new \think\exception\ValidateException('请选择推广码');
        return app('json')->success($this->invite->codeImage($codeId, (int)$this->request->uid(), ['platform']));
    }

    /** 停用/启用自己的推广码 */
    public function toggle()
    {
        $codeId = (int)$this->request->param('code_id', 0);
        $status = (int)$this->request->param('status', 0);
        $this->invite->togglePlatformCode($codeId, $status, (int)$this->request->uid());
        return app('json')->success('操作成功');
    }
}
