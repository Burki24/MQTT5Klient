<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker;

use RuntimeException;

final class WindowsAdoptionConfiguration
{
    public static function read(#[\SensitiveParameter] string $configuration, string $sourceDirectory): array
    {
        [$configuration, $profile] = AdoptionProfile::split($configuration);
        $options = [];
        $allowed = [
            'listener', 'protocol', 'allow_anonymous', 'persistence', 'persistence_location', 'persistence_file',
            'plugin', 'global_plugin', 'plugin_opt_password_file', 'log_dest', 'acl_file', 'per_listener_settings'
        ];
        foreach (explode("\n", $configuration) as $line) {
            $line = trim($line, " \t\r");
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            [$key, $value] = preg_split('/[ \t]+/', $line, 2) + [1 => ''];
            if (!in_array($key, $allowed, true) || isset($options[$key]) || $value === '') {
                throw new RuntimeException('The Windows broker configuration contains options that cannot be imported.');
            }
            $options[$key] = $value;
        }

        $listener = [];
        if (preg_match('/\A([0-9]{1,5})[ \t]+(127\.0\.0\.1|0\.0\.0\.0)\z/D', $options['listener'] ?? '', $listener) !== 1
            || (int) $listener[1] < 1 || (int) $listener[1] > 65535
            || ($options['protocol'] ?? 'mqtt') !== 'mqtt') {
            throw new RuntimeException('Adoption requires an IPv4 MQTT listener.');
        }
        $allowLan = $listener[2] === '0.0.0.0';
        $login = $options['allow_anonymous'] ?? '';
        $credentials = $options['plugin_opt_password_file'] ?? null;
        $plugin = $options['global_plugin'] ?? $options['plugin'] ?? null;
        if (isset($options['global_plugin'], $options['plugin'])
            || ($login === 'false' && ($credentials === null || $plugin === null))
            || ($login === 'true' && ($allowLan || in_array('0.0.0.0', array_column($profile['listeners'] ?? [], 'address'), true) || $credentials !== null || $plugin !== null))
            || !in_array($login, ['true', 'false'], true)
            || ($plugin !== null && strcasecmp(str_replace('\\', '/', $plugin), $sourceDirectory . '/mosquitto_password_file.dll') !== 0)) {
            throw new RuntimeException('Adoption requires local anonymous access or a standard Mosquitto password file.');
        }
        if (($options['per_listener_settings'] ?? 'false') !== 'false') {
            throw new RuntimeException('Only a broker-wide ACL file can be imported.');
        }
        if (($options['persistence'] ?? null) !== 'true' || !isset($options['persistence_location'])
            || !in_array($options['log_dest'] ?? 'none', ['none', 'stdout', 'stderr'], true)) {
            throw new RuntimeException('Adoption requires standard file persistence and an explicit data directory.');
        }
        $database = $options['persistence_file'] ?? 'mosquitto.db';
        if (preg_match('/\A[A-Za-z0-9_][A-Za-z0-9._-]{0,95}\z/D', $database) !== 1 || str_ends_with($database, '.')) {
            throw new RuntimeException('The Windows broker data path is unsupported.');
        }

        $acl = $options['acl_file'] ?? null;
        if ($acl !== null && preg_match('/\A[A-Za-z]:/', $acl) !== 1) {
            $acl = $sourceDirectory . '/' . $acl;
        }
        return [
            'port'        => (int) $listener[1],
            'allowLan'    => $allowLan,
            'database'    => self::absolutePath(rtrim($options['persistence_location'], '\\/') . '/' . $database),
            'credentials' => $credentials === null ? null : self::absolutePath($credentials)
        ] + ($profile === [] ? [] : ['profile' => $profile]) + ($acl === null ? [] : ['aclPath' => self::absolutePath($acl)]);
    }

    public static function absolutePath(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        if (preg_match('/\A[A-Za-z]:\/[^:\x00-\x1f*?"<>|]+\z/D', $path) !== 1) {
            throw new RuntimeException('The Windows broker data path is unsupported.');
        }
        foreach (explode('/', substr($path, 3)) as $segment) {
            if ($segment === '' || trim($segment, ' .') === '' || rtrim($segment, ' .') !== $segment
                || preg_match('/\A(?:CON|AUX|NUL|PRN|COM[0-9]|LPT[0-9])(?:\.|\z)/iD', $segment) === 1) {
                throw new RuntimeException('The Windows broker data path is unsupported.');
            }
        }
        return $path;
    }
}
