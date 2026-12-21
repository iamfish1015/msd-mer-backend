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

// 应用公共文件

use app\common\repositories\system\config\ConfigValueRepository;
use app\common\repositories\system\groupData\GroupDataRepository;
use app\common\repositories\system\StorageRepository;
use app\Request;
use crmeb\services\UploadService;
use Swoole\Lock;
use think\db\BaseQuery;
use think\facade\Db;
use think\facade\Log;

if (!function_exists('go')) {
    function go(): bool
    {
        return \Swoole\Coroutine::create(...func_get_args());
    }
}

if (!function_exists('isDebug')) {
    function isDebug(): bool
    {
        return !!env('APP_DEBUG');
    }
}

if (!function_exists('formToData')) {
    function formToData($form): array
    {
        $rule = $form->formRule();
        $action = $form->getAction();
        $method = $form->getMethod();
        $title = $form->getTitle();
        $config = (object)$form->formConfig();
        $admin = config('admin.api_admin_prefix');
        $merchant = config('admin.api_merchant_prefix');
        $api = $action;
        if (strpos($api, '/' . $admin) === 0) {
            $api = substr($api, strlen($admin) + 1);
        } else if (strpos($api, '/' . $merchant) === 0) {
            $api = substr($api, strlen($merchant) + 1);
        }
        $api = str_replace('.html', '', $api);
        return compact('rule', 'action', 'method', 'title', 'config', 'api');
    }
}

if (!function_exists('getDistance')) {

    function getDistance($lat1, $lng1, $lat2, $lng2)
    {
        //将角度转为狐度
        $radLat1 = deg2rad($lat1); //deg2rad()函数将角度转换为弧度
        $radLat2 = deg2rad($lat2);
        $radLng1 = deg2rad($lng1);
        $radLng2 = deg2rad($lng2);
        $a = $radLat1 - $radLat2;
        $b = $radLng1 - $radLng2;
        $s = 2 * asin(sqrt(pow(sin($a / 2), 2) + cos($radLat1) * cos($radLat2) * pow(sin($b / 2), 2))) * 6371;
        return round($s, 1);
    }
}

/**
 * 无线级分类处理
 *
 * @param array $data 数据源
 * @param string $idName 主键
 * @param string $fieldName 父级字段
 * @param string $childrenKey 子级字段名
 * @return array
 * @author 张先生
 * @date 2020-03-27
 */
if (!function_exists('formatCategory')) {
    function formatCategory(array $data, string $idName = "id", string $fieldName = 'pid', $childrenKey = 'children')
    {
        $items = [];
        foreach ($data as $item) {
            $items[$item[$idName]] = $item;
        }
        $result = array();
        foreach ($items as $item) {
            if (isset($items[$item[$fieldName]])) {
                $items[$item[$fieldName]][$childrenKey][] = &$items[$item[$idName]];
            } else if ($item[$fieldName] == 0) {
                $result[] = &$items[$item[$idName]];
            } else {
                $result[] = &$items[$item[$idName]];
            }
        }
        return $result;
    }
}

if (!function_exists('formatTreeList')) {
    function formatTreeList(&$options, $name, $pidName = 'pid', $pid = 0, $level = 0, &$data = []): array
    {
        $_options = $options;
        foreach ($_options as $k => $option) {
            if ($option[$pidName] == $pid) {
                $data[] = ['value' => $k, 'label' => str_repeat('|---', $level + 1) . $option[$name]];
                unset($options[$k]);
                formatTreeList($options, $name, $pidName, $k, $level + 1, $data);
            }
        }
        return $data;
    }
}

if (!function_exists('formatTree')) {
    function formatTree(&$options, $name, $pidName = 'pid', $pid = 0, $level = 0, $data = []): array
    {
        $_options = $options;
        foreach ($_options as $k => $option) {
            if ($option[$pidName] == $pid) {
                $value = ['id' => $k, 'title' => $option[$name]];
                unset($options[$k]);
                $value['children'] = formatTree($options, $name, $pidName, $k, $level + 1);
                $data[] = $value;
            }
        }
        return $data;
    }
}

if (!function_exists('formatCascaderData')) {
    function formatCascaderData(&$options, $name, $baseLevel = 0, $pidName = 'pid', $pid = 0, $level = 0, $data =
    [], $disabled = []): array
    {
        $_options = $options;
        foreach ($_options as $k => $option) {
            if ($option[$pidName] == $pid) {
                $value = ['value' => $k, 'label' => $option[$name],'disabled' => false];
                $value = array_merge($value, $option);
                if ($disabled) {
                    $value['disabled'] = in_array($k,$disabled) ? false : true;
                }
                unset($options[$k]);
                $value['children'] = formatCascaderData($options, $name, $baseLevel, $pidName, $k, $level + 1,[],$disabled);
                if (!count($value['children'])) unset($value['children']);
                $data[] = $value;
            }
        }
        return $data;
    }
}


/**
 * @function toMap 数组重新组装
 * @param array $data 数据
 * @param string $field key
 * @param string $value value default null
 * @return array
 * @author 张先生
 * @date 2020-04-01
 */
if (!function_exists('toMap')) {
    function toMap(array $data, $field = 'id', $value = '')
    {
        $result = array();

        if (empty($data)) {
            return $result;
        }

        //开始处理数据
        foreach ($data as $item) {
            $val = $item;
            if (!empty($value)) {
                $val = $item[$value];
            }
            $result[$item[$field]] = $val;
        }

        return $result;
    }
}

/**
 * @function getUniqueListByArray 从数组中获取某个字段的值，重新拼装成新的一维数组
 * @param array $data 数据
 * @param string $field key
 * @return array
 * @author 张先生
 * @date 2020-04-01
 */
if (!function_exists('getUniqueListByArray')) {
    function getUniqueListByArray(array $data, $field = 'id')
    {
        return array_unique(array_values(array_column($data, $field)));
    }
}


if (!function_exists('isPhone')) {
    function isPhone($test)
    {
        return !preg_match("/^1[3456789]{1}\d{9}$/", $test);
    }
}

if (!function_exists('getMonth')) {
    /**
     * 获取本季度 time
     * @param int|string $time
     * @param int $offset 0:当前时间，-1:上一个季度，1:下一个季度
     * @param $ceil
     * @return array
     */
    function getMonth($time = null, $offset = 0)
    {
        // 处理时间参数
        if ($time === null) {
            $timestamp = time();
        } elseif (is_numeric($time)) {
            $timestamp = (int)$time;
        } else {
            $timestamp = strtotime($time);
        }

        // 获取当前月份和年份
        $currentMonth = (int)date('n', $timestamp);
        $currentYear = (int)date('Y', $timestamp);
        // 计算当前季度 (1-4)
        $currentQuarter = (int)ceil($currentMonth / 3);

        // 应用偏移量
        $targetQuarter = $currentQuarter + $offset;
        $targetYear = $currentYear;

        // 处理跨年的情况
        if ($targetQuarter > 4) {
            $targetQuarter -= 4;
            $targetYear += 1;
        } elseif ($targetQuarter < 1) {
            $targetQuarter += 4;
            $targetYear -= 1;
        }
        // 计算季度的首月和末月
        $firstMonth = ($targetQuarter - 1) * 3 + 1;
        $lastMonth = $targetQuarter * 3;

        // 生成季度的首日和末日
        $firstDay = date('Y-m-01', mktime(0, 0, 0, $firstMonth, 1, $targetYear));
        $lastDay = date('Y-m-t', mktime(0, 0, 0, $lastMonth, 1, $targetYear));

        return [$firstDay, $lastDay];
    }
}


