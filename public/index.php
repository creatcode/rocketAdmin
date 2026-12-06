<?php
// +----------------------------------------------------------------------
// | ThinkPHP [ WE CAN DO IT JUST THINK ]
// +----------------------------------------------------------------------
// | Copyright (c) 2006-2019 http://thinkphp.cn All rights reserved.
// +----------------------------------------------------------------------
// | Licensed ( http://www.apache.org/licenses/LICENSE-2.0 )
// +----------------------------------------------------------------------
// | Author: liu21st <liu21st@gmail.com>
// +----------------------------------------------------------------------

// [ 应用入口文件 ]
namespace think;

use app\common\service\InstallService;

require __DIR__ . '/../vendor/autoload.php';

$app = new App();
if (is_file(__DIR__ . '/install.php') && !is_file(dirname(__DIR__) . '/' . InstallService::LOCK_FILE)) {
    $app->initialize();
    if (!$app->make(InstallService::class)->isInstalled()) {
        $directory = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php'), '/\\');
        header('Location: ' . $directory . '/install.php', true, 302);
        exit;
    }
}

// 执行HTTP应用并响应
$http = $app->http;
$response = $http->run();

$response->send();

$http->end($response);
