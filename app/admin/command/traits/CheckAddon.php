<?php

namespace app\admin\command\traits;

use app\admin\service\AddonPolicy;
use think\console\Input;
use think\console\Output;

trait CheckAddon
{
    /** 在插件命令加载业务上下文前校验标识和本地安装包。 */
    protected function initialize(Input $input, Output $output)
    {
        parent::initialize($input, $output);
        $name = (string)$input->getOption('name');
        if ($name === '' && $input->getOption('action') === 'refresh') {
            return;
        }
        // 兼容 easyaddons 的 addons/名称 写法，和父命令使用相同的目录分隔符。
        if (stripos($name, 'addons' . DIRECTORY_SEPARATOR) !== false) {
            $name = explode(DIRECTORY_SEPARATOR, $name)[1];
        }
        if (!AddonPolicy::allows($name)) {
            throw new \InvalidArgumentException('插件标识无效或已由系统内置');
        }
        $local = $input->getOption('local');
        if ($local && in_array($input->getOption('action'), ['install', 'upgrade'], true)) {
            AddonPolicy::checkPackage($local, $name);
        }
    }
}
