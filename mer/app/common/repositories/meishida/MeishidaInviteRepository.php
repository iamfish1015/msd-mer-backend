<?php
// +----------------------------------------------------------------------
// | 每食达二开：G6 邀请码 + 绑定 + 首单奖励（D-517 / D-566 扩展）
// | 口径：
// |   1) 邀请码分三类（create_type）：
// |        merchant = 商户分销码（商户管理员建，买家绑定后成为其下级）
// |        staff    = 商户员工码（管理员代建 / 业务员自建，扫码后成为该商户业务员）
// |        platform = 平台业务员码（平台审批通过的业务员自建，可分销全平台商户）
// |   2) 买家分销绑定只能一次，不可改绑（平台管理另有改绑通道并留流水 D-566）；
// |   3) 绑定复用原生 UserRepository::bindSpread（spread_uid），不另建分销关系；
// |   4) 员工码绑定只写 merchant_staff + staff_log，绝不写 invite_bind / spread_uid；
// |   5) 首单奖励：被邀请人首笔已支付订单后，邀请人 +100 积分、被邀请人 +50 积分；
// |   6) 奖励只发一次，由 msd:invite --sync 幂等补齐，不侵入订单主链。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\repositories\user\UserBillRepository;
use app\common\repositories\user\UserRepository;
use think\exception\ValidateException;
use think\facade\Db;

class MeishidaInviteRepository
{
    const CODE = 'meishida_invite_code';
    const BIND = 'meishida_invite_bind';
    const STAFF = 'meishida_merchant_staff';
    const STAFF_LOG = 'meishida_staff_log';
    const PLATFORM_STAFF = 'meishida_platform_staff';

    const INVITER_POINTS = 100;
    const INVITEE_POINTS = 50;

    const CODE_CHARS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** P0-5：员工显示名列是否已升级（null=未探测） */
    private ?bool $staffNameReady = null;

    /**
     * 商户建码（D-566：merchant=分销码，staff=员工码）
     */
    public function createCode(int $staffUid, int $merId, array $data, string $createType = 'merchant'): array
    {
        if (!in_array($createType, ['merchant', 'staff'], true)) {
            throw new ValidateException('邀请码类型不正确');
        }
        if ($staffUid <= 0 || $merId <= 0) throw new ValidateException('邀请人与商户不能为空');
        $staff = Db::name(self::STAFF)->where('uid', $staffUid)->where('mer_id', $merId)
            ->where('is_del', 0)->find();
        if (!$staff) throw new ValidateException('邀请人不是该商户的员工');
        return $this->insertCode($staffUid, $merId, $data, $createType);
    }

    /**
     * 平台业务员建码（D-566：全平台分销，mer_id=0）
     */
    public function createPlatformCode(int $uid, array $data): array
    {
        $ps = Db::name(self::PLATFORM_STAFF)->where('uid', $uid)->find();
        if (!$ps) throw new ValidateException('您还不是平台业务员');
        if ((int)$ps['status'] !== 1) throw new ValidateException('平台业务员资格未通过或已停用');
        return $this->insertCode($uid, 0, $data, 'platform');
    }

    private function insertCode(int $staffUid, int $merId, array $data, string $createType): array
    {
        $code = strtoupper(trim((string)($data['code'] ?? '')));
        if ($code === '') {
            $code = $this->generateCode();
        } elseif (!preg_match('/^[A-Z0-9]{4,16}$/', $code)) {
            throw new ValidateException('邀请码只能为 4–16 位字母或数字');
        }
        if (Db::name(self::CODE)->where('code', $code)->find()) throw new ValidateException('邀请码已存在');

        $maxUses = max(0, (int)($data['max_uses'] ?? 0));
        $start = (string)($data['start_time'] ?? date('Y-m-d H:i:s'));
        $end = (string)($data['end_time'] ?? '');
        if ($end !== '' && strtotime($end) <= strtotime($start)) throw new ValidateException('结束时间必须晚于开始时间');

        $now = date('Y-m-d H:i:s');
        $id = (int)Db::name(self::CODE)->insertGetId([
            'code' => $code,
            'staff_uid' => $staffUid,
            'mer_id' => $merId,
            'max_uses' => $maxUses,
            'used_count' => 0,
            'start_time' => $start,
            'end_time' => $end === '' ? null : $end,
            'status' => 1,
            'create_type' => $createType,
            'create_time' => $now,
            'update_time' => $now,
        ]);
        return ['code_id' => $id, 'code' => $code, 'create_type' => $createType, 'staff_uid' => $staffUid, 'mer_id' => $merId, 'max_uses' => $maxUses];
    }

