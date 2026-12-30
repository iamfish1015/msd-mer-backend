<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：浏览器打印驱动（A4 拣货单/交接单/回单 — P0 必做，零硬件成本）
// | OWNER: b2-print
// |
// | 工作方式（接入方式 A）：
// |   后端渲染好 A4 HTML → 本驱动把 HTML 作为「打印件」随任务返回 →
// |   前端收到后新开窗口写入该 HTML 并调用 window.print()（专用 @page/打印样式已在模板里）。
// | 因此本驱动「打印成功」= 打印件已生成并交付前端，落纸动作由浏览器完成；
// | content_snapshot 会完整留档，事后可原样重放（补打/对账）。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\print\driver;

use app\common\services\meishida\print\PrintConfig;
use app\common\services\meishida\print\PrintException;
use app\common\services\meishida\print\PrintErrorCode;

class BrowserDriver extends AbstractPrintDriver
{
    public function __construct(?PrintConfig $config = null)
    {
        parent::__construct($config);
    }

    public function name(): string
    {
        return 'browser';
    }

    public function supportedPapers(): array
    {
        return ['a4', 'label40x60', 'label50x70', 'label60x40'];
    }

    /** 浏览器打印依赖操作员本机浏览器：不做云端探活，状态恒为 2（未知/不适用） */
    public function onlineStatus(array $device): array
    {
        return ['status' => 2, 'detail' => '浏览器打印：由操作员本机浏览器落纸，系统侧不探活'];
    }

    public function print(array $device, array $job): array
    {
        $this->assertPaper($job);
        if ((string)($job['format'] ?? '') !== 'html') {
            throw new PrintException(PrintErrorCode::DEVICE_PAPER_MISMATCH, '浏览器打印只接受 HTML 打印件');
        }
        $html = (string)($job['content'] ?? '');
        if (trim($html) === '') {
            throw new PrintException(PrintErrorCode::DOC_EMPTY, '打印件为空，已阻止打印');
        }
        return [
            'ok' => true,
            'error_code' => '',
            'error_msg' => '',
            'request' => [
                'driver' => 'browser',
                'device_no' => (string)($device['device_no'] ?? ''),
                'paper' => (string)($job['paper'] ?? 'a4'),
                'format' => 'html',
                'bytes' => strlen($html),
                'open_window' => true,
            ],
            'response' => [
                'format' => 'html',
                'content' => $html,
                'note' => '浏览器打印：前端 `window.open()` 写入该 HTML 后 `print()`；内容已留档可重放',
            ],
        ];
    }
}
