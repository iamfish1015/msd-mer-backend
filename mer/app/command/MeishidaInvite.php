<?php
// +----------------------------------------------------------------------
// | 每食达二开：G6 邀请码种子/首单奖励同步/清理（D-517）
// | php think msd:invite --sync
// | php think msd:invite --seed --staff_uid=2 --mer_id=2 [--code=ABCD1234] [--max_uses=0] [--days=30]
// | php think msd:invite --clean
// +----------------------------------------------------------------------

namespace app\command;

use app\common\repositories\meishida\MeishidaInviteRepository;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

class MeishidaInvite extends Command
{
    const CODE = 'meishida_invite_code';
    const BIND = 'meishida_invite_bind';

    protected function configure()
    {
        $this->setName('msd:invite')
            ->addOption('sync', null, Option::VALUE_NONE, '同步首单奖励（cron 用，幂等）')
            ->addOption('seed', null, Option::VALUE_NONE, '创建测试邀请码')
            ->addOption('staff_uid', null, Option::VALUE_REQUIRED, '邀请人 uid')
            ->addOption('mer_id', null, Option::VALUE_REQUIRED, '商家 ID')
            ->addOption('code', null, Option::VALUE_REQUIRED, '指定邀请码')
            ->addOption('max_uses', null, Option::VALUE_REQUIRED, '可用次数，0=不限')
            ->addOption('days', null, Option::VALUE_REQUIRED, '有效天数')
            ->addOption('clean', null, Option::VALUE_NONE, '删除邀请码/绑定并解除测试绑定（仅 test）')
            ->setDescription('每食达 G6 邀请码与首单奖励');
    }

    protected function execute(Input $input, Output $output)
    {
        if ($input->getOption('seed')) return $this->seed($input, $output);
        if ($input->getOption('clean')) return $this->clean($output);
        return $this->sync($output);
    }

    private function sync(Output $output): int
    {
        $ret = app()->make(MeishidaInviteRepository::class)->syncFirstOrderRewards();
        $output->writeln(json_encode($ret, JSON_UNESCAPED_UNICODE));
        return 0;
    }

    private function seed(Input $input, Output $output): int
    {
        $staffUid = (int)$input->getOption('staff_uid');
        $merId = (int)$input->getOption('mer_id');
        $days = max(1, (int)($input->getOption('days') ?: 30));
        $data = [
            'code' => (string)($input->getOption('code') ?: ''),
            'max_uses' => (int)($input->getOption('max_uses') ?: 0),
            'start_time' => date('Y-m-d H:i:s'),
            'end_time' => date('Y-m-d H:i:s', strtotime('+' . $days . ' day')),
        ];
        $ret = app()->make(MeishidaInviteRepository::class)->createCode($staffUid, $merId, $data, 'admin');
        $output->writeln(json_encode($ret, JSON_UNESCAPED_UNICODE));
        return 0;
    }

    private function clean(Output $output): int
    {
        $binds = Db::name(self::BIND)->select()->toArray();
        Db::transaction(function () use ($binds) {
            foreach ($binds as $bind) {
                $uid = (int)$bind['uid'];
                $staffUid = (int)$bind['staff_uid'];
                $user = Db::name('user')->where('uid', $uid)->find();
                if ($user && (int)$user['spread_uid'] === $staffUid) {
                    Db::name('user')->where('uid', $uid)->update([
                        'spread_uid' => 0,
                        'spread_time' => null,
                        'spread_count' => max(0, (int)$user['spread_count'] - 1),
                    ]);
                }
                $orderId = (int)$bind['first_order_id'];
                if ($orderId > 0) {
                    Db::name('user_bill')->where('link_id', $orderId)->where('category', 'integral')
                        ->whereIn('mark', ['被邀请人首单奖励', '受邀首单奖励'])->delete();
                }
            }
            Db::name(self::BIND)->delete();
            Db::name(self::CODE)->delete();
        });
        $output->writeln(json_encode(['ok' => true, 'binds' => count($binds)], JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
