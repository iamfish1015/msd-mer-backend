<?php
// +----------------------------------------------------------------------
// | 每食达 B3：二维码服务（三层码 · v1/v2 双版本 · HMAC 验签 · 有效期 · 与库一致性）
// | OWNER: b3-be-core
// | 规范来源：_tmp/b2-logistics/03-api-design.md §2
// | 格式：
// |   v1 order/tag : MSD1|order|<orderSn>|<ts>|<sig16>
// |   v1 batch     : MSD1|batch|<batchNo>|<ts>|<sig16>
// |   v2 order/tag : MSD1|order|<orderSn>|<logisticsNo>|<ts>|<sig16>|<chk6>
// |   v2 batch     : MSD1|batch|<batchNo>|<ts>|<sig16>|<chk6>          （batch 无 logisticsNo 段）
// | 签名：sig16 = substr(hex(HMAC_SHA256(secret[ver], canonical)), 0, 16)
// |       chk6  = zero_pad(hexdec(substr(hex(HMAC_SHA256(secret[ver], "CHK|"+canonical)),0,15)) % 1000000, 6)
// |       canonical(v1) = MSD1|type|bizId|ts
// |       canonical(v2) = MSD1|type|bizId|logisticsNo|ts（batch: MSD1|batch|bizId|ts）
// | 密钥：环境变量 MSD_QR_SECRET_V1（必填，≥32 字节随机串）；MSD_QR_SECRET_V2（可选，v2 码优先；
// |       缺失时 v2 回退 V1，支持双密钥轮换）。密钥不写日志/不落库/不返回前端。
// | 校验顺序（assert）：格式 → 签名 → 有效期 → 与库一致性（防补打后旧码/复制码）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\logistics;

use think\facade\Db;

class QrService
{
    const PREFIX = 'MSD1';
    const TYPE_ORDER = 'order';
    const TYPE_TAG = 'tag';
    const TYPE_BATCH = 'batch';
    const TYPES = [self::TYPE_ORDER, self::TYPE_TAG, self::TYPE_BATCH];

    /** @var LogisticsConfigService */
    protected $config;

    /** @var array<string,string> 仅测试可注入；生产从 env 读 */
    protected $secrets;

    public function __construct(?LogisticsConfigService $config = null, ?array $secrets = null)
    {
        $this->config = $config ?: app()->make(LogisticsConfigService::class);
        $this->secrets = $secrets ?: [];
    }

    // ------------------------------------------------------------------
    // 生成
    // ------------------------------------------------------------------

