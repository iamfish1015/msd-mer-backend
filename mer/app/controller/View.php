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


namespace app\controller;


use crmeb\basic\BaseController;

class View extends BaseController
{
    public function mobile()
    {
        $pathinfo = trim((string)$this->request->pathinfo(), '/');
        $url = trim($this->request->url(true), '/');
        if ($pathinfo === 'pages') {
            $url = preg_replace('/\/pages(?:\?.*)?$/', '/pages/index/index', $url);
        }
        $url .= (strpos($url, '?') === false ? '?' : '&');
        $url .= 'inner_frame=1';

        $siteName = systemConfig('site_name');
        $DB = DIRECTORY_SEPARATOR;
        return view(app()->getRootPath() . 'app' . $DB . 'view' . $DB . 'mobile' . $DB . 'view.html', compact('siteName', 'url'));
    }

    public function h5()
    {
        // Coroutine HTTP Server does not serve files from public/ automatically.
        $publicRoot = realpath(public_path());
        $relativePath = ltrim((string)$this->request->pathinfo(), '/');
        $asset = $publicRoot ? realpath($publicRoot . DIRECTORY_SEPARATOR . $relativePath) : false;
        if ($asset && str_starts_with($asset, $publicRoot . DIRECTORY_SEPARATOR)
            && is_file($asset) && !preg_match('/(^|\/)\./', $relativePath)
            && !in_array(strtolower(pathinfo($asset, PATHINFO_EXTENSION)), ['php', 'env'], true)) {
            $extension = strtolower(pathinfo($asset, PATHINFO_EXTENSION));
            $contentTypes = [
                'js' => 'application/javascript', 'css' => 'text/css', 'html' => 'text/html',
                'json' => 'application/json', 'svg' => 'image/svg+xml',
                'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
            ];
            $contentType = $contentTypes[$extension] ?? (mime_content_type($asset) ?: 'application/octet-stream');
            return response(file_get_contents($asset))->contentType($contentType);
        }
        if (
            (!$this->request->isMobile()) &&
            (!$this->request->param('inner_frame')) &&
            (strpos((string)$this->request->server('HTTP_USER_AGENT'), 'MicroMessenger') === false)
        ) {
            return $this->mobile();
        }
        $DB = DIRECTORY_SEPARATOR;
        return view(app()->getRootPath() . 'public' . $DB . 'index.html');
    }
}
