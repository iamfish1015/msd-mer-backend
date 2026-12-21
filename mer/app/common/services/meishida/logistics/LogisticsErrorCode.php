<?php
// +----------------------------------------------------------------------
// | 每食达 B3：物流履约错误码常量（P0）
// | OWNER: b3-be-core
// | 约定：HTTP 恒 200；响应体 = {status, err_code, message, data}
// |       body.status 为业务状态（400/403/404/409/422/501/503），由 statusOf() 统一映射；
// |       err_code 为下列常量字符串，前端按 err_code 做文案映射。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

class LogisticsErrorCode
{
    // 通用
    const OK = 'OK';
    const BAD_REQUEST = 'BAD_REQUEST';
    const NOT_IMPLEMENTED = 'NOT_IMPLEMENTED';
    const NOT_FOUND = 'NOT_FOUND';
    const ROLE_DENIED = 'ROLE_DENIED';
    const SERVICE_UNAVAILABLE = 'SERVICE_UNAVAILABLE';
    const LOGISTICS_DISABLED = 'LOGISTICS_DISABLED';

    // 履约操作员（X-Operator-No / X-Operator-Pin）
    const OPERATOR_REQUIRED = 'OPERATOR_REQUIRED';
    const OPERATOR_PIN_INVALID = 'OPERATOR_PIN_INVALID';
    const OPERATOR_DISABLED = 'OPERATOR_DISABLED';

    // 二维码
    const QR_INVALID = 'QR_INVALID';
    const QR_SIGN_INVALID = 'QR_SIGN_INVALID';
    const LOGISTICS_QR_EXPIRED = 'LOGISTICS_QR_EXPIRED';
    const LOGISTICS_QR_REPLACED = 'LOGISTICS_QR_REPLACED';
    const QR_SECRET_MISSING = 'QR_SECRET_MISSING';

    // 订单 / 打单
    const ORDER_NOT_FOUND = 'ORDER_NOT_FOUND';
    const ORDER_NOT_PAID = 'ORDER_NOT_PAID';
    const ORDER_NOT_CITY = 'ORDER_NOT_CITY';
    const PRINT_NO_PERMISSION = 'PRINT_NO_PERMISSION';
    const PRINT_CUTOFF_NOT_REACHED = 'PRINT_CUTOFF_NOT_REACHED';
    const PRINT_DUPLICATE = 'PRINT_DUPLICATE';
    const PRINT_REPRINT_LIMIT = 'PRINT_REPRINT_LIMIT';
    const PRINT_REPRINT_REASON_REQUIRED = 'PRINT_REPRINT_REASON_REQUIRED';
    const PRINT_NOT_READY = 'PRINT_NOT_READY';
    const PRINT_NO_CITY_ORDER = 'ORDER_NOT_CITY';

    // 节点 / 批次 / 收货 / 分拣 / 交接
    const NODE_OUT_OF_ORDER = 'NODE_OUT_OF_ORDER';
    const BATCH_NOT_FOUND = 'BATCH_NOT_FOUND';
    const BATCH_DUPLICATE = 'BATCH_DUPLICATE';
    const BATCH_ZONE_MISMATCH = 'BATCH_ZONE_MISMATCH';
    const BATCH_NOT_READY = 'BATCH_NOT_READY';
    const BATCH_LOCKED = 'BATCH_LOCKED';
    const STATION_REQUIRED = 'STATION_REQUIRED';
    const LOGISTICS_REVIEWER_REQUIRED = 'LOGISTICS_REVIEWER_REQUIRED';
    const LOGISTICS_TEMP_REQUIRED = 'LOGISTICS_TEMP_REQUIRED';
    const LOGISTICS_TEMP_ABNORMAL = 'LOGISTICS_TEMP_ABNORMAL';
    const PIECES_NOT_COMPLETE = 'PIECES_NOT_COMPLETE';
    const HANDOVER_TEMP_REQUIRED = 'HANDOVER_TEMP_REQUIRED';
    const HANDOVER_COUNT_MISMATCH = 'HANDOVER_COUNT_MISMATCH';
    const TAG_NOT_FOUND = 'TAG_NOT_FOUND';

