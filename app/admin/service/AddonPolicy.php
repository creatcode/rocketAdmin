<?php

namespace app\admin\service;

use InvalidArgumentException;
use PhpZip\ZipFile;

/** 内置功能不再允许由同名插件管理。 */
final class AddonPolicy
{
    /** 统一插件目录、清单和请求使用的名称规则。 */
    public static function allows($name): bool
    {
        return is_string($name) && preg_match('/^[a-zA-Z0-9]+$/D', $name)
            && strcasecmp($name, 'command') !== 0;
    }

    /** 用与安装器相同的解析方式核对包内标识，强制安装也必须检查。 */
    public static function checkPackage(string $file, ?string $expected = null): void
    {
        $zip = new ZipFile();
        try {
            $zip->openFile($file);
            $info = parse_ini_string($zip->getEntryContents('info.ini'), true, INI_SCANNER_TYPED);
            $name = $info['name'] ?? null;
            if (is_int($name)) {
                $name = (string)$name;
            }
            if (!self::allows($name) || ($expected !== null && $name !== $expected)) {
                throw new InvalidArgumentException('插件标识无效、与请求不一致或已由系统内置');
            }
        } finally {
            $zip->close();
        }
    }
}
