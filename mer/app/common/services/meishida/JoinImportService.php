<?php
// +----------------------------------------------------------------------
// | 每食达二开：后台 AI 资料整理（压缩包导入）
// | 流程：安全解压 → 文件分类 → 营业执照 OCR 预填 → 缺项清单 → 微信回复 → 运营确认入库
// | 红线：AI 只预填，不自动入库；混包（多个执照）阻断确认；回复留痕。
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use crmeb\services\UploadService;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class JoinImportService
{
    const MAX_ZIP_BYTES = 52428800;      // 50MB
    const MAX_ENTRIES = 200;             // 压缩包条目上限（防炸弹）
    const MAX_FILES = 60;                // 有效文件上限
    const MAX_FILE_BYTES = 20971520;     // 单文件 20MB
    const MAX_TOTAL_BYTES = 209715200;   // 解压总量 200MB
    const MAX_OCR_TRY = 2;               // 单任务 OCR 尝试次数
    const MAX_EXCEL_BYTES = 10485760;     // Excel 单文件 10MB
    const MAX_EXCEL_ROWS = 2000;         // Excel 行上限
    const MAX_EXCEL_COLS = 50;           // Excel 列上限
    const MAX_EXCEL_SHEETS = 3;          // 最多解析 3 个 sheet

    const ALLOWED_EXT = ['jpg', 'jpeg', 'png', 'bmp', 'webp', 'pdf'];
    const EXCEL_EXT = ['xlsx', 'xls'];

    /** 分类键 => 展示名 */
    public static function categoryLabels(): array
    {
        return [
            'license' => '营业执照',
            'id_front' => '法人身份证正面',
            'id_back' => '法人身份证反面',
            'food_license' => '食品经营许可证',
            'food_filing' => '预包装食品备案',
            'sc_license' => 'SC生产许可证',
            'cold_chain_proof' => '冷库/冷链证明',
            'brand_auth' => '品牌授权书',
            'test_report' => '商品检测报告',
            'import_docs' => '报关单/检疫证明',
            'other' => '其他资料',
            'photo' => '门店/工厂实拍',
            'price_list' => '报价单/商品清单',
            'excel' => 'Excel 表格',
            'unsupported' => '不支持的格式',
        ];
    }

    /** 分类键 => 资质键（photo 单独进图集） */
    private function qualMap(): array
    {
        return [
            'license' => 'license',
            'id_front' => 'id_front',
            'id_back' => 'id_back',
            'food_license' => 'food_license',
            'food_filing' => 'food_filing',
            'sc_license' => 'sc_license',
            'cold_chain_proof' => 'cold_chain_proof',
            'brand_auth' => 'brand_auth',
            'test_report' => 'test_report',
            'import_docs' => 'import_docs',
            'other' => 'other',
            'price_list' => 'other',
        ];
    }

    /**
     * 导入压缩包：解压分类 + OCR + 生成任务
     * @return array 任务详情
     */
    public function ingest(string $tmpPath, string $originalName, array $admin, array $bind = []): array
    {
        $zipSize = (int)@filesize($tmpPath);
        if ($zipSize <= 0) {
            throw new ValidateException('压缩包读取失败，请重新上传');
        }
        if ($zipSize > self::MAX_ZIP_BYTES) {
            throw new ValidateException('压缩包不能超过 50MB');
        }
        if (!class_exists(\ZipArchive::class)) {
            throw new ValidateException('服务器未安装 zip 扩展，暂时无法解压');
        }

        $zip = new \ZipArchive();
        if ($zip->open($tmpPath) !== true) {
            throw new ValidateException('压缩包打不开，请确认是标准 zip 格式');
        }

        $files = [];
        $skipped = [];
        $excelReports = [];
        $ocrErrors = [];
        $valid = 0;
        $total = 0;
        $ocrTry = 0;
        $licenseFound = false;
        $upload = UploadService::create();
        $upload->to('join_import/' . date('Ymd'));

        try {
            $num = (int)$zip->numFiles;
            if ($num <= 0) {
                throw new ValidateException('压缩包是空的');
            }
            if ($num > self::MAX_ENTRIES) {
                throw new ValidateException('压缩包内文件过多（' . $num . ' 个），请拆分后再上传');
            }

            for ($i = 0; $i < $num; $i++) {
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) continue;
                $rawName = (string)($stat['name'] ?? '');
                if ($rawName === '' || substr($rawName, -1) === '/') continue;

                $name = $this->normalizeName($rawName);
                $base = (string)basename($name);
                if ($base === '') continue;
                if (preg_match('#(^|/)__MACOSX/#', $name)) continue;
                if (preg_match('/^(\.DS_Store|Thumbs\.db|desktop\.ini)$/i', $base) || strpos($base, '._') === 0) continue;

                if (!$this->safeName($name)) {
                    $skipped[] = ['name' => mb_substr($base, 0, 200), 'reason' => '文件名不安全'];
                    continue;
                }
                $ext = strtolower((string)pathinfo($base, PATHINFO_EXTENSION));
                $isExcel = in_array($ext, self::EXCEL_EXT, true);
                if (!in_array($ext, self::ALLOWED_EXT, true) && !$isExcel) {
                    $skipped[] = ['name' => mb_substr($base, 0, 200), 'reason' => '格式不支持（仅 jpg/png/bmp/webp/pdf/xlsx/xls）'];
                    continue;
                }
                $size = (int)($stat['size'] ?? 0);
                if ($size < 1024) {
                    $skipped[] = ['name' => mb_substr($base, 0, 200), 'reason' => '空文件或内容不完整（<1KB）'];
                    continue;
                }
                $maxBytes = $isExcel ? self::MAX_EXCEL_BYTES : self::MAX_FILE_BYTES;
                if ($size > $maxBytes) {
                    $skipped[] = ['name' => mb_substr($base, 0, 200), 'reason' => '超过 ' . ($isExcel ? '10MB' : '20MB')];
                    continue;
                }
                $compSize = (int)($stat['comp_size'] ?? 0);
                if ($compSize > 0 && $size > 1048576 && ($size / $compSize) > 100) {
                    $skipped[] = ['name' => mb_substr($base, 0, 200), 'reason' => '疑似压缩炸弹'];
                    continue;
                }
                $total += $size;
                if ($total > self::MAX_TOTAL_BYTES) {
                    throw new ValidateException('压缩包解压后超过 200MB，请拆分后再上传');
                }
                if ($valid >= self::MAX_FILES) {
                    throw new ValidateException('有效文件超过 ' . self::MAX_FILES . ' 个，请拆分后再上传');
                }

                $bytes = $zip->getFromIndex($i, $maxBytes + 1);
                if ($bytes === false) {
                    $skipped[] = ['name' => mb_substr($base, 0, 200), 'reason' => '读取失败'];
                    continue;
                }
                if (strlen($bytes) > $maxBytes) {
                    $skipped[] = ['name' => mb_substr($base, 0, 200), 'reason' => '超过 ' . ($isExcel ? '10MB' : '20MB')];
                    continue;
                }

                if ($isExcel) {
                    $mime = $ext === 'xls' ? 'application/vnd.ms-excel' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
                    $saveName = date('His') . '_' . bin2hex(random_bytes(5)) . '_' . $valid . '.' . $ext;
                    $ret = $upload->stream($bytes, $saveName);
                    if ($ret === false) {
                        $skipped[] = ['name' => mb_substr($base, 0, 200), 'reason' => '保存失败：' . $upload->getError()];
                        continue;
                    }
                    $rel = $this->relPath($upload);
                    $url = $this->absoluteUrl($rel);
                    $report = $this->parseExcelBytes($bytes, $base);
                    $excelReports[] = $report;
                    $files[] = [
                        'original_name' => mb_substr($base, 0, 255),
                        'stored_path' => $url,
                        'mime' => $mime,
                        'size' => strlen($bytes),
                        'category' => 'excel',
                        'confidence' => 70,
                        'extracted_json' => json_encode([
                            'kind' => (string)($report['kind'] ?? 'unknown'),
                            'sheet' => (string)($report['sheet'] ?? ''),
                            'rows' => (int)($report['rows'] ?? 0),
                        ], JSON_UNESCAPED_UNICODE),
                        'status' => 0,
                        'skip_reason' => '',
                        'local_path' => '',
                    ];
                    $valid++;
                    continue;
                }

                if ($ext === 'pdf') {
                    $mime = 'application/pdf';
                } else {
                    $info = @getimagesizefromstring($bytes);
                    if (!$info || empty($info[0]) || empty($info[1])) {
                        $skipped[] = ['name' => mb_substr($base, 0, 200), 'reason' => '不是有效图片'];
                        continue;
                    }
                    $mime = (string)($info['mime'] ?? 'image/jpeg');
                    if (!preg_match('#^image/(jpeg|png|bmp|webp|gif)$#i', $mime)) {
                        $skipped[] = ['name' => mb_substr($base, 0, 200), 'reason' => '图片格式不支持'];
                        continue;
                    }
                }

                [$category, $confidence] = $this->classify($base);
                $saveName = date('His') . '_' . bin2hex(random_bytes(5)) . '_' . $valid . '.' . $ext;
                $ret = $upload->stream($bytes, $saveName);
                if ($ret === false) {
                    $skipped[] = ['name' => mb_substr($base, 0, 200), 'reason' => '保存失败：' . $upload->getError()];
                    continue;
                }
                $rel = $this->relPath($upload);
                $url = $this->absoluteUrl($rel);
                $localPath = $this->localPath($rel);

                $extracted = null;
                if ($ext !== 'pdf' && $ocrTry < self::MAX_OCR_TRY && in_array($category, ['license', 'other'], true)) {
                    $ocrTry++;
                    try {
                        $ocr = app(TencentOcrService::class);
                        $data = ($localPath && is_file($localPath))
                            ? $ocr->recognizeLicenseBinary((string)file_get_contents($localPath))
                            : $ocr->recognizeLicense($url);
                        if (($data['name'] ?? '') !== '' || ($data['credit_code'] ?? '') !== '') {
                            $category = 'license';
                            $confidence = max($confidence, 90);
                            $licenseFound = true;
                            unset($data['raw']);
                            $extracted = $data;
                        }
                    } catch (\Throwable $e) {
                        $ocrErrors[] = $base . '：' . $e->getMessage();
                    }
                }

                $files[] = [
                    'original_name' => mb_substr($base, 0, 255),
                    'stored_path' => $url,
                    'mime' => $mime,
                    'size' => strlen($bytes),
                    'category' => $category,
                    'confidence' => $confidence,
                    'extracted_json' => $extracted ? json_encode($extracted, JSON_UNESCAPED_UNICODE) : null,
                    'status' => 0,
                    'skip_reason' => '',
                    'local_path' => $localPath,
                ];
                $valid++;
            }
        } finally {
            $zip->close();
        }

        if (!$files) {
            throw new ValidateException('压缩包里没有可用资料（仅支持 jpg/png/bmp/webp/pdf）');
        }

        $this->postProcessIdCards($files);
        $result = $this->buildResult($files, $ocrErrors, $licenseFound, $skipped, $excelReports);

        // 压缩包本体存 uploads（MVP 与执照上传保持一致，后续再做私有存储）
        $zipUrl = '';
        try {
            $zipBytes = (string)file_get_contents($tmpPath);
            $zipSaveName = date('His') . '_' . bin2hex(random_bytes(6)) . '.zip';
            $zipUpload = UploadService::create();
            $zipUpload->to('join_import/' . date('Ymd'));
            if ($zipUpload->stream($zipBytes, $zipSaveName) !== false) {
                $zipUrl = $this->absoluteUrl($this->relPath($zipUpload));
            }
        } catch (\Throwable $e) {
            Log::warning('join import zip store failed: ' . $e->getMessage());
        }

        $taskId = Db::transaction(function () use ($files, $skipped, $result, $zipUrl, $originalName, $admin, $bind) {
            $now = date('Y-m-d H:i:s');
            $taskId = (int)Db::name('meishida_join_import_task')->insertGetId([
                'admin_id' => (int)($admin['id'] ?? 0),
                'admin_name' => mb_substr((string)($admin['username'] ?? ''), 0, 50),
                'source' => 'zip',
                'bind_apply_id' => (int)($bind['apply_id'] ?? 0),
                'bind_mer_name' => mb_substr((string)($bind['mer_name'] ?? ''), 0, 80),
                'bind_phone' => mb_substr((string)($bind['phone'] ?? ''), 0, 20),
                'zip_name' => mb_substr($originalName, 0, 255),
                'zip_path' => $zipUrl,
                'file_count' => count($files),
                'skipped_count' => count($skipped),
                'status' => 0,
                'matched_apply_id' => 0,
                'match_mode' => '',
                'ocr_status' => (string)($result['ocr']['status'] ?? ''),
                'result_json' => json_encode($result, JSON_UNESCAPED_UNICODE),
                'create_time' => $now,
                'update_time' => $now,
            ]);
            foreach ($files as $f) {
                unset($f['local_path']);
                $f['task_id'] = $taskId;
                $f['create_time'] = $now;
                Db::name('meishida_join_import_file')->insert($f);
            }
            foreach ($skipped as $s) {
                Db::name('meishida_join_import_file')->insert([
                    'task_id' => $taskId,
                    'original_name' => (string)$s['name'],
                    'stored_path' => '',
                    'mime' => '',
                    'size' => 0,
                    'category' => 'unsupported',
                    'confidence' => 0,
                    'extracted_json' => null,
                    'status' => 1,
                    'skip_reason' => mb_substr((string)$s['reason'], 0, 100),
                    'create_time' => $now,
                ]);
            }
            return $taskId;
        });

        return $this->detail($taskId);
    }

    /**
     * 多文件/单图上传：服务端打成临时 zip，复用 ingest 的全部分类/OCR/缺项逻辑
     * @param array $uploads \think\file\UploadedFile[]
     */
    public function ingestFiles(array $uploads, array $admin, array $bind = []): array
    {
        $uploads = array_values(array_filter($uploads));
        if (!$uploads) {
            throw new ValidateException('请选择要上传的文件');
        }
        if (count($uploads) > self::MAX_FILES) {
            throw new ValidateException('一次最多上传 ' . self::MAX_FILES . ' 个文件');
        }
        $total = 0;
        foreach ($uploads as $f) {
            $total += (int)$f->getSize();
        }
        if ($total > self::MAX_ZIP_BYTES) {
            throw new ValidateException('文件总量不能超过 50MB');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'msdimp');
        if ($tmp === false) {
            throw new ValidateException('服务器临时目录不可用');
        }
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new ValidateException('服务器无法创建临时压缩包');
        }
        try {
            foreach ($uploads as $i => $f) {
                $name = $this->normalizeName((string)$f->getOriginalName());
                $base = basename($name);
                if ($base === '') $base = 'file-' . $i;
                if ($zip->locateName($base) !== false) {
                    $base = ($i + 1) . '-' . $base;
                }
                $bytes = @file_get_contents((string)$f->getRealPath());
                if ($bytes === false) {
                    throw new ValidateException(($name !== '' ? $name : '文件') . '：读取失败');
                }
                $zip->addFromString($base, $bytes);
            }
        } finally {
            $zip->close();
        }

        $first = (string)($uploads[0]->getOriginalName() ?? '');
        $zipName = count($uploads) === 1
            ? ('单文件-' . ($first !== '' ? $first : '上传文件'))
            : ('多文件-' . count($uploads) . '个-' . date('Ymd-His') . '.zip');
        try {
            return $this->ingest($tmp, $zipName, $admin, $bind);
        } finally {
            @unlink($tmp);
        }
    }

    /** 任务详情 */
    public function detail(int $taskId): array
    {
        $task = Db::name('meishida_join_import_task')->where('id', $taskId)->find();
        if (!$task) {
            throw new ValidateException('导入任务不存在');
        }
        $task['result'] = json_decode((string)($task['result_json'] ?? '{}'), true) ?: [];
        $rows = Db::name('meishida_join_import_file')->where('task_id', $taskId)->order('id asc')->select()->toArray();
        $files = [];
        $skipped = [];
        foreach ($rows as $r) {
            $r['extracted'] = json_decode((string)($r['extracted_json'] ?? '{}'), true) ?: [];
            $r['category_label'] = self::categoryLabels()[$r['category']] ?? $r['category'];
            if ((int)$r['status'] === 1) {
                $skipped[] = $r;
            } else {
                $files[] = $r;
            }
        }
        $task['files'] = $files;
        $task['skipped_files'] = $skipped;
        $bindId = (int)($task['bind_apply_id'] ?? 0);
        $task['bind_apply_status'] = 0;
        if ($bindId > 0) {
            $bindRow = Db::name('meishida_beta_apply')->where('id', $bindId)->field('status')->find();
            $task['bind_apply_status'] = (int)($bindRow['status'] ?? 0);
        }
        $task['pending_tasks'] = $bindId > 0
            ? Db::name('meishida_join_import_task')->where('bind_apply_id', $bindId)->where('id', '<>', $taskId)->where('status', 0)
                ->field('id,admin_name,create_time')->order('id desc')->limit(10)->select()->toArray()
            : [];
        unset($task['result_json']);
        return $task;
    }

    /** 任务列表 */
    public function lst(int $page, int $limit, string $status, string $keyword, string $bound = ''): array
    {
        $q = Db::name('meishida_join_import_task');
        if ($status !== '') $q->where('status', (int)$status);
        if ($keyword !== '') $q->whereLike('zip_name', '%' . $keyword . '%');
        if ($bound === '0') $q->where('bind_apply_id', 0);
        if ($bound === '1') $q->where('bind_apply_id', '>', 0);
        $total = (clone $q)->count();
        $rows = $q->order('id desc')->page($page, $limit)->select()->toArray();
        foreach ($rows as &$r) {
            $result = json_decode((string)($r['result_json'] ?? '{}'), true) ?: [];
            $r['license_name'] = (string)($result['prefill']['mer_name'] ?? '');
            $r['credit_code'] = (string)($result['prefill']['credit_code'] ?? '');
            $r['missing_must'] = count($result['missing']['must'] ?? []);
            $r['mixed'] = !empty($result['mixed']['suspected']);
            unset($r['result_json'], $r['reply_text']);
        }
        unset($r);
        return ['list' => $rows, 'total' => $total];
    }

    /**
     * 生成/重新生成微信回复（保存留痕）
     */
    public function saveReply(int $taskId, array $fields, array $fileCats, array $admin): array
    {
        $task = Db::name('meishida_join_import_task')->where('id', $taskId)->find();
        if (!$task) {
            throw new ValidateException('导入任务不存在');
        }
        $this->applyFileCategories($taskId, $fileCats);

        $files = Db::name('meishida_join_import_file')->where('task_id', $taskId)->where('status', 0)->order('id asc')->select()->toArray();
        $result = json_decode((string)($task['result_json'] ?? '{}'), true) ?: [];
        $prefill = is_array($result['prefill'] ?? null) ? $result['prefill'] : [];
        $fields = $this->cleanFields($fields, $prefill);
        $skipped = is_array($result['skipped'] ?? null) ? $result['skipped'] : [];
        $skippedCount = (int)($result['summary']['skipped'] ?? count($skipped));
        $excelReports = is_array($result['excel'] ?? null) ? $result['excel'] : [];
        $missing = $this->buildMissing($files, $fields, $skipped, $excelReports);
        $text = $this->buildReply($files, $fields, $missing, !empty($result['mixed']['suspected']), $skippedCount, $excelReports);

        $result = $this->mergeFieldsIntoResult($result, $fields);
        $result['missing'] = $missing;
        $result['reply'] = [
            'admin' => (string)($admin['username'] ?? ''),
            'time' => date('Y-m-d H:i:s'),
            'fields' => $fields,
        ];
        Db::name('meishida_join_import_task')->where('id', $taskId)->update([
            'reply_text' => $text,
            'reply_time' => date('Y-m-d H:i:s'),
            'result_json' => json_encode($result, JSON_UNESCAPED_UNICODE),
            'update_time' => date('Y-m-d H:i:s'),
        ]);
        $this->log($admin, 'import_reply', $taskId, ['length' => mb_strlen($text)]);
        return ['reply_text' => $text, 'missing' => $missing, 'time' => date('Y-m-d H:i:s')];
    }

    /**
     * 运营确认入库：new=新建草稿；update=补充已有申请
     */
    public function confirm(int $taskId, array $input, array $admin): array
    {
        $task = Db::name('meishida_join_import_task')->where('id', $taskId)->find();
        if (!$task) {
            throw new ValidateException('导入任务不存在');
        }
        if ((int)$task['status'] === 1) {
            throw new ValidateException('该任务已入库，请勿重复确认');
        }
        $result = json_decode((string)($task['result_json'] ?? '{}'), true) ?: [];
        if (!empty($result['mixed']['suspected'])) {
            throw new ValidateException('识别到多个不同营业执照，疑似多个商户混包，请拆分后重新上传');
        }
        $mode = (string)($input['mode'] ?? '');
        if (!in_array($mode, ['new', 'update'], true)) {
            // 先做匹配，交给运营选择
            $matches = $this->matchApplies((string)($input['phone'] ?? ''), (string)($input['credit_code'] ?? ''));
            if ($matches) {
                return ['need_choose' => true, 'matches' => $matches];
            }
            $mode = 'new';
        }

        $this->applyFileCategories($taskId, $input['files'] ?? []);
        $files = Db::name('meishida_join_import_file')->where('task_id', $taskId)->where('status', 0)->order('id asc')->select()->toArray();

        $prefill = is_array($result['prefill'] ?? null) ? $result['prefill'] : [];
        $fields = $this->cleanFields($input, $prefill);
        $this->validateFields($fields);

        $qualifications = $this->buildQualifications($files);
        $images = [];
        foreach ($files as $f) {
            if ($f['category'] === 'photo') {
                $images[] = (string)$f['stored_path'];
            }
        }
        $images = array_slice(array_values(array_unique($images)), 0, 30);

        $profile = [
            'license_name' => $fields['mer_name'],
            'credit_code' => $fields['credit_code'],
            'trademark_name' => '',
            'advantages' => '',
            'cold_chain' => '',
            'settlement' => '',
            'invoice' => 0,
            'delivery' => [],
            'operation' => '',
            'launch_time' => '',
            'launch_time_note' => '',
            'finance' => [],
        ];
        $importMeta = [
            'task_id' => $taskId,
            'zip_name' => (string)$task['zip_name'],
            'ocr_status' => (string)($result['ocr']['status'] ?? ''),
            'legal_person' => $fields['legal_person'],
            'license_address' => $fields['license_address'],
            'admin' => (string)($admin['username'] ?? ''),
            'time' => date('Y-m-d H:i:s'),
        ];

        $now = date('Y-m-d H:i:s');
        $remark = trim((string)($input['remark'] ?? ''));

        if ($mode === 'update') {
            $applyId = (int)($input['apply_id'] ?? 0);
            $row = Db::name('meishida_beta_apply')->where('id', $applyId)->find();
            if (!$row) {
                throw new ValidateException('要更新的申请不存在，请刷新后重试');
            }
            if ((int)$row['status'] === 2) {
                throw new ValidateException('该申请已审核完成，不能直接用压缩包更新');
            }
            if ((string)$row['phone'] !== '' && $fields['phone'] !== '' && (string)$row['phone'] !== $fields['phone']) {
                throw new ValidateException('手机号与已有申请不一致，请核对后再更新，或改为新建');
            }
            $conflicts = $this->detectConflicts($row, $fields);
            $conflictMode = (string)($input['conflict_mode'] ?? '');
            if (!in_array($conflictMode, ['', 'keep', 'overwrite'], true)) {
                throw new ValidateException('冲突处理方式不正确，请重新选择');
            }
            if ($conflicts && $conflictMode === '') {
                return [
                    'need_conflict' => true,
                    'apply_id' => $applyId,
                    'mer_name' => (string)$row['mer_name'],
                    'conflicts' => $conflicts,
                ];
            }
            if ($conflicts && $conflictMode === 'keep') {
                $fields = $this->keepConflictingValues($fields, $conflicts);
            }

            $existingQuals = json_decode((string)($row['qualifications_json'] ?? '{}'), true) ?: [];
            $mergedQuals = $this->mergeQualifications($existingQuals, $qualifications);
            $existingImages = json_decode((string)($row['images'] ?? '[]'), true) ?: [];
            $mergedImages = array_slice(array_values(array_unique(array_merge($existingImages, $images))), 0, 30);

            $existingProfile = json_decode((string)($row['profile_json'] ?? '{}'), true) ?: [];
            $profile = $this->mergeProfile($existingProfile, $profile);
            $profile['import'] = $importMeta;

            $products = json_decode((string)($row['products'] ?? '[]'), true) ?: [];
            $sites = Db::name('meishida_join_site')->where('apply_id', $applyId)->select()->toArray();
            $patch = [
                'mer_name' => $fields['mer_name'],
                'contact_name' => $fields['contact_name'],
                'wechat' => $fields['wechat'] !== '' ? $fields['wechat'] : (string)$row['wechat'],
                'mer_type' => $fields['mer_type'] !== '' ? $fields['mer_type'] : (string)$row['mer_type'],
                'category' => $fields['category'] !== '' ? $fields['category'] : (string)$row['category'],
                'city' => $fields['city'] !== '' ? $fields['city'] : (string)$row['city'],
                'brand' => $fields['brand'] !== '' ? $fields['brand'] : (string)$row['brand'],
                'remark' => mb_substr(trim((string)$row['remark'] . '；补充资料：任务#' . $taskId . ($remark !== '' ? '，' . $remark : '')), 0, 500),
                'images' => json_encode($mergedImages, JSON_UNESCAPED_UNICODE),
                'qualifications_json' => json_encode($mergedQuals, JSON_UNESCAPED_UNICODE),
                'profile_json' => json_encode($profile, JSON_UNESCAPED_UNICODE),
            ];
            if ((string)$row['phone'] === '') {
                $patch['phone'] = $fields['phone'];
            }
            $patch['completeness'] = app(JoinRuleService::class)->completeness(
                array_merge($row, $patch), $mergedQuals, $products, $sites, $profile, count($mergedImages)
            );
            $patch['apply_stage'] = 3;
            $patch['stage1_done'] = 1;
            $patch['stage2_done'] = 1;
            if (empty($row['submit_time'])) $patch['submit_time'] = $now;
            Db::name('meishida_beta_apply')->where('id', $applyId)->update($patch);
            $this->scoreImportedApply($applyId, array_merge($row, $patch), $mergedQuals, $products, $sites, $profile, $mergedImages);
        } else {
            $profile['import'] = $importMeta;
            $products = [];
            $sites = [];
            $applyId = (int)Db::name('meishida_beta_apply')->insertGetId([
                'mer_name' => $fields['mer_name'],
                'contact_name' => $fields['contact_name'],
                'phone' => $fields['phone'],
                'uid' => 0,
                'account_type' => 'import',
                'wechat' => $fields['wechat'],
                'contact_phone' => '',
                'contact_wechat' => '',
                'wechat_qr' => '',
                'service_time' => '',
                'contact_show' => 0,
                'mer_type' => $fields['mer_type'],
                'category' => $fields['category'],
                'city' => $fields['city'],
                'brand' => $fields['brand'],
                'product_count' => 0,
                'price_range' => '',
                'remark' => mb_substr('来源：微信群/压缩包（任务#' . $taskId . '）' . ($remark !== '' ? '；' . $remark : ''), 0, 500),
                'images' => json_encode($images, JSON_UNESCAPED_UNICODE),
                'qualifications_json' => json_encode($qualifications, JSON_UNESCAPED_UNICODE),
                'products' => '[]',
                'status' => 0,
                'ip' => 'zip',
                'ua' => 'join-import',
                'profile_json' => json_encode($profile, JSON_UNESCAPED_UNICODE),
                'site_count' => 0,
                'completeness' => 0,
                'quality_score' => 0,
                'quality_grade' => '',
                'quality_json' => json_encode(['import' => true, 'task_id' => $taskId], JSON_UNESCAPED_UNICODE),
                'ai_review_status' => '',
                'review_time' => $now,
                'apply_stage' => 3,
                'stage1_done' => 1,
                'stage2_done' => 1,
                'submit_time' => $now,
                'create_time' => $now,
            ]);
            $newRow = Db::name('meishida_beta_apply')->where('id', $applyId)->find() ?: [];
            $completeness = app(JoinRuleService::class)->completeness(
                $newRow, $qualifications, $products, $sites, $profile, count($images)
            );
            Db::name('meishida_beta_apply')->where('id', $applyId)->update(['completeness' => $completeness]);
            $this->scoreImportedApply($applyId, $newRow, $qualifications, $products, $sites, $profile, $images);
        }

        $result = $this->mergeFieldsIntoResult($result, $fields);
        Db::name('meishida_join_import_task')->where('id', $taskId)->update([
            'status' => 1,
            'matched_apply_id' => $applyId,
            'match_mode' => $mode,
            'confirm_time' => $now,
            'result_json' => json_encode($result, JSON_UNESCAPED_UNICODE),
            'update_time' => $now,
        ]);
        $this->log($admin, 'import_confirm', $taskId, [
            'apply_id' => $applyId,
            'mode' => $mode,
            'mer_name' => $fields['mer_name'],
            'file_count' => count($files),
        ]);

        $updatedRow = Db::name('meishida_beta_apply')->where('id', $applyId)->find() ?: [];
        $skippedList = is_array($result['skipped'] ?? null) ? $result['skipped'] : [];
        $missingNow = $this->buildMissing($files, $fields, $skippedList, is_array($result['excel'] ?? null) ? $result['excel'] : []);
        $nextReply = $this->buildReply(
            $files,
            $fields,
            $missingNow,
            !empty($result['mixed']['suspected']),
            (int)($result['summary']['skipped'] ?? count($skippedList)),
            is_array($result['excel'] ?? null) ? $result['excel'] : []
        );

        return [
            'apply_id' => $applyId,
            'mode' => $mode,
            'mer_name' => $fields['mer_name'],
            'completeness' => (int)($updatedRow['completeness'] ?? 0),
            'missing' => $missingNow,
            'next_reply' => $nextReply,
        ];
    }

    /** 更新已有申请时的字段冲突检测 */
    private function detectConflicts(array $row, array $fields): array
    {
        $map = [
            'mer_name' => '店铺名称',
            'contact_name' => '联系人',
            'wechat' => '微信号',
            'mer_type' => '商户类型',
            'category' => '经营类目',
            'city' => '城市',
            'brand' => '品牌',
            'phone' => '手机号',
        ];
        $out = [];
        foreach ($map as $k => $label) {
            $old = trim((string)($row[$k] ?? ''));
            $new = trim((string)($fields[$k] ?? ''));
            if ($old !== '' && $new !== '' && $old !== $new) {
                $out[] = ['field' => $k, 'label' => $label, 'old' => $old, 'new' => $new];
            }
        }
        return $out;
    }

    private function keepConflictingValues(array $fields, array $conflicts): array
    {
        foreach ($conflicts as $c) {
            $k = (string)($c['field'] ?? '');
            if ($k !== '' && array_key_exists($k, $fields)) {
                $fields[$k] = (string)($c['old'] ?? '');
            }
        }
        return $fields;
    }

    /** 入库后按同一套规则引擎算质量分，避免列表显示 0 分 */    private function scoreImportedApply(int $applyId, array $row, array $quals, array $products, array $sites, array $profile, array $images): void
    {
        try {
            $review = app(JoinRuleService::class)->evaluate($row, $quals, $products, $sites, $profile, count($images), true);
            $json = [
                'score' => (int)$review['score'],
                'grade' => (string)$review['grade'],
                'dimensions' => $review['dimensions'] ?? [],
                'blocking' => $review['blocking'] ?? [],
                'warnings' => $review['warnings'] ?? [],
                'summary' => (string)($review['summary'] ?? ''),
                'import' => true,
            ];
            Db::name('meishida_beta_apply')->where('id', $applyId)->update([
                'quality_score' => (int)$review['score'],
                'quality_grade' => (string)$review['grade'],
                'quality_json' => json_encode($json, JSON_UNESCAPED_UNICODE),
            ]);
        } catch (\Throwable $e) {
            Log::warning('join import score failed: ' . $e->getMessage());
        }
    }

    // ===== 内部方法 =====

    private function normalizeName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        if (!mb_check_encoding($name, 'UTF-8')) {
            try {
                $name = (string)mb_convert_encoding($name, 'UTF-8', 'GBK');
            } catch (\Throwable $e) {
            }
        }
        return $name;
    }

    private function safeName(string $name): bool
    {
        if (strpos($name, "\0") !== false) return false;
        if (preg_match('#^[a-zA-Z]:#', $name)) return false;
        if (strpos($name, '/') === 0) return false;
        foreach (explode('/', $name) as $seg) {
            if ($seg === '..') return false;
        }
        return true;
    }

    /** 文件名关键词分类 */
    private function classify(string $name): array
    {
        $n = mb_strtolower($name, 'UTF-8');
        $has = function (array $words) use ($n): bool {
            foreach ($words as $w) {
                if (mb_strpos($n, $w) !== false) return true;
            }
            return false;
        };
        if ($has(['营业执照', '执照', 'license', 'yingye'])) return ['license', 85];
        if ($has(['身份证正面', '身份证人像', '人像面', '证面', 'idcard_front', 'id_front'])) return ['id_front', 85];
        if ($has(['身份证反面', '身份证国徽', '国徽面', 'idcard_back', 'id_back'])) return ['id_back', 85];
        if ($has(['身份证'])) return ['id_front', 55];
        if ($has(['食品经营许可', '食品流通许可', '食品经营'])) return ['food_license', 80];
        if ($has(['预包装', '备案信息', '备案表'])) return ['food_filing', 75];
        if ($has(['生产许可', 'sc证', 'sc许可']) || preg_match('/(^|[^a-z])sc[^a-z]/i', $n)) return ['sc_license', 70];
        if ($has(['授权', '商标'])) return ['brand_auth', 75];
        if ($has(['检测', '检验报告', '质检'])) return ['test_report', 75];
        if ($has(['报关', '检疫', '入境'])) return ['import_docs', 75];
        if ($has(['冷库', '冷链', '冷藏', '冷冻', '库房', '车间', '工厂'])) return ['cold_chain_proof', 65];
        if ($has(['报价', '价格表', '价目', '商品清单', '产品清单', '货单'])) return ['price_list', 65];
        if ($has(['门店', '店面', '门头', '实拍', '环境', '展示', '陈列', '仓库照片'])) return ['photo', 60];
        return ['other', 30];
    }

    /** 两张都叫“身份证”的图片：第二张自动归为反面 */
    private function postProcessIdCards(array &$files): void
    {
        $front = 0;
        $back = 0;
        foreach ($files as $f) {
            if ($f['category'] === 'id_front') $front++;
            if ($f['category'] === 'id_back') $back++;
        }
        if ($front > 1 && $back === 0) {
            $flipped = false;
            foreach ($files as &$f) {
                if ($f['category'] === 'id_front' && !$flipped) {
                    $flipped = true; // 保留第一张为正面
                    continue;
                }
                if ($f['category'] === 'id_front') {
                    $f['category'] = 'id_back';
                    $f['confidence'] = min((int)$f['confidence'], 55);
                }
            }
            unset($f);
        }
    }

    /** 解析 Excel 字节流（自研 xlsx 读取，不依赖 PhpSpreadsheet）：识别商户/商品表 */
    private function parseExcelBytes(string $bytes, string $name): array
    {
        $out = [
            'file' => $name, 'kind' => 'unknown', 'sheet' => '', 'headers' => [],
            'mapped' => [], 'rows' => 0, 'fields' => [], 'preview' => [],
            'companies' => [], 'warnings' => [],
        ];
        $ext = strtolower((string)pathinfo($name, PATHINFO_EXTENSION)) ?: 'xlsx';
        if ($ext === 'xls') {
            $out['warnings'][] = '旧版 .xls 暂不支持，请另存为 .xlsx 后上传';
            return $out;
        }
        if (strlen($bytes) > self::MAX_EXCEL_BYTES) {
            $out['warnings'][] = 'Excel 超过 10MB，未解析';
            return $out;
        }
        $sheets = $this->readXlsxSheets($bytes);
        if (!$sheets) {
            $out['warnings'][] = 'Excel 解析失败或没有可读工作表';
            return $out;
        }
        $best = null;
        foreach ($sheets as $sheet) {
            $report = $this->parseExcelSheet($sheet['rows'], $name, (string)$sheet['title']);
            if ($report !== null && ($best === null || $report['score'] > $best['score'])) {
                $best = $report;
            }
        }
        if ($best === null) {
            $out['warnings'][] = '未识别到可用表头（需含公司/联系人/商品/供货价等列名）';
            return $out;
        }
        unset($best['score']);
        return array_merge($out, $best);
    }

    /** 读取 xlsx（zip+xml）为 [[title, rows]]，最多 3 个 sheet、2000 行、50 列 */
    private function readXlsxSheets(string $bytes): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'msdxls');
        if ($tmp === false) return [];
        @file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) { @unlink($tmp); return []; }
        $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        // 资源上限：单部件 ≤20MB、总解压 ≤50MB，防止压缩炸弹/超大 XML 打爆 worker
        $budget = 52428800;
        $used = 0;
        $readPart = function (string $name) use ($zip, &$used, $budget) {
            $st = $zip->statName($name);
            if (!is_array($st)) return false;
            $size = (int)($st['size'] ?? 0);
            if ($size <= 0 || $size > 20971520) return false;
            $used += $size;
            if ($used > $budget) return false;
            return $zip->getFromName($name);
        };
        $shared = [];
        $sharedXml = $readPart('xl/sharedStrings.xml');
        if ($sharedXml !== false) {
            $sx = @simplexml_load_string($sharedXml);
            if ($sx !== false) {
                foreach ($sx->children($ns)->si as $si) {
                    $text = '';
                    $nodes = $si->xpath('.//*[local-name()="t"]');
                    if (is_array($nodes)) {
                        foreach ($nodes as $t) $text .= (string)$t;
                    }
                    $shared[] = $text;
                }
            }
        }
        $names = [];
        $wbXml = $readPart('xl/workbook.xml');
        if ($wbXml !== false) {
            $wx = @simplexml_load_string($wbXml);
            if ($wx !== false) {
                foreach ($wx->children($ns)->sheets->sheet as $sh) {
                    $attrs = $sh->attributes();
                    $names[] = (string)($attrs['name'] ?? '');
                }
            }
        }
        $out = [];
        for ($i = 1; $i <= self::MAX_EXCEL_SHEETS; $i++) {
            $xml = $readPart('xl/worksheets/sheet' . $i . '.xml');
            if ($xml === false) break;
            $sx = @simplexml_load_string($xml);
            if ($sx === false) continue;
            $rows = [];
            $maxCol = 0;
            foreach ($sx->children($ns)->sheetData->row as $row) {
                $cells = [];
                $rowAttrs = $row->attributes();
                $rowNum = (int)($rowAttrs['r'] ?? 0);
                foreach ($row->c as $c) {
                    $attrs = $c->attributes();
                    $ref = (string)($attrs['r'] ?? '');
                    if (!preg_match('/^([A-Z]+)(\d+)$/', $ref, $m)) continue;
                    $col = $this->xlsxColIndex($m[1]);
                    if ($col < 1 || $col > self::MAX_EXCEL_COLS) continue;
                    $type = (string)($attrs['t'] ?? '');
                    $val = '';
                    if ($type === 's') {
                        $idx = (int)$c->v;
                        $val = $shared[$idx] ?? '';
                    } elseif ($type === 'inlineStr') {
                        $text = '';
                        $nodes = $c->is->xpath('.//*[local-name()="t"]');
                        if (is_array($nodes)) {
                            foreach ($nodes as $t) $text .= (string)$t;
                        }
                        $val = $text;
                    } else {
                        $val = (string)$c->v;
                    }
                    $cells[$col] = trim($val);
                    if ($col > $maxCol) $maxCol = $col;
                }
                $line = [];
                for ($col = 1; $col <= $maxCol; $col++) $line[] = $cells[$col] ?? '';
                if ($rowNum <= self::MAX_EXCEL_ROWS) $rows[] = $line;
                if (count($rows) >= self::MAX_EXCEL_ROWS) break;
            }
            $out[] = ['title' => $names[$i - 1] ?? ('Sheet' . $i), 'rows' => $rows];
        }
        $zip->close();
        @unlink($tmp);
        return $out;
    }

    private function xlsxColIndex(string $letters): int
    {
        $n = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $n = $n * 26 + (ord($letters[$i]) - 64);
        }
        return $n;
    }

    private function parseExcelSheet(array $rows, string $name, string $title = ''): ?array
    {
        if (!$rows) return null;
        $warnings = [];
        $headRows = array_slice($rows, 0, 10);
        $bestIdx = null;
        $bestScore = 0;
        $bestMap = [];
        foreach ($headRows as $idx => $row) {
            $map = [];
            foreach ($row as $ci => $cell) {
                $key = $this->excelHeaderKey((string)$cell);
                if ($key !== '' && !isset($map[$key])) $map[$key] = $ci;
            }
            if (count($map) > $bestScore) {
                $bestScore = count($map);
                $bestIdx = $idx;
                $bestMap = $map;
            }
        }
        if ($bestIdx === null || $bestScore < 2) return null;

        $merchantKeys = ['mer_name', 'license_name', 'credit_code', 'legal_person', 'contact_name', 'phone', 'license_address'];
        $productKeys = ['name', 'spec_unit', 'box_spec', 'net_weight', 'barcode', 'supply_price', 'min_price', 'stock', 'shelf_life'];
        $mCount = 0;
        $pCount = 0;
        foreach (array_keys($bestMap) as $k) {
            if (in_array($k, $merchantKeys, true)) $mCount++;
            if (in_array($k, $productKeys, true)) $pCount++;
        }
        if ($mCount >= 2 && $mCount >= $pCount) {
            $kind = 'merchant';
        } elseif ($pCount >= 2) {
            $kind = 'product';
        } else {
            return null;
        }

        $data = [];
        $count = count($rows);
        for ($r = $bestIdx + 1; $r < $count; $r++) {
            $line = $rows[$r];
            $row = [];
            foreach ($bestMap as $k => $ci) {
                $row[$k] = trim((string)($line[$ci] ?? ''));
            }
            $nonEmpty = false;
            foreach ($row as $v) { if ($v !== '') { $nonEmpty = true; break; } }
            if ($nonEmpty) $data[] = $row;
            if (count($data) >= self::MAX_EXCEL_ROWS) break;
        }

        $report = [
            'file' => $name,
            'sheet' => $title,
            'kind' => $kind,
            'headers' => array_values($headRows[$bestIdx]),
            'mapped' => array_keys($bestMap),
            'rows' => count($data),
            'warnings' => $warnings,
            'fields' => [],
            'preview' => [],
            'companies' => [],
        ];
        if ($kind === 'merchant') {
            $report['fields'] = $data[0] ?? [];
            $companyKey = isset($bestMap['license_name']) ? 'license_name' : (isset($bestMap['mer_name']) ? 'mer_name' : '');
            if ($companyKey !== '') {
                $seen = [];
                foreach ($data as $row) {
                    $v = trim((string)($row[$companyKey] ?? ''));
                    if ($v !== '') $seen[$v] = 1;
                }
                $report['companies'] = array_keys($seen);
                if (count($report['companies']) > 1) {
                    $report['warnings'][] = '一张表里识别到多个公司名称，疑似多商户混表，请拆分';
                }
            }
        } else {
            $report['preview'] = array_slice($data, 0, 10);
        }
        $report['score'] = $bestScore;
        return $report;
    }

    private function excelHeaderKey(string $header): string
    {
        $h = str_replace([' ', '　', '_', '-', '（', '）', '(', ')'], '', $header);
        if ($h === '') return '';
        $map = [
            'license_name' => ['营业执照名称', '执照名称', '公司全称'],
            'credit_code' => ['统一社会信用代码', '信用代码', '纳税人识别号', '税号'],
            'legal_person' => ['法定代表人', '法人', '经营者'],
            'phone' => ['联系人手机号', '联系人电话', '手机号', '手机', '联系电话', '电话'],
            'contact_name' => ['联系人', '对接人'],
            'license_address' => ['注册地址', '住所', '公司地址'],
            'mer_name' => ['公司名称', '企业名称', '店铺名称', '商户名称', '公司'],
            'wechat' => ['微信号', '微信'],
            'mer_type' => ['商户类型', '类型'],
            'category' => ['经营类目', '主营类目', '类目'],
            'city' => ['所在城市', '城市', '区域'],
            'service_time' => ['服务时段', '营业时间'],
            'brand' => ['品牌名称', '品牌'],
            'name' => ['商品名称', '商品名', '产品名称', '品名'],
            'spec_unit' => ['销售单位', '单位'],
            'box_spec' => ['箱规', '包装规格'],
            'net_weight' => ['净含量', '规格'],
            'barcode' => ['69码', '条形码', '条码'],
            'supply_price' => ['供货价', '成本价', '供应价'],
            'min_price' => ['最低批发价', '最低销售价', '最低价', '批发价'],
            'market_price' => ['市场价', '建议零售价', '零售价'],
            'stock' => ['库存'],
            'moq' => ['起批量', '起订量'],
            'shelf_life' => ['保质期'],
            'storage' => ['储存条件', '储存'],
            'origin' => ['产地'],
            'is_import' => ['是否进口', '进口'],
        ];
        foreach ($map as $key => $words) {
            foreach ($words as $w) {
                if (mb_strpos($h, $w) !== false) return $key;
            }
        }
        return '';
    }

    private function buildResult(array $files, array $ocrErrors, bool $licenseFound, array $skipped, array $excelReports = []): array
    {
        $skippedCount = count($skipped);
        $prefill = [
            'mer_name' => '',
            'credit_code' => '',
            'legal_person' => '',
            'license_address' => '',
            'contact_name' => '',
            'phone' => '',
            'wechat' => '',
            'mer_type' => '',
            'category' => '',
            'city' => '',
            'brand' => '',
        ];
        $licenses = [];
        foreach ($files as $f) {
            if ($f['category'] !== 'license' || empty($f['extracted_json'])) continue;
            $d = json_decode((string)$f['extracted_json'], true) ?: [];
            if (!$d) continue;
            $licenses[] = [
                'file_id' => (int)($f['id'] ?? 0),
                'name' => (string)($d['name'] ?? ''),
                'credit_code' => strtoupper((string)($d['credit_code'] ?? '')),
                'legal_person' => (string)($d['legal_person'] ?? ''),
                'address' => (string)($d['address'] ?? ''),
            ];
            if ($prefill['mer_name'] === '' && ($d['name'] ?? '') !== '') $prefill['mer_name'] = (string)$d['name'];
            if ($prefill['credit_code'] === '' && ($d['credit_code'] ?? '') !== '') $prefill['credit_code'] = strtoupper((string)$d['credit_code']);
            if ($prefill['legal_person'] === '' && ($d['legal_person'] ?? '') !== '') $prefill['legal_person'] = (string)$d['legal_person'];
            if ($prefill['license_address'] === '' && ($d['address'] ?? '') !== '') $prefill['license_address'] = (string)$d['address'];
        }

        $codes = [];
        $names = [];
        $excelCompanies = [];
        foreach ($excelReports as $rep) {
            if (($rep['kind'] ?? '') === 'merchant') {
                foreach (($rep['fields'] ?? []) as $k => $v) {
                    if (isset($prefill[$k]) && $prefill[$k] === '' && trim((string)$v) !== '') {
                        $prefill[$k] = (string)$v;
                    }
                }
                // 只有“营业执照名称”列时，回填到店铺/公司名称
                if ($prefill['mer_name'] === '' && trim((string)($rep['fields']['license_name'] ?? '')) !== '') {
                    $prefill['mer_name'] = (string)$rep['fields']['license_name'];
                }
            }
            // Excel 公司名只作提示，不参与混包硬阻断（避免简称/全角差异误杀）
            foreach (($rep['companies'] ?? []) as $c) {
                $c = trim((string)$c);
                if ($c !== '') $excelCompanies[$c] = 1;
            }
        }
        foreach ($licenses as $l) {
            if ($l['credit_code'] !== '') $codes[$l['credit_code']] = 1;
            if ($l['name'] !== '') $names[$l['name']] = 1;
        }
        $mixed = count($codes) > 1 || count($names) > 1;

        $ocrStatus = 'none';
        if ($licenseFound) $ocrStatus = 'ok';
        elseif ($ocrErrors) $ocrStatus = 'failed';

        $low = [];
        if ($prefill['mer_name'] === '') $low[] = 'mer_name';
        if ($prefill['credit_code'] === '') $low[] = 'credit_code';
        if ($prefill['legal_person'] === '') $low[] = 'legal_person';

        $missing = $this->buildMissing($files, $prefill, $skipped, $excelReports);

        return [
            'prefill' => $prefill,
            'ocr' => [
                'status' => $ocrStatus,
                'licenses' => $licenses,
                'errors' => array_slice($ocrErrors, 0, 5),
            ],
            'mixed' => [
                'suspected' => $mixed,
                'license_count' => max(count($codes), count($names)),
            ],
            'low_fields' => $low,
            'missing' => $missing,
            'excel' => $excelReports,
            'excel_companies' => array_keys($excelCompanies),
            'skipped' => array_slice($skipped, 0, 20),
            'summary' => [
                'file_count' => count($files),
                'skipped' => $skippedCount,
            ],
        ];
    }

    /** 运营填写的字段回写预填，下次打开任务仍能看到 */
    private function mergeFieldsIntoResult(array $result, array $fields): array
    {
        $prefill = is_array($result['prefill'] ?? null) ? $result['prefill'] : [];
        foreach (['mer_name', 'credit_code', 'legal_person', 'license_address', 'contact_name', 'phone', 'wechat', 'mer_type', 'category', 'city', 'brand'] as $key) {
            if (isset($fields[$key]) && trim((string)$fields[$key]) !== '') {
                $prefill[$key] = $fields[$key];
            }
        }
        $result['prefill'] = $prefill;
        return $result;
    }

    private function buildMissing(array $files, array $fields, array $skipped = [], array $excelReports = []): array
    {
        $cats = [];
        foreach ($files as $f) {
            $cats[(string)$f['category']] = true;
        }
        // 被跳过的 Excel 报价单：不要一边跳过、一边还催报价单
        $priceXlsx = false;
        foreach ($skipped as $s) {
            $name = (string)($s['name'] ?? '');
            $reason = (string)($s['reason'] ?? '');
            if (mb_strpos($reason, '格式不支持') !== false && preg_match('/报价|价格|价目|清单|货单/u', $name)) {
                $priceXlsx = true;
                break;
            }
        }
        $must = [];
        $later = [];
        if (empty($cats['license'])) {
            $must[] = ['field' => 'license', 'label' => '营业执照', 'tip' => '请拍清晰原件，四角完整'];
        }
        if (empty($cats['id_front'])) {
            $must[] = ['field' => 'id_front', 'label' => '法人身份证正面', 'tip' => '人像面，文字清晰'];
        }
        if (empty($cats['id_back'])) {
            $must[] = ['field' => 'id_back', 'label' => '法人身份证反面', 'tip' => '国徽面，文字清晰'];
        }
        if (trim((string)($fields['contact_name'] ?? '')) === '') {
            $must[] = ['field' => 'contact_name', 'label' => '联系人姓名', 'tip' => '请直接文字回复'];
        }
        if (trim((string)($fields['phone'] ?? '')) === '') {
            $must[] = ['field' => 'phone', 'label' => '联系人手机号', 'tip' => '请直接文字回复 11 位手机号'];
        }
        if (empty($cats['food_license']) && empty($cats['food_filing']) && empty($cats['sc_license'])) {
            $later[] = ['field' => 'food', 'label' => '食品经营许可证/备案/SC', 'tip' => '初审前补充'];
        }
        if (empty($cats['cold_chain_proof'])) {
            $later[] = ['field' => 'cold_chain_proof', 'label' => '冷库/冷链证明', 'tip' => '上架前补充'];
        }
        if (empty($cats['brand_auth'])) {
            $later[] = ['field' => 'brand_auth', 'label' => '品牌授权书', 'tip' => '上架前补充'];
        }
        if (empty($cats['test_report'])) {
            $later[] = ['field' => 'test_report', 'label' => '商品检测报告', 'tip' => '上架前补充'];
        }
        $hasProductExcel = false;
        foreach ($excelReports as $rep) {
            if (($rep['kind'] ?? '') === 'product' && (int)($rep['rows'] ?? 0) > 0) { $hasProductExcel = true; break; }
        }
        if (empty($cats['price_list']) && !$hasProductExcel) {
            $later[] = $priceXlsx
                ? ['field' => 'price_list', 'label' => '商品清单/报价单（已收到 Excel）', 'tip' => '请转图片/PDF，或由运营在后台录入']
                : ['field' => 'price_list', 'label' => '商品清单/报价单', 'tip' => '也可后续在后台录入'];
        }
        return ['must' => $must, 'later' => $later];
    }

    private function buildReply(array $files, array $fields, array $missing, bool $mixed, int $skippedCount = 0, array $excelReports = []): string
    {
        $contact = trim((string)($fields['contact_name'] ?? ''));
        $lines = [];
        $lines[] = '【每食达入驻资料】' . ($contact !== '' ? $contact . '您好' : '您好')
            . '，已收到您发来的入驻资料（' . count($files) . ' 个文件）'
            . ($skippedCount > 0 ? '，另有 ' . $skippedCount . ' 个文件格式不支持已跳过' : '') . '。';

        $groups = [];
        foreach ($files as $f) {
            $cat = (string)$f['category'];
            if (!isset($groups[$cat])) $groups[$cat] = [];
            $groups[$cat][] = $f;
        }
        $recognized = [];
        if (!empty($groups['license'])) {
            $extracted = json_decode((string)($groups['license'][0]['extracted_json'] ?? '{}'), true) ?: [];
            $name = trim((string)($extracted['name'] ?? ''));
            $code = trim((string)($extracted['credit_code'] ?? ''));
            $line = '营业执照';
            if ($name !== '') $line .= '：' . $name;
            if ($code !== '') $line .= ($name !== '' ? '（' : '：') . '统一社会信用代码 ' . $code . ($name !== '' ? '）' : '');
            $recognized[] = $line;
        }
        foreach (['id_front', 'id_back', 'food_license', 'food_filing', 'sc_license', 'cold_chain_proof', 'brand_auth', 'test_report', 'import_docs', 'photo', 'price_list', 'other'] as $key) {
            if (!empty($groups[$key])) {
                $recognized[] = (self::categoryLabels()[$key] ?? $key) . (count($groups[$key]) > 1 ? '（' . count($groups[$key]) . ' 张）' : '');
            }
        }

        if ($recognized) {
            $lines[] = '';
            $lines[] = '已识别：';
            foreach ($recognized as $i => $item) {
                $lines[] = ($i + 1) . '. ' . $item;
            }
        } else {
            $lines[] = '';
            $lines[] = '暂未识别到有效证件照片，请补拍清晰原件。';
        }

        if ($excelReports) {
            $merchantFields = 0;
            $productRows = 0;
            foreach ($excelReports as $rep) {
                if (($rep['kind'] ?? '') === 'merchant') {
                    $merchantFields += count(array_filter((array)($rep['fields'] ?? []), function ($v) { return trim((string)$v) !== ''; }));
                } elseif (($rep['kind'] ?? '') === 'product') {
                    $productRows += (int)($rep['rows'] ?? 0);
                }
            }
            $lines[] = '';
            if ($merchantFields === 0 && $productRows === 0) {
                $lines[] = 'Excel 未识别到可用表头，文件已留存，请运营人工核对。';
            } else {
                $lines[] = 'Excel 已读取：' . ($merchantFields > 0 ? '商户信息 ' . $merchantFields . ' 项' : '')
                    . ($merchantFields > 0 && $productRows > 0 ? ' / ' : '')
                    . ($productRows > 0 ? '商品报价 ' . $productRows . ' 行（商品由运营在 sp.simadongpin.com 协助录入，本期暂未开放自助）' : '');
            }
        }

        if (!empty($missing['must'])) {
            $lines[] = '';
            $lines[] = '还需补充（请按编号回复或补发）：';
            foreach ($missing['must'] as $i => $m) {
                $lines[] = ($i + 1) . '. ' . $m['label'] . '：' . $m['tip'];
            }
        }
        if (!empty($missing['later'])) {
            $lines[] = '';
            $lines[] = '可后补（初审/上架前提供即可）：';
            foreach ($missing['later'] as $i => $m) {
                $lines[] = ($i + 1) . '. ' . $m['label'] . '：' . $m['tip'];
            }
        }
        if ($mixed) {
            $lines[] = '';
            $lines[] = '提示：资料里识别到多个营业执照，如您有多个公司主体，请按公司分别打包发送。';
        }
        $lines[] = '';
        $lines[] = '补发方式：直接在群里按编号回复；多个文件可打包成 zip 压缩包，文件名写「公司名+资料」。';
        $lines[] = '如已发过但被漏识别，请回复本消息，我们会重新核对。';

        return implode("\n", $lines);
    }

    private function cleanFields(array $input, array $prefill): array
    {
        $pick = function (string $key, int $max, string $default = '') use ($input, $prefill): string {
            // 前端表单会显式提交所有字段：提交了就以提交值为准（允许运营清空错误识别），未提交才回退预填
            $v = array_key_exists($key, $input)
                ? trim((string)$input[$key])
                : trim((string)($prefill[$key] ?? $default));
            return mb_substr($v, 0, $max);
        };
        return [
            'mer_name' => $pick('mer_name', 60),
            'credit_code' => strtoupper($pick('credit_code', 30)),
            'legal_person' => $pick('legal_person', 30),
            'license_address' => $pick('license_address', 255),
            'contact_name' => $pick('contact_name', 30),
            'phone' => preg_replace('/\s+/', '', $pick('phone', 11)),
            'wechat' => $pick('wechat', 60),
            'mer_type' => JoinRuleService::normalizeMerType($pick('mer_type', 30)),
            'category' => $pick('category', 60),
            'city' => $pick('city', 60),
            'brand' => $pick('brand', 60),
        ];
    }

    private function validateFields(array $fields): void
    {
        if ($fields['mer_name'] === '') {
            throw new ValidateException('请填写店铺/公司名称（或先选择归属商户）');
        }
        // 联系人/手机号可后补；填了才校验格式（2026-12-10 起不阻断分批录入）
        if ($fields['phone'] !== '' && !preg_match('/^1[3-9]\d{9}$/', $fields['phone'])) {
            throw new ValidateException('请填写正确的 11 位联系人手机号');
        }
    }

    /** 把运营调整后的分类写回文件表 */
    private function applyFileCategories(int $taskId, $fileCats): void
    {
        if (!is_array($fileCats)) return;
        $allowed = array_keys(self::categoryLabels());
        foreach ($fileCats as $item) {
            if (!is_array($item)) continue;
            $id = (int)($item['id'] ?? 0);
            $cat = (string)($item['category'] ?? '');
            if ($id <= 0 || !in_array($cat, $allowed, true)) continue;
            Db::name('meishida_join_import_file')->where('id', $id)->where('task_id', $taskId)->update(['category' => $cat]);
        }
    }

    /** 文件分类 => 资质 JSON（按类型上限截断） */
    private function buildQualifications(array $files): array
    {
        $types = app(JoinQualificationService::class)->types();
        $map = $this->qualMap();
        $out = [];
        foreach ($files as $f) {
            $cat = (string)$f['category'];
            if (!isset($map[$cat])) continue;
            $key = $map[$cat];
            if (!isset($types[$key])) continue;
            $max = (int)($types[$key]['max'] ?? 1);
            $url = (string)$f['stored_path'];
            if ($url === '') continue;
            $out[$key] = $out[$key] ?? [];
            if (count($out[$key]) >= $max) continue;
            if (!in_array($url, $out[$key], true)) $out[$key][] = $url;
        }
        return $out;
    }

    private function mergeQualifications(array $existing, array $incoming): array
    {
        $types = app(JoinQualificationService::class)->types();
        $out = $existing;
        foreach ($incoming as $key => $urls) {
            if (!isset($types[$key])) continue;
            $max = (int)($types[$key]['max'] ?? 1);
            $list = is_array($out[$key] ?? null) ? $out[$key] : [];
            foreach ((array)$urls as $u) {
                if (!is_string($u) || $u === '') continue;
                if (count($list) >= $max) break;
                if (!in_array($u, $list, true)) $list[] = $u;
            }
            if ($list) $out[$key] = $list;
        }
        return $out;
    }

    private function mergeProfile(array $existing, array $incoming): array
    {
        $out = $existing;
        foreach (['license_name', 'credit_code'] as $key) {
            if ((string)($incoming[$key] ?? '') !== '') {
                $out[$key] = $incoming[$key];
            }
        }
        foreach ($incoming as $k => $v) {
            if (!array_key_exists($k, $out)) $out[$k] = $v;
        }
        return $out;
    }

    /** 手机号 / 统一社会信用代码匹配已有申请 */
    private function matchApplies(string $phone, string $creditCode): array    {
        $phone = preg_replace('/\s+/', '', trim($phone));
        $creditCode = strtoupper(trim($creditCode));
        if ($phone === '' && $creditCode === '') return [];

        $rows = [];
        if ($phone !== '') {
            $rows = Db::name('meishida_beta_apply')->where('phone', $phone)->field('id,mer_name,phone,status,create_time')->limit(5)->select()->toArray();
        }
        if ($creditCode !== '') {
            $more = Db::name('meishida_beta_apply')->whereLike('profile_json', '%' . $creditCode . '%')
                ->field('id,mer_name,phone,status,create_time')->limit(5)->select()->toArray();
            $map = [];
            foreach ($rows as $r) $map[(int)$r['id']] = true;
            foreach ($more as $r) {
                if (!isset($map[(int)$r['id']])) $rows[] = $r;
            }
        }
        foreach ($rows as &$r) {
            $r['status_text'] = [0 => '待处理', 1 => '处理中', 2 => '已完成'][(int)$r['status']] ?? '待处理';
        }
        unset($r);
        return $rows;
    }

    /** 后台按名称/手机号/信用代码搜索已有申请（归属商户用） */
    public function searchApplies(string $keyword, int $limit = 10): array
    {
        $kw = trim($keyword);
        if ($kw === '' || mb_strlen($kw) < 2) return [];
        $limit = max(1, min(20, $limit));
        $rows = Db::name('meishida_beta_apply')
            ->whereLike('mer_name', '%' . $kw . '%')
            ->whereOr('phone', 'like', '%' . $kw . '%')
            ->whereOr('profile_json', 'like', '%' . $kw . '%')
            ->field('id,mer_name,phone,status,create_time,profile_json')
            ->order('id desc')
            ->limit($limit)
            ->select()->toArray();
        $statusMap = [0 => '待处理', 1 => '处理中', 2 => '已完成'];
        foreach ($rows as &$r) {
            $profile = json_decode((string)($r['profile_json'] ?? '{}'), true) ?: [];
            $r['license_name'] = (string)($profile['license_name'] ?? '');
            unset($r['profile_json']);
            $p = (string)$r['phone'];
            if (strlen($p) === 11) {
                $r['phone'] = substr($p, 0, 3) . '****' . substr($p, -4);
            }
            $r['status_text'] = $statusMap[(int)$r['status']] ?? '待处理';
        }
        unset($r);
        return $rows;
    }

    private function relPath($upload): string
    {
        $info = $upload->getFileInfo();
        return (string)($info->filePath ?? '');
    }

    private function absoluteUrl(string $path): string
    {
        if ($path === '') return '';
        if (preg_match('#^https?://#i', $path)) return $path;
        $domain = '';
        try {
            $domain = (string)request()->domain();
        } catch (\Throwable $e) {
        }
        if ($domain === '') $domain = (string)systemConfig('site_url');
        return rtrim($domain, '/') . '/' . ltrim($path, '/');
    }

    private function localPath(string $rel): string
    {
        if ($rel === '' || preg_match('#^https?://#i', $rel)) return '';
        if (strpos($rel, '/uploads/') !== 0) return '';
        return app()->getRootPath() . 'public' . $rel;
    }

    private function log(array $admin, string $action, int $targetId, $detail = null): void
    {
        try {
            app()->make(JoinAdminAuthService::class)->log($admin, $action, 'join_import', $targetId, $detail, '');
        } catch (\Throwable $e) {
        }
    }
}
