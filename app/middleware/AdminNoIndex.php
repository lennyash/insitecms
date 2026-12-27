<?php
declare(strict_types=1);

namespace app\middleware;

/**
 * 后台页面禁止搜索引擎收录（X-Robots-Tag）
 *
 * 【为什么不用 robots.txt 的 Disallow: /admin/】
 * robots.txt 是公开文件，写 Disallow 等于把后台入口前缀昭告天下；
 * 而 Disallow 本身也不是访问控制，扫描器根本不遵守它。
 * 改用仅在后台响应下发的 X-Robots-Tag: noindex, nofollow：
 * 搜索引擎照样不会收录登录页，但公开文件里不再暴露后台路径。
 *
 * 【为什么是全局中间件，而不是挂在 Auth 上】
 * /admin/login 登录页不经 Auth（否则未登录会死循环重定向），
 * 若挂在 Auth 上就会漏掉最不该被收录的那一页。
 * 这里与 PoweredByViewVars 一样按 URL 首段判断后台，
 * 兼容官网 /admin 与开源版 /admin 两种前缀。
 */
class AdminNoIndex
{
    public function handle($request, \Closure $next)
    {
        // 必须在 $next() 之前读 pathinfo：TP8 多应用模式在分发时会把
        // 应用前缀（admin/admin）从 pathinfo 里剥掉，之后读到的是 'login'
        // 这类子路径，判断后台就会失效。
        $first = strtolower(explode('/', ltrim((string)$request->pathinfo(), '/'))[0] ?? '');

        $response = $next($request);

        if ($first === 'admin' || $first === 'admin') {
            $response->header(['X-Robots-Tag' => 'noindex, nofollow']);
        }

        return $response;
    }
}
