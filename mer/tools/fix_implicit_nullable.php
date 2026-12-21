<?php
/**
 * 隐式可空参数扫描/修复工具（PHP 8.4 升级配套）
 *
 * PHP 8.4 起 `Type $param = null`（隐式可空）在编译期产生 E_DEPRECATED。
 * 本项目 vendor 由 composer 锁在 8.0 兼容线（platform 8.0.2），旧包未修复此弃用；
 * 在 PHP 8.4 + opcache + swoole_loader 环境下，编译期弃用会经用户错误处理器重入
 * 触发段错误（队列 worker 崩溃循环），因此 vendor 也必须打补丁。
 *
 * 用法：
 *   php tools/fix_implicit_nullable.php app             # 扫描 app/ + crmeb/ 之外的自定义目录
 *   php tools/fix_implicit_nullable.php vendor --fix    # 改写（单类型加 ?，联合类型尾加 |null）
 *   php tools/fix_implicit_nullable.php vendor --with-vendor --fix
 *
 * 判定：函数/箭头函数参数列表内，参数有非空类型声明、非 ?Type / 含 null / mixed、
 * 默认值恰为 null（大小写不敏感）。已处理：list 等保留字方法名（T_LIST）、&引用、
 * 属性 #[...]、嵌套括号/方括号。
 *
 * !! 已挂入 composer scripts（post-install-cmd / post-update-cmd），composer install/update
 *    后自动对本目录重跑 --fix，无需手动执行 !!
 *
 * 修复后自检已自动化：脚本对无类型引用参数已知缺陷，可能产出非法 `?&$x`，
 * --fix 结束时自动扫描并去掉误插的 `?` 还原为 `&$x`（等价于原手动步骤
 *   grep -rn '?&\$' vendor --include='*.php' | grep 'function '，
 * 注意原注释的 sed 's/?&\$/\&\$/g' 会产出仍非法的 `&&$x`，属笔误，已按正确语义实现）；
 * 仍建议抽查：php -l 全量（find vendor -name '*.php' -print0 | xargs -0 -n1 php -l）
 */
$root = $argv[1] ?? '';
$fix = in_array('--fix', $argv, true);
$withVendor = in_array('--with-vendor', $argv, true);
if (!$root || !is_dir($root)) { fwrite(STDERR, "bad dir\n"); exit(1); }