    /**
     * 邀请码列表（商家/平台）
     */
    public function listCodes(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::CODE)->alias('c')
            ->leftJoin('user u', 'u.uid = c.staff_uid')
            ->leftJoin('merchant m', 'm.mer_id = c.mer_id');
        if (!empty($where['mer_id'])) $query->where('c.mer_id', (int)$where['mer_id']);
        if (!empty($where['staff_uid'])) $query->where('c.staff_uid', (int)$where['staff_uid']);
        if (!empty($where['create_type'])) $query->where('c.create_type', (string)$where['create_type']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('c.status', (int)$where['status']);
        if (!empty($where['keyword'])) {
            $kw = '%' . trim((string)$where['keyword']) . '%';
            $query->where(function ($q) use ($kw) {
                $q->whereLike('c.code', $kw)->whereOr('u.nickname', 'like', $kw);
            });
        }
        $count = (clone $query)->count();
        $list = $query->field('c.*,u.nickname staff_name,m.mer_name')
            ->order('c.code_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['left_uses'] = (int)$row['max_uses'] > 0 ? max(0, (int)$row['max_uses'] - (int)$row['used_count']) : null;
            $row['bind_count'] = (int)Db::name(self::BIND)->where('code_id', (int)$row['code_id'])->count();
            $row['first_count'] = (int)Db::name(self::BIND)->where('code_id', (int)$row['code_id'])
                ->where('reward_status', 1)->count();
        }
        unset($row);
        return compact('count', 'list');
    }

