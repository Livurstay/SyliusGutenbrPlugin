<?php

declare(strict_types=1);

namespace Tests\SyliusGutenbrPlugin\Security;

use PHPUnit\Framework\TestCase;
use SyliusGutenbrPlugin\Security\ApiKeyEncryptor;
use UnexpectedValueException;

final class ApiKeyEncryptorTest extends TestCase
{
    public function testEncryptsAndDecryptsApiKey(): void
    {
        $encryptor = new ApiKeyEncryptor('test-application-secret');
        $encrypted = $encryptor->encrypt('secret-api-key');

        self::assertNotSame('secret-api-key', $encrypted);
        self::assertSame('secret-api-key', $encryptor->decrypt($encrypted));
    }

    public function testUsesAUniqueNonceForEachEncryption(): void
    {
        $encryptor = new ApiKeyEncryptor('test-application-secret');

        self::assertNotSame($encryptor->encrypt('same-key'), $encryptor->encrypt('same-key'));
    }

    public function testRejectsTamperedCipherText(): void
    {
        $encryptor = new ApiKeyEncryptor('test-application-secret');
        $encrypted = $encryptor->encrypt('secret-api-key');
        $payload = base64_decode(substr($encrypted, 3), true);
        self::assertIsString($payload);
        $lastByte = strlen($payload) - 1;
        $payload[$lastByte] = chr(ord($payload[$lastByte]) ^ 1);

        $this->expectException(UnexpectedValueException::class);
        $encryptor->decrypt('v1:' . base64_encode($payload));
    }

    public function testRejectsDecryptionWithAnotherApplicationSecret(): void
    {
        $encrypted = (new ApiKeyEncryptor('first-application-secret'))->encrypt('secret-api-key');

        $this->expectException(UnexpectedValueException::class);
        (new ApiKeyEncryptor('another-application-secret'))->decrypt($encrypted);
    }
}
