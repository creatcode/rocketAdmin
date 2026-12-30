<?php

namespace MemberStatusTest;

/**
 * 测试用令牌驱动：复用真实 MySQL 驱动，附加清理调用记录与失败注入。
 */
class MysqlToken extends \app\common\library\token\driver\Mysql
{
    /** @var array 记录的清理目标ID */
    public static $clearCalls = [];

    /** @var mixed 指定ID返回清理失败 */
    public static $failOnId = null;

    /** @var mixed 指定ID抛出清理异常 */
    public static $throwOnId = null;

    /**
     * 记录并执行指定会员的令牌清理，可按需模拟失败或异常。
     */
    public function clear($user_id)
    {
        self::$clearCalls[] = $user_id;
        if (self::$throwOnId !== null && (string)$user_id === (string)self::$throwOnId) {
            throw new \RuntimeException('模拟令牌清理异常');
        }
        if (self::$failOnId !== null && (string)$user_id === (string)self::$failOnId) {
            return false;
        }
        return parent::clear($user_id);
    }

    /**
     * 重置清理记录与失败注入状态。
     */
    public static function reset()
    {
        self::$clearCalls = [];
        self::$failOnId = null;
        self::$throwOnId = null;
    }
}
