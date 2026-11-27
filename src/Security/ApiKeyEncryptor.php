<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Security;

use InvalidArgumentException;
use UnexpectedValueException;

final class ApiKeyEncryptor
{
    private const VERSION = 'v1:';

    private const KEY_DERIVATION_CONTEXT = 'sylius-gutenbr-plugin/api-key';

    private readonly string $encryptionKey;

    public function __construct(string $applicationSecret)
    {
        if ($applicationSecret === '') {
            throw new InvalidArgumentException('The application secret must not be empty.');
        }

        $this->encryptionKey = hash_hkdf(
            'sha256',
            $applicationSecret,
            \SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
            self::KEY_DERIVATION_CONTEXT,
        );
    }

    public function encrypt(string $plainText): string
    {
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipherText = sodium_crypto_secretbox($plainText, $nonce, $this->encryptionKey);

        return self::VERSION . base64_encode($nonce . $cipherText);
    }

    public function decrypt(string $encryptedValue): string
    {
        if (!str_starts_with($encryptedValue, self::VERSION)) {
            throw new UnexpectedValueException('The encrypted API key has an unsupported format.');
        }

        $payload = base64_decode(substr($encryptedValue, strlen(self::VERSION)), true);
        if ($payload === false || strlen($payload) < \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new UnexpectedValueException('The encrypted API key is invalid.');
        }

        $nonce = substr($payload, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipherText = substr($payload, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plainText = sodium_crypto_secretbox_open($cipherText, $nonce, $this->encryptionKey);

        if ($plainText === false) {
            throw new UnexpectedValueException('The encrypted API key could not be authenticated.');
        }

        return $plainText;
    }
}
