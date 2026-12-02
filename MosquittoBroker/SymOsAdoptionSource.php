<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker;

use RuntimeException;

final class SymOsAdoptionSource
{
    public static function inspect(string $kernelDirectory, string $name, int $uid): array
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/D', $name) !== 1) {
            throw new RuntimeException('Enter a folder name inside MosquittoImport.');
        }
        $kernelDirectory = realpath($kernelDirectory);
        if ($kernelDirectory === false) {
            throw new RuntimeException('The SymOS broker source is missing or has unsafe permissions.');
        }
        self::trustedDirectory($kernelDirectory, $uid);
        $imports = $kernelDirectory . '/MosquittoImport';
        $source = "$imports/$name";
        self::trustedDirectory($imports, $uid);
        self::trustedDirectory($source, $uid);
        $config = self::textFile("$source/mosquitto.conf", $uid, 262144);
        $settings = self::parse($config);
        $runtime = "$source/runtime-arm64";
        self::trustedDirectory($runtime, $uid);
        $version = trim(self::textFile("$runtime/version", $uid, 32));
        if (preg_match('/\A2\.1\.(?:0|[1-9][0-9]*)\z/D', $version) !== 1) {
            throw new RuntimeException('SymOS adoption requires a portable Mosquitto 2.1 ARM64 runtime.');
        }

        $files = [
            'lib/ld-musl-aarch64.so.1',
            'usr/bin/mosquitto_passwd',
            'usr/sbin/mosquitto',
            'usr/share/licenses/mosquitto/edl-v10',
            'usr/share/licenses/mosquitto/epl-v20'
        ];
        foreach (['lib', 'usr/lib'] as $folder) {
            self::trustedDirectory("$runtime/$folder", $uid);
            $libraries = glob("$runtime/$folder/*.so*", GLOB_NOSORT);
            if ($libraries === false) {
                throw new RuntimeException('The SymOS broker source is missing or has unsafe permissions.');
            }
            foreach ($libraries as $file) {
                if (preg_match('/\A[A-Za-z0-9_.+-]+\.so(?:\.[A-Za-z0-9_.+-]+)?\z/D', basename($file)) === 1) {
                    $files[] = "$folder/" . basename($file);
                }
            }
        }
        $files = array_unique($files);
        sort($files);
        if (count($files) > 128) {
            throw new RuntimeException('The SymOS broker source is missing or has unsafe permissions.');
        }
        $runtimeFiles = [];
        foreach ($files as $file) {
            $path = realpath("$runtime/$file");
            $hash = self::runtimeHash($runtime, $path, $uid);
            $runtimeFiles[$file] = ['path' => $path, 'hash' => $hash];
        }
        foreach (['lib/ld-musl-aarch64.so.1', 'usr/sbin/mosquitto', 'usr/bin/mosquitto_passwd'] as $tool) {
            $header = @file_get_contents($runtimeFiles[$tool]['path'], false, null, 0, 20);
            if (!is_string($header) || !str_starts_with($header, "\x7fELF\x02\x01") || substr($header, 18, 2) !== "\xb7\x00") {
                throw new RuntimeException('SymOS adoption requires a portable Mosquitto 2.1 ARM64 runtime.');
            }
        }
        if ($settings['credentials'] !== null && !isset($runtimeFiles['usr/lib/mosquitto_password_file.so'])) {
            throw new RuntimeException('The portable SymOS runtime is missing its password file plugin.');
        }
        if (realpath("$source/data") !== "$source/data") {
            throw new RuntimeException('The SymOS broker source is missing or has unsafe permissions.');
        }
        $database = "$source/" . $settings['database'];
        $credentials = $settings['credentials'] === null ? null : "$source/" . $settings['credentials'];
        $snapshot = [
            'version'     => $version, 'mode' => 'Manual', 'port' => $settings['port'], 'allowLan' => $settings['allowLan'],
            'runtime'     => $runtime, 'runtimeFiles' => $runtimeFiles, 'configurationHash' => hash('sha256', $config),
            'database'    => $database, 'databaseHash' => self::dataHash($database),
            'credentials' => $credentials, 'credentialsHash' => $credentials === null ? null : self::dataHash($credentials)
        ];
        if (isset($settings['aclPath'])) {
            $path = $settings['aclPath'];
            $absolute = str_starts_with($path, '/') ? $path : "$source/$path";
            if (!str_starts_with($absolute, "$source/")) {
                throw new RuntimeException('The SymOS broker source is missing or has unsafe permissions.');
            }
            $snapshot['acl'] = TopicAcl::snapshot(self::textFile($absolute, $uid, TopicAcl::MAX_BYTES));
        }
        if (isset($settings['profile'])) {
            $snapshot['profile'] = AdoptionProfile::snapshot($settings['profile'], static function (string $path) use ($source, $uid): string
            {
                $absolute = str_starts_with($path, '/') ? $path : "$source/$path";
                if (!str_starts_with($absolute, "$source/") || realpath($absolute) !== $absolute) {
                    throw new RuntimeException('The SymOS broker source is missing or has unsafe permissions.');
                }
                self::textFile($absolute, $uid, 512 * 1024);
                return $absolute;
            });
        }
        $snapshot['token'] = hash('sha256', serialize($snapshot));
        return $snapshot;
    }

    public static function parse(#[\SensitiveParameter] string $config): array
    {
        [$config, $profile] = AdoptionProfile::split($config);
        $options = [];
        $allowed = [
            'listener', 'protocol', 'allow_anonymous', 'user', 'persistence', 'persistence_location', 'persistence_file',
            'password_file', 'plugin', 'global_plugin', 'plugin_opt_password_file', 'log_dest', 'acl_file', 'per_listener_settings'
        ];
        foreach (explode("\n", $config) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            [$key, $value] = preg_split('/[ \t]+/', $line, 2) + [1 => ''];
            if (!in_array($key, $allowed, true) || isset($options[$key]) || $value === '') {
                throw new RuntimeException('The SymOS broker configuration contains options that cannot be imported.');
            }
            $options[$key] = $value;
        }
        if (preg_match('/\A([0-9]{1,5})[ \t]+(127\.0\.0\.1|0\.0\.0\.0)\z/D', $options['listener'] ?? '', $listener) !== 1
            || (int) $listener[1] < 1024 || (int) $listener[1] > 65535 || ($options['protocol'] ?? 'mqtt') !== 'mqtt') {
            throw new RuntimeException('Adoption requires an IPv4 MQTT listener.');
        }
        if (($options['user'] ?? 'nobody') !== 'nobody'
            || !in_array($options['log_dest'] ?? 'none', ['none', 'stdout', 'stderr'], true)) {
            throw new RuntimeException('The SymOS broker configuration contains options that cannot be imported.');
        }
        $database = $options['persistence_file'] ?? 'mosquitto.db';
        if (($options['persistence'] ?? 'false') !== 'true' || rtrim($options['persistence_location'] ?? '', '/') !== 'data'
            || preg_match('/\A[A-Za-z0-9_][A-Za-z0-9._-]{0,95}\z/D', $database) !== 1) {
            throw new RuntimeException('SymOS adoption requires file persistence in the source data folder.');
        }
        $credentials = $options['password_file'] ?? $options['plugin_opt_password_file'] ?? null;
        $allowLan = $listener[2] === '0.0.0.0';
        $anonymous = $options['allow_anonymous'] ?? 'false';
        $plugin = $options['global_plugin'] ?? $options['plugin'] ?? null;
        if (isset($options['global_plugin'], $options['plugin'])
            || (($plugin !== null) !== isset($options['plugin_opt_password_file']))
            || ($plugin !== null && ($plugin !== 'runtime-arm64/usr/lib/mosquitto_password_file.so' || isset($options['password_file'])))
            || !in_array($anonymous, ['true', 'false'], true)
            || ($anonymous === 'true' && ($allowLan || in_array('0.0.0.0', array_column($profile['listeners'] ?? [], 'address'), true) || $credentials !== null))
            || ($anonymous === 'false' && $credentials === null)
            || ($credentials !== null && preg_match('~\A(?:data/)?[A-Za-z0-9_][A-Za-z0-9._-]{0,95}\z~D', $credentials) !== 1)) {
            throw new RuntimeException('Adoption requires local anonymous access or a standard Mosquitto password file.');
        }
        if ($credentials === "data/$database" || in_array($credentials, ['mosquitto.conf', 'runtime-arm64'], true)) {
            throw new RuntimeException('The SymOS broker configuration contains options that cannot be imported.');
        }
        if (($options['per_listener_settings'] ?? 'false') !== 'false') {
            throw new RuntimeException('Only a broker-wide ACL file can be imported.');
        }
        return ['port' => (int) $listener[1], 'allowLan' => $allowLan, 'database' => "data/$database", 'credentials' => $credentials]
            + ($profile === [] ? [] : ['profile' => $profile]) + (isset($options['acl_file']) ? ['aclPath' => $options['acl_file']] : []);
    }

    private static function trustedDirectory(string $directory, int $uid): void
    {
        if (realpath($directory) !== $directory || !is_dir($directory) || fileowner($directory) !== $uid
            || (fileperms($directory) & 0022) !== 0) {
            throw new RuntimeException('The SymOS broker source is missing or has unsafe permissions.');
        }
    }

    private static function runtimeHash(string $runtime, string|false $path, int $uid): string
    {
        if ($path === false || !str_starts_with($path, $runtime . '/') || !is_file($path)
            || fileowner($path) !== $uid || (fileperms($path) & 0022) !== 0) {
            throw new RuntimeException('The SymOS broker source is missing or has unsafe permissions.');
        }
        for ($parent = dirname($path); $parent !== $runtime; $parent = dirname($parent)) {
            self::trustedDirectory($parent, $uid);
        }
        return self::dataHash($path);
    }

    private static function textFile(string $path, int $uid, int $limit): string
    {
        $text = realpath($path) === $path && is_file($path) && fileowner($path) === $uid && (fileperms($path) & 0022) === 0
            ? @file_get_contents($path, false, null, 0, $limit + 1)
            : false;
        if ($text === false || strlen($text) > $limit) {
            throw new RuntimeException('The SymOS broker source is missing or has unsafe permissions.');
        }
        return $text;
    }

    private static function dataHash(string $path): string
    {
        $hash = realpath($path) === $path && is_file($path) ? @hash_file('sha256', $path) : false;
        if ($hash === false) {
            throw new RuntimeException('The SymOS broker source is missing or has unsafe permissions.');
        }
        return $hash;
    }
}
