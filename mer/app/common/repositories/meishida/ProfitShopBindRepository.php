<?php
// +----------------------------------------------------------------------
// | 每食达 分润 v2 · S3 店铺码绑定链路（买家 ↔ 商户，联盟归属锚点）
// | 口径（老板 2026-12-21）：
// |   1) 一商户一码：短码 8 位（去掉 0/O/1/I 的字母数字），落 eb_meishida_invite_code
// |      （create_type='shop', staff_uid=0, mer_id=商户），应用层保证一商户仅一个启用码；
// |   2) 扫码只落「待生效」意图（profit_shop_bind.status=0, cert_passed_at=NULL），
// |      **认证通过那一刻**才生效：cert_passed_at=bind_at=认证通过时间，expired_at=+N 个月；
// |   3) 一个买家同时只能绑定 1 个商户（uk_buyer）；已生效绑定的买家扫新码 → 409 ALREADY_BOUND；
// |      未生效（待认证）的扫码意图允许被新码覆盖（首绑优先只约束「已生效」绑定）；
// |   4) 有效期 split.bind_expire_months（默认 12 个月），到期引擎按散客单处理；
// |   5) 商户端不能自助解绑；平台强制解绑 = 申请（必填原因）+ 第二人复核 + 审计留痕。
// |   6) 推广码仅平台可定向发放 / 停用 / 重新生成（issueShopCode / stopShopCode）；商户端只读，
// |      不再自动建码、不可自助重新生成（商户端 regenerate 返回 403 SHOP_CODE_PLATFORM_ONLY）。
// | 表：eb_meishida_profit_shop_bind / eb_meishida_invite_code / eb_meishida_profit_shop_unbind_apply
// |      / eb_meishida_profit_alliance / eb_meishida_profit_alliance_mer
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\services\meishida\AuditCodes;
use app\common\services\v6write\V6WriteSupport;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class ProfitShopBindRepository
{
    const BIND = 'meishida_profit_shop_bind';
    const CODE = 'meishida_invite_code';
    const ALLIANCE = 'meishida_profit_alliance';
    const ALLIANCE_MER = 'meishida_profit_alliance_mer';
    const APPLY = 'meishida_profit_shop_unbind_apply';
    const CONFIG = 'meishida_commission_config';
    const USER = 'user';
    const MERCHANT = 'merchant';

    /** 短码字符集：去掉 0/O/1/I，8 位（与 G6 邀请码一致，人工可读可抄） */
    const CODE_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    const CODE_LEN = 8;
    const CODE_CREATE_TYPE = 'shop';

    const EXPIRE_CONFIG_KEY = 'split.bind_expire_months';
    const EXPIRE_DEFAULT_MONTHS = 12;
    const QR_PAGE = 'pages/meishida-buyer/shop-bind';

    /** 绑定状态（对外展示口径，落库仍是 status + cert_passed_at + expired_at） */
    const STATE_NONE = 0;      // 未绑定
    const STATE_PENDING = 1;    // 已扫码待认证生效
    const STATE_ACTIVE = 2;     // 已生效
    const STATE_EXPIRED = 3;    // 已过期（可重新扫码）
    const STATE_REVOKED = 4;    // 平台已解绑

    const STATE_TEXT = [
        self::STATE_NONE => '未绑定',
        self::STATE_PENDING => '待认证生效',
        self::STATE_ACTIVE => '已生效',
        self::STATE_EXPIRED => '已过期',
        self::STATE_REVOKED => '已解绑',
    ];

    // ================================================================
    // 一、商户店铺码（生成 / 查看 / 重新生成）
    // ================================================================

    /**
     * 取商户店铺码；没有则生成（幂等）。一商户只保留一个启用码。
     * 注：推广码改为平台定向发放后，商户端只读接口（merchantCodeInfo）不再调用本方法；保留方法本体兼容历史调用。
     */
    public function ensureShopCode(int $merId): array
    {
        $mer = $this->merchantRow($merId);
        // 商户行加锁，避免并发双击生成两个码
        Db::name(self::MERCHANT)->where('mer_id', $merId)->lock(true)->find();
        $row = Db::name(self::CODE)
            ->where('mer_id', $merId)->where('create_type', self::CODE_CREATE_TYPE)->where('status', 1)
            ->order('code_id desc')->find();
        if ($row) return $this->formatCode($row, $mer);

        $row = $this->insertShopCode($merId);
        $this->logAdminless($merId, 'shop_code_create', (int)$row['code_id'], '生成店铺码 ' . $row['code']);
        return $this->formatCode($row, $mer);
    }

    /**
     * 重新生成店铺码：旧码停用（历史绑定快照 shop_code 不变），生成新码。
     * 注：商户端自助重新生成已下线（403 SHOP_CODE_PLATFORM_ONLY）；平台侧请用 issueShopCode()（带平台审计）。
     */
    public function regenerateShopCode(int $merId, string $operatorType = 'merchant', int $operatorId = 0): array
    {
        $mer = $this->merchantRow($merId);
        Db::name(self::MERCHANT)->where('mer_id', $merId)->lock(true)->find();
        $now = date('Y-m-d H:i:s');
        $old = Db::name(self::CODE)->where('mer_id', $merId)
            ->where('create_type', self::CODE_CREATE_TYPE)->where('status', 1)->find();
        Db::transaction(function () use ($merId, $now) {
            Db::name(self::CODE)->where('mer_id', $merId)
                ->where('create_type', self::CODE_CREATE_TYPE)->where('status', 1)
                ->update(['status' => 0, 'update_time' => $now]);
            $this->insertShopCode($merId);
        });
        $new = Db::name(self::CODE)->where('mer_id', $merId)
            ->where('create_type', self::CODE_CREATE_TYPE)->where('status', 1)->order('code_id desc')->find();
        $this->logAdminless($merId, 'shop_code_regenerate', (int)$new['code_id'],
            '重新生成店铺码：旧 ' . ($old['code'] ?? '-') . ' → 新 ' . (string)$new['code'] . '（操作者 ' . $operatorType . '#' . $operatorId . '）');
        return $this->formatCode($new, $mer);
    }

    /**
     * 推广码发放（平台定向；仅平台可发码，操作者写入审计）
     * - 无启用码 → 新建 8 位短码（首次发放）
     * - 已有启用码 → 旧码停用 + 生成新码（重新生成；历史绑定快照 shop_code 不变）
     * 审计：op_code=profit.shop_code.issue（V6WriteSupport::audit，best-effort）
     */
    public function issueShopCode(int $merId, int $operatorUid): array
    {
        $mer = $this->merchantRow($merId);
        $now = date('Y-m-d H:i:s');
        $old = null;
        $new = null;
        Db::transaction(function () use ($merId, $now, &$old, &$new) {
            Db::name(self::MERCHANT)->where('mer_id', $merId)->lock(true)->find();
            $old = Db::name(self::CODE)->where('mer_id', $merId)
                ->where('create_type', self::CODE_CREATE_TYPE)->where('status', 1)
                ->order('code_id desc')->find() ?: null;
            if ($old) {
                Db::name(self::CODE)->where('mer_id', $merId)
                    ->where('create_type', self::CODE_CREATE_TYPE)->where('status', 1)
                    ->update(['status' => 0, 'update_time' => $now]);
            }
            $new = $this->insertShopCode($merId);
        });
        if (!$new) throw new ValidateException('推广码发放失败，请重试');

        $regen = $old !== null;
        $out = $this->formatCode($new, $mer);
        $out['status'] = 1;
        $out['status_text'] = '启用中';
        $out['issued'] = true;
        $out['regenerated'] = $regen;
        $out['old_code'] = $regen ? (string)$old['code'] : '';
        $out['operator_uid'] = $operatorUid;

        $text = ($regen ? '平台重新发放推广码：旧 ' . (string)$old['code'] . ' → 新 ' : '平台发放推广码 ')
            . (string)$new['code'] . '（操作者 platform_admin#' . $operatorUid . '）';
        $this->logAdminless($merId, $regen ? 'shop_code_regenerate' : 'shop_code_create', (int)$new['code_id'], $text);
        $this->writeShopCodeAudit('issue', $merId, $operatorUid,
            $regen ? $this->codeAuditSnapshot($old) : [],
            $this->codeAuditSnapshot($new),
            $text
        );
        return $out;
    }

    /**
     * 推广码停用（平台定向；仅平台可停码，操作者写入审计）
     * 把该商户所有启用中的店铺码置 status=0（一商户仅一个启用码）；无启用码 → ValidateException。
     * 审计：op_code=profit.shop_code.stop（V6WriteSupport::audit，best-effort）
     */
    public function stopShopCode(int $merId, int $operatorUid): array
    {
        if ($merId <= 0) throw new ValidateException('缺少商户ID');
        $mer = Db::name(self::MERCHANT)->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$mer) throw new ValidateException('商户不存在或已关闭');
        $now = date('Y-m-d H:i:s');
        $old = null;
        Db::transaction(function () use ($merId, $now, &$old) {
            Db::name(self::MERCHANT)->where('mer_id', $merId)->lock(true)->find();
            $old = Db::name(self::CODE)->where('mer_id', $merId)
                ->where('create_type', self::CODE_CREATE_TYPE)->where('status', 1)
                ->order('code_id desc')->find() ?: null;
            if (!$old) throw new ValidateException('该商户当前没有启用中的推广码');
            Db::name(self::CODE)->where('mer_id', $merId)
                ->where('create_type', self::CODE_CREATE_TYPE)->where('status', 1)
                ->update(['status' => 0, 'update_time' => $now]);
        });

        $before = $this->codeAuditSnapshot($old);
        $after = $before;
        $after['status'] = 0;
        $after['update_time'] = $now;
        $text = '平台停用推广码 ' . (string)$old['code'] . '（操作者 platform_admin#' . $operatorUid . '）';
        $this->logAdminless($merId, 'shop_code_stop', (int)$old['code_id'], $text);
        $this->writeShopCodeAudit('stop', $merId, $operatorUid, $before, $after, $text);
        return [
            'mer_id' => $merId,
            'mer_name' => (string)($mer['mer_name'] ?? ''),
            'mer_status' => (int)($mer['status'] ?? 0),
            'code' => '',
            'code_id' => (int)$old['code_id'],
            'stopped_code' => (string)$old['code'],
            'status' => 2,
            'status_text' => '已停用',
            'stopped' => true,
            'operator_uid' => $operatorUid,
        ];
    }

    /**
     * 平台「推广码发放」列表：全部非删除商户（不区分 status/mode），keyword 匹配商户名或 mer_id。
     * 每项：mer_id / mer_name / code / status / status_text / bound_count / pending_count + 码行信息
     *  - status: 1=启用中（有启用码），2=已停用（发过码但当前无启用码），0=未发放（从未发码）
     *  - bound_count: 已生效绑定数（status=1 且未过期）；pending_count: 已扫码待认证生效数
     */
    public function platformShopCodeList(string $keyword = ''): array
    {
        $keyword = trim($keyword);
        $query = Db::name(self::MERCHANT)->where('is_del', 0);
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('mer_name', '%' . $keyword . '%');
                if (ctype_digit($keyword)) {
                    $q->whereOr('mer_id', (int)$keyword);
                }
            });
        }
        $merchants = $query->field('mer_id,mer_name,status')->order('mer_id asc')->select()->toArray();
        if (!$merchants) {
            return ['count' => 0, 'list' => []];
        }
        $merIds = array_map(function ($m) { return (int)$m['mer_id']; }, $merchants);

        $codeRows = Db::name(self::CODE)
            ->where('create_type', self::CODE_CREATE_TYPE)
            ->whereIn('mer_id', $merIds)
            ->order('code_id desc')->select()->toArray();
        $activeByMer = [];
        $latestByMer = [];
        foreach ($codeRows as $row) {
            $mid = (int)$row['mer_id'];
            if (!isset($latestByMer[$mid])) $latestByMer[$mid] = $row;
            if ((int)$row['status'] === 1 && !isset($activeByMer[$mid])) $activeByMer[$mid] = $row;
        }

        $now = date('Y-m-d H:i:s');
        $boundCounts = [];
        $rows = Db::name(self::BIND)->whereIn('bind_mer_id', $merIds)
            ->where('status', 1)
            ->where(function ($q) use ($now) {
                $q->where('expired_at', '>', $now);
            })->field('bind_mer_id, COUNT(*) AS c')->group('bind_mer_id')->select()->toArray();
        foreach ($rows as $r) $boundCounts[(int)$r['bind_mer_id']] = (int)$r['c'];
        $pendingCounts = [];
        $rows = Db::name(self::BIND)->whereIn('bind_mer_id', $merIds)
            ->where('status', 0)->whereNull('cert_passed_at')
            ->field('bind_mer_id, COUNT(*) AS c')->group('bind_mer_id')->select()->toArray();
        foreach ($rows as $r) $pendingCounts[(int)$r['bind_mer_id']] = (int)$r['c'];

        $list = [];
        foreach ($merchants as $m) {
            $mid = (int)$m['mer_id'];
            $active = $activeByMer[$mid] ?? null;
            $latest = $latestByMer[$mid] ?? null;
            if ($active) {
                $status = 1;
                $statusText = '启用中';
            } elseif ($latest) {
                $status = 2;
                $statusText = '已停用';
            } else {
                $status = 0;
                $statusText = '未发放';
            }
            $list[] = [
                'mer_id' => $mid,
                'mer_name' => (string)$m['mer_name'],
                'mer_status' => (int)$m['status'],
                'code' => $active ? (string)$active['code'] : '',
                'code_id' => $active ? (int)$active['code_id'] : 0,
                'status' => $status,
                'status_text' => $statusText,
                'create_time' => $active ? (string)($active['create_time'] ?? '') : '',
                'update_time' => (string)($latest['update_time'] ?? ($latest['create_time'] ?? '')),
                'last_code' => $latest ? (string)$latest['code'] : '',
                'last_code_id' => $latest ? (int)$latest['code_id'] : 0,
                'bound_count' => $boundCounts[$mid] ?? 0,
                'pending_count' => $pendingCounts[$mid] ?? 0,
            ];
        }
        return ['count' => count($list), 'list' => $list];
    }

    /**
     * 商户端「我的店铺码」聚合信息（PC / 小程序商户端共用）——只读，不自动建码
     * 推广码由平台统一发放：无启用码时返回空态（code=''、status=0、status_text='未发放'、qr=null）。
     */
    public function merchantCodeInfo(int $merId, bool $withQr = true): array
    {
        $mer = $this->merchantRow($merId);
        $row = Db::name(self::CODE)->where('mer_id', $merId)
            ->where('create_type', self::CODE_CREATE_TYPE)->where('status', 1)
            ->order('code_id desc')->find();
        $hasHistory = false;
        if ($row) {
            $code = $this->formatCode($row, $mer);
            $code['issued'] = true;
            $code['status_text'] = '启用中';
            $code['note'] = '推广码由平台统一发放';
        } else {
            $hasHistory = (bool)Db::name(self::CODE)->where('mer_id', $merId)
                ->where('create_type', self::CODE_CREATE_TYPE)->order('code_id desc')->find();
            $code = [
                'code' => '',
                'code_id' => 0,
                'mer_id' => $merId,
                'mer_name' => (string)($mer['mer_name'] ?? ''),
                'status' => 0,
                'status_text' => '未发放',
                'create_time' => '',
                'scan_path' => '',
                'issued' => false,
                'stopped' => $hasHistory,
                'note' => $hasHistory
                    ? '推广码已停用，由平台统一发放，请联系平台重新发放'
                    : '推广码由平台统一发放，请联系平台发放',
            ];
        }
        $code['readonly'] = true;
        $code['platform_only'] = true;
        $now = date('Y-m-d H:i:s');
        $pending = (int)Db::name(self::BIND)->where('bind_mer_id', $merId)
            ->where('status', 0)->whereNull('cert_passed_at')->count();
        $active = (int)Db::name(self::BIND)->where('bind_mer_id', $merId)
            ->where('status', 1)
            ->where(function ($q) use ($now) {
                $q->where('expired_at', '>', $now);
            })->count();
        $expired = (int)Db::name(self::BIND)->where('bind_mer_id', $merId)
            ->where('status', 1)->where(function ($q) use ($now) {
                // fix wave 3：与 bindState() 同口径——expired_at 为空/无效视为已过期，统计不再漏计 NULL
                $q->whereNull('expired_at')->whereOr('expired_at', '<=', $now);
            })->count();
        $revoked = (int)Db::name(self::BIND)->where('bind_mer_id', $merId)
            ->where('status', 0)->whereNotNull('cert_passed_at')->count();
        $code['expire_months'] = $this->expireMonths();
        $code['qr_page'] = self::QR_PAGE;
        $code['qr'] = ($withQr && (string)$code['code'] !== '') ? $this->shopCodeQr($merId, (string)$code['code']) : null;
        $code['counts'] = [
            'pending' => $pending,
            'active' => $active,
            'expired' => $expired,
            'revoked' => $revoked,
        ];
        $code['bind_rule'] = [
            'expire_months' => $this->expireMonths(),
            'bind_timing' => '买家采购资质认证通过时生效（扫码头时刻不追溯）',
            'one_merchant_only' => '一个买家同时只能绑定 1 个商户，已绑定需平台解绑',
            'merchant_cannot_unbind' => '商户端不可自助解绑',
        ];
        return $code;
    }

    /** 商户店铺码的二维码（微信小程序码；失败降级为空图 + 原因，不阻断页面） */
    public function shopCodeQr(int $merId, string $code): array
    {
        $dir = app()->getRootPath() . 'public/uploads/meishida/qrcode';
        $urlBase = rtrim((string)request()->domain(), '/') . '/uploads/meishida/qrcode/';
        $file = 'shop_' . $code . '.png';
        if (is_file($dir . '/' . $file) && filesize($dir . '/' . $file) > 100) {
            return ['status' => 'ok', 'image' => $urlBase . $file, 'page' => self::QR_PAGE, 'cached' => true];
        }
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return ['status' => 'unavailable', 'image' => '', 'page' => self::QR_PAGE, 'message' => '码图目录不可写'];
        }
        try {
            $content = $this->wxAppCodeUnlimit($code, self::QR_PAGE, 430);
            if (@file_put_contents($dir . '/' . $file, $content) === false) {
                throw new ValidateException('码图保存失败');
            }
            return ['status' => 'ok', 'image' => $urlBase . $file, 'page' => self::QR_PAGE, 'cached' => false];
        } catch (\Throwable $e) {
            return [
                'status' => 'unavailable',
                'image' => '',
                'page' => self::QR_PAGE,
                'message' => mb_substr($e->getMessage(), 0, 120),
                'fallback' => '小程序端可用画布二维码 / 复制店铺码文本兜底',
            ];
        }
    }

    // ================================================================
    // 二、扫码落地 / 扫码绑定
    // ================================================================

    /** 解析启用中的店铺码 → 码行 + 商户 + 联盟 */
    public function resolveCode(string $code): array
    {
        $code = strtoupper(trim($code));
        if ($code === '') throw new ValidateException('缺少店铺码');
        $row = Db::name(self::CODE)->where('code', $code)
            ->where('create_type', self::CODE_CREATE_TYPE)->find();
        if (!$row) throw new ValidateException('店铺码不存在或已失效，请向品牌重新索取');
        if ((int)$row['status'] !== 1) throw new ValidateException('店铺码已停用（品牌可能已重新生成），请向品牌重新索取');
        $merId = (int)$row['mer_id'];
        $mer = $this->merchantRow($merId);
        return [
            'code' => (string)$row['code'],
            'code_id' => (int)$row['code_id'],
            'mer_id' => $merId,
            'merchant' => $this->formatMerchant($mer),
            'alliance_id' => $this->currentAllianceId($merId),
        ];
    }

    /**
     * 扫码落地页数据（游客可看；登录后带买家状态与可执行动作）
     */
    public function landing(string $code, int $uid = 0): array
    {
        $resolved = $this->resolveCode($code);
        $merId = (int)$resolved['mer_id'];
        $now = date('Y-m-d H:i:s');
        $expireMonths = $this->expireMonths();

        $out = [
            'shop_code' => $resolved['code'],
            'merchant' => $resolved['merchant'],
            'alliance_id' => (int)$resolved['alliance_id'],
            'bind_rule' => [
                'expire_months' => $expireMonths,
                'bind_timing' => '认证通过时生效（不追溯扫码时刻）',
                'one_merchant_only' => true,
                'tip' => '绑定后你在本品牌联盟内的订单，按联盟分润口径计（买家侧无感，不影响成交价）',
            ],
            'buyer_state' => 'guest',
            'action' => 'login',
            'action_text' => '登录后绑定',
            'tip' => '扫码已识别品牌，登录并完成采购资质认证后自动绑定',
            'bind' => null,
            'cert' => null,
        ];
        if ($uid <= 0) return $out;

        $user = Db::name(self::USER)->where('uid', $uid)->field('uid,nickname,phone,customer_type,status,cancel_time')->find();
        if (!$user) {
            $out['buyer_state'] = 'guest';
            return $out;
        }
        $certified = trim((string)($user['customer_type'] ?? '')) !== '';
        $certRow = Db::name('meishida_buyer_auth')->where('uid', $uid)->order('id desc')->find();
        $certStatus = $certified ? 1 : ($certRow ? (int)$certRow['status'] : -1);
        $out['cert'] = [
            'certified' => $certified,
            'status' => $certStatus,
            'status_text' => $certified ? '已通过' : ($certStatus === 0 ? '审核中' : ($certStatus === 2 ? '已驳回' : '未提交')),
        ];
        $out['buyer'] = [
            'uid' => (int)$user['uid'],
            'nickname' => (string)($user['nickname'] ?? ''),
        ];

        $bind = $this->bindRow($uid);
        $bindInfo = $bind ? $this->formatBind($bind) : null;
        $out['bind'] = $bindInfo;

        if (!$certified) {
            $out['buyer_state'] = $certStatus === 0 ? 'cert_pending' : 'uncertified';
            $out['action'] = $certStatus === 0 ? 'wait_cert_review' : 'certify';
            $out['action_text'] = $certStatus === 0 ? '认证审核中，通过后自动绑定' : '去完成采购资质认证';
            $out['tip'] = $certStatus === 0
                ? '你的采购资质认证正在审核中；审核通过那一刻自动绑定本店'
                : '登记为本店店铺码归属买家，需先完成采购资质认证（认证通过时自动生效）';
            return $out;
        }

        if ($bindInfo && (int)$bindInfo['mer_id'] === $merId && $bindInfo['state'] === self::STATE_ACTIVE) {
            $out['buyer_state'] = 'bound';
            $out['action'] = 'bound';
            $out['action_text'] = '已绑定本店';
            $out['tip'] = '你已绑定本店，有效期至 ' . $bindInfo['expired_at'];
            return $out;
        }
        if ($bindInfo && $bindInfo['state'] === self::STATE_ACTIVE && (int)$bindInfo['mer_id'] !== $merId) {
            $out['buyer_state'] = 'bound_other';
            $out['action'] = 'blocked';
            $out['action_text'] = '已绑定其他商户';
            $out['tip'] = '你已绑定【' . $bindInfo['mer_name'] . '】，需平台解绑后才能绑定本店';
            return $out;
        }

        $out['buyer_state'] = 'ready';
        $out['action'] = 'bind';
        $out['action_text'] = '绑定本店';
        $out['tip'] = '认证已通过，确认后立即绑定本店（有效期 ' . $expireMonths . ' 个月）';
        return $out;
    }

    /**
     * 扫码绑定（写「待生效」意图）。
     * 规则：
     *   - 已生效绑定在别的商户 → ALREADY_BOUND（提示需平台解绑）
     *   - 已生效绑定在本商户 → 幂等
     *   - 待生效（未认证）的旧意图 → 允许覆盖为本次商户
     *   - 已过期 / 已解绑 → 允许重新扫码覆盖
     */
    public function bind(int $uid, string $code): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $resolved = $this->resolveCode($code);
        $merId = (int)$resolved['mer_id'];
        $merName = (string)$resolved['merchant']['mer_name'];
        $now = date('Y-m-d H:i:s');

        $user = Db::name(self::USER)->where('uid', $uid)->field('uid,customer_type,status,cancel_time')->find();
        if (!$user) throw new ValidateException('用户不存在');
        $certified = trim((string)($user['customer_type'] ?? '')) !== '';
        $expireMonths = $this->expireMonths();

        return Db::transaction(function () use ($uid, $merId, $merName, $resolved, $now, $certified, $expireMonths) {
            $row = Db::name(self::BIND)->where('buyer_uid', $uid)->lock(true)->find();
            $allianceId = (int)$resolved['alliance_id'];

            if ($row) {
                $state = $this->bindState($row);
                if ($state === self::STATE_ACTIVE) {
                    if ((int)$row['bind_mer_id'] === $merId) {
                        return [
                            'bind_id' => (int)$row['id'],
                            'state' => self::STATE_ACTIVE,
                            'state_text' => self::STATE_TEXT[self::STATE_ACTIVE],
                            'mer_id' => $merId,
                            'mer_name' => $merName,
                            'bind_at' => (string)$row['bind_at'],
                            'cert_passed_at' => (string)$row['cert_passed_at'],
                            'expired_at' => (string)($row['expired_at'] ?? ''),
                            'idempotent' => true,
                            'need_cert' => false,
                            'tip' => '你已绑定本品牌',
                        ];
                    }
                    $other = $this->merchantRow((int)$row['bind_mer_id']);
                    throw new ValidateException(
                        'ALREADY_BOUND:你已绑定【' . (string)$other['mer_name'] . '】，一个买家同时只能绑定 1 个品牌，需平台解绑后才能绑定本品牌'
                    );
                }

                // 待生效 / 已过期 / 已解绑 → 覆盖为本次扫码意图（同一行，保留 uk_buyer 语义）
                Db::name(self::BIND)->where('id', (int)$row['id'])->update([
                    'bind_mer_id' => $merId,
                    'alliance_id' => $allianceId,
                    'shop_code' => (string)$resolved['code'],
                    'bind_at' => $now,
                    'expired_at' => null,
                    'status' => 0,
                    'cert_passed_at' => null,
                    'update_time' => $now,
                ]);
            } else {
                Db::name(self::BIND)->insert([
                    'buyer_uid' => $uid,
                    'bind_mer_id' => $merId,
                    'alliance_id' => $allianceId,
                    'shop_code' => (string)$resolved['code'],
                    'bind_at' => $now,
                    'expired_at' => null,
                    'status' => 0,
                    'cert_passed_at' => null,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
            }

            $id = (int)Db::name(self::BIND)->where('buyer_uid', $uid)->value('id');
            $this->logAdminless($merId, 'shop_bind_scan', $id,
                '买家#' . $uid . ' 扫店铺码 ' . (string)$resolved['code'] . '（待认证生效）');

            if ($certified) {
                $activated = $this->activateOnCertPass($uid, $now);
                return [
                    'bind_id' => $id,
                    'state' => self::STATE_ACTIVE,
                    'state_text' => self::STATE_TEXT[self::STATE_ACTIVE],
                    'mer_id' => $merId,
                    'mer_name' => $merName,
                    'bind_at' => $now,
                    'cert_passed_at' => $now,
                    'expired_at' => $this->addMonths($now, $expireMonths),
                    'idempotent' => false,
                    'need_cert' => false,
                    'activated' => $activated,
                    'tip' => '绑定成功，有效期 ' . $expireMonths . ' 个月',
                ];
            }

            return [
                'bind_id' => $id,
                'state' => self::STATE_PENDING,
                'state_text' => self::STATE_TEXT[self::STATE_PENDING],
                'mer_id' => $merId,
                'mer_name' => $merName,
                'bind_at' => $now,
                'cert_passed_at' => null,
                'expired_at' => null,
                'idempotent' => false,
                'need_cert' => true,
                'tip' => '已记录绑定意向，采购资质认证通过那一刻自动生效',
            ];
        });
    }

    // ================================================================
    // 三、认证通过 → 绑定生效（由 BuyerAuthRepository 同事务调用）
    // ================================================================

    /**
     * 认证通过触发绑定生效。**不开启独立事务**，由调用方（BuyerAuthRepository）事务包裹。
     * @return array|null null=该买家无待生效扫码意图
     */
    public function activateOnCertPass(int $uid, string $certAt = ''): ?array
    {
        $certAt = $certAt !== '' ? $certAt : date('Y-m-d H:i:s');
        $row = Db::name(self::BIND)->where('buyer_uid', $uid)->where('status', 0)
            ->whereNull('cert_passed_at')->lock(true)->find();
        if (!$row) return null;
        $merId = (int)$row['bind_mer_id'];
        $allianceId = $this->currentAllianceId($merId);
        $expiredAt = $this->addMonths($certAt, $this->expireMonths());
        Db::name(self::BIND)->where('id', (int)$row['id'])->update([
            'cert_passed_at' => $certAt,
            'bind_at' => $certAt,
            'expired_at' => $expiredAt,
            'alliance_id' => $allianceId,
            'status' => 1,
            'update_time' => $certAt,
        ]);
        $this->logAdminless($merId, 'shop_bind_activate', (int)$row['id'],
            '买家#' . $uid . ' 认证通过，店铺码绑定生效，有效期至 ' . $expiredAt);
        return [
            'bind_id' => (int)$row['id'],
            'buyer_uid' => $uid,
            'bind_mer_id' => $merId,
            'cert_passed_at' => $certAt,
            'bind_at' => $certAt,
            'expired_at' => $expiredAt,
            'alliance_id' => $allianceId,
        ];
    }

    // ================================================================
    // 四、买家绑定状态
    // ================================================================

    public function myBind(int $uid): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $row = $this->bindRow($uid);
        if (!$row) {
            return [
                'bound' => false,
                'state' => self::STATE_NONE,
                'state_text' => self::STATE_TEXT[self::STATE_NONE],
                'bind' => null,
                'expire_months' => $this->expireMonths(),
                'tip' => '未绑定任何品牌店铺码',
            ];
        }
        $info = $this->formatBind($row);
        return [
            'bound' => in_array($info['state'], [self::STATE_ACTIVE, self::STATE_PENDING], true),
            'state' => $info['state'],
            'state_text' => $info['state_text'],
            'bind' => $info,
            'expire_months' => $this->expireMonths(),
            'tip' => $info['tip'],
        ];
    }

    // ================================================================
    // 五、商户端：已绑定买家列表
    // ================================================================

    public function merchantBoundBuyers(int $merId, array $where, int $page, int $limit): array
    {
        $now = date('Y-m-d H:i:s');
        $query = Db::name(self::BIND)->alias('b')
            ->leftJoin(self::USER . ' u', 'u.uid = b.buyer_uid')
            ->where('b.bind_mer_id', $merId);
        $state = (string)($where['state'] ?? '');
        if ($state === 'active') {
            $query->where('b.status', 1)->where(function ($q) use ($now) {
                $q->where('b.expired_at', '>', $now);
            });
        } elseif ($state === 'pending') {
            $query->where('b.status', 0)->whereNull('b.cert_passed_at');
        } elseif ($state === 'expired') {
            // fix wave 3：expired_at 为空/无效视为已过期（与 bindState() 同口径），不再漏计 NULL
            $query->where('b.status', 1)->where(function ($q) use ($now) {
                $q->whereNull('b.expired_at')->whereOr('b.expired_at', '<=', $now);
            });
        } elseif ($state === 'revoked') {
            $query->where('b.status', 0)->whereNotNull('b.cert_passed_at');
        }
        $keyword = trim((string)($where['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('u.nickname', '%' . $keyword . '%');
                if (ctype_digit($keyword)) $q->whereOr('b.buyer_uid', (int)$keyword);
            });
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('b.*,u.nickname,u.avatar,u.phone,u.customer_type')
            ->order('b.status desc,b.id desc')
            ->page(max(1, $page), max(1, $limit))->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $item = $this->formatBind($row);
            $item['nickname'] = (string)($row['nickname'] ?? '');
            $item['avatar'] = (string)($row['avatar'] ?? '');
            $item['phone'] = $this->maskPhone((string)($row['phone'] ?? ''));
            $item['customer_type'] = (string)($row['customer_type'] ?? '');
            $list[] = $item;
        }
        return ['count' => $count, 'list' => $list];
    }

    // ================================================================
    // 六、平台后台：绑定记录 + 强制解绑（原因 + 双人复核 + 审计）
    // ================================================================

    public function adminList(array $where, int $page, int $limit): array
    {
        $now = date('Y-m-d H:i:s');
        $query = Db::name(self::BIND)->alias('b')
            ->leftJoin(self::USER . ' u', 'u.uid = b.buyer_uid')
            ->leftJoin(self::MERCHANT . ' m', 'm.mer_id = b.bind_mer_id')
            ->leftJoin(self::ALLIANCE . ' a', 'a.alliance_id = b.alliance_id');
        $state = (string)($where['state'] ?? '');
        if ($state === 'active') {
            $query->where('b.status', 1)->where(function ($q) use ($now) {
                $q->where('b.expired_at', '>', $now);
            });
        } elseif ($state === 'pending') {
            $query->where('b.status', 0)->whereNull('b.cert_passed_at');
        } elseif ($state === 'expired') {
            // fix wave 3：expired_at 为空/无效视为已过期（与 bindState() 同口径），不再漏计 NULL
            $query->where('b.status', 1)->where(function ($q) use ($now) {
                $q->whereNull('b.expired_at')->whereOr('b.expired_at', '<=', $now);
            });
        } elseif ($state === 'revoked') {
            $query->where('b.status', 0)->whereNotNull('b.cert_passed_at');
        }
        if (!empty($where['mer_id'])) $query->where('b.bind_mer_id', (int)$where['mer_id']);
        $keyword = trim((string)($where['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('u.nickname', '%' . $keyword . '%')
                    ->whereOr('m.mer_name', 'like', '%' . $keyword . '%')
                    ->whereOr('b.shop_code', 'like', '%' . $keyword . '%');
                if (ctype_digit($keyword)) {
                    $q->whereOr('b.buyer_uid', (int)$keyword)->whereOr('b.bind_mer_id', (int)$keyword);
                }
            });
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('b.*,u.nickname,u.phone,u.avatar,u.customer_type,m.mer_name,a.name AS alliance_name')
            ->order('b.id desc')->page(max(1, $page), max(1, $limit))->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $item = $this->formatBind($row);
            $item['nickname'] = (string)($row['nickname'] ?? '');
            $item['phone'] = (string)($row['phone'] ?? '');
            $item['avatar'] = (string)($row['avatar'] ?? '');
            $item['customer_type'] = (string)($row['customer_type'] ?? '');
            $item['mer_name'] = (string)($row['mer_name'] ?? '');
            $item['alliance_name'] = (string)($row['alliance_name'] ?? '');
            $item['pending_apply'] = Db::name(self::APPLY)->where('bind_id', (int)$row['id'])
                ->where('status', 0)->order('id desc')->find() ?: null;
            $list[] = $item;
        }
        return [
            'count' => $count,
            'list' => $list,
            'stats' => [
                'pending' => (int)Db::name(self::BIND)->where('status', 0)->whereNull('cert_passed_at')->count(),
                'active' => (int)Db::name(self::BIND)->where('status', 1)->where(function ($q) use ($now) {
                    $q->where('expired_at', '>', $now);
                })->count(),
                'apply_waiting' => (int)Db::name(self::APPLY)->where('status', 0)->count(),
            ],
        ];
    }

    /** 发起强制解绑申请（不立即解绑；必填原因） */
    public function applyUnbind(int $adminId, string $adminAccount, int $bindId, string $reason): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 4) throw new ValidateException('请填写解绑原因（不少于 4 个字）');
        $bind = Db::name(self::BIND)->where('id', $bindId)->find();
        if (!$bind) throw new ValidateException('绑定记录不存在');
        if ((int)$bind['status'] === 0 && !empty($bind['cert_passed_at'])) {
            throw new ValidateException('该绑定已失效，无需重复解绑');
        }
        $waiting = Db::name(self::APPLY)->where('bind_id', $bindId)->where('status', 0)->find();
        if ($waiting) throw new ValidateException('该绑定已有待复核的解绑申请（#' . (int)$waiting['id'] . '）');
        $now = date('Y-m-d H:i:s');
        $id = (int)Db::name(self::APPLY)->insertGetId([
            'bind_id' => $bindId,
            'buyer_uid' => (int)$bind['buyer_uid'],
            'bind_mer_id' => (int)$bind['bind_mer_id'],
            'shop_code' => (string)($bind['shop_code'] ?? ''),
            'reason' => mb_substr($reason, 0, 255),
            'apply_admin_id' => $adminId,
            'apply_admin_account' => mb_substr($adminAccount, 0, 32),
            'apply_time' => $now,
            'second_admin_id' => 0,
            'second_admin_account' => '',
            'audit_time' => null,
            'status' => 0,
            'reject_reason' => '',
            'before_json' => json_encode($bind, JSON_UNESCAPED_UNICODE),
            'create_time' => $now,
            'update_time' => $now,
        ]);
        return [
            'apply_id' => $id,
            'bind_id' => $bindId,
            'status' => 0,
            'status_text' => '待第二人复核',
            'reason' => $reason,
            'apply_admin_id' => $adminId,
        ];
    }

    /**
     * 第二人复核：通过 → 绑定失效；驳回 → 申请关闭。
     * 双人复核红线：复核人必须与申请人不同（同一人 → 400 SAME_REVIEWER）。
     */
    public function reviewUnbind(int $adminId, string $adminAccount, int $applyId, int $status, string $rejectReason = ''): array
    {
        if (!in_array($status, [1, 2], true)) throw new ValidateException('复核结果无效');
        $apply = Db::name(self::APPLY)->where('id', $applyId)->find();
        if (!$apply) throw new ValidateException('解绑申请不存在');
        if ((int)$apply['status'] !== 0) throw new ValidateException('该申请已处理（' . ((int)$apply['status'] === 1 ? '已解绑' : '已驳回') . '）');
        if ($adminId === (int)$apply['apply_admin_id']) {
            throw new ValidateException('SAME_REVIEWER:双人复核要求复核人与申请人不是同一人');
        }
        $rejectReason = mb_substr(trim($rejectReason), 0, 255);
        if ($status === 2 && $rejectReason === '') throw new ValidateException('驳回时必须填写驳回原因');
        $now = date('Y-m-d H:i:s');

        return Db::transaction(function () use ($adminId, $adminAccount, $apply, $applyId, $status, $rejectReason, $now) {
            $bind = Db::name(self::BIND)->where('id', (int)$apply['bind_id'])->lock(true)->find();
            if (!$bind) throw new ValidateException('绑定记录不存在');
            if ($status === 1) {
                Db::name(self::BIND)->where('id', (int)$bind['id'])->update([
                    'status' => 0,
                    'update_time' => $now,
                ]);
            }
            Db::name(self::APPLY)->where('id', $applyId)->update([
                'status' => $status,
                'second_admin_id' => $adminId,
                'second_admin_account' => mb_substr($adminAccount, 0, 32),
                'audit_time' => $now,
                'reject_reason' => $status === 2 ? $rejectReason : '',
                'update_time' => $now,
            ]);
            return [
                'apply_id' => $applyId,
                'bind_id' => (int)$apply['bind_id'],
                'buyer_uid' => (int)$apply['buyer_uid'],
                'bind_mer_id' => (int)$apply['bind_mer_id'],
                'status' => $status,
                'status_text' => $status === 1 ? '已解绑' : '已驳回',
                'apply_admin_id' => (int)$apply['apply_admin_id'],
                'second_admin_id' => $adminId,
            ];
        });
    }

    public function unbindApplyList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::APPLY)->alias('p')
            ->leftJoin(self::USER . ' u', 'u.uid = p.buyer_uid')
            ->leftJoin(self::MERCHANT . ' m', 'm.mer_id = p.bind_mer_id');
        if (isset($where['status']) && $where['status'] !== '' && $where['status'] !== null) {
            $query->where('p.status', (int)$where['status']);
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('p.*,u.nickname,m.mer_name')
            ->order('p.id desc')->page(max(1, $page), max(1, $limit))->select()->toArray();
        foreach ($rows as &$row) {
            $row['status_text'] = (int)$row['status'] === 1 ? '已解绑' : ((int)$row['status'] === 2 ? '已驳回' : '待复核');
            $row['before'] = json_decode((string)($row['before_json'] ?? ''), true) ?: null;
        }
        unset($row);
        return ['count' => $count, 'list' => $rows];
    }

    // ================================================================
    // 七、引擎联动 / 供 S1 引擎与其它模块复用的判定方法
    // ================================================================

    /** 绑定行是否「有效」（status=1 + 已认证 + 未过期） */
    public function isEffectiveBindRow(array $row): bool
    {
        return $this->bindState($row) === self::STATE_ACTIVE;
    }

    /** 买家当前是否有效绑定了某商户（S1 引擎同口径） */
    public function effectiveBindMerId(int $uid): int
    {
        $row = $this->bindRow($uid);
        if (!$row || !$this->isEffectiveBindRow($row)) return 0;
        return (int)$row['bind_mer_id'];
    }

    /** 当前生效绑定的行（不存在返回 null） */
    public function effectiveBindRow(int $uid): ?array
    {
        $row = $this->bindRow($uid);
        if (!$row || !$this->isEffectiveBindRow($row)) return null;
        return $row;
    }

    public function bindState(array $row): int
    {
        $status = (int)($row['status'] ?? 0);
        $certAt = $row['cert_passed_at'] ?? null;
        if ($status === 1) {
            if ($certAt === null || $certAt === '') return self::STATE_PENDING;
            $expired = $row['expired_at'] ?? null;
            // S3-4（fix wave 2 · E1）：绑定有效期沿用 12 个月（激活时写 expired_at=+12 个月）；
            // expired_at 为空/无效视为已过期（不再当作永久有效），与列表 bound_count 口径一致。
            if ($expired === null || $expired === '' || strtotime((string)$expired) === false
                || strtotime((string)$expired) <= time()) {
                return self::STATE_EXPIRED;
            }
            return self::STATE_ACTIVE;
        }
        return ($certAt === null || $certAt === '') ? self::STATE_PENDING : self::STATE_REVOKED;
    }

    public function formatBind(array $row): array
    {
        $state = $this->bindState($row);
        $merId = (int)($row['bind_mer_id'] ?? 0);
        $merName = (string)($row['mer_name'] ?? '');
        if ($merName === '' && $merId > 0) {
            try {
                $merName = (string)Db::name(self::MERCHANT)->where('mer_id', $merId)->value('mer_name');
            } catch (\Throwable $e) {
                $merName = '';
            }
        }
        $expiredAt = (string)($row['expired_at'] ?? '');
        $daysLeft = null;
        if ($state === self::STATE_ACTIVE && $expiredAt !== '') {
            $daysLeft = max(0, (int)ceil((strtotime($expiredAt) - time()) / 86400));
        }
        $tipMap = [
            self::STATE_PENDING => '待认证生效：采购资质认证通过那一刻自动生效',
            self::STATE_ACTIVE => '已生效，有效期至 ' . $expiredAt,
            self::STATE_EXPIRED => '绑定已过期，如需继续可重新扫码（已按散客单计）',
            self::STATE_REVOKED => '平台已解绑，如需重新绑定请扫描商户店铺码',
            self::STATE_NONE => '未绑定',
        ];
        return [
            'bind_id' => (int)($row['id'] ?? 0),
            'buyer_uid' => (int)($row['buyer_uid'] ?? 0),
            'mer_id' => $merId,
            'mer_name' => $merName,
            'merchant' => $merId > 0 ? $this->formatMerchant($this->merchantRow($merId)) : null,
            'alliance_id' => (int)($row['alliance_id'] ?? 0),
            'shop_code' => (string)($row['shop_code'] ?? ''),
            'state' => $state,
            'state_text' => self::STATE_TEXT[$state] ?? '未知',
            'bind_at' => (string)($row['bind_at'] ?? ''),
            'cert_passed_at' => (string)($row['cert_passed_at'] ?? ''),
            'expired_at' => $expiredAt,
            'days_left' => $daysLeft,
            'status' => (int)($row['status'] ?? 0),
            'can_rebind' => in_array($state, [self::STATE_EXPIRED, self::STATE_REVOKED], true),
            'tip' => $tipMap[$state] ?? '',
        ];
    }

    public function expireMonths(): int
    {
        static $months = null;
        if ($months !== null) return $months;
        $value = 0;
        try {
            $value = (int)Db::name(self::CONFIG)->where('config_key', self::EXPIRE_CONFIG_KEY)->value('value');
        } catch (\Throwable $e) {
            $value = 0;
        }
        $months = $value > 0 ? $value : self::EXPIRE_DEFAULT_MONTHS;
        return $months;
    }

    /** 绑定日 + N 个月（自然月；月末对齐由 PHP strtotime 处理） */
    public function addMonths(string $datetime, int $months): string
    {
        $ts = strtotime($datetime);
        if ($ts === false) $ts = time();
        return date('Y-m-d H:i:s', strtotime('+' . max(1, $months) . ' months', $ts));
    }

    // ================================================================
    // 内部工具
    // ================================================================

    private function insertShopCode(int $merId): array
    {
        $now = date('Y-m-d H:i:s');
        for ($i = 0; $i < 30; $i++) {
            $code = $this->generateCode();
            if (Db::name(self::CODE)->where('code', $code)->find()) continue;
            $id = (int)Db::name(self::CODE)->insertGetId([
                'code' => $code,
                'staff_uid' => 0,
                'mer_id' => $merId,
                'max_uses' => 0,
                'used_count' => 0,
                'start_time' => $now,
                'end_time' => null,
                'status' => 1,
                'create_type' => self::CODE_CREATE_TYPE,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            return Db::name(self::CODE)->where('code_id', $id)->find();
        }
        throw new ValidateException('店铺码生成失败，请重试');
    }

    private function generateCode(): string
    {
        $len = strlen(self::CODE_CHARS) - 1;
        $code = '';
        for ($j = 0; $j < self::CODE_LEN; $j++) {
            $code .= self::CODE_CHARS[random_int(0, $len)];
        }
        return $code;
    }

    private function formatCode(array $row, array $mer): array
    {
        return [
            'code' => (string)$row['code'],
            'code_id' => (int)$row['code_id'],
            'mer_id' => (int)$row['mer_id'],
            'mer_name' => (string)($mer['mer_name'] ?? ''),
            'status' => (int)$row['status'],
            'create_time' => (string)($row['create_time'] ?? ''),
            'scan_path' => self::QR_PAGE . '?code=' . (string)$row['code'],
        ];
    }

    private function formatMerchant(array $mer): array
    {
        return [
            'mer_id' => (int)($mer['mer_id'] ?? 0),
            'mer_name' => (string)($mer['mer_name'] ?? ''),
            'avatar' => (string)($mer['mer_avatar'] ?? ''),
            'is_trader' => (int)($mer['is_trader'] ?? 0),
            'status' => (int)($mer['status'] ?? 0),
        ];
    }

    private function merchantRow(int $merId): array
    {
        if ($merId <= 0) throw new ValidateException('缺少品牌ID');
        $mer = Db::name(self::MERCHANT)->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$mer) throw new ValidateException('品牌不存在或已关闭');
        if ((int)$mer['status'] !== 1) throw new ValidateException('品牌已停用，不能发放或变更推广码');
        return $mer;
    }

    private function bindRow(int $uid): ?array
    {
        if ($uid <= 0) return null;
        $row = Db::name(self::BIND)->where('buyer_uid', $uid)->find();
        return $row ?: null;
    }

    /** 商户当前所属启用联盟（快照用；未入盟=0） */
    public function currentAllianceId(int $merId): int
    {
        if ($merId <= 0) return 0;
        try {
            $rows = Db::name(self::ALLIANCE_MER)->alias('am')
                ->join(self::ALLIANCE . ' a', 'a.alliance_id = am.alliance_id')
                ->where('am.mer_id', $merId)->where('am.status', 1)->where('a.status', 1)
                ->field('am.alliance_id')->order('am.alliance_id asc')->select()->toArray();
            return $rows ? (int)$rows[0]['alliance_id'] : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private function maskPhone(string $phone): string
    {
        if (strlen($phone) < 7) return $phone;
        return substr($phone, 0, 3) . '****' . substr($phone, -4);
    }

    /** 推广码审计快照（issue / stop 的 before / after） */
    private function codeAuditSnapshot(array $row): array
    {
        return [
            'code_id' => (int)($row['code_id'] ?? 0),
            'code' => (string)($row['code'] ?? ''),
            'mer_id' => (int)($row['mer_id'] ?? 0),
            'status' => (int)($row['status'] ?? 0),
            'create_type' => (string)($row['create_type'] ?? self::CODE_CREATE_TYPE),
            'create_time' => (string)($row['create_time'] ?? ''),
            'update_time' => (string)($row['update_time'] ?? ''),
        ];
    }

    /**
     * 推广码操作审计：V6WriteSupport::audit('profit.shop_code.' . $action, ...)
     * best-effort（失败只记日志，不影响业务）；操作人 = 平台管理员（operatorUid 来自 token 上下文）。
     */
    private function writeShopCodeAudit(
        string $action,
        int $merId,
        int $operatorUid,
        array $before,
        array $after,
        string $text
    ): void {
        try {
            $admin = [];
            try {
                $admin = (array)app('request')->adminInfo();
            } catch (\Throwable $e) {
                $admin = [];
            }
            $account = (string)($admin['account'] ?? '');
            $name = (string)($admin['real_name'] ?? '');
            if ($name === '') $name = $account;
            $opt = [
                'source' => AuditCodes::SRC_PLATFORM,
                'operator' => [
                    'type' => AuditCodes::OP_PLATFORM_ADMIN,
                    'id' => $operatorUid,
                    'account' => $account,
                    'name' => $name,
                    'role' => '',
                    'merchant_id' => 0,
                ],
                'result' => AuditCodes::RESULT_OK,
            ];
            try {
                $request = app('request');
                $opt['ip'] = (string)$request->ip();
                $opt['ua'] = substr((string)$request->header('user-agent', ''), 0, 255);
            } catch (\Throwable $e) {
                // 无请求上下文（CLI）
            }
            $targetId = (int)($after['code_id'] ?? ($before['code_id'] ?? 0));
            $targetSn = (string)($after['code'] ?? ($before['code'] ?? ''));
            V6WriteSupport::audit(
                'profit.shop_code.' . $action,
                [
                    'target' => ['type' => 'profit_shop_code', 'id' => $targetId, 'sn' => $targetSn],
                    'before' => $before,
                    'after' => $after,
                    'merchant_id' => $merId,
                    'module' => 'shop_code',
                    'action' => $action,
                    'remark' => mb_substr(trim($text), 0, 255),
                ],
                $opt,
                ['domain' => 'profit', 'module' => 'shop_code', 'action' => $action]
            );
        } catch (\Throwable $e) {
            try {
                Log::error('[profit.shop_code] audit fail op=' . $action . ': ' . $e->getMessage());
            } catch (\Throwable $ignore) {
            }
        }
    }

    /** 非后台操作留痕（扫码/生效/生成码）：写 op log 的 module=profit_shop_bind，operator=system */
    private function logAdminless(int $merId, string $action, int $targetId, string $remark): void
    {
        try {
            Db::name('msd_operation_log')->insert([
                'admin_id' => 0,
                'admin_account' => '',
                'module' => 'profit_shop_bind',
                'action' => mb_substr($action, 0, 32),
                'target_id' => $targetId,
                'remark' => mb_substr($remark, 0, 255),
                'after_json' => '',
                'ip' => (string)request()->ip(),
                'create_time' => date('Y-m-d H:i:s'),
                'op_code' => 'profit.shop_bind.' . $action,
                'domain' => 'finance',
                'source' => 'api',
                'operator_type' => 'system',
                'merchant_id' => $merId,
                'target_type' => 'profit_shop_bind',
                'result' => 1,
            ]);
        } catch (\Throwable $e) {
            // 留痕失败不阻断业务
        }
    }

    /** 直连微信接口生成不限量小程序码（scene=店铺码；失败抛异常由上层降级） */
    private function wxAppCodeUnlimit(string $scene, string $page, int $width): string
    {
        $cacheKey = 'msd_routine_access_token';
        $token = Cache::get($cacheKey);
        if (!is_string($token) || $token === '') {
            $cfg = systemConfig(['routine_appId', 'routine_appsecret']);
            $appid = (string)($cfg['routine_appId'] ?? '');
            $secret = (string)($cfg['routine_appsecret'] ?? '');
            if ($appid === '' || $secret === '') throw new ValidateException('小程序 AppID/Secret 未配置');
            $url = 'https://api.weixin.qq.com/cgi-bin/token?grant_type=client_credential&appid=' . urlencode($appid) . '&secret=' . urlencode($secret);
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20]);
            $res = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            if ($res === false) throw new ValidateException('获取微信 token 失败：' . $err);
            $json = json_decode((string)$res, true);
            if (empty($json['access_token'])) {
                throw new ValidateException('获取微信 token 失败：' . (string)($json['errmsg'] ?? '未知错误'));
            }
            $token = (string)$json['access_token'];
            Cache::set($cacheKey, $token, 7000);
        }
        $url = 'https://api.weixin.qq.com/wxa/getwxacodeunlimit?access_token=' . urlencode($token);
        $payload = json_encode([
            'scene' => $scene,
            'page' => $page,
            'width' => $width,
            'check_path' => false,
            'env_version' => 'trial',
        ], JSON_UNESCAPED_UNICODE);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT => 30,
        ]);
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($res === false) throw new ValidateException('店铺码请求失败：' . $err);
        if (is_string($res) && (strpos($res, "\x89PNG") === 0 || strpos($res, "\xFF\xD8\xFF") === 0)) return $res;
        $json = json_decode((string)$res, true);
        throw new ValidateException('小程序码生成失败：' . (is_array($json)
            ? (string)($json['errmsg'] ?? '未知错误') . '（' . (int)($json['errcode'] ?? 0) . '）'
            : '返回非图片'));
    }
}
