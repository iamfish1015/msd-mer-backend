<?php
// +----------------------------------------------------------------------
// | 每食达：A6/M3 分佣报表与结算（D-628）
// | 前缀：/sys/meishida/report/commission、/sys/meishida/settlement
// +----------------------------------------------------------------------
use app\common\middleware\AdminAuthMiddleware;
use app\common\middleware\AdminTokenMiddleware;
use think\facade\Route;

Route::group(function () {
    Route::group('meishida/report/commission', function () {
        Route::get('summary', '/reportSummary')->option(['_alias' => '分佣报表汇总', '_auth' => true, '_form' => 'meishida/report/commission/summary']);
        Route::get('breakdown', '/reportBreakdown')->option(['_alias' => '分佣报表明细', '_auth' => true, '_form' => 'meishida/report/commission/breakdown']);
    })->prefix('admin.meishida.Settlement');
    Route::group('meishida/settlement', function () {
        Route::get('batches', '/batchLst')->option(['_alias' => '周结批次', '_auth' => true, '_form' => 'meishida/settlement/batches']);
        Route::post('run', '/batchRun')->option(['_alias' => '执行周结', '_auth' => true, '_form' => 'meishida/settlement/run']);
        Route::get('withdraw/lst', '/withdrawLst')->option(['_alias' => '提现列表', '_auth' => true, '_form' => 'meishida/settlement/withdraw/lst']);
        Route::post('withdraw/audit', '/withdrawAudit')->option(['_alias' => '提现审核', '_auth' => true, '_form' => 'meishida/settlement/withdraw/audit']);
        Route::post('withdraw/pay', '/withdrawPay')->option(['_alias' => '提现打款登记', '_auth' => true, '_form' => 'meishida/settlement/withdraw/pay']);
        Route::post('withdraw/wechat-pay', '/withdrawWechatPay')->option(['_alias' => '微信零钱打款', '_auth' => true, '_form' => 'meishida/settlement/withdraw/wechat-pay']);
        Route::get('tax', '/taxRows')->option(['_alias' => '财税明细', '_auth' => true, '_form' => 'meishida/settlement/tax']);
    })->prefix('admin.meishida.Settlement');
})->middleware(AdminTokenMiddleware::class, true)
    ->middleware(AdminAuthMiddleware::class);