if (!function_exists('getModelTime')) {
    /**
     * @param BaseQuery $model
     * @param string $section
     * @param string $prefix
     * @param string $field
     * @return mixed
     * @author xaboy
     * @day 2020-04-29
     */
    function getModelTime(BaseQuery $model, string $section, $prefix = 'create_time', $field = '-',$time = '')
    {
        if (!isset($section)) return $model;
        switch ($section) {
            case 'today':
                $model->whereBetween($prefix, [date('Y-m-d H:i:s', strtotime('today')), date('Y-m-d H:i:s', strtotime('tomorrow -1second'))]);
                break;
            case 'week':
                $model->whereBetween($prefix, [date('Y-m-d H:i:s', strtotime('this week 00:00:00')), date('Y-m-d H:i:s', strtotime('next week 00:00:00 -1second'))]);
                break;
            case 'month':
                $model->whereBetween($prefix, [date('Y-m-d H:i:s', strtotime('first Day of this month 00:00:00')), date('Y-m-d H:i:s', strtotime('first Day of next month 00:00:00 -1second'))]);
                break;
            case 'year':
                $model->whereBetween($prefix, [date('Y-m-d H:i:s', strtotime('this year 1/1')), date('Y-m-d H:i:s', strtotime('next year 1/1 -1second'))]);
                break;
            case 'yesterday':
                $model->whereBetween($prefix, [date('Y-m-d H:i:s', strtotime('yesterday')), date('Y-m-d H:i:s', strtotime('today -1second'))]);
                break;
            case 'quarter':
                list($startTime, $endTime) = getMonth();
                $model = $model->where($prefix, '>', $startTime);
                $model = $model->where($prefix, '<', $endTime);
                break;
            case 'lately7':
                $model = $model->where($prefix, 'between', [date('Y-m-d H:i:s', strtotime("-7 day")), date('Y-m-d H:i:s')]);
                break;
            case 'lately30':
                $model = $model->where($prefix, 'between', [date('Y-m-d H:i:s', strtotime("-30 day")), date('Y-m-d H:i:s')]);
                break;
            default:

                if (strstr($section, $field) !== false) {
                    list($startTime, $endTime) = explode($field, $section);

                    if (strlen($startTime) == 4) {
                        $model->whereBetweenTime($prefix, date('Y-m-d H:i:s', strtotime($section)), date('Y-m-d H:i:s', strtotime($section . ' +1day -1second')));
                    } else {
                        if ($startTime == $endTime) {
                            $model = $model->whereBetweenTime($prefix, date('Y-m-d 0:0:0', strtotime($startTime)), date('Y-m-d 23:59:59', strtotime($endTime)));
                        } else if(strpos($startTime, ':')) {
                            $model = $model->whereBetweenTime($prefix, $startTime, $endTime);
                        } else {
                            $model = $model->whereBetweenTime($prefix, date('Y-m-d H:i:s', strtotime($startTime)), date('Y-m-d H:i:s', strtotime($endTime . ' +1day -1second')));
                        }
                    }
                }
                break;
        }
        return $model;
    }
}


/**
 * 通过传入时间，获取到对应的环比时间
 * @param $section
 * @return void
 * @author Qinii
 */
if (!function_exists('momTime')) {
    function momTime(BaseQuery $model, string $section, $prefix = 'create_time', $field = '-')
    {
        switch ($section) {
            case 'today':
                $model->whereDay($prefix, 'yesterday');
                break;
            case 'week':
                $model->whereWeek($prefix, 'last week');
                break;
            case 'month':
                $model->whereMonth($prefix, 'last month');
                break;
            case 'year':
                $model->whereYear($prefix, 'last year');
                break;
            case 'yesterday':
                $yesterday = date('Y-m-d', strtotime('-2 day'));
                $model->whereDay($prefix, $yesterday);
                break;
            case 'quarter':
                //获取上季度开始时间
                list($startTime, $endTime) = getMonth($section, -1);
                $model = $model->whereBetweenTime($prefix, $startTime , $endTime);
                break;
            case 'lately7':
                $model = $model->whereBetweenTime($prefix, date('Y-m-d H:i:s', strtotime("-14 day")), date('Y-m-d H:i:s',
                    strtotime("-7 day")));
                break;
            case 'lately30':
                $model = $model->whereBetweenTime($prefix,date('Y-m-d H:i:s', strtotime("-60 day")), date('Y-m-d H:i:s',
                    strtotime("-30 day")));
                break;
            default:
                // 单日 → 上周同期
                //1周内 → 上月同期
                //1月内 → 上季度同期
                //超过1月 → 去年同期
                if (strstr($section, $field) !== false) {
                    list($startTime, $endTime) = explode($field, $section);
                    // 计算时间跨度（天数）
                    $daysDiff = (strtotime($endTime) - strtotime($startTime)) / 86400 + 1;
                    // 根据时间跨度选择环比周期
                    if ($daysDiff == 1) {
                        // 单日：按周环比（上周同一天）
                        $interval = '-1 week';
                    } else if ($daysDiff <= 7) {
                        // 1周内：按月环比（上月同期）
                        $interval = '-1 month';
                    } else if ($daysDiff <= 30) {
                        // 1月内：按季度环比（上季度同期）
                        $interval = '-3 month';
                    } else {
                        // 超过1月：按年环比（去年同期）
                        $interval = '-1 year';
                    }
                    $compareStart = date('Y-m-d H:i:s', strtotime($startTime . $interval));
                    $compareEnd = date('Y-m-d H:i:s', strtotime($endTime . $interval));

                    $model->whereBetweenTime($prefix, $compareStart, $compareEnd);
                }
                break;
        }
    }
}


if (!function_exists('hasMany')) {
    function hasMany($collection, $field, $model, $searchKey, $insertKey, $where = [] ,$select = '*')
    {
        $ids = [];
        $link = [];

        if (!$collection) return [];
        $collection = $collection->toArray();
        foreach ($collection as $k => $item) {
            if (is_array($item[$field])) {
                $link[$k] = array_unique($item[$field]);
                $ids = array_merge($item[$field], $ids);
            } else {
                $link[$k] = array_unique(explode(',', $item[$field]));
            }
            $ids = array_merge($link[$k], $ids);
            if (isset($collection[$k][$insertKey])) unset($collection[$k][$insertKey]);
        }
        $ids = array_filter(array_unique($ids));
        if (!count($ids)) {
            return $collection;
        }
        $many = $model::whereIn($searchKey, array_unique($ids))->where($where)->field($select)->select();

        if (!$many) return $collection;
        $many = $many->toArray();
        foreach ($link as $k => $val) {
            foreach ($many as $item) {
                if (in_array($item[$searchKey], $val)) {

                    if (!isset($collection[$k][$insertKey])) $collection[$k][$insertKey] = [];

                    $collection[$k][$insertKey][] = $item;
                }
            }
        }

        return $collection;
    }
}

