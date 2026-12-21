<?php
// +----------------------------------------------------------------------
// | 每食达二开：G7 开屏/弹窗/专题种子与清理（D-522）
// | php think msd:promo --seed
// | php think msd:promo --clean
// +----------------------------------------------------------------------

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

class MeishidaPromo extends Command
{
    const POPUP = 'meishida_promo_popup';
    const TOPIC = 'meishida_promo_topic';

    protected function configure()
    {
        $this->setName('msd:promo')
            ->addOption('seed', null, \think\console\input\Option::VALUE_NONE, '创建开屏/弹窗/3 套专题测试配置')
            ->addOption('clean', null, \think\console\input\Option::VALUE_NONE, '清空开屏/弹窗/专题配置（仅 test）')
            ->setDescription('每食达 G7 开屏/弹窗/专题配置');
    }

    protected function execute(Input $input, Output $output)
    {
        if ($input->getOption('clean')) {
            Db::name(self::POPUP)->delete();
            Db::name(self::TOPIC)->delete();
            $output->writeln(json_encode(['ok' => true, 'cleaned' => true], JSON_UNESCAPED_UNICODE));
            return 0;
        }
        return $this->seed($output);
    }

    private function seed(Output $output): int
    {
        $site = rtrim((string)Db::name('system_config_value')->where('config_key', 'site_url')->value('value'), '/');
        $banner = ($site ?: 'https://test.mer.simadongpin.com') . '/uploads/meishida/304.jpg';
        $now = date('Y-m-d H:i:s');
        $start = $now;
        $end = date('Y-m-d H:i:s', strtotime('+30 day'));

        $topics = [
            ['title' => '囤货季 · 冻品直供', 'subtitle' => '整件起批，源头工厂直发', 'theme' => 'stock', 'product_ids' => '1,2,3,52', 'sort' => 30],
            ['title' => '开学备货 · 食堂专供', 'subtitle' => '鱼柳/鱿鱼/巴沙鱼，一箱起送', 'theme' => 'school', 'product_ids' => '2,3,52,1', 'sort' => 20],
            ['title' => '春节备货 · 提前锁货', 'subtitle' => '旺季前锁价，按件备货', 'theme' => 'spring', 'product_ids' => '1,52,2,3', 'sort' => 10],
        ];
        $topicIds = [];
        foreach ($topics as $row) {
            $exists = Db::name(self::TOPIC)->where('theme', $row['theme'])->where('title', $row['title'])->find();
            $data = $row + [
                'banner' => $banner,
                'start_time' => $start,
                'end_time' => $end,
                'status' => 1,
                'update_time' => $now,
            ];
            if ($exists) {
                Db::name(self::TOPIC)->where('topic_id', (int)$exists['topic_id'])->update($data);
                $topicIds[] = (int)$exists['topic_id'];
            } else {
                $data['create_time'] = $now;
                $topicIds[] = (int)Db::name(self::TOPIC)->insertGetId($data);
            }
        }
        $topicLink = (string)($topicIds[0] ?? 0);

        $popups = [
            [
                'type' => 'splash', 'title' => '囤货季 · 冻品直供', 'image' => $banner,
                'link_type' => 'topic', 'link_value' => $topicLink, 'audience' => 'all', 'min_level' => 0,
                'start_time' => $start, 'end_time' => $end, 'frequency' => 'once_day', 'priority' => 100,
            ],
            [
                'type' => 'popup', 'title' => '先领券，再下单', 'image' => $banner,
                'link_type' => 'page', 'link_value' => '/pages/meishida-cate/coupon', 'audience' => 'all', 'min_level' => 0,
                'start_time' => $start, 'end_time' => $end, 'frequency' => 'once_day', 'priority' => 90,
            ],
        ];
        foreach ($popups as $row) {
            $exists = Db::name(self::POPUP)->where('type', $row['type'])->where('title', $row['title'])->find();
            $data = $row + ['status' => 1, 'update_time' => $now];
            if ($exists) {
                Db::name(self::POPUP)->where('promo_id', (int)$exists['promo_id'])->update($data);
            } else {
                $data['create_time'] = $now;
                Db::name(self::POPUP)->insert($data);
            }
        }

        $output->writeln(json_encode([
            'ok' => true,
            'topics' => $topicIds,
            'splash' => 1,
            'popup' => 1,
            'banner' => $banner,
        ], JSON_UNESCAPED_UNICODE));
        return 0;
    }
}
