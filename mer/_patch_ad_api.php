<?php
// 广告位后台化 A2：扩展 position 枚举 + 新增无需登录的 app 只读接口 /api/meishida/ad/list
date_default_timezone_set('Asia/Shanghai');
$root = '/var/www';
$bak = '/root/bak-adminfix';
if (!is_dir($bak)) mkdir($bak, 0755, true);

function rw($path, $content, $bak, $tag) {
    $backup = $bak . '/' . str_replace('/', '_', $tag) . '.bak-' . date('Ymd-His');
    copy($path, $backup);
    file_put_contents($path, $content);
    echo "PATCHED $tag\n  backup: $backup\n";
}

// ---------- 1. AdRepository：POSITIONS 扩展 splash / cate ----------
$repoPath = $root . '/app/common/repositories/meishida/AdRepository.php';
$repo = file_get_contents($repoPath);
$oldPos = "const POSITIONS = ['home_banner', 'cate_banner', 'promo_banner'];";
$newPos = "const POSITIONS = ['splash', 'home_banner', 'cate', 'cate_banner', 'promo_banner'];";
if (strpos($repo, $newPos) === false) {
    if (strpos($repo, $oldPos) === false) { echo "FAIL: POSITIONS const not found\n"; exit(2); }
    $repo = str_replace($oldPos, $newPos, $repo);
}
// publicList 增加排期状态字段（不改结构，只是补充 pos 校验已通过）
rw($repoPath, $repo, $bak, 'AdRepository.php');

// ---------- 2. AdController：新增 list()（公开只读） ----------
$ctrlPath = $root . '/app/controller/api/meishida/AdController.php';
$ctrl = file_get_contents($ctrlPath);
if (strpos($ctrl, 'public function list()') === false) {
    $anchor = "    public function event()";
    $insert = "    /**\n     * A2：app 端只读接口 GET /api/meishida/ad/list?position=xxx（无需登录）\n"
        . "     * 返回启用的、排期内、按 sort 倒序的广告：ad_id/title/image/link_type/link_value/sort\n"
        . "     */\n"
        . "    public function list()\n"
        . "    {\n"
        . "        \$position = (string)\$this->request->param('position', 'home_banner');\n"
        . "        return app('json')->success(\$this->repository->publicList(\$position));\n"
        . "    }\n\n";
    if (strpos($ctrl, $anchor) === false) { echo "FAIL: event() anchor not found\n"; exit(2); }
    $ctrl = str_replace($anchor, $insert . $anchor, $ctrl);
}
rw($ctrlPath, $ctrl, $bak, 'api_AdController.php');

// ---------- 3. route/api/meishida.php：注册公开路由 ----------
$routePath = $root . '/route/api/meishida.php';
$route = file_get_contents($routePath);
$marker = "// A2 广告位后台化：app 端公开只读接口（无需登录，开屏/首页/分类页广告）";
if (strpos($route, $marker) === false) {
    $route = rtrim($route, "\r\n") . "\n\n" . $marker . "\n"
        . "Route::get('meishida/ad/list', [app\\controller\\api\\meishida\\AdController::class, 'list']);\n";
}
rw($routePath, $route, $bak, 'route_api_meishida.php');

echo "\n=== verify ===\n";
echo "POSITIONS: ";
foreach (['splash', 'home_banner', 'cate'] as $p) {
    echo $p . '=' . (strpos(file_get_contents($repoPath), "'" . $p . "'") !== false ? 'Y' : 'N') . ' ';
}
echo "\nlist(): " . (strpos(file_get_contents($ctrlPath), 'public function list()') !== false ? 'Y' : 'N');
echo "\nroute: " . (strpos(file_get_contents($routePath), "meishida/ad/list") !== false ? 'Y' : 'N') . "\n";
echo "OK\n";