if (!function_exists('activeProductSku')) {
    //格式活动商品SKU
    function activeProductSku($activeData, $type = null)
    {
        $make = app()->make(\app\common\repositories\store\product\ProductRepository::class);
        $price = 0;
        $data = [];
        foreach($activeData as $key => $value) {
            $maxPrice = 0;
            $must_price = 0;
            $attrValue = [];
            if(is_null($value['product'])) continue;
            $productSku = $value['productSku'];
            $productAttr = $value['product']['attr'];
            $productAttrValue = $value['product']['attrValue'];
            unset($value['productSku'], $value['product']['attrValue'], $value['product']['attr']);
            foreach ($productAttrValue as $attr_value) {
                if (!empty($productSku)){
                    foreach ($productSku as $sk => $sv) {
                        if ( $sv['unique'] == $attr_value['unique']) {
                            if ($type == 'discounts') {
                                unset($attr_value['ot_price'], $attr_value['price']);
                                $attr_value['ot_price'] = $sv['price'];
                                $attr_value['price']    = $sv['active_price'];
                                $_price = bcsub($sv['price'], $sv['active_price'], 2);
                                if ($value['type']){
                                    $must_price = $must_price > $_price ? $must_price : $_price;
                                } else {
                                    $maxPrice = $maxPrice > $_price ? $maxPrice : $_price;
                                }
                            } else {
                                $attr_value['productSku'] = $sv;
                            }
                            $attrValue[] = $attr_value;
                        }
                    }
                }
            }
            $attr = $make->detailAttr($productAttr);
            if ($type == 'discounts') {
                $sku = $make->detailAttrValue($attrValue, null);
                $value['product']['sku'] = $sku;

            } else {
                $value['product']['attrValue'] = $attrValue;
            }
            $value['product']['attr'] = $attr;
            $price = bcadd($price, bcadd($must_price,$maxPrice,2), 2);
            if ($value['type'] == 1) {
                array_unshift($data,$value);
            }else {
                $data[] = $value;
            }
        }
        return compact('data', 'price');
    }
}


if (!function_exists('systemConfig')) {
    /**
     * 获取系统配置
     *
     * @param string|string[] $key
     * @return mixed
     * @author xaboy
     * @day 2020-05-08
     */
    function systemConfig($key)
    {
        return merchantConfig(0, $key);
    }
}

if (!function_exists('systemConfigNoCache')) {
    /**
     * 获取系统配置 不读缓存
     *
     * @param string|string[] $key
     * @return mixed
     * @author xaboy
     */
    function systemConfigNoCache($key)
    {
        return merchantConfigNoCache(0, $key);
    }
}

if (!function_exists('merchantConfigNoCache')) {
    /**
     * 获取商户配置 不读缓存
     *
     * @param int $merId
     * @param string|string[] $key
     * @return mixed
     * @author xaboy
     */
    function merchantConfigNoCache(int $merId, $key)
    {
        // D-555：配置读取直查 eb_system_config_value（加密仓储 get/more 在本环境返回空）
        $keys = is_array($key) ? array_values($key) : [$key];
        try {
            $values = \think\facade\Db::name('system_config_value')
                ->where('mer_id', $merId)
                ->whereIn('config_key', $keys)
                ->column('value', 'config_key');
        } catch (\Throwable $e) {
            $values = [];
        }
        if (is_array($key)) {
            $data = [];
            foreach ($keys as $v) {
                $data[$v] = (string)($values[$v] ?? '');
            }
            return $data;
        }
        return (string)($values[$key] ?? '');
    }
}

if (!function_exists('merchantConfig')) {
    /**
     * 获取商户配置
     *
     * @param int $merId
     * @param string|string[] $key
     * @return mixed
     * @author xaboy
     * @day 2020-05-08
     */
    function merchantConfig(int $merId, $key)
    {
        // D-555：与 merchantConfigNoCache 同源直查，避免加密仓储读空导致全站配置为空
        return merchantConfigNoCache($merId, $key);
    }
}

if (!function_exists('getDatesBetweenTwoDays')) {
    function getDatesBetweenTwoDays($startDate, $endDate, $md = 'm-d')
    {
        $dates = [];
        if (strtotime($startDate) > strtotime($endDate)) {
            //如果开始日期大于结束日期，直接return 防止下面的循环出现死循环
            return $dates;
        } elseif ($startDate == $endDate) {
            //开始日期与结束日期是同一天时
            array_push($dates, date($md, strtotime($startDate)));
            return $dates;
        } else {
            array_push($dates, date($md, strtotime($startDate)));
            $currentDate = $startDate;
            do {
                $nextDate = date('Y-m-d', strtotime($currentDate . ' +1 days'));
                array_push($dates, date($md, strtotime($currentDate . ' +1 days')));
                $currentDate = $nextDate;
            } while ($endDate != $currentDate);
            return $dates;
        }
    }
}

if (!function_exists('getStartModelTime')) {
    function getStartModelTime(string $section)
    {
        switch ($section) {
            case 'today':
            case 'yesterday':
                return date('Y-m-d', strtotime($section));
            case 'week':
                return date('Y-m-d', strtotime('this week'));
            case 'month':
                return date('Y-m-d', strtotime('first Day of this month'));
            case 'year':
                return date('Y-m-d', strtotime('this year 1/1'));
            case 'quarter':
                list($startTime, $endTime) = getMonth();
                return $startTime;
            case 'lately7':
                return date('Y-m-d', strtotime("-7 day"));
            case 'lately30':
                return date('Y-m-d', strtotime("-30 day"));
            default:
                if (strstr($section, '-') !== false) {
                    list($startTime, $endTime) = explode('-', $section);
                    return date('Y-m-d H:i:s', strtotime($startTime));
                }
                return date('Y-m-d H:i:s');
        }
    }
}



if (!function_exists('systemGroupData')) {
    /**
     * 获取总后台组合数据配置
     *
     * @param string $key
     * @param int|null $page
     * @param int|null $limit
     * @return array
     * @author xaboy
     * @day 2020/5/27
     */
    function systemGroupData(string $key, ?int $page = null, ?int $limit = 10)
    {
        $make = app()->make(GroupDataRepository::class);
        return $make->groupData($key, 0, $page, $limit);
    }
}

if (!function_exists('merchantGroupData')) {
    /**
     * 获取商户后台组合数据配置
     *
     * @param int $merId
     * @param string $key
     * @param int|null $page
     * @param int|null $limit
     * @return array
     * @author xaboy
     * @day 2020/5/27
     */
    function merchantGroupData(int $merId, string $key, ?int $page = null, ?int $limit = 10)
    {
        $make = app()->make(GroupDataRepository::class);
        return $make->groupData($key, $merId, $page, $limit);
    }
}

if (!function_exists('filter_emoji')) {

    // 过滤掉emoji表情
    function filter_emoji($str)
    {
        $str = preg_replace_callback(    //执行一个正则表达式搜索并且使用一个回调进行替换
            '/./u',
            function (array $match) {
                return strlen($match[0]) >= 4 ? '' : $match[0];
            },
            $str
        );
        return $str;
    }
}

if (!function_exists('setHttpType')) {

    /**
     *  修改 https 和 http 移动到common
     * @param string $url 域名
     * @param int $type 0 返回https 1 返回 http
     * @return string
     */
    function setHttpType($url, $type = 0)
    {
        $domainTop = substr($url, 0, 5);
        if ($type) {
            if ($domainTop == 'https') $url = 'http' . substr($url, 5, strlen($url));
        } else {
            if ($domainTop != 'https') $url = 'https:' . substr($url, 5, strlen($url));
        }
        return $url;
    }
}

if (!function_exists('remoteImage')) {

    /**
     *  获取小程序二维码是否生成
     * @param $url
     * @return array
     */
    function remoteImage($url)
    {
        $curl = curl_init();
        curl_setopt($curl, CURLOPT_URL, $url);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        $result = curl_exec($curl);
        $result = json_decode($result, true);
        if (is_array($result)) return ['status' => false, 'msg' => $result['errcode'] . '---' . $result['errmsg']];
        return ['status' => true];
    }
}

