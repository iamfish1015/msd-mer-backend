<?php
// +----------------------------------------------------------------------
// | 每食达二开：P2 入驻站点地图代理（高德 Web 服务）
// | 路由：POST /api/meishida/join/regeo、/staticmap
// | 说明：Key 只存服务端 .env（AMAP_WEB_KEY），前端只拿省市区与静态图；
// |       必须携带 join_token；同 uid 每小时限 120 次。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\JoinTokenService;
use crmeb\basic\BaseController;
use think\exception\ValidateException;
use think\facade\Cache;
use think\facade\Log;

class JoinMapController extends BaseController
{
    const HOUR_LIMIT = 120;

    public function regeo()
    {
        $auth = $this->auth();
        $location = $this->locationParam();
        $this->rateLimit((int)$auth['uid']);

        $cacheKey = 'msd_join_regeo_' . md5($location);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) return app('json')->success($cached);

        $url = 'https://restapi.amap.com/v3/geocode/regeo?' . http_build_query([
            'key' => $this->amapKey(),
            'location' => $location,
            'extensions' => 'all',
            'radius' => 1000,
            'output' => 'JSON',
        ]);
        $body = $this->amapGet($url);
        $data = json_decode($body, true);
        if (!is_array($data) || (string)($data['status'] ?? '') !== '1') {
            Log::warning('join regeo failed: ' . mb_substr((string)$body, 0, 200));
            throw new ValidateException('没能识别位置，请手动填写地址');
        }
        $comp = $data['regeocode']['addressComponent'] ?? [];
        $result = [
            'province' => $this->str($comp['province'] ?? ''),
            'city' => $this->str($comp['city'] ?? ''),
            'district' => $this->str($comp['district'] ?? ''),
            'address' => $this->str($data['regeocode']['formatted_address'] ?? ''),
        ];
        Cache::set($cacheKey, $result, 86400);

        return app('json')->success($result);
    }

    /** 地址转坐标：填写外地地址后自动跳到对应地图位置 */
    public function geocode()
    {
        $auth = $this->auth();
        $address = trim((string)$this->request->param('address', ''));
        if ($address === '' || mb_strlen($address) < 4) {
            throw new ValidateException('请填写更完整的地址，例如：南宁市青秀区XX路XX号');
        }
        $this->rateLimit((int)$auth['uid']);

        $cacheKey = 'msd_join_geocode_' . md5($address);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) return app('json')->success($cached);

        $url = 'https://restapi.amap.com/v3/geocode/geo?' . http_build_query([
            'key' => $this->amapKey(),
            'address' => $address,
            'output' => 'JSON',
        ]);
        $body = $this->amapGet($url);
        $data = json_decode($body, true);
        if (!is_array($data) || (string)($data['status'] ?? '') !== '1' || empty($data['geocodes'][0]['location'])) {
            Log::warning('join geocode failed: ' . mb_substr((string)$body, 0, 200));
            throw new ValidateException('没找到这个地址，请补充城市/区或在地图上拖动定位');
        }
        $g = $data['geocodes'][0];
        [$lng, $lat] = array_pad(explode(',', (string)$g['location']), 2, '');
        $result = [
            'lng' => (string)$lng,
            'lat' => (string)$lat,
            'province' => $this->str($g['province'] ?? ''),
            'city' => $this->str($g['city'] ?? ''),
            'district' => $this->str($g['district'] ?? ''),
            'formatted_address' => $this->str($g['formatted_address'] ?? ''),
            'level' => $this->str($g['level'] ?? ''),
        ];
        Cache::set($cacheKey, $result, 86400);
        return app('json')->success($result);
    }

    public function staticMap()
    {
        $auth = $this->auth();
        $location = $this->locationParam();
        $this->rateLimit((int)$auth['uid']);

        $zoom = max(12, min(18, (int)$this->request->param('zoom', 16)));
        $cacheKey = 'msd_join_staticmap_' . md5($location . '_' . $zoom);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return app('json')->success(['img' => $cached]);
        }

        $url = 'https://restapi.amap.com/v3/staticmap?' . http_build_query([
            'key' => $this->amapKey(),
            'location' => $location,
            'zoom' => $zoom,
            'size' => '600*360',
            'scale' => 2,
            'markers' => 'mid,0xFF0000,1:' . $location,
            'traffic' => 0,
        ]);
        $body = $this->amapGet($url);
        // 高德出错时返回 JSON；正常返回 PNG
        if (strpos($body, '{') === 0) {
            Log::warning('join staticmap failed: ' . mb_substr($body, 0, 200));
            throw new ValidateException('地图预览生成失败，请手动填写地址');
        }
        $img = 'data:image/png;base64,' . base64_encode($body);
        Cache::set($cacheKey, $img, 3600);

        return app('json')->success(['img' => $img]);
    }

    // ===== 内部工具 =====

    private function auth(): array
    {
        $token = (string)$this->request->header('x-join-token', '');
        if ($token === '') $token = (string)$this->request->param('join_token', '');
        if ($token === '') $token = (string)$this->request->post('join_token', '');
        return app()->make(JoinTokenService::class)->resolve(trim($token));
    }

    private function locationParam(): string
    {
        $location = trim((string)$this->request->param('location', ''));
        if (!preg_match('/^-?\d{1,3}(?:\.\d{1,6})?,-?\d{1,3}(?:\.\d{1,6})?$/', $location)) {
            throw new ValidateException('坐标格式不正确');
        }
        [$lng, $lat] = array_map('floatval', explode(',', $location));
        if ($lng < 73 || $lng > 136 || $lat < 3 || $lat > 54) {
            throw new ValidateException('坐标超出服务范围');
        }
        return $lng . ',' . $lat;
    }

    private function rateLimit(int $uid): void
    {
        $key = 'msd_join_map_' . $uid . '_' . date('YmdH');
        $count = (int)Cache::get($key, 0);
        if ($count >= self::HOUR_LIMIT) {
            throw new ValidateException('地图请求太频繁，请稍后再试');
        }
        Cache::set($key, $count + 1, 3600);
    }

    private function amapKey(): string
    {
        $key = (string)(env('AMAP_WEB_KEY', '') ?: env('AMAP.WEB_KEY', ''));
        if ($key === '') {
            throw new ValidateException('地图服务未配置');
        }
        return $key;
    }

    private function amapGet(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'meishida-join/2.0',
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false || $code !== 200) {
            Log::warning('join amap http failed: ' . $code . ' ' . $err);
            throw new ValidateException('地图服务暂时不可用，请稍后重试');
        }
        return (string)$body;
    }

    private function str($v): string
    {
        if (is_array($v)) return '';
        return trim((string)$v);
    }
}
