<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 平台后台「配送员 / 仓管」管理路由（平台统一建与管）
// | 状态：**骨架，未部署**（部署窗口见 07-不部署说明.md）
// | 前缀：/sys/meishida/ops-staff/*
// | 鉴权：AdminTokenMiddleware（登录态）+ AdminAuthMiddleware（菜单节点 _form）
// |       + 代码层权限码（courier.view/manage/approve，warehouse.view/manage）
// | 挂载：ThinkPHP 自动加载 route/admin/*.php（见 route/admin.php 的 scandir 循环），无需改 admin.php
// | 接口（11 条，契约见 02-后端接口契约.md §一）：
// |   GET  lst        列表（按 staff_type 走 courier.view / warehouse.view）
// |   GET  detail     详情
// |   POST create     新增（平台建：own / partner；商户自建只能走商户申请+审批）
// |   POST update     编辑（不允许改 owner_type / mer_id / 审批字段）
// |   POST status     启用 / 停用
// |   POST audit      审批（通过 / 驳回，仅 merchant_self 的 pending 单）
// |   POST bind-wechat  绑定微信 uid
// |   POST shift      排班（班次 / 在岗）
// |   POST dispatch   派单（批次 → 配送员）
// |   GET  on-duty    在岗视图（班次 + 在途 + 今日送达）
// |   GET  options    下拉选项（仓 / 班次 / 合作方 / 可派单配送员）
// +----------------------------------------------------------------------

use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/ops-staff', function () {

        // ---- 查询（配送员 / 仓管共用一个列表，靠 staff_type 切页签）--------
        Route::get('lst', '/lst')->option([
            '_alias' => '配送员/仓管列表',
            '_form' => 'meishida/ops-staff/lst',
        ]);
        Route::get('detail', '/detail')->option([
            '_alias' => '配送员/仓管详情',
            '_form' => 'meishida/ops-staff/detail',
        ]);
        Route::get('options', '/options')->option([
            '_alias' => '配送员/仓管下拉选项',
            '_form' => 'meishida/ops-staff/options',
        ]);

        // ---- 写（增 / 改 / 启停 / 绑微信）----------------------------------
        Route::post('create', '/create')->option([
            '_alias' => '新增配送员/仓管',
            '_form' => 'meishida/ops-staff/create',
        ]);
        Route::post('update', '/update')->option([
            '_alias' => '编辑配送员/仓管',
            '_form' => 'meishida/ops-staff/update',
        ]);
        Route::post('status', '/status')->option([
            '_alias' => '启用/停用配送员/仓管',
            '_form' => 'meishida/ops-staff/status',
        ]);
        Route::post('bind-wechat', '/bindWechat')->option([
            '_alias' => '绑定微信（骑手/仓管端登录）',
            '_form' => 'meishida/ops-staff/bind-wechat',
        ]);

        // ---- 审批（商户自建配送员）-----------------------------------------
        Route::post('audit', '/audit')->option([
            '_alias' => '审批商户自建配送员',
            '_form' => 'meishida/ops-staff/audit',
        ]);

        // ---- 排班 / 派单 / 在岗 --------------------------------------------
        Route::post('shift', '/shift')->option([
            '_alias' => '排班（班次/在岗）',
            '_form' => 'meishida/ops-staff/shift',
        ]);
        Route::post('dispatch', '/dispatch')->option([
            '_alias' => '派单（批次→配送员）',
            '_form' => 'meishida/ops-staff/dispatch',
        ]);
        Route::get('on-duty', '/onDuty')->option([
            '_alias' => '查看在岗',
            '_form' => 'meishida/ops-staff/on-duty',
        ]);

    })->prefix('admin.meishida.OpsStaff');
    // 11 条接口共用同一个薄壳控制器（每个方法只做「取身份 → 判权 → 调 service → 统一响应」）；
    // 业务全部在 app/common/services/meishida/ops/*Service.php，控制器不写 SQL。
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