if (!function_exists('image_to_base64')) {
    /**
     * 获取图片转为base64
     * @param string $avatar
     * @return bool|string
     */
    function image_to_base64($avatar = '', $timeout = 9)
    {
        checkSuffix($avatar);
        try {
            $url = parse_url($avatar);
            if (is_file($file = public_path().$url['path'])) {
                return "data:image/jpeg;base64," . base64_encode(file_get_contents($file, 1));
            }
            $url = $url['host'];
            $header = [
                'User-Agent: Mozilla/5.0 (Windows NT 6.1; Win64; x64; rv:45.0) Gecko/20100101 Firefox/45.0',
                'Accept-Language: zh-CN,zh;q=0.8,en-US;q=0.5,en;q=0.3',
                'Accept-Encoding: gzip, deflate, br',
                'accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.9',
                'Host:' . $url
            ];
            $dir = pathinfo($url);
            $host = $dir['dirname'];
            $refer = $host . '/';
            $curl = curl_init();
            curl_setopt($curl, CURLOPT_REFERER, $refer);
            curl_setopt($curl, CURLOPT_URL, $avatar);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($curl, CURLOPT_ENCODING, 'gzip');
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $timeout);
            curl_setopt($curl, CURLOPT_HTTPHEADER, $header);
            curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, FALSE);
            $data = curl_exec($curl);
            $code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            if ($code == 200) {
                return "data:image/jpeg;base64," . base64_encode($data);
            } else {
                return false;
            }
        } catch (Exception $e) {
            return false;
        }
    }
}


if (!function_exists('put_image')) {
    /**
     * 获取图片转为base64
     * @param string $avatar
     * @return bool|string
     */
    function put_image($url, $filename = '')
    {

        if ($url == '') {
            return false;
        }
        try {
            if ($filename == '') {

                $ext = pathinfo($url);
                if ($ext['extension'] != "jpg" && $ext['extension'] != "png" && $ext['extension'] != "jpeg") {
                    return false;
                }
                $filename = time() . "." . $ext['extension'];
            }

            //文件保存路径
            ob_start();
            readfile($url);
            $img = ob_get_contents();
            ob_end_clean();
            $path = 'public/uploads/qrcode';
            $fp2 = fopen($path . '/' . $filename, 'a');
            fwrite($fp2, $img);
            fclose($fp2);
            return $path . '/' . $filename;
        } catch (Exception $e) {
            return false;
        }
    }
}

if (!function_exists('path_to_url')) {
    /**
     * 路径转url路径
     * @param $path
     * @return string
     */
    function path_to_url($path)
    {
        return trim(str_replace(DIRECTORY_SEPARATOR, '/', $path), '.');
    }
}

if (!function_exists('tidy_url')) {
    /**
     * 路径转url路径
     * @param $url
     * @param int $http
     * @param string $site
     * @return string
     */
    function tidy_url($url, $http = null, $site = null)
    {
        if (!$site) {
            $site = systemConfig('site_url');
        }
        $url = path_to_url($url);
        if (strpos($url, 'http') === false)
            $url = rtrim($site, '/') . '/' . ltrim($url, '/');

        if (is_null($http)) {
            $http = (parse_url($site)['scheme'] ?? '') == 'https' ? 0 : 1;
        }
        $url = set_http_type($url, $http);
        return $url;
    }
}


if (!function_exists('curl_file_exist')) {
    /**
     * CURL 检测远程文件是否在
     * @param $url
     * @return bool
     */
    function curl_file_exist($url)
    {
        $ch = curl_init();
        try {
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_HEADER, 1);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            $contents = curl_exec($ch);
            if (preg_match("/404/", $contents)) return false;
            if (preg_match("/403/", $contents)) return false;
            return true;
        } catch (Exception $e) {
            return false;
        }
    }
}


if (!function_exists('set_http_type')) {
    /**
     * 修改 https 和 http
     * @param string $url 域名
     * @param int $type 0 返回https 1 返回 http
     * @return string
     */
    function set_http_type($url, $type = 0)
    {
        $domainTop = substr($url, 0, 5);
        if ($type) {
            if ($domainTop == 'https') $url = 'http' . substr($url, 5, strlen($url));
        } else {
            if ($domainTop != 'https') $url = 'https:' . substr($url, 5, strlen($url));
        }
        return $url;
    }
}

if (!function_exists('setSharePoster')) {
    /**
     *  生成分享二维码图片
     * @param array $config
     * @param $path
     * @return array|bool|string
     * @throws Exception
     */
    function setSharePoster($config, $path)
    {
        $imageDefault = array(
            'left' => 0,
            'top' => 0,
            'right' => 0,
            'bottom' => 0,
            'width' => 100,
            'height' => 100,
            'opacity' => 100
        );
        $textDefault = array(
            'text' => '',
            'left' => 0,
            'top' => 0,
            'fontSize' => 32,       //字号
            'fontColor' => '255,255,255', //字体颜色
            'angle' => 0,
        );
        $background = $config['background']; //海报最底层得背景
        if (substr($background, 0, 1) === '/') {
            $background = substr($background, 1);
        }
        $backgroundInfo = getimagesize($background);
        $background = imagecreatefromstring(file_get_contents($background));
        $backgroundWidth = $backgroundInfo[0];  //背景宽度
        $backgroundHeight = $backgroundInfo[1];  //背景高度
        $imageRes = imageCreatetruecolor($backgroundWidth, $backgroundHeight);
        $color = imagecolorallocate($imageRes, 0, 0, 0);
        imagefill($imageRes, 0, 0, $color);
        imagecopyresampled($imageRes, $background, 0, 0, 0, 0, imagesx($background), imagesy($background), imagesx($background), imagesy($background));
        if (!empty($config['image'])) {
            foreach ($config['image'] as $key => $val) {
                $val = array_merge($imageDefault, $val);
                $info = getimagesize($val['url']);
                $function = 'imagecreatefrom' . image_type_to_extension($info[2], false);
                if ($val['stream']) {
                    $info = getimagesizefromstring($val['url']);
                    $function = 'imagecreatefromstring';
                }
                $res = $function($val['url']);
                $resWidth = $info[0];
                $resHeight = $info[1];
                $canvas = imagecreatetruecolor($val['width'], $val['height']);
                imagefill($canvas, 0, 0, $color);
                imagecopyresampled($canvas, $res, 0, 0, 0, 0, $val['width'], $val['height'], $resWidth, $resHeight);
                $val['left'] = $val['left'] < 0 ? $backgroundWidth - abs($val['left']) - $val['width'] : $val['left'];
                $val['top'] = $val['top'] < 0 ? $backgroundHeight - abs($val['top']) - $val['height'] : $val['top'];
                imagecopymerge($imageRes, $canvas, $val['left'], $val['top'], $val['right'], $val['bottom'], $val['width'], $val['height'], $val['opacity']); //左，上，右，下，宽度，高度，透明度
            }
        }
        if (isset($config['text']) && !empty($config['text'])) {
            foreach ($config['text'] as $key => $val) {
                $val = array_merge($textDefault, $val);
                list($R, $G, $B) = explode(',', $val['fontColor']);
                $fontColor = imagecolorallocate($imageRes, $R, $G, $B);
                $val['left'] = $val['left'] < 0 ? $backgroundWidth - abs($val['left']) : $val['left'];
                $val['top'] = $val['top'] < 0 ? $backgroundHeight - abs($val['top']) : $val['top'];
                imagettftext($imageRes, $val['fontSize'], $val['angle'], $val['left'], $val['top'], $fontColor, $val['fontPath'], $val['text']);
            }
        }
        ob_start();
        imagejpeg($imageRes);
        imagedestroy($imageRes);
        $res = ob_get_contents();
        ob_end_clean();
        $key = substr(md5(rand(0, 9999)), 0, 5) . date('YmdHis') . rand(0, 999999) . '.jpg';
        $uploadType = (int)systemConfig('upload_type') ?: 1;
        $upload = UploadService::create($uploadType);
        $res = $upload->to($path)->validate()->stream($res, $key);
        if ($res === false) {
            return $upload->getError();
        } else {
            $info = $upload->getUploadInfo();
            $info['image_type'] = $uploadType;
            return $info;
        }
    }
}

