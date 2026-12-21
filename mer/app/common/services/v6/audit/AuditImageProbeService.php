<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 商品审核 AI 助手 · 主图尺寸探针（BE-1 · 2026-12-20）
// +----------------------------------------------------------------------
// | 用途：IMG_LOW_RES / IMG_ASPECT_BAD 需要真实宽高，而库里没有历史图的尺寸
// |       （eb_meishida_media_asset 只有新上传的 17 行）。
// | 做法：只对**主图**做一次 HTTP 取头部字节 → getimagesizefromstring，
// |       结果落 eb_msd_audit_image_probe（按 url sha1 缓存）→ 同一 URL 永不重复探测。
// | 安全边界：
// |   · 只允许 http(s)，不跟 file://、内网地址（拒绝 127./10./172.16-31./192.168./localhost）
// |   · 只取前 2MB，4 秒超时；失败落 status=0 缓存 7 天（不反复打 CDN）
// |   · 探针失败**不判** LOW_RES/ASPECT（宁可不判，不误伤）——检测结果里 degraded 标注
// | 开关：msd_audit_image_probe_enabled（默认 1；关掉则两条图片尺寸规则整条不判）
// +----------------------------------------------------------------------

namespace app\common\services\v6\audit;

use think\facade\Db;

class AuditImageProbeService
{
    const TABLE = 'msd_audit_image_probe';

    const CONNECT_TIMEOUT = 2;
    const TIMEOUT = 4;
    const MAX_BYTES = 2097152;      // 2MB
    const FAIL_TTL_SECONDS = 604800; // 失败结果缓存 7 天
    const UA = 'MeishidaAuditProbe/1.0';

    /**
     * 探测一张图；返回 ['status'=>'ok|fail|skip','width'=>int|null,'height'=>int|null,'reason'=>string]
     * 命中缓存直接返回（ok 永久缓存，fail 7 天内复用）。
     */
    public function probe(string $url): array
    {
        $url = trim($url);
        if ($url === '') {
            return ['status' => 'skip', 'width' => null, 'height' => null, 'reason' => 'empty_url'];
        }
        if (!$this->isSafeUrl($url)) {
            return ['status' => 'skip', 'width' => null, 'height' => null, 'reason' => 'unsafe_url'];
        }
        $hash = sha1($url);
        $cached = $this->cached($hash);
        if ($cached !== null) {
            return $cached;
        }
        $res = $this->fetch($url);
        $this->save($hash, $url, $res);
        return $res;
    }

    /** 批量探测（同 URL 去重；返回 url => result） */
    public function probeMany(array $urls): array
    {
        $out = [];
        foreach (array_unique(array_filter(array_map('strval', $urls))) as $u) {
            $out[$u] = $this->probe($u);
        }
        return $out;
    }

    // ==================================================================
    // 内部
    // ==================================================================

    private function cached(string $hash): ?array
    {
        try {
            $row = Db::name(self::TABLE)->where('url_hash', $hash)->find();
        } catch (\Throwable $e) {
            return null;
        }
        if (!$row) return null;
        $status = (int)($row['status'] ?? 0) === 1 ? 'ok' : 'fail';
        if ($status === 'fail') {
            $at = strtotime((string)($row['probed_at'] ?? ''));
            if (!$at || (time() - $at) > self::FAIL_TTL_SECONDS) {
                return null; // 过期失败可重试
            }
        }
        return [
            'status' => $status,
            'width' => $status === 'ok' ? (int)$row['width'] : null,
            'height' => $status === 'ok' ? (int)$row['height'] : null,
            'reason' => (string)($row['reason'] ?? ''),
        ];
    }

    private function save(string $hash, string $url, array $res): void
    {
        $now = AuditSupport::now();
        $row = [
            'url_hash' => $hash,
            'url' => AuditSupport::cut($url, 512),
            'status' => $res['status'] === 'ok' ? 1 : 0,
            'width' => (int)($res['width'] ?? 0),
            'height' => (int)($res['height'] ?? 0),
            'reason' => AuditSupport::cut((string)($res['reason'] ?? ''), 64),
            'probed_at' => $now,
        ];
        try {
            $exist = Db::name(self::TABLE)->where('url_hash', $hash)->value('url_hash');
            if ($exist) {
                Db::name(self::TABLE)->where('url_hash', $hash)->update($row);
            } else {
                Db::name(self::TABLE)->insert($row);
            }
        } catch (\Throwable $e) {
            // 缓存写失败不影响检测结论（下次重探）
        }
    }

    /** 拉图头部字节并解析尺寸 */
    private function fetch(string $url): array
    {
        if (!function_exists('curl_init') || !function_exists('getimagesizefromstring')) {
            return ['status' => 'skip', 'width' => null, 'height' => null, 'reason' => 'no_ext'];
        }
        $buf = '';
        $aborted = false;
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 'fail', 'width' => null, 'height' => null, 'reason' => 'curl_init'];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_USERAGENT => self::UA,
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buf, &$aborted) {
                $len = strlen($chunk);
                if (strlen($buf) + $len > self::MAX_BYTES) {
                    $aborted = true;
                    return 0; // 中止下载（尺寸信息已经在前 N 字节里）
                }
                $buf .= $chunk;
                return $len;
            },
        ]);
        curl_exec($ch);
        $errno = (int)curl_errno($ch);
        curl_close($ch);

        if (strlen($buf) < 64) {
            return ['status' => 'fail', 'width' => null, 'height' => null, 'reason' => 'empty_body_e' . $errno];
        }
        $info = @getimagesizefromstring($buf);
        if (!is_array($info) || empty($info[0]) || empty($info[1])) {
            return ['status' => 'fail', 'width' => null, 'height' => null, 'reason' => 'not_image'];
        }
        // 尺寸解析成功：即使因超 2MB 被中止也认（头部已拿到）
        return ['status' => 'ok', 'width' => (int)$info[0], 'height' => (int)$info[1], 'reason' => $aborted ? 'truncated' : ''];
    }

    /** SSRF 闸：只放过公网 http(s)（拒绝内网/回环/元数据地址） */
    private function isSafeUrl(string $url): bool
    {
        if (!AuditSupport::isHttpUrl($url)) return false;
        $host = (string)parse_url($url, PHP_URL_HOST);
        if ($host === '') return false;
        $lower = strtolower($host);
        if ($lower === 'localhost' || substr($lower, -6) === '.local') return false;
        if (preg_match('/^(127\.|10\.|192\.168\.|169\.254\.|0\.)/', $lower)) return false;
        if (preg_match('/^172\.(1[6-9]|2\d|3[01])\./', $lower)) return false;
        if ($lower === '::1' || strpos($lower, '169.254.169.254') !== false) return false;
        return true;
    }
}
