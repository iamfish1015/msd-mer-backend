<?php
// +----------------------------------------------------------------------
// | 每食达二开：订阅消息发送服务（D-472）
// | 流程：取配置 → 校验 status/template_id → 取小程序 openid →
// |       按字段映射填充 data → 调微信订阅消息 → errcode 判定 → 写日志
// | 边界：所有异常在内部吞掉，绝不阻断发货/审核/报价主流程。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\NotifyConfigRepository;
use app\common\services\meishida\notice\NotifyTakeoverPolicy;
use app\common\services\meishida\notice\OpenidResolver;
use app\common\services\meishida\notice\SubscribeValueFormatter;
use crmeb\services\wechat\MiniProgram;
use think\facade\Db;
use think\facade\Log;

class SubscribeNotifyService
{
    const KEY_ORDER_DELIVERY = 'order_delivery';
    const KEY_RFQ_QUOTE = 'rfq_quote';
    const KEY_AFTER_SALE_RESULT = 'after_sale_result';
    const KEY_MATCH_PUSH = 'match_push';

    /** 订阅消息关键词长度上限（微信规则，超出会整条失败） */
    const LENGTH_LIMIT = [
        'thing' => 20,
        'phrase' => 5,
        'character_string' => 32,
        'amount' => 10,
        'name' => 10,
        'number' => 32,
        'date' => 20,
        'time' => 20,
    ];

    protected $config;

    public function __construct(NotifyConfigRepository $config)
    {
        $this->config = $config;
    }

    /** 发货通知（买家） */
    public function orderDelivered(int $uid, int $orderId, array $ctx): void
    {
        $this->dispatch(self::KEY_ORDER_DELIVERY, $uid, (string)$orderId, $ctx);
    }

    /** 报价通知（RFQ 属主） */
    public function rfqQuote(int $uid, int $rfqId, array $ctx): void
    {
        $this->dispatch(self::KEY_RFQ_QUOTE, $uid, (string)$rfqId, $ctx);
    }

    /** 售后审核结果（买家） */
    public function afterSaleResult(int $uid, int $afterSaleId, array $ctx): void
    {
        $this->dispatch(self::KEY_AFTER_SALE_RESULT, $uid, (string)$afterSaleId, $ctx);
    }

    /** 撮合匹配推送（L-20：买家/供应方） */
    public function matchPush(int $uid, int $rfqId, array $ctx): void
    {
        $this->dispatch(self::KEY_MATCH_PUSH, $uid, (string)$rfqId, $ctx);
    }