if (!function_exists('getTimes')) {
    function getTimes()
    {
        $dates = [];
        for ($i = 0; $i <= 24; $i++) {
            for ($j = 0; $j < 60; $j++) {
                $dates[] = sprintf('%02.d', $i) . ':' . sprintf('%02.d', $j);
            }
        }
        return $dates;
    }
}

if (!function_exists('monday')) {
    /**
     * 获取周一
     *
     * @param null $time
     * @return false|string
     * @author xaboy
     * @day 2020/6/22
     */
    function monday($time = null)
    {
        return date('Y-m-d', strtotime('Sunday -6 day', $time ?: time()));
    }
}

if (!function_exists('orderLock')) {
    /**
     * @param string $name
     * @return Lock
     * @author xaboy
     * @day 2020/8/25
     */
    function makeLock($name = 'default'): Lock
    {
        return $GLOBALS['_swoole_order_lock'][$name];
    }
}

if (!function_exists('get_code_version')) {
    /**
     * 获取系统类型
     * @return string
     */
    function get_code_version()
    {
        $default = '';
        try {
            $version = parse_ini_file(app()->getRootPath() . '.version');
            return $version['version'] ?? $default;
        } catch (Throwable $e) {
            return $default;
        }
    }
}

if (!function_exists('get_code_type')) {
    /**
     * 获取系统版类型
     * @param string $default
     * @return string
     */
    function get_code_type()
    {
        try {
            $version = parse_ini_file(app()->getRootPath() . '.version');
            return $version['version_type'] ?? '';
        } catch (Throwable $e) {
            return '';
        }
    }
}

if (!function_exists('get_crmeb_version_code')) {
    /**
     * 获取CRMEB系统版本号
     * @param string $default
     * @return string
     */
    function get_crmeb_version_code($default = '1.7.2')
    {
        try {
            $version = parse_ini_file(app()->getRootPath() . '.version');
            return $version['code'] ?? $default;
        } catch (Throwable $e) {
            return $default;
        }
    }
}

if (!function_exists('update_crmeb_compiled')) {
    /**
     * 获取CRMEB系统版本号
     * @param string $default
     * @return string
     */
    function update_crmeb_compiled($default = 'v1.0.0')
    {
        $compiled = [
            //'7.1' => 'compiled71',
            //'7.2' => 'compiled72',
            //'7.3' => 'compiled73',
            //'7.4' => 'compiled74',
            '8.0' => 'compiled80',
            //'8.1' => 'compiled81',
        ];

        $phpv = @phpversion();
        $phpvs = substr($phpv, 0, 3);
        $key = $compiled[$phpvs] ?? '';
        if (!$key)
            return false;
        $root = app()->getRootPath();
        $compiledPath = $root . 'install/compiled';
        $file = $root . 'install/compiled/' . $key . '.zip';
        $demoImage = $root.'public/uploads'.'images.zip';
        $extractPath = $compiledPath . '/_runtime_' . $key;
        $removeDir = function (string $dir) use (&$removeDir) {
            if (!is_dir($dir)) {
                return;
            }
            $items = scandir($dir);
            if (!$items) {
                return;
            }
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $path = $dir . DIRECTORY_SEPARATOR . $item;
                is_dir($path) ? $removeDir($path) : @unlink($path);
            }
            @rmdir($dir);
        };
        $mergeDir = function (string $from, string $to) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($from, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $item) {
                $relativePath = substr($item->getPathname(), strlen($from) + 1);
                if ($relativePath === '' || strpos($relativePath, '..' . DIRECTORY_SEPARATOR) !== false || strpos($relativePath, DIRECTORY_SEPARATOR . '..') !== false) {
                    continue;
                }
                $target = $to . $relativePath;
                if ($item->isDir()) {
                    if (!is_dir($target) && !mkdir($target, 0777, true) && !is_dir($target)) {
                        return false;
                    }
                    continue;
                }
                $targetDir = dirname($target);
                if (!is_dir($targetDir) && !mkdir($targetDir, 0777, true) && !is_dir($targetDir)) {
                    return false;
                }
                if (is_file($target)) {
                    @unlink($target);
                }
                if (!@rename($item->getPathname(), $target)) {
                    if (!@copy($item->getPathname(), $target)) {
                        return false;
                    }
                    @unlink($item->getPathname());
                }
            }
            return true;
        };
        try {
            if (is_file($file)) {
                $removeDir($extractPath);
                if (!is_dir($extractPath) && !mkdir($extractPath, 0777, true) && !is_dir($extractPath)) {
                    return false;
                }
                $zip = new ZipArchive();
                if ($zip->open($file) === true) {
                    $zip->extractTo($extractPath . '/');
                    $zip->close();
                }
                if (is_dir($extractPath) && !$mergeDir($extractPath, $root)) {
                    $removeDir($extractPath);
                    return false;
                }
                $removeDir($extractPath);
            }
        } catch (\Exception $exception) {
            $removeDir($extractPath);
            return false;
        }
        try{
            if (is_file($demoImage)) {
                $zip = new ZipArchive();
                if ($zip->open($demoImage) === true) {
                    $zip->extractTo($compiledPath . '/');
                    $zip->close();
                }
            }
        }catch (\Exception $exception) {

        }
        return true;
    }
}
if (!function_exists('attr_format')) {

    /**
     * 格式化属性
     * @param $arr
     * @return array
     */
    function attr_format($arr): array
    {
        $len = count($arr);
        $title = array_column($arr, 'value');
        $result = [];

        if ($len > 0) {
            if ($len > 1) {
                $result = $arr[0]['detail'];
                for ($i = 0; $i < $len - 1; $i++) {
                    $temp = $result;
                    $result = [];
                    foreach ($temp as $item) {
                        foreach ($arr[$i + 1]['detail'] as $datum) {
                            $result[] = trim($item) . ',' . trim($datum);
                        }
                    }
                }
            } else {
                foreach ($arr[0]['detail'] as $item) {
                    $result[] = trim($item);
                }
            }
        }
        return [$result, $title];
    }
}

if (!function_exists('filter_emoji')) {
    //过滤掉emoji表情
    function filter_emoji($str)
    {
        $str = preg_replace_callback('/./u', function (array $match) {
            return strlen($match[0]) >= 4 ? '' : $match[0];
        }, $str);
        return $str;
    }
}

/*
 *  腾讯地图转换百度地图 GCJ02 转 BD09
 * 中国正常GCJ02坐标---->百度地图BD09坐标
 * 腾讯地图/高德地图用的也是GCJ02坐标
 * @param double $lat 纬度
 * @param double $lng 经度
 */
if (!function_exists('gcj02ToBd09')) {
    function gcj02ToBd09($lng, $lat)
    {
        $x_pi = 3.14159265358979324 * 3000.0 / 180.0;
        $x = $lng;
        $y = $lat;
        $z = sqrt($x * $x + $y * $y) - 0.00002 * sin($y * $x_pi);
        $theta = atan2($y, $x) - 0.000003 * cos($x * $x_pi);

        $lng = $z * cos($theta) + 0.0065;
        $lat = $z * sin($theta) + 0.006;
        return [$lng,$lat];
    }
}

if (!function_exists('lbs_address')) {
    function lbs_address($region, $address, $isError = false)
    {

        $locationOption = new \Joypack\Tencent\Map\Bundle\AddressOption(systemConfig('tx_map_key'));
        $locationOption->setAddress($address);
        $locationOption->setRegion($region);
        $location = new \Joypack\Tencent\Map\Bundle\Address($locationOption);
        $res = $location->request();
        if ($res->error) {
            throw new \think\exception\ValidateException($res->error);
        }
        if ($res->status) {
            if ($isError)
                throw new \think\exception\ValidateException($res->message);
            Log::info('地图key错误信息:'.$res->message);
            return [];
        }
        if (!$res->result) {
            throw new \think\exception\ValidateException('获取失败');
        }
        return $res->result;
    }
}