    // 导出 / 送达 / 签收 / 回单 / 异常
    const EXPORT_BATCH_NOT_READY = 'EXPORT_BATCH_NOT_READY';
    const EXPORT_DATA_MISMATCH = 'EXPORT_DATA_MISMATCH';
    const DELIVER_PHOTO_REQUIRED = 'DELIVER_PHOTO_REQUIRED';
    const DELIVER_LOCATION_REQUIRED = 'DELIVER_LOCATION_REQUIRED';
    const SIGN_NOT_OWNER = 'SIGN_NOT_OWNER';
    const SIGN_EXCEPTION_EVIDENCE_REQUIRED = 'SIGN_EXCEPTION_EVIDENCE_REQUIRED';
    const RECEIPT_REQUIRED = 'RECEIPT_REQUIRED';
    const EXCEPTION_NOT_FOUND = 'EXCEPTION_NOT_FOUND';
    const EXCEPTION_DUPLICATE = 'EXCEPTION_DUPLICATE';
    const EXCEPTION_FINALIZED = 'EXCEPTION_FINALIZED';

    /** @var array<string,int> err_code => body.status（HTTP 恒 200） */
    const STATUS_MAP = [
        self::BAD_REQUEST => 400,
        self::QR_INVALID => 400,
        self::NOT_IMPLEMENTED => 501,
        self::NOT_FOUND => 404,
        self::ROLE_DENIED => 403,
        self::SERVICE_UNAVAILABLE => 503,
        self::LOGISTICS_DISABLED => 403,
        self::OPERATOR_REQUIRED => 403,
        self::OPERATOR_PIN_INVALID => 403,
        self::OPERATOR_DISABLED => 403,
        self::QR_SIGN_INVALID => 422,
        self::LOGISTICS_QR_EXPIRED => 422,
        self::LOGISTICS_QR_REPLACED => 422,
        self::QR_SECRET_MISSING => 503,
        self::ORDER_NOT_FOUND => 404,
        self::ORDER_NOT_PAID => 422,
        self::ORDER_NOT_CITY => 422,
        self::PRINT_NO_PERMISSION => 403,
        self::PRINT_CUTOFF_NOT_REACHED => 422,
        self::PRINT_DUPLICATE => 409,
        self::PRINT_REPRINT_LIMIT => 422,
        self::PRINT_REPRINT_REASON_REQUIRED => 422,
        self::PRINT_NOT_READY => 409,
        self::NODE_OUT_OF_ORDER => 409,
        self::BATCH_NOT_FOUND => 404,
        self::BATCH_DUPLICATE => 409,
        self::BATCH_ZONE_MISMATCH => 422,
        self::BATCH_NOT_READY => 409,
        self::BATCH_LOCKED => 409,
        self::STATION_REQUIRED => 422,
        self::LOGISTICS_REVIEWER_REQUIRED => 422,
        self::LOGISTICS_TEMP_REQUIRED => 422,
        self::LOGISTICS_TEMP_ABNORMAL => 422,
        self::PIECES_NOT_COMPLETE => 422,
        self::HANDOVER_TEMP_REQUIRED => 422,
        self::HANDOVER_COUNT_MISMATCH => 422,
        self::TAG_NOT_FOUND => 404,
        self::EXPORT_BATCH_NOT_READY => 409,
        self::EXPORT_DATA_MISMATCH => 422,
        self::DELIVER_PHOTO_REQUIRED => 422,
        self::DELIVER_LOCATION_REQUIRED => 422,
        self::SIGN_NOT_OWNER => 403,
        self::SIGN_EXCEPTION_EVIDENCE_REQUIRED => 422,
        self::RECEIPT_REQUIRED => 422,
        self::EXCEPTION_NOT_FOUND => 404,
        self::EXCEPTION_DUPLICATE => 409,
        self::EXCEPTION_FINALIZED => 409,
    ];

