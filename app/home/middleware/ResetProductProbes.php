<?php
declare(strict_types=1);

namespace app\home\middleware;

use app\service\ProductCategoryService;

/**
 * 每请求清一次「分类表是否存在」的探测缓存。
 *
 * 之所以需要这个中间件：PHP（php-fpm / mod_php）会复用同一个进程
 * 处理多个请求，Service 里的静态探测结果会跨请求残留。
 * 用户刚在 phpMyAdmin 里导完升级脚本、建好了 product_categories，
 * 回到后台点「添加分类」却仍被告知表不存在——因为读到的是上一个
 * 请求缓存的 false。让他重启 PHP 才能恢复是不能接受的。
 *
 * 放在全局中间件里，后台（admin）与接口（api）同样受惠。
 */
class ResetProductProbes
{
    public function handle($request, \Closure $next)
    {
        ProductCategoryService::resetTableProbe();

        return $next($request);
    }
}
