<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GET /v6/api/fulfill/board（平台履约看板，只读）
// +----------------------------------------------------------------------
// | 权限码：fulfill.board.view（V6PlatformPermService::CATALOG 内确有此码）
// | 参数：date=YYYY-MM-DD（默认今天）｜session=morning|noon（默认全部）｜station=站区（可选）
// | 口径：复用已上线 LogisticsBoardService（归班/承诺送达/超时判定同一套，见 V6FulfillBoardService）
// | 只读：不写任何表；无缓存写入。cache_seconds 恒 0（与已上线看板一致，P0 实时计算）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

use app\common\services\v6\V6FulfillBoardService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Fulfill extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function board()
    {
        $params = [
            'date' => trim((string)$this->request->param('date', '')),
            'session' => trim((string)$this->request->param('session', '')),
            'station' => trim((string)$this->request->param('station', '')),
            'mer_id' => (int)$this->request->param('mer_id', 0),
        ];

        /** @var V6FulfillBoardService $svc */
        $svc = app()->make(V6FulfillBoardService::class);
        $res = $svc->board($params);

        if (isset($res['error'])) {
            $err = $res['error'];
            return V6Support::err(400, 'PARAM_INVALID', (string)($err['msg'] ?? '参数错误'), [
                'field' => (string)($err['field'] ?? ''),
            ]);
        }

        return V6Support::ok($res['data'], (array)($res['degraded'] ?? []), [
            'took_ms' => $res['took_ms'] ?? null,
        ]);
    }
}
