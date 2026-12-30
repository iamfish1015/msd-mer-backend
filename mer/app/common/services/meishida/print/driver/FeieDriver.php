<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：飞鹅云驱动（FeieYun Open API）
// | OWNER: b2-print
// |
// | 协议（飞鹅开放接口，POST form 到 http://api.feieyun.cn/Api/Open/）：
// |   user   飞鹅账号
// |   stime  当前秒级时间戳
// |   sig    sha1(user + UKEY + stime)     ← UKEY 只参与签名，不出现在任何日志/接口返回
// |   apiname Open_printMsg / Open_queryPrinterStatus
// |   sn     机器号（设备表 printer_sn）
// |   content 打印内容（自有模板生成的飞鹅标记文本：<CB>/<C>/<B>/<BR>/<QR>）
// |   times  联数
// | 返回 {"msg":"ok","data":"...","ret":0} 成功；失败 msg 为原因。
// |
// | 安全红线：
// |   1) user/ukey 只从 config('meishida_print.feie') 读（源自 .env），不读库、不硬编码；
// |   2) 入库的 request 摘要里 user 打码、sig 只记录「算法」不记录值；
// |   3) 异常信息里不带凭据。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\print\driver;

use app\common\services\meishida\print\PrintConfig;
use app\common\services\meishida\print\PrintErrorCode;
use app\common\services\meishida\print\PrintException;

class FeieDriver extends AbstractPrintDriver
{
    public function __construct(?PrintConfig $config = null)
    {
        parent::__construct($config);
    }

    public function name(): string
    {
        return 'feie';
    }

    public function supportedPapers(): array
    {
        return ['mm80', 'mm58', 'label40x60', 'label50x70', 'label60x40'];
    }

    /** 云平台探活：Open_queryPrinterStatus，返回 data 含"在线"/"离线" */
    public function onlineStatus(array $device): array
    {
        $sn = trim((string)($device['printer_sn'] ?? ''));
        if ($sn === '') {
            return ['status' => 0, 'detail' => '未配置机器号 sn'];
        }
        try {
            $resp = $this->call('Open_queryPrinterStatus', ['sn' => $sn]);
        } catch (PrintException $e) {
            return ['status' => 0, 'detail' => $e->getMessage()];
        }
        $data = (string)($resp['data'] ?? '');
        if (strpos($data, '在线') !== false || stripos($data, 'online') !== false) {
            return ['status' => 1, 'detail' => $data !== '' ? $data : '在线'];
        }
        return ['status' => 0, 'detail' => $data !== '' ? $data : '离线（云平台未返回在线）'];
    }

    public function print(array $device, array $job): array
    {
        $this->assertPaper($job);
        $sn = trim((string)($device['printer_sn'] ?? ''));
        if ($sn === '') {
            throw new PrintException(PrintErrorCode::BAD_REQUEST, '飞鹅打印机未配置机器号 sn');
        }
        $content = (string)($job['content'] ?? '');
        if (trim($content) === '') {
            throw new PrintException(PrintErrorCode::DOC_EMPTY, '打印件为空，已阻止打印');
        }
        // 2026-12-30：飞鹅标签机（40×60 / 50×70 不干胶）走专用接口 Open_printLabelMsg；小票纸仍走 Open_printMsg
        $paper = strtolower(trim((string)($job['paper'] ?? '')));
        $isLabel = \app\common\services\meishida\print\PrintTemplateService::isLabelPaper($paper);
        $apiname = $isLabel ? 'Open_printLabelMsg' : 'Open_printMsg';
        $params = [
            'sn' => $sn,
            'content' => $content,
            'times' => max(1, (int)($job['times'] ?? $this->config->feieTimes())),
        ];
        $resp = $this->call($apiname, $params);
        $ok = (string)($resp['msg'] ?? '') === 'ok';
        return [
            'ok' => $ok,
            'error_code' => $ok ? '' : PrintErrorCode::PRINT_FAILED,
            'error_msg' => $ok ? '' : ('飞鹅返回：' . (string)($resp['msg'] ?? 'unknown')),
            'request' => [
                'driver' => 'feie',
                'apiname' => $apiname,
                'sn' => $sn,
                'user' => $this->config->feieUserMasked(),
                'sig_algo' => 'sha1(user+ukey+stime)',
                'times' => (int)$params['times'],
                'content_bytes' => strlen($content),
                'content_head' => mb_substr(preg_replace('/<[^>]+>/', '', $content), 0, 60),
            ],
            'response' => [
                'msg' => (string)($resp['msg'] ?? ''),
                'ret' => $resp['ret'] ?? null,
                'data' => (string)($resp['data'] ?? ''),
            ],
        ];
    }

    /**
     * 调飞鹅开放接口（唯一出网入口）
     * @return array 解码后的响应
     */
    public function call(string $apiname, array $params = []): array
    {
        $cred = $this->config->feieCredential();
        $user = $cred['user'];
        $ukey = $cred['ukey'];
        $time = time();
        $post = [
            'user' => $user,
            'stime' => $time,
            'sig' => sha1($user . $ukey . $time),
            'apiname' => $apiname,
        ];
        foreach ($params as $k => $v) {
            $post[$k] = $v;
        }
        $raw = $this->httpPost($this->config->feieHost(), $post, $this->config->feieTimeout());
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            // 飞鹅偶发返回非 JSON（网关错误页/超时），按失败处理但不外泄请求体
            return ['msg' => 'invalid_response', 'ret' => -1, 'data' => mb_substr((string)$raw, 0, 120)];
        }
        return $decoded;
    }

    /** 最小 HTTP 表单 POST（不引入额外依赖；curl 优先，回退 stream） */
    protected function httpPost(string $url, array $form, int $timeout): string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($form),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => $timeout,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            ]);
            $out = curl_exec($ch);
            $err = curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($out === false) {
                throw new PrintException(
                    PrintErrorCode::SERVICE_UNAVAILABLE,
                    '飞鹅接口请求失败：' . ($err !== '' ? $err : 'curl error')
                );
            }
            if ($code >= 400) {
                throw new PrintException(PrintErrorCode::PRINT_FAILED, '飞鹅接口返回 HTTP ' . $code);
            }
            return (string)$out;
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => http_build_query($form),
                'timeout' => $timeout,
                'ignore_errors' => true,
            ],
        ]);
        $out = @file_get_contents($url, false, $ctx);
        if ($out === false) {
            throw new PrintException(PrintErrorCode::SERVICE_UNAVAILABLE, '飞鹅接口请求失败（stream）');
        }
        return (string)$out;
    }
}
