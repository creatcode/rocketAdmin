<?php
// 会员权限规则大小写测试引导：以内存桩替代框架与数据库，仅加载真实 Auth.php，不访问业务库与真实 .env
namespace think\facade {
    //配置桩：Auth 构造依赖 Config::get('user')
    class Config
    {
        public static function get($name = null, $value = null)
        {
            return $GLOBALS['__member_rule_case_config'][$name] ?? $value;
        }
    }
}

namespace {
    //app() 助手桩：仅提供 check() 所需的应用与当前模块名
    if (!function_exists('app')) {
        function app($name = 'app')
        {
            return $GLOBALS['__member_rule_case_app'];
        }
    }

    //应用桩：http->getName() 返回测试设定的当前模块名
    class MemberRuleCaseAppStub
    {
        public $http;

        public function __construct()
        {
            $this->http = $this;
        }

        public function getName()
        {
            return $GLOBALS['__member_rule_case_module'];
        }
    }

    $GLOBALS['__member_rule_case_app'] = new MemberRuleCaseAppStub();
    $GLOBALS['__member_rule_case_module'] = '';
    $GLOBALS['__member_rule_case_config'] = [];

    //加载被测真实 Auth 类（仅此一个业务文件）
    require_once dirname(__DIR__, 2) . '/app/common/library/Auth.php';
}
