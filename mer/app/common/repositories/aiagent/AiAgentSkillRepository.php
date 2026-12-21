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


namespace app\common\repositories\aiagent;


use app\common\dao\aiagent\AiSkillDao;
use app\common\repositories\BaseRepository;
use Throwable;

/**
 * 商户 AI Skill 管理
 *
 * Class AiAgentSkillRepository
 * @package app\common\repositories\aiagent
 */
class AiAgentSkillRepository extends BaseRepository
{

    public function __construct(AiSkillDao $dao)
    {
        $this->dao = $dao;
    }

    /**
     * Skill 列表。
     */
    public function list(int $merId): array
    {
        return $this->dao->listMer($merId);
    }

    /**
     * 保存 Skill（oldKey 非空时为编辑；标识创建后不可修改）。
     * @throws Throwable
     */
    public function save(int $merId, array $data, string $oldKey = ''): void
    {
        $key = trim((string)($data['key'] ?? ''));
        $name = trim((string)($data['name'] ?? ''));
        if ($key === '' || strlen($key) > 64 || !preg_match('/^[a-z][a-z0-9_-]*$/', $key) || !preg_match('/[^\s\x{FEFF}]/u', $name) || mb_strlen($name) > 100) throw new \RuntimeException('Skill 标识或名称无效');
        $content = (string)($data['content'] ?? '');
        if (!preg_match('/[^\s\x{FEFF}]/u', $content)) throw new \RuntimeException('请输入 Markdown 正文');
        $fields = ['name' => $name, 'description' => mb_substr(trim((string)($data['description'] ?? '')), 0, 300), 'content' => $content, 'status' => (int)($data['status'] ?? 1) === 1 ? 1 : 0];
        if ($oldKey !== '') {
            if (!$this->dao->findKey($merId, $oldKey)) throw new \RuntimeException('Skill 不存在');
            if ($key !== $oldKey) throw new \RuntimeException('Skill 标识创建后不能修改');
            $this->dao->updateByKey($merId, $oldKey, $fields + ['update_time' => time()]);
            return;
        }
        if ($this->dao->findKey($merId, $key)) throw new \RuntimeException('Skill 标识已存在');
        $now = time();
        $this->dao->insertData(['mer_id' => $merId, 'key' => $key] + $fields + ['is_del' => 0, 'create_time' => $now, 'update_time' => $now]);
    }

    /**
     * 删除 Skill（软删除并停用）。
     */
    public function delete(int $merId, string $key): void
    {
        $affected = $this->dao->updateByKey($merId, $key, ['is_del' => 1, 'status' => 0, 'update_time' => time()]);
        if (!$affected) throw new \RuntimeException('Skill 不存在');
    }

    /**
     * 启停 Skill。
     */
    public function status(int $merId, string $key, int $status): void
    {
        $affected = $this->dao->updateByKey($merId, $key, ['status' => $status === 1 ? 1 : 0, 'update_time' => time()]);
        if (!$affected) throw new \RuntimeException('Skill 不存在');
    }
}
