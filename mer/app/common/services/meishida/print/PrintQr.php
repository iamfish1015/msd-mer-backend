<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：二维码载体（内容 = 单据号）
// | 两种载体：
// |   svg(text)   → A4 HTML 模板内联 SVG（不依赖 GD/Imagick，直接嵌 <div>）
// |   feieTag(text) → 80mm 飞鹅文本模板里用 <QR> 指令，由机型自行生成
// | 兜底：二维码库缺失/异常时返回可打印的占位文本，绝不因为二维码让整张单打不出来。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\print;

class PrintQr
{
    /** @var PrintConfig */
    protected $config;

    public function __construct(?PrintConfig $config = null)
    {
        $this->config = $config ?: new PrintConfig();
    }

    /** 二维码内容（P0 硬规则：内容 = 单据号，不签名、不加密） */
    public function content(string $docNo): string
    {
        return trim($docNo);
    }

    /** A4 HTML 用：内联 SVG 字符串（失败返回带单号的占位 span） */
    public function svg(string $text): string
    {
        $text = trim($text);
        if ($text === '') return '';
        try {
            if (class_exists('\\Endroid\\QrCode\\QrCode') && class_exists('\\Endroid\\QrCode\\Writer\\SvgWriter')) {
                $qr = \Endroid\QrCode\QrCode::create($text)
                    ->setSize($this->config->qrSize())
                    ->setMargin($this->config->qrMargin());
                $writer = new \Endroid\QrCode\Writer\SvgWriter();
                $result = $writer->write($qr);
                $svg = (string)$result->getString();
                if ($svg !== '') {
                    // 去掉 XML 声明，便于内联到 HTML
                    return preg_replace('/^<\?xml[^>]*\?>/', '', $svg) ?: $svg;
                }
            }
        } catch (\Throwable $e) {
            // 落到占位分支
        }
        return '<span class="qr-fallback">[二维码:' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . ']</span>';
    }

    /** 80mm 飞鹅文本用：<QR> 标签 */
    public function feieTag(string $text): string
    {
        $text = trim($text);
        return $text === '' ? '' : '<QR>' . $text . '</QR>';
    }

    /** ESC/POS 原生二维码指令（GS ( k，模型 2） */
    public function escposBytes(string $text): string
    {
        $text = trim($text);
        if ($text === '') return '';
        $len = strlen($text) + 3;
        $pL = chr($len % 256);
        $pH = chr((int)($len / 256));
        $bytes = chr(0x1D) . chr(0x28) . chr(0x6B) . chr(0x04) . chr(0x00) . chr(0x31) . chr(0x41) . chr(0x32) . chr(0x00); // 模型 2
        $bytes .= chr(0x1D) . chr(0x28) . chr(0x6B) . chr(0x03) . chr(0x00) . chr(0x31) . chr(0x43) . chr(0x06);            // 模块 6
        $bytes .= chr(0x1D) . chr(0x28) . chr(0x6B) . chr(0x03) . chr(0x00) . chr(0x31) . chr(0x45) . chr(0x31);            // 纠错 M
        $bytes .= chr(0x1D) . chr(0x28) . chr(0x6B) . $pL . $pH . chr(0x31) . chr(0x50) . chr(0x30) . $text;               // 存数据
        $bytes .= chr(0x1D) . chr(0x28) . chr(0x6B) . chr(0x03) . chr(0x00) . chr(0x31) . chr(0x51) . chr(0x30);            // 打印
        return $bytes;
    }
}
