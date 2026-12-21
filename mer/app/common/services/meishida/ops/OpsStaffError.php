<?php
// +----------------------------------------------------------------------
// | 每食达 V5.9 · 人员台账错误码（复用 B3 LogisticsResponse / LogisticsException 协议）
// | 状态：**未部署**
// | 约定：HTTP 恒 200；响应体 {status, err_code, message, data}；
// |       status 由 statusOf() 统一映射（400/403/404/409/422/503），err_code 前端做文案映射。
// | 说明：只定义「本批次新增」的错误码；通用码/权限码回落 LogisticsErrorCode，不复制。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\ops;

use app\common\services\meishida\logistics\LogisticsErrorCode;

class OpsStaffError
{
    // ---- 台账基础 ------------------------------------------------------
    const STAFF_NOT_FOUND          = 'OPS_STAFF_NOT_FOUND';          // 人员不存在 / 已删除
    const STAFF_DUPLICATED         = 'OPS_STAFF_DUPLICATED';         // 工号或手机重复
    const STAFF_DISABLED           = 'OPS_STAFF_DISABLED';           // 已停用
    const STAFF_NOT_APPROVED       = 'OPS_STAFF_NOT_APPROVED';       // 商户自建未审批通过
    const STAFF_TYPE_INVALID       = 'OPS_STAFF_TYPE_INVALID';       // staff_type 非法
    const STAFF_OWNER_INVALID      = 'OPS_STAFF_OWNER_INVALID';      // owner_type 非法 / 平台不可直接建 merchant_self
    const STAFF_MER_REQUIRED       = 'OPS_STAFF_MER_REQUIRED';       // 商户自建缺 mer_id
    const STAFF_MER_FORBIDDEN      = 'OPS_STAFF_MER_FORBIDDEN';      // 非商户自建带了 mer_id
    const STAFF_PARTNER_REQUIRED   = 'OPS_STAFF_PARTNER_REQUIRED';   // 合作方名称必填
    const STAFF_WAREHOUSE_REQUIRED = 'OPS_STAFF_WAREHOUSE_REQUIRED'; // 仓管必须带所属仓
    const STAFF_MOBILE_INVALID     = 'OPS_STAFF_MOBILE_INVALID';     // 手机号格式不对

    // ---- 审批 ----------------------------------------------------------
    const AUDIT_STATE_CONFLICT     = 'OPS_AUDIT_STATE_CONFLICT';     // 非 pending 不可再审
    const AUDIT_REMARK_REQUIRED    = 'OPS_AUDIT_REMARK_REQUIRED';    // 驳回必须写原因

    // ---- 微信绑定 ------------------------------------------------------
    const UID_INVALID              = 'OPS_UID_INVALID';              // uid 不合法
    const UID_ALREADY_BOUND        = 'OPS_UID_ALREADY_BOUND';        // 该 uid 已绑定其他人

    // ---- 排班 / 派单 ---------------------------------------------------
    const SHIFT_INVALID            = 'OPS_SHIFT_INVALID';            // 班次非法
    const OFF_DUTY                 = 'OPS_STAFF_OFF_DUTY';           // 休息中不可派单
    const HEALTH_CERT_EXPIRED      = 'OPS_HEALTH_CERT_EXPIRED';      // 健康证过期不可接单
    const LOAD_EXCEEDED            = 'OPS_LOAD_EXCEEDED';            // 超出额定载重
    const DISPATCH_BATCH_REQUIRED  = 'OPS_DISPATCH_BATCH_REQUIRED';  // 缺 batch_no
    const DISPATCH_CONFLICT        = 'OPS_DISPATCH_CONFLICT';        // 批次已派给其他人

    // ---- 商户侧 --------------------------------------------------------
    const CROSS_TENANT             = 'OPS_STAFF_CROSS_TENANT';       // 越权：不属于本商户 / 未派给本商户
    const APPLY_DISABLED           = 'OPS_APPLY_DISABLED';           // 平台未开「商户自建配送员」
    const APPLY_NOT_PENDING        = 'OPS_APPLY_NOT_PENDING';        // 只能撤销 pending
    const APPLY_LIMIT              = 'OPS_APPLY_LIMIT';              // 待审申请数超上限
    const SELF_DELIVERY_REQUIRED   = 'OPS_SELF_DELIVERY_REQUIRED';   // 非自配送商户不可申请
    const SCHEMA_NOT_READY         = 'OPS_SCHEMA_NOT_READY';         // DDL 未执行（优雅降级，不 500）

