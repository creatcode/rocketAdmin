<?php

namespace app\tenant\model;

use app\tenant\library\traits\TenantQuery;

use app\tenant\library\AdminAuth;
use think\facade\Event;
use think\Model;

class TenantAdminLog extends Model
{
    use TenantQuery;

    protected $name = 'tenant_log';


    // 开启自动写入时间戳字段
    protected $autoWriteTimestamp = 'int';
    // 定义时间戳字段名
    protected $createTime = 'createtime';
    protected $updateTime = '';
    protected $type = ['createtime' => 'integer'];
    //自定义日志标题
    protected static $title = '';
    //自定义日志内容
    protected static $content = '';
    //忽略的链接正则列表
    protected static $ignoreRegex = [
        '/^(.*)\/(selectpage|index)$/i',
    ];

    protected function base($query)
    {
        $auth = AdminAuth::instance();
        if ($auth->isLogin()) {
            $query->where('shop_id', $auth->shop_id ?? 0);
        }
    }

    public static function setTitle($title)
    {
        self::$title = $title;
    }

    public static function setContent($content)
    {
        self::$content = $content;
    }

    public static function setIgnoreRegex($regex = [])
    {
        $regex = is_array($regex) ? $regex : [$regex];
        self::$ignoreRegex = array_merge(self::$ignoreRegex, $regex);
    }

    /**
     * 记录日志
     * @param string $title   日志标题
     * @param string $content 日志内容
     */
    public static function record($title = '', $content = '')
    {
        $auth = AdminAuth::instance();
        if ($auth->backendlog) {
            $adminId = $auth->backendlog['id'] ?? 0;
            $shopId = $auth->backendlog['shop_id'] ?? 0;
            $username = $auth->backendlog['username'] ?? __('Unknown');
        } else {
            $adminId = $auth->isLogin() ? $auth->id : 0;
            $shopId = $auth->isLogin() ? ($auth->shop_id ?? 0) : 0;
            $username = $auth->isLogin() ? $auth->username : __('Unknown');
        }

        // 设置过滤函数
        request()->filter('trim,strip_tags,htmlspecialchars');

        $controllername = request()->controllerPath;
        $actionname = strtolower(request()->action());
        $path = $controllername . '/' . $actionname;
        if (self::$ignoreRegex) {
            foreach (self::$ignoreRegex as $index => $item) {
                if (preg_match($item, $path)) {
                    return;
                }
            }
        }
        $content = $content ?: self::$content;
        if (!$content) {
            $content = request()->param('') ?: file_get_contents("php://input");
            $content = self::getPureContent($content);
        }
        $title = $title ?: self::$title;
        if (!$title) {
            $title = [];
            $breadcrumb = AdminAuth::instance()->getBreadCrumb($path);
            foreach ($breadcrumb as $k => $v) {
                $title[] = $v['title'];
            }
            $title = implode(' / ', $title);
        }
        self::create([
            'title'     => $title,
            'content'   => !is_scalar($content) ? json_encode($content, JSON_UNESCAPED_UNICODE) : $content,
            'url'       => substr(xss_clean(strip_tags(request()->url())), 0, 1500),
            'shop_id'   => $shopId,
            'admin_id'  => $adminId,
            'username'  => $username,
            'useragent' => substr(request()->server('HTTP_USER_AGENT'), 0, 255),
            'ip'        => xss_clean(strip_tags(request()->ip()))
        ]);
    }

    /**
     * 获取已屏蔽关键信息的数据
     * @param $content
     * @return array
     */
    protected static function getPureContent($content)
    {
        if (!is_array($content)) {
            return $content;
        }
        foreach ($content as $index => &$item) {
            if (preg_match("/(password|salt|token)/i", $index)) {
                $item = "***";
            } else {
                if (is_array($item)) {
                    $item = self::getPureContent($item);
                }
            }
        }
        return $content;
    }

    public function admin()
    {
        return $this->belongsTo('Admin', 'admin_id');
    }
}
