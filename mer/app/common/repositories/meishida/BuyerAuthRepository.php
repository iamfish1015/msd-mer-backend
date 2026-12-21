<?php
// +----------------------------------------------------------------------
// | 每食达二开：买家采购资质认证（P0-1 买家认证闭环）
// | 口径：
// |   1) 买家在小程序提交认证申请（门店名称/客户类型/门头照+营业执照/联系人/常驻区域）；
// |   2) 平台后台审核：通过 → 写 eb_user.customer_type；驳回 → 写原因，买家可重新提交；
// |   3) customer_type 非空即视为已定档，档位价取价链路
// |      （ProductTierPriceRepository）登录后自动命中该客户类型的档位价；
// |   4) 客户类型枚举与 D-034 / eb_product_tier_price.customer_type 完全一致：
// |      wholesale / chain / restaurant / canteen（外部口径 wholesaler 归一化为 wholesale，
// |      other 无档位价可命中，不开放定档，避免「认证通过仍看不到价」）；
// |   5) 同一买家只允许一条待审申请；已定档不可重复提交。
// | 表：eb_meishida_buyer_auth（install/meishida_buyer_auth.sql）
// | 【W2-2 · 2026-12-19 双图证据】原只有 1 张凭证图（license_image），审核员判不了真伪：
// |   · 新增 shopfront_image（门头照，能看见店招与门店实景）；
// |   · 提交校验：门头照 + 营业执照**缺一即拒**（400 PARAM_INVALID，带 missing 字段名）；
// |   · 审核通过再校验一次两图齐全：缺一 → 400 MATERIAL_MISSING（禁止通过）；
// |   · 驳回原因枚举 REJECT_REASONS（fail_code 落库，fail_msg 仍保留自由文本）；
// |   · 提交/列表/详情都返回两张图，审核页可直接对照。
// | 【W3-1 · 2026-12-19 旧客户端兼容】小程序尚未发版（线上 1.0.281 / 审核中 1.0.284 均无门头照字段）：
// |   · 提交端：请求体**不含** shopfront_image 字段（旧客户端）→ 放行落库，fail_code=MATERIAL_MISSING、
// |     fail_msg=待补充门头照（旧版小程序提交）；字段存在但为空/伪协议 → 仍 400 拒绝（新客户端口径不变）；
// |   · 审核端：绝不放宽 —— 缺门头照点通过仍 400 MATERIAL_MISSING，文案点明「旧版小程序提交」+ 补正路径；
// |   · 历史数据：存量已通过且 shopfront_image 为空 → 列表/详情展示「未提供（历史数据）」，不报错、不批量回填。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class BuyerAuthRepository
{
    const TABLE = 'meishida_buyer_auth';
    const USER = 'user';

    /** 四类档位客户：与 D-034、eb_product_tier_price.customer_type 枚举一致 */
    const CUSTOMER_TYPES = [
        'restaurant' => '餐饮门店',
        'chain' => '餐饮连锁',
        'canteen' => '食堂集采',
        'wholesale' => '二批渠道',
    ];

    /** 外部口径别名 → 库内规范值（wholesaler 是任务口径的写法，落地统一 wholesale） */
    const CUSTOMER_TYPE_ALIAS = ['wholesaler' => 'wholesale'];

    const STATUS_TEXT = [0 => '待审核', 1 => '已通过', 2 => '已驳回'];

    /** W3-1：旧客户端提交缺失材料的系统标记码（写入 fail_code；与审核端驳回枚举 REJECT_REASONS 分开，不参与驳回下拉） */
    const FAIL_CODE_MATERIAL_MISSING = 'MATERIAL_MISSING';

    /** W3-1：旧客户端放行落库时写入的 fail_msg */
    const LEGACY_SUBMIT_FAIL_MSG = '待补充门头照（旧版小程序提交）';

    /** W3-1：审核端「缺门头照禁止通过」的固定文案（V6 层同文案返回） */
    const GATE_SHOPFRONT_MISSING_MSG = '材料缺失，禁止通过：该申请由旧版小程序提交，缺少门头照，请让商户更新小程序后重新提交或由平台代传';

    /** W3-1：存量空图展示占位（历史数据，不报错、不回填） */
    const LEGACY_IMAGE_DISPLAY = '未提供（历史数据）';

    /** W3-1：系统标记码的展示文案（REJECT_REASONS 的补充，不参与驳回校验） */
    const FAIL_CODE_TEXT = [
        self::FAIL_CODE_MATERIAL_MISSING => '材料缺失：待补充门头照（旧版小程序提交）',
    ];

    /**
     * 驳回原因枚举（W2-2）：
     * 审核员用固定码而非自由文本，才能统计「材料缺失 / 执照不符 / 门头照不清」各类占比。
     * fail_code 落库；fail_msg 仍保留人工补充说明（买家端展示 = 枚举中文 + 说明）。
     */
    const REJECT_REASONS = [
        'shopfront_missing' => '门头照缺失或看不清店招',
        'shopfront_mismatch' => '门头照与门店名称不符',
        'license_missing' => '营业执照缺失或模糊不可辨',
        'license_invalid' => '营业执照信息无效/已过期',
        'name_mismatch' => '门店名称与营业执照主体不一致',
        'region_mismatch' => '常驻区域与门店地址不符',
        'other' => '其他（请在驳回说明中注明）',
    ];

    /** 客户类型选项（后台/小程序共用，保证展示与入库口径一致） */
    public function customerTypeOptions(): array
    {
        $list = [];
        foreach (self::CUSTOMER_TYPES as $key => $name) {
            $list[] = ['key' => $key, 'name' => $name];
        }
        return $list;
    }

    /**
     * 提交认证申请
     * @return array{id:int,status:int,status_text:string}
     */
    public function submit(int $uid, array $data): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $user = Db::name(self::USER)->where('uid', $uid)->field('uid,customer_type')->find();
        if (!$user) throw new ValidateException('用户不存在');
        if (trim((string)($user['customer_type'] ?? '')) !== '') {
            throw new ValidateException('你的采购资质已通过认证，无需重复提交');
        }
        if (Db::name(self::TABLE)->where('uid', $uid)->where('status', 0)->count() > 0) {
            throw new ValidateException('认证审核中，请耐心等待');
        }

        $customerType = $this->normalizeType((string)($data['customer_type'] ?? ''));
        if ($customerType === '') throw new ValidateException('请选择客户类型');
        $shopName = mb_substr(trim((string)($data['shop_name'] ?? '')), 0, 64);
        if ($shopName === '') throw new ValidateException('请填写门店/企业名称');
        // W3-1：区分「字段不存在」（旧客户端，放行落库并标记待补）与「字段存在」（新客户端，严格校验）
        //   直接调用方未传内部标记时按「字段存在」处理（fail-closed，保持严格，不被绕过）
        $shopfrontPresent = !array_key_exists('_shopfront_present', $data) || (int)$data['_shopfront_present'] === 1;
        $failCode = '';
        $failMsg = '';
        if ($shopfrontPresent) {
            // 新客户端：门头照必填 + 地址形态校验（空串 / data: / javascript: 等伪协议 → 400）
            $shopfrontImage = $this->assertImageUrl((string)($data['shopfront_image'] ?? ''), 'shopfront_image', '请上传门头照（能看清店招与门店实景）');
        } else {
            // 旧客户端（线上 1.0.281/1.0.284）：不拒单，落库空门头照 + MATERIAL_MISSING 标记，审核端仍禁止通过
            $shopfrontImage = '';
            $failCode = self::FAIL_CODE_MATERIAL_MISSING;
            $failMsg = self::LEGACY_SUBMIT_FAIL_MSG;
        }
        $licenseImage = mb_substr(trim((string)($data['license_image'] ?? '')), 0, 255);
        if ($licenseImage === '') throw new ValidateException('请上传营业执照（缺一即材料缺失）');
        if (!$this->isSafeImageUrl($licenseImage)) throw new ValidateException('营业执照图片地址不合法，请重新上传');
        $contactName = mb_substr(trim((string)($data['contact_name'] ?? '')), 0, 32);
        if ($contactName === '') throw new ValidateException('请填写联系人');
        $contactPhone = trim((string)($data['contact_phone'] ?? ''));
        if (!preg_match('/^1[3-9]\d{9}$/', $contactPhone)) throw new ValidateException('请输入正确的手机号');
        $region = mb_substr(trim((string)($data['region'] ?? '')), 0, 64);
        if ($region === '') throw new ValidateException('请填写常驻区域');

        $now = date('Y-m-d H:i:s');
        $id = (int)Db::name(self::TABLE)->insertGetId([
            'uid' => $uid,
            'shop_name' => $shopName,
            'customer_type' => $customerType,
            'shopfront_image' => $shopfrontImage,
            'license_image' => $licenseImage,
            'contact_name' => $contactName,
            'contact_phone' => $contactPhone,
            'region' => $region,
            'status' => 0,
            'fail_msg' => $failMsg,
            'fail_code' => $failCode,
            'audit_uid' => 0,
            'audit_time' => null,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        $legacyClient = $shopfrontPresent ? 0 : 1;
        return [
            'id' => $id,
            'status' => 0,
            'status_text' => '待审核',
            'images' => [
                'shopfront_image' => $shopfrontImage,
                'license_image' => $licenseImage,
                'both_uploaded' => ($shopfrontImage !== '' && $licenseImage !== '') ? 1 : 0,
            ],
            'material_complete' => $legacyClient ? 0 : 1,
            'material_missing' => $legacyClient ? ['门头照'] : [],
            'legacy_client' => $legacyClient,
            'needs_supplement' => $legacyClient,
            'fail_code' => $failCode,
            'fail_msg' => $failMsg,
            'message' => $legacyClient
                ? '已提交；旧版小程序未提供门头照，平台审核前需补充（审核端禁止通过）'
                : '已提交，等待平台审核',
        ];
    }

    /**
     * 我的认证状态（小程序 buyer-cert / buyer-level 展示）
     * status：-1 未认证（未提交） / 0 待审核 / 1 已通过 / 2 已驳回
     */
    public function mine(int $uid): array
    {
        if ($uid <= 0) throw new ValidateException('请先登录');
        $user = Db::name(self::USER)->where('uid', $uid)->field('uid,nickname,phone,customer_type')->find();
        if (!$user) throw new ValidateException('用户不存在');
        $customerType = trim((string)($user['customer_type'] ?? ''));
        $row = Db::name(self::TABLE)->where('uid', $uid)->order('id desc')->find();

        $certified = $customerType !== '';
        $status = $certified ? 1 : ($row ? (int)$row['status'] : -1);
        $statusText = $certified ? '已通过' : (self::STATUS_TEXT[$status] ?? '未认证');
        return [
            'certified' => $certified,
            'customer_type' => $customerType,
            'customer_type_text' => self::CUSTOMER_TYPES[$customerType] ?? ($certified ? '已认证' : ''),
            'status' => $status,
            'status_text' => $statusText,
            'can_submit' => !$certified && $status !== 0,
            'application' => $row ? $this->formatApplication($row) : null,
            'types' => $this->customerTypeOptions(),
            // W2-2：提交必传材料（前端据此渲染两个上传位 + 校验提示）
            'required_images' => [
                ['key' => 'shopfront_image', 'name' => '门头照', 'required' => 1, 'tip' => '需能看清店招与门店实景'],
                ['key' => 'license_image', 'name' => '营业执照', 'required' => 1, 'tip' => '需清晰可辨、在有效期内'],
            ],
            'reject_reasons' => $this->rejectReasons(),
        ];
    }

    /**
     * 平台后台列表（待审优先）
     */
    public function adminList(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::TABLE)->alias('a')->leftJoin(self::USER . ' u', 'u.uid = a.uid');
        if (isset($where['status']) && $where['status'] !== '' && $where['status'] !== null) {
            $query->where('a.status', (int)$where['status']);
        }
        if (!empty($where['customer_type'])) {
            $query->where('a.customer_type', (string)$where['customer_type']);
        }
        $keyword = trim((string)($where['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('a.shop_name', "%{$keyword}%")
                    ->whereOr('a.contact_phone', 'like', "%{$keyword}%")
                    ->whereOr('a.contact_name', 'like', "%{$keyword}%")
                    ->whereOr('u.nickname', 'like', "%{$keyword}%");
                if (ctype_digit($keyword)) $q->whereOr('a.uid', (int)$keyword);
            });
        }
        $count = (int)(clone $query)->count();
        $rows = $query->field('a.*,u.nickname,u.phone AS user_phone,u.customer_type AS user_customer_type')
            ->order('a.status asc,a.id desc')
            ->page(max(1, $page), max(1, $limit))->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $item = $this->formatApplication($row);
            $item['nickname'] = (string)($row['nickname'] ?? '');
            $item['user_phone'] = (string)($row['user_phone'] ?? '');
            $item['user_customer_type'] = (string)($row['user_customer_type'] ?? '');
            $item['user_customer_type_text'] = self::CUSTOMER_TYPES[$item['user_customer_type']] ?? '';
            $list[] = $item;
        }
        return [
            'count' => $count,
            'list' => $list,
            'types' => $this->customerTypeOptions(),
        ];
    }

    /**
     * 平台审核（通过时写 eb_user.customer_type；可覆写客户类型）
     */
    public function adminAudit(int $adminId, int $id, int $status, string $failMsg, string $customerType = '', string $failCode = ''): array
    {
        if (!in_array($status, [1, 2], true)) throw new ValidateException('审核状态无效');
        $failMsg = mb_substr(trim($failMsg), 0, 255);
        if ($status === 2 && $failMsg === '') throw new ValidateException('请填写驳回原因');
        if ($status === 2) {
            // W2-2：驳回原因枚举（不传则归 other，兼容老后台自由文本）
            $failCode = strtolower(trim($failCode));
            if ($failCode === '') $failCode = 'other';
            if (!isset(self::REJECT_REASONS[$failCode])) throw new ValidateException('驳回原因码非法');
        } else {
            $failCode = '';
        }
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if (!$row) throw new ValidateException('申请不存在');
        if ((int)$row['status'] !== 0) throw new ValidateException('该申请不在待审核状态');

        $type = '';
        if ($status === 1) {
            // W2-2 + W3-1：材料缺失禁止通过（门头照 + 营业执照缺一不可）；缺门头照文案点明旧版小程序来源
            $missing = $this->missingMaterials($row);
            if ($missing) {
                throw new ValidateException($this->approveBlockReason($missing, $this->isLegacyMissingShopfront($row) ? 1 : 0));
            }
            $type = $customerType !== '' ? $this->normalizeType($customerType) : (string)$row['customer_type'];
            if ($type === '') throw new ValidateException('请选择客户类型');
        }
        $now = date('Y-m-d H:i:s');
        $uid = (int)$row['uid'];
        // 【S3 店铺码 2026-12-21】认证通过那一刻 → 店铺码绑定生效（同一事务，不追溯扫码时刻）
        $shopBindActivation = null;
        Db::transaction(function () use ($adminId, $id, $status, $failMsg, $failCode, $type, $uid, $now, $row, &$shopBindActivation) {
            if ($status === 1) {
                Db::name(self::USER)->where('uid', $uid)->update(['customer_type' => $type]);
                // S3：同一事务内激活该买家待生效的店铺码绑定（无待生效记录返回 null，不报错）
                $shopBindActivation = app()->make(ProfitShopBindRepository::class)->activateOnCertPass($uid, $now);
            }
            Db::name(self::TABLE)->where('id', $id)->update([
                'status' => $status,
                'fail_msg' => $status === 2 ? $failMsg : '',
                'fail_code' => $status === 2 ? $failCode : '',
                'customer_type' => $status === 1 ? $type : (string)$row['customer_type'],
                'audit_uid' => $adminId,
                'audit_time' => $now,
                'update_time' => $now,
            ]);
        });
        $this->notify($uid, $status, $type, $failMsg);
        return [
            'id' => $id,
            'uid' => $uid,
            'status' => $status,
            'customer_type' => $type,
            'shop_bind' => $shopBindActivation,
            'fail_code' => $failCode,
            'fail_code_text' => self::REJECT_REASONS[$failCode] ?? '',
        ];
    }

    /**
     * 批量审核：逐条走 adminAudit，单条失败不阻断其余
     */
    public function adminBatchAudit(int $adminId, array $ids, int $status, string $failMsg, string $failCode = ''): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) throw new ValidateException('请选择申请');
        $success = [];
        $failed = [];
        foreach ($ids as $id) {
            try {
                $this->adminAudit($adminId, $id, $status, $failMsg, '', $failCode);
                $success[] = $id;
            } catch (\Throwable $e) {
                $failed[] = ['id' => $id, 'message' => $e->getMessage()];
            }
        }
        return ['total' => count($ids), 'success' => $success, 'failed' => $failed];
    }

    /**
     * 人工定档（存量用户无申请时直接指定客户类型，对应后台「人工定档」）
     */
    public function setCustomerType(int $adminId, int $uid, string $customerType): array
    {
        if ($uid <= 0) throw new ValidateException('缺少用户ID');
        $type = $this->normalizeType($customerType);
        if ($type === '') throw new ValidateException('请选择客户类型');
        $user = Db::name(self::USER)->where('uid', $uid)->field('uid,customer_type')->find();
        if (!$user) throw new ValidateException('用户不存在');
        $old = (string)($user['customer_type'] ?? '');
        $now = date('Y-m-d H:i:s');
        // 【S3 店铺码 2026-12-21】人工定档同样视为「认证通过」→ 同事务激活待生效绑定
        $shopBindActivation = null;
        Db::transaction(function () use ($adminId, $uid, $type, $now, &$shopBindActivation) {
            Db::name(self::USER)->where('uid', $uid)->update(['customer_type' => $type]);
            $shopBindActivation = app()->make(ProfitShopBindRepository::class)->activateOnCertPass($uid, $now);
            // 若存在待审申请，一并置为已通过，避免买家端停在「待审核」
            Db::name(self::TABLE)->where('uid', $uid)->where('status', 0)->update([
                'status' => 1,
                'customer_type' => $type,
                'fail_msg' => '',
                'audit_uid' => $adminId,
                'audit_time' => $now,
                'update_time' => $now,
            ]);
        });
        $this->notify($uid, 1, $type, '');
        return ['uid' => $uid, 'old_customer_type' => $old, 'customer_type' => $type, 'shop_bind' => $shopBindActivation];
    }

    // ---------------------------------------------------------------- helpers

    private function normalizeType(string $type): string
    {
        $type = strtolower(trim($type));
        if (isset(self::CUSTOMER_TYPE_ALIAS[$type])) $type = self::CUSTOMER_TYPE_ALIAS[$type];
        return isset(self::CUSTOMER_TYPES[$type]) ? $type : '';
    }

    private function formatApplication(array $row): array
    {
        $type = (string)($row['customer_type'] ?? '');
        $shopfront = (string)($row['shopfront_image'] ?? '');
        $license = (string)($row['license_image'] ?? '');
        $status = (int)($row['status'] ?? 0);
        $failCode = (string)($row['fail_code'] ?? '');
        $missing = [];
        if ($shopfront === '') $missing[] = '门头照';
        if ($license === '') $missing[] = '营业执照';
        // W3-1：旧客户端提交标记（提交端放行时写入 MATERIAL_MISSING）；存量历史数据（status=1 空图）单独展示占位
        $legacyClient = $shopfront === '' && $failCode === self::FAIL_CODE_MATERIAL_MISSING ? 1 : 0;
        $shopfrontDisplay = $shopfront;
        if ($shopfront === '') {
            if ($legacyClient) {
                $shopfrontDisplay = '未提供（旧版小程序提交，待补充）';
            } elseif ($failCode === 'shopfront_missing') {
                $shopfrontDisplay = '未提供（已驳回：门头照缺失）';
            } else {
                $shopfrontDisplay = self::LEGACY_IMAGE_DISPLAY;
            }
        }
        return [
            'id' => (int)($row['id'] ?? 0),
            'uid' => (int)($row['uid'] ?? 0),
            'shop_name' => (string)($row['shop_name'] ?? ''),
            'customer_type' => $type,
            'customer_type_text' => self::CUSTOMER_TYPES[$type] ?? '',
            // W2-2：两张凭证图（审核员对照看真伪）；W3-1：空图不报错，用 *_display 展示占位文案
            'shopfront_image' => $shopfront,
            'shopfront_image_display' => $shopfrontDisplay,
            'license_image' => $license,
            'license_image_display' => $license !== '' ? $license : self::LEGACY_IMAGE_DISPLAY,
            'images' => [
                'shopfront_image' => $shopfront,
                'license_image' => $license,
                'both_uploaded' => ($shopfront !== '' && $license !== '') ? 1 : 0,
            ],
            'material_complete' => $missing ? 0 : 1,
            'material_missing' => $missing,
            // W3-1：旧客户端提交 / 通过前的硬闸门（前端据 can_approve=0 置灰「通过」按钮，后端另有硬校验）
            'legacy_client' => $legacyClient,
            'can_approve' => ($status === 0 && !$missing) ? 1 : 0,
            'approve_block_reason' => ($status === 0 && $missing) ? $this->approveBlockReason($missing, $legacyClient) : null,
            'contact_name' => (string)($row['contact_name'] ?? ''),
            'contact_phone' => (string)($row['contact_phone'] ?? ''),
            'region' => (string)($row['region'] ?? ''),
            'status' => $status,
            'status_text' => self::STATUS_TEXT[$status] ?? '未知',
            'fail_msg' => (string)($row['fail_msg'] ?? ''),
            'fail_code' => $failCode,
            'fail_code_text' => $this->failCodeText($failCode),
            'audit_uid' => (int)($row['audit_uid'] ?? 0),
            'audit_time' => (string)($row['audit_time'] ?? ''),
            'create_time' => (string)($row['create_time'] ?? ''),
        ];
    }

    /** W3-1：该申请是否为「旧版小程序提交且缺门头照」（提交端标记 fail_code=MATERIAL_MISSING） */
    public function isLegacyMissingShopfront(array $row): bool
    {
        return trim((string)($row['shopfront_image'] ?? '')) === ''
            && (string)($row['fail_code'] ?? '') === self::FAIL_CODE_MATERIAL_MISSING;
    }

    /**
     * W3-1：审核端「禁止通过」的统一文案（adminAudit 抛错 / V6 列表 approve_block_reason / V6 decide 错误体共用）
     * @param string[] $missing 缺失材料中文名
     */
    public function approveBlockReason(array $missing, int $legacyClient = 0): string
    {
        if (!$missing) return '';
        if (in_array('门头照', $missing, true)) {
            if (count($missing) === 1) return self::GATE_SHOPFRONT_MISSING_MSG;
            return '材料缺失，禁止通过：缺少' . implode('、', $missing)
                . '；其中门头照' . ($legacyClient ? '系旧版小程序提交缺失' : '为历史数据缺失')
                . '，请让商户更新小程序后重新提交或由平台代传';
        }
        return '材料缺失，禁止通过：缺少' . implode('、', $missing) . '，请驳回并要求买家补齐';
    }

    /** W3-1：fail_code → 展示文案（审核端驳回枚举 + 系统标记码 MATERIAL_MISSING） */
    public function failCodeText(string $code): string
    {
        if ($code === '') return '';
        return self::REJECT_REASONS[$code] ?? self::FAIL_CODE_TEXT[$code] ?? '';
    }

    /** 驳回原因枚举（后台下拉 / 前端展示共用） */
    public function rejectReasons(): array
    {
        $out = [];
        foreach (self::REJECT_REASONS as $code => $text) {
            $out[] = ['code' => $code, 'text' => $text];
        }
        return $out;
    }

    /** 材料缺失清单（W2-2：门头照/营业执照缺一即缺） */
    public function missingMaterials(array $row): array
    {
        $missing = [];
        if (trim((string)($row['shopfront_image'] ?? '')) === '') $missing[] = '门头照';
        if (trim((string)($row['license_image'] ?? '')) === '') $missing[] = '营业执照';
        return $missing;
    }

    /** 凭证图地址校验：非空 + 长度 + 只允许 http(s)/站内相对路径（挡住 data:/javascript: 等） */
    private function assertImageUrl(string $raw, string $field, string $failMessage): string
    {
        $url = mb_substr(trim($raw), 0, 255);
        if ($url === '') throw new ValidateException($failMessage);
        if (!$this->isSafeImageUrl($url)) throw new ValidateException('图片地址不合法，请重新上传');
        return $url;
    }

    private function isSafeImageUrl(string $url): bool
    {
        if ($url === '') return false;
        if (preg_match('#^(https?://|/)#i', $url)) return true;
        return false;
    }

    /** 审核结果站内信（失败不阻断审核） */
    private function notify(int $uid, int $status, string $customerType, string $failMsg): void
    {
        try {
            $typeText = self::CUSTOMER_TYPES[$customerType] ?? '已认证';
            if ($status === 1) {
                $title = '采购资质认证通过';
                $content = '你的采购资质已通过认证（客户类型：' . $typeText . '），登录后即可查看对应档位价。';
            } else {
                $title = '采购资质认证被驳回';
                $content = '驳回原因：' . ($failMsg !== '' ? $failMsg : '资料不完整') . '，请修改后重新提交。';
            }
            app()->make(NoticeRepository::class)->add($uid, 'audit', $title, $content, '/pages/meishida-buyer/buyer-cert');
        } catch (\Throwable $e) {
            // 留痕失败不阻断业务
        }
    }
}
