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

namespace app\common\middleware;

use app\Request;
use think\exception\HttpResponseException;
use think\Response;
use think\swoole\response\File as SwooleFileResponse;

/**
 * 全局静态资源直出（兼容 Nginx 全量反代到 Swoole 8324）。
 * think-swoole 使用 Coroutine\Http\Server，原生 enable_static_handler 不生效。
 */
class StaticFileMiddleware extends BaseMiddleware
{
    /** 目录前缀（相对 public，须以 / 语义的无前导斜杠 + 尾斜杠） */
    protected const LOCATIONS = [
        'mer/',
        'system/',
        'kefu/',
        'pc/',
        'assets/',
        'static/',
        'statics/',
        'uploads/',
        'screen/',
        'UEditor/',
        'pages/',
        'install/css/',
        'install/js/',
        'install/images/',
    ];

    protected const FILES = [
        'favicon.ico',
        'robots.txt',
    ];

    protected const MIME = [
        'css'   => 'text/css; charset=utf-8',
        'js'    => 'application/javascript; charset=utf-8',
        'mjs'   => 'application/javascript; charset=utf-8',
        'png'   => 'image/png',
        'jpg'   => 'image/jpeg',
        'jpeg'  => 'image/jpeg',
        'gif'   => 'image/gif',
        'webp'  => 'image/webp',
        'svg'   => 'image/svg+xml',
        'ico'   => 'image/x-icon',
        'woff'  => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf'   => 'font/ttf',
        'eot'   => 'application/vnd.ms-fontobject',
        'html'  => 'text/html; charset=utf-8',
        'htm'   => 'text/html; charset=utf-8',
        'json'  => 'application/json',
        'map'   => 'application/json',
        'txt'   => 'text/plain; charset=utf-8',
        'mp4'   => 'video/mp4',
        'webm'  => 'video/webm',
        'pdf'   => 'application/pdf',
        'xlsx'  => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'gz'    => 'application/gzip',
    ];

    public function before(Request $request)
    {
        $path = ltrim((string)$request->pathinfo(), '/');
        if ($path === '' || str_contains($path, '..')) {
            return;
        }

        if (!$this->isAllowedPath($path)) {
            return;
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === '' || !isset(self::MIME[$ext])) {
            return;
        }

        $publicRoot = realpath(app()->getRootPath() . 'public');
        if (!$publicRoot) {
            return;
        }

        $publicFile = $publicRoot . DIRECTORY_SEPARATOR
            . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        $realFile = is_file($publicFile) ? realpath($publicFile) : false;
        if (!$realFile || !str_starts_with($realFile, $publicRoot . DIRECTORY_SEPARATOR)) {
            return;
        }

        throw new HttpResponseException($this->createStaticResponse($realFile, $ext));
    }

    protected function isAllowedPath(string $path): bool
    {
        if (in_array($path, self::FILES, true)) {
            return true;
        }
        foreach (self::LOCATIONS as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Swoole 下用 sendfile，避免 Content-Length + chunked 触发 ERRNO 7105
     */
    protected function createStaticResponse(string $realFile, string $ext): Response
    {
        $mime = self::MIME[$ext];

        if (class_exists(SwooleFileResponse::class)) {
            $resp = new SwooleFileResponse($realFile, SwooleFileResponse::DISPOSITION_INLINE, true, true, false);
            $resp->header(['Content-Type' => $mime]);
            return $resp;
        }

        $resp = Response::create($realFile, 'file')->force(false)->mimeType($mime);
        $headers = $resp->getHeader();
        unset($headers['Content-Length'], $headers['Content-Transfer-Encoding']);
        $resp->header($headers);

        return $resp;
    }

    public function after(Response $response)
    {
    }
}
