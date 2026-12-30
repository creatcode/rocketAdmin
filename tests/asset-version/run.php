<?php
/**
 * 后台/租户生产入口与 RequireJS 模块资源版本断言（隔离桩，不连接数据库、不改写配置）。
 * 覆盖：Backend/TenantBackend 视图 site.version 与 JS config.site.version 均追加本次发布资源版本标记；
 *       原 site.version 动态变化仍传递到入口与模块 URL；全局配置与业务版本保持原值。
 * 运行：
 *   TP6: E:\phpstudy_pro\Extensions\php\php7.4.3nts\php.exe tests/asset-version/run.php
 *   TP8: E:\phpstudy_pro\Extensions\php\php8.0.2nts\php.exe tests/asset-version/run.php
 */

namespace {
    class AssetTestViewEngine
    {
        public $layouts = [];

        public function layout($layout)
        {
            $this->layouts[] = $layout;
            return $this;
        }
    }

    class AssetTestView
    {
        public $assigned = [];
        public $config = [];
        public $breadcrumb = [];
        public $layouts = [];

        public function engine()
        {
            return new AssetTestViewEngine();
        }

        public function assign($name, $value = null)
        {
            if (is_array($name)) {
                $this->assigned = array_merge($this->assigned, $name);
            } else {
                $this->assigned[$name] = $value;
            }
            return $this;
        }
    }

    class AssetTestRequest
    {
        public $controllerPath = 'index';

        public function action()
        {
            return 'index';
        }

        public function param($name = '', $default = null)
        {
            return $default;
        }

        public function get($name = '', $default = null)
        {
            return $default;
        }

        public function post($name = '', $default = null)
        {
            return $default;
        }

        public function isPost()
        {
            return false;
        }

        public function isAjax()
        {
            return false;
        }

        public function pathinfo()
        {
            return 'index/index';
        }

        public function url()
        {
            return '/index/index';
        }
    }

    class AssetTestLang
    {
        public function getLangSet()
        {
            return 'zh-cn';
        }

        public function load($file)
        {
            return true;
        }
    }

    class AssetTestHttp
    {
        public $module;

        public function __construct($module)
        {
            $this->module = $module;
        }

        public function getName()
        {
            return $this->module;
        }
    }

    class AssetTestApp
    {
        public $http;
        public $lang;

        public function __construct($module)
        {
            $this->http = new AssetTestHttp($module);
            $this->lang = new AssetTestLang();
        }
    }

    $root = dirname(__DIR__, 2);

    function input($name = '', $default = null)
    {
        return $default;
    }

    function check_ip_allowed($ip = null)
    {
        return true;
    }

    function url($url = '', array $params = [], $domain = false)
    {
        return '/' . ltrim((string)$url, '/');
    }

    function __($name, $vars = [], $lang = '')
    {
        return is_scalar($name) ? (string)$name : '';
    }

    function config($name = '', $default = null)
    {
        return \think\facade\Config::get($name, $default);
    }
}

namespace think\facade {
    class Config
    {
        public static $data = [];
        public static $sets = [];

        public static function reset(array $data)
        {
            self::$data = $data;
            self::$sets = [];
        }

        public static function get($name = '', $default = null)
        {
            if ($name === '' || $name === null) {
                return self::$data;
            }
            $value = self::$data;
            foreach (explode('.', (string)$name) as $key) {
                if (!is_array($value) || !array_key_exists($key, $value)) {
                    return $default;
                }
                $value = $value[$key];
            }
            return $value;
        }

        public static function set($value, $name = null)
        {
            self::$sets[] = ['name' => $name, 'value' => $value];
            if ($name === null || $name === '') {
                self::$data = is_array($value) ? $value : self::$data;
                return;
            }
            self::$data[$name] = $value;
        }
    }

    class Session
    {
        public static $data = [];

        public static function get($name = '', $default = null)
        {
            return self::$data[$name] ?? $default;
        }

        public static function set($name, $value)
        {
            self::$data[$name] = $value;
        }

        public static function has($name)
        {
            return array_key_exists($name, self::$data);
        }

        public static function delete($name)
        {
            unset(self::$data[$name]);
        }
    }

    class Event
    {
        public static function trigger()
        {
            return null;
        }
    }

    class Db
    {
        public static function name($table)
        {
            throw new \RuntimeException('unexpected db access: ' . $table);
        }
    }
}

namespace app {
    abstract class BaseController
    {
        protected $app;
        protected $request;
        protected $view;

        protected function initializeLayout(string $layout): void
        {
            if ($this->view && method_exists($this->view, 'engine')) {
                $this->view->engine()->layout('layout/' . $layout);
            }
        }
    }
}

