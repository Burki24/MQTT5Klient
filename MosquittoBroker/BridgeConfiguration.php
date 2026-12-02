<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker;

use RuntimeException;

final class BridgeConfiguration
{
    public static function render(
        string $settings,
        #[\SensitiveParameter]
        string $credentials,
        int $listener,
        string $source,
        array $tls = [],
        string $directory = ''
    ): string {
        $routes = json_decode($settings, true);
        $logins = json_decode($credentials, true);
        if (!is_array($routes) || !array_is_list($routes) || !is_array($logins)) {
            throw new RuntimeException('Check the MQTT bridge configuration.');
        }
        $bridges = [];
        foreach ($routes as $route) {
            if (!is_array($route)) {
                throw new RuntimeException('Check the MQTT bridge configuration.');
            }
            $name = self::name($route['Name'] ?? null);
            $target = self::target($route['Host'] ?? null, $route['Port'] ?? null);
            [$host, $port] = explode(':', $target);
            if ((int) $port === $listener && (str_starts_with($host, '127.') || rtrim($host, '.') === 'localhost')) {
                throw new RuntimeException('A bridge cannot target its own broker listener.');
            }
            if (isset($bridges[$name]) && $bridges[$name]['target'] !== $target) {
                throw new RuntimeException('All rules with the same bridge name must use the same target.');
            }
            $direction = $route['Direction'] ?? null;
            $qos = $route['QoS'] ?? null;
            if (!in_array($direction, ['out', 'in', 'both'], true) || !in_array($qos, [0, 1, 2], true)) {
                throw new RuntimeException('Select a valid bridge direction and QoS.');
            }
            $topic = self::topic($route['Topic'] ?? null, false);
            foreach (explode('/', $topic) as $index => $level) {
                if ((str_contains($level, '+') && $level !== '+')
                    || (str_contains($level, '#') && ($level !== '#' || $index !== substr_count($topic, '/')))) {
                    throw new RuntimeException('Enter a valid bridge topic filter or prefix.');
                }
            }
            $local = self::topic($route['LocalPrefix'] ?? '', true);
            $remote = self::topic($route['RemotePrefix'] ?? '', true);
            $rule = "topic $topic $direction $qos";
            if ($local !== '' || $remote !== '') {
                $rule .= ' ' . ($local === '' ? '""' : $local) . ' ' . ($remote === '' ? '""' : $remote);
            }
            $bridges[$name]['target'] = $target;
            $bridges[$name]['rules'][$rule] = true;
        }
        $config = '';
        foreach ($bridges as $name => $bridge) {
            $id = 'symcon-' . substr(hash('sha256', gethostname() . ':' . $source . ':' . $name), 0, 24);
            $config .= "\nconnection $name\naddress {$bridge['target']}\nbridge_protocol_version mqttv50\n"
                . "remote_clientid $id\nstart_type automatic\nrestart_timeout 5\n"
                . "try_private true\nnotifications false\n";
            if (array_key_exists($name, $tls)) {
                if (!is_array($tls[$name])) {
                    throw new RuntimeException('Check the MQTT bridge configuration.');
                }
                $config .= TlsConfiguration::bridge($tls[$name], $directory, $bridge['target']);
            }
            if (($logins[$name]['target'] ?? null) === $bridge['target']) {
                $login = self::login($logins[$name]);
                $config .= "remote_username {$login['username']}\nremote_password {$login['password']}\n";
            }
            $config .= implode("\n", array_keys($bridge['rules'])) . "\n";
        }
        return $config;
    }

    public static function name(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A[A-Za-z][A-Za-z0-9_-]{0,31}\z/D', $value) !== 1) {
            throw new RuntimeException('Use a bridge name starting with a letter and containing up to 32 letters, digits, underscores or hyphens.');
        }
        return $value;
    }

    public static function applied(string $configuration): array
    {
        preg_match_all(
            '~^connection ([A-Za-z][A-Za-z0-9_-]{0,31})\r?\naddress ([a-z0-9.-]+:[0-9]+)\r?\nbridge_protocol_version mqttv(?:50|311|31)\r?\nremote_clientid ([A-Za-z0-9._-]{1,128})(?:\r?\nlocal_clientid ([A-Za-z0-9._-]{1,128}))?\r?$~m',
            $configuration,
            $matches,
            PREG_SET_ORDER
        );
        $bridges = [];
        foreach ($matches as $match) {
            [, $name, $target, $id] = $match;
            $bridges[$match[4] ?? 'local.' . $id] = ['name' => $name, 'target' => $target];
        }
        return $bridges;
    }

    public static function target(mixed $host, mixed $port): string
    {
        if (!is_string($host) || preg_match('/\A[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9.])?\z/iD', $host) !== 1
            || !is_int($port) || $port < 1 || $port > 65535) {
            throw new RuntimeException('Enter a bridge target hostname or IPv4 address and a valid port.');
        }
        return strtolower($host) . ':' . $port;
    }

    public static function login(#[\SensitiveParameter] array $login): array
    {
        $username = $login['username'] ?? null;
        $password = $login['password'] ?? null;
        if (!is_string($username) || !is_string($password)
            || preg_match('/\A[^\s\x00-\x1f\x7f]{1,64}\z/uD', $username) !== 1
            || preg_match('/\A[^\s\x00-\x1f\x7f]{1,128}\z/uD', $password) !== 1) {
            throw new RuntimeException('Enter bridge credentials without spaces or leave both fields empty to remove them.');
        }
        return ['username' => $username, 'password' => $password];
    }

    private static function topic(mixed $value, bool $prefix): string
    {
        if ($prefix && $value === '') {
            return '';
        }
        if (!is_string($value) || preg_match('/\A[^\s"\x00-\x1f\x7f]{1,1024}\z/uD', $value) !== 1
            || ($prefix && strpbrk($value, '#+') !== false)) {
            throw new RuntimeException('Enter a valid bridge topic filter or prefix.');
        }
        return $value;
    }
}
