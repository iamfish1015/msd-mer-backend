<?php
// +----------------------------------------------------------------------
// | 每食达 V5 · 关键操作审计
// | 平台端查询接口：/sys/meishida/audit/{lst,options,detail,export}
// | 权限：仅平台管理员（adminInfo），商户/员工令牌一律 403
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\AuditLogRepository;
use app\common\services\meishida\AuditCodes;
use crmeb\basic\BaseController;
use think\App;

class AuditLog extends BaseController
{
    /** @var AuditLogRepository */
    protected $repository;

    public function __construct(App $app, AuditLogRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * 列表：筛选 操作人 / 时间区间 / 模块(域) / 操作码 / 对象ID / 结果 / 商户 / 关键词
     * include_legacy=1 时把历史 4 张老表（v_audit_union）并入第二段返回
     */
    public function lst()
    {
        $this->assertPlatform();
        [$page, $limit] = $this->getPage();
        $filters = $this->filters();
        $filters['page'] = $page;
        $filters['limit'] = min(100, max(1, (int)$limit));

        $result = $this->repository->lst($filters);
        return app('json')->success([
            'count' => $result['count'],
            'list'  => $result['list'],
            'page'  => (int)$page,
            'limit' => (int)$filters['limit'],
            'legacy' => $this->legacyIfNeeded($filters),
        ]);
    }

    /**
     * 筛选项枚举（页面下拉：模块 / 操作码 / 来源端 / 结果 + 实际已出现操作码计数）
     */
    public function options()
    {
        $this->assertPlatform();
        return app('json')->success($this->repository->options());
    }

    /**
     * 详情：单条审计（含完整 before/after/diff；仍旧是脱敏后的值）
     */
    public function detail($id)
    {
        $this->assertPlatform();
        $id = (int)$id;
        $row = null;
        try {
            $row = \think\facade\Db::name('msd_operation_log')->where('log_id', $id)->find();
        } catch (\Throwable $e) {
            $row = null;
        }
        if (!$row) {
            return app('json')->fail('审计记录不存在');
        }
        $row = is_array($row) ? $row : (array)$row;
        $row = AuditLogRepository::formatRow($row);
        foreach (['before_json', 'after_json', 'diff_json'] as $k) {
            if (!empty($row[$k]) && is_string($row[$k])) {
                $decoded = json_decode($row[$k], true);
                $row[$k] = json_last_error() === JSON_ERROR_NONE ? $decoded : $row[$k];
            }
        }
        return app('json')->success($row);
    }

    /**
     * 导出：CSV（UTF-8 BOM），上限 10000 行，字段与列表 8 列一致
     */
    public function export()
    {
        $this->assertPlatform();
        $filters = $this->filters();
        $rows = $this->repository->exportRows($filters, 10000);

        $header = ['时间', '操作人', '操作人类型', '来源端', '模块', '操作码', '操作', '对象类型', '对象ID', '对象编号', '改前→改后', '备注', '结果', '失败原因', 'IP', '请求ID'];
        $lines = ["\xEF\xBB\xBF" . implode(',', $header)];
        foreach ($rows as $r) {
            $lines[] = implode(',', array_map(function ($v) {
                $s = is_scalar($v) || $v === null ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE);
                $s = str_replace(["\r", "\n", '"'], [' ', ' ', '""'], $s);
                return '"' . $s . '"';
            }, [
                $r['create_time'] ?? '',
                $r['operator_name'] ?? $r['admin_account'] ?? '',
                $this->opTypeLabel((string)($r['operator_type'] ?? '')),
                $r['source_label'] ?? '',
                $r['module'] ?? '',
                $r['op_code'] ?? '',
                $r['op_label'] ?? '',
                $r['target_type'] ?? '',
                $r['target_id'] ?? '',
                $r['target_sn'] ?? '',
                $r['diff_text'] ?? '',
                $r['remark'] ?? '',
                $r['result_label'] ?? '',
                $r['err_msg'] ?? '',
                $r['ip'] ?? '',
                $r['request_id'] ?? '',
            ]));
        }
        $this->exportCsv('关键操作审计_' . date('Ymd_Hi') . '.csv', implode("\n", $lines));
    }

    // ------------------------------------------------------------------ 内部

    protected function filters(): array
    {
        $params = $this->request->params([
            'operator', 'start_time', 'end_time', 'domain', 'module', 'op_code',
            'target_type', 'target_id', 'target_sn', 'merchant_id', 'result', 'keyword',
            'include_legacy',
        ]);
        return is_array($params) ? $params : [];
    }

    protected function legacyIfNeeded(array $filters): array
    {
        if ((string)($filters['include_legacy'] ?? '0') !== '1') {
            return [];
        }
        try {
            return $this->repository->legacyLst($filters);
        } catch (\Throwable $e) {
            return ['count' => 0, 'list' => [], 'error' => '历史视图不可用（未执行 02-audit-legacy-view.sql）'];
        }
    }

    /** 仅平台管理员可查审计（商户/员工令牌一律拒绝） */
    protected function assertPlatform(): void
    {
        $admin = null;
        try {
            $admin = $this->request->adminInfo();
        } catch (\Throwable $e) {
            $admin = null;
        }
        $admin = $admin ? (array)$admin : [];
        if (empty($admin) || !empty($admin['merchant_admin_id'])) {
            throw new \think\exception\ValidateException('仅平台管理员可查询操作审计');
        }
    }

    protected function opTypeLabel(string $type): string
    {
        $map = [
            AuditCodes::OP_PLATFORM_ADMIN => '平台管理员',
            AuditCodes::OP_MERCHANT_ADMIN => '商户管理员',
            AuditCodes::OP_MERCHANT_STAFF => '商户员工',
            AuditCodes::OP_USER           => '买家',
            AuditCodes::OP_SYSTEM         => '系统',
        ];
        return $map[$type] ?? $type;
    }

    /**
     * 输出 CSV（Swoole/php-fpm 通用：走 response，不落地文件）
     */
    protected function exportCsv(string $filename, string $content): void
    {
        $content = $content === '' ? '' : $content;
        $resp = response($content, 200, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . rawurlencode($filename) . '"',
            'Cache-Control'       => 'no-store',
        ]);
        throw new \think\exception\HttpResponseException($resp);
    }
}
