<?php
// 这是系统自动生成的middleware定义文件

return [
    // Session初始化
    \app\common\middleware\SessionInit::class,
    // 多语言加载
    \app\common\middleware\LoadLangPack::class,
    // 系统初始化
    app\common\middleware\CommonInit::class,
    app\admin\middleware\AdminLog::class
];