/** 返回 [src, hits[]，hit 含字节偏移] */
function scanFile(string $path): array {
    $src = file_get_contents($path);
    $toks = @token_get_all($src);
    $n = count($toks);
    // 字节偏移：token 数组不带偏移，逐 token 累积长度
    $pos = 0; $tokPos = [];
    for ($k = 0; $k < $n; $k++) {
        $tokPos[$k] = $pos;
        $pos += strlen(is_array($toks[$k]) ? $toks[$k][1] : $toks[$k]);
    }
    $hits = [];
    for ($i = 0; $i < $n; $i++) {
        $t = $toks[$i];
        if (!is_array($t) || ($t[0] !== T_FUNCTION && $t[0] !== T_FN)) continue;
        // 定位参数列表 '('：跳过 &、函数名（含 list 等 T_LIST 保留字方法名）、空白注释
        $j = $i + 1;
        while ($j < $n) {
            $tt = $toks[$j];
            if (is_array($tt) && in_array($tt[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_STRING, T_NAME_QUALIFIED, T_LIST, T_NS_SEPARATOR], true)) { $j++; continue; }
            if ($tt === '&') { $j++; continue; }
            break;
        }
        if ($j >= $n || $toks[$j] !== '(') continue;
        // 收集参数列表 token 到匹配 ')'，按顶层逗号分段
        $paren = 1; $brk = 0; $j++;
        $seg = []; $segments = [];
        while ($j < $n) {
            $tt = $toks[$j];
            if ($tt === '(') $paren++;
            elseif ($tt === '[') $brk++;
            elseif ($tt === ']') $brk = max(0, $brk - 1);
            elseif ($tt === ')') { $paren--; if ($paren === 0) { $segments[] = $seg; break; } }
            if ($paren === 1 && $brk === 0 && $tt === ',') { $segments[] = $seg; $seg = []; $j++; continue; }
            $seg[] = $j;
            $j++;
        }
        foreach ($segments as $seg) {
            $segCount = count($seg);
            if ($segCount === 0) continue;
            // 跳过段首属性 #[...]
            $start = 0;
            $firstTok = $toks[$seg[0]];
            if (is_array($firstTok) && $firstTok[0] === T_ATTRIBUTE) {
                $adepth = 1; $start = 1;
                while ($start < $segCount) {
                    $x = $toks[$seg[$start]];
                    if ($x === '[') $adepth++;
                    elseif ($x === ']') { $adepth--; if ($adepth === 0) { $start++; break; } }
                    $start++;
                }
            }
            // 第一个顶层 '=' 与第一个顶层 T_VARIABLE
            $eqIdx = null; $varIdx = null;
            for ($k = $start; $k < $segCount; $k++) {
                $tt = $toks[$seg[$k]];
                if (in_array($tt, ['(', '[', ')', ']'], true)) continue;
                if ($tt === '=' && $eqIdx === null) { $eqIdx = $k; break; }
                if (is_array($tt) && $tt[0] === T_VARIABLE && $varIdx === null) $varIdx = $k;
            }
            if ($eqIdx === null || $varIdx === null || $eqIdx < $varIdx) continue;
            // 默认值恰为 null（大小写不敏感）
            $seen = '';
            for ($k = $eqIdx + 1; $k < $segCount; $k++) {
                $tt = $toks[$seg[$k]];
                if (is_array($tt) && in_array($tt[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
                $seen .= is_array($tt) ? $tt[1] : $tt;
            }
            if (strcasecmp($seen, 'null') !== 0) continue;
            // 类型 = 段首到变量前（排除空白/注释；紧贴变量的 & 是引用符）
            $typeTokIdx = [];
            for ($k = $start; $k < $varIdx; $k++) {
                $tt = $toks[$seg[$k]];
                if (is_array($tt) && in_array($tt[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
                if ($k === $varIdx - 1 && $tt === '&') {
                    $next = null;
                    for ($m = $k + 1; $m < $varIdx; $m++) {
                        $nx = $toks[$seg[$m]];
                        if (is_array($nx) && $nx[0] === T_WHITESPACE) continue;
                        $next = $nx; break;
                    }
                    if ($next === null) continue; // by-ref 标记
                }
                $typeTokIdx[] = $seg[$k];
            }
            if (!$typeTokIdx) continue;
            $typeStr = ''; $skip = false; $union = false;
            $single = (count($typeTokIdx) === 1);
            foreach ($typeTokIdx as $ti) {
                $tt = $toks[$ti];
                $s = is_array($tt) ? $tt[1] : $tt;
                if (!is_array($tt) && $s === '?') $skip = true;
                if (!is_array($tt) && ($s === '|' || $s === '&')) $union = true;
                if (is_array($tt) && $tt[0] === T_STRING && strcasecmp($s, 'null') === 0) $skip = true;
                $typeStr .= $s;
            }
            if ($single && strcasecmp($typeStr, 'mixed') === 0) $skip = true;
            if ($skip) continue;
            $varTok = $toks[$seg[$varIdx]];
            $firstIdx = $typeTokIdx[0];
            $lastIdx = $typeTokIdx[count($typeTokIdx) - 1];
            $lastTxt = is_array($toks[$lastIdx]) ? $toks[$lastIdx][1] : $toks[$lastIdx];
            $hits[] = [
                'offset' => $tokPos[$firstIdx],
                'endOffset' => $tokPos[$lastIdx] + strlen($lastTxt),
                'line' => is_array($toks[$firstIdx]) ? ($toks[$firstIdx][2] ?? 0) : 0,
                'param' => is_array($varTok) ? $varTok[1] : '?',
                'type' => $typeStr,
                'union' => $union,
            ];
        }
        $i = $j;
    }
    return ['src' => $src, 'hits' => $hits];
}

$total = 0; $files = 0; $allHits = [];
$iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($iter as $f) {
    if ($f->getExtension() !== 'php') continue;
    $path = $f->getPathname();
    if (!$withVendor && strpos($path, '/vendor/') !== false) continue;
    $r = scanFile($path);
    if (!$r['hits']) continue;
    $files++; $total += count($r['hits']);
    foreach ($r['hits'] as $h) {
        printf("%s:%d %s(%s)%s\n", $path, $h['line'], $h['param'], $h['type'], $h['union'] ? ' [UNION]' : '');
    }
    $allHits[$path] = $r;
}
echo "---- TOTAL: $total hits / $files files ----\n";

if ($fix) {
    $changed = 0; $skippedUnion = 0; $inserted = 0;
    foreach ($allHits as $path => $r) {
        $src = $r['src'];
        $acts = $r['hits'];
        usort($acts, fn($a, $b) => $b['offset'] <=> $a['offset']);
        $dirty = false;
        foreach ($acts as $a) {
            if ($a['offset'] === null) { $skippedUnion++; echo "SKIP(no-offset) $path {$a['param']}\n"; continue; }
            if ($a['union']) {
                $src = substr($src, 0, $a['endOffset']) . '|null' . substr($src, $a['endOffset']);
            } else {
                $src = substr($src, 0, $a['offset']) . '?' . substr($src, $a['offset']);
            }
            $dirty = true; $inserted++;
        }
        if ($dirty) { file_put_contents($path, $src); $changed++; }
    }
    // 自检：无类型引用参数缺陷可能产出非法 `?&$x`，去掉误插的 `?` 还原为 `&$x`
    // （仅处理同时含 function 的行，避免误伤字符串/注释中的字面量）
    $refFixed = 0;
    foreach ($allHits as $path => $r) {
        $src = file_get_contents($path);
        if (strpos($src, '?&$') === false) continue;
        $lines = explode("\n", $src);
        $dirty = false;
        foreach ($lines as $i => $line) {
            if (strpos($line, '?&$') !== false && stripos($line, 'function') !== false) {
                $lines[$i] = str_replace('?&$', '&$', $line);
                $dirty = true; $refFixed++;
            }
        }
        if ($dirty) file_put_contents($path, implode("\n", $lines));
    }
    echo "---- FIXED: $inserted params in $changed files, $skippedUnion union skipped ----\n";
    echo "---- SELF-CHECK: $refFixed illegal '?&\$' corrected ----\n";
}