    /** @var array<string,string> err_code => 默认中文文案 */
    const MESSAGE_MAP = [
        self::BAD_REQUEST => '请求参数错误',
        self::NOT_IMPLEMENTED => '接口骨架，待实现',
        self::NOT_FOUND => '接口不存在',
        self::ROLE_DENIED => '无权限执行该操作',
        self::SERVICE_UNAVAILABLE => '服务暂时不可用，请稍后重试',
        self::LOGISTICS_DISABLED => '同城配送履约功能暂未开放',
        self::OPERATOR_REQUIRED => '缺少操作员身份（X-Operator-No / X-Operator-Pin）',
        self::OPERATOR_PIN_INVALID => '操作员 PIN 错误',
        self::OPERATOR_DISABLED => '操作员已停用，请联系管理员',
        self::QR_INVALID => '二维码格式不正确',
        self::QR_SIGN_INVALID => '二维码签名校验失败',
        self::LOGISTICS_QR_EXPIRED => '二维码已过期',
        self::LOGISTICS_QR_REPLACED => '二维码已失效（标签已补打/作废），请使用最新标签',
        self::QR_SECRET_MISSING => '二维码签名密钥未配置',
        self::ORDER_NOT_FOUND => '订单不存在',
        self::ORDER_NOT_PAID => '订单未支付或已退款',
        self::ORDER_NOT_CITY => '非同城配送订单',
        self::PRINT_NO_PERMISSION => '无打单权限',
        self::PRINT_CUTOFF_NOT_REACHED => '未到截单时间，暂不可打单',
        self::PRINT_DUPLICATE => '该订单已打单，如需重打请走补打',
        self::PRINT_REPRINT_LIMIT => '补打次数已达上限',
        self::PRINT_REPRINT_REASON_REQUIRED => '补打必须填写原因',
        self::PRINT_NOT_READY => '订单当前状态不可打单',
        self::NODE_OUT_OF_ORDER => '节点顺序不合法',
        self::BATCH_NOT_FOUND => '批次不存在',
        self::BATCH_DUPLICATE => '批次已存在（同日期/档位/站区/温区）',
        self::BATCH_ZONE_MISMATCH => '温区与批次不一致',
        self::BATCH_NOT_READY => '批次未集货完成，暂不可操作',
        self::BATCH_LOCKED => '批次已锁定',
        self::STATION_REQUIRED => '站区必填',
        self::LOGISTICS_REVIEWER_REQUIRED => '分拣复核人必填',
        self::LOGISTICS_TEMP_REQUIRED => '测温必填',
        self::LOGISTICS_TEMP_ABNORMAL => '温控超标，不予接收',
        self::PIECES_NOT_COMPLETE => '件数不符',
        self::HANDOVER_TEMP_REQUIRED => '交接测温必填',
        self::HANDOVER_COUNT_MISMATCH => '交接件数不符',
        self::TAG_NOT_FOUND => '标签未登记（订单尚未打单）',
        self::EXPORT_BATCH_NOT_READY => '批次未就绪，不可导出',
        self::EXPORT_DATA_MISMATCH => '导出数据不一致',
        self::DELIVER_PHOTO_REQUIRED => '送达照片必填',
        self::DELIVER_LOCATION_REQUIRED => '送达定位必填',
        self::SIGN_NOT_OWNER => '只能签收本人订单',
        self::SIGN_EXCEPTION_EVIDENCE_REQUIRED => '异常签收必须提供证据',
        self::RECEIPT_REQUIRED => '回单照片/运单号必填',
        self::EXCEPTION_NOT_FOUND => '异常单不存在',
        self::EXCEPTION_DUPLICATE => '同订单同类型异常未结案，请勿重复登记',
        self::EXCEPTION_FINALIZED => '异常单已终态，不可重复处置',
    ];

    public static function statusOf(string $code): int
    {
        return self::STATUS_MAP[$code] ?? 400;
    }

    public static function messageOf(string $code): string
    {
        return self::MESSAGE_MAP[$code] ?? '操作失败';
    }

    public static function all(): array
    {
        return self::STATUS_MAP;
    }
}
