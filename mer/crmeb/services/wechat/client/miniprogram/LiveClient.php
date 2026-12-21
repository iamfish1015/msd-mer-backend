<?php
/**
 *  +----------------------------------------------------------------------
 *  | CRMEB [ CRMEB赋能开发者，助力企业发展 ]
 *  +----------------------------------------------------------------------
 *  | Copyright (c) 2016~2022 https://www.crmeb.com All rights reserved.
 *  +----------------------------------------------------------------------
 *  | Licensed CRMEB并不是自由软件，未经许可不能去掉CRMEB相关版权
 *  +----------------------------------------------------------------------
 *  | Author: CRMEB Team <admin@crmeb.com>
 *  +----------------------------------------------------------------------
 */

namespace crmeb\services\wechat\client\miniprogram;

use crmeb\services\QiniiMiniProgramService;
use Qinii\WechatMiniProgram\Live;

/**
 * 小程序直播（已切到 Qinii Live；保留历史方法签名，兼容 MiniProgram 静态封装）
 *
 * 调用方：crmeb/services/wechat/MiniProgram.php（self::instance()->live()）
 * Class LiveClient
 * @package crmeb\services\wechat\client\miniprogram
 */
class LiveClient
{
    protected array $createData = [
        'name' => '',
        'coverImg' => '',
        'startTime' => 0,
        'endTime' => 0,
        'anchorName' => '',
        'anchorWechat' => '',
        'shareImg' => '',
        'feedsImg' => '',
        'isFeedsPublic' => 1,
        'type' => 1,
        'screenType' => 0,
        'closeLike' => 0,
        'closeGoods' => 0,
        'closeComment' => 0,
        'closeReplay' => 1,
        'closeShare' => 0,
        'closeKf' => 0,
    ];

    private QiniiMiniProgramService $service;

    /**
     * @param mixed $api 兼容旧构造参数；实际请求走 Qinii
     */
    public function __construct($api = null)
    {
        $this->service = app()->make(QiniiMiniProgramService::class);
    }

    /**
     * @param callable(Live):array $callback
     */
    private function call(callable $callback): array
    {
        $response = $this->service->withTokenRetry(
            fn ($miniProgram) => $callback($miniProgram->live())
        );
        return is_array($response) ? $response : [];
    }

    public function getRooms(int $start = 0, int $limit = 10): array
    {
        return $this->call(fn (Live $live) => $live->getRooms($start, $limit));
    }

    public function getPlaybacks(int $roomId, int $start = 0, int $limit = 10): array
    {
        return $this->call(fn (Live $live) => $live->getPlaybacks($roomId, $start, $limit));
    }

    public function createRoom(array $data): array
    {
        $payload = array_merge($this->createData, $data);
        return $this->call(fn (Live $live) => $live->createRoom($payload));
    }

    public function roomAddGoods(int $room_id, $ids): array
    {
        $goodsIds = array_values(array_map('intval', (array)$ids));
        return $this->call(fn (Live $live) => $live->importGoods($room_id, $goodsIds));
    }

    public function getGoodsList(int $status, int $page = 0, int $limit = 30): array
    {
        return $this->call(fn (Live $live) => $live->getApprovedGoods($status, $page * $limit, $limit));
    }

    public function getGooodsInfo(array $ids): array
    {
        $goodsIds = array_values(array_map('intval', $ids));
        return $this->call(fn (Live $live) => $live->getGoodsWarehouse($goodsIds));
    }

    public function addGoods(string $coverImgUrl, string $name, int $priceType, string $url, string $price, string $price2 = ''): array
    {
        $goodsInfo = [
            'coverImgUrl' => $coverImgUrl,
            'name' => $name,
            'priceType' => $priceType,
            'price' => $price,
            'url' => $url,
        ];
        if ($priceType != 1) {
            $goodsInfo['price2'] = $price2;
        }
        return $this->call(fn (Live $live) => $live->addGoods($goodsInfo));
    }

    public function resetauditGoods(int $goodsId, int $auditId): array
    {
        return $this->call(fn (Live $live) => $live->resetGoodsAudit($goodsId, $auditId));
    }

    public function auditGoods(int $goodsId): array
    {
        return $this->call(fn (Live $live) => $live->resubmitGoodsAudit($goodsId));
    }

    public function deleteGoods(int $goodsId): array
    {
        return $this->call(fn (Live $live) => $live->deleteGoods($goodsId));
    }

    public function updateGoods(int $goodsId, string $coverImgUrl, string $name, int $priceType, string $url, string $price, string $price2 = ''): array
    {
        $goodsInfo = [
            'goodsId' => $goodsId,
            'coverImgUrl' => $coverImgUrl,
            'name' => $name,
            'priceType' => $priceType,
            'price' => $price,
            'url' => $url,
        ];
        if ($priceType != 1) {
            $goodsInfo['price2'] = $price2;
        }
        return $this->call(fn (Live $live) => $live->updateGoods($goodsInfo));
    }

    public function getRoleList(int $role = 2, int $page = 0, int $limit = 30, string $keyword = ''): array
    {
        return $this->call(fn (Live $live) => $live->raw('GET', 'wxaapi/broadcast/role/getrolelist', [
            'query' => [
                'role' => $role,
                'offset' => $page * $limit,
                'limit' => $limit,
                'keyword' => $keyword,
            ],
        ]));
    }

    public function getPushUrl(int $roomId): array
    {
        return $this->call(fn (Live $live) => $live->getPushUrl($roomId));
    }

    public function getFollowers(string $pageBreak = '', int $limit = 2000): array
    {
        return $this->call(fn (Live $live) => $live->getFollowers($pageBreak, $limit));
    }

    public function pushMessage(int $roomId, array $userOpenids): array
    {
        return $this->call(fn (Live $live) => $live->pushMessage($roomId, $userOpenids));
    }

    public function goodsOnsale(int $roomId, int $goodsId, int $onSale): array
    {
        return $this->call(fn (Live $live) => $live->setGoodsOnSale($roomId, $goodsId, $onSale));
    }

    public function closeKf(int $roomId, int $closeKf): array
    {
        return $this->call(fn (Live $live) => $live->setCustomerService($roomId, $closeKf));
    }

    public function banComment(int $roomId, int $banComment): array
    {
        return $this->call(fn (Live $live) => $live->setComment($roomId, $banComment));
    }

    public function updateFeedPublic(int $roomId, int $isFeedsPublic): array
    {
        return $this->call(fn (Live $live) => $live->setFeedsPublic($roomId, $isFeedsPublic));
    }

    public function addAssistant(int $roomId, array $users): array
    {
        return $this->call(fn (Live $live) => $live->addAssistants($roomId, $users));
    }

    public function removeAssistant(int $roomId, string $username): array
    {
        return $this->call(fn (Live $live) => $live->removeAssistant($roomId, $username));
    }

    public function getGoodsWarehouse(array $goodsIds): array
    {
        $ids = array_values(array_map('intval', $goodsIds));
        return $this->call(fn (Live $live) => $live->getGoodsWarehouse($ids));
    }

    public function getApproved(array $params): array
    {
        $status = (int)($params['status'] ?? 2);
        $offset = (int)($params['offset'] ?? 0);
        $limit = (int)($params['limit'] ?? 30);
        return $this->call(fn (Live $live) => $live->getApprovedGoods($status, $offset, $limit));
    }
}
