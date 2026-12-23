<?php
// +----------------------------------------------------------------------
// | 每食达：平台代录/编辑 图片上传服务（P1b-2a，2026-12-15）
// | 来源：抽离 SP PortalProductController::upload 的存储/压缩/七牛/去重逻辑（不改 SP 文件），
// |       供 mer 后台 manage/upload（节点 12341，admin 身份）使用。
// | 行为：
// |  - 校验：jpg/jpeg/png/webp、≤10MB、getimagesize 可读；
// |  - sha256 去重（meishida_media_asset）；长边压缩 ≤1500 后转 jpg（与 SP 同口径）；
// |  - 目录：public/uploads/meishida/product/{merId|admin}/Ym/<sha16>.jpg；
// |  - 优先七牛 msd/product/{merId|admin}/Ym/<sha16>.jpg（env/.env 配置），失败保留本地；
// |  - 返回 {asset_id, url, width, height, bytes, kind}；URL 约 60–90 字符（≤128）。
// | 约束：不依赖 SP 写开关（上传权限由 manage/upload 节点控制）；不打印任何凭据。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class ProductMediaService
{
    const ALLOWED_EXTS = ['jpg', 'jpeg', 'png', 'webp'];
    const MAX_BYTES = 10485760; // 10MB
    const MAX_EDGE = 1500;
    const ALLOWED_KINDS = ['main', 'detail', 'shot', 'packaging', 'other'];
    const ASSET_TABLE = 'meishida_media_asset';

    /**
     * 处理上传文件。
     * @param mixed $file      think\File（$request->file('file')）
     * @param int   $merId     0=admin 目录；>0 必须为启用且未删除商户
     * @param string $kind     main|detail|shot|packaging|other
     * @return array{asset_id:int,url:string,width:int,height:int,bytes:int,kind:string,deduped:bool}
     * @throws ValidateException
     */
    public function handle($file, int $merId = 0, string $kind = 'main'): array
    {
        if (!$file) {
            throw new ValidateException('请选择图片');
        }
        if (!in_array($kind, self::ALLOWED_KINDS, true)) {
            $kind = 'other';
        }
        if ($merId < 0) {
            $merId = 0;
        }
        if ($merId > 0) {
            $this->assertMerchantOpen($merId);
        }

        // 兼容：WEB 上传为 UploadedFile（有 getOriginalExtension）；CLI/其它 File 对象按路径兜底
        if (method_exists($file, 'getOriginalExtension')) {
            $ext = strtolower((string)$file->getOriginalExtension());
        } else {
            $ext = strtolower((string)pathinfo((string)$file->getPathname(), PATHINFO_EXTENSION));
        }
        if (!in_array($ext, self::ALLOWED_EXTS, true)) {
            throw new ValidateException('只支持 jpg/png/webp');
        }
        $size = (int)$file->getSize();
        if ($size <= 0) {
            throw new ValidateException('请选择图片');
        }
        if ($size > self::MAX_BYTES) {
            throw new ValidateException('单张不超过 10MB');
        }
        $path = (string)$file->getRealPath();
        if ($path === '' || !is_file($path)) {
            throw new ValidateException('图片上传失败');
        }
        $info = @getimagesize($path);
        if (!$info || empty($info[0]) || empty($info[1])) {
            throw new ValidateException('图片文件无效，请重新选择');
        }
        $w = (int)$info[0];
        $h = (int)$info[1];
        $sha = hash_file('sha256', $path);
        if ($sha === false || $sha === '') {
            throw new ValidateException('图片上传失败');
        }

        // 去重：同 sha256 直接复用（不重复落盘/占七牛空间）
        try {
            $exist = Db::name(self::ASSET_TABLE)->where('sha256', $sha)->find();
        } catch (\Throwable $e) {
            $exist = null;
        }
        if ($exist) {
            return [
                'asset_id' => (int)$exist['asset_id'],
                'url' => (string)$exist['url'],
                'width' => (int)($exist['width'] ?? 0),
                'height' => (int)($exist['height'] ?? 0),
                'bytes' => (int)($exist['bytes'] ?? 0),
                'kind' => (string)$kind,
                'deduped' => true,
            ];
        }

        // 落盘：public/uploads/meishida/product/{merId|admin}/Ym/
        $seg = $merId > 0 ? (string)$merId : 'admin';
        $ym = date('Ym');
        $dir = 'uploads/meishida/product/' . $seg . '/' . $ym;
        $root = root_path() . 'public/' . $dir;
        if (!is_dir($root)) {
            @mkdir($root, 0755, true);
        }
        if (!is_dir($root) || !is_writable($root)) {
            Log::error('meishida agent upload dir not writable: ' . $dir);
            throw new ValidateException('图片上传失败');
        }
        $name = substr($sha, 0, 16) . '.jpg';
        $dest = $root . '/' . $name;

        // 压缩：长边 ≤1500，统一转 jpg（保留透明底白色填充，与 SP 一致）
        $src = null;
        if ($info[2] === IMAGETYPE_PNG) {
            $src = @imagecreatefrompng($path);
        } elseif ($info[2] === IMAGETYPE_WEBP) {
            $src = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : null;
        } else {
            $src = @imagecreatefromjpeg($path);
        }
        $ok = false;
        if ($src) {
            $sw = imagesx($src);
            $sh = imagesy($src);
            $scale = min(1.0, self::MAX_EDGE / max(1, $sw, $sh));
            $nw = max(1, (int)round($sw * $scale));
            $nh = max(1, (int)round($sh * $scale));
            $dst = imagecreatetruecolor($nw, $nh);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $sw, $sh);
            $ok = @imagejpeg($dst, $dest, 82);
            imagedestroy($dst);
            imagedestroy($src);
            if ($ok) {
                $w = $nw;
                $h = $nh;
            }
        }
        if (!$ok) {
            // 压缩失败回退原图移动（同名 jpg；仅当确为图片；保留原字节）
            try {
                $file->move($root, $name);
                $ok = is_file($dest);
            } catch (\Throwable $e) {
                $ok = false;
            }
        }
        if (!$ok || !is_file($dest)) {
            throw new ValidateException('图片上传失败');
        }
        $bytes = (int)@filesize($dest);

        // 优先七牛 CDN；失败保留本地
        $url = 'https://mer.simadongpin.com/' . $dir . '/' . $name;
        $assetPath = $dir . '/' . $name;
        $qkey = 'msd/product/' . $seg . '/' . $ym . '/' . $name;
        $qurl = $this->qiniuPut($dest, $qkey);
        if ($qurl !== '') {
            $url = $qurl;
            $assetPath = $qkey;
            @unlink($dest);
        }

        $assetId = (int)Db::name(self::ASSET_TABLE)->insertGetId([
            'mer_id' => $merId,
            'kind' => $kind,
            'url' => $url,
            'path' => $assetPath,
            'sha256' => $sha,
            'width' => $w,
            'height' => $h,
            'bytes' => $bytes,
            'source' => 'admin_agent',
            'status' => 1,
            'create_time' => date('Y-m-d H:i:s'),
        ]);

        return [
            'asset_id' => $assetId,
            'url' => $url,
            'width' => $w,
            'height' => $h,
            'bytes' => $bytes,
            'kind' => $kind,
            'deduped' => false,
        ];
    }

    /** 商户必须启用且未删除（与代录同口径） */
    private function assertMerchantOpen(int $merId): void
    {
        $m = Db::name('merchant')->where('mer_id', $merId)
            ->field('mer_id,is_del,status,mer_state')->find();
        if (!$m || (int)$m['is_del'] === 1 || (int)$m['status'] !== 1 || (int)$m['mer_state'] !== 1) {
            throw new ValidateException('品牌不存在或已停用');
        }
    }

    /** 读取 Qiniu 配置（env 优先，/var/www/.env 兜底；不打印值） */
    private function qiniuConf(): array
    {
        $read = function (string $key, string $default = '') {
            $v = env($key, null);
            if ($v !== null && $v !== '') {
                return (string)$v;
            }
            $v = getenv($key);
            if ($v !== false && $v !== '') {
                return (string)$v;
            }
            $f = rtrim(root_path(), '/') . '/.env';
            if (is_file($f)) {
                foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                    $line = trim($line);
                    if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
                        continue;
                    }
                    [$k, $val] = explode('=', $line, 2);
                    if (trim($k) === $key) {
                        return trim(trim($val), '"\'');
                    }
                }
            }
            return $default;
        };
        return [
            'ak' => $read('QINIU_ACCESS_KEY'),
            'sk' => $read('QINIU_SECRET_KEY'),
            'bucket' => $read('QINIU_BUCKET', 'meishida-prod'),
            'domain' => rtrim($read('QINIU_DOMAIN', 'https://oss.simadongpin.com'), '/'),
        ];
    }

    /** 上传文件到七牛，返回 CDN URL；失败返回空串 */
    private function qiniuPut(string $localFile, string $key): string
    {
        $c = $this->qiniuConf();
        if ($c['ak'] === '' || $c['sk'] === '' || !is_file($localFile)) {
            return '';
        }
        try {
            if (!class_exists('\\Qiniu\\Auth') || !class_exists('\\Qiniu\\Storage\\UploadManager')) {
                Log::warning('meishida agent upload qiniu sdk missing; fallback local');
                return '';
            }
            $auth = new \Qiniu\Auth($c['ak'], $c['sk']);
            $token = $auth->uploadToken($c['bucket']);
            $mgr = new \Qiniu\Storage\UploadManager();
            [$ret, $err] = $mgr->putFile($token, $key, $localFile);
            if ($err !== null) {
                Log::error('qiniu upload failed: ' . (is_object($err) && method_exists($err, 'message') ? $err->message() : json_encode($err)));
                return '';
            }
            return $c['domain'] . '/' . ltrim($key, '/');
        } catch (\Throwable $e) {
            Log::error('qiniu upload exception: ' . $e->getMessage());
            return '';
        }
    }
}
