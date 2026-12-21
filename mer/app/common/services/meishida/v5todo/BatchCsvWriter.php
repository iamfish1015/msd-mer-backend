<?php
// +----------------------------------------------------------------------
// | V5.15 · 失败行 CSV 写入器（未部署）
// | 位置：<项目根>/runtime/batch/{job_id}.csv
// | 列：id,reason,old_value（固定 3 列；old_value 为 JSON 字符串）
// | 编码：UTF-8 with BOM（Excel 直接打开不乱码）
// | 安全：目录 0775，文件名只含数字 job_id，不接受外部路径
// +----------------------------------------------------------------------

namespace app\common\services\meishida\v5todo;

class BatchCsvWriter
{
    private string $root;

    public function __construct(string $projectRoot)
    {
        $this->root = rtrim($projectRoot, '/\\');
    }

    /**
     * @param array<int,array{id:int,reason:string,old_value:string}> $failed
     * @return string 相对项目根的路径，如 runtime/batch/12.csv；无失败返回 ''
     */
    public function write(int $jobId, array $failed): string
    {
        if ($jobId <= 0 || !$failed) {
            return '';
        }
        $dir = $this->root . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'batch';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new BatchException('失败明细目录不可写', 500, 'BATCH_CSV_DIR');
        }
        $name = $jobId . '.csv';
        $abs = $dir . DIRECTORY_SEPARATOR . $name;
        $fp = @fopen($abs, 'wb');
        if (!$fp) {
            throw new BatchException('失败明细文件写入失败', 500, 'BATCH_CSV_WRITE');
        }
        // UTF-8 BOM
        fwrite($fp, "\xEF\xBB\xBF");
        fputcsv($fp, ['id', 'reason', 'old_value']);
        foreach ($failed as $row) {
            fputcsv($fp, [
                (int)$row['id'],
                (string)$row['reason'],
                (string)$row['old_value'],
            ]);
        }
        fclose($fp);
        return 'runtime/batch/' . $name;
    }

    public function absolutePath(string $relative): string
    {
        return $this->root . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative);
    }
}
