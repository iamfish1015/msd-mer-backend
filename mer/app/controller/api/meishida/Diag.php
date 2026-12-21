<?php
// 每食达 · 前端卡死诊断收集（匿名、无鉴权）
// 用途：商户 PC 端看门狗检测到主线程阻塞后上报面包屑，落 JSONL 便于排查
// 设计：任何异常都返回 200；不落敏感信息；单 IP 限流 30 次/分钟

namespace app\controller\api\meishida;

use think\Request;
use think\Response;

class Diag
{
    public function stall(Request $request): Response
    {
        $ok = json(['code' => 1, 'message' => 'ok'], 200);
        try {
            // 简单限流（文件计数）
            $ip = (string)($request->ip() ?: 'unknown');
            $dir = runtime_path() . 'diag';
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $rateFile = $dir . '/rate_' . md5($ip) . '_' . date('YmdHi');
            $cnt = is_file($rateFile) ? (int)@file_get_contents($rateFile) : 0;
            if ($cnt > 30) {
                return $ok;
            }
            @file_put_contents($rateFile, (string)($cnt + 1));

            $raw = (string)$request->getContent();
            if ($raw === '' || strlen($raw) > 16384) {
                return $ok;
            }
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                return $ok;
            }
            $record = [
                'at'         => date('Y-m-d H:i:s'),
                'ip'         => substr(md5($ip), 0, 8),
                'eventId'    => substr((string)($data['eventId'] ?? ''), 0, 64),
                'sessionId'  => substr((string)($data['sessionId'] ?? ''), 0, 32),
                'buildId'    => substr((string)($data['buildId'] ?? ''), 0, 32),
                'entry'      => substr((string)($data['entry'] ?? ''), 0, 96),
                'url'        => substr((string)($data['url'] ?? ''), 0, 128),
                'blockedMs'  => (int)($data['blockedMs'] ?? 0),
                'blockedAt'  => substr((string)($data['blockedAt'] ?? ''), 0, 40),
                'detectedAt' => substr((string)($data['detectedAt'] ?? ''), 0, 40),
                'mode'       => substr((string)($data['mode'] ?? ''), 0, 32),
                'neverRecovered' => (int)!empty($data['neverRecovered']),
                'ua'         => substr((string)($data['ua'] ?? ''), 0, 220),
                'breadcrumbs' => is_array($data['breadcrumbs'] ?? null) ? array_slice($data['breadcrumbs'], -8) : [],
                'extra'      => is_array($data['extra'] ?? null) ? $data['extra'] : null,
            ];
            $line = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            @file_put_contents($dir . '/stall-' . date('Ymd') . '.jsonl', $line, FILE_APPEND);
        } catch (\Throwable $e) {
            // 静默：诊断接口绝不影响业务
        }
        return $ok;
    }
}