    /**
     * 生成二维码
     * @param string $type order/tag/batch
     * @param string $bizId orderSn（order）/ tagNo（tag）/ batchNo（batch）
     * @param string $logisticsNo 平台物流单号（order/tag 的 v2 必填；batch 忽略）
     * @param int|null $ts 时间戳（默认 now）
     * @param int|null $version 1|2（默认 2；batch v2 为 6 段）
     * @return array{qrContent:string,type:string,bizId:string,logisticsNo:string,ts:int,version:int,sig:string,chk6:string,canonical:string}
     */
    public function make(string $type, string $bizId, string $logisticsNo = '', ?int $ts = null, ?int $version = null): array
    {
        $type = strtolower(trim($type));
        $bizId = trim($bizId);
        $logisticsNo = trim($logisticsNo);
        if (!in_array($type, self::TYPES, true)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '二维码类型不合法：' . $type);
        }
        if ($bizId === '' || !preg_match('/^[A-Za-z0-9_\-\.]{1,40}$/', $bizId)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '二维码业务键不合法');
        }
        if ($type !== self::TYPE_BATCH && $logisticsNo !== '' && !preg_match('/^[A-Za-z0-9_\-\.]{1,32}$/', $logisticsNo)) {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, '物流单号不合法');
        }
        $version = in_array($version, [1, 2], true) ? (int)$version : 2;
        if ($type === self::TYPE_BATCH) $logisticsNo = '';
        if ($version === 2 && $type !== self::TYPE_BATCH && $logisticsNo === '') {
            throw new LogisticsException(LogisticsErrorCode::BAD_REQUEST, 'v2 码缺少 logisticsNo');
        }
        $ts = $ts ?: time();
        $canonical = $this->canonical($version, $type, $bizId, $logisticsNo, $ts);
        $secret = $this->secretFor($version);
        $sig = $this->sig16($secret, $canonical);
        $chk6 = $this->chk6($secret, $canonical);
        if ($version === 1) {
            $qrContent = self::PREFIX . '|' . $type . '|' . $bizId . '|' . $ts . '|' . $sig;
        } elseif ($type === self::TYPE_BATCH) {
            $qrContent = self::PREFIX . '|' . $type . '|' . $bizId . '|' . $ts . '|' . $sig . '|' . $chk6;
        } else {
            $qrContent = self::PREFIX . '|' . $type . '|' . $bizId . '|' . $logisticsNo . '|' . $ts . '|' . $sig . '|' . $chk6;
        }
        return [
            'qrContent' => $qrContent,
            'type' => $type,
            'bizId' => $bizId,
            'logisticsNo' => $logisticsNo,
            'ts' => $ts,
            'version' => $version,
            'sig' => $sig,
            'chk6' => $chk6,
            'canonical' => $canonical,
        ];
    }

    /** 批次码（一批一码）；$version 默认 2 */
    public function batchCode(string $batchNo, ?int $ts = null, ?int $version = null): array
    {
        return $this->make(self::TYPE_BATCH, $batchNo, '', $ts, $version);
    }

    /** 单据码（一单一码）；打单 / 签收码 signQr 复用 */
    public function orderCode(string $orderSn, string $logisticsNo, ?int $ts = null, ?int $version = null): array
    {
        return $this->make(self::TYPE_ORDER, $orderSn, $logisticsNo, $ts, $version);
    }

    /** 件码（整件箱码）：bizId = <orderSn>-<seq> */
    public function tagCode(string $tagNo, string $logisticsNo, ?int $ts = null, ?int $version = null): array
    {
        return $this->make(self::TYPE_TAG, $tagNo, $logisticsNo, $ts, $version);
    }

    // ------------------------------------------------------------------
    // 解析 / 验签 / 库一致性
    // ------------------------------------------------------------------

    /**
     * 仅格式解析（不验签）；格式非法抛 QR_INVALID(400)
     * @return array{raw:string,type:string,bizId:string,logisticsNo:string,ts:int,version:int,sig:string,chk6:string,segments:int,canonical:string}
     */
    public function parse(string $qrContent): array
    {
        $raw = trim($qrContent);
        if ($raw === '') {
            throw new LogisticsException(LogisticsErrorCode::QR_INVALID, '二维码内容为空');
        }
        $parts = explode('|', $raw);
        $n = count($parts);
        if ($parts[0] !== self::PREFIX) {
            throw new LogisticsException(LogisticsErrorCode::QR_INVALID, '二维码前缀不正确');
        }
        $type = strtolower((string)($parts[1] ?? ''));
        if (!in_array($type, self::TYPES, true)) {
            throw new LogisticsException(LogisticsErrorCode::QR_INVALID, '二维码类型不合法');
        }
        $version = 0;
        if ($n === 5) {
            $version = 1;
            [$bizId, $tsRaw, $sig] = [$parts[2], $parts[3], $parts[4]];
            $logisticsNo = '';
            $chk6 = '';
        } elseif ($n === 6 && $type === self::TYPE_BATCH) {
            $version = 2;
            [$bizId, $tsRaw, $sig, $chk6] = [$parts[2], $parts[3], $parts[4], $parts[5]];
            $logisticsNo = '';
        } elseif ($n === 7 && $type !== self::TYPE_BATCH) {
            $version = 2;
            [$bizId, $logisticsNo, $tsRaw, $sig, $chk6] = [$parts[2], $parts[3], $parts[4], $parts[5], $parts[6]];
        } else {
            throw new LogisticsException(LogisticsErrorCode::QR_INVALID, '二维码段数不合法');
        }
        $bizId = trim((string)$bizId);
        $logisticsNo = trim((string)$logisticsNo);
        $tsRaw = trim((string)$tsRaw);
        $sig = strtolower(trim((string)$sig));
        $chk6 = trim((string)$chk6);
        if ($bizId === '' || !preg_match('/^[A-Za-z0-9_\-\.]{1,40}$/', $bizId)) {
            throw new LogisticsException(LogisticsErrorCode::QR_INVALID, '二维码业务键不合法');
        }
        if ($tsRaw === '' || !ctype_digit($tsRaw) || strlen($tsRaw) > 12) {
            throw new LogisticsException(LogisticsErrorCode::QR_INVALID, '二维码时间戳不合法');
        }
        if (!preg_match('/^[0-9a-f]{16}$/', $sig)) {
            throw new LogisticsException(LogisticsErrorCode::QR_INVALID, '二维码签名格式不合法');
        }
        if ($version === 2 && $type !== self::TYPE_BATCH) {
            if ($logisticsNo === '' || !preg_match('/^[A-Za-z0-9_\-\.]{1,32}$/', $logisticsNo)) {
                throw new LogisticsException(LogisticsErrorCode::QR_INVALID, '二维码物流单号不合法');
            }
        }
        if ($version === 2 && !preg_match('/^\d{6}$/', $chk6)) {
            throw new LogisticsException(LogisticsErrorCode::QR_INVALID, '二维码校验位格式不合法');
        }
        $ts = (int)$tsRaw;
        return [
            'raw' => $raw,
            'type' => $type,
            'bizId' => $bizId,
            'logisticsNo' => $logisticsNo,
            'ts' => $ts,
            'version' => $version,
            'sig' => $sig,
            'chk6' => $chk6,
            'segments' => $n,
            'canonical' => $this->canonical($version, $type, $bizId, $logisticsNo, $ts),
        ];
    }

    /**
     * 校验：格式 → 签名 → 校验位 → 有效期
     * @param array $options ['now'=>int, 'expire_days'=>int, 'skew_days'=>int]
     * @return array 解析结果 + ['verified'=>true,'expireAt'=>int]
     */
    public function verify(string $qrContent, array $options = []): array
    {
        $info = $this->parse($qrContent);
        $secret = $this->secretFor($info['version']);
        $expectSig = $this->sig16($secret, $info['canonical']);
        if (!hash_equals($expectSig, $info['sig'])) {
            throw new LogisticsException(LogisticsErrorCode::QR_SIGN_INVALID, '二维码签名校验失败');
        }
        if ($info['version'] === 2) {
            $expectChk = $this->chk6($secret, $info['canonical']);
            if (!hash_equals($expectChk, $info['chk6'])) {
                throw new LogisticsException(LogisticsErrorCode::QR_SIGN_INVALID, '二维码校验位不匹配');
            }
        }
        $now = isset($options['now']) ? (int)$options['now'] : time();
        $expireDays = isset($options['expire_days']) ? (int)$options['expire_days'] : $this->config->qrExpireDays($info['type']);
        $skewDays = isset($options['skew_days']) ? (int)$options['skew_days'] : $this->config->qrClockSkewDays();
        $expireAt = $info['ts'] + $expireDays * 86400;
        if ($now > $expireAt || $info['ts'] > $now + $skewDays * 86400) {
            throw new LogisticsException(LogisticsErrorCode::LOGISTICS_QR_EXPIRED, '二维码已过期，请重新打单/生成');
        }
        $info['verified'] = true;
        $info['expireAt'] = $expireAt;
        return $info;
    }

    /**
     * 业务入口统一校验：verify + 与库一致性（防补打后旧码/复制码/未登记码）
     * @param string $expectedType 期望码类型（''=不限；'order' 同时接受 order/tag）
     * @param array $options ['now'=>int, 'expire_days'=>int, 'skew_days'=>int, 'check_db'=>bool]
     * @return array 解析结果 + ['tag'=>?array,'batch'=>?array,'orderSn'=>string,'tagNo'=>string]
     */
    public function assert(string $qrContent, string $expectedType = '', array $options = []): array
    {
        $info = $this->verify($qrContent, $options);
        if ($expectedType !== '') {
            $expectedType = strtolower($expectedType);
            $ok = $expectedType === $info['type']
                || ($expectedType === self::TYPE_ORDER && $info['type'] === self::TYPE_TAG);
            if (!$ok) {
                throw new LogisticsException(LogisticsErrorCode::QR_INVALID, '二维码类型与操作不匹配');
            }
        }
        $checkDb = $options['check_db'] ?? true;
        $info['tag'] = null;
        $info['batch'] = null;
        $info['orderSn'] = '';
        $info['tagNo'] = '';
        if (!$checkDb) return $info;

        if ($info['type'] === self::TYPE_ORDER || $info['type'] === self::TYPE_TAG) {
            $tag = Db::name('msd_logistics_tag')->where('tag_no', $info['bizId'])->find();
            if (!$tag) {
                throw new LogisticsException(LogisticsErrorCode::TAG_NOT_FOUND, '标签未登记（订单尚未打单）');
            }
            if ((string)$tag['status'] === 'void') {
                throw new LogisticsException(LogisticsErrorCode::LOGISTICS_QR_REPLACED, '标签已作废，请使用最新标签');
            }
            if ((string)$tag['qr_payload'] !== '' && (string)$tag['qr_payload'] !== $info['raw']) {
                throw new LogisticsException(LogisticsErrorCode::LOGISTICS_QR_REPLACED, '标签已补打，请使用最新标签');
            }
            if ($info['logisticsNo'] !== '' && (string)$tag['logistics_no'] !== '' && (string)$tag['logistics_no'] !== $info['logisticsNo']) {
                throw new LogisticsException(LogisticsErrorCode::LOGISTICS_QR_REPLACED, '二维码物流单号与标签不一致');
            }
            $info['tag'] = $tag;
            $info['orderSn'] = (string)$tag['order_sn'];
            $info['tagNo'] = (string)$tag['tag_no'];
            return $info;
        }

        // batch
        $batch = Db::name('msd_logistics_batch')->where('batch_no', $info['bizId'])->find();
        if (!$batch) {
            throw new LogisticsException(LogisticsErrorCode::BATCH_NOT_FOUND, '批次不存在');
        }
        if ((string)$batch['batch_qr_payload'] !== '' && (string)$batch['batch_qr_payload'] !== $info['raw']) {
            throw new LogisticsException(LogisticsErrorCode::LOGISTICS_QR_REPLACED, '批次码已更新，请使用最新批次码');
        }
        $info['batch'] = $batch;
        return $info;
    }

    // ------------------------------------------------------------------
    // 算法
    // ------------------------------------------------------------------

    public function canonical(int $version, string $type, string $bizId, string $logisticsNo, int $ts): string
    {
        $type = strtolower($type);
        if ($version === 1) {
            return self::PREFIX . '|' . $type . '|' . $bizId . '|' . $ts;
        }
        if ($type === self::TYPE_BATCH) {
            return self::PREFIX . '|' . $type . '|' . $bizId . '|' . $ts;
        }
        return self::PREFIX . '|' . $type . '|' . $bizId . '|' . $logisticsNo . '|' . $ts;
    }

    public function sig16(string $secret, string $canonical): string
    {
        return substr(hash_hmac('sha256', $canonical, $secret), 0, 16);
    }

    public function chk6(string $secret, string $canonical): string
    {
        $hash = hash_hmac('sha256', 'CHK|' . $canonical, $secret);
        // 取前 15 位 hex（60bit < PHP_INT_MAX）避免 16 位 hex 溢出为 float
        $num = hexdec(substr($hash, 0, 15)) % 1000000;
        return str_pad((string)$num, 6, '0', STR_PAD_LEFT);
    }

    // ------------------------------------------------------------------
    // 密钥（env）
    // ------------------------------------------------------------------

    /**
     * 取密钥：v1 → MSD_QR_SECRET_V1；v2 → MSD_QR_SECRET_V2（缺省回退 V1，支持双密钥轮换）
     * 注意：不打印/不记录密钥内容。
     */
    public function secretFor(int $version): string
    {
        $v1 = $this->secrets['v1'] ?? (string)env('MSD_QR_SECRET_V1', '');
        $v2 = $this->secrets['v2'] ?? (string)env('MSD_QR_SECRET_V2', '');
        $secret = $version === 2 ? ($v2 !== '' ? $v2 : $v1) : $v1;
        if ($secret === '') {
            throw new LogisticsException(LogisticsErrorCode::QR_SECRET_MISSING, '二维码签名密钥未配置（MSD_QR_SECRET_V1）');
        }
        return $secret;
    }

    /** 密钥版本是否已配置（用于健康检查/测试；不返回密钥） */
    public function secretsReady(): array
    {
        return [
            'v1' => (string)($this->secrets['v1'] ?? env('MSD_QR_SECRET_V1', '')) !== '',
            'v2' => (string)($this->secrets['v2'] ?? env('MSD_QR_SECRET_V2', '')) !== '',
        ];
    }
}
