<?php

namespace app\common\service;

use app\admin\command\Addon;
use app\admin\tenantcommand\Addon as TenantAddon;
use creatcode\easyaddons\addons\command\AddonCommand;
use creatcode\easyaddons\addons\command\TenantAddonCommand;
use think\facade\Cache;
use think\facade\Config;
use think\facade\Event;

/** 由应用先注册子类，框架发现父服务时会复用此实例。 */
class AddonService extends \creatcode\easyaddons\AddonService
{
    /** 发送事件取首个非空结果，其余钩子沿用 easyaddons 的引用参数传递。 */
    protected function addon_event()
    {
        $hooks = Config::get('app.app_debug') ? [] : Cache::get('hooks', []);
        if (!$hooks) {
            $hooks = (array)Config::get('addons.hooks', []);
            foreach ($hooks as $event => $values) {
                $names = is_string($values) ? explode(',', $values) : (array)$values;
                $names = array_filter($names, 'is_scalar');
                $hooks[$event] = array_unique(array_filter(array_map('trim', $names)));
            }
            Cache::set('hooks', $hooks);
        }

        foreach ($hooks as $event => $names) {
            $method = parse_name($event, 1, false);
            $classes = [];
            foreach ((array)$names as $name) {
                $class = get_addon_class($name);
                if ($class && method_exists($class, $method)) {
                    $classes[] = $class;
                }
            }
            if (!$classes) {
                continue;
            }
            $delivery = in_array($event, ['sms_send', 'ems_send', 'sms_notice', 'ems_notice'], true);
            Event::listen($event, static function ($params = null) use ($classes, $method, $delivery) {
                foreach ($classes as $class) {
                    $result = app($class)->$method($params);
                    if ($delivery && $result !== null) {
                        return $result;
                    }
                }
                // 没有发送方确认成功时，不能把验证码模型或通知参数当成成功结果。
                return $delivery ? false : $params;
            });
        }
        if (isset($hooks['app_init'])) {
            Event::trigger('app_init', app());
        }
    }

    /** 两个插件管理入口共用内置名称检查，其他指令仍按插件原样注册。 */
    protected function commands($commands)
    {
        $overrides = [
            AddonCommand::class       => Addon::class,
            TenantAddonCommand::class => TenantAddon::class,
        ];
        foreach ($commands as $key => $command) {
            $commands[$key] = $overrides[$command] ?? $command;
        }
        parent::commands($commands);
    }
}
