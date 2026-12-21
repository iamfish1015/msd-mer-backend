<?php
// +----------------------------------------------------------------------
// | 每食达二开：商户商品录入站（sp.simadongpin.com）商户认领
// | D-802 修复（审核意见）：
// |   1) 认领不再写 eb_merchant_intention —— 审核台 approve 会 createMerchant（自动开店），
// |      违反「认领+审核不自动开店」拍板；改独立表 eb_meishida_portal_claim；
// |   2) 支持两种：认领已有商户（mer_id>0，只产生绑定）/ 新商户入驻意向（type=new）；
// |   3) 并发幂等：事务 + 同一 uid 的待审申请唯一（SELECT ... FOR UPDATE）；
// |   4) 审核通过后由 M2 审核台写 eb_meishida_portal_binding（在此之前人工 SQL 绑定）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\JoinTokenService;
use app\common\services\meishida\PortalContextService;
use think\exception\ValidateException;
use think\facade\Db;

class PortalMerchantController extends PortalAccountController
{
    /**
     * 提交认领/入驻申请
     */
    public function claim()
    {
        $auth = app()->make(JoinTokenService::class)->resolve($this->portalToken());
        $uid = (int)$auth['uid'];
        $phone = (string)$auth['phone'];

        /** @var PortalContextService $ctxSvc */
        $ctxSvc = app()->make(PortalContextService::class);
        $ctx = $ctxSvc->context($auth);
        if (!empty($ctx['merchant']['mer_id'])) {
            throw new ValidateException('当前账号已绑定商户，无需重复认领');
        }

        $merId   = (int)$this->request->param('mer_id', 0);
        $merName = trim((string)$this->request->param('mer_name', ''));
        $contact = trim((string)$this->request->param('contact', ''));
        $license = trim((string)$this->request->param('license_no', ''));
        $remark  = trim((string)$this->request->param('remark', ''));
        $claimRole = mb_substr(trim((string)$this->request->param('claim_role', '')), 0, 32);
        $storeRelation = mb_substr(trim((string)$this->request->param('store_relation', '')), 0, 64);
        $storePhotos = json_encode(array_values(array_filter(array_map('strval', (array)$this->request->param('store_photos', [])))), JSON_UNESCAPED_UNICODE);
        $qualifications = json_encode(array_values(array_filter(array_map('strval', (array)$this->request->param('qualifications', [])))), JSON_UNESCAPED_UNICODE);

        if ($merId > 0) {
            $mer = Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)->find();
            if (!$mer) {
                throw new ValidateException('商户不存在或已停用');
            }
            $merName = (string)$mer['mer_name'];
            $claimType = 'bind';
        } else {
            // 中文 2–30 字（与表字段宽度一致，避免写库 500）
            $len = mb_strlen($merName);
            if ($len < 2 || $len > 30) {
                throw new ValidateException('请填写商户名称（2–30 字）');
            }
            $claimType = 'new';
        }

        if ($contact === '') { $contact = $phone; }
        if (!preg_match('/^1[3-9]\d{9}$/', $contact)) {
            throw new ValidateException('请填写正确的联系电话');
        }
        if ($license !== '' && !preg_match('/^[0-9A-Za-z]{18}$/', $license)) {
            throw new ValidateException('统一社会信用代码为 18 位字母或数字');
        }

        $result = Db::transaction(function () use ($uid, $merId, $claimType, $merName, $contact, $license, $remark, $claimRole, $storeRelation, $storePhotos, $qualifications) {
            // 锁住该 uid 的待审记录，防双击并发
            $pending = Db::name('meishida_portal_claim')
                ->where('uid', $uid)
                ->where('status', 0)
                ->lock(true)
                ->find();
            if ($pending) {
                return ['apply_id' => (int)$pending['claim_id'], 'state' => 1,
                        'mer_name' => (string)$pending['mer_name'], 'dup' => true];
            }

            $id = Db::name('meishida_portal_claim')->insertGetId([
                'uid'         => $uid,
                'mer_id'      => $merId,
                'claim_type'  => $claimType,
                'mer_name'    => $merName,
                'contact'     => $contact,
                'license_no'  => $license,
                'remark'      => $remark,
                'claim_role'  => $claimRole,
                'store_relation' => $storeRelation,
                'store_photos' => $storePhotos,
                'qualifications' => $qualifications,
                'status'      => 0,
                'create_time' => date('Y-m-d H:i:s'),
                'update_time' => date('Y-m-d H:i:s'),
            ]);

            return ['apply_id' => (int)$id, 'state' => 1, 'mer_name' => $merName, 'dup' => false];
        });

