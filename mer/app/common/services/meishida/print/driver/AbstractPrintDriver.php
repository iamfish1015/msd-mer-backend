<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打印驱动契约
// | OWNER: b2-print
// | 三个 P0 驱动：browser（A4 浏览器打印）/ escpos_local（局域网 9100，骨架）/ feie（飞鹅云）
// | 驱动只负责「把内容送到纸上/云平台」；取数、模板、留痕、补打规则都在 PrinterService。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\print\driver;

use app\common\services\meishida\print\PrintConfig;
use app\common\services\meishida\print\PrintErrorCode;
use app\common\services\meishida\print\PrintException;

abstract class AbstractPrintDriver
{
    /** @var PrintConfig */
    protected $config;

    public function __construct(?PrintConfig $config = null)
    {
        $this->config = $config ?: new PrintConfig();
    }

    /** 驱动名（与 eb_meishida_print_device.driver 一致） */
    abstract public function name(): string;

    /** 支持的纸型 */
    abstract public function supportedPapers(): array;

    /**
     * 查询在线状态
     * @param array $device 设备行
     * @return array{status:int,detail:string}  status: 0=离线 1=在线 2=未知/不适用
     */
    abstract public function onlineStatus(array $device): array;

    /**
     * 执行打印
     * @param array $device 设备行
     * @param array $job ['doc_no'=>string,'paper'=>string,'format'=>'html'|'text','content'=>string,'task_no'=>string,'reprint'=>int]
     * @return array{
     *   ok:bool, error_code:string, error_msg:string,
     *   request:array,   // 可入库的请求摘要（已脱敏，绝不含凭据明文）
     *   response:array   // 可入库的回执摘要
     * }
     */
    abstract public function print(array $device, array $job): array;

    /** 测试打印（默认打一张"测试页"，内容由驱动自带） */
    public function testPrint(array $device): array
    {
        $now = date('Y-m-d H:i:s');
        $deviceNo = (string)($device['device_no'] ?? '');
        $name = (string)($device['device_name'] ?? $deviceNo);
        if ($this->name() === 'browser') {
            $html = '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><title>测试打印 '
                . htmlspecialchars($deviceNo, ENT_QUOTES, 'UTF-8') . '</title>'
                . '<style>@page{size:A4;margin:15mm}body{font-family:"Microsoft YaHei",sans-serif;font-size:14px}'
                . 'h1{font-size:22px}table{border-collapse:collapse;width:70%}td{border:1px solid #000;padding:6px 10px}</style>'
                . '</head><body><h1>打印机测试页</h1>'
                . '<table><tr><td>设备编号</td><td>' . htmlspecialchars($deviceNo, ENT_QUOTES, 'UTF-8') . '</td></tr>'
                . '<tr><td>设备名称</td><td>' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</td></tr>'
                . '<tr><td>接入方式</td><td>browser（浏览器打印 A4）</td></tr>'
                . '<tr><td>纸型</td><td>' . htmlspecialchars((string)($device['paper'] ?? ''), ENT_QUOTES, 'UTF-8') . '</td></tr>'
                . '<tr><td>测试时间</td><td>' . htmlspecialchars($now, ENT_QUOTES, 'UTF-8') . '</td></tr></table>'
                . '<p>如果你看到这张纸，说明 A4 打印机与浏览器打印链路正常。</p>'
                . '<p>对齐检查：|----+----+----+----+----+----+----|</p>'
                . '<p>字迹检查：应为清晰黑字，无断线、无重影。</p></body></html>';
            return [
                'ok' => true,
                'error_code' => '',
                'error_msg' => '',
                'request' => ['driver' => 'browser', 'device_no' => $deviceNo, 'paper' => 'a4', 'bytes' => strlen($html)],
                'response' => ['format' => 'html', 'content' => $html, 'note' => '浏览器打印：前端拿到 HTML 后调用 window.print()'],
            ];
        }
        $paper = (string)($device['paper'] ?? 'mm80');
        if (\app\common\services\meishida\print\PrintTemplateService::isLabelPaper($paper)) {
            [$wmm, $hmm] = \app\common\services\meishida\print\PrintTemplateService::labelDims($paper, 'portrait');
            $safeNo = str_replace(['<', '>'], ['&lt;', '&gt;'], $deviceNo);
            $content = '<SIZE>' . $wmm . ',' . $hmm . '</SIZE><DIRECTION>1</DIRECTION>'
                . '<TEXT x="10" y="10" font="12" w="1" h="1" r="0">打印测试页</TEXT>'
                . '<TEXT x="10" y="40" font="12" w="1" h="1" r="0">' . $safeNo . '</TEXT>'
                . '<TEXT x="10" y="70" font="12" w="1" h="1" r="0">纸型 ' . $paper . '</TEXT>'
                . '<QR x="' . max(10, $wmm * 8 - 96) . '" y="' . max(10, $hmm * 8 - 96) . '" e="L" w="3">TEST-' . date('YmdHis') . '</QR>';
            $job = [
                'doc_no' => 'TEST-' . date('YmdHis'),
                'paper' => $paper,
                'format' => 'text',
                'content' => $content,
                'task_no' => '',
                'reprint' => 0,
            ];
            return $this->print($device, $job);
        }
        $job = [
            'doc_no' => 'TEST-' . date('YmdHis'),
            'paper' => $paper,
            'format' => 'text',
            'content' => $this->buildTestText($device, $now),
            'task_no' => '',
            'reprint' => 0,
        ];
        return $this->print($device, $job);
    }

    /** 80mm 测试页文本（飞鹅标记格式） */
    protected function buildTestText(array $device, string $now): string
    {
        $lines = [
            '<C><B>打印测试页</B></C>',
            '--------------------------------',
            '设备编号：' . (string)($device['device_no'] ?? ''),
            '设备名称：' . (string)($device['device_name'] ?? ''),
            '接入方式：' . $this->name(),
            '机器号sn：' . (string)($device['printer_sn'] ?? ''),
            '纸型：' . (string)($device['paper'] ?? ''),
            '测试时间：' . $now,
            '--------------------------------',
            '对齐检查：|----+----+----+----|',
            '中文宽度检查：拣货单 80mm 1234',
            '二维码测试：',
            '<C><QR>TEST-' . date('YmdHis') . '</QR></C>',
            '',
            '',
        ];
        return implode('<BR>', $lines);
    }

    /** 纸型断言（不匹配抛业务异常，避免 80mm 机收到 A4 内容打半张） */
    protected function assertPaper(array $job): void
    {
        $paper = (string)($job['paper'] ?? '');
        if (!in_array($paper, $this->supportedPapers(), true)) {
            throw new PrintException(
                PrintErrorCode::DEVICE_PAPER_MISMATCH,
                '驱动 ' . $this->name() . ' 不支持纸型 ' . $paper
            );
        }
    }
}
