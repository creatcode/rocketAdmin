<?php

declare(strict_types=1);

namespace app\tenant\middleware;

use app\tenant\model\TenantAdminLog as TenantAdminLogModel;
use think\facade\Config;

class TenantAdminLog
{
    /**
     * 处理请求(后置中间件
     *
     * @param \think\Request $request
     * @param \Closure       $next
     * @return Response
     */
    public function handle($request, \Closure $next)
    {
        $response = $next($request);
        if (($request->isPost()) && Config::get('rocket.auto_record_log')) {
            TenantAdminLogModel::record();
        }
        return $response;
    }
}