    /** @var array<string,int> err_code => body.status */
    const STATUS_MAP = [
        self::STAFF_NOT_FOUND          => 404,
        self::STAFF_DUPLICATED         => 409,
        self::STAFF_DISABLED           => 403,
        self::STAFF_NOT_APPROVED       => 403,
        self::STAFF_TYPE_INVALID       => 400,
        self::STAFF_OWNER_INVALID      => 403,
        self::STAFF_MER_REQUIRED       => 400,
        self::STAFF_MER_FORBIDDEN      => 400,
        self::STAFF_PARTNER_REQUIRED   => 422,
        self::STAFF_WAREHOUSE_REQUIRED => 422,
        self::STAFF_MOBILE_INVALID     => 400,
        self::AUDIT_STATE_CONFLICT     => 409,
        self::AUDIT_REMARK_REQUIRED    => 422,
        self::UID_INVALID              => 400,
        self::UID_ALREADY_BOUND        => 409,
        self::SHIFT_INVALID            => 400,
        self::OFF_DUTY                 => 422,
        self::HEALTH_CERT_EXPIRED      => 422,
        self::LOAD_EXCEEDED            => 422,
        self::DISPATCH_BATCH_REQUIRED  => 400,
        self::DISPATCH_CONFLICT        => 409,
        self::CROSS_TENANT             => 403,
        self::APPLY_DISABLED           => 403,
        self::APPLY_NOT_PENDING        => 409,
        self::APPLY_LIMIT              => 422,
        self::SELF_DELIVERY_REQUIRED   => 422,
        self::SCHEMA_NOT_READY         => 503,
    ];

    /** @var array<string,string> err_code => 默认中文文案（不含任何敏感信息） */
    const MESSAGE_MAP = [
        self::STAFF_NOT_FOUND          => '人员不存在或已删除',
        self::STAFF_DUPLICATED         => '工号或手机号已被占用',
        self::STAFF_DISABLED           => '该人员已停用，不可派单',
        self::STAFF_NOT_APPROVED       => '该人员尚未通过平台审批，暂不生效',
        self::STAFF_TYPE_INVALID       => '人员类型不正确（配送员/仓管）',
        self::STAFF_OWNER_INVALID      => '归属类型不正确：平台只能建「自有/合作方」，商户自建请走商户申请',
        self::STAFF_MER_REQUIRED       => '商户自建必须指定商户',
        self::STAFF_MER_FORBIDDEN      => '平台自有/合作方人员不得挂靠商户',
        self::STAFF_PARTNER_REQUIRED   => '合作方人员必须填写合作方名称',
        self::STAFF_WAREHOUSE_REQUIRED => '仓管必须指定所属仓',
        self::STAFF_MOBILE_INVALID     => '手机号格式不正确',
        self::AUDIT_STATE_CONFLICT     => '只有「待审批」状态才能审批',
        self::AUDIT_REMARK_REQUIRED    => '驳回必须填写原因',
        self::UID_INVALID              => '微信用户不合法（请让本人从小程序扫码授权）',
        self::UID_ALREADY_BOUND        => '该微信已绑定其他人员，请先解绑',
        self::SHIFT_INVALID            => '班次不正确（早班/午班/晚班）',
        self::OFF_DUTY                 => '该人员不在岗，请先排班到岗',
        self::HEALTH_CERT_EXPIRED      => '健康证已过期，不可接单',
        self::LOAD_EXCEEDED            => '超出该人员额定载重',
        self::DISPATCH_BATCH_REQUIRED  => '请先选择批次',
        self::DISPATCH_CONFLICT        => '该批次已派给其他配送员，请先改派',
        self::CROSS_TENANT             => '无权查看该人员（不属于本商户或未派给本商户订单）',
        self::APPLY_DISABLED           => '商户自建配送员功能暂未开放',
        self::APPLY_NOT_PENDING        => '只有「待审批」的申请可以撤销',
        self::APPLY_LIMIT              => '待审批的配送员申请过多，请等平台处理后再提交',
        self::SELF_DELIVERY_REQUIRED   => '只有自配送商户可以申请自建配送员',
        self::SCHEMA_NOT_READY         => '人员台账未初始化（DDL 未执行），请稍后再试',
    ];

    public static function statusOf(string $code): int
    {
        return self::STATUS_MAP[$code] ?? LogisticsErrorCode::statusOf($code);
    }

    public static function messageOf(string $code): string
    {
        return self::MESSAGE_MAP[$code] ?? LogisticsErrorCode::messageOf($code);
    }
}
