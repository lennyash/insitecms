<?php
declare(strict_types=1);

namespace app\api\middleware;

/** 接口鉴权（预留）：MVP 阶段放行，未来接入 Token/JWT */
class ApiAuth
{
    public function handle($request, \Closure $next)
    {
        return $next($request);
    }
}
