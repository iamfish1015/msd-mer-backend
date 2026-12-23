<?php
// +----------------------------------------------------------------------
// | 每食达二开：D-776 公测商家资料收集（公开表单）
// | 路由：POST /api/meishida/beta-apply/{submit,upload}
// | 说明：join.simadongpin.com 表单提交入口；数据入 eb_meishida_beta_apply；
// |       P1 起 submit 必须携带 join_token，手机号须与登录账号一致，写入 uid；
// |       images=品牌/资质/工厂实拍（≤30）；products=商品清单 JSON（≤50）；
// |       同 IP 5 分钟内提交限 3 次、上传限 60 张；图片仅接受自家域名 URL。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use crmeb\basic\BaseController;
use crmeb\services\UploadService;
use app\common\repositories\meishida\MerchantApplyRepository;
use app\common\repositories\meishida\MerchantContactRepository;
use app\common\repositories\meishida\MerchantNoticeRepository;
use app\common\services\meishida\JoinAiService;
use app\common\services\meishida\JoinNotifyService;
use app\common\services\meishida\JoinAdminAuthService;
use app\common\services\meishida\JoinQualificationService;
use app\common\services\meishida\JoinReviewService;
use app\common\services\meishida\JoinRuleService;
use app\common\services\meishida\JoinTokenService;
use app\common\services\meishida\LicenseConsistencyService;
use app\common\services\meishida\NoticeCenterService;
use think\App;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

class BetaApplyController extends BaseController
{
    private $admin = [];
    private $adminToken = '';

    // D-776 公开图片上传（仅表单用）：同 IP 5 分钟限 60 张
    public function upload($field = 'file')
    {
        $ip = (string)($this->request->ip() ?? '0.0.0.0');
        $key = 'msd_beta_up_' . md5($ip);
        if ((int)Cache::get($key, 0) >= 60) {
            return app('json')->fail('上传太频繁，请稍后再试');
        }
        $file = $this->request->file($field);
        if (!$file) {
            return app('json')->fail('请上传图片');
        }
        $file = is_array($file) ? $file[0] : $file;
        validate(["$field|图片" => [
            'fileSize' => config('upload.filesize'),
            'fileExt' => 'jpg,jpeg,png,bmp,gif',
            'fileMime' => 'image/jpeg,image/png,image/gif,application/octet-stream'
        ]])->check([$field => $file]);
        $upload = UploadService::create();
        $info = $upload->to('def')->move($field);
        if ($info === false) {
            return app('json')->fail($upload->getError());
        }
        $res = $upload->getUploadInfo();
        $res['dir'] = tidy_url($res['dir']);
        Cache::set($key, (int)Cache::get($key, 0) + 1, 300);
        return app('json')->success('上传成功', ['path' => $res['dir']]);
    }

    // 图片 URL 过滤 + 白名单校验；返回 [cleanList, error|null]
    private function cleanImages($list, int $max, string $label)
    {
        $list = is_array($list) ? $list : [];
        $list = array_values(array_filter(array_map(function ($u) {
            return is_string($u) ? trim($u) : '';
        }, $list), function ($u) {
            return $u !== '';
        }));
        if (count($list) > $max) {
            return [null, $label . '最多 ' . $max . ' 张'];
        }
        foreach ($list as $u) {
            $host = (string)parse_url($u, PHP_URL_HOST);
            if (!preg_match('/\.simadongpin\.com$/', $host)) {
                return [null, $label . '地址不合法，请重新上传'];
            }
        }
        return [$list, null];
    }

    private function num($v, float $default = 0)
    {
        $v = trim((string)$v);
        return $v === '' ? $default : (float)$v;
    }

    private function cleanSites($raw): array
    {
        if (!is_array($raw)) return [];
        if (count($raw) > 10) throw new ValidateException('场地最多 10 个');
        $types = ['store', 'cold', 'shop', 'factory'];
        $sites = [];
        foreach (array_values($raw) as $i => $s) {
            if (!is_array($s)) continue;
            $type = trim((string)($s['site_type'] ?? ''));
            if (!in_array($type, $types, true)) {
                throw new ValidateException('第 ' . ($i + 1) . ' 个场地类型不正确');
            }
            $lng = $this->num($s['lng'] ?? 0);
            $lat = $this->num($s['lat'] ?? 0);
            if (($lng != 0 || $lat != 0) && ($lng < 73 || $lng > 136 || $lat < 3 || $lat > 54)) {
                throw new ValidateException('第 ' . ($i + 1) . ' 个场地坐标超出范围');
            }
            $sites[] = [
                'site_type' => $type,
                'site_name' => mb_substr(trim((string)($s['site_name'] ?? '')), 0, 60),
                'province' => mb_substr(trim((string)($s['province'] ?? '')), 0, 30),
                'city' => mb_substr(trim((string)($s['city'] ?? '')), 0, 30),
                'district' => mb_substr(trim((string)($s['district'] ?? '')), 0, 30),
                'address' => mb_substr(trim((string)($s['address'] ?? '')), 0, 255),
                'lng' => round($lng, 6),
                'lat' => round($lat, 6),
                'area' => mb_substr(trim((string)($s['area'] ?? '')), 0, 60),
                'capacity' => mb_substr(trim((string)($s['capacity'] ?? '')), 0, 60),
                'visitable' => (int)($s['visitable'] ?? 0) === 1 ? 1 : 0,
                'remark' => mb_substr(trim((string)($s['remark'] ?? '')), 0, 255),
            ];
        }
        return $sites;
    }

