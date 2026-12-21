<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：局域网 ESC/POS 驱动（打印机固定 IP，后端直连 9100 端口）
// | OWNER: b2-print
// |
// | P0 交付「骨架」：
// |   1) 文本 → ESC/POS 字节流（初始化/加粗居中/等宽正文/原生二维码/切纸）已完整实现；
// |   2) 真正的 socket 写纸受开关 MSD_ESCPOS_ENABLED 控制，默认 false
// |      → 默认只做「联通性探测 + 字节流生成」，绝不向仓内真机写数据；
// |   3) 打开开关后按 device.ip:device.port 直连发送，超时可控。
// | 跨网段/NAT 打不通是已知限制（见 00-标准模板 §二 方式 B），门店场景请走飞鹅云。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\print\driver;

use app\common\services\meishida\print\PrintConfig;
use app\common\services\meishida\print\PrintErrorCode;
use app\common\services\meishida\print\PrintException;
use app\common\services\meishida\print\PrintQr;

class EscposLocalDriver extends AbstractPrintDriver
{
    /** @var PrintQr */
    protected $qr;

    public function __construct(?PrintConfig $config = null, ?PrintQr $qr = null)
    {
        parent::__construct($config);
        $this->qr = $qr ?: new PrintQr($this->config);
    }

    public function name(): string
    {
        return 'escpos_local';
    }

    public function supportedPapers(): array
    {
        return ['mm80', 'mm58'];
    }

    /** TCP 探测 ip:port 是否可连（不写数据） */
    public function onlineStatus(array $device): array
    {
        $host = trim((string)($device['ip'] ?? ''));
        $port = (int)($device['port'] ?? 0);
        if ($host === '' || $port <= 0) {
            return ['status' => 0, 'detail' => '未配置局域网 IP/端口'];
        }
        $timeout = $this->config->escposConnectTimeoutMs() / 1000;
        $errno = 0;
        $errstr = '';
        $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
        if (!$fp) {
            return ['status' => 0, 'detail' => 'TCP 连接失败：' . ($errstr !== '' ? $errstr : ('errno ' . $errno))];
        }
        fclose($fp);
        return ['status' => 1, 'detail' => 'TCP ' . $host . ':' . $port . ' 可连接'];
    }

    public function print(array $device, array $job): array
    {
        $this->assertPaper($job);
        $bytes = $this->buildBytes($device, $job);
        $host = trim((string)($device['ip'] ?? ''));
        $port = (int)($device['port'] ?? 9100);
        $request = [
            'driver' => 'escpos_local',
            'device_no' => (string)($device['device_no'] ?? ''),
            'target' => $host . ':' . $port,
            'paper' => (string)$job['paper'],
            'bytes' => strlen($bytes),
            'enabled' => $this->config->escposEnabled(),
        ];

        if (!$this->config->escposEnabled()) {
            // 骨架模式：生成字节流但不写纸（P0 不碰真机）
            return [
                'ok' => false,
                'error_code' => PrintErrorCode::NOT_IMPLEMENTED,
                'error_msg' => '局域网 ESC/POS 驱动为 P0 骨架（MSD_ESCPOS_ENABLED=false）：字节流已生成 ' . strlen($bytes) . ' 字节，未写入打印机',
                'request' => $request,
                'response' => [
                    'mode' => 'skeleton',
                    'bytes_preview_hex' => bin2hex(substr($bytes, 0, 48)),
                ],
            ];
        }

        if ($host === '') {
            throw new PrintException(PrintErrorCode::BAD_REQUEST, '局域网打印机未配置 IP');
        }
        $timeout = $this->config->escposConnectTimeoutMs() / 1000;
        $errno = 0;
        $errstr = '';
        $started = microtime(true);
        $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
        if (!$fp) {
            return [
                'ok' => false,
                'error_code' => PrintErrorCode::DEVICE_OFFLINE,
                'error_msg' => '连接打印机失败：' . ($errstr !== '' ? $errstr : ('errno ' . $errno)),
                'request' => $request,
                'response' => ['connected' => false],
            ];
        }
        stream_set_timeout($fp, (int)ceil($this->config->escposWriteTimeoutMs() / 1000));
        $written = @fwrite($fp, $bytes);
        @fflush($fp);
        fclose($fp);
        $ms = (int)round((microtime(true) - $started) * 1000);
        $ok = $written !== false && $written >= strlen($bytes);
        return [
            'ok' => $ok,
            'error_code' => $ok ? '' : PrintErrorCode::PRINT_FAILED,
            'error_msg' => $ok ? '' : '写入字节数不足（' . (int)$written . '/' . strlen($bytes) . '）',
            'request' => $request,
            'response' => ['connected' => true, 'written' => (int)$written, 'duration_ms' => $ms],
        ];
    }

    /** 文本 → ESC/POS 字节流（飞鹅标记 → 原生指令） */
    public function buildBytes(array $device, array $job): string
    {
        $text = (string)($job['content'] ?? '');
        $bytes = "\x1B\x40"; // ESC @ 初始化
        $bytes .= "\x1B\x61\x00"; // 左对齐
        $lines = explode('<BR>', $text);
        foreach ($lines as $line) {
            $bold = strpos($line, '<B>') !== false || strpos($line, '<CB>') !== false;
            $center = strpos($line, '<C>') !== false;
            $clean = preg_replace('/<\/?(B|C|CB|QR|BR)>/', '', $line);
            if (strpos($line, '<QR>') !== false) {
                $qrText = $this->extractQr($line);
                if ($qrText !== '') {
                    $bytes .= $this->qr->escposBytes($qrText);
                }
                continue;
            }
            if ($bold) $bytes .= "\x1B\x45\x01";
            if ($center) $bytes .= "\x1B\x61\x01";
            $bytes .= $this->toGb18030((string)$clean) . "\n";
            if ($center) $bytes .= "\x1B\x61\x00";
            if ($bold) $bytes .= "\x1B\x45\x00";
        }
        if ($this->config->escposCut()) {
            $bytes .= "\n\n\n";
            $bytes .= "\x1D\x56\x42\x00"; // GS V B 0 切纸
        }
        return $bytes;
    }

    protected function extractQr(string $line): string
    {
        if (preg_match('/<QR>(.*?)<\/QR>/s', $line, $m)) return (string)$m[1];
        return '';
    }

    protected function toGb18030(string $s): string
    {
        $out = @iconv('UTF-8', 'GB18030//IGNORE', $s);
        return $out === false ? $s : $out;
    }
}
