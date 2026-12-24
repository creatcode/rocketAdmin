<?php

namespace app\common\middleware;

use think\Request;

class LoadLangPack extends \think\middleware\LoadLangPack
{
    /** 忽略非字符串语言来源，保留原参数供控制器返回格式化错误。 */
    protected function detect(Request $request): string
    {
        $value = $request->get($this->config['detect_var'])
            ?: $request->header($this->config['header_var'])
            ?: $request->cookie($this->config['cookie_var'])
            ?: $request->server('HTTP_ACCEPT_LANGUAGE');
        return $value && !is_string($value) ? $this->lang->getLangSet() : parent::detect($request);
    }
}