        $msg = $result['dup'] ? '申请已在审核中' : '已提交，等待平台审核';
        return app('json')->success($msg, [
            'apply_id' => $result['apply_id'],
            'state'    => 1,
            'mer_name' => $result['mer_name'],
            'mer_id'   => $merId,
        ]);
    }

    /** 认领资料图片上传（门店照片/资质） */
    public function claimUpload()
    {
        $auth = app()->make(JoinTokenService::class)->resolve($this->portalToken());
        $file = $this->request->file('file');
        if (!$file) throw new ValidateException('请选择图片');
        $ext = strtolower($file->getOriginalExtension());
        if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) throw new ValidateException('只支持 jpg/png/webp');
        if ($file->getSize() > 10 * 1024 * 1024) throw new ValidateException('单张不超过 10MB');
        $path = $file->getRealPath();
        $info = getimagesize($path);
        if (!$info) throw new ValidateException('图片无效');
        $src = $info[2] === IMAGETYPE_PNG ? @imagecreatefrompng($path) : ($info[2] === IMAGETYPE_WEBP ? @imagecreatefromwebp($path) : @imagecreatefromjpeg($path));
        if (!$src) throw new ValidateException('图片读取失败');
        $sw = imagesx($src); $sh = imagesy($src);
        $scale = min(1.0, 1500 / max($sw, $sh));
        $nw = max(1, (int)($sw * $scale)); $nh = max(1, (int)($sh * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $sw, $sh);
        $tmp = tempnam(sys_get_temp_dir(), 'claim_') . '.jpg';
        imagejpeg($dst, $tmp, 82);
        imagedestroy($dst); imagedestroy($src);

        $cfg = $this->claimQiniuConf();
        if ($cfg['ak'] === '' || $cfg['sk'] === '') { @unlink($tmp); throw new ValidateException('图片存储未配置'); }
        $key = 'msd/claim/' . (int)$auth['uid'] . '/' . date('Ym') . '/' . substr(hash_file('sha256', $tmp), 0, 20) . '.jpg';
        try {
            $authQ = new \Qiniu\Auth($cfg['ak'], $cfg['sk']);
            $token = $authQ->uploadToken($cfg['bucket']);
            [$ret, $err] = (new \Qiniu\Storage\UploadManager())->putFile($token, $key, $tmp);
            if ($err !== null) throw new \RuntimeException(is_object($err) && method_exists($err, 'message') ? $err->message() : json_encode($err));
            return app('json')->success(['url' => $cfg['domain'] . '/' . ltrim($key, '/')]);
        } catch (\Throwable $e) {
            \think\facade\Log::error('claim upload qiniu failed: ' . $e->getMessage());
            throw new ValidateException('上传失败，请重试');
        } finally {
            @unlink($tmp);
        }
    }

    private function claimQiniuConf(): array
    {
        $read = function (string $key, string $default = '') {
            $v = env($key, null);
            if ($v !== null && $v !== '') return (string)$v;
            foreach (file('/var/www/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
                [$k, $val] = explode('=', $line, 2);
                if (trim($k) === $key) return trim(trim($val), '"\'');
            }
            return $default;
        };
        return [
            'ak' => $read('QINIU_ACCESS_KEY'), 'sk' => $read('QINIU_SECRET_KEY'),
            'bucket' => $read('QINIU_BUCKET', 'meishida-prod'),
            'domain' => rtrim($read('QINIU_DOMAIN', 'https://oss.simadongpin.com'), '/'),
        ];
    }

    /**
     * 我的认领申请状态：0 无申请 / 1 待审 / 2 通过 / 3 驳回
     */
    public function claimStatus()
    {
        $auth = app()->make(JoinTokenService::class)->resolve($this->portalToken());

        $row = Db::name('meishida_portal_claim')
            ->where('uid', (int)$auth['uid'])
            ->order('claim_id', 'desc')
            ->find();
        if (!$row) {
            return app('json')->success(['state' => 0, 'apply' => null]);
        }

        $map = [0 => 1, 1 => 2, 2 => 3];
        return app('json')->success([
            'state' => $map[(int)$row['status']] ?? 0,
            'apply' => [
                'apply_id'    => (int)$row['claim_id'],
                'mer_name'    => (string)$row['mer_name'],
                'mer_id'      => (int)$row['mer_id'],
                'claim_type'  => (string)$row['claim_type'],
                'phone_mask'  => $this->maskPhone((string)$row['contact']),
                'create_time' => (string)$row['create_time'],
                'audit_note'  => (string)$row['audit_note'],
            ],
        ]);
    }
}
