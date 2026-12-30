<?php
/**
 * 拦截测试进程内的响应头读写，供 CLI 会话并发测试断言 raw header() 结果。
 */
namespace app\common\middleware {
    function header($header, $replace = true, $responseCode = 0)
    {
        \TestHeaderStore::set($header, $replace);
    }

    function header_remove($name = null)
    {
        \TestHeaderStore::remove($name);
    }

    function headers_list()
    {
        return \TestHeaderStore::list();
    }

    function headers_sent()
    {
        return false;
    }
}

namespace app\admin\controller\system {
    function header($header, $replace = true, $responseCode = 0)
    {
        \TestHeaderStore::set($header, $replace);
    }

    function header_remove($name = null)
    {
        \TestHeaderStore::remove($name);
    }

    function headers_list()
    {
        return \TestHeaderStore::list();
    }

    function headers_sent()
    {
        return false;
    }
}

namespace {
    class TestHeaderStore
    {
        private static $headers = [];

        /** 清空当前模拟请求已设置的响应头。 */
        public static function reset(): void
        {
            self::$headers = [];
        }

        /** 模拟 PHP header() 的覆盖写入行为。 */
        public static function set(string $header, bool $replace = true): void
        {
            $position = strpos($header, ':');
            if ($position === false) {
                return;
            }
            $name = trim(substr($header, 0, $position));
            $key = strtolower($name);
            if (!$replace && isset(self::$headers[$key])) {
                return;
            }
            self::$headers[$key] = ['name' => $name, 'value' => trim(substr($header, $position + 1))];
        }

        /** 模拟 PHP header_remove() 的删除行为。 */
        public static function remove($name = null): void
        {
            if ($name === null) {
                self::$headers = [];
                return;
            }
            unset(self::$headers[strtolower((string)$name)]);
        }

        /** 返回与 headers_list() 相同形态的响应头列表。 */
        public static function list(): array
        {
            $list = [];
            foreach (self::$headers as $header) {
                $list[] = $header['name'] . ':' . $header['value'];
            }
            return $list;
        }

        /** 返回小写头名到值的映射，便于断言响应头。 */
        public static function all(): array
        {
            $all = [];
            foreach (self::$headers as $key => $header) {
                $all[$key] = $header['value'];
            }
            return $all;
        }
    }
}
