<?php
// +----------------------------------------------------------------------
// | 每食达二开：订阅消息配置与日志（D-472）
// | 配置表驱动：template_id 由运营后台/运维填表，status 默认 0 停用；
// | 发送结果全部落 notify_log，便于停用态与模板缺失态核验。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class NotifyConfigRepository
{
    const TABLE = 'meishida_notify_config';
    const LOG_TABLE = 'meishida_notify_log';

    /** 按 notify_key 取配置（含字段映射解析），不存在返回 null */
    public function getByKey(string $key): ?array
    {
        $key = trim($key);
        if ($key === '') return null;
        $row = Db::name(self::TABLE)->where('notify_key', $key)->find();
        if (!$row) return null;
        $row['id'] = (int)$row['id'];
        $row['status'] = (int)$row['status'];
        $row['fields_json'] = json_decode((string)$row['fields_json'], true) ?: [];
        return $row;
    }

    /** 启用中的配置（template_id 由服务层再校验） */
    public function enabledList(): array
    {
        $rows = Db::name(self::TABLE)->where('status', 1)->order('id ASC')
            ->field('notify_key,template_id,page,remark')->select()->toArray();
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'key' => (string)$row['notify_key'],
                'template_id' => (string)$row['template_id'],
                'page' => (string)$row['page'],
                'remark' => (string)$row['remark'],
            ];
        }
        return $out;
    }

    /** 记录一次发送结果，失败不影响主流程（调用方保证异常不外抛） */
    public function log(array $row): void
    {
        Db::name(self::LOG_TABLE)->insert([
            'notify_key' => mb_substr((string)($row['notify_key'] ?? ''), 0, 64),
            'uid' => (int)($row['uid'] ?? 0),
            'openid' => mb_substr((string)($row['openid'] ?? ''), 0, 64),
            'biz_id' => mb_substr((string)($row['biz_id'] ?? ''), 0, 64),
            'payload_json' => (string)($row['payload_json'] ?? ''),
            'result' => mb_substr((string)($row['result'] ?? ''), 0, 32),
            'remark' => mb_substr((string)($row['remark'] ?? ''), 0, 255),
            'create_time' => time(),
        ]);
    }
}
