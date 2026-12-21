<?php
// +----------------------------------------------------------------------
// | 每食达二开：通知事件字典读取 + 开关读取（P0 · 1.0.267）
// | 表：eb_meishida_notify_event（事件字典）、eb_system_config_value（开关）
// | 说明：P0 不做缓存（每次按主键读 1 行，保证 SQL 改配置立即生效；P1 可加缓存+刷新）
// +----------------------------------------------------------------------

namespace app\common\services\meishida\notice;

use think\facade\Db;

class NoticeEventRepository
{
    const TABLE = 'meishida_notify_event';
    const CONFIG_TABLE = 'system_config_value';

    /** 开关 key */
    const SWITCH_MAIN = 'msd_notify_v2_enabled';
    const SWITCH_SUBSCRIBE_SEND = 'msd_notify_v2_subscribe_send';
    const SWITCH_SMS_ENABLED = 'msd_notify_v2_sms_enabled';
    const SWITCH_PLATFORM_TODO = 'msd_notify_v2_platform_todo_send';
    const SWITCH_POPUP_ENABLED = 'msd_notify_v2_popup_enabled';
    /** 1.0.269：Step1 观察期（subscribe_send=0）是否提前掐旧订阅链；默认 0=不掐（旧链继续真发，无双发） */
    const SWITCH_TAKEOVER_EARLY = 'msd_notify_v2_takeover_early';
    /** 1.0.269：订阅消息频控（同收件人+同模板 key）；0=关闭；config_key 列 varchar(32)，故用短名 */
    const SWITCH_SUB_THROTTLE_WINDOW = 'msd_notify_v2_sub_throttle_sec';
    const SWITCH_SUB_THROTTLE_MAX = 'msd_notify_v2_sub_throttle_max';

    /** 读取单条事件（不存在/表未建返回 null） */
    public function get(string $eventKey): ?array
    {
        $key = trim($eventKey);
        if ($key === '' || strlen($key) > 64) return null;
        try {
            $row = Db::name(self::TABLE)->where('event_key', $key)->find();
        } catch (\Throwable $e) {
            return null;
        }
        return $row ? $this->normalize($row) : null;
    }

    /** 全部事件（verify / 测试 / P1 配置页用） */
    public function all(): array
    {
        try {
            $rows = Db::name(self::TABLE)->order('domain asc, event_key asc')->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
        return array_map([$this, 'normalize'], $rows);
    }

    public function normalize(array $row): array
    {
        $row['event_key'] = (string)($row['event_key'] ?? '');
        $row['priority'] = (int)($row['priority'] ?? 1);
        $row['enabled'] = (int)($row['enabled'] ?? 0);
        $row['version'] = (int)($row['version'] ?? 1);

        $channels = json_decode((string)($row['channels'] ?? ''), true);
        if (!is_array($channels)) $channels = [];
        $row['channels_arr'] = [
            'inapp' => (int)($channels['inapp'] ?? 1),
            'subscribe' => (int)($channels['subscribe'] ?? 0),
            'sms' => (int)($channels['sms'] ?? 0),
            'platform' => (int)($channels['platform'] ?? 0),
            'popup' => (int)($channels['popup'] ?? 0),
        ];

        $receivers = json_decode((string)($row['receivers'] ?? ''), true);
        $row['receivers_arr'] = is_array($receivers) ? $receivers : [];

        $row['allowed_vars_arr'] = array_values(array_filter(array_map('trim', explode(',', (string)($row['allowed_vars'] ?? '')))));

        $throttle = json_decode((string)($row['throttle_json'] ?? ''), true);
        $row['throttle_arr'] = is_array($throttle) ? $throttle : [];
        return $row;
    }

    /** 读取全局开关（eb_system_config_value，mer_id=0） */
    public function config(string $key, string $default = '0'): string
    {
        try {
            $v = Db::name(self::CONFIG_TABLE)->where('config_key', $key)->where('mer_id', 0)->value('value');
            return $v === null ? $default : (string)$v;
        } catch (\Throwable $e) {
            return $default;
        }
    }

    public function flag(string $key, bool $default = false): bool
    {
        return $this->config($key, $default ? '1' : '0') === '1';
    }

    public function mainEnabled(): bool
    {
        return $this->flag(self::SWITCH_MAIN, false);
    }
}
