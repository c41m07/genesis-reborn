<?php

declare(strict_types=1);

namespace App\Service\Operations\Failure;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class FailureCipher
{
    private string $key;

    public function __construct(#[Autowire('%kernel.secret%')] #[\SensitiveParameter] string $secret)
    {
        if ($secret === '') {
            throw new \LogicException('Clé du registre absente.');
        }
        $this->key = hash_hkdf('sha256', $secret, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'genesis-failed-messages-v1');
    }

    public function seal(#[\SensitiveParameter] string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce.sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    public function open(#[\SensitiveParameter] string $sealed): string
    {
        $bytes = base64_decode($sealed, true);
        if ($bytes !== false && strlen($bytes) >= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            $nonce = substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $plain = sodium_crypto_secretbox_open(substr($bytes, strlen($nonce)), $nonce, $this->key);
            if ($plain !== false) {
                return $plain;
            }
        }
        throw new \RuntimeException('Authentification de la copie impossible.');
    }
}
