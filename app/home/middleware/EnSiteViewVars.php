<?php
declare(strict_types=1);

namespace app\home\middleware;

use app\service\SettingService;
use think\facade\View;

/**
 * 独立英文站（/en/）语言与链接变量注入
 *
 * 【为什么用 URL 前缀而不是客户端语言偏好】
 * 旧版 insite 主题靠 localStorage + i18n.js 在「同一 URL」上切换中英文，
 * 对访客友好，但搜索引擎只能看到一个 URL 的中文内容，hreflang 三条也
 * 全指向同一地址，英文版无法被独立收录。
 * /en/ 让中英文各有真实 URL：服务端按首段 en 判定语言，
 * 模板直出英文 title / meta / 正文块，站内链接统一带 /en/ 前缀，
 * hreflang 各指向对应语言的真实地址。
 *
 * 【为什么用全局中间件 + View::assign】
 * 与 ModuleViewVars / PoweredByViewVars 同理：页脚与布局在 layout.html 里，
 * 每个前台控制器都记得传一遍 $isEnSite / $sitePrefix 早晚漏一个，
 * 漏了就会出现「英文页里点导航跳回中文」这种自相矛盾。
 */
class EnSiteViewVars
{
    public function handle($request, \Closure $next)
    {
        $first = strtolower(explode('/', ltrim((string)$request->pathinfo(), '/'))[0] ?? '');
        $isAdmin = in_array($first, ['admin', 'admin'], true);
        $isApi   = ($first === 'api');

        if (!$isAdmin && !$isApi) {
            $isEn = ($first === 'en');
            $path = '/' . ltrim((string)$request->pathinfo(), '/');
            // 兼容模式（?s=/en/...）下 QUERY_STRING 含 s=，必须先剔除，
            // 否则语言切换与 hreflang 会拼出 ?s=/en/... 这类错误地址
            $qParts = [];
            parse_str((string)($_SERVER['QUERY_STRING'] ?? ''), $qParts);
            unset($qParts['s']);
            $query = $qParts ? '?' . http_build_query($qParts) : '';

            $zhPath = $isEn ? (preg_replace('#^/en(?=/|$)#', '', $path) ?: '/') : $path;
            $enPath = $isEn ? $path : ('/en' . ($path === '/' ? '/' : $path));
            // 归一：/en 与 /en/ 的规范地址统一为 /en/
            if ($enPath === '/en') { $enPath = '/en/'; }
            if ($zhPath === '')    { $zhPath = '/'; }

            $origin = rtrim((string)(SettingService::get('site_url', '') ?: ''), '/');
            if ($origin === '') { $origin = rtrim((string)$request->domain(), '/'); }

            View::assign([
                'isEnSite'       => $isEn,
                'sitePrefix'     => $isEn ? '/en' : '',
                'langSwitchHref' => ($isEn ? $zhPath : $enPath) . $query,
                'seoZhUrl'       => $origin . $zhPath . $query,
                'seoEnUrl'       => $origin . $enPath . $query,
            ]);
        }
        return $next($request);
    }
}
