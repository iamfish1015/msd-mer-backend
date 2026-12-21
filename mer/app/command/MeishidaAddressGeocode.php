<?php
// +----------------------------------------------------------------------
// | 每食达：存量收货地址经纬度回填（高德 Web 服务 geocode）
// | 用法：php think msd:address-geocode [--limit=50] [--uid=0] [--dry-run]
// | 说明：只处理 longitude/latitude 为 0 或空的地址；失败保留原值
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Cache;
use think\facade\Db;

class MeishidaAddressGeocode extends Command
{
    protected function configure()
    {
        $this->setName('msd:address-geocode')
            ->addOption('limit', null, Option::VALUE_REQUIRED, '单次处理条数', 50)
            ->addOption('uid', null, Option::VALUE_REQUIRED, '仅指定用户；0=全部', 0)
            ->addOption('dry-run', null, Option::VALUE_NONE, '只统计不写库')
            ->setDescription('每食达：存量收货地址经纬度回填');
    }

    protected function execute(Input $input, Output $output)
    {
        $limit = max(1, min(500, (int)$input->getOption('limit')));
        $uid = (int)$input->getOption('uid');
        $dryRun = (bool)$input->getOption('dry-run');
        $key = (string)(env('AMAP_WEB_KEY', '') ?: env('AMAP.WEB_KEY', ''));
        if ($key === '') {
            $output->writeln(json_encode(['error' => 'AMAP_WEB_KEY 未配置'], JSON_UNESCAPED_UNICODE));
            return 1;
        }

        $q = Db::name('user_address')->where('is_del', 0)
            ->where(function ($w) {
                $w->where('longitude', '')->whereOr('longitude', '0')
                    ->whereOr('latitude', '')->whereOr('latitude', '0');
            });
        if ($uid > 0) $q->where('uid', $uid);
        $rows = $q->field('address_id,uid,province,city,district,street,detail,longitude,latitude')
            ->order('address_id asc')->limit($limit)->select()->toArray();

        $result = ['scanned' => count($rows), 'updated' => 0, 'failed' => 0, 'dry_run' => $dryRun, 'samples' => []];
        foreach ($rows as $row) {
            $address = trim((string)$row['province'] . (string)$row['city'] . (string)$row['district']
                . (string)$row['street'] . (string)$row['detail']);
            if (mb_strlen($address) < 5) {
                $result['failed']++;
                continue;
            }
            $cacheKey = 'msd_geo_' . md5($address);
            $loc = Cache::get($cacheKey);
            if (!is_array($loc)) {
                $url = 'https://restapi.amap.com/v3/geocode/geo?' . http_build_query([
                    'key' => $key,
                    'address' => $address,
                    'output' => 'JSON',
                ]);
                $body = $this->get($url);
                $data = json_decode($body, true);
                $geo = is_array($data) && (string)($data['status'] ?? '') === '1' ? ($data['geocodes'][0] ?? null) : null;
                if (!$geo || empty($geo['location'])) {
                    $result['failed']++;
                    if (count($result['samples']) < 5) {
                        $result['samples'][] = ['address_id' => (int)$row['address_id'], 'address' => $address, 'error' => '未匹配'];
                    }
                    continue;
                }
                [$lng, $lat] = array_pad(explode(',', (string)$geo['location']), 2, '');
                $loc = ['lng' => (string)$lng, 'lat' => (string)$lat];
                Cache::set($cacheKey, $loc, 86400 * 30);
            }
            if (!$dryRun) {
                Db::name('user_address')->where('address_id', (int)$row['address_id'])
                    ->update(['longitude' => $loc['lng'], 'latitude' => $loc['lat']]);
            }
            $result['updated']++;
            if (count($result['samples']) < 5) {
                $result['samples'][] = [
                    'address_id' => (int)$row['address_id'],
                    'address' => $address,
                    'lng' => $loc['lng'],
                    'lat' => $loc['lat'],
                ];
            }
            usleep(200000);
        }

        $output->writeln(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        if ((int)$result['updated'] === $limit) {
            $output->writeln('还有更多待处理地址，可再次执行本命令');
        }
        return 0;
    }

    private function get(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $body = curl_exec($ch);
        curl_close($ch);
        return is_string($body) ? $body : '';
    }
}
