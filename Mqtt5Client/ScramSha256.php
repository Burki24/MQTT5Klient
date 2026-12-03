<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker\Mqtt5;

use RuntimeException;
use SensitiveParameter;

final class ScramSha256
{
    public const METHOD = 'SCRAM-SHA-256';
    private const MAX_ITERATIONS = 1000000;

    public static function start(string $username, #[SensitiveParameter] string $password): array
    {
        if (preg_match('/\A[\x20-\x7e]+\z/', $username) !== 1 || preg_match('/\A[\x20-\x7e]+\z/', $password) !== 1) {
            throw new RuntimeException('SCRAM-SHA-256 requires a username and password with printable ASCII characters.');
        }
        $nonce = bin2hex(random_bytes(24));
        $name = strtr($username, [',' => '=2C', '=' => '=3D']);
        return ['first' => 'n=' . $name . ',r=' . $nonce, 'nonce' => $nonce, 'started' => time()];
    }

    public static function firstMessage(#[SensitiveParameter] array $exchange): string
    {
        return 'n,,' . $exchange['first'];
    }

    public static function answer(#[SensitiveParameter] array $exchange, #[SensitiveParameter] string $challenge, #[SensitiveParameter] string $password): array
    {
        $attributes = self::attributes($challenge);
        $nonce = $attributes['r'] ?? '';
        $saltEncoded = $attributes['s'] ?? '';
        $salt = base64_decode($saltEncoded, true);
        $iterations = $attributes['i'] ?? '';
        if (array_slice(array_keys($attributes), 0, 3) !== ['r', 's', 'i'] || !str_starts_with($nonce, $exchange['nonce'])
            || strlen($nonce) <= strlen($exchange['nonce']) || preg_match('/\A[\x21-\x2b\x2d-\x7e]+\z/', $nonce) !== 1
            || $salt === false || $salt === '' || base64_encode($salt) !== $saltEncoded
            || preg_match('/\A[1-9][0-9]{0,6}\z/', $iterations) !== 1 || (int) $iterations > self::MAX_ITERATIONS) {
            throw new ProtocolError('The broker returned an invalid SCRAM-SHA-256 challenge.');
        }

        $clientFinal = 'c=biws,r=' . $nonce;
        $transcript = $exchange['first'] . ',' . $challenge . ',' . $clientFinal;
        $salted = hash_pbkdf2('sha256', $password, $salt, (int) $iterations, 32, true);
        $clientKey = hash_hmac('sha256', 'Client Key', $salted, true);
        $signature = hash_hmac('sha256', $transcript, hash('sha256', $clientKey, true), true);
        $serverKey = hash_hmac('sha256', 'Server Key', $salted, true);
        return [$clientFinal . ',p=' . base64_encode($clientKey ^ $signature), base64_encode(hash_hmac('sha256', $transcript, $serverKey, true))];
    }

    public static function verify(#[SensitiveParameter] string $expected, #[SensitiveParameter] string $final): void
    {
        $attributes = self::attributes($final);
        if (array_key_first($attributes) !== 'v' || !hash_equals($expected, $attributes['v'])) {
            throw new ProtocolError('The broker did not prove its identity with SCRAM-SHA-256.', 0x80);
        }
    }

    private static function attributes(#[SensitiveParameter] string $data): array
    {
        $attributes = [];
        foreach (explode(',', $data) as $attribute) {
            [$name, $value] = array_pad(explode('=', $attribute, 2), 2, '');
            if (preg_match('/\A[A-Za-z]\z/', $name) !== 1 || $name === 'm' || $value === '' || str_contains($value, "\0") || isset($attributes[$name])) {
                throw new ProtocolError('The broker returned invalid SCRAM-SHA-256 data.');
            }
            $attributes[$name] = $value;
        }
        return $attributes;
    }
}