if (!function_exists('aj_captcha_check_one')) {
    /**
     * 验证滑块1次验证
     * @param string $token
     * @param string $pointJson
     * @return bool
     */
    function aj_captcha_check_one(string $captchaType, string $token, string $pointJson)
    {
        aj_get_serevice($captchaType)->check($token, $pointJson);
        return true;
    }
}

if (!function_exists('aj_captcha_check_two')) {
    /**
     * 验证滑块2次验证
     * @param string $token
     * @param string $pointJson
     * @return bool
     */
    function aj_captcha_check_two(string $captchaType, string $captchaVerification )
    {
        aj_get_serevice($captchaType)->verificationByEncryptCode($captchaVerification);
        return true;
    }
}


if (!function_exists('aj_captcha_create')) {
    /**
     * 创建验证码
     * @return array
     */
    function aj_captcha_create(string $captchaType)
    {
        return aj_get_serevice($captchaType)->get();
    }
}

if (!function_exists('aj_get_serevice')) {

    function aj_get_serevice(string $captchaType)
    {
        $config = \think\facade\Config::get('ajcaptcha');
        switch ($captchaType) {
            case "clickWord":
                $service = new \Fastknife\Service\ClickWordCaptchaService($config);
//                $service = new  \crmeb\services\BlockPuzzleCaptchaService($config);
                break;
            case "blockPuzzle":
                $service = new \Fastknife\Service\BlockPuzzleCaptchaService($config);
                //$service = new  \crmeb\services\BlockPuzzleCaptchaService($config);
                break;
            default:
                throw new \think\exception\ValidateException('captchaType参数不正确：'.$captchaType);
        }
        return $service;
    }
}

if (!function_exists('checkSuffix')) {
    function checkSuffix($data)
    {
        $suffix = \think\facade\Config::get('upload.fileExt');
        if (is_array($data)){
            foreach ($data as $datum) {
                if (strpos($datum,'phar://') !== false)
                    throw new \think\exception\ValidateException('操作失败');
                $result = pathinfo($datum);
                if (isset($result['extension']) && !in_array($result['extension'],$suffix)) {
                    throw new \think\exception\ValidateException('文件后缀不允许');
                }
            }
        } else {
            if (strpos($data,'phar://') !== false )
                throw new \think\exception\ValidateException('操作失败');
            $result = pathinfo($data);
            if (isset($result['extension']) && !in_array($result['extension'],$suffix)) {
                throw new \think\exception\ValidateException('文件后缀不允许');
            }
        }
        return ;
    }
}

if (!function_exists('strUcwords')) {
    function strUcwords($str)
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $str)));
    }
}


if(!function_exists('getThumbWaterImage')){
    /**
     * 获取缩略图水印文件
     * @param string $filePath 文件路径
     * @param string $fileName 文件名称
     * @param string $type 大中小 ['big', 'mid', 'small'] / all
     * @param string $rename 重命名字段,也就是将获取的图片以新的字段名添加到列表
     * @return mixed
     */
    function getThumbWaterImage($list,array $fields = ['image'], string $type = 'all', $fileName = '', $rename = '')
    {
        $upload_type = systemConfig('upload_type') ?: 1;
        $image_thumb_status = systemConfig('image_thumb_status');
        if ($image_thumb_status) {
            $upload = UploadService::create($upload_type);
            $domain = app()->make(StorageRepository::class)->domains($upload_type);
            foreach ($list as &$item){
                foreach ($fields as $field) {
                    $f = $rename ? $rename : $field ;
                    $fieldValue = $item[$field] ?? '';
                    if(is_array($fieldValue) && !empty($fieldValue)){
                        $imageList = $fieldValue;
                        $item[$f] = [];
                        foreach ($imageList as $filePath){
                            $origin = UploadService::getUrlOrigin((string)$filePath);
                            if ($origin !== '' && in_array($origin, $domain, true)) {
                                $thumbResult = $upload->thumb($filePath,$fileName,$type);
                                $item[$f][] = ($thumbResult[$type] ?? '') ?: $filePath;
                            } else {
                                $item[$f][] = $filePath;
                            }
                        }
                    }else{
                        $filePath = $fieldValue;
                        $origin = UploadService::getUrlOrigin((string)$filePath);
                        if ($origin !== '' && in_array($origin, $domain, true)) {
                            $thumbResult = $upload->thumb($filePath, $fileName, $type);
                            $item[$f] = ($thumbResult[$type] ?? '') ?: $filePath;
                        } else {
                            $item[$f] = $filePath;
                        }
                    }
                }
            }
        }
        return $list;
    }
}

if(!function_exists('get_extension_info')){
    /**
     * @param $user 用户信息
     * @return array
     */
    function get_extension_info($user = null)
    {
        /**
         *  是否开启分销
         *  分销方式
         *  是否为分销员
         *  是否内购
         */
        $config = systemConfig(['extension_status','promoter_type','extension_self','extension_pop']);
        $extension_status = $config['extension_status'];
        $promoter_type = $config['promoter_type'];
        $isPromoter = 0;//是否分销员
        $isSelfBuy = 0;//是否内购
        $promoter_switch = 1;
        if ($extension_status && $user) {
            if ($user) {
                $promoter_switch = $user['promoter_switch'] ?? 0;
            }
            if ($promoter_switch) {
                $isPromoter = ($user['is_promoter'] ?? 0) ? 1 : 0;
                //如果需要人人分销不设置为每个人都是 is_promoter = 1 ; 就开启这里
                //if (!$isPromoter) {
                //    $isPromoter = systemConfig('promoter_type') == 2  ? 1 : 0;
                //}
                $isSelfBuy = $isPromoter && systemConfig('extension_self') ? 1 : 0;//是否内购
            }
        }
        // 佣金显示弹框开关
        //0:全部可见
        //1:推广员可见
        //2:非推广员可见
        //3:关闭
        $extension_pop = 0;
        if ($extension_status) {
            $extension_pop = 1;
            switch ($config['extension_pop']) {
                case 1:
                    $extension_pop = $isPromoter ? 1 : 0;
                    break;
                case 2:
                    $extension_pop = $isPromoter ? 0 : 1;
                    break;
                case 3:
                    $extension_pop = 0;
                    break;
            }
        }
        return compact('isPromoter','isSelfBuy','extension_status','promoter_type','extension_pop');
    }
}

