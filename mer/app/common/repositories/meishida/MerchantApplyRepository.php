<?php
// +----------------------------------------------------------------------
// | 每食达二开：商家入驻申请与审核（B5）
// | 主表复用 eb_merchant_intention；扩展表 eb_meishida_merchant_apply_ext
// | 审核通过：createMerchant（随机密码，不发原生弱密码短信）
// |           + merchant_ext（cert_level=1）+ merchant_staff（role=1）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\repositories\system\config\ConfigValueRepository;
use app\common\repositories\system\merchant\MerchantCategoryRepository;
use app\common\repositories\system\merchant\MerchantRepository;
use app\common\repositories\system\merchant\MerchantTypeRepository;
use app\common\services\meishida\MerchantUidBindService;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class MerchantApplyRepository
{
    const INTENTION = 'merchant_intention';
    const EXT = 'meishida_merchant_apply_ext';

    public function create(int $uid, array $payload): array
    {
        $data = $this->validatePayload($uid, $payload);
        return Db::transaction(function () use ($uid, $data) {
            $id = (int)Db::name(self::INTENTION)->insertGetId([
                'uid' => $uid,
                'phone' => $data['phone'],
                'mer_name' => $data['mer_name'],
                'name' => $data['name'],
                'create_time' => date('Y-m-d H:i:s'),
                'status' => 0,
                'fail_msg' => '',
                'is_del' => 0,
                'mark' => $data['remark'],
                'mer_id' => 0,
                'images' => implode(',', $data['images']),
                'merchant_category_id' => $data['merchant_category_id'],
                'mer_type_id' => $data['mer_type_id'],
                'circle_id' => $data['circle_id'],
                'business_id' => $data['business_id'],
                'platform_category' => json_encode($data['platform_category'], JSON_UNESCAPED_UNICODE),
                'mer_product_type' => json_encode($data['mer_product_type'], JSON_UNESCAPED_UNICODE),
            ]);
            $this->saveExt($id, $uid, $data);
            return ['mer_intention_id' => $id, 'status' => 0];
        });
    }

    public function update(int $uid, int $id, array $payload): array
    {
        $intention = Db::name(self::INTENTION)
            ->where('mer_intention_id', $id)->where('uid', $uid)->where('is_del', 0)->find();
        if (!$intention) throw new ValidateException('申请不存在');
        if ((int)$intention['status'] === 1) throw new ValidateException('已通过，不能修改');
        $data = $this->validatePayload($uid, $payload, $id);
        Db::transaction(function () use ($id, $uid, $data) {
            Db::name(self::INTENTION)->where('mer_intention_id', $id)->update([
                'phone' => $data['phone'],
                'mer_name' => $data['mer_name'],
                'name' => $data['name'],
                'create_time' => date('Y-m-d H:i:s'),
                'status' => 0,
                'fail_msg' => '',
                'mark' => $data['remark'],
                'images' => implode(',', $data['images']),
                'merchant_category_id' => $data['merchant_category_id'],
                'mer_type_id' => $data['mer_type_id'],
                'circle_id' => $data['circle_id'],
                'business_id' => $data['business_id'],
                'platform_category' => json_encode($data['platform_category'], JSON_UNESCAPED_UNICODE),
                'mer_product_type' => json_encode($data['mer_product_type'], JSON_UNESCAPED_UNICODE),
            ]);
            $this->saveExt($id, $uid, $data);
        });
        return ['mer_intention_id' => $id, 'status' => 0];
    }

    public function mine(int $uid): array
    {
        $rows = Db::name(self::INTENTION)->where('uid', $uid)->where('is_del', 0)
            ->order('mer_intention_id desc')->select()->toArray();
        $ids = array_column($rows, 'mer_intention_id');
        $exts = $ids ? Db::name(self::EXT)->whereIn('mer_intention_id', $ids)->select()->toArray() : [];
        $map = [];
        foreach ($exts as $ext) $map[(int)$ext['mer_intention_id']] = $ext;
        foreach ($rows as &$row) {
            $ext = $map[(int)$row['mer_intention_id']] ?? [];
            $row['images'] = $row['images'] ? explode(',', (string)$row['images']) : [];
            $row['subject_type'] = (int)($ext['subject_type'] ?? 2);
            $row['apply_level'] = (int)($ext['apply_level'] ?? 1);
            $row['address'] = $ext['address'] ?? '';
            $row['status_text'] = (int)$row['status'] === 1 ? '已通过' : ((int)$row['status'] === 2 ? '已驳回' : '待审核');
            unset($row['mark']);
        }
        unset($row);
        return ['count' => count($rows), 'list' => $rows];
    }

    public function detail(int $uid, int $id): array
    {
        $row = Db::name(self::INTENTION)->where('mer_intention_id', $id)
            ->where('uid', $uid)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('申请不存在');
        $ext = Db::name(self::EXT)->where('mer_intention_id', $id)->find() ?: [];
        $row['images'] = $row['images'] ? explode(',', (string)$row['images']) : [];
        $row['platform_category'] = $this->decodeJson($row['platform_category'] ?? '');
        $row['mer_product_type'] = $this->decodeJson($row['mer_product_type'] ?? '');
        $row['subject_type'] = (int)($ext['subject_type'] ?? 2);
        $row['apply_level'] = (int)($ext['apply_level'] ?? 1);
        $row['license_no'] = $ext['license_no'] ?? '';
        $row['address'] = $ext['address'] ?? '';
        $row['docs'] = $this->decodeJson($ext['docs'] ?? '');
        $row['remark'] = $ext['remark'] ?? '';
        $row['status_text'] = (int)$row['status'] === 1 ? '已通过' : ((int)$row['status'] === 2 ? '已驳回' : '待审核');
        unset($row['mark']);
        return $row;
    }

    public function approve(int $intentionId): array
    {
        return Db::transaction(function () use ($intentionId) {
            $intention = Db::name(self::INTENTION)->where('mer_intention_id', $intentionId)
                ->where('is_del', 0)->find();
            if (!$intention) throw new ValidateException('申请不存在');
            if ((int)$intention['status'] !== 0) throw new ValidateException('当前状态不能审核');
            $ext = Db::name(self::EXT)->where('mer_intention_id', $intentionId)->find() ?: [];
            // D-439：随机初始密码仅随审核结果返回一次，由审核员安全转交商家
            $password = bin2hex(random_bytes(8));

            $merData = [
                'mer_name' => $intention['mer_name'],
                'mer_phone' => $intention['phone'],
                'mer_account' => $intention['phone'],
                'category_id' => (int)$intention['merchant_category_id'],
                'type_id' => (int)$intention['mer_type_id'],
                'real_name' => $intention['name'],
                'region_id' => (int)($intention['circle_id'] ?? 0),
                'business_id' => (int)($intention['business_id'] ?? 0),
                'status' => 1,
                'mer_state' => 1,
                'is_audit' => 1,
                'is_bro_room' => 0,
                'is_bro_goods' => 0,
                'mer_password' => $password,
                'mer_info' => '',
                'mer_keyword' => '',
                'mer_avatar' => '',
                'mer_banner' => '',
                'mini_banner' => '',
                'mer_address' => (string)($ext['address'] ?? ''),
            ];
            $merchant = app()->make(MerchantRepository::class)->createMerchant($merData);
            $merId = (int)$merchant->mer_id;
            if (!empty($intention['images'])) {
                app()->make(ConfigValueRepository::class)
                    ->setFormData(['mer_certificate' => $intention['images']], $merId);
            }

            Db::name(self::INTENTION)->where('mer_intention_id', $intentionId)->update([
                'status' => 1,
                'fail_msg' => '',
                'mer_id' => $merId,
            ]);

            $extRow = [
                'subject_type' => (int)($ext['subject_type'] ?? 2),
                'cert_level' => 1,
                'cert_verified_at' => time(),
                'site_verified' => 0,
                'vip_flag' => 0,
                'selling_point_limit' => 4,
            ];
            $exists = Db::name('meishida_merchant_ext')->where('mer_id', $merId)->find();
            if ($exists) Db::name('meishida_merchant_ext')->where('mer_id', $merId)->update($extRow);
            else {
                $extRow['mer_id'] = $merId;
                Db::name('meishida_merchant_ext')->insert($extRow);
            }

            $staff = Db::name('meishida_merchant_staff')
                ->where('mer_id', $merId)->where('uid', (int)$intention['uid'])->find();
            if ($staff) {
                Db::name('meishida_merchant_staff')->where('id', $staff['id'])->update(['role' => 1, 'is_del' => 0]);
            } else {
                Db::name('meishida_merchant_staff')->insert([
                    'mer_id' => $merId,
                    'uid' => (int)$intention['uid'],
                    'role' => 1,
                    'is_del' => 0,
                    'create_time' => time(),
                ]);
            }

            // +----------------------------------------------------------
            // | V5.9 商户身份打通（改造点 ①）：入驻审核通过的唯一写库点。
            // | 在同一个事务里把「申请人 uid」变成「这家店的店主 + PC 后台账号」：
            // |   · staff：role=1（保留兼容）+ role_key=owner + is_owner=1
            // |   · merchant_admin：复用/新建该 (uid,mer_id) 的 PC 账号并写 uid
            // | 失败必须抛出 → 整个事务回滚，绝不出现「有店没店主 / 没 PC 账号」的半成品。
            // +----------------------------------------------------------
            try {
                app()->make(MerchantUidBindService::class)->onMerchantApproved(
                    $merId,
                    (int)$intention['uid'],
                    (string)$intention['phone'],
                    [
                        'scene'    => MerchantUidBindService::SCENE_APPLY,
                        'mer_name' => (string)$intention['mer_name'],
                        'operator' => 'merchant_apply.approve',
                    ]
                );
            } catch (\Throwable $e) {
                Log::warning('[v59.identity] bind on approve failed: ' . $e->getMessage());
                throw new ValidateException('开通品牌失败（身份绑定）：' . $e->getMessage());
            }

            app()->make(MerchantNoticeRepository::class)->push(
                (int)$intention['uid'],
                $merId,
                'apply',
                '入驻申请已通过',
                '「' . $intention['mer_name'] . '」已开店，品牌账号为申请手机号，初始密码请联系平台审核员获取。'
            );

            return [
                'mer_intention_id' => $intentionId,
                'mer_id' => $merId,
                'mer_account' => (string)$intention['phone'],
                'mer_password' => $password,
            ];
        });
    }

    public function reject(int $intentionId, string $failMsg): array
    {
        $intention = Db::name(self::INTENTION)->where('mer_intention_id', $intentionId)
            ->where('is_del', 0)->find();
        if (!$intention) throw new ValidateException('申请不存在');
        if ((int)$intention['status'] !== 0) throw new ValidateException('当前状态不能审核');
        $failMsg = trim($failMsg) ?: '资料不符合要求，请修改后重新提交';
        Db::name(self::INTENTION)->where('mer_intention_id', $intentionId)->update([
            'status' => 2,
            'fail_msg' => $failMsg,
        ]);
        app()->make(MerchantNoticeRepository::class)->push(
            (int)$intention['uid'],
            0,
            'apply',
            '入驻申请被驳回',
            $failMsg
        );
        return ['mer_intention_id' => $intentionId, 'status' => 2];
    }

    private function validatePayload(int $uid, array $payload, int $ignoreIntentionId = 0): array
    {
        $phone = trim((string)($payload['phone'] ?? ''));
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) throw new ValidateException('请输入正确的手机号');
        $merName = trim((string)($payload['mer_name'] ?? ''));
        if ($merName === '' || mb_strlen($merName) > 32) throw new ValidateException('请填写品牌名称（32 字以内）');
        $name = trim((string)($payload['name'] ?? ''));
        if ($name === '') throw new ValidateException('请填写联系人姓名');
        $cateId = (int)($payload['merchant_category_id'] ?? 0);
        if ($cateId <= 0 || !app()->make(MerchantCategoryRepository::class)->exists($cateId)) {
            throw new ValidateException('品牌分类不存在');
        }
        $typeId = (int)($payload['mer_type_id'] ?? 0);
        if ($typeId > 0 && !app()->make(MerchantTypeRepository::class)->exists($typeId)) {
            throw new ValidateException('店铺类型不存在');
        }
        $images = is_array($payload['images'] ?? null) ? array_values(array_filter(array_map('strval', $payload['images']))) : [];
        if (!$images) throw new ValidateException('请上传营业执照等资质图片');
        $subjectType = (int)($payload['subject_type'] ?? 2);
        if (!in_array($subjectType, [1, 2], true)) throw new ValidateException('主体类型错误');

        if (Db::name('merchant')->where('mer_phone', $phone)->where('is_del', 0)->count()) {
            throw new ValidateException('手机号已存在，不可申请');
        }
        if (Db::name('merchant')->where('mer_name', $merName)->where('is_del', 0)->count()) {
            throw new ValidateException('品牌名称已存在，不可申请');
        }
        if (Db::name('merchant_admin')->where('account', $phone)->count()) {
            throw new ValidateException('手机号已是品牌管理员');
        }
        if (Db::name('meishida_merchant_staff')->where('uid', $uid)->where('is_del', 0)->count()) {
            throw new ValidateException('您已是品牌员工，不可重复申请');
        }
        $active = Db::name(self::INTENTION)->where('uid', $uid)->where('is_del', 0)
            ->whereIn('status', [0, 1]);
        if ($ignoreIntentionId > 0) $active->where('mer_intention_id', '<>', $ignoreIntentionId);
        if ($active->count()) throw new ValidateException('已有待审核或已通过的入驻申请');

        return [
            'phone' => $phone,
            'mer_name' => $merName,
            'name' => $name,
            'merchant_category_id' => $cateId,
            'mer_type_id' => $typeId,
            'circle_id' => (int)($payload['circle_id'] ?? 0),
            'business_id' => (int)($payload['business_id'] ?? 0),
            'images' => $images,
            'subject_type' => $subjectType,
            'apply_level' => max(1, min(4, (int)($payload['apply_level'] ?? 1))),
            'license_no' => trim((string)($payload['license_no'] ?? '')),
            'address' => trim((string)($payload['address'] ?? '')),
            'docs' => is_array($payload['docs'] ?? null) ? $payload['docs'] : [],
            'remark' => trim((string)($payload['remark'] ?? '')),
            'platform_category' => is_array($payload['platform_category'] ?? null) ? $payload['platform_category'] : [],
            'mer_product_type' => is_array($payload['mer_product_type'] ?? null) ? $payload['mer_product_type'] : [],
        ];
    }

    private function saveExt(int $intentionId, int $uid, array $data): void
    {
        $row = [
            'uid' => $uid,
            'subject_type' => $data['subject_type'],
            'apply_level' => $data['apply_level'],
            'license_no' => $data['license_no'],
            'address' => $data['address'],
            'docs' => json_encode($data['docs'], JSON_UNESCAPED_UNICODE),
            'remark' => $data['remark'],
        ];
        $exists = Db::name(self::EXT)->where('mer_intention_id', $intentionId)->find();
        if ($exists) {
            Db::name(self::EXT)->where('mer_intention_id', $intentionId)->update($row);
        } else {
            $row['mer_intention_id'] = $intentionId;
            Db::name(self::EXT)->insert($row);
        }
    }

    private function decodeJson($value)
    {
        if (!is_string($value) || $value === '') return [];
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }
}