namespace app\admin\library {
    class AdminAuth
    {
        public static function instance()
        {
            return new self();
        }

        public function setRequestUri($path)
        {
        }

        public function match($list)
        {
            return true;
        }

        public function isLogin()
        {
            return false;
        }

        public function check($path)
        {
            return true;
        }

        public function getBreadCrumb($path)
        {
            return [];
        }
    }
}

namespace app\tenant\library {
    class AdminAuth
    {
        public $shop_id = 0;

        public static function instance()
        {
            return new self();
        }

        public function setRequestUri($path)
        {
        }

        public function match($list)
        {
            return true;
        }

        public function isLogin()
        {
            return false;
        }

        public function check($path)
        {
            return true;
        }

        public function getBreadCrumb($path)
        {
            return [];
        }

        public function getShopId()
        {
            return 0;
        }
    }
}

namespace app\admin\library\traits {
    trait Backend
    {
    }
}

namespace app\tenant\library\traits {
    trait Backend
    {
    }
}

namespace app\common\model {
    class Config
    {
        public static function upload()
        {
            return [];
        }
    }
}

namespace app\tenant\model {
    class TenantConfig
    {
        public static function getValues($shopId)
        {
            return [];
        }
    }
}

namespace {
    require_once $root . '/app/common/controller/BackendBase.php';
    require_once $root . '/app/common/controller/Backend.php';
    require_once $root . '/app/common/controller/TenantBackend.php';

    class AssetAdminBackend extends \app\common\controller\Backend
    {
        public function __construct($app, $request, $view)
        {
            $this->app = $app;
            $this->request = $request;
            $this->view = $view;
        }

        protected function loadlang($name)
        {
        }
    }

    class AssetTenantBackend extends \app\common\controller\TenantBackend
    {
        public function __construct($app, $request, $view)
        {
            $this->app = $app;
            $this->request = $request;
            $this->view = $view;
        }

        protected function loadlang($name)
        {
        }
    }

    $siteConfig = require $root . '/config/site.php';
    $rocketConfig = require $root . '/config/rocket.php';

    $results = [];
    $assert = function ($condition, $name) use (&$results) {
        $results[] = [$name, (bool)$condition];
        return (bool)$condition;
    };

    // 渲染生产入口 data-main，并返回其中的资源版本参数。
    $renderEntryUrl = function ($module, array $viewSite) use ($root) {
        $template = file_get_contents($root . '/app/' . $module . '/view/common/script.html');
        $html = str_replace('__CDN__', '', $template);
        $html = preg_replace(
            '/\{\$Request\.env\.app_debug\?\'\':\'\.min\'\}|\{:env\(\'app_debug\'\)\?\'\':\'\.min\'\}/',
            '.min',
            $html
        );
        $html = str_replace(
            ['{$site.version|htmlentities}', '{$site.version}'],
            htmlspecialchars((string)$viewSite['version'], ENT_QUOTES, 'UTF-8'),
            $html
        );
        if (!preg_match('/data-main="([^"]+)"/', $html, $match)) {
            return null;
        }
        return $match[1];
    };

    // 从视图模板中取出序列化后的 RequireJS config 对象。
    $renderRequireConfig = function ($module, array $viewConfig) use ($root) {
        $template = file_get_contents($root . '/app/' . $module . '/view/common/meta.html');
        $rendered = str_replace('{:json_encode($config)}', json_encode($viewConfig), $template);
        if (!preg_match('/config:\s*(\{.*\})\s*\}\s*;/s', $rendered, $match)) {
            return null;
        }
        $decoded = json_decode($match[1], true);
        return is_array($decoded) ? $decoded : null;
    };

    // 构造一次控制器初始化并返回视图赋值与配置输出。
    $runBackend = function ($kind, array $site, array $rocket) {
        \think\facade\Config::reset([
            'site' => $site,
            'rocket' => $rocket,
            'view' => ['tpl_replace_string' => []],
            'upload' => [],
        ]);
        \think\facade\Session::$data = [];
        $module = $kind === 'admin' ? 'admin' : 'tenant';
        $app = new AssetTestApp($module);
        $request = new AssetTestRequest();
        $view = new AssetTestView();
        $class = $kind === 'admin' ? AssetAdminBackend::class : AssetTenantBackend::class;
        $controller = new $class($app, $request, $view);
        $controller->initialize();
        return [
            'viewSite' => $view->assigned['site'] ?? null,
            'viewConfig' => $view->assigned['config'] ?? null,
            'configSets' => \think\facade\Config::$sets,
            'storedSiteVersion' => \think\facade\Config::get('site.version'),
        ];
    };

