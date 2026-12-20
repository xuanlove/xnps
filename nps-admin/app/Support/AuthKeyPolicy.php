<?php

namespace App\Support;

/**
 * nps auth_key 安全策略（与 Go 侧 lib/common/authkey.go 保持一致）。
 *
 * 空值/默认弱值会让 /ext 签名可被伪造；注册与 CLI 纳管前必须先校验。
 */
final class AuthKeyPolicy
{
    public const MIN_LENGTH = 16;

    /** 已知默认弱密钥（小写） */
    private const WEAK_KEYS = [
        'test',
        'test-auth-key',
        '123',
        '123456',
        '12345678',
        '1234567890',
        '1234567812345678',
        'password',
        'changeme',
        'xnps-docker-dev-key',
        'xnps-docker-admin',
    ];

    /**
     * 返回错误信息；合法返回 null。
     */
    public static function error(string $key): ?string
    {
        if ($key === '') {
            return 'auth_key 不能为空';
        }
        if (strlen($key) < self::MIN_LENGTH) {
            return 'auth_key 至少需要 '.self::MIN_LENGTH.' 位随机字符';
        }
        if (preg_match('/^[\x21-\x7e]+\z/', $key) !== 1) {
            return 'auth_key 只能包含可见 ASCII 字符（不能含空白或控制字符）';
        }
        if (count(array_unique(str_split($key))) < 8) {
            return 'auth_key 字符多样性不足，请使用随机密钥';
        }
        if (in_array(strtolower($key), self::WEAK_KEYS, true)) {
            return 'auth_key 不能使用已知默认弱值';
        }

        return null;
    }

    public static function isValid(string $key): bool
    {
        return self::error($key) === null;
    }
}
