<?php
declare(strict_types=1);

namespace app\home\middleware;

use app\service\PoweredByService;
use think\facade\View;

/**
 * 前台页脚署名变量注入
 *
 * 【为什么单独一个中间件，而不是塞进 ModuleViewVars】
 * ModuleViewVars 负责的是「模块开关」，页脚署名是另一件事：
 * 混在一起后，将来有人为了加一个模块项去改这个文件，
 * 顺手把署名注入也动了，两件事互相牵连。
 * 一个中间件只做一件事，出问题时排查方向明确。
 *
 * 【为什么用中间件 + View::assign，而不是各控制器传参】
 * 页脚在 layout.html 里，两套主题（insite / enterprise）都要用。
 * 让每个前台控制器都记得传 poweredBy，意味着新增控制器一旦漏传，
 * 页脚就退回空白——而空白页脚用户往往不会主动反馈，
 * 等发现时「Powered by」早就该在开源项目站上挂着了。
 * 全局中间件是唯一可靠的收口点。
 *
 * 注意：TP8 没有 ViewInit 事件（曾误以为有，实测模板拿到的是未定义变量），
 * 所以这里用中间件 + View::assign()。
 */
class PoweredByViewVars
{
    public function handle($request, \Closure $next)
    {
        // 判断「是否前台」只能看 URL 首段：config/app.php 里
        // app_map = ['admin' => 'admin']，所以 admin 开头的都是后台，
        // api 开头是接口，其余算前台。
        $first = strtolower(explode('/', ltrim((string)$request->pathinfo(), '/'))[0] ?? '');
        $isAdmin = ($first === 'admin' || $first === 'admin');
        $isApi   = ($first === 'api');

        if (!$isAdmin && !$isApi) {
            // 整组数据挂成一个变量，模板里用 $poweredBy.xxx 取，
            // 避免把十几个字段摊平成全局变量污染模板命名空间。
            View::assign('poweredBy', PoweredByService::data());
        }
        return $next($request);
    }
}