    private function cleanProfile($raw): array
    {
        $p = is_array($raw) ? $raw : [];
        $settlement = trim((string)($p['settlement'] ?? ''));
        if (!in_array($settlement, ['现结', '账期', '平台代销', '其他', ''], true)) {
            $settlement = '';
        }
        $delivery = [];
        if (is_array($p['delivery'] ?? null)) {
            foreach ($p['delivery'] as $d) {
                $d = trim((string)$d);
                if (in_array($d, ['全国物流', '同城配送', '自配送'], true) && !in_array($d, $delivery, true)) {
                    $delivery[] = $d;
                }
            }
        }
        // 期望上线时间：固定选项；兼容历史 YYYY-MM-DD；选“其他”必须说明原因
        $launchTime = trim((string)($p['launch_time'] ?? ''));
        $launchOptions = ['越快越好', '7天内', '半个月内', '1个月内', '其他'];
        if ($launchTime !== '' && !in_array($launchTime, $launchOptions, true)
            && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $launchTime)) {
            $launchTime = '';
        }
        $launchNote = mb_substr(trim((string)($p['launch_time_note'] ?? '')), 0, 200);
        if ($launchTime !== '其他') $launchNote = '';
        if ($launchTime === '其他' && $launchNote === '') {
            throw new ValidateException('请说明其他上线时间的原因');
        }
        // 财税信息：对公户、微信/支付宝收款码、开票信息
        $f = is_array($p['finance'] ?? null) ? $p['finance'] : [];
        [$wxQr, $wxErr] = $this->cleanImages($f['wechat_qr'] ?? [], 1, '微信收款码');
        if ($wxErr) throw new ValidateException($wxErr);
        [$aliQr, $aliErr] = $this->cleanImages($f['alipay_qr'] ?? [], 1, '支付宝收款码');
        if ($aliErr) throw new ValidateException($aliErr);
        $pick = function (string $key, array $allowed) use ($f): string {
            $v = trim((string)($f[$key] ?? ''));
            return in_array($v, $allowed, true) ? $v : '';
        };
        $text = function (string $key, int $max) use ($f): string {
            return mb_substr(trim((string)($f[$key] ?? '')), 0, $max);
        };
        $invoiceType = $pick('invoice_type', ['增值税专用发票', '增值税普通发票', '暂不开票']);
        $finance = [
            'bank_name' => $text('bank_name', 60),
            'bank_branch' => $text('bank_branch', 60),
            'bank_sub_branch' => $text('bank_sub_branch', 60),
            'bank_account' => mb_substr(preg_replace('/\s+/', '', trim((string)($f['bank_account'] ?? ''))), 0, 40),
            'bank_code' => $text('bank_code', 30),
            'wechat_qr' => $wxQr,
            'alipay_qr' => $aliQr,
            'invoice_type' => $invoiceType,
            'taxpayer_type' => $pick('taxpayer_type', ['一般纳税人', '小规模纳税人', '未登记']),
            'invoice_title' => $text('invoice_title', 80),
            'tax_no' => $text('tax_no', 40),
            'invoice_address' => $text('invoice_address', 120),
            'invoice_phone' => $text('invoice_phone', 30),
            'invoice_bank' => $text('invoice_bank', 60),
            'invoice_account' => $text('invoice_account', 40),
            'invoice_email' => $text('invoice_email', 80),
        ];
        return [
            'license_name' => mb_substr(trim((string)($p['license_name'] ?? '')), 0, 80),
            'credit_code' => mb_substr(trim((string)($p['credit_code'] ?? '')), 0, 30),
            'trademark_name' => mb_substr(trim((string)($p['trademark_name'] ?? '')), 0, 60),
            'advantages' => mb_substr(trim((string)($p['advantages'] ?? '')), 0, 500),
            'cold_chain' => mb_substr(trim((string)($p['cold_chain'] ?? '')), 0, 255),
            'settlement' => $settlement,
            'invoice' => in_array($invoiceType, ['增值税专用发票', '增值税普通发票'], true) ? 1 : 0,
            'delivery' => $delivery,
            'operation' => mb_substr(trim((string)($p['operation'] ?? '')), 0, 300),
            'launch_time' => mb_substr($launchTime, 0, 20),
            'launch_time_note' => $launchNote,
            'finance' => $finance,
        ];
    }

    /**
     * 小程序：我的入驻申请状态（按 uid）
     * 2026-12-12 P0-13：补 status=3「需补件」文案，并回传三阶段/退回明细，供小程序入驻进度页使用
     * 2026-12-13 B1：补 status=4「已驳回」+ reject_reason/reject_time（平台受理台驳回结果商户端可见）
     *   DDL 未部署时自动降级为旧字段查询（SELECT 未知列会抛异常），不阻断进度页
     */
    public function mine()
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) return app('json')->fail('请先登录');
        $baseField = 'id,mer_name,status,mer_id,completeness,quality_score,quality_grade,create_time,submit_time,review_time,'
            . 'apply_stage,stage1_done,stage2_done,return_stage,return_reason,return_items_json,return_time,'
            . 'resubmit_count,product_state,deposit_state';
        try {
            $list = Db::name('meishida_beta_apply')->where('uid', $uid)->where('is_del', 0)
                ->field($baseField . ',reject_reason,reject_time')
                ->order('id desc')->limit(5)->select()->toArray();
        } catch (\Throwable $e) {
            $list = Db::name('meishida_beta_apply')->where('uid', $uid)->where('is_del', 0)
                ->field($baseField)
                ->order('id desc')->limit(5)->select()->toArray();
        }
        $statusText = [0 => '待审核', 1 => '跟进中', 2 => '已通过', 3 => '需补件', 4 => '已驳回'];
        foreach ($list as &$row) {
            $status = (int)$row['status'];
            $row['status_text'] = $statusText[$status] ?? '待审核';
            $row['apply_stage'] = (int)($row['apply_stage'] ?? 1);
            $row['stage1_done'] = (int)($row['stage1_done'] ?? 0);
            $row['stage2_done'] = (int)($row['stage2_done'] ?? 0);
            $row['return_stage'] = (int)($row['return_stage'] ?? 0);
            $row['resubmit_count'] = (int)($row['resubmit_count'] ?? 0);
            $row['return_items'] = json_decode((string)($row['return_items_json'] ?? '[]'), true) ?: [];
            unset($row['return_items_json']);
            $row['reject_reason'] = (string)($row['reject_reason'] ?? '');
            $row['reject_time'] = (string)($row['reject_time'] ?? '');
            // 需补件/已驳回 → 可补件或重新提交；已通过不可再提
            $row['can_resubmit'] = in_array($status, [3, 4], true);
        }
        unset($row);
        return app('json')->success(['list' => $list]);
    }

    public function submit()
    {
        $data = $this->request->post();

        // 必填校验
        $merName = trim((string)($data['mer_name'] ?? ''));
        $name = trim((string)($data['contact_name'] ?? ''));
        $phone = trim((string)($data['phone'] ?? ''));
        $merType = JoinRuleService::normalizeMerType((string)($data['mer_type'] ?? ''));
        if ($merName === '' || $name === '' || $phone === '') {
            return app('json')->fail('请填写店铺名、联系人和手机号');
        }
        if (!preg_match('/^1\d{10}$/', $phone)) {
            return app('json')->fail('手机号格式不正确');
        }

        // P1 账号贯通：必须携带 join_token，手机号必须与登录账号一致
        $joinToken = trim((string)($this->request->header('x-join-token', '') ?: ($data['join_token'] ?? '')));
        try {
            $auth = app()->make(JoinTokenService::class)->resolve($joinToken);
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
        if ((string)$auth['phone'] !== $phone) {
            return app('json')->fail('手机号与登录账号不一致，请重新登录');
        }

        // 限频：同 IP 5 分钟最多 3 次
        $ip = (string)($this->request->ip() ?? '0.0.0.0');
        $key = 'msd_beta_apply_' . md5($ip);
        $count = (int)Cache::get($key, 0);
        if ($count >= 3) {
            return app('json')->fail('提交太频繁，请稍后再试');
        }

        // 买家可见联系方式（店铺页/聊天页）
        $contactPhone = trim((string)($data['contact_phone'] ?? ''));
        if ($contactPhone === '') $contactPhone = $phone;
        if (!preg_match('/^[0-9+\-\s]{5,30}$/', $contactPhone)) {
            return app('json')->fail('对外联系电话格式不正确');
        }
        $contactWechat = mb_substr(trim((string)($data['contact_wechat'] ?? '')), 0, 60);
        if ($contactWechat === '') {
            return app('json')->fail('请填写对外微信号');
        }
        $qrRaw = trim((string)($data['wechat_qr'] ?? ''));
        [$qrList, $qrErr] = $this->cleanImages($qrRaw === '' ? [] : [$qrRaw], 1, '微信二维码');
        if ($qrErr) return app('json')->fail($qrErr);

        // 照片图集（品牌/工厂/冷库/商品实拍，选填，≤30）
        [$gallery, $err] = $this->cleanImages($data['images'] ?? [], 30, '照片图集');
        if ($err) return app('json')->fail($err);

        // 资质证件（按类型，营业执照/身份证正反面必填，食品证/SC 二选一）
        $qualService = app(JoinQualificationService::class);
        try {
            $qualifications = $qualService->clean($data['qualifications'] ?? []);
            $qualService->validateRequired($qualifications, $merType, true);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        }
        $qualImages = $qualService->flatten($qualifications);
        $galleryCount = count($gallery);
        $images = array_values(array_unique(array_merge($gallery, $qualImages)));
        if (count($images) > JoinQualificationService::MAX_TOTAL) {
            return app('json')->fail('图片总数最多 ' . JoinQualificationService::MAX_TOTAL . ' 张');
        }
        // 分类二：商品清单（≤50 条，每条图片 ≤9）
        $rawProducts = is_array($data['products'] ?? null) ? $data['products'] : [];
        if (count($rawProducts) > 50) {
            return app('json')->fail('商品最多录入 50 个');
        }
        $products = [];
        foreach ($rawProducts as $i => $p) {
            if (!is_array($p)) continue;
            $pname = trim((string)($p['name'] ?? ''));
            if ($pname === '') {
                return app('json')->fail('第 ' . ($i + 1) . ' 个商品缺少商品名');
            }
            [$pimgs, $perr] = $this->cleanImages($p['images'] ?? [], 9, '商品图片');
            if ($perr) return app('json')->fail('第 ' . ($i + 1) . ' 个商品：' . $perr);
            $isImport = (int)($p['is_import'] ?? 0) === 1 ? 1 : 0;
            [$customs, $cerr] = $this->cleanImages($p['customs_declaration'] ?? [], 5, '进口报关单');
            if ($cerr) return app('json')->fail('第 ' . ($i + 1) . ' 个商品：' . $cerr);
            [$inspection, $ierr] = $this->cleanImages($p['inspection_certificate'] ?? [], 5, '入境货物检验检疫证明');
            if ($ierr) return app('json')->fail('第 ' . ($i + 1) . ' 个商品：' . $ierr);
            if ($isImport && (!$customs || !$inspection)) {
                return app('json')->fail('第 ' . ($i + 1) . ' 个进口商品请上传进口报关单和入境货物检验检疫证明');
            }
            $barcode = trim((string)($p['barcode'] ?? ''));
            $barcodeUnit = trim((string)($p['barcode_unit'] ?? ''));
            if ($barcode === '') {
                $legacyPiece = trim((string)($p['piece_barcode'] ?? ''));
                $legacyBox = trim((string)($p['box_barcode'] ?? ''));
                if ($legacyPiece !== '') { $barcode = $legacyPiece; $barcodeUnit = '件'; }
                elseif ($legacyBox !== '') { $barcode = $legacyBox; $barcodeUnit = '箱'; }
            }
            if ($barcode !== '' && !preg_match('/^69\d{11}$/', $barcode)) {
                return app('json')->fail('第 ' . ($i + 1) . ' 个商品的69码应为13位数字且以69开头');
            }
            if ($barcode !== '' && !in_array($barcodeUnit, ['件', '箱'], true)) {
                return app('json')->fail('第 ' . ($i + 1) . ' 个商品请选择69码单位（件/箱）');
            }
            $products[] = [
                'name' => mb_substr($pname, 0, 60),
                'spec_unit' => mb_substr(trim((string)($p['spec_unit'] ?? '')), 0, 20),
                'box_spec' => mb_substr(trim((string)($p['box_spec'] ?? '')), 0, 40),
                'net_weight' => mb_substr(trim((string)($p['net_weight'] ?? '')), 0, 30),
                'barcode' => $barcode,
                'barcode_unit' => $barcode !== '' ? $barcodeUnit : '',
                'supply_price' => round($this->num($p['supply_price'] ?? 0), 2),
                'min_price' => round($this->num($p['min_price'] ?? 0), 2),
                'market_price' => round($this->num($p['market_price'] ?? 0), 2),
                'stock' => max(0, (int)($p['stock'] ?? 0)),
                'moq' => max(0, (int)($p['moq'] ?? 0)),
                'shelf_life' => mb_substr(trim((string)($p['shelf_life'] ?? '')), 0, 30),
                'storage' => mb_substr(trim((string)($p['storage'] ?? '')), 0, 30),
                'origin' => mb_substr(trim((string)($p['origin'] ?? '')), 0, 40),
                'is_import' => $isImport,
                'remark' => mb_substr(trim((string)($p['remark'] ?? '')), 0, 120),
                'images' => $pimgs,
                'customs_declaration' => $isImport ? $customs : [],
                'inspection_certificate' => $isImport ? $inspection : [],
            ];
        }

        $row = [
            'mer_name' => mb_substr($merName, 0, 60),
            'contact_name' => mb_substr($name, 0, 30),
            'phone' => $phone,
            'uid' => (int)$auth['uid'],
            'account_type' => (string)($auth['via'] ?? 'join'),
            'wechat' => mb_substr(trim((string)($data['wechat'] ?? '')), 0, 60),
            'contact_phone' => mb_substr($contactPhone, 0, 30),
            'contact_wechat' => $contactWechat,
            'wechat_qr' => (string)($qrList[0] ?? ''),
            'service_time' => mb_substr(trim((string)($data['service_time'] ?? '')), 0, 100),
            'contact_show' => (int)($data['contact_show'] ?? 0) === 1 ? 1 : 0,
            'mer_type' => mb_substr($merType, 0, 30),
            'category' => mb_substr(trim((string)($data['category'] ?? '')), 0, 60),
            'city' => mb_substr(trim((string)($data['city'] ?? '')), 0, 60),
            'brand' => mb_substr(trim((string)($data['brand'] ?? '')), 0, 60),
            'product_count' => count($products) > 0 ? count($products) : max(0, (int)($data['product_count'] ?? 0)),
            'price_range' => mb_substr(trim((string)($data['price_range'] ?? '')), 0, 120),
            'remark' => mb_substr(trim((string)($data['remark'] ?? '')), 0, 500),
            'images' => json_encode($images, JSON_UNESCAPED_UNICODE),
            'qualifications_json' => json_encode($qualifications, JSON_UNESCAPED_UNICODE),
            'products' => json_encode($products, JSON_UNESCAPED_UNICODE),
            'status' => 0,
            'ip' => mb_substr($ip, 0, 45),
            'ua' => mb_substr((string)($this->request->header('user-agent', '')), 0, 200),
            'create_time' => date('Y-m-d H:i:s'),
        ];

        // P2：场地 + 优势/合作诉求
        try {
            $sites = $this->cleanSites($data['sites'] ?? []);
            $profile = $this->cleanProfile($data['profile'] ?? []);
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
        // 一致性修复：提交前对营业执照 OCR（腾讯云，按 URL 缓存 24h）→ 与填报公司名称/开户名比对。
        // 不一致/过期/开户名不一致 → 拒绝提交（不写库、不写通知）；OCR 失败/未配置 → 允许提交但标未核对（ok=false）。
        // 一致或未核对：写入服务端可信值 profile_json.license_ocr（覆盖客户端值），供 AI 审核/通过闸门使用。
        try {
            $licCheck = app()->make(LicenseConsistencyService::class)->checkSubmit($qualifications, $row, $profile);
            if (empty($licCheck['allowed'])) {
                return app('json')->fail($licCheck['message'] ?: '执照信息不一致，请核对后重新提交', [
                    'code' => 'license_consistency_failed',
                    'hard_fail' => $licCheck['hard_fail'] ?? [],
                    'consistency' => $licCheck['consistency'] ?? [],
                    'ocr_ok' => (bool)($licCheck['ocr_ok'] ?? false),
                ]);
            }
            // 服务端可信值：公司名称/信用代码（FUNC-02：1.0.266 旧客户端无 credit_code/license_ocr 时，
            // 由 checkSubmit 自动用 OCR credit_code 补齐；OCR 失败/新客户端严格按现状）；license_ocr 供 AI/闸门
            $profile['license_name'] = (string)($licCheck['company_name'] ?? $profile['license_name']);
            $profile['credit_code'] = (string)($licCheck['credit_code'] ?? $profile['credit_code']);
            $profile['license_ocr'] = $licCheck['license_ocr'];
        } catch (\Throwable $e) {
            return app('json')->fail('执照核验异常，请稍后重试或联系平台运营');
        }
        $row['profile_json'] = json_encode($profile, JSON_UNESCAPED_UNICODE);
        $row['site_count'] = count($sites);

        // 三阶段：同一 uid 只保留一份进行中申请；阶段提交为 upsert（status=3 视为补件重提）
        $stage = (int)$this->request->param('stage', 0);
        if (!in_array($stage, [1, 2, 3], true)) $stage = 3;
        $existing = Db::name('meishida_beta_apply')
            ->where('uid', (int)$auth['uid'])
            ->whereIn('status', [0, 1, 3])
            ->order('id desc')
            ->find();
        $isResubmit = $existing && (int)$existing['status'] === 3;
        if ($isResubmit && (int)($existing['return_stage'] ?? 0) > 0) {
            // 退回时指定了阶段：以退回阶段为准，避免商户在错误阶段重提
            $stage = (int)$existing['return_stage'];
        }
        if ($existing) {
            // 阶段 2/3 提交时，空字段沿用上一阶段已填值，避免互相清空
            foreach ($row as $k => $v) {
                if (is_string($v) && trim($v) === '' && isset($existing[$k]) && trim((string)$existing[$k]) !== '') {
                    $row[$k] = $existing[$k];
                }
            }
        }
        $nowTime = date('Y-m-d H:i:s');
        $row['submit_time'] = $nowTime;
        $row['stage1_done'] = 1;
        $row['stage2_done'] = ($stage >= 2 || (int)($existing['stage2_done'] ?? 0) === 1) ? 1 : 0;
        $row['apply_stage'] = $stage >= 2 ? 3 : 2;
        if ($isResubmit) {
            $row['status'] = 1; // 补件重提：回到处理中，不新建申请
            $row['resubmit_count'] = (int)($existing['resubmit_count'] ?? 0) + 1;
            $row['last_resubmit_time'] = $nowTime;
        }

        // 规则引擎 + AI 语义审核（硬错误阻断；软建议随单记录，后台人工复核）
        $row['completeness'] = app(JoinRuleService::class)->completeness($row, $qualifications, $products, $sites, $profile, $galleryCount);
        $review = app(JoinReviewService::class)->evaluate((int)$auth['uid'], $row, $qualifications, $products, $sites, $profile, $galleryCount, true);
        if (!empty($review['blocking'])) {
            $first = $review['blocking'][0];
            return app('json')->fail((string)($first['message'] ?? '资料还有需要修改的地方'), [
                'blocking' => $review['blocking'],
                'warnings' => $review['warnings'] ?? [],
                'score' => (int)($review['score'] ?? 0),
                'grade' => (string)($review['grade'] ?? ''),
                'dimensions' => $review['dimensions'] ?? [],
            ]);
        }
        $row['quality_score'] = (int)($review['score'] ?? 0);
        $row['quality_grade'] = (string)($review['grade'] ?? '');
        $row['quality_json'] = json_encode($review, JSON_UNESCAPED_UNICODE);
        $row['ai_review_status'] = (string)($review['ai_status'] ?? '');
        $row['review_time'] = date('Y-m-d H:i:s');

        $applyId = Db::transaction(function () use ($row, $sites, $existing, $isResubmit) {
            if ($existing) {
                $id = (int)$existing['id'];
                $patch = $row;
                unset($patch['create_time']);
                if (!$isResubmit) unset($patch['status']);
                $n = Db::name('meishida_beta_apply')->where('id', $id)->whereIn('status', [0, 1, 3])->update($patch);
                if (!$n && (int)$existing['status'] === 0) {
                    throw new ValidateException('该申请已进入审核流程，请刷新后重试');
                }
                Db::name('meishida_join_site')->where('apply_id', $id)->delete();
            } else {
                $id = (int)Db::name('meishida_beta_apply')->insertGetId($row);
            }
            foreach ($sites as $site) {
                $site['apply_id'] = $id;
                $site['uid'] = (int)$row['uid'];
                Db::name('meishida_join_site')->insert($site);
            }
            return $id;
        });
        $this->logApply($applyId, (int)$auth['uid'], $isResubmit ? 'resubmit' : 'submit', 'merchant', ['stage' => $stage]);
        Cache::set($key, $count + 1, 300);

        // P0 通知 1.0.267：入驻提交/补件重提 → 统一事件派发（开关=0 时不写、不影响旧逻辑）
        // 收件人：申请人（本人回执，allow_self）+ 平台运营 role21；站内信 link=apply-status。
        try {
            \app\common\services\meishida\NoticeDispatchService::fire($isResubmit ? 'join.resubmitted' : 'join.submitted', [
                'apply_id' => (int)$applyId,
                'uid' => (int)$auth['uid'],
                'mer_name' => (string)($row['mer_name'] ?? ''),
                'resubmit_count' => (int)($row['resubmit_count'] ?? 0),
                'submit_time' => (string)($row['submit_time'] ?? date('Y-m-d H:i:s')),
                'actor_uid' => (int)$auth['uid'],
                'allow_self' => true,
            ]);
        } catch (\Throwable $e) {
            Log::warning('notify v2 join submit fail #' . (int)$applyId . ': ' . $e->getMessage());
        }

        try {
            Db::name('meishida_join_review')->insert([
                'apply_id' => (int)$applyId,
                'uid' => (int)$auth['uid'],
                'score' => (int)($review['score'] ?? 0),
                'grade' => (string)($review['grade'] ?? ''),
                'dimensions_json' => json_encode($review['dimensions'] ?? [], JSON_UNESCAPED_UNICODE),
                'blocking_json' => json_encode($review['blocking'] ?? [], JSON_UNESCAPED_UNICODE),
                'warnings_json' => json_encode($review['warnings'] ?? [], JSON_UNESCAPED_UNICODE),
                'model' => (string)($review['model'] ?? ''),
                'prompt_version' => (string)($review['prompt_version'] ?? ''),
                'status' => (string)($review['ai_status'] ?? ''),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
        }

        $msg = $isResubmit ? '补件已重新提交，平台会尽快复核' : '提交成功，平台将在 1–2 个工作日内与你联系';
        return app('json')->success($msg, [
            'id' => $applyId,
            'stage' => $row['apply_stage'],
            'stage1_done' => 1,
            'stage2_done' => $row['stage2_done'],
            'resubmit' => $isResubmit,
            'resubmit_count' => (int)($row['resubmit_count'] ?? 0),
            'quality_score' => (int)($review['score'] ?? 0),
            'quality_grade' => (string)($review['grade'] ?? ''),
            'ai_status' => (string)($review['ai_status'] ?? ''),
            'warnings' => array_slice($review['warnings'] ?? [], 0, 8),
        ]);
    }

    /**
     * 提交前预检查：规则 + AI 语义审核，返回 blocking/warnings/评分，不落库。
     */
    public function review()
    {
        $data = $this->request->post();
        $payload = $data['payload'] ?? $data;
        if (!is_array($payload)) return app('json')->fail('资料格式不正确');

        $joinToken = trim((string)($this->request->header('x-join-token', '') ?: ($payload['join_token'] ?? ($data['join_token'] ?? ''))));
        try {
            $auth = app()->make(JoinTokenService::class)->resolve($joinToken);
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
        $reviewKey = 'msd_join_review_rate_' . (int)$auth['uid'];
        $reviewCount = (int)Cache::get($reviewKey, 0);
        if ($reviewCount >= 30) return app('json')->fail('检查太频繁，请稍后再试');
        Cache::set($reviewKey, $reviewCount + 1, 3600);

        [$gallery, $err] = $this->cleanImages($payload['images'] ?? [], 30, '照片图集');
        if ($err) return app('json')->fail($err);

        $qualService = app(JoinQualificationService::class);
        try {
            $qualifications = $qualService->clean($payload['qualifications'] ?? []);
        } catch (ValidateException $e) {
            return app('json')->success([
                'score' => 0, 'grade' => 'D', 'blocking' => [
                    ['field' => 'qualifications', 'code' => 'invalid', 'message' => $e->getMessage(), 'severity' => 'high', 'suggestion' => ''],
                ], 'warnings' => [], 'dimensions' => [], 'ai_status' => 'blocked',
            ]);
        }

        $rawProducts = is_array($payload['products'] ?? null) ? $payload['products'] : [];
        $products = [];
        foreach (array_slice($rawProducts, 0, 50) as $p) {
            if (!is_array($p)) continue;
            [$pimgs] = $this->cleanImages($p['images'] ?? [], 9, '商品图片');
            [$customs] = $this->cleanImages($p['customs_declaration'] ?? [], 5, '进口报关单');
            [$inspection] = $this->cleanImages($p['inspection_certificate'] ?? [], 5, '入境货物检验检疫证明');
            $barcode = mb_substr(trim((string)($p['barcode'] ?? '')), 0, 13);
            $barcodeUnit = trim((string)($p['barcode_unit'] ?? ''));
            if ($barcode === '') {
                $legacyPiece = mb_substr(trim((string)($p['piece_barcode'] ?? '')), 0, 13);
                $legacyBox = mb_substr(trim((string)($p['box_barcode'] ?? '')), 0, 13);
                if ($legacyPiece !== '') { $barcode = $legacyPiece; $barcodeUnit = '件'; }
                elseif ($legacyBox !== '') { $barcode = $legacyBox; $barcodeUnit = '箱'; }
            }
            $products[] = [
                'name' => mb_substr(trim((string)($p['name'] ?? '')), 0, 60),
                'spec_unit' => mb_substr(trim((string)($p['spec_unit'] ?? '')), 0, 20),
                'box_spec' => mb_substr(trim((string)($p['box_spec'] ?? '')), 0, 40),
                'net_weight' => mb_substr(trim((string)($p['net_weight'] ?? '')), 0, 30),
                'barcode' => $barcode,
                'barcode_unit' => in_array($barcodeUnit, ['件', '箱'], true) ? $barcodeUnit : '',
                'supply_price' => round((float)($p['supply_price'] ?? 0), 2),
                'min_price' => round((float)($p['min_price'] ?? 0), 2),
                'market_price' => round((float)($p['market_price'] ?? 0), 2),
                'stock' => max(0, (int)($p['stock'] ?? 0)),
                'moq' => max(0, (int)($p['moq'] ?? 0)),
                'shelf_life' => mb_substr(trim((string)($p['shelf_life'] ?? '')), 0, 30),
                'storage' => mb_substr(trim((string)($p['storage'] ?? '')), 0, 30),
                'origin' => mb_substr(trim((string)($p['origin'] ?? '')), 0, 40),
                'is_import' => (int)($p['is_import'] ?? 0) === 1 ? 1 : 0,
                'remark' => mb_substr(trim((string)($p['remark'] ?? '')), 0, 120),
                'images' => $pimgs,
                'customs_declaration' => $customs,
                'inspection_certificate' => $inspection,
            ];
        }
        try {
            $sites = $this->cleanSites($payload['sites'] ?? []);
            $profile = $this->cleanProfile($payload['profile'] ?? []);
        } catch (\Throwable $e) {
            return app('json')->fail($e->getMessage());
        }
        $row = [
            'mer_name' => mb_substr(trim((string)($payload['mer_name'] ?? '')), 0, 60),
            'contact_name' => mb_substr(trim((string)($payload['contact_name'] ?? '')), 0, 30),
            'phone' => (string)$auth['phone'],
            'contact_phone' => mb_substr(trim((string)($payload['contact_phone'] ?? '')), 0, 30),
            'contact_wechat' => mb_substr(trim((string)($payload['contact_wechat'] ?? '')), 0, 60),
            'wechat_qr' => trim((string)($payload['wechat_qr'] ?? '')),
            'service_time' => mb_substr(trim((string)($payload['service_time'] ?? '')), 0, 100),
            'category' => mb_substr(trim((string)($payload['category'] ?? '')), 0, 60),
            'mer_type' => JoinRuleService::normalizeMerType((string)($payload['mer_type'] ?? '')),
            'city' => mb_substr(trim((string)($payload['city'] ?? '')), 0, 60),
            'brand' => mb_substr(trim((string)($payload['brand'] ?? '')), 0, 60),
            'remark' => mb_substr(trim((string)($payload['remark'] ?? '')), 0, 500),
        ];
        $result = app(JoinReviewService::class)->evaluate((int)$auth['uid'], $row, $qualifications, $products, $sites, $profile, count($gallery), true);
        $result['quality_score'] = $result['score'] ?? 0;
        $result['quality_grade'] = $result['grade'] ?? '';
        return app('json')->success($result);
    }

    // ===== 内部后台（入驻管理员 token 鉴权 + 操作日志）=====

    private function adminAuthed(): bool
    {
        $token = (string)$this->request->header('x-join-admin-token', '');
        if ($token === '') $token = (string)$this->request->param('admin_token', '');
        if ($token !== '') {
            try {
                $this->admin = app()->make(JoinAdminAuthService::class)->resolve($token);
                $this->adminToken = $token;
                return true;
            } catch (\Throwable $e) {
                return false;
            }
        }
        // 平台超管（msd_admin）自动放行：同域 HttpOnly portal cookie / X-Portal-Token
        $pt = (string)$this->request->header('x-portal-token', '');
        if ($pt === '') $pt = (string)($this->request->cookie('msd_portal_token') ?: '');
        if ($pt === '') return false;
        try {
            $auth = app()->make(JoinTokenService::class)->resolve($pt);
            $ctx = app()->make(\app\common\services\meishida\PortalContextService::class)->context($auth);
            if (empty($ctx['platform'])) return false;
            $this->admin = ['admin_id' => 0, 'username' => 'msd_admin', 'platform' => true];
            $this->adminToken = $pt;
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function adminLog(string $action, string $targetType = '', int $targetId = 0, $detail = null): void
    {
        app()->make(JoinAdminAuthService::class)->log(
            $this->admin,
            $action,
            $targetType,
            $targetId,
            $detail,
            (string)($this->request->ip() ?: '0.0.0.0')
        );
    }

    private function logApply(int $applyId, int $uid, string $action, string $actor, array $detail = []): void
    {
        try {
            Db::name('meishida_join_apply_log')->insert([
                'apply_id' => $applyId,
                'uid' => $uid,
                'action' => mb_substr($action, 0, 32),
                'actor' => mb_substr($actor, 0, 64),
                'detail' => json_encode($detail, JSON_UNESCAPED_UNICODE),
                'create_time' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
        }
    }

    private function decodeRow(array $row, bool $withSites = true): array
    {
        $row['images'] = json_decode((string)($row['images'] ?? '[]'), true) ?: [];
        $row['products'] = json_decode((string)($row['products'] ?? '[]'), true) ?: [];
        $row['profile'] = json_decode((string)($row['profile_json'] ?? '{}'), true) ?: [];
        $row['qualifications'] = json_decode((string)($row['qualifications_json'] ?? '{}'), true) ?: [];
        $row['quality'] = json_decode((string)($row['quality_json'] ?? '{}'), true) ?: [];
        $row['sites'] = [];
        if ($withSites && !empty($row['id'])) {
            $row['sites'] = Db::name('meishida_join_site')
                ->where('apply_id', (int)$row['id'])
                ->order('id asc')
                ->select()->toArray();
        }
        unset($row['profile_json'], $row['qualifications_json'], $row['quality_json']);
        return $row;
    }

    // 审核开通后同步买家联系方式：只补空记录，不覆盖商户后续在商户后台的修改
    private function syncMerchantContact(int $merId, array $row): void
    {
        if ($merId <= 0) return;
        try {
            if (Db::name('merchant_contact')->where('mer_id', $merId)->count()) return;
            app()->make(MerchantContactRepository::class)->save($merId, [
                'contact_phone' => (string)(($row['contact_phone'] ?? '') ?: ($row['phone'] ?? '')),
                'contact_wechat' => (string)($row['contact_wechat'] ?? ''),
                'wechat_qr' => (string)($row['wechat_qr'] ?? ''),
                'service_time' => (string)($row['service_time'] ?? ''),
                'is_show' => (int)($row['contact_show'] ?? 0) === 1 ? 1 : 0,
            ]);
        } catch (\Throwable $e) {
            $this->adminLog('contact_sync_fail', 'join_apply', (int)($row['id'] ?? 0), [
                'mer_id' => $merId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 已开通商户：手动同步入驻资料中的对外联系方式到小程序展示
     */
    public function adminSync()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $id = (int)$this->request->param('id', 0);
        $row = Db::name('meishida_beta_apply')->where('id', $id)->find();
        if (!$row) return app('json')->fail('申请不存在');
        if ((int)$row['status'] !== 2 || (int)$row['mer_id'] <= 0) {
            return app('json')->fail('该品牌还未开通，请先打开详情点「审核通过并开通品牌」');
        }
        $merId = (int)$row['mer_id'];
        $mer = Db::name('merchant')->where('mer_id', $merId)->field('mer_id,mer_name,is_del')->find();
        if (!$mer) return app('json')->fail('小程序品牌不存在或已删除，请重新开通');

        try {
            app()->make(MerchantContactRepository::class)->save($merId, [
                'contact_phone' => (string)(($row['contact_phone'] ?? '') ?: ($row['phone'] ?? '')),
                'contact_wechat' => (string)($row['contact_wechat'] ?? ''),
                'wechat_qr' => (string)($row['wechat_qr'] ?? ''),
                'service_time' => (string)($row['service_time'] ?? ''),
                'is_show' => (int)($row['contact_show'] ?? 0) === 1 ? 1 : 0,
            ]);
        } catch (\Throwable $e) {
            return app('json')->fail('同步失败：' . $e->getMessage());
        }

        $contact = Db::name('merchant_contact')->where('mer_id', $merId)->find() ?: [];
        $adminCount = Db::name('merchant_admin')->where('mer_id', $merId)->count();
        $available = (int)($contact['is_show'] ?? 0) === 1
            && ((string)($contact['contact_phone'] ?? '') !== '' || (string)($contact['contact_wechat'] ?? '') !== '' || (string)($contact['wechat_qr'] ?? '') !== '');
        $this->adminLog('sync_mini', 'join_apply', $id, [
            'mer_id' => $merId,
            'available' => $available,
            'merchant_admin_count' => $adminCount,
        ]);
        return app('json')->success('已同步到小程序', [
            'mer_id' => $merId,
            'mer_name' => (string)($mer['mer_name'] ?? ''),
            'contact_phone' => (string)($contact['contact_phone'] ?? ''),
            'contact_wechat' => (string)($contact['contact_wechat'] ?? ''),
            'available' => $available,
            'merchant_admin_count' => $adminCount,
        ]);
    }

    /**
     * 退回补件：仅 status=0/1 可退回；记录阶段/缺项/原因，发站内通知
     */
    public function adminReturn()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $id = (int)$this->request->param('id', 0);
        $row = Db::name('meishida_beta_apply')->where('id', $id)->find();
        if (!$row) return app('json')->fail('记录不存在');
        $status = (int)$row['status'];
        if ($status === 2 || (int)$row['mer_id'] > 0) return app('json')->fail('已开通品牌不能退回，请使用品牌下线流程');
        if (!in_array($status, [0, 1], true)) return app('json')->fail('当前状态不能退回补件');

        $retStage = (int)$this->request->param('stage', 0);
        if (!in_array($retStage, [1, 2, 3], true)) return app('json')->fail('请选择退回阶段');
        $reason = trim((string)$this->request->param('reason', ''));
        if (mb_strlen($reason) < 4) return app('json')->fail('请填写退回说明（至少 4 个字），让品牌知道改什么');
        $itemsRaw = $this->request->param('items', []);
        $items = [];
        if (is_array($itemsRaw)) {
            foreach ($itemsRaw as $it) {
                $it = trim((string)$it);
                if ($it !== '') $items[] = mb_substr($it, 0, 60);
            }
        }
        $items = array_values(array_unique($items));
        $now = date('Y-m-d H:i:s');
        Db::name('meishida_beta_apply')->where('id', $id)->whereIn('status', [0, 1])->update([
            'status' => 3,
            'return_reason' => mb_substr($reason, 0, 500),
            'return_items_json' => json_encode($items, JSON_UNESCAPED_UNICODE),
            'return_stage' => $retStage,
            'return_time' => $now,
            'return_by' => (string)($this->admin['username'] ?? 'admin'),
        ]);
        // v2 统一派发（join.returned）：接管阶段站内信/订阅由 NoticeDispatchService 统一发，
        // 避免与下方旧站内 push、旧订阅链（JoinNotifyService→merchant_audit）双发。
        // 主开关=0 时 fire 返回 false，旧逻辑 100% 不变。
        $v2Returned = false;
        try {
            $v2Returned = \app\common\services\meishida\NoticeDispatchService::fire('join.returned', [
                'uid' => (int)$row['uid'],
                'apply_id' => $id,
                'mer_name' => (string)($row['mer_name'] ?? ''),
                'mer_id' => (int)($row['mer_id'] ?? 0),
                'reason' => $reason,
                'items' => implode('、', $items),
                'return_time' => $now,
                'result' => '需补件',
            ], ['type' => 'join_apply', 'id' => (string)$id]);
        } catch (\Throwable $e) {
            $v2Returned = false;
        }
        if (!$v2Returned) {
            try {
                app()->make(MerchantNoticeRepository::class)->push(
                    (int)$row['uid'], (int)$row['mer_id'], 'apply', '入驻资料需补件', $reason
                );
            } catch (\Throwable $e) {
            }
        }
        $this->adminLog('return', 'join_apply', $id, [
            'stage' => $retStage, 'items' => $items, 'reason' => $reason,
        ]);
        $this->logApply($id, (int)$row['uid'], 'return', (string)($this->admin['username'] ?? 'admin'), [
            'stage' => $retStage, 'items' => $items, 'reason' => $reason,
        ]);
        $notify = app(JoinNotifyService::class)->returnNotice($row, $items, $reason);
        $copy = "【每食达入驻补件】\n" . ($items ? ('需补：' . implode('、', $items) . "\n") : '')
            . '说明：' . $reason . "\n"
            . '请登录 https://join.simadongpin.com/ 进入「入驻进度」补件后重新提交。';
        return app('json')->success('已退回补件，等待品牌补充后重新提交', [
            'id' => $id, 'status' => 3, 'stage' => $retStage,
            'items' => $items, 'copy_text' => $copy, 'notify' => $notify,
        ]);
    }

    /** 退回文案 AI 生成（失败返回模板，不阻断） */
    public function adminReturnCopy()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $id = (int)$this->request->param('id', 0);
        $row = Db::name('meishida_beta_apply')->where('id', $id)->find();
        if (!$row) return app('json')->fail('记录不存在');
        $stage = (int)$this->request->param('stage', 1);
        $itemsRaw = $this->request->param('items', []);
        $items = [];
        if (is_array($itemsRaw)) foreach ($itemsRaw as $it) { $it = trim((string)$it); if ($it !== '') $items[] = $it; }
        $reason = trim((string)$this->request->param('reason', ''));
        try {
            $res = app(JoinAiService::class)->returnCopy([
                'stage' => $stage, 'items' => $items, 'reason' => $reason, 'mer_name' => (string)$row['mer_name'],
            ]);
            return app('json')->success($res);
        } catch (\Throwable $e) {
            $stageName = [1 => '主体与店铺', 2 => '经营与合规', 3 => '商品'][$stage] ?? '';
            $text = '【每食达入驻补件】' . ($items ? ('需补：' . implode('、', $items) . '；') : '')
                . ($reason ? ('说明：' . $reason) : '请按客服说明补充。')
                . ' 请登录 https://join.simadongpin.com/ 进入「入驻进度」补件后重新提交。';
            return app('json')->success([
                'merchant_text' => $text,
                'cs_text' => '【' . ($row['mer_name'] ?? '') . '】' . $stageName . '资料需补：' . (implode('、', $items) ?: $reason) . '，请登录 join.simadongpin.com 补件后重新提交。',
                'source' => 'template',
                'model' => '',
                'error' => mb_substr($e->getMessage(), 0, 120),
            ]);
        }
    }

    /** 超时催办：短信/微信 + 时间线 */
    public function adminRemind()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $id = (int)$this->request->param('id', 0);
        $row = Db::name('meishida_beta_apply')->where('id', $id)->find();
        if (!$row) return app('json')->fail('记录不存在');
        if ((int)$row['status'] !== 3) return app('json')->fail('当前不是需补件状态');
        $items = json_decode((string)($row['return_items_json'] ?? '[]'), true) ?: [];
        $text = '您有一份每食达入驻资料待补：' . (implode('、', $items) ?: '请按客服说明补充');
        $notify = app(JoinNotifyService::class)->remindNotice($row, $text);
        $this->adminLog('remind', 'join_apply', $id, ['notify' => $notify]);
        $this->logApply($id, (int)$row['uid'], 'remind', (string)($this->admin['username'] ?? 'admin'), $notify);
        return app('json')->success('已催办', ['notify' => $notify]);
    }

    public function adminLst()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = min(50, max(1, (int)$this->request->param('limit', 20)));
        $status = $this->request->param('status', '');
        $kw = trim((string)$this->request->param('keyword', ''));
        $stage = $this->request->param('stage', '');

        $q = Db::name('meishida_beta_apply')->where('is_del', 0);
        if ($status !== '' && $status !== null) $q->where('status', (int)$status);
        if ($stage !== '' && $stage !== null) $q->where('apply_stage', (int)$stage);
        if ($kw !== '') {
            $q->where(function ($w) use ($kw) {
                $w->whereLike('mer_name', '%' . $kw . '%')
                  ->whereOr('phone', 'like', '%' . $kw . '%')
                  ->whereOr('contact_name', 'like', '%' . $kw . '%');
            });
        }
        $total = (clone $q)->count();
        $rows = $q->order('id desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$r) {
            $r['img_count'] = count(json_decode((string)($r['images'] ?? '[]'), true) ?: []);
            $r['prod_count'] = count(json_decode((string)($r['products'] ?? '[]'), true) ?: []);
            $waitDays = 0;
            if ((int)($r['status'] ?? 0) === 3 && !empty($r['return_time'])) {
                $waitDays = max(0, (int)floor((time() - strtotime((string)$r['return_time'])) / 86400));
            }
            $r['wait_days'] = $waitDays;
            $r['follow_level'] = $waitDays >= 7 ? 'overdue' : ($waitDays >= 3 ? 'follow' : '');
            unset($r['images'], $r['products'], $r['profile_json'], $r['ua'], $r['qualifications_json'], $r['quality_json']);
        }
        return app('json')->success(['list' => $rows, 'total' => $total]);
    }

    /** 平台删除入驻申请：已通过只能停用，不能删 */
    public function adminDelete()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $id = (int)$this->request->param('id', 0);
        $reason = trim((string)$this->request->param('reason', '后台删除'));
        $row = Db::name('meishida_beta_apply')->where('id', $id)->where('is_del', 0)->find();
        if (!$row) return app('json')->fail('记录不存在');
        if ((int)$row['status'] === 2) return app('json')->fail('已通过的申请只能停用，不能删除');
        Db::name('meishida_beta_apply')->where('id', $id)->update([
            'is_del' => 1, 'del_uid' => (int)($this->admin['admin_id'] ?? 0),
            'del_time' => date('Y-m-d H:i:s'), 'del_reason' => mb_substr($reason, 0, 250),
        ]);
        $this->adminLog('delete', 'join_apply', $id, ['reason' => $reason]);
        $this->logApply($id, (int)$row['uid'], 'admin_delete', (string)($this->admin['username'] ?? 'admin'), ['reason' => $reason]);
        return app('json')->success('已删除（软删，可在日志追溯）');
    }

    /** 商户撤回自己的申请（未通过前） */
    public function withdraw()
    {
        $joinToken = (string)$this->request->header('x-join-token', '');
        if ($joinToken === '') $joinToken = (string)$this->request->param('join_token', '');
        if ($joinToken === '') return app('json')->fail('请先登录');
        $auth = app()->make(JoinTokenService::class)->resolve($joinToken);
        $id = (int)$this->request->param('id', 0);
        $q = Db::name('meishida_beta_apply')->where('uid', (int)$auth['uid'])->where('is_del', 0);
        if ($id > 0) { $q->where('id', $id); }
        $row = $q->whereIn('status', [0, 1, 3])->order('id desc')->find();
        if (!$row) return app('json')->fail('申请不存在');
        if (!in_array((int)$row['status'], [0, 1, 3], true)) return app('json')->fail('当前状态不可撤回');
        // 以查到的行 id 为准：调用方可省略 id 参数（原实现用请求 id=0 会导致撤回空更新）
        Db::name('meishida_beta_apply')->where('id', (int)$row['id'])->update([
            'is_del' => 1, 'del_uid' => (int)$auth['uid'], 'del_time' => date('Y-m-d H:i:s'), 'del_reason' => '商户撤回',
        ]);
        $this->logApply((int)$row['id'], (int)$auth['uid'], 'withdraw', 'merchant', []);
        return app('json')->success('已撤回，可重新提交');
    }

    // ---- 认领申请后台（P0） ----
    public function adminClaimLst()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = min(50, max(1, (int)$this->request->param('limit', 20)));
        $status = $this->request->param('status', '');
        $kw = trim((string)$this->request->param('keyword', ''));
        $q = Db::name('meishida_portal_claim')->where('is_del', 0);
        if ($status !== '' && $status !== null) $q->where('status', (int)$status);
        if ($kw !== '') {
            $q->where(function ($w) use ($kw) {
                $w->whereLike('mer_name', '%' . $kw . '%')->whereOr('contact', 'like', '%' . $kw . '%');
            });
        }
        $total = (clone $q)->count();
        $rows = $q->order('claim_id desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$rw) {
            $rw['store_photos'] = json_decode((string)($rw['store_photos'] ?? '[]'), true) ?: [];
            $rw['qualifications'] = json_decode((string)($rw['qualifications'] ?? '[]'), true) ?: [];
            $last = Db::name('meishida_claim_log')->where('claim_id', (int)$rw['claim_id'])->order('log_id desc')->find();
            $rw['last_note'] = $last ? (string)$last['note'] : '';
        }
        unset($rw);
        return app('json')->success(['list' => $rows, 'total' => $total]);
    }

    public function adminClaimDecide()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $id = (int)$this->request->param('id', 0);
        $decision = (string)$this->request->param('decision', '');
        $note = trim((string)$this->request->param('note', ''));
        if (!in_array($decision, ['approve', 'reject'], true)) return app('json')->fail('参数错误');
        $row = Db::name('meishida_portal_claim')->where('claim_id', $id)->where('is_del', 0)->find();
        if (!$row) return app('json')->fail('认领申请不存在');
        if ((int)$row['status'] !== 0) return app('json')->fail('该申请已处理');
        if ($decision === 'reject' && $note === '') return app('json')->fail('驳回必须填写原因');
        $now = date('Y-m-d H:i:s');
        Db::transaction(function () use ($row, $id, $decision, $note, $now) {
            Db::name('meishida_portal_claim')->where('claim_id', $id)->where('status', 0)->update([
                'status' => $decision === 'approve' ? 1 : 2,
                'audit_uid' => (int)($this->admin['admin_id'] ?? 0),
                'audit_note' => mb_substr($note, 0, 250),
                'audit_time' => $now,
                'update_time' => $now,
            ]);
            $merId = (int)$row['mer_id'];
            if ($decision === 'approve' && $merId > 0) {
                $uid = (int)$row['uid'];
                $b = Db::name('meishida_portal_binding')->where('uid', $uid)->find();
                if ($b) {
                    Db::name('meishida_portal_binding')->where('binding_id', $b['binding_id'])->update([
                        'mer_id' => $merId, 'role' => 'admin', 'source' => 'claim', 'status' => 1,
                        'operator' => (int)($this->admin['admin_id'] ?? 0), 'update_time' => $now,
                    ]);
                } else {
                    Db::name('meishida_portal_binding')->insert([
                        'uid' => $uid, 'mer_id' => $merId, 'role' => 'admin', 'source' => 'claim', 'status' => 1,
                        'operator' => (int)($this->admin['admin_id'] ?? 0), 'create_time' => $now, 'update_time' => $now,
                    ]);
                }
            }
        });
        $this->adminLog('claim_' . $decision, 'portal_claim', $id, ['note' => $note]);
        // 处理历史 + 站内通知
        try {
            Db::name('meishida_claim_log')->insert([
                'claim_id' => $id, 'action' => $decision === 'approve' ? 'approve' : 'reject',
                'note' => mb_substr($note, 0, 500),
                'actor' => (string)($this->admin['username'] ?? 'admin'),
                'create_time' => $now,
            ]);
            $title = $decision === 'approve' ? '商户认领已通过' : '商户认领被驳回';
            $content = $decision === 'approve'
                ? '您的商户认领《' . (string)$row['mer_name'] . '》已通过，可进入商品中心维护商品。'
                : '您的商户认领《' . (string)$row['mer_name'] . '》被驳回：' . $note;
            Db::name('meishida_notice')->insert([
                'uid' => (int)$row['uid'], 'mer_id' => 0, 'type' => 'claim',
                'title' => $title, 'content' => mb_substr($content, 0, 500),
                'link' => '/claim', 'is_read' => 0, 'create_time' => $now,
            ]);
            app(\app\common\services\meishida\JoinNotifyService::class)->claimResultNotice(
                $row, $decision === 'approve' ? '已通过' : '已驳回', $note
            );
        } catch (\Throwable $e) {
        }
        return app('json')->success($decision === 'approve' ? '认领已通过' : '认领已驳回');
    }

    public function adminClaimDetail()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $id = (int)$this->request->param('id', 0);
        $row = Db::name('meishida_portal_claim')->where('claim_id', $id)->find();
        if (!$row) return app('json')->fail('认领申请不存在');
        $row['store_photos'] = json_decode((string)($row['store_photos'] ?? '[]'), true) ?: [];
        $row['qualifications'] = json_decode((string)($row['qualifications'] ?? '[]'), true) ?: [];
        $logs = Db::name('meishida_claim_log')->where('claim_id', $id)->order('log_id asc')->select()->toArray();
        return app('json')->success(['claim' => $row, 'logs' => $logs]);
    }

    public function adminClaimDelete()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $id = (int)$this->request->param('id', 0);
        $row = Db::name('meishida_portal_claim')->where('claim_id', $id)->where('is_del', 0)->find();
        if (!$row) return app('json')->fail('认领申请不存在');
        if ((int)$row['status'] === 1) return app('json')->fail('已通过的认领只能停用，不能删除');
        Db::name('meishida_portal_claim')->where('claim_id', $id)->update([
            'is_del' => 1, 'del_uid' => (int)($this->admin['admin_id'] ?? 0),
            'del_time' => date('Y-m-d H:i:s'), 'del_reason' => '后台删除',
        ]);
        $this->adminLog('claim_delete', 'portal_claim', $id);
        return app('json')->success('已删除');
    }

    /** 认领转入驻申请（认领未绑定商户时使用） */
    public function adminClaimConvert()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $id = (int)$this->request->param('id', 0);
        $row = Db::name('meishida_portal_claim')->where('claim_id', $id)->where('is_del', 0)->find();
        if (!$row) return app('json')->fail('认领申请不存在');
        if ((int)$row['status'] !== 0) return app('json')->fail('该认领已处理');
        $now = date('Y-m-d H:i:s');
        $applyId = Db::transaction(function () use ($row, $now, $id) {
            $aid = (int)Db::name('meishida_beta_apply')->insertGetId([
                'mer_name' => mb_substr((string)$row['mer_name'], 0, 60),
                'contact_name' => mb_substr((string)$row['contact'], 0, 30),
                'phone' => mb_substr((string)$row['contact'], 0, 11),
                'uid' => (int)$row['uid'],
                'account_type' => 'claim',
                'remark' => '由商户认领转入',
                'status' => 0,
                'apply_stage' => 1,
                'ip' => (string)$this->request->ip(),
                'ua' => mb_substr((string)$this->request->header('user-agent', ''), 0, 200),
                'create_time' => $now,
            ]);
            Db::name('meishida_portal_claim')->where('claim_id', $id)->update([
                'status' => 1, 'audit_uid' => (int)($this->admin['admin_id'] ?? 0),
                'audit_note' => '已转入驻申请 #' . $aid, 'audit_time' => $now, 'update_time' => $now,
            ]);
            return $aid;
        });
        $this->adminLog('claim_convert', 'portal_claim', $id, ['apply_id' => $applyId]);
        return app('json')->success('已转为入驻申请', ['apply_id' => $applyId]);
    }

    /** join 管理员换 portal token：用于从 join 后台直达 sp 商品管理/审核 */
    public function adminPortalToken()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        try {
            $r = app()->make(JoinTokenService::class)->issue(1, 'platform', 'pwd', 'portal', [
                'platform' => true, 'role' => 'platform', 'account' => (string)($this->admin['username'] ?? 'msd_admin'),
                'type' => 'admin', 'admin_id' => 1,
            ]);
            return app('json')->success(['token' => $r['token'], 'expire' => $r['expire']]);
        } catch (\Throwable $e) {
            return app('json')->fail('签发失败：' . $e->getMessage());
        }
    }

    /** 统一工作台待办计数：入驻/认领/商品审核 */
    public function adminSummary()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $apply = 0; $claim = 0; $product = 0;
        try { $apply = (int)Db::name('meishida_beta_apply')->where('is_del', 0)->whereIn('status', [0, 1, 3])->count(); } catch (\Throwable $e) {}
        try { $claim = (int)Db::name('meishida_portal_claim')->where('is_del', 0)->where('status', 0)->count(); } catch (\Throwable $e) {}
        try { $product = (int)Db::name('meishida_product_ext')->where('audit_status', 1)->count(); } catch (\Throwable $e) {}
        return app('json')->success(['apply' => $apply, 'claim' => $claim, 'product' => $product]);
    }

    public function adminDetail()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $id = (int)$this->request->param('id', 0);
        $row = Db::name('meishida_beta_apply')->where('id', $id)->find();
        if (!$row) return app('json')->fail('记录不存在');
        $data = $this->decodeRow($row);
        try {
            $logs = Db::name('meishida_join_apply_log')->where('apply_id', $id)->order('log_id asc')->limit(50)->select()->toArray();
            foreach ($logs as &$lg) {
                $lg['detail'] = json_decode((string)($lg['detail'] ?? '{}'), true) ?: [];
            }
            unset($lg);
            $data['timeline'] = $logs;
        } catch (\Throwable $e) {
            $data['timeline'] = [];
        }
        try {
            $existingAdmin = Db::name('merchant_admin')->where('account', (string)$row['phone'])->field('mer_id')->find();
            $data['existing_mer_id'] = $existingAdmin ? (int)$existingAdmin['mer_id'] : 0;
            if ($data['existing_mer_id'] > 0) {
                $data['existing_mer_name'] = (string)(Db::name('merchant')->where('mer_id', $data['existing_mer_id'])->value('mer_name') ?? '');
            }
        } catch (\Throwable $e) {
            $data['existing_mer_id'] = 0;
        }
        return app('json')->success($data);
    }

    public function adminStatus()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $id = (int)$this->request->param('id', 0);
        $status = (int)$this->request->param('status', 0);
        if (!in_array($status, [0, 1, 2], true)) return app('json')->fail('状态不合法');
        if ($status === 2) {
            $cur = Db::name('meishida_beta_apply')->where('id', $id)->field('mer_id')->find();
            if (!$cur || (int)$cur['mer_id'] <= 0) {
                return app('json')->fail('该资料还未开通品牌，请打开详情点「审核通过并开通品牌」，不能直接标记完成');
            }
        }
        $n = Db::name('meishida_beta_apply')->where('id', $id)->update(['status' => $status]);
        $this->logApply($id, (int)(Db::name('meishida_beta_apply')->where('id', $id)->value('uid') ?? 0), $status === 1 ? 'receive' : 'status', (string)($this->admin['username'] ?? 'admin'), ['status' => $status]);
        $this->adminLog('status', 'join_apply', $id, ['status' => $status, 'updated' => $n]);
        return app('json')->success(['updated' => $n]);
    }

    /**
     * P2：审核通过并开通商户（复用商家入驻审批：建商户 + 管理员账号 + role=1）
     */
    public function adminApprove()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $id = (int)$this->request->param('id', 0);
        $row = Db::name('meishida_beta_apply')->where('id', $id)->find();
        if (!$row) return app('json')->fail('记录不存在');
        // 通过硬闸门：hard_fail 非空 → 拒绝；OCR 未核对 → 需 license_checked=1；超管 override 默认关闭（msd_review_hard_override=0）
        if ((int)($row['mer_id'] ?? 0) <= 0) {
            $licenseChecked = (int)$this->request->param('license_checked', 0) === 1;
            $isSuper = !empty($this->admin['platform']);
            try {
                $licGate = app()->make(LicenseConsistencyService::class)->gateApprove($this->decodeRow($row, false), [
                    'license_checked' => $licenseChecked,
                    'is_super' => $isSuper,
                ]);
            } catch (\Throwable $e) {
                $licGate = ['allowed' => false, 'code' => 'license_gate_error', 'message' => '执照一致性核验异常，请稍后重试或先人工核对', 'hard_fail' => [], 'consistency' => [], 'ocr_ok' => false, 'license_checked' => $licenseChecked, 'hard_override' => false];
            }
            if (empty($licGate['allowed'])) {
                $this->adminLog('approve_blocked', 'join_apply', $id, ['license_gate' => LicenseConsistencyService::gateSummary($licGate)]);
                return app('json')->fail($licGate['message'] ?: '无法通过：执照/信息一致性未通过', [
                    'code' => $licGate['code'] ?? 'license_gate_blocked',
                    'license_gate' => LicenseConsistencyService::gateSummary($licGate),
                    'hard_fail' => $licGate['hard_fail'] ?? [],
                    'consistency' => $licGate['consistency'] ?? [],
                    'ocr_ok' => (bool)($licGate['ocr_ok'] ?? false),
                ]);
            }
            $this->adminLog('license_gate', 'join_apply', $id, ['license_gate' => LicenseConsistencyService::gateSummary($licGate)]);
        }
        $fast = (int)$this->request->param('fast', 0) === 1;
        if ($fast) {
            $qs = json_decode((string)($row['qualifications_json'] ?? '{}'), true) ?: [];
            if (empty($qs['license'])) return app('json')->fail('快速通过至少需要上传营业执照照片');
            if (trim((string)$row['mer_name']) === '') return app('json')->fail('快速通过需要店铺/公司名称');
            if (trim((string)$row['phone']) === '') return app('json')->fail('快速通过需要账号手机号');
        }
        if ((int)$row['mer_id'] > 0) {
            return app('json')->fail('该资料已开通品牌，mer_id=' . (int)$row['mer_id']);
        }
        // 兼容历史数据：status=2 但 mer_id=0（旧版“完成”按钮只改状态未开通），允许补开通
        if ((int)$row['status'] === 2) {
            Db::name('meishida_beta_apply')->where('id', $id)->update(['status' => 1]);
            $row['status'] = 1;
        }

        $uid = (int)$row['uid'];
        $phone = (string)$row['phone'];
        if ($uid <= 0) return app('json')->fail('该资料未绑定账号，请让品牌先注册后重新提交');
        $user = Db::name('user')->where('uid', $uid)->field('uid,phone,status')->find();
        if (!$user || (string)$user['phone'] !== $phone) {
            return app('json')->fail('账号与资料手机号不一致，请让品牌重新登录提交');
        }
        if ((int)$user['status'] !== 1) return app('json')->fail('该账号已停用');
        // 同一手机号已有商户：人工审核通过时更新现有商户，而不是被“账号已存在”卡住
        $existingAdmin = Db::name('merchant_admin')->where('account', $phone)->field('merchant_admin_id,mer_id')->find();
        if ($existingAdmin) {
            $merId = (int)$existingAdmin['mer_id'];
            $merName = trim((string)$this->request->param('mer_name', $row['mer_name']));
            $merName = mb_substr($merName !== '' ? $merName : (string)$row['mer_name'], 0, 30);
            if ($merName === '') return app('json')->fail('品牌名称不能为空');
            Db::name('merchant')->where('mer_id', $merId)->update(['mer_name' => $merName, 'mer_phone' => $phone]);
            Db::name('meishida_beta_apply')->where('id', $id)->update([
                'status' => 2,
                'mer_id' => $merId,
                'review_time' => date('Y-m-d H:i:s'),
            ]);
            $this->syncMerchantContact($merId, $row);
            $this->adminLog('approve_existing', 'join_apply', $id, ['mer_id' => $merId, 'mode' => 'update_existing', 'fast' => $fast]);
            $this->logApply($id, (int)$row['uid'], 'approve', (string)($this->admin['username'] ?? 'admin'), ['mer_id' => $merId, 'mode' => 'update_existing', 'fast' => $fast]);
            // P0-13：审核通过结果通知（站内 + 订阅消息；失败不影响开通主流程）
            $this->notifyApproveResult($row, $merId, $phone, true);
            return app('json')->success(($fast ? '快速通过：' : '') . '该手机号已有品牌 #' . $merId . '，已更新现有品牌资料', [
                'mer_id' => $merId,
                'mer_account' => $phone,
                'mer_password' => '',
                'mer_name' => $merName,
                'existing' => true,
            ]);
        }
        if (Db::name('meishida_merchant_staff')->where('uid', $uid)->where('is_del', 0)->count()) {
            return app('json')->fail('该账号已绑定其他品牌');
        }

        $merName = trim((string)$this->request->param('mer_name', $row['mer_name']));
        $merName = mb_substr($merName !== '' ? $merName : (string)$row['mer_name'], 0, 30);
        if ($merName === '') return app('json')->fail('品牌名称不能为空');
        $categoryId = max(1, (int)$this->request->param('merchant_category_id', 1));
        $typeId = max(0, (int)$this->request->param('mer_type_id', 1));
        $regionId = max(0, (int)$this->request->param('region_id', 0));

        $images = json_decode((string)($row['images'] ?? '[]'), true) ?: [];
        $imagesStr = mb_substr(implode(',', array_map('strval', $images)), 0, 2000);
        $profile = json_decode((string)($row['profile_json'] ?? '{}'), true) ?: [];
        $sites = Db::name('meishida_join_site')->where('apply_id', $id)->select()->toArray();
        $docs = json_encode([
            'join_apply_id' => $id,
            'join_phone' => $phone,
            'join_account_type' => (string)$row['account_type'],
            'join_profile' => $profile,
            'join_sites' => $sites,
        ], JSON_UNESCAPED_UNICODE);

        $intentionId = (int)($row['intention_id'] ?? 0);
        $intention = $intentionId > 0
            ? Db::name('merchant_intention')->where('mer_intention_id', $intentionId)->find()
            : null;

        // 上次已开通但资料状态未回写：直接回写，密码不再返回
        if ($intention && (int)$intention['status'] === 1) {
            $merId = (int)$intention['mer_id'];
            Db::name('meishida_beta_apply')->where('id', $id)->update([
                'status' => 2,
                'mer_id' => $merId,
                'review_time' => date('Y-m-d H:i:s'),
            ]);
            $this->syncMerchantContact($merId, $row);
            $this->adminLog('approve_existing', 'join_apply', $id, ['mer_id' => $merId]);
            $this->logApply($id, (int)$row['uid'], 'approve', (string)($this->admin['username'] ?? 'admin'), ['mer_id' => $merId]);
            // P0-13：审核通过结果通知（站内 + 订阅消息；失败不影响开通主流程）
            $this->notifyApproveResult($row, $merId, $phone, true);
            return app('json')->success('品牌已开通', [
                'mer_id' => $merId,
                'mer_account' => $phone,
                'mer_password' => '',
                'mer_name' => $merName,
                'message' => '初始密码仅在开通成功时返回一次；请在平台后台重置密码',
            ]);
        }

        $intentionRow = [
            'uid' => $uid,
            'phone' => $phone,
            'mer_name' => $merName,
            'name' => mb_substr((string)$row['contact_name'], 0, 30),
            'create_time' => date('Y-m-d H:i:s'),
            'status' => 0,
            'fail_msg' => '',
            'is_del' => 0,
            'mark' => 'join.simadongpin.com 资料 #' . $id,
            'mer_id' => 0,
            'images' => $imagesStr,
            'merchant_category_id' => $categoryId,
            'mer_type_id' => $typeId,
            'circle_id' => $regionId,
            'business_id' => 0,
            'platform_category' => json_encode([(string)$row['category']], JSON_UNESCAPED_UNICODE),
            'mer_product_type' => json_encode([(string)$row['mer_type']], JSON_UNESCAPED_UNICODE),
        ];

        try {
            $intentionId = Db::transaction(function () use ($intention, $intentionId, $intentionRow, $uid, $docs, $row) {
                if ($intention && (int)$intention['status'] === 0) {
                    Db::name('merchant_intention')->where('mer_intention_id', $intentionId)->update($intentionRow);
                } else {
                    $intentionId = (int)Db::name('merchant_intention')->insertGetId($intentionRow);
                }
                $ext = [
                    'uid' => $uid,
                    'subject_type' => 2,
                    'apply_level' => 1,
                    'license_no' => '',
                    'address' => mb_substr((string)$row['city'], 0, 255),
                    'docs' => $docs,
                    'remark' => 'join 资料自动转入 #' . (int)$row['id'],
                ];
                $exists = Db::name('meishida_merchant_apply_ext')->where('mer_intention_id', $intentionId)->find();
                if ($exists) {
                    Db::name('meishida_merchant_apply_ext')->where('mer_intention_id', $intentionId)->update($ext);
                } else {
                    $ext['mer_intention_id'] = $intentionId;
                    Db::name('meishida_merchant_apply_ext')->insert($ext);
                }
                return $intentionId;
            });

            Db::name('meishida_beta_apply')->where('id', $id)->update(['intention_id' => $intentionId]);
            $result = app()->make(MerchantApplyRepository::class)->approve($intentionId);
            Db::name('meishida_beta_apply')->where('id', $id)->update([
                'status' => 2,
                'mer_id' => (int)$result['mer_id'],
                'intention_id' => $intentionId,
                'review_time' => date('Y-m-d H:i:s'),
            ]);
            $this->syncMerchantContact((int)$result['mer_id'], $row);
            $this->adminLog('approve', 'join_apply', $id, [
                'mer_id' => (int)$result['mer_id'],
                'mer_name' => $merName,
                'mer_account' => (string)$result['mer_account'],
                'fast' => $fast,
            ]);

            $this->logApply($id, (int)$row['uid'], 'approve', (string)($this->admin['username'] ?? 'admin'), ['mer_id' => (int)$result['mer_id'], 'fast' => $fast]);
            // P0-13：审核通过结果通知（站内 + 订阅消息；失败不影响开通主流程）
            $this->notifyApproveResult($row, (int)$result['mer_id'], (string)$result['mer_account'], false);
        return app('json')->success($fast ? '快速通过：已先开通品牌，其他资料可后补' : '审核通过并已开通品牌', [
                'mer_id' => (int)$result['mer_id'],
                'mer_account' => (string)$result['mer_account'],
                'mer_password' => (string)$result['mer_password'],
                'mer_name' => $merName,
            ]);
        } catch (\Throwable $e) {
            if ($intentionId > 0) {
                Db::name('meishida_beta_apply')->where('id', $id)->update(['intention_id' => $intentionId]);
            }
            $this->adminLog('approve_fail', 'join_apply', $id, $e->getMessage());
            return app('json')->fail('开通失败：' . $e->getMessage());
        }
    }

    /**
     * P0-13：入驻审核通过通知（站内消息 + 订阅消息）
     * 复用 NoticeCenterService::auditResult（D-585），失败只记日志，不影响开通与接口返回。
     */
    private function notifyApproveResult(array $row, int $merId, string $account, bool $existing): void
    {
        $uid = (int)($row['uid'] ?? 0);
        if ($uid <= 0) return;
        // P0 通知 1.0.267：旧审核路径「通过」也走统一事件 join.approved（与受理台路径共用 dedupe）
        try {
            $loginHint = $existing
                ? '该手机号已有商户，已更新现有商户资料；请使用申请手机号登录。'
                : '请使用申请手机号登录；初始密码请联系平台审核员获取。';
            if (\app\common\services\meishida\NoticeDispatchService::fire('join.approved', [
                'apply_id' => (int)($row['id'] ?? 0),
                'uid' => $uid,
                'mer_name' => (string)($row['mer_name'] ?? ''),
                'mer_id' => $merId,
                'login_hint' => $loginHint,
                'audit_time' => date('Y-m-d H:i:s'),
            ])) {
                // 保留旧订阅链（merchant_audit，配置 page 已修正为 apply-status）；v2 订阅适配器默认干跑
                try {
                    app()->make(\app\common\services\meishida\SubscribeNotifyService::class)->dispatch(
                        'merchant_audit',
                        $uid,
                        (string)($row['id'] ?? 0),
                        ['audit' => [
                            'remark' => '已开通商户（#' . $merId . '）',
                            'result' => '已通过',
                            'object' => mb_substr((string)($row['mer_name'] ?? ''), 0, 10) ?: '入驻申请',
                            'time' => date('Y-m-d H:i'),
                            'content' => '入驻申请审核',
                        ]],
                        // 1.0.269：显式事件提示 → v2 真发阶段旧链跳过（skip_v2_takeover），避免双发
                        'join.approved'
                    );
                } catch (\Throwable $e) {
                    Log::warning('notify v2 join approve legacy subscribe fail #' . (int)($row['id'] ?? 0) . ': ' . $e->getMessage());
                }
                return;
            }
        } catch (\Throwable $e) {
            Log::warning('notify v2 join approve fail #' . (int)($row['id'] ?? 0) . ': ' . $e->getMessage());
        }
        try {
            $remark = $existing
                ? '该手机号已有商户（#' . $merId . '），已更新现有商户资料'
                : '已开通商户（#' . $merId . '），可进入商户工作台完善店铺资料与商品';
            if ($account !== '') $remark .= '；登录账号：' . $account;
            app()->make(NoticeCenterService::class)->auditResult(
                $uid,
                mb_substr((string)($row['mer_name'] ?? ''), 0, 30) ?: '入驻申请',
                '已通过',
                '入驻申请审核',
                $remark,
                '/pages/meishida-merchant/apply-status',
                'merchant_audit'
            );
        } catch (\Throwable $e) {
            Log::warning('P0-13 join approve notice fail: ' . $e->getMessage());
        }
    }

    // 已开通但未配置买家联系方式的商户清单（全平台有效商户）
    public function adminContactMissing()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $rows = Db::name('merchant')->alias('m')
            ->leftJoin('merchant_contact c', 'c.mer_id = m.mer_id')
            ->where('m.is_del', 0)
            ->whereNull('c.contact_id')
            ->field('m.mer_id,m.mer_name,m.mer_phone,m.create_time')
            ->order('m.mer_id desc')
            ->limit(1000)
            ->select()->toArray();
        $this->adminLog('contact_missing', 'merchant', 0, ['count' => count($rows)]);
        return app('json')->success(['list' => $rows]);
    }

    public function adminExport()
    {
        if (!$this->adminAuthed()) return app('json')->fail('无权限');
        $rows = Db::name('meishida_beta_apply')->order('id desc')->limit(1000)->select()->toArray();
        foreach ($rows as &$r) $r = $this->decodeRow($r, false);
        $this->adminLog('export', 'join_apply', 0, ['count' => count($rows)]);
        return app('json')->success(['list' => $rows]);
    }
}
