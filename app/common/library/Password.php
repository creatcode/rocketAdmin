<?php

namespace app\common\library;

use RuntimeException;

final class Password
{
    private const PREFIX = 'bcrypt-sha384:';
    private const OPTIONS = ['cost' => 12];

    public static function hash(string $password): string
    {
        $hash = password_hash(self::bcryptInput($password), PASSWORD_BCRYPT, self::OPTIONS);
        if ($hash === false) {
            throw new RuntimeException('密码哈希生成失败');
        }
        return self::PREFIX . $hash;
    }

    public static function verify($password, ?string $hash, ?string $salt = ''): bool
    {
        if (!is_string($password) || !$hash) {
            return false;
        }
        if (self::isCurrent($hash)) {
            return password_verify(self::bcryptInput($password), substr($hash, strlen(self::PREFIX)));
        }
        return preg_match('/^[a-f0-9]{32}$/D', $hash) && hash_equals($hash, md5(md5($password) . $salt));
    }

    public static function needsRehash(string $hash): bool
    {
        return !self::isCurrent($hash)
            || password_needs_rehash(substr($hash, strlen(self::PREFIX)), PASSWORD_BCRYPT, self::OPTIONS);
    }

    public static function sessionFingerprint(string $hash): string
    {
        // 保持旧摘要对应的会话校验值兼容。新摘要使用完整值，避免算法前缀相同。
        return self::isCurrent($hash) ? $hash : substr($hash, 0, 6);
    }

    private static function isCurrent(string $hash): bool
    {
        return strncmp($hash, self::PREFIX, strlen(self::PREFIX)) === 0;
    }

    private static function bcryptInput(string $password): string
    {
        // bcrypt 只处理前 72 字节。编码后的摘要为 64 个 ASCII 字节，覆盖原密码全部字节。
        return base64_encode(hash('sha384', $password, true));
    }
}
