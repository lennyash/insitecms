<?php
declare(strict_types=1);

namespace app\home\middleware;

use app\service\ModuleService;

/**
 * 模块开关中间件 —— 关掉的模块前台直接 404
 *
 * 【为什么必须拦路由，而不只是隐藏菜单】
 * 只隐藏菜单等于「藏起来但还能访问」：搜索引擎会通过旧链接和外链收录，
 * 客户从收藏夹点进来照样能看。模块关闭的语义应当是「这个站点没有这个页面」，
 * 所以返回 404 是唯一正确的行为——同时也会让搜索引擎尽快放弃收录。
 *
 * 【为什么用 404 而不是 301 到首页】
 * 301 到首页会被搜索引擎理解为「页面搬家了」，但内容并不等价，属于错误信号；
 * 403 会让已收录的页面变成错误页，同样不划算。
 * 404 + 不再出现在 sitemap 里，是模块关闭的标准做法。
 *
 * 用法：给需要受控的路由组挂上 ->middleware(ModuleSwitch::class, 'product')
 */
class ModuleSwitch
{
    public function handle($request, \Closure $next, string $module = '')
    {
        if ($module !== '' && !ModuleService::enabled($module)) {
            // 用项目既有的 abort(404) 约定，不硬编码响应体：
            // 这样和文章/产品详情找不到时走同一条路径，行为一致
            abort(404, '该模块已关闭');
        }
        return $next($request);
    }
}