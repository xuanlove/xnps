<?php

namespace Tests\Unit;

use App\Support\AuthKeyPolicy;
use PHPUnit\Framework\TestCase;

class AuthKeyPolicyTest extends TestCase
{
    public function test_accepts_strong_keys(): void
    {
        $this->assertTrue(AuthKeyPolicy::isValid('0123456789abcdef'));
        $this->assertTrue(AuthKeyPolicy::isValid('Kq9vX2mN8sP4tR7w'));
        $this->assertTrue(AuthKeyPolicy::isValid('a-very-long-random-auth-key-2026'));
    }

    public function test_rejects_empty_short_weak_and_control_chars(): void
    {
        foreach ([
            '',
            'short',
            '123456789012345',
            '0123456789abcdef ',
            "0123456789abcde\n",
            'test',
            'test-auth-key',
            'xnps-docker-dev-key',
            '1234567812345678',
            'aaaaaaaaaaaaaaaa',
            'abababababababab',
        ] as $key) {
            $this->assertFalse(AuthKeyPolicy::isValid($key), "key should be rejected: {$key}");
            $this->assertNotNull(AuthKeyPolicy::error($key));
        }
    }
}