if (!function_exists('filter_str')) {
    /**
     * 过滤字符串敏感字符
     * @param $str
     * @return array|mixed|string|string[]|null
     */
    function filter_str($str)
    {
        $rules = [
            '/\.\./', // 禁用包含 ../ 的参数
            '/\<\?/', // 禁止 php 脚本出现
            '/\bor\b.*=.*/i', // 匹配 'or 1=1'，防止 SQL 注入（注意边界词 \b 和不区分大小写 i 修饰符）
            '/(select[\s\S]*?)(from|limit)/i', // 防止 SQL 注入
            '/(union[\s\S]*?select)/i', // 防止 SQL 注入
            '/(having|updatexml|extractvalue)/i', // 防止 SQL 注入
            '/sleep\((\s*)(\d*)(\s*)\)/i', // 防止 SQL 盲注
            '/benchmark\((.*)\,(.*)\)/i', // 防止 SQL 盲注
            '/base64_decode\(/i', // 防止 SQL 变种注入
            '/(?:from\W+information_schema\W)/i', // 注意这里的 (?:...) 是不合法的，应该是 (?:...) 表示非捕获组，但通常我们不需要这个
            '/(?:current_|user|database|schema|connection_id)\s*\(/i', // 防止 SQL 注入（注意去掉了不必要的 (?:...)）
            '/(?:etc\/\W*passwd)/i', // 防止窥探 Linux 用户信息
            '/into(\s+)(?:dump|out)file\s*/i', // 禁用 MySQL 导出函数
            '/group\s+by.+\(/i', // 防止 SQL 注入
            '/(?:define|eval|file_get_contents|include|require|require_once|shell_exec|phpinfo|system|passthru|preg_\w+|execute|echo|print|print_r|var_dump|(fp)open|alert|showmodaldialog)\(/i', // 禁用 webshell 相关某些函数
            '/(gopher|doc|php|glob|file|phar|zlib|ftp|ldap|dict|ogg|data)\:\/\//i', // 防止一些协议攻击（注意协议后的三个斜杠）
            '/\$_(GET|POST|COOKIE|FILES|SESSION|ENV|GLOBALS|SERVER)\[/i', // 禁用一些内置变量，注意 PHP 变量名通常是大写的
            '/<(iframe|script|body|img|layer|div|meta|style|base|object|input)/i', // 防止 XSS 标签植入
            '/(onmouseover|onerror|onload|onclick)\=/i', // 防止 XSS 事件植入
            '/\|\|.*?(?:ls|pwd|whoami|ll|ifconfig|ipconfig|&&|chmod|cd|mkdir|rmdir|cp|mv)/i', // 防止执行 shell（注意去掉了不合适的 ifconfog）
            '/\sand\s+.*=.*/i' // 匹配 and 1=1
        ];
        if (filter_var($str, FILTER_VALIDATE_URL)) {
            $url = parse_url($str);
            if (!isset($url['scheme'])) return $str;
            $host = $url['scheme'] . '://' . $url['host'];
            $str = $host . preg_replace($rules, '', str_replace($host, '', $str));
        } else {
            $str = preg_replace($rules, '', $str);
        }
        return $str;
    }
}
if(!function_exists('generateTimeRanges')) {
    /**
     * 生成时间段数组
     *
     * @param string $startTime
     * @param string $endTime
     * @param integer $intervalMinutes
     * @return array
     */
    function generateTimeRanges(string $startTime, string $endTime, int $intervalMinutes = 10) : array
    {
        // 验证时间间隔
        if ($intervalMinutes < 10) {
            throw new \think\exception\ValidateException('时间间隔必须大于等于10分钟');
        }
        // 转换起止时间为时间戳
        $startTimestamp = strtotime($startTime);
        $endTimestamp = strtotime($endTime);
        if ($startTimestamp >= $endTimestamp) {
            throw new \think\exception\ValidateException('起始时间必须小于结束时间');
        }
        // 时间间隔转换为秒
        $intervalSeconds = $intervalMinutes * 60;
        // 初始化时间段数组,生成时间段
        $timeRanges = [];
        for ($current = $startTimestamp; $current < $endTimestamp; $current += $intervalSeconds) {
             // 下一个时间段的开始时间
            $next = $current + $intervalSeconds;
            // 处理最后一个时间段
            if ($next > $endTimestamp) {
                $next = $endTimestamp;
            }
            // 添加时间段到数组中
            $timeRanges[] = [
                'start' => date('H:i', $current),
                'end' => date('H:i', $next)
            ];
        }
        return $timeRanges;
    }
}

if (!function_exists('growthRate')) {
    /**
     * 计算环比增长率
     * @param $current
     * @param $previous
     * @param $scale
     * @return string
     * @author Qinii
     */
    function growthRate($current, $previous, $scale = 2)
    {
        // 转为字符串，避免浮点数精度问题
        $current = (string)$current;
        $previous = (string)$previous;

        if (bccomp($previous, '0', $scale) === 0) {
            // 上期为0的情况处理
            return bccomp($current, '0', $scale) === 1 ? '100.00' : '0.00';
        }

        // 计算增长额
        $growth = bcsub($current, $previous, $scale + 2);

        // 计算增长率
        $rate = bcdiv($growth, $previous, $scale + 4);
        $percentage = bcmul($rate, '100', $scale);
        return $percentage;
    }
}

if (!function_exists('getStepLength')) {
    function getStepLength($date, $format = null)
    {
        // 设置默认格式
        if ($format === null) {
            $format = [
                'week' => 'm-d',
                'month' => 'm-d',
                'year' => 'n',
                'quarter' => 'n',
                'lately7' => 'm-d',
                'lately30' => 'm-d'
            ][$date] ?? 'm-d';
        }
        $customFormat = null;
        switch ($date) {
            // 本周每天日期
            case 'week':
                $dates = [];
                $start = strtotime('monday this week');
                for ($i = 0; $i < 7; $i++) {
                    $timestamp = $start + ($i * 86400);
                    $dates[] = date($format, $timestamp);
                }
                break;

            // 本月每天日期
            case 'month':
                $dates = [];
                $days = date('t'); // 本月总天数
                for ($day = 1; $day <= $days; $day++) {
                    $timestamp = strtotime(date('Y-m-') . sprintf('%02d', $day));
                    $dates[] = date(sprintf('%02d', $day), $timestamp);
                }
                break;

            // 本年每月份
            case 'year':
                $dates = [];
                $currentMonth = (int)date('m');
                for ($month = 1; $month <= $currentMonth; $month++) {
                    $timestamp = strtotime(date('Y-') . sprintf('%02d', $month) . '-01');
                    $dates[] = date(sprintf('%02d', $month) , $timestamp);
                }
                break;

            // 本季度每月
            case 'quarter':
                $dates = [];
                $currentMonth = (int)date('m');
                $quarter = ceil($currentMonth / 3);
                $startMonth = ($quarter - 1) * 3 + 1;
                $endMonth = min($startMonth + 2, $currentMonth);
                for ($month = $startMonth; $month <= $endMonth; $month++) {
                    $timestamp = strtotime(date('Y-') . sprintf('%02d', $month) . '-01');
                    $dates[] = date($format, $timestamp);
                }
                break;

            // 最近7天每天日期
            case 'lately7':
                $dates = [];
                for ($i = 6; $i >= 0; $i--) {
                    $timestamp = strtotime("-$i days");
                    $dates[] = date($format, $timestamp);
                }
                break;

            // 最近30天每天日期
            case 'lately30':
                $dates = [];
                for ($i = 29; $i >= 0; $i--) {
                    $timestamp = strtotime("-$i days");
                    $dates[] = date($format, $timestamp);
                }
                break;

            default:
                $dates = [];
                $customDate  = explode('-', $date);
                $customFormat = $format;
                if (count($customDate) !== 2) {
                    // 默认返回最近7天
                    for ($i = 6; $i >= 0; $i--) {
                        $timestamp = strtotime("-$i days");
                        $dates[] = date($format, $timestamp);
                    }
                } else {
                    // 自定义日期范围，例如：2023/12/01-2024-12-07,如果区间小于30天则按天返回;大于小于一年则按月返回;大于一年则按年返回
                    $startDate = strtotime($customDate[0]);
                    $endDate   = strtotime($customDate[1]);
                    $diffDays = abs(($endDate - $startDate) / 86400); // 计算天数差
                    if ($diffDays <= 30) {
                        // 按天返回
                        while ($startDate <= $endDate) {
                            $dates[] = date($format, $startDate);
                            $startDate += 86400; // 加一天的时间戳
                        }
                        $customFormat = '%m-%d';
                    } elseif (date('Y', $startDate) === date('Y', $endDate)) {
                        // 按月返回
                        for ($month = date('m', $startDate); $month <= date('m', $endDate); $month++) {
                            $timestamp = strtotime(date('Y-') . sprintf('%02d', $month) . '-01');
                            $dates[] = date(sprintf('%02d', $month) , $timestamp);
                        }
                        $customFormat = '%m';
                    } else {
                        // 按年返回
                        for ($year = date('Y', $startDate); $year <= date('Y', $endDate); $year++) {
                            $timestamp = strtotime($year . '-01-01');
                            $dates[] = date('Y', $timestamp);
                        }
                        $customFormat = '%Y';
                    }

                }
                break;
        }

        return [$dates, $customFormat];
    }
}