    /**
     * 统一发送入口：无论停用/缺模板/缺 openid/失败均写日志后安静返回。
     *
     * 1.0.269 真打通：
     *   - $v2Event：调用点显式提示对应的 v2 事件（仅 merchant_audit 等共享模板需要；
     *     如 join.approved / join.returned / join.rejected）。为空时按 key 自动映射
     *     （order_pay→order.paid、order_delivery→order.shipped、after_sale_result→aftersale.*）。
     *   - v2 接管阶段（主开关=1 且 subscribe_send=1，或 takeover_early=1）旧链跳过并记
     *     skip_v2_takeover，避免与 v2 订阅适配器双发；主开关=0 时行为 100% 不变。
     *   - openid 统一走 OpenidResolver；缺失时记录结构化原因（不含 openid/手机号）。
     */
    public function dispatch(string $key, int $uid, string $bizId, array $ctx, string $v2Event = ''): void
    {
        try {
            // v2 接管闸门：旧链调用在接管阶段跳过（避免旧+新双发）；策略异常时保守回退旧链
            try {
                $take = (new NotifyTakeoverPolicy())->shouldSkipOld($key, $v2Event);
                if (!empty($take['skip'])) {
                    $this->config->log([
                        'notify_key' => $key, 'uid' => $uid, 'biz_id' => $bizId,
                        'result' => 'skip_v2_takeover',
                        'remark' => mb_substr(
                            'v2 已接管订阅（key=' . $key . ' matched=' . (string)($take['matched'] ?? '')
                            . ' events=' . implode(',', (array)($take['events'] ?? [])) . '）',
                            0, 255
                        ),
                    ]);
                    return;
                }
            } catch (\Throwable $e) {
                // 策略读取失败不阻断旧链（保守）
            }
            $cfg = $this->config->getByKey($key);
            if (!$cfg || (int)$cfg['status'] !== 1) {
                $this->config->log([
                    'notify_key' => $key, 'uid' => $uid, 'biz_id' => $bizId,
                    'result' => 'skip_disabled', 'remark' => $cfg ? '配置未启用' : '配置不存在',
                ]);
                return;
            }
            if (trim((string)$cfg['template_id']) === '') {
                $this->config->log([
                    'notify_key' => $key, 'uid' => $uid, 'biz_id' => $bizId,
                    'result' => 'skip_no_template', 'remark' => '未配置 template_id',
                ]);
                return;
            }
            $oid = (new OpenidResolver())->resolve($uid);
            if (empty($oid['ok'])) {
                $this->config->log([
                    'notify_key' => $key, 'uid' => $uid, 'biz_id' => $bizId,
                    'result' => 'skip_no_openid',
                    'remark' => mb_substr(
                        '用户无小程序 openid（' . OpenidResolver::reasonText((string)($oid['reason'] ?? ''))
                        . '；user_type=' . (string)($oid['user_type'] ?? '') . '）',
                        0, 255
                    ),
                ]);
                return;
            }
            $openid = (string)$oid['openid'];

            $data = $this->buildData($cfg['fields_json'], $ctx);
            if (!$data) {
                $this->config->log([
                    'notify_key' => $key, 'uid' => $uid, 'openid' => $openid, 'biz_id' => $bizId,
                    'result' => 'skip_no_data', 'remark' => '字段映射无匹配值',
                ]);
                return;
            }
            $page = str_replace('{biz_id}', $bizId, (string)$cfg['page']);

            $response = MiniProgram::sendSubscribeTemlate($openid, (string)$cfg['template_id'], $data, $page);
            $res = $response->toArray(false);
            $errcode = (int)($res['errcode'] ?? -1);
            $payload = json_encode(['page' => $page, 'data' => $data], JSON_UNESCAPED_UNICODE);

            if ($errcode === 0) {
                $this->config->log([
                    'notify_key' => $key, 'uid' => $uid, 'openid' => $openid, 'biz_id' => $bizId,
                    'payload_json' => $payload, 'result' => 'ok', 'remark' => '发送成功',
                ]);
                return;
            }
            $this->config->log([
                'notify_key' => $key, 'uid' => $uid, 'openid' => $openid, 'biz_id' => $bizId,
                'payload_json' => $payload, 'result' => 'fail_errcode',
                'remark' => mb_substr('errcode=' . $errcode . ' ' . (string)($res['errmsg'] ?? ''), 0, 255),
            ]);
        } catch (\Throwable $e) {
            // 订阅消息失败不能影响主业务
            try {
                $this->config->log([
                    'notify_key' => $key, 'uid' => $uid, 'biz_id' => $bizId,
                    'result' => 'fail_exception', 'remark' => mb_substr($e->getMessage(), 0, 255),
                ]);
            } catch (\Throwable $ignore) {
                Log::error('D-472 notify log failed: ' . $ignore->getMessage());
            }
        }
    }

    /** uid → 小程序 openid（不可用返回空串） */
    protected function openidOf(int $uid): string
    {
        return (new OpenidResolver())->openid($uid);
    }

    /**
     * 字段映射填充：fields_json 形如 {"thing1":"order.product_name"}
     * 值为上下文点路径；缺值跳过该关键词，全部缺值返回 []
     */
    protected function buildData(array $fields, array $ctx): array
    {
        $data = [];
        foreach ($fields as $slot => $path) {
            $value = $this->pick($ctx, (string)$path);
            if ($value === null || $value === '') continue;
            $data[(string)$slot] = $this->truncate((string)$slot, (string)$value);
        }
        return $data;
    }

    protected function pick(array $ctx, string $path)
    {
        $cur = $ctx;
        foreach (explode('.', $path) as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) return null;
            $cur = $cur[$seg];
        }
        return is_scalar($cur) ? $cur : null;
    }

    protected function truncate(string $slot, string $value): string
    {
        // 1.0.269：time/date/amount 按微信关键词格式规范化，避免 47003；长度上限同 LENGTH_LIMIT
        return SubscribeValueFormatter::normalize($slot, $value);
    }
}