    $originalVersion = (string)$siteConfig['version'];
    $releaseVersion = (string)$rocketConfig['version'];
    $expectedVersion = $originalVersion . '.' . $releaseVersion;
    $assert($releaseVersion !== '' && $releaseVersion !== $originalVersion, '发布资源版本标记来自本次发布版本且非空');

    foreach (['admin', 'tenant'] as $module) {
        $run = $runBackend($module, $siteConfig, $rocketConfig);
        $viewSite = $run['viewSite'];
        $viewConfig = $run['viewConfig'];
        $assert(is_array($viewSite) && ($viewSite['version'] ?? null) === $expectedVersion,
            $module . ' 视图 site.version 追加本次发布资源版本标记');
        $assert(is_array($viewConfig) && ($viewConfig['site']['version'] ?? null) === $expectedVersion,
            $module . ' RequireJS config.site.version 追加本次发布资源版本标记');
        $assert($run['storedSiteVersion'] === $originalVersion,
            $module . ' 不修改全局 site.version 业务配置');
        $setsSiteVersion = false;
        foreach ($run['configSets'] as $set) {
            if ($set['name'] === 'site' && is_array($set['value']) && array_key_exists('version', $set['value'])) {
                $setsSiteVersion = true;
            }
        }
        $assert(!$setsSiteVersion, $module . ' 不通过 Config::set 改写 site.version');

        $bundle = $module === 'admin' ? 'backend' : 'tenant';
        $entryUrl = is_array($viewSite) ? $renderEntryUrl($module, $viewSite) : null;
        $assert(is_string($entryUrl) && preg_match('/require-' . $bundle . '\.min\.js\?v=([^&"]+)$/', $entryUrl, $entryMatch)
            && rawurldecode($entryMatch[1]) === $expectedVersion && $entryMatch[1] !== $originalVersion,
            $module . ' 生产入口 data-main URL 使用新资源版本');

        $jsConfig = is_array($viewConfig) ? $renderRequireConfig($module, $viewConfig) : null;
        $assert(is_array($jsConfig) && ($jsConfig['site']['version'] ?? null) === $expectedVersion,
            $module . ' 页面内嵌 RequireJS 配置使用新资源版本');
        $requireSource = file_get_contents($root . '/public/assets/js/require-' . $bundle . '.js');
        $assert(strpos($requireSource, 'urlArgs: "v=" + requirejs.s.contexts._.config.config.site.version') !== false,
            $module . ' RequireJS 动态模块版本取自 config.site.version');
        $moduleUrl = 'backend/' . ($module === 'admin' ? 'index' : 'tenant/category') . '.js?v=' . $jsConfig['site']['version'];
        $assert(substr($moduleUrl, strpos($moduleUrl, '?v=') + 3) === $expectedVersion
            && substr($moduleUrl, strpos($moduleUrl, '?v=') + 3) !== $originalVersion,
            $module . ' RequireJS 动态模块 URL 使用新资源版本');
    }

    // 原 site.version 动态更新（例如后台改版本或调试时间戳）仍生效且不累积后缀。
    $dynamicVersion = '2026122712';
    $dynamicSite = $siteConfig;
    $dynamicSite['version'] = $dynamicVersion;
    $dynamicExpected = $dynamicVersion . '.' . $releaseVersion;
    foreach (['admin', 'tenant'] as $module) {
        $run = $runBackend($module, $dynamicSite, $rocketConfig);
        $entryUrl = is_array($run['viewSite']) ? $renderEntryUrl($module, $run['viewSite']) : null;
        $jsConfig = is_array($run['viewConfig']) ? $renderRequireConfig($module, $run['viewConfig']) : null;
        $assert(($run['viewSite']['version'] ?? null) === $dynamicExpected
            && ($jsConfig['site']['version'] ?? null) === $dynamicExpected,
            $module . ' 原 site.version 动态更新保留并统一追加标记');
        $assert(is_string($entryUrl) && strpos($entryUrl, '?v=' . rawurlencode($dynamicExpected)) !== false,
            $module . ' 动态版本更新后入口 URL 随之变更');
        $assert($run['storedSiteVersion'] === $dynamicVersion,
            $module . ' 动态版本更新不改写全局业务配置');
    }

    $failed = 0;
    foreach ($results as [$name, $ok]) {
        echo ($ok ? '[PASS] ' : '[FAIL] ') . $name . PHP_EOL;
        if (!$ok) {
            $failed++;
        }
    }
    echo sprintf('TOTAL: %d, FAILED: %d', count($results), $failed) . PHP_EOL;
    exit($failed > 0 ? 1 : 0);
}
