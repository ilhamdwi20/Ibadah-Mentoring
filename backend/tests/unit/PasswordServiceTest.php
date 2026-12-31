<?php

namespace Tests\Unit;

use App\Libraries\PasswordService;
use Tests\Support\Fase1TestCase;

/**
 * FR-AUTH-07: hashing and temporary password generation.
 *
 * @internal
 */
final class PasswordServiceTest extends Fase1TestCase
{
    public function testHashVerifiesOnlyTheOriginalValue(): void
    {
        $hash = PasswordService::hash('password123');

        $this->assertTrue(PasswordService::verify('password123', $hash));
        $this->assertFalse(PasswordService::verify('password124', $hash));
    }

    public function testAnEmptyHashNeverVerifies(): void
    {
        $this->assertFalse(PasswordService::verify('password123', ''));
    }

    public function testTheSamePasswordProducesDifferentHashes(): void
    {
        $a = PasswordService::hash('password123');
        $b = PasswordService::hash('password123');

        $this->assertNotSame($a, $b);
        $this->assertTrue(PasswordService::verify('password123', $a));
        $this->assertTrue(PasswordService::verify('password123', $b));
    }

    public function testArgon2idIsUsedWhenAvailable(): void
    {
        if (! defined('PASSWORD_ARGON2ID')) {
            $this->markTestSkipped('Argon2id is not available in this runtime.');
        }

        $hash = PasswordService::hash('password123');

        $this->assertStringStartsWith('$argon2id$', $hash);
    }

    public function testTemporaryPasswordIsAtLeastTwelveCharacters(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->assertGreaterThanOrEqual(12, strlen(PasswordService::generateTemporary()));
        }
    }

    public function testTemporaryPasswordsAreNotRepeated(): void
    {
        $generated = [];

        for ($i = 0; $i < 50; $i++) {
            $generated[] = PasswordService::generateTemporary();
        }

        $this->assertCount(50, array_unique($generated));
    }

    public function testTemporaryPasswordAvoidsAmbiguousCharacters(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $value = PasswordService::generateTemporary();

            foreach (['0', 'O', '1', 'l', 'I'] as $ambiguous) {
                $this->assertStringNotContainsString($ambiguous, $value);
            }
        }
    }

    public function testNewPasswordMustBeAtLeastEightCharacters(): void
    {
        $this->assertSame([], PasswordService::validateNewPassword('12345678'));
        $this->assertNotEmpty(PasswordService::validateNewPassword('1234567'));
        $this->assertNotEmpty(PasswordService::validateNewPassword(''));
    }

    public function testAnOverlongPasswordIsRejected(): void
    {
        $this->assertNotEmpty(PasswordService::validateNewPassword(str_repeat('a', 201)));
    }
}
