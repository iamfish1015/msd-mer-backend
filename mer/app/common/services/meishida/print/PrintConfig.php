<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打印配置读取入口（唯一读凭据的地方）
// | 安全红线：
// |   1) 飞鹅 user/ukey 只来自 config('meishida_print.feie')（其值来自 .env），
// |      不读数据库、不读设备表、不写日志、不返回前端。
// |   2) 对外一律用 hasFeieCredential() 报「已配置/未配置」，绝不回显值。
// +----------------------------------------------------------------------

namespace app\common\services\meishida\print;

class PrintConfig
{
    /** @var array */
    protected $cfg;

    public function __construct(?array $cfg = null)
    {
        $this->cfg = $cfg ?? (array)config('meishida_print');
    }

    public function get(string $path, $default = null)
    {
        $node = $this->cfg;
        foreach (explode('.', $path) as $seg) {
            if (!is_array($node) || !array_key_exists($seg, $node)) return $default;
            $node = $node[$seg];
        }
        return $node;
    }

    // ---------------- 同城标签云打印 ----------------

    /** 打单后是否自动把同城标签发到云打印机（默认开） */
    public function labelCloudPrint(): bool
    {
        return (bool)$this->get('label_cloud_print', true);
    }

    /** 同城标签云打印纸型（默认 mm58） */
    public function labelCloudPaper(): string
    {
        $p = strtolower(trim((string)$this->get('label_cloud_paper', 'mm58')));
        return $p !== '' ? $p : 'mm58';
    }

    // ---------------- 飞鹅 ----------------

    public function feieHost(): string
    {
        return (string)$this->get('feie.host', 'http://api.feieyun.cn/Api/Open/');
    }

    public function feieTimeout(): int
    {
        return max(1, (int)$this->get('feie.timeout', 8));
    }

    public function feieTimes(): int
    {
        return max(1, (int)$this->get('feie.times', 1));
    }

    /** 凭据是否已配置（只报布尔，不返回值） */
    public function hasFeieCredential(): bool
    {
        return (string)$this->get('feie.user', '') !== '' && (string)$this->get('feie.ukey', '') !== '';
    }

    /**
     * 取飞鹅凭据（仅 FeieDriver 内部使用；调用方不得记录返回值）
     * @return array{user:string,ukey:string}
     */
    public function feieCredential(): array
    {
        $user = (string)$this->get('feie.user', '');
        $ukey = (string)$this->get('feie.ukey', '');
        if ($user === '' || $ukey === '') {
            throw new PrintException(PrintErrorCode::CREDENTIAL_MISSING, '飞鹅凭据未配置（MSD_FEIE_USER / MSD_FEIE_UKEY）');
        }
        return ['user' => $user, 'ukey' => $ukey];
    }

    /** 脱敏后的账号标识（给设备清单/日志用，如 na***03） */
    public function feieUserMasked(): string
    {
        $user = (string)$this->get('feie.user', '');
        if ($user === '') return '';
        $len = mb_strlen($user);
        if ($len <= 3) return mb_substr($user, 0, 1) . '**';
        return mb_substr($user, 0, 2) . '***' . mb_substr($user, $len - 2);
    }

    // ---------------- ESC/POS ----------------

    public function escposEnabled(): bool
    {
        return (bool)$this->get('escpos_local.enabled', false);
    }

    public function escposConnectTimeoutMs(): int
    {
        return max(100, (int)$this->get('escpos_local.connect_timeout_ms', 1000));
    }

    public function escposWriteTimeoutMs(): int
    {
        return max(100, (int)$this->get('escpos_local.write_timeout_ms', 3000));
    }

    public function escposCut(): bool
    {
        return (bool)$this->get('escpos_local.cut', true);
    }

    // ---------------- 重试 / 补打 ----------------

    public function maxRetry(): int
    {
        return max(0, (int)$this->get('retry.max_retry', 2));
    }

    /**
     * 第 N 次自动重试前的等待秒数（N 从 1 开始；超出配置时按最后一档翻倍，封顶 300s）
     */
    public function retryDelaySeconds(int $retryNo): int
    {
        $delays = (array)$this->get('retry.delays', [10, 30]);
        if (!$delays) $delays = [10, 30];
        $idx = max(0, $retryNo - 1);
        if ($idx < count($delays)) return max(0, (int)$delays[$idx]);
        $last = max(1, (int)$delays[count($delays) - 1]);
        $sec = $last * (int)pow(2, $idx - count($delays) + 1);
        return min(300, $sec);
    }

    public function reprintFreeLimit(): int
    {
        return max(0, (int)$this->get('reprint.free_limit', 3));
    }

    public function reprintOverridePerm(): string
    {
        return (string)$this->get('reprint.override_perm', 'print.reprint_override');
    }

    public function reprintOverrideRoute(): string
    {
        return (string)$this->get('reprint.override_route', 'meishidaPrintReprintOverride');
    }

    // ---------------- 在线状态 / 模板 ----------------

    public function onlineStaleSeconds(): int
    {
        return max(30, (int)$this->get('online.stale_seconds', 300));
    }

    public function lineWidth(string $paper): int
    {
        $map = (array)$this->get('template.line_width', ['mm80' => 32, 'mm58' => 24]);
        return max(16, (int)($map[$paper] ?? ($paper === 'mm58' ? 24 : 32)));
    }

    public function a4RowsPerPage(): int
    {
        return max(5, (int)$this->get('template.a4_rows_per_page', 30));
    }

    public function qrSize(): int
    {
        return max(60, (int)$this->get('qrcode.size', 160));
    }

    public function qrMargin(): int
    {
        return max(0, (int)$this->get('qrcode.margin', 0));
    }
}
