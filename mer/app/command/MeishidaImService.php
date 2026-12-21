<?php
// +----------------------------------------------------------------------
// | 每食达：商家客服账号开通命令（D-479 / E5）
// | 用法：
// |   php think msd:im-service --all
// |   php think msd:im-service --mer-id=2
// | 说明：为每个商户补建 eb_store_service 客服账号（幂等）；uid 绑定商家管理员，
// |       支持 kefu 扫码登录；不输出密码。回滚：
// |       DELETE FROM eb_store_service WHERE account LIKE 'msd_mer_%';
// +----------------------------------------------------------------------

namespace app\command;

use app\common\services\meishida\ImMessageService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;

class MeishidaImService extends Command
{
    protected function configure()
    {
        $this->setName('msd:im-service')
            ->addOption('mer-id', null, Option::VALUE_REQUIRED, '商户ID', 0)
            ->addOption('all', null, Option::VALUE_NONE, '为全部商户开通客服账号')
            ->addOption('operator', null, Option::VALUE_REQUIRED, '操作人标识', 'cli')
            ->setDescription('每食达：开通商家客服账号（D-479 E5）');
    }

    protected function execute(Input $input, Output $output)
    {
        $svc = app()->make(ImMessageService::class);

        if ($input->getOption('all')) {
            $merIds = Db::name('merchant')->where('is_del', 0)->order('mer_id ASC')->column('mer_id');
            $created = 0;
            foreach ($merIds as $merId) {
                $res = $svc->ensureService((int)$merId);
                if ($res['created']) $created++;
                $output->writeln('  mer_id=' . $res['mer_id']
                    . ' ' . ($res['created'] ? 'created' : 'skip:' . ($res['reason'] ?? ''))
                    . (isset($res['service_id']) ? ' service_id=' . $res['service_id'] : ''));
            }
            $output->writeln('service total=' . count($merIds) . ' created=' . $created);
            return 0;
        }

        $merId = (int)$input->getOption('mer-id');
        if ($merId <= 0) {
            $output->writeln('usage: --all | --mer-id=商户ID');
            return 1;
        }
        $res = $svc->ensureService($merId);
        $output->writeln(json_encode($res, JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
