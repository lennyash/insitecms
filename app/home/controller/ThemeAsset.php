<?php
declare(strict_types=1);

namespace app\home\controller;

use app\service\ThemeService;
use app\BaseController;

/**
 * 主题静态资源下发
 *
 * 为什么需要它：主题目录 themes/<主题>/ 在 public 之外（放进去才不会被
 * 用户上传的媒体文件污染），Web 服务器无法直接访问。原先主题的 CSS/JS
 * 只能内联在 layout.html 的 <style>/<script> 块里，代价是：
 *   - layout.html 膨胀到 500+ 行，模板骨架与样式规则混在一起；
 *   - 改一行样式要重编译模板并整页重发，浏览器无法缓存；
 *   - 每个页面都重复携带同一份样式/脚本。
 * 拆到 themes/<主题>/assets/ 后由本控制器按 /theme-static/<主题>/<文件> 下发，
 * 浏览器即可长期缓存，改样式只需改文件。
 *
 * 安全要点（这是对外暴露的文件读取接口，三条都不能省）：
 *   1. 白名单扩展名——只放行静态资源类型，杜绝 .php/.phtml 之类被当脚本执行；
 *   2. 路径规范化后必须仍位于主题根目录内——挡掉 ../ 目录穿越；
 *   3. 主题名先经 ThemeService 校验——只允许 themes/ 下真实存在且通过
 *      完整性检查的目录名，不接受用户随意拼接的字符串。
 */
class ThemeAsset extends BaseController
{
    /** 允许下发的扩展名 => Content-Type */
    private const MIME = [
        'css'  => 'text/css',
        'js'   => 'application/javascript',
        'svg'  => 'image/svg+xml',
        'png'  => 'image/png',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'ico'  => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf'  => 'font/ttf',
    ];

    /**
     * 下发主题内的静态文件
     * @param string $theme 主题目录名
     * @param string $file  相对路径，如 assets/theme.css
     */
    public function serve(string $theme, string $file)
    {
        // 1) 扩展名白名单：先看后缀，不合法直接 404，绝不进入路径处理
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (!isset(self::MIME[$ext])) {
            return $this->notFound();
        }

        // 2) 主题名校验：必须是 themes/ 下真实存在且模板完整的主题，
        //    避免用任意字符串拼出 themes/../ 之类的路径
        if (!preg_match('/^[A-Za-z0-9_-]+$/', $theme) || !ThemeService::validate($theme)) {
            return $this->notFound();
        }

        // 3) 路径穿越防护：realpath 解析符号链接与 .. 之后，必须仍在主题目录内
        $base = realpath(ThemeService::rootPath() . $theme);
        $full = realpath($base . DIRECTORY_SEPARATOR . $file);
        if ($base === false || $full === false || !is_file($full)) {
            return $this->notFound();
        }
        $sep = DIRECTORY_SEPARATOR;
        if (strncmp($full, $base . $sep, strlen($base) + 1) !== 0) {
            return $this->notFound();
        }

        // 4) 输出。ETag/Last-Modified 让浏览器能走 304，改样式后自动失效；
        //    must-revalidate 是必要的——否则 max-age 内用户看不到样式更新。
        $etag = '"' . md5($full . '|' . filemtime($full) . '|' . filesize($full)) . '"';
        $lastModified = gmdate('D, d M Y H:i:s', filemtime($full)) . ' GMT';

        if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
            return response('', 304)->header(['ETag' => $etag, 'Last-Modified' => $lastModified]);
        }

        // HEAD 请求：只回响应头，不回 body（省掉一次无用的 27KB 传输）
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
            return response('', 200)->header([
                'Content-Type'    => self::MIME[$ext] . '; charset=utf-8',
                'Content-Length'  => (string)filesize($full),
                'Cache-Control'   => 'public, max-age=604800, must-revalidate',
                'ETag'            => $etag,
                'Last-Modified'   => $lastModified,
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $content = file_get_contents($full);
        if ($content === false) {
            return $this->notFound();
        }

        return response($content, 200)->header([
            'Content-Type'    => self::MIME[$ext] . '; charset=utf-8',
            'Cache-Control'   => 'public, max-age=604800, must-revalidate',
            'ETag'            => $etag,
            'Last-Modified'   => $lastModified,
            // 静态资源里如果出现用户内容，限制脚本来源可降低 XSS 面
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function notFound()
    {
        return response('Not Found', 404)->contentType('text/plain');
    }
}