    /**
     * 停用/启用邀请码
     */
    public function toggleCode(int $codeId, int $status, int $merId = 0, int $staffUid = 0): void
    {
        $query = Db::name(self::CODE)->where('code_id', $codeId);
        if ($merId > 0) $query->where('mer_id', $merId);
        if ($staffUid > 0) $query->where('staff_uid', $staffUid);
        $row = $query->find();
        if (!$row) throw new ValidateException('邀请码不存在');
        Db::name(self::CODE)->where('code_id', $codeId)->update([
            'status' => $status ? 1 : 0,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 平台业务员操作自己的平台码（D-566）
     */
    public function togglePlatformCode(int $codeId, int $status, int $uid): void
    {
        $row = Db::name(self::CODE)->where('code_id', $codeId)->where('staff_uid', $uid)
            ->where('create_type', 'platform')->find();
        if (!$row) throw new ValidateException('邀请码不存在');
        Db::name(self::CODE)->where('code_id', $codeId)->update([
            'status' => $status ? 1 : 0,
            'update_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 校验邀请码可用性（不绑定）
     */
    public function checkCode(string $code): array
    {
        $row = $this->validCodeRow($code);
        $staff = Db::name('user')->where('uid', (int)$row['staff_uid'])->field('uid,nickname')->find();
        return [
            'code' => (string)$row['code'],
            'create_type' => (string)($row['create_type'] ?? 'merchant'),
            'staff_uid' => (int)$row['staff_uid'],
            'staff_name' => $staff['nickname'] ?? '',
            'mer_id' => (int)$row['mer_id'],
            'left_uses' => (int)$row['max_uses'] > 0 ? max(0, (int)$row['max_uses'] - (int)$row['used_count']) : null,
            'end_time' => $row['end_time'],
        ];
    }

    /**
     * 生成邀请码小程序码图（D-568，真机扫码落地）
     * 归属校验：码的 staff_uid 必须是取图人；管理员（$merId>0）可取本商户任意员工码
     * 取图不消耗次数、不改码状态
     */
    public function codeImage(int $codeId, int $uid, array $allowTypes, int $merId = 0): array
    {
        $row = Db::name(self::CODE)->where('code_id', $codeId)->find();
        if (!$row) throw new ValidateException('邀请码不存在');
        $type = (string)($row['create_type'] ?? 'merchant');
        if (!in_array($type, $allowTypes, true)) throw new ValidateException('邀请码类型不匹配');
        $isOwner = (int)$row['staff_uid'] === $uid;
        $isMerAdmin = $merId > 0 && (int)$row['mer_id'] === $merId;
        if (!$isOwner && !$isMerAdmin) throw new ValidateException('只能生成自己邀请码的小程序码');
        $this->assertCodeUsable($row);

        $code = strtoupper((string)$row['code']);
        $page = $type === 'platform'
            ? 'pages/meishida-distribution/platform-staff'
            : 'pages/meishida-merchant/merchant-staff';

        $dir = app()->getRootPath() . 'public/uploads/meishida/qrcode';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ValidateException('码图目录不可写');
        }
        // 码图打开的版本：正式发布前为体验版 trial，上线后由运营把配置改为 release。
        // trial/develop 时页面尚未进入线上版本，必须关掉 check_path 才能出图（否则恒定 41030）。
        $envVersion = 'trial';
        try {
            $cfg = Db::name('system_config_value')->where('mer_id', 0)
                ->where('config_key', 'routine_qrcode_env_version')->value('value');
            if (is_string($cfg) && in_array($cfg, ['release', 'trial', 'develop'], true)) {
                $envVersion = $cfg;
            }
        } catch (\Throwable $e) {
            // 读不到配置就走默认 trial
        }
        // 直连微信接口（SDK 在部分环境下取图失败，店铺码已验证直连可用）
        $content = $this->appCodeUnlimitDirect($code, $page, 430, $envVersion);
        $isPng = is_string($content) && strpos($content, "\x89PNG") === 0;
        $isJpg = is_string($content) && strpos($content, "\xFF\xD8\xFF") === 0;
        if (!$isPng && !$isJpg) {
            $err = '';
            $errcode = 0;
            if (is_string($content)) {
                $json = json_decode($content, true);
                if (is_array($json)) {
                    $err = (string)($json['errmsg'] ?? '');
                    $errcode = (int)($json['errcode'] ?? 0);
                }
            }
            if ($errcode === 41030) {
                throw new ValidateException('小程序发布版本未包含该页面，请先发布含本页面的版本后再生成码图');
            }
            throw new ValidateException('码图生成失败' . ($err !== '' ? '：' . $err . '（' . $errcode . '）' : '，请稍后重试'));
        }
        $file = $type . '_' . $code . ($isJpg ? '.jpg' : '.png');
        if (@file_put_contents($dir . '/' . $file, $content) === false) {
            throw new ValidateException('码图保存失败');
        }
        return [
            'code' => $code,
            'create_type' => $type,
            'page' => $page,
            'image' => rtrim((string)request()->domain(), '/') . '/uploads/meishida/qrcode/' . $file,
            'scan_tip' => $type === 'platform' ? '扫码进入平台业务员页，登录即可绑定' : '扫码进入商户员工页，登录即可加入',
        ];
    }

    /**
     * 直连微信接口生成不限量小程序码（绕开 SDK 兼容问题）
     */
    private function appCodeUnlimitDirect(string $scene, string $page, int $width, string $envVersion): string
    {
        $token = $this->routineAccessToken();
        $url = 'https://api.weixin.qq.com/wxa/getwxacodeunlimit?access_token=' . urlencode($token);
        $payload = json_encode([
            'scene' => $scene,
            'page' => $page,
            'width' => $width,
            'check_path' => false,
            'env_version' => $envVersion,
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
        $raw = is_string($res) ? substr(preg_replace('/\s+/', ' ', $res), 0, 160) : '';
        throw new ValidateException(
            '店铺码生成失败：' . (is_array($json)
                ? (string)($json['errmsg'] ?? '未知错误') . '（' . (int)($json['errcode'] ?? 0) . '）'
                : '返回非图片[' . $raw . ']')
        );
    }

    private function routineAccessToken(): string
    {
        $cacheKey = 'msd_routine_access_token';
        $token = \think\facade\Cache::get($cacheKey);
        if (is_string($token) && $token !== '') return $token;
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
            throw new ValidateException('获取微信 token 失败：' . (string)($json['errmsg'] ?? '未知错误') . '（' . (int)($json['errcode'] ?? 0) . '）');
        }
        \think\facade\Cache::set($cacheKey, $json['access_token'], 7000);
        return (string)$json['access_token'];
    }

    /**
     * D-622 商户公共店铺码（无归属，任何人可扫）
     * 扫码进入 pages/meishida-goods/shop，scene 带 m={mer_id}
     */
    public function storeCodeImage(int $merId): array
    {
        if ($merId <= 0) throw new ValidateException('缺少商户ID');
        $mer = Db::name('merchant')->where('mer_id', $merId)->where('is_del', 0)->find();
        if (!$mer) throw new ValidateException('商户不存在或已关闭');

        $dir = app()->getRootPath() . 'public/uploads/meishida/qrcode';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new ValidateException('码图目录不可写');
        }
        $pngPath = $dir . '/store_' . $merId . '.png';
        $jpgPath = $dir . '/store_' . $merId . '.jpg';
        $urlBase = rtrim((string)request()->domain(), '/') . '/uploads/meishida/qrcode/';
        // 当天已生成则直接复用，避免频繁调用微信接口
        if (is_file($pngPath) && filemtime($pngPath) > strtotime('today')) {
            return [
                'mer_id' => $merId,
                'page' => 'pages/meishida-goods/shop',
                'image' => $urlBase . 'store_' . $merId . '.png',
                'scan_tip' => '扫码进入店铺主页'
            ];
        }
        if (is_file($jpgPath) && filemtime($jpgPath) > strtotime('today')) {
            return [
                'mer_id' => $merId,
                'page' => 'pages/meishida-goods/shop',
                'image' => $urlBase . 'store_' . $merId . '.jpg',
                'scan_tip' => '扫码进入店铺主页'
            ];
        }

        $envVersion = 'trial';
        try {
            $cfg = Db::name('system_config_value')->where('mer_id', 0)
                ->where('config_key', 'routine_qrcode_env_version')->value('value');
            if (is_string($cfg) && in_array($cfg, ['release', 'trial', 'develop'], true)) {
                $envVersion = $cfg;
            }
        } catch (\Throwable $e) {
            // 读不到配置就走默认 trial
        }
        $content = $this->appCodeUnlimitDirect('m=' . $merId, 'pages/meishida-goods/shop', 430, $envVersion);
        $ext = (is_string($content) && strpos($content, "\xFF\xD8\xFF") === 0) ? 'jpg' : 'png';
        $file = 'store_' . $merId . '.' . $ext;
        $path = $dir . '/' . $file;
        if (@file_put_contents($path, $content) === false) {
            throw new ValidateException('店铺码保存失败');
        }
        return [
            'mer_id' => $merId,
            'page' => 'pages/meishida-goods/shop',
            'image' => $urlBase . $file,
            'scan_tip' => '扫码进入店铺主页'
        ];
    }

    /**
     * 绑定分销邀请码（商户码 / 平台码，一个买家只能绑一次）
     */
    public function bind(int $uid, string $code): array
    {
        return $this->doBind($uid, $code, ['merchant', 'platform']);
    }

    /**
     * 绑定平台业务员码（D-566）
     */
    public function bindPlatform(int $uid, string $code): array
    {
        return $this->doBind($uid, $code, ['platform']);
    }

    private function doBind(int $uid, string $code, array $allowedTypes): array
    {
        $code = strtoupper(trim($code));
        if ($code === '') throw new ValidateException('请输入邀请码');
        $row = Db::name(self::CODE)->where('code', $code)->lock(true)->find();
        if (!$row) throw new ValidateException('邀请码不存在');
        $createType = (string)($row['create_type'] ?? 'merchant');
        if ($createType === 'staff') throw new ValidateException('员工邀请码请到商户员工页绑定');
        if (!in_array($createType, $allowedTypes, true)) throw new ValidateException('邀请码类型不匹配');
        $this->assertCodeUsable($row);

        $user = Db::name('user')->where('uid', $uid)->find();
        if (!$user) throw new ValidateException('用户不存在');
        if ((int)$user['spread_uid'] > 0) throw new ValidateException('您已绑定邀请人，不可修改');
        if ((int)$row['staff_uid'] === $uid) throw new ValidateException('不能绑定自己的邀请码');
        if (Db::name(self::BIND)->where('uid', $uid)->find()) throw new ValidateException('您已绑定邀请人，不可修改');

        $staffUid = (int)$row['staff_uid'];
        $staff = Db::name('user')->where('uid', $staffUid)->find();
        if (!$staff) throw new ValidateException('邀请人不存在');
        if ((int)$staff['spread_uid'] === $uid) throw new ValidateException('邀请关系不能互相绑定');
        if ($createType === 'platform') {
            $ps = Db::name(self::PLATFORM_STAFF)->where('uid', $staffUid)->find();
            if (!$ps || (int)$ps['status'] !== 1) throw new ValidateException('邀请人已失效');
        } else {
            $staffRow = Db::name(self::STAFF)->where('uid', $staffUid)->where('mer_id', (int)$row['mer_id'])
                ->where('is_del', 0)->find();
            if (!$staffRow) throw new ValidateException('邀请人已失效');
        }

        Db::transaction(function () use ($uid, $row, $staffUid) {
            $now = date('Y-m-d H:i:s');
            Db::name(self::BIND)->insert([
                'uid' => $uid,
                'code_id' => (int)$row['code_id'],
                'staff_uid' => $staffUid,
                'mer_id' => (int)$row['mer_id'],
                'first_order_id' => 0,
                'reward_status' => 0,
                'reward_inviter_points' => 0,
                'reward_invitee_points' => 0,
                'bind_time' => $now,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            Db::name(self::CODE)->where('code_id', (int)$row['code_id'])
                ->inc('used_count', 1)->update(['update_time' => $now]);

            $userModel = app()->make(UserRepository::class)->get($uid);
            app()->make(UserRepository::class)->bindSpread($userModel, $staffUid);
            $spreadUid = (int)Db::name('user')->where('uid', $uid)->value('spread_uid');
            if ($spreadUid !== $staffUid) throw new ValidateException('绑定失败，请稍后重试');
        });

        $staff = Db::name('user')->where('uid', $staffUid)->field('uid,nickname')->find();
        return [
            'uid' => $uid,
            'create_type' => $createType,
            'staff_uid' => $staffUid,
            'staff_name' => $staff['nickname'] ?? '',
            'bind_time' => date('Y-m-d H:i:s'),
            'reward_status' => 0,
            'reward_note' => '首单支付后发放：邀请人 +' . self::INVITER_POINTS . ' 金币，您 +' . self::INVITEE_POINTS . ' 金币',
        ];
    }

    /**
     * 绑定员工邀请码（D-566：只写 merchant_staff + staff_log，不写分销关系）
     */
    public function bindStaff(int $uid, string $code): array
    {
        $code = strtoupper(trim($code));
        if ($code === '') throw new ValidateException('请输入邀请码');
        $row = Db::name(self::CODE)->where('code', $code)->lock(true)->find();
        if (!$row) throw new ValidateException('邀请码不存在');
        if ((string)($row['create_type'] ?? 'merchant') !== 'staff') throw new ValidateException('该邀请码不是员工邀请码');
        $this->assertCodeUsable($row);

        $merId = (int)$row['mer_id'];
        $inviterUid = (int)$row['staff_uid'];
        if ($merId <= 0) throw new ValidateException('邀请码无效');
        if ($inviterUid === $uid) throw new ValidateException('不能绑定自己的邀请码');
        $inviter = Db::name(self::STAFF)->where('uid', $inviterUid)->where('mer_id', $merId)
            ->where('is_del', 0)->find();
        if (!$inviter) throw new ValidateException('邀请人已失效');

        $exists = Db::name(self::STAFF)->where('mer_id', $merId)->where('uid', $uid)->find();
        if ($exists && (int)$exists['is_del'] === 0) throw new ValidateException('您已是该商户员工');
        $other = Db::name(self::STAFF)->where('uid', $uid)->where('is_del', 0)->where('mer_id', '<>', $merId)->find();
        if ($other) throw new ValidateException('您已绑定其他商户，不可重复加入');

        Db::transaction(function () use ($uid, $merId, $row, $exists, $inviterUid) {
            $now = date('Y-m-d H:i:s');
            if ($exists) {
                Db::name(self::STAFF)->where('id', (int)$exists['id'])
                    ->update(['is_del' => 0, 'role' => 2]);
            } else {
                Db::name(self::STAFF)->insert([
                    'mer_id' => $merId,
                    'uid' => $uid,
                    'role' => 2,
                    'is_del' => 0,
                    'create_time' => time(),
                ]);
            }
            Db::name(self::CODE)->where('code_id', (int)$row['code_id'])
                ->inc('used_count', 1)->update(['update_time' => $now]);
            $this->logStaff($merId, $uid, 2, 'add', 'invite', $inviterUid, '员工邀请码 ' . (string)$row['code']);
        });

        $mer = Db::name('merchant')->where('mer_id', $merId)->field('mer_id,mer_name')->find();
        return [
            'uid' => $uid,
            'mer_id' => $merId,
            'mer_name' => $mer['mer_name'] ?? '',
            'role' => 2,
            'role_name' => '业务员 · 只读',
        ];
    }

    /**
     * 商户员工列表（D-566）
     */
    public function listStaff(int $merId, array $where, int $page, int $limit): array
    {
        $query = Db::name(self::STAFF)->alias('s')
            ->leftJoin('user u', 'u.uid = s.uid')
            ->where('s.mer_id', $merId)->where('s.is_del', 0);
        if (isset($where['role']) && $where['role'] !== '') $query->where('s.role', (int)$where['role']);
        if (!empty($where['keyword'])) {
            $kw = '%' . trim((string)$where['keyword']) . '%';
            $query->where(function ($q) use ($kw) {
                $q->whereLike('u.nickname', $kw)->whereOr('u.phone', 'like', $kw);
            });
        }
        $count = (clone $query)->count();
        // P0-5：店主填的「员工姓名」优先展示（列未升级时不 select，读取行为与升级前完全一致）
        $fields = 's.id,s.mer_id,s.uid,s.role,s.group_type,s.create_time,u.nickname,u.avatar,u.phone';
        if ($this->staffNameColumnReady()) $fields .= ',s.staff_name';
        $list = $query->field($fields)
            ->order('s.role asc,s.id asc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $staffName = trim((string)($row['staff_name'] ?? ''));
            if ($staffName !== '') $row['nickname'] = $staffName;
            $row['phone'] = $this->maskPhone((string)($row['phone'] ?? ''));
            $row['role_name'] = (int)$row['role'] === 1 ? '商户管理员' : '业务员 · 只读';
            // D-778 分组名称（管理员不分组）
            $row['group_type'] = (string)($row['group_type'] ?? '');
            $row['group_name'] = (int)$row['role'] === 1 ? '管理员'
                : (\app\common\repositories\meishida\MerchantProductRepository::groupName($row['group_type']));
            $row['code_count'] = (int)Db::name(self::CODE)->where('staff_uid', (int)$row['uid'])
                ->where('mer_id', $merId)->where('create_type', 'staff')->count();
        }
        unset($row);
        return compact('count', 'list');
    }

    /**
     * 手机号添加员工（D-566；用户须先登录过小程序）
     */
    public function addStaffByPhone(int $merId, string $phone, int $operatorUid, string $groupType = 'general'): array
    {
        $phone = trim($phone);
        $groupType = $this->normalizeGroup($groupType);
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) throw new ValidateException('请输入正确的手机号');
        $user = Db::name('user')->where('phone', $phone)->field('uid,nickname,phone')->find();
        if (!$user) throw new ValidateException('该手机号尚未注册，请让对方先登录小程序');
        $uid = (int)$user['uid'];
        if ($uid === $operatorUid) throw new ValidateException('不能添加自己');

        $exists = Db::name(self::STAFF)->where('mer_id', $merId)->where('uid', $uid)->find();
        if ($exists && (int)$exists['is_del'] === 0) throw new ValidateException('该用户已是本商户员工');
        $other = Db::name(self::STAFF)->where('uid', $uid)->where('is_del', 0)->where('mer_id', '<>', $merId)->find();
        if ($other) throw new ValidateException('该用户已绑定其他商户');

        Db::transaction(function () use ($merId, $uid, $exists, $operatorUid, $groupType) {
            if ($exists) {
                Db::name(self::STAFF)->where('id', (int)$exists['id'])->update(['is_del' => 0, 'role' => 2, 'group_type' => $groupType]);
            } else {
                Db::name(self::STAFF)->insert([
                    'mer_id' => $merId,
                    'uid' => $uid,
                    'role' => 2,
                    'group_type' => $groupType,
                    'is_del' => 0,
                    'create_time' => time(),
                ]);
            }
            $this->logStaff($merId, $uid, 2, 'add', 'merchant', $operatorUid, '手机号添加 · 分组 ' . $groupType);
        });

        return [
            'uid' => $uid, 'nickname' => (string)$user['nickname'], 'phone' => $this->maskPhone($phone),
            'role' => 2, 'role_name' => '业务员 · 只读', 'group_type' => $groupType,
            'group_name' => \app\common\repositories\meishida\MerchantProductRepository::groupName($groupType),
        ];
    }

    /** D-778 合法分组校验（空=只读） */
    private function normalizeGroup(string $groupType): string
    {
        $groupType = trim($groupType);
        return in_array($groupType, ['operation', 'sales', 'service', 'finance', 'general'], true) ? $groupType : 'general';
    }

    /** D-778 修改员工分组（管理员操作） */
    public function setStaffGroup(int $merId, int $uid, string $groupType, int $operatorUid): array
    {
        $groupType = $this->normalizeGroup($groupType);
        $row = Db::name(self::STAFF)->where('mer_id', $merId)->where('uid', $uid)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('该员工不存在');
        if ((int)$row['role'] === 1) throw new ValidateException('商户管理员不可改分组');
        Db::name(self::STAFF)->where('id', (int)$row['id'])->update(['group_type' => $groupType]);
        $this->logStaff($merId, $uid, 2, 'group', 'merchant', $operatorUid, '分组改为 ' . $groupType);
        return ['uid' => $uid, 'group_type' => $groupType, 'group_name' => \app\common\repositories\meishida\MerchantProductRepository::groupName($groupType)];
    }

    /**
     * 移除员工（软删 + 流水；管理员不可移除）
     */
    public function removeStaff(int $merId, int $uid, int $operatorUid): void
    {
        $row = Db::name(self::STAFF)->where('mer_id', $merId)->where('uid', $uid)->where('is_del', 0)->find();
        if (!$row) throw new ValidateException('该员工不存在');
        if ((int)$row['role'] === 1) throw new ValidateException('商户管理员不可移除');
        if ($uid === $operatorUid) throw new ValidateException('不能移除自己');
        Db::transaction(function () use ($row, $merId, $uid, $operatorUid) {
            Db::name(self::STAFF)->where('id', (int)$row['id'])->update(['is_del' => 1]);
            $this->logStaff($merId, $uid, (int)$row['role'], 'remove', 'merchant', $operatorUid);
        });
    }

    /** 员工变更流水（D-566） */
    private function logStaff(int $merId, int $uid, int $role, string $action, string $operatorType, int $operatorUid, string $reason = ''): void
    {
        Db::name(self::STAFF_LOG)->insert([
            'mer_id' => $merId,
            'uid' => $uid,
            'role' => $role,
            'action' => $action,
            'operator_type' => $operatorType,
            'operator_uid' => $operatorUid,
            'reason' => $reason,
            'create_time' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * 我的邀请（业务员看码与邀请数；被邀请人看邀请人）
     */
    public function my(int $uid): array
    {
        $user = Db::name('user')->where('uid', $uid)->field('uid,nickname,spread_uid,spread_time')->find();
        // scope-batch2（2026-12-20）：原实现取第一条绑定（role asc,id asc），
        // 一账号多店时（uid18）「我的邀请」的 mer_name / staff_role 会显示别家店。
        // 统一走 MerchantProductRepository::scopedStaffRow()（fail-closed）。
        // C 端契约保持：普通买家（无任何商户绑定）仍返回空商户信息，不报错；
        // 真歧义（MERCHANT_AMBIGUOUS）原样抛出，绝不静默挑一家店。
        $staffRow = null;
        try {
            $staffRow = app()->make(MerchantProductRepository::class)->scopedStaffRow($uid);
        } catch (ValidateException $e) {
            if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw $e;
            }
            $staffRow = null;
        }
        $psRow = Db::name(self::PLATFORM_STAFF)->where('uid', $uid)->find();

        $codes = [];
        $inviteCount = 0;
        $firstCount = 0;
        if ($staffRow || $psRow) {
            $codes = Db::name(self::CODE)->where('staff_uid', $uid)->order('code_id desc')->select()->toArray();
            foreach ($codes as &$c) {
                $c['left_uses'] = (int)$c['max_uses'] > 0 ? max(0, (int)$c['max_uses'] - (int)$c['used_count']) : null;
            }
            unset($c);
            $inviteCount = (int)Db::name(self::BIND)->where('staff_uid', $uid)->count();
            $firstCount = (int)Db::name(self::BIND)->where('staff_uid', $uid)->where('reward_status', 1)->count();
        }

        $bind = Db::name(self::BIND)->where('uid', $uid)->find();
        $inviter = null;
        if ($bind) {
            $inviter = Db::name('user')->where('uid', (int)$bind['staff_uid'])->field('uid,nickname,avatar')->find();
        }
        $merName = $staffRow ? (string)Db::name('merchant')->where('mer_id', (int)$staffRow['mer_id'])->value('mer_name') : '';

        return [
            'uid' => $uid,
            'is_staff' => (bool)$staffRow,
            'mer_id' => (int)($staffRow['mer_id'] ?? 0),
            'mer_name' => $merName,
            'staff_role' => (int)($staffRow['role'] ?? 0),
            'is_platform_staff' => $psRow && (int)$psRow['status'] === 1,
            'platform_status' => $psRow ? (int)$psRow['status'] : -1,
            'platform_rate' => (float)($psRow['rate'] ?? 0),
            'platform_fail_msg' => (string)($psRow['fail_msg'] ?? ''),
            'codes' => $codes,
            'invite_count' => $inviteCount,
            'first_count' => $firstCount,
            'bound' => (bool)$bind,
            'inviter' => $inviter,
            'bind_time' => $bind['bind_time'] ?? null,
            'reward_status' => (int)($bind['reward_status'] ?? 0),
            'reward_inviter_points' => (int)($bind['reward_inviter_points'] ?? 0),
            'reward_invitee_points' => (int)($bind['reward_invitee_points'] ?? 0),
            'first_order_id' => (int)($bind['first_order_id'] ?? 0),
        ];
    }

    /**
     * 我的客户（业务员）
     */
    public function team(int $staffUid, int $page, int $limit): array
    {
        $query = Db::name(self::BIND)->alias('b')
            ->leftJoin('user u', 'u.uid = b.uid')
            ->where('b.staff_uid', $staffUid);
        $count = (clone $query)->count();
        $list = $query->field('b.*,u.nickname,u.avatar,u.phone')
            ->order('b.bind_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['phone'] = $this->maskPhone((string)($row['phone'] ?? ''));
            $row['order_count'] = (int)Db::name('store_order')->where('uid', (int)$row['uid'])
                ->where('paid', 1)->where('is_del', 0)->where('status', '>=', 0)->count();
            $row['first_pay_time'] = Db::name('store_order')->where('uid', (int)$row['uid'])
                ->where('paid', 1)->where('is_del', 0)->where('status', '>=', 0)
                ->order('pay_time asc,order_id asc')->value('pay_time');
        }
        unset($row);
        return compact('count', 'list');
    }

    /**
     * 商家/平台邀请记录
     */
    public function records(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::BIND)->alias('b')
            ->leftJoin('user u', 'u.uid = b.uid')
            ->leftJoin('user s', 's.uid = b.staff_uid')
            ->leftJoin(self::CODE . ' c', 'c.code_id = b.code_id');
        if (!empty($where['mer_id'])) $query->where('b.mer_id', (int)$where['mer_id']);
        if (!empty($where['staff_uid'])) $query->where('b.staff_uid', (int)$where['staff_uid']);
        if (isset($where['reward_status']) && $where['reward_status'] !== '') {
            $query->where('b.reward_status', (int)$where['reward_status']);
        }
        $count = (clone $query)->count();
        $list = $query->field('b.*,u.nickname,u.phone,c.code,s.nickname staff_name')
            ->order('b.bind_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row['phone'] = $this->maskPhone((string)($row['phone'] ?? ''));
        }
        unset($row);
        return compact('count', 'list');
    }

    /**
     * 首单奖励同步（cron 幂等）
     */
    public function syncFirstOrderRewards(int $limit = 200): array
    {
        $rows = Db::name(self::BIND)->where('reward_status', 0)->order('bind_id asc')->limit($limit)->select()->toArray();
        $granted = 0;
        $skipped = 0;
        foreach ($rows as $row) {
            $order = Db::name('store_order')->where('uid', (int)$row['uid'])
                ->where('paid', 1)->where('is_del', 0)->where('status', '>=', 0)
                ->order('pay_time asc,order_id asc')->field('order_id,pay_time')->find();
            if (!$order) { $skipped++; continue; }

            Db::transaction(function () use ($row, $order, &$granted) {
                $locked = Db::name(self::BIND)->where('bind_id', (int)$row['bind_id'])
                    ->where('reward_status', 0)->lock(true)->find();
                if (!$locked) return;
                $this->grantIntegral((int)$row['staff_uid'], self::INVITER_POINTS, 'spread',
                    '邀请好友', '被邀请人首单奖励', (int)$order['order_id']);
                $this->grantIntegral((int)$row['uid'], self::INVITEE_POINTS, 'sys_inc',
                    '首单奖励', '受邀首单奖励', (int)$order['order_id']);
                Db::name(self::BIND)->where('bind_id', (int)$row['bind_id'])->update([
                    'first_order_id' => (int)$order['order_id'],
                    'reward_status' => 1,
                    'reward_inviter_points' => self::INVITER_POINTS,
                    'reward_invitee_points' => self::INVITEE_POINTS,
                    'update_time' => date('Y-m-d H:i:s'),
                ]);
                $granted++;
            });
        }
        return ['scanned' => count($rows), 'granted' => $granted, 'waiting' => $skipped];
    }

    // ---------------------------------------------------------------- helpers

    private function validCodeRow(string $code): array
    {
        $code = strtoupper(trim($code));
        if ($code === '') throw new ValidateException('请输入邀请码');
        $row = Db::name(self::CODE)->where('code', $code)->find();
        if (!$row) throw new ValidateException('邀请码不存在');
        $this->assertCodeUsable($row);
        return $row;
    }

    private function assertCodeUsable(array $row): void
    {
        if ((int)$row['status'] !== 1) throw new ValidateException('邀请码已停用');
        $now = time();
        if (!empty($row['start_time']) && strtotime($row['start_time']) > $now) throw new ValidateException('邀请码未到生效时间');
        if (!empty($row['end_time']) && strtotime($row['end_time']) < $now) throw new ValidateException('邀请码已过期');
        if ((int)$row['max_uses'] > 0 && (int)$row['used_count'] >= (int)$row['max_uses']) {
            throw new ValidateException('邀请码使用次数已满');
        }
    }

    private function generateCode(): string
    {
        for ($i = 0; $i < 30; $i++) {
            $code = '';
            for ($j = 0; $j < 8; $j++) {
                $code .= self::CODE_CHARS[random_int(0, strlen(self::CODE_CHARS) - 1)];
            }
            if (!Db::name(self::CODE)->where('code', $code)->find()) return $code;
        }
        throw new ValidateException('邀请码生成失败，请重试');
    }

    private function grantIntegral(int $uid, int $points, string $type, string $title, string $mark, int $linkId = 0): void
    {
        if ($uid <= 0 || $points <= 0) return;
        $user = Db::name('user')->where('uid', $uid)->lock(true)->find();
        if (!$user) return;
        $balance = (int)$user['integral'] + $points;
        Db::name('user')->where('uid', $uid)->update(['integral' => $balance]);
        app()->make(UserBillRepository::class)->incBill($uid, 'integral', $type, [
            'link_id' => $linkId,
            'status' => 1,
            'title' => $title,
            'number' => $points,
            'mark' => $mark,
            'balance' => $balance,
        ]);
    }

    private function maskPhone(string $phone): string
    {
        if (strlen($phone) < 7) return $phone;
        return substr($phone, 0, 3) . '****' . substr($phone, -4);
    }

    /** P0-5：员工显示名列（staff_name）是否已升级；未升级时列表行为与升级前完全一致 */
    private function staffNameColumnReady(): bool
    {
        if ($this->staffNameReady !== null) return $this->staffNameReady;
        try {
            $rows = Db::query(
                "SELECT COUNT(*) AS c FROM information_schema.columns WHERE table_schema = DATABASE() "
                . "AND table_name = 'eb_" . self::STAFF . "' AND column_name = 'staff_name'"
            );
            $this->staffNameReady = (int)($rows[0]['c'] ?? 0) > 0;
        } catch (\Throwable $e) {
            $this->staffNameReady = false;
        }
        return $this->staffNameReady;
    }
}
