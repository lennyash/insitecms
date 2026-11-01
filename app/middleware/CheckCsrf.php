<?php
declare(strict_types=1);

namespace app\middleware;

/**
 * 跨站请求伪造（CSRF）防护：校验请求来源
 *
 * 【为什么用 Origin 校验，而不是给每个表单配 token】
 *   后台所有写操作都是同源 fetch / 同源表单。token 方案要给每个表单、每段
 *   JS、以及将来新增的每个写接口都配一份，漏一处就是一个口子，而且新人加
 *   路由时不会知道自己漏了。
 *   Origin/Referer 是浏览器【强制】带的，攻击方控制不了：跨域 <form> 提交
 *   和跨域 fetch 都会带上 Origin，值恒为恶意页面自己的源。拿它和本站一比，
 *   伪造请求立刻现形——一条中间件守住全部写接口。
 *
 * 【为什么挂全局，而不是只挂后台路由】
 *   挂全局，以后前台加了联系表单、api 加了写接口，自动就有防护；
 *   只挂后台的话，漏挂一次路由的代价是「以为有防护，其实没有」，
 *   而这种错觉比没有防护更危险。
 *   当前前台只有 GET、api 模块只有 GET，挂上不影响任何现有功能。
 *
 * 【放行规则】
 *   只查 POST/PUT/PATCH/DELETE——GET/HEAD/OPTIONS 按定义不该改变状态。
 *   Origin 或 Referer 至少带了一个、且站点与本站相同 → 放行；
 *   带了但对不上 → 403；
 *   两个都不带 → 放行。理由：浏览器做跨站 POST 时【必然】带上其中一个，
 *   攻击方没有让它消失的办法，所以「两个都不带」只可能是非浏览器客户端
 *   （curl、定时任务、自己写的脚本），不构成浏览器侧的 CSRF 威胁。
 *   若将来对外提供写接口，再按 token 收紧这一条。
 *
 * 【只比主机名 + 端口，不比协议】
 *   站点挂在 SSL 终结代理后面时，浏览器发 Origin: https://a.com，
 *   而应用侧看到的是 http://a.com，比协议会把正常请求全毙掉。
 */
class CheckCsrf
{
    /** 不改变状态的请求方法，直接放过 */
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function handle($request, \Closure $next)
    {
        if (!in_array(strtoupper($request->method()), self::SAFE_METHODS, true)) {
            $origin  = trim((string)$request->header('Origin', ''));
            $referer = trim((string)$request->header('Referer', ''));

            $bad = ($origin !== ''  && !self::sameSite($request, $origin))
                || ($referer !== '' && !self::sameSite($request, $referer));

            if ($bad) {
                // 后台写操作全是 fetch 后 r=>r.json()，统一回 JSON：
                // 回 HTML 会让前端的 .json() 抛异常，用户只看到「保存失败」，
                // 完全看不出是来源被拦，还以为是网络问题。
                // 注意必须是 json($data, 403)：response(json(...), 403) 会把
                // Json 对象再包一层 HtmlResponse，输出时直接 500
                // （Response::create() 不认已经是 Response 的对象）
                return json([
                    'code' => 1,
                    'msg'  => '请求来源校验未通过，疑似跨站请求。请从本站页面重新操作。',
                ], 403);
            }
        }

        return $next($request);
    }

    /**
     * 判断一个 URL 的站点是否与当前请求同站
     *
     * host(true) 是 ThinkPHP 里【剥掉端口】的主机名——这个 API 的参数名是反的
     * （true = strict = 纯主机名）。默认 host() 返回 HTTP_HOST 原样，
     * 本地开发时是 127.0.0.1:8899，和 parse_url 剥出来的 127.0.0.1 永远对不上，
     * 同源请求会被全毙。端口单独比：URL 没带端口就不比（代理终结后应用侧
     * 端口与浏览器侧不一致是常态，一刀切地比会把正常请求全毙）；带了就必须一致。
     */
    private static function sameSite($request, string $url): bool
    {
        $parts = parse_url($url);
        // Origin: null（沙箱 iframe / data: 页面）或畸形值，一律当跨站
        if (empty($parts['host'])) {
            return false;
        }
        if (strtolower($parts['host']) !== strtolower($request->host(true))) {
            return false;
        }
        $port = $parts['port'] ?? null;
        return $port === null || (int)$port === $request->port();
    }
}
