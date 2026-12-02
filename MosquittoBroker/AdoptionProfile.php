<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker;

use RuntimeException;
use SensitiveParameter;

final class AdoptionProfile
{
    private const ERROR = 'The source listener, TLS or bridge configuration is unsupported.';

    public static function split(#[SensitiveParameter] string $configuration, bool $implicitIpv4 = false): array
    {
        $base = [];
        $listeners = [];
        $bridges = [];
        $current = -1;
        $bridge = null;
        foreach (explode("\n", $configuration) as $line) {
            $line = trim($line, " \r\t");
            if ($line === '' || str_starts_with($line, '#')) {
                $base[] = $line;
                continue;
            }
            [$key, $value] = preg_split('/[ \t]+/', $line, 2) + [1 => ''];
            if ($key === 'listener') {
                if (preg_match('/\A([0-9]{1,5})(?:\h+(127\.0\.0\.1|0\.0\.0\.0))?\z/', $value, $match) !== 1) {
                    throw new RuntimeException(self::ERROR);
                }
                $listeners[] = ['port' => (int) $match[1], 'address' => $match[2] ?? '', 'tls' => [], 'options' => []];
                $current++;
                $bridge = null;
                if ($current === 0) {
                    $base[] = $line;
                }
            } elseif ($key === 'connection') {
                $bridge = BridgeConfiguration::name($value);
                if (isset($bridges[$bridge])) {
                    throw new RuntimeException(self::ERROR);
                }
                $bridges[$bridge] = ['options' => [], 'topics' => [], 'tls' => []];
            } elseif (in_array($key, ['acl_file', 'per_listener_settings'], true)) {
                $base[] = $line;
            } elseif ($bridge !== null) {
                self::bridgeOption($bridges[$bridge], $key, $value);
            } elseif ($current >= 0 && in_array($key, ['certfile', 'keyfile', 'tls_version', 'require_certificate', 'protocol', 'socket_domain'], true)) {
                if (isset($listeners[$current]['options'][$key])) {
                    throw new RuntimeException(self::ERROR);
                }
                $listeners[$current]['options'][$key] = $value;
                if ($current === 0 && in_array($key, ['protocol', 'socket_domain'], true)) {
                    $base[] = $line;
                }
            } else {
                $base[] = $line;
            }
        }
        $ports = [];
        foreach ($listeners as &$listener) {
            $options = $listener['options'];
            if ($listener['port'] < ($implicitIpv4 ? 1024 : 1) || $listener['port'] > 65535 || isset($ports[$listener['port']])
                || ($options['protocol'] ?? 'mqtt') !== 'mqtt' || ($options['socket_domain'] ?? 'ipv4') !== 'ipv4'
                || ($listener['address'] === '' && (!$implicitIpv4 || !isset($options['socket_domain'])))
                || ($options['require_certificate'] ?? 'false') !== 'false'
                || !in_array($options['tls_version'] ?? '', ['', 'tlsv1.2', 'tlsv1.3'], true)
                || (isset($options['certfile']) !== isset($options['keyfile']))
                || (isset($options['tls_version']) && !isset($options['certfile']))) {
                throw new RuntimeException(self::ERROR);
            }
            $ports[$listener['port']] = true;
            $listener['address'] = $listener['address'] ?: '0.0.0.0';
            if (isset($options['certfile'])) {
                $listener['tls'] = ['certificate' => $options['certfile'], 'key' => $options['keyfile']];
                $listener['version'] = $options['tls_version'] ?? '';
            }
            unset($listener['options']);
        }
        unset($listener);
        $ids = [];
        foreach ($bridges as $name => &$bridge) {
            $options = $bridge['options'];
            if (!isset($options['address']) || $bridge['topics'] === [] || (isset($options['remote_username']) !== isset($options['remote_password']))
                || (($bridge['tls'] !== []) && !isset($bridge['tls']['ca']))
                || (isset($bridge['tls']['certificate']) !== isset($bridge['tls']['key']))) {
                throw new RuntimeException(self::ERROR);
            }
            $remote = $options['remote_clientid'] ?? $name . '.' . gethostname();
            $local = $options['local_clientid'] ?? 'local.' . $remote;
            if (isset($ids[$local]) || !self::validIdentifier($remote) || !self::validIdentifier($local)) {
                throw new RuntimeException(self::ERROR);
            }
            $ids[$local] = true;
            [$host, $port] = explode(':', $options['address']);
            if (isset($ports[(int) $port]) && (str_starts_with($host, '127.') || rtrim($host, '.') === 'localhost')) {
                throw new RuntimeException(self::ERROR);
            }
            $bridge['options'] = ['address' => $options['address'], 'bridge_protocol_version' => $options['bridge_protocol_version'] ?? 'mqttv311',
                'remote_clientid'           => $remote, 'local_clientid' => $local] + $options;
        }
        unset($bridge);
        $extended = count($listeners) > 1 || ($listeners[0]['tls'] ?? []) !== [] || $bridges !== [];
        return [implode("\n", $base), $extended ? ['listeners' => $listeners, 'bridges' => $bridges] : []];
    }

    public static function mapTls(#[SensitiveParameter] array $profile, callable $map): array
    {
        foreach (['listeners', 'bridges'] as $group) {
            foreach ($profile[$group] as &$entry) {
                if ($entry['tls'] !== []) {
                    $entry['tls'] = $map($entry['tls'], $group === 'bridges');
                }
            }
            unset($entry);
        }
        return $profile;
    }

    public static function snapshot(#[SensitiveParameter] array $profile, callable $resolve): array
    {
        return self::mapTls($profile, static function (array $paths, bool $bridge) use ($resolve): array
        {
            $paths = array_map($resolve, $paths);
            return ['paths' => $paths, 'files' => array_map(TlsConfiguration::fileName(...), TlsConfiguration::import($paths, $bridge))];
        });
    }

    public static function listenerAddresses(array $source): array
    {
        $listeners = $source['profile']['listeners'] ?? [['port' => $source['port'], 'address' => $source['allowLan'] ? '0.0.0.0' : '127.0.0.1']];
        $addresses = array_map(static fn (array $listener): string => $listener['address'] . ':' . $listener['port'], $listeners);
        sort($addresses);
        return $addresses;
    }

    public static function renderBridges(#[SensitiveParameter] array $bridges, string $directory): string
    {
        $config = '';
        foreach ($bridges as $name => $bridge) {
            $config .= "\nconnection $name\n";
            foreach ($bridge['options'] as $key => $value) {
                if ($key === 'bridge_insecure' && $bridge['tls'] !== []) {
                    continue;
                }
                $config .= "$key $value\n";
            }
            if ($bridge['tls'] !== []) {
                $target = $bridge['options']['address'];
                $config .= TlsConfiguration::bridge($bridge['tls'] + ['target' => $target], $directory, $target);
            }
            foreach ($bridge['topics'] as $topic) {
                $config .= "topic $topic\n";
            }
        }
        return $config;
    }

    private static function bridgeOption(#[SensitiveParameter] array &$bridge, string $key, #[SensitiveParameter] string $value): void
    {
        if ($value === '' || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value) === 1) {
            throw new RuntimeException(self::ERROR);
        }
        if ($key === 'topic') {
            if (preg_match('/\A(?:""|[^\s"\x00-\x1f]+)(?:\h+(?:in|out|both)(?:\h+[012](?:\h+(?:""|[^\s"\x00-\x1f]+)(?:\h+(?:""|[^\s"\x00-\x1f]+))?)?)?)?\z/D', $value) !== 1) {
                throw new RuntimeException(self::ERROR);
            }
            $bridge['topics'][] = $value;
            return;
        }
        if (isset($bridge['options'][$key]) || isset($bridge['tls'][$key])) {
            throw new RuntimeException(self::ERROR);
        }
        $files = ['bridge_cafile' => 'ca', 'bridge_certfile' => 'certificate', 'bridge_keyfile' => 'key'];
        if (isset($files[$key])) {
            if (isset($bridge['tls'][$files[$key]])) {
                throw new RuntimeException(self::ERROR);
            }
            $bridge['tls'][$files[$key]] = $value;
            return;
        }
        $valid = match ($key) {
            'address'                           => preg_match('/\A([A-Za-z0-9.-]+)(?::([0-9]{1,5}))?\z/D', $value, $address) === 1,
            'bridge_protocol_version'           => in_array($value, ['mqttv31', 'mqttv311', 'mqttv50'], true),
            'remote_clientid', 'local_clientid' => self::validIdentifier($value),
            'cleansession', 'local_cleansession', 'try_private', 'notifications', 'notifications_local_only', 'bridge_attempt_unsubscribe',
            'bridge_outgoing_retain'                          => in_array($value, ['true', 'false'], true),
            'bridge_insecure'                                 => $value === 'false',
            'bridge_tls_version'                              => in_array($value, ['tlsv1.2', 'tlsv1.3'], true),
            'start_type'                                      => in_array($value, ['automatic', 'lazy', 'once'], true),
            'restart_timeout'                                 => preg_match('/\A[0-9]{1,4}(?: [0-9]{1,4})?\z/', $value) === 1,
            'keepalive_interval', 'idle_timeout', 'threshold' => preg_match('/\A[0-9]{1,5}\z/', $value) === 1,
            'notification_topic'                              => preg_match('/\A[^\s#+]+\z/u', $value) === 1,
            'remote_username', 'remote_password'              => preg_match('/\A[^\s]{1,128}\z/u', $value) === 1,
            default                                           => false
        };
        if (!$valid) {
            throw new RuntimeException(self::ERROR);
        }
        $bridge['options'][$key] = $key === 'address' ? BridgeConfiguration::target($address[1], (int) ($address[2] ?? 1883)) : $value;
    }

    private static function validIdentifier(string $value): bool
    {
        return preg_match('/\A[A-Za-z0-9._-]{1,128}\z/D', $value) === 1;
    }
}