if (!function_exists('getWhereParams')) {

    /**
     * 安全获取 $where 参数（支持类型验证 + 默认值 + 零值有效）
     * @param array  $where   请求参数数组
     * @param string $key     键名
     * @param mixed  $default 默认值（默认 null）
     * @param string $type    验证类型：string|int|float|bool|array|numeric|json|in:1,2,3
     * @return mixed
     */
    function getWhereParams($where, $key, $default = '', $type = 'string')
    {
        if (!isset($where[$key])) {
            return $default;
        }
        $value = $where[$key];
        switch ($type) {
            case 'string':
                return is_string($value) ? trim($value) : ($value === '' ? '' : $default);

            case 'int':
                return filter_var($value, FILTER_VALIDATE_INT) !== false ? (int)$value : $default;

            case 'float':
                return filter_var($value, FILTER_VALIDATE_FLOAT) !== false ? (float)$value : $default;

            case 'numeric':
                return is_numeric($value) ? $value : $default;

            case 'bool':
                return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;

            case 'array':
                return is_array($value) ? $value : (is_string($value) && $value !== '' ? explode(',', $value) : $default);

            case 'json':
                if (is_string($value) && ($json = json_decode($value, true)) !== null) {
                    return $json;
                }
                return $default;

            default:
                // 支持 in:1,2,3 格式
                if (strpos($type, 'in:') === 0) {
                    $allow = explode(',', substr($type, 3));
                    $allow = array_map('trim', $allow);
                    return in_array($value, $allow, true) ? $value : $default;
                }
                return $value; // 默认返回原值
        }
    }
}


if (!function_exists('cc')) {
    function cc($data): bool
    {
        throw new \think\exception\HttpResponseException(json($data));
    }
}

if (!function_exists('dump_sql')) {
    /**
     * 打印sql
     * @param string $pushUrl
     * @param array $data
     * @param string $tip
     * @return bool
     */
    function dump_sql()
    {
        Db::listen(function ($sql) {
            var_dump($sql);
        });
    }
}

if (!function_exists('response_log_write')) {

    /**
     * 日志写入
     * @param mixed $data
     * @param string $logType
     * @param string $type
     * @param mixed $id
     * @author 等风来
     * @email 136327134@qq.com
     * @date 2023/10/8
     */
    function response_log_write(mixed $data, string $logType = \think\Log::ERROR, string $type = '', mixed $id = 0)
    {
        $request = app()->make(Request::class);
        $jsonOptions = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

        try {

            if (!$type || !$id) {
                foreach ([
                             'adminId' => 'admin',
                             'kefuId' => 'kefu',
                             'uid' => 'user',
                             'supplierId' => 'supplier',
                             'cashierId' => 'cashier',
                             'storeId' => 'store',
                             'outId' => 'out',
                         ] as $value => $vv) {
                    if ($request->hasMacro($value)) {
                        $id = $request->{$value}();
                        $type = $vv;
                    }
                }
            }

            //日志内容
            $log = [
                $id,//管理员ID
                $type,
                $request->ip(),//客户ip
                ceil(msectime() - ($request->time(true) * 1000)),//耗时（毫秒）
                $request->method(true),//请求类型
                str_replace("/", "", $request->rootUrl()),//应用
                $request->baseUrl(),//路由
                json_encode($request->param(), $jsonOptions),//请求参数
                json_encode($data, $jsonOptions),//报错数据
            ];

            Log::write(implode("|", $log), $logType);
        } catch (\Throwable $e) {

            $data = [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTrace(),
                'previous' => $e->getPrevious(),
            ];
            Log::error(json_encode($data, $jsonOptions));

        }
    }
}

if (!function_exists('msectime')) {
    /**
     * 毫秒时间戳
     *
     * @return float
     */
    function msectime()
    {
        [$mSec, $sec] = explode(' ', microtime());

        return (float)sprintf('%.0f', (floatval($mSec) + floatval($sec)) * 1000);
    }
}

/*
|--------------------------------------------------------------------------
| 头像持久化（D-734+ 微信头像/昵称持久化修复，2026-12-12）
|--------------------------------------------------------------------------
| 背景：小程序 wx.chooseAvatar / wx.getUserInfo 返回的 avatarUrl 是「微信临时文件」
|      （真机 wxfile://、开发者工具 http(s)://tmp/、部分安卓 http(s)://usr/），
|      这类地址会随微信清理而失效，一旦落库就是必然裂图。
| 规则：身份只认 openid/unionid；临时头像地址一律不得写入数据库/不得下发前端。
*/

if (!function_exists('msd_is_temp_avatar_url')) {
    /**
     * 是否为微信临时文件等「不可持久化」的头像地址
     *
     * 命中：http(s)://tmp/…、http(s)://usr/…、wxfile://、file://、blob:、data:、
     *      以及无目录的 tmp_xxx / tmp-xxx 裸文件名（真机 chooseAvatar 临时名）。
     * 注意：空串不算临时地址，由调用方按「无头像」处理。
     *
     * @param mixed $url
     * @return bool
     */
    function msd_is_temp_avatar_url($url): bool
    {
        $u = strtolower(trim((string)$url));
        if ($u === '') return false;
        $schemes = ['http://tmp/', 'https://tmp/', 'http://usr/', 'https://usr/', 'wxfile://', 'file://', 'blob:', 'data:'];
        foreach ($schemes as $scheme) {
            if (strpos($u, $scheme) === 0) return true;
        }
        if (preg_match('#^tmp[_-][a-z0-9]#', $u)) return true;
        return false;
    }
}

if (!function_exists('msd_is_permanent_avatar_url')) {
    /**
     * 是否允许把该头像地址落库（永久可访问）
     *
     * 允许：http(s):// 绝对地址（非临时）、// 协议相对地址、站内相对路径 uploads/… 或 static/…
     * 拒绝：空串、微信临时地址、其他协议（wxfile/data/blob 等）
     *
     * @param mixed $url
     * @return bool
     */
    function msd_is_permanent_avatar_url($url): bool
    {
        $url = trim((string)$url);
        if ($url === '' || msd_is_temp_avatar_url($url)) return false;
        if (strpos($url, '//') === 0) return true;
        if (preg_match('#^https?://#i', $url)) return true;
        $u = ltrim($url, '/');
        return strpos($u, 'uploads/') === 0 || strpos($u, 'static/') === 0;
    }
}

if (!function_exists('msd_default_avatar')) {
    /**
     * 系统默认用户头像（后台可配 user_default_avatar，缺省站内 /static/f.png）
     *
     * @return string
     */
    function msd_default_avatar(): string
    {
        $avatar = (string)systemConfig('user_default_avatar');
        if ($avatar !== '') return $avatar;
        return rtrim((string)systemConfig('site_url'), '/') . '/static/f.png';
    }
}

if (!function_exists('msd_safe_avatar_url')) {
    /**
     * 读侧兜底：空头像或历史已失效的临时头像 → 默认头像；其余原样返回
     * （相对路径保持相对，由前端拼域名，避免把后端域名写死到库里）
     *
     * @param mixed $url
     * @return string
     */
    function msd_safe_avatar_url($url): string
    {
        $url = trim((string)$url);
        if ($url === '' || msd_is_temp_avatar_url($url)) return msd_default_avatar();
        return $url;
    }
}
