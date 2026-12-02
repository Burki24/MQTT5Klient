<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker;

use RuntimeException;

final class RaspberryPiAdoptionConfiguration
{
    public const MAIN = '/etc/mosquitto/mosquitto.conf';
    public const INCLUDES = '/etc/mosquitto/conf.d';

    public static function read(): array
    {
        $main = self::readFile(self::MAIN);
        $includes = [];
        if (preg_match('/^\h*include_dir\h+\/etc\/mosquitto\/conf\.d\/?\h*\r?$/m', $main) === 1) {
            if (realpath(self::INCLUDES) !== self::INCLUDES || !is_readable(self::INCLUDES)) {
                throw new RuntimeException('The Raspberry Pi broker configuration could not be read.');
            }
            $files = glob(self::INCLUDES . '/*.conf');
            if ($files === false || count($files) > 32) {
                throw new RuntimeException('The Raspberry Pi broker configuration could not be read.');
            }
            foreach ($files as $file) {
                $includes[$file] = self::readFile($file);
            }
        }
        return self::parse($main, $includes) + ['configurationHash' => hash('sha256', serialize([$main, $includes]))];
    }

    public static function parse(#[\SensitiveParameter] string $main, #[\SensitiveParameter] array $includes): array
    {
        foreach ($includes as $included) {
            if (preg_match('/^\h*include_dir\h/m', $included) === 1) {
                throw new RuntimeException('The Raspberry Pi broker configuration contains options that cannot be imported.');
            }
        }
        [$combined, $profile] = AdoptionProfile::split(implode("\n", [$main, ...array_values($includes)]), true);
        $options = [];
        $allowed = [
            'listener', 'protocol', 'socket_domain', 'allow_anonymous', 'password_file',
            'persistence', 'persistence_location', 'persistence_file', 'pid_file', 'log_dest', 'include_dir', 'acl_file', 'per_listener_settings'
        ];
        foreach (explode("\n", $combined) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            [$key, $value] = preg_split('/[ \t]+/', $line, 2) + [1 => ''];
            if (!in_array($key, $allowed, true) || isset($options[$key]) || $value === ''
                || ($key === 'include_dir' && rtrim($value, '/') !== self::INCLUDES)) {
                throw new RuntimeException('The Raspberry Pi broker configuration contains options that cannot be imported.');
            }
            $options[$key] = $value;
        }
        if ((!isset($options['include_dir']) && $includes !== [])
            || !in_array($options['pid_file'] ?? '', ['', '/run/mosquitto/mosquitto.pid', '/var/run/mosquitto/mosquitto.pid'], true)
            || !in_array($options['log_dest'] ?? 'none', ['none', 'stdout', 'stderr', 'syslog', 'file /var/log/mosquitto/mosquitto.log'], true)) {
            throw new RuntimeException('The Raspberry Pi broker configuration contains options that cannot be imported.');
        }
        if (preg_match('/\A([0-9]{1,5})(?:\h+(127\.0\.0\.1|0\.0\.0\.0))?\z/D', $options['listener'] ?? '', $listener) !== 1
            || (int) $listener[1] < 1024 || (int) $listener[1] > 65535
            || ($options['protocol'] ?? 'mqtt') !== 'mqtt'
            || (isset($options['socket_domain']) && $options['socket_domain'] !== 'ipv4')
            || (!isset($listener[2]) && !isset($options['socket_domain']))) {
            throw new RuntimeException('Adoption requires an IPv4 MQTT listener.');
        }
        $allowLan = ($listener[2] ?? '0.0.0.0') === '0.0.0.0';
        $credentials = $options['password_file'] ?? null;
        $login = $options['allow_anonymous'] ?? 'false';
        if (!in_array($login, ['true', 'false'], true) || ($login === 'false' && $credentials === null)
            || ($login === 'true' && ($allowLan || in_array('0.0.0.0', array_column($profile['listeners'] ?? [], 'address'), true) || $credentials !== null))) {
            throw new RuntimeException('Adoption requires local anonymous access or a standard Mosquitto password file.');
        }
        $directory = rtrim($options['persistence_location'] ?? '', '/');
        $database = $options['persistence_file'] ?? 'mosquitto.db';
        if (($options['persistence'] ?? null) !== 'true' || $directory !== '/var/lib/mosquitto'
            || preg_match('/\A[A-Za-z0-9_][A-Za-z0-9._-]{0,95}\z/D', $database) !== 1) {
            throw new RuntimeException('Adoption requires file persistence in /var/lib/mosquitto.');
        }
        if ($credentials !== null && preg_match('~\A/etc/mosquitto/(?:conf\.d/)?[A-Za-z0-9_-][A-Za-z0-9._-]*\z~D', $credentials) !== 1) {
            throw new RuntimeException('The Raspberry Pi broker password file must be inside /etc/mosquitto.');
        }
        if (($options['per_listener_settings'] ?? 'false') !== 'false') {
            throw new RuntimeException('Only a broker-wide ACL file can be imported.');
        }
        return [
            'port'        => (int) $listener[1],
            'allowLan'    => $allowLan,
            'database'    => "$directory/$database",
            'credentials' => $credentials
        ] + ($profile === [] ? [] : ['profile' => $profile]) + (isset($options['acl_file']) ? ['aclPath' => $options['acl_file']] : []);
    }

    private static function readFile(string $path): string
    {
        $content = realpath($path) === $path && is_file($path) ? @file_get_contents($path, false, null, 0, 262145) : false;
        if ($content === false || strlen($content) > 262144) {
            throw new RuntimeException('The Raspberry Pi broker configuration could not be read.');
        }
        return $content;
    }
}
