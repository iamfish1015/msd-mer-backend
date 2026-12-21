<?php

// +----------------------------------------------------------------------
// | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
// +----------------------------------------------------------------------
// | Copyright (c) 2016-2026 https://www.crmeb.com All rights reserved.
// +----------------------------------------------------------------------
// | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
// +----------------------------------------------------------------------
// | Author: CRMEB Team <admin@crmeb.com>
// +----------------------------------------------------------------------

namespace app\common\dao\aiagent;


use app\common\dao\BaseDao;
use app\common\model\aiagent\AiAgentMessage;

/**
 * Class AiAgentMessageDao
 * @package app\common\dao\aiagent
 */
class AiAgentMessageDao extends BaseDao
{

    /**
     * @return string
     */
    protected function getModel(): string
    {
        return AiAgentMessage::class;
    }

    /**
     * 插入消息。
     */
    public function insertData(array $data): int
    {
        return (int)AiAgentMessage::getDB()->insertGetId($data);
    }

    /**
     * 会话全部消息（时间正序）。
     */
    public function listAll(int $conversationId): array
    {
        return AiAgentMessage::getDB()->where('conversation_id', $conversationId)->order('id asc')->select()->toArray();
    }

    /**
     * 最近已完成的历史消息（倒序取最新 N 条）。
     */
    public function completedHistory(int $conversationId, int $limit): array
    {
        return AiAgentMessage::getDB()->where('conversation_id', $conversationId)
            ->whereIn('role', ['user', 'assistant'])->where('status', 'completed')
            ->order('id desc')->limit($limit)->select()->toArray();
    }

    /**
     * 会话内最后一条用户消息 ID。
     */
    public function maxUserId(int $conversationId): int
    {
        $max = AiAgentMessage::getDB()->where('conversation_id', $conversationId)->where('role', 'user')->max('id');
        return (int)($max ?: 0);
    }

    /**
     * 回复完成：写回内容与模型信息。
     */
    public function complete(int $id, string $content, string $model, string $reasoning): void
    {
        AiAgentMessage::getDB()->where('id', $id)->update([
            'status' => 'completed', 'content' => $content,
            'tool_payload' => json_encode(['model' => $model, 'reasoning' => $reasoning], JSON_UNESCAPED_UNICODE),
            'update_time' => time(),
        ]);
    }

    /**
     * 回复失败：落库固定失败文案。
     */
    public function markFailed(int $id): void
    {
        AiAgentMessage::getDB()->where('id', $id)->update([
            'status' => 'failed', 'content' => 'AI 生成失败，请检查模型配置后重试。', 'update_time' => time(),
        ]);
    }

    /**
     * 保存回复扩展负载（评价等）。
     */
    public function savePayload(int $id, array $payload): void
    {
        AiAgentMessage::getDB()->where('id', $id)->update([
            'tool_payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'update_time' => time(),
        ]);
    }

    /**
     * 删除会话全部消息。
     */
    public function deleteByConversation(int $conversationId): void
    {
        AiAgentMessage::getDB()->where('conversation_id', $conversationId)->delete();
    }

    /**
     * 按主键查找消息。
     */
    public function findById(int $id): ?array
    {
        $row = AiAgentMessage::getDB()->where('id', $id)->find();
        return $row ? (is_array($row) ? $row : $row->toArray()) : null;
    }

}
