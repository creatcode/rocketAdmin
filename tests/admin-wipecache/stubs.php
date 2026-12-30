<?php

/**
 * 隔离测试替身：拦截全局清缓存的文件删除与插件刷新，避免触碰真实运行目录。
 */
namespace app\admin\controller {
    function rmdirs($dirname, $withself = true)
    {
        if (!isset($GLOBALS['wipecache_test_rmdirs'])) {
            $GLOBALS['wipecache_test_rmdirs'] = [];
        }
        $GLOBALS['wipecache_test_rmdirs'][] = [$dirname, $withself];
        return true;
    }
}

namespace creatcode\easyaddons\addons {
    class Service
    {
        public static function refresh()
        {
            $GLOBALS['wipecache_test_service_refresh'] = ($GLOBALS['wipecache_test_service_refresh'] ?? 0) + 1;
        }
    }
}
