<?php
declare(strict_types=1);

namespace app\admin\middleware;

use app\service\ModuleService;
use think\Response;
use think\facade\View;

/**
 * 后台登录校验 + 侧边栏变量注入
 *
 * 【为什么把 View::assign 放这里】
 * 侧边栏要按模块开关显示/隐藏入口，若让每个控制器自己传变量，
 * 就会漏——而漏掉的后果是「菜单该藏没藏」，正好是这个设计要防的事。
 * 后台除登录页外全部经过这个中间件，是唯一可靠的注入点。
 * 登录页有自己的 layout，不受影响。
 */
class Auth
{
    public function handle($request, \Closure $next)
    {
        if (!session('admin_uid')) {
            return redirect((string)url('/admin/login'));
        }

        // 侧边栏渲染要用的模块开关状态
        View::assign([
            'showProduct' => ModuleService::enabled('product'),
        ]);

        return $next($request);
    }
}