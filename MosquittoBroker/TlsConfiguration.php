<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker;

use RuntimeException;
use SensitiveParameter;

final class TlsConfiguration
{
    private const LIMIT = 512 * 1024;
    private const FILE_PATTERN = 'tls-[0-9a-f]{64}\.pem';

    public static function import(array $paths, bool $bridge): array
    {
        if (!extension_loaded('openssl')) {
            throw new RuntimeException('TLS setup and verification require the PHP OpenSSL extension.');
        }
        $files = [];
        if ($bridge) {
            $files['ca'] = self::readLocalPem($paths['ca'] ?? null);
            self::checkCertificates($files['ca']);
        }
        $certificate = $paths['certificate'] ?? '';
        $key = $paths['key'] ?? '';
        if (!$bridge || $certificate !== '' || $key !== '') {
            $files['certificate'] = self::readLocalPem($certificate);
            $files['key'] = self::readLocalPem($key);
            self::checkCertificates($files['certificate']);
            $encrypted = preg_match('/-----BEGIN ENCRYPTED PRIVATE KEY-----|^Proc-Type:\h*4,\h*ENCRYPTED/m', $files['key']) === 1;
            $privateKey = $encrypted ? false : @openssl_pkey_get_private($files['key'], '');
            if ($privateKey === false || !@openssl_x509_check_private_key($files['certificate'], $privateKey)) {
                throw new RuntimeException('The TLS certificate must match an unencrypted PEM private key.');
            }
        }
        return $files;
    }

    public static function fileName(string $contents): string
    {
        return 'tls-' . hash('sha256', $contents) . '.pem';
    }

    public static function isFileName(mixed $name): bool
    {
        return is_string($name) && preg_match('~\A' . self::FILE_PATTERN . '\z~D', $name) === 1;
    }

    public static function listener(array $profile, string $directory): string
    {
        $certificate = self::requireFile($profile['certificate'] ?? null, $directory);
        $key = self::requireFile($profile['key'] ?? null, $directory);
        return "certfile $certificate\nkeyfile $key\n";
    }

    public static function bridge(array $profile, string $directory, string $target): string
    {
        if (($profile['target'] ?? null) !== $target) {
            throw new RuntimeException('The TLS settings of a bridge belong to a different target. Import them again for the current target.');
        }
        $ca = self::requireFile($profile['ca'] ?? null, $directory);
        $configuration = "bridge_cafile $ca\nbridge_insecure false\n";
        if (isset($profile['certificate']) || isset($profile['key'])) {
            $certificate = self::requireFile($profile['certificate'] ?? null, $directory);
            $key = self::requireFile($profile['key'] ?? null, $directory);
            $configuration .= "bridge_certfile $certificate\nbridge_keyfile $key\n";
        }
        return $configuration;
    }

    public static function listenerCertificate(string $configuration): ?string
    {
        return preg_match('~^certfile (' . self::FILE_PATTERN . ')\r?$~m', $configuration, $match) === 1 ? $match[1] : null;
    }

    public static function fingerprint(string $file, string $directory): string|false
    {
        if (!extension_loaded('openssl')) {
            return false;
        }
        $file = self::requireFile($file, $directory);
        $certificate = @file_get_contents($directory . '/' . $file, false, null, 0, self::LIMIT);
        return $certificate === false ? false : @openssl_x509_fingerprint($certificate, 'sha256');
    }

    public static function namesInConfiguration(string $configuration): array
    {
        preg_match_all('~^(?:certfile|keyfile|bridge_cafile|bridge_certfile|bridge_keyfile) (' . self::FILE_PATTERN . ')\r?$~m', $configuration, $matches);
        return $matches[1];
    }

    private static function requireFile(mixed $name, string $directory): string
    {
        if (!self::isFileName($name)) {
            throw new RuntimeException('Import the required TLS files before starting Mosquitto.');
        }
        $path = $directory . '/' . $name;
        $hash = is_file($path) && !is_link($path) ? @hash_file('sha256', $path) : false;
        if ($hash === false || $name !== 'tls-' . $hash . '.pem') {
            throw new RuntimeException('A saved TLS file is missing or damaged. Import the TLS files again.');
        }
        return $name;
    }

    private static function readLocalPem(mixed $path): string
    {
        if (!is_string($path) || strlen($path) > 4096 || preg_match('~^(?:/(?!/)|[A-Z]:[/\\\\])~i', $path) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $path) === 1 || !is_file($path)) {
            throw new RuntimeException('Enter the absolute paths of readable PEM files on the Symcon host.');
        }
        $contents = @file_get_contents($path, false, null, 0, self::LIMIT + 1);
        if ($contents === false || $contents === '' || strlen($contents) > self::LIMIT) {
            throw new RuntimeException('Enter the absolute paths of readable PEM files on the Symcon host.');
        }
        return $contents;
    }

    private static function checkCertificates(#[SensitiveParameter] string $contents): void
    {
        preg_match_all('~-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----~s', $contents, $matches);
        if ($matches[0] === [] || count($matches[0]) !== substr_count($contents, '-----BEGIN CERTIFICATE-----')) {
            throw new RuntimeException('Use a valid PEM certificate or certificate chain.');
        }
        foreach ($matches[0] as $certificate) {
            if (@openssl_x509_read($certificate) === false) {
                throw new RuntimeException('Use a valid PEM certificate or certificate chain.');
            }
        }
    }
}
