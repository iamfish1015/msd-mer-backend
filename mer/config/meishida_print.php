<?php
// +----------------------------------------------------------------------
// | 每食达 V5.13：打单机与打印（P0）配置
// | 部署路径：backend/config/meishida_print.php
// | 安全：飞鹅 user / ukey 是账户级凭据，只允许来自 .env（MSD_FEIE_USER / MSD_FEIE_UKEY），
// |       绝不硬编码、绝不入库、绝不进日志、绝不返回前端。设备表只存机器号 sn（非密钥）。
// +----------------------------------------------------------------------

return [
    // ---------------- 同城标签（58mm 小票）云打印 ----------------
    // 老板 2026-12-25 确认：同城标签直接用平台仓飞鹅云打印机（P-01，58mm 小票纸）打，
    // 打单成功后自动建 label 打印任务；设备离线时任务排队，不阻塞打单。
    'label_cloud_print' => (bool)env('MSD_LABEL_CLOUD_PRINT', true),
    'label_cloud_paper' => (string)env('MSD_LABEL_CLOUD_PAPER', 'mm58'),

    // ---------------- 飞鹅云（FeieYun）HTTP API ----------------
    'feie' => [
        // 正式地址：http://api.feieyun.cn/Api/Open/ ；演练用 mock：http://127.0.0.1:8099/mock/feie
        'host' => (string)env('MSD_FEIE_HOST', 'http://api.feieyun.cn/Api/Open/'),
        // 飞鹅账号（用户名），从 .env 读
        'user' => (string)env('MSD_FEIE_USER', ''),
        // 飞鹅 UKEY（签名密钥），从 .env 读；只参与 sha1 签名，不落任何存储
        'ukey' => (string)env('MSD_FEIE_UKEY', ''),
        // 单次 HTTP 超时（秒）
        'timeout' => (int)env('MSD_FEIE_TIMEOUT', 8),
        // 打印联数
        'times' => (int)env('MSD_FEIE_TIMES', 1),
    ],

    // ---------------- 局域网 ESC/POS（9100 端口直连）----------------
    // P0 只交付骨架：默认 enabled=false，不向生产打印机写任何字节；打开后按 device.ip:port 直连。
    'escpos_local' => [
        'enabled' => (bool)env('MSD_ESCPOS_ENABLED', false),
        'connect_timeout_ms' => (int)env('MSD_ESCPOS_CONNECT_TIMEOUT_MS', 1000),
        'write_timeout_ms' => (int)env('MSD_ESCPOS_WRITE_TIMEOUT_MS', 3000),
        // 打完是否切纸（ESC/POS GS V 0）
        'cut' => (bool)env('MSD_ESCPOS_CUT', true),
    ],

    // ---------------- 自动重试（指数退避）----------------
    'retry' => [
        // 自动重试次数上限（首发 1 次 + 自动重试 2 次 = 最多 3 次尝试）
        'max_retry' => (int)env('MSD_PRINT_MAX_RETRY', 2),
        // 每次重试前的等待秒数（指数退避：第 1 次 10s、第 2 次 30s）
        'delays' => [10, 30],
    ],

    // ---------------- 补打规则 ----------------
    'reprint' => [
        // 同一单据免权限补打次数（第 4 次起需要 override 权限码）
        'free_limit' => (int)env('MSD_PRINT_REPRINT_FREE', 3),
        // 主管权限码（商户端走 MerchantPermService；平台端走同名 route 权限点）
        'override_perm' => 'print.reprint_override',
        // 平台端「第 4 次补打」路由权限点名称（eb_system_menu.route）
        'override_route' => 'meishidaPrintReprintOverride',
    ],

    // ---------------- 在线状态 ----------------
    'online' => [
        // 云打印最近一次查询超过该秒数视为过期，需要刷新
        'stale_seconds' => (int)env('MSD_PRINT_ONLINE_STALE', 300),
    ],

    // ---------------- 二维码（内容=单据号）----------------
    'qrcode' => [
        'size' => (int)env('MSD_PRINT_QR_SIZE', 160),
        'margin' => (int)env('MSD_PRINT_QR_MARGIN', 0),
        // A4 HTML 内联 SVG；true 时不依赖 GD/Imagick
        'svg' => true,
    ],

    // ---------------- 单据模板 ----------------
    'template' => [
        // 80mm 每行显示字符数（半角）；中文按 2 计
        'line_width' => ['mm80' => 32, 'mm58' => 24],
        // 拣货单 A4 单页最大商品行数（超出续页）
        'a4_rows_per_page' => 30,
    ],
];
