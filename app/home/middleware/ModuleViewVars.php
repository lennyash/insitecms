<?php
declare(strict_types=1);

namespace app\home\middleware;

use app\service\ModuleService;
use think\facade\View;

/**
 * 前台模块开关变量注入
 *
 * 【为什么放在全局中间件，而不是各控制器自己传】
 * 主题布局里模块入口显不显示，取决于 ModuleService 的开关状态。
 * 让每个前台控制器都记得传 showProduct，意味着以后新增控制器（或新增
 * 用到 layout 的模板）一旦漏传，菜单就会在模块关闭后仍然显示——
 * 正好是这个设计要防的事。
 * 全局中间件是唯一可靠的收口点：它对 home/admin/api 都执行，
 * 靠$app->getName() 只对前台生效，不会污染后台模板。
 *
 * 注意：TP8 没有 ViewInit 事件（曾误以为有，实测模板拿到的是未定义变量），
 * 所以这里用中间件 + View::assign()。
 */
class ModuleViewVars
{
    public function handle($request, \Closure $next)
    {
        // 全局中间件拿到的 $request 上没有 app 属性（Request 由容器构造），
        // 而 App::getName() 在单应用多模块模式下也不存在。
        // 判断「是否前台」只能看 URL 首段：config/app.php 里
        // app_map = ['admin' => 'admin']，所以 admin 开头的都是后台，
        // api 开头是接口，其余算前台。
        $first = strtolower(explode('/', ltrim((string)$request->pathinfo(), '/'))[0] ?? '');
        $isAdmin = ($first === 'admin' || $first === 'admin');
        $isApi= ($first === 'api');

        if (!$isAdmin && !$isApi) {
            $flags = [];
            foreach (ModuleService::registry() as $key => $meta) {
                if (!empty($meta['frontend'])) {
                    $flags[$key . 'Enabled'] = ModuleService::enabled($key);
                }
            }
            // 主题里用 $showProduct 这类固定名，避免模板到处写 enabled('product')
            $flags['showProduct']  = $flags['productEnabled'] ?? true;
            $flags['showArticle'] = $flags['articleEnabled'] ?? true;
            $flags['showPage']    = $flags['pageEnabled'] ?? true;
            View::assign($flags);
        }
        return $next($request);
    }
}