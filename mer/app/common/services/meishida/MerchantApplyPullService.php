<?php
// +----------------------------------------------------------------------
// | 每食达：join 入驻审核通过后拉取到小程序后台（O-58）
// | 数据源：eb_meishida_beta_apply（status=2 已通过；intention_id=0 未拉取）
// | 目标：eb_merchant_intention + eb_meishida_merchant_apply_ext
// | 幂等：仅处理 intention_id=0，成功后回写 intention_id
// +----------------------------------------------------------------------

namespace app\common\services\meishida;

use app\common\repositories\meishida\MerchantApplyRepository;
use think\facade\Db;
use think\facade\Log;

class MerchantApplyPullService
{
    public function pull(array $options = []): array
    {
        $limit = max(1, min(200, (int)($options['limit'] ?? 50)));
        $dryRun = !empty($options['dry_run']);
        $id = (int)($options['id'] ?? 0);

        $query = Db::name('meishida_beta_apply')
            ->where('status', 2)
            ->where('intention_id', 0)
            ->where('mer_id', 0);
        if ($id > 0) {
            $query->where('id', $id);
        }
        $rows = $query->order('id asc')->limit($limit)->select()->toArray();

        $result = [
            'scanned' => count($rows),
            'created' => 0,
            'skipped' => 0,
            'failed' => 0,
            'dry_run' => $dryRun,
            'items' => [],
        ];

        foreach ($rows as $row) {
            $mapped = $this->buildPayload($row);
            if (!$mapped['ok']) {
                $result['skipped']++;
                $result['items'][] = ['id' => (int)$row['id'], 'result' => 'skip', 'reason' => $mapped['reason']];
                continue;
            }
            if ($dryRun) {
                $result['items'][] = ['id' => (int)$row['id'], 'result' => 'dry', 'payload' => $mapped['payload']];
                continue;
            }
            try {
                $created = app()->make(MerchantApplyRepository::class)->create((int)$row['uid'], $mapped['payload']);
                Db::name('meishida_beta_apply')
                    ->where('id', $row['id'])
                    ->where('intention_id', 0)
                    ->update(['intention_id' => $created['mer_intention_id']]);
                $result['created']++;
                $result['items'][] = [
                    'id' => (int)$row['id'],
                    'result' => 'created',
                    'intention_id' => $created['mer_intention_id'],
                ];
                Log::info('MSD_MERCHANT_PULL', [
                    'beta_id' => (int)$row['id'],
                    'intention_id' => $created['mer_intention_id'],
                    'uid' => (int)$row['uid'],
                ]);
            } catch (\Throwable $e) {
                $result['failed']++;
                $result['items'][] = ['id' => (int)$row['id'], 'result' => 'fail', 'reason' => $e->getMessage()];
                Log::warning('MSD_MERCHANT_PULL_FAIL', [
                    'beta_id' => (int)$row['id'],
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }

    private function buildPayload(array $row): array
    {
        $uid = (int)($row['uid'] ?? 0);
        if ($uid <= 0) {
            return ['ok' => false, 'reason' => 'uid 为空'];
        }
        $phone = trim((string)($row['phone'] ?? ''));
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
            return ['ok' => false, 'reason' => '手机号不合法'];
        }
        $merName = mb_substr(trim((string)($row['mer_name'] ?? '')), 0, 32);
        if ($merName === '') {
            return ['ok' => false, 'reason' => '商户名称为空'];
        }
        $contactName = trim((string)($row['contact_name'] ?? ''));
        if ($contactName === '') {
            $contactName = '联系人';
        }

        $images = json_decode((string)($row['images'] ?? '[]'), true);
        if (!is_array($images)) {
            $images = [];
        }
        $images = array_values(array_filter(array_map('strval', $images)));
        if (!$images) {
            $qualifications = json_decode((string)($row['qualifications_json'] ?? '{}'), true);
            if (is_array($qualifications)) {
                foreach ($qualifications as $group) {
                    if (is_array($group)) {
                        $images = array_values(array_filter(array_map('strval', $group)));
                        if ($images) {
                            break;
                        }
                    }
                }
            }
        }
        if (!$images) {
            return ['ok' => false, 'reason' => '缺少资质图片'];
        }

        $categoryId = $this->categoryId((string)($row['category'] ?? ''));
        if ($categoryId <= 0) {
            return ['ok' => false, 'reason' => '分类无法映射'];
        }
        $typeId = $this->typeId((string)($row['mer_type'] ?? ''));
        $docs = json_decode((string)($row['qualifications_json'] ?? '{}'), true);
        if (!is_array($docs)) {
            $docs = [];
        }

        return [
            'ok' => true,
            'payload' => [
                'phone' => $phone,
                'mer_name' => $merName,
                'name' => mb_substr($contactName, 0, 30),
                'merchant_category_id' => $categoryId,
                'mer_type_id' => $typeId,
                'images' => $images,
                'subject_type' => 2,
                'apply_level' => 1,
                'license_no' => '',
                'address' => (string)($row['city'] ?? ''),
                'docs' => $docs,
                'remark' => (string)($row['remark'] ?? ''),
                'platform_category' => [],
                'mer_product_type' => [],
            ],
        ];
    }

    private function categoryId(string $name): int
    {
        $name = trim($name);
        if ($name !== '') {
            $id = (int)Db::name('merchant_category')
                ->whereLike('category_name', '%' . $name . '%')
                ->value('merchant_category_id');
            if ($id > 0) {
                return $id;
            }
        }
        return (int)Db::name('merchant_category')
            ->order('merchant_category_id asc')
            ->value('merchant_category_id');
    }

    private function typeId(string $name): int
    {
        $name = trim($name);
        if ($name !== '') {
            $id = (int)Db::name('merchant_type')
                ->whereLike('type_name', '%' . $name . '%')
                ->value('mer_type_id');
            if ($id > 0) {
                return $id;
            }
        }
        return (int)Db::name('merchant_type')->order('mer_type_id asc')->value('mer_type_id');
    }
}

