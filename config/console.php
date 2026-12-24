<?php
// +----------------------------------------------------------------------
// | 控制台配置
// +----------------------------------------------------------------------
return [
    // 指令定义
    'commands' => [
        'app\admin\command\Crud',
        'app\admin\command\Menu',
        'app\admin\command\Min',
        'app\admin\command\AddonManifest',
        'app\admin\command\AddonCheck',
        'app\admin\command\AddonCreate',
        'app\admin\command\Api',
        'app\admin\command\UserSchema',
        'app\admin\command\PlatformSchema',
        'app\admin\tenantcommand\Crud',
        'app\admin\tenantcommand\Menu',
        'app\admin\tenantcommand\Min',
        'app\admin\command\Install',
    ],
];
