<?php

namespace app\common\service;

use RuntimeException;

/** 只清理框架生成的模板与文件缓存，保留会话和其他业务文件。 */
final class RuntimeCache
{
    /** 遍历多应用各自的运行目录，不跨越自定义存储边界。 */
    public static function clear(bool $content, bool $templates): void
    {
        $store = (array)config('cache.stores.' . config('cache.default'));
        if ($content && (strtolower($store['type'] ?? '') !== 'file' || !empty($store['path'])
            || !empty($store['prefix']) || ($store['hash_type'] ?? 'md5') !== 'md5')) {
            throw new RuntimeException('自定义缓存存储请通过对应的管理工具清理');
        }
        if ($templates && (config('view.cache_path') || config('view.cache_prefix')
            || ltrim(config('view.cache_suffix') ?? 'php', '.') !== 'php')) {
            throw new RuntimeException('不支持清理自定义模板缓存路径或文件名');
        }
        $project = realpath(app()->getRootPath());
        if ($project === false) {
            throw new RuntimeException('无法确认运行目录');
        }
        $root = $project . DIRECTORY_SEPARATOR . 'runtime';
        if (!self::directory($root)) {
            return;
        }
        foreach (['', 'admin', 'index', 'api', 'tenant'] as $name) {
            $path = $name === '' ? $root : $root . DIRECTORY_SEPARATOR . $name;
            if (!self::directory($path)) {
                continue;
            }
            if ($content) {
                self::clean($path . DIRECTORY_SEPARATOR . 'cache', false, $store['cache_subdir'] ?? true);
            }
            if ($templates) {
                self::clean($path . DIRECTORY_SEPARATOR . 'temp', true, false);
            }
        }
    }

    /** 逐层检查真实路径，拒绝符号链接和目录联接。 */
    private static function directory(string $path): bool
    {
        if (!is_dir($path)) {
            return false;
        }
        if (is_link($path) || realpath($path) !== $path) {
            throw new RuntimeException('缓存目录不在允许的路径内');
        }
        return true;
    }

    /** 匹配框架文件名与文件头，最多进入一层哈希分桶。 */
    private static function clean(string $path, bool $template, bool $buckets, int $length = 32): void
    {
        if (!self::directory($path)) {
            return;
        }
        foreach (new \FilesystemIterator($path) as $file) {
            if ($file->isLink()) {
                continue;
            }
            $name = $file->getFilename();
            $target = $file->getPathname();
            if ($buckets) {
                if (preg_match('/^[a-f0-9]{2}$/D', $name)) {
                    self::clean($target, false, false, 30);
                }
                continue;
            }
            if (!preg_match('/^[a-f0-9]{' . $length . '}\.php$/D', $name) || !$file->isFile()) {
                continue;
            }
            $start = @file_get_contents($target, false, null, 0, 40);
            if ($start === false && is_file($target)) {
                throw new RuntimeException('无法检查缓存文件');
            }
            $pattern = $template ? '~^<\?php /\*a:\d+:\{~' : '~^<\?php\n//\d{12}\n exit\(\);\?>~';
            if (preg_match($pattern, (string)$start) && !@unlink($target) && is_file($target)) {
                throw new RuntimeException('清理缓存文件失败');
            }
        }
    }
}
