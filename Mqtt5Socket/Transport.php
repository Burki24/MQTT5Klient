<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker\Mqtt5;

use RuntimeException;
use SensitiveParameter;

final class Transport
{
    private const FAILURE = 'The MQTT transport could not be started.';

    public static function start(string $address, #[SensitiveParameter] ?array $tls, string $kernelDirectory): array
    {
        $token = bin2hex(random_bytes(32));
        $input = json_encode(['Token' => $token, 'Address' => $address, 'TLS' => $tls], JSON_THROW_ON_ERROR);
        $command = self::command($kernelDirectory);
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $null, 'w']], $pipes, null, null, [
            'bypass_shell' => true, 'create_no_window' => true
        ]);
        if (!is_resource($process)) {
            throw new RuntimeException(self::FAILURE);
        }

        try {
            if (@fwrite($pipes[0], $input) !== strlen($input)) {
                throw new RuntimeException(self::FAILURE);
            }
            fclose($pipes[0]);
            unset($pipes[0]);
            $deadline = hrtime(true) + 1_000_000_000;
            while (proc_get_status($process)['running'] && hrtime(true) < $deadline) {
                usleep(10000);
            }
            if (proc_get_status($process)['running']) {
                throw new RuntimeException(self::FAILURE);
            }
            $port = trim((string) stream_get_contents($pipes[1], 12));
            if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
                throw new RuntimeException(self::FAILURE);
            }
            return ['Port' => (int) $port, 'Token' => $token];
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
    }

    public static function request(#[SensitiveParameter] array $worker, string $path, #[SensitiveParameter] string $body = ''): array
    {
        $context = stream_context_create(['http' => [
            'method'          => 'POST',
            'header'          => ['Authorization: Bearer ' . $worker['Token'], 'Content-Type: application/octet-stream', 'Connection: close'],
            'content'         => $body,
            'protocol_version'=> 1.0,
            'ignore_errors'   => true,
            'follow_location' => 0,
            'timeout'         => 0.35
        ]]);
        $stream = @fopen('http://127.0.0.1:' . $worker['Port'] . $path, 'rb', false, $context);
        if ($stream === false) {
            throw new RuntimeException('The local MQTT transport process stopped responding.');
        }
        try {
            $info = stream_get_meta_data($stream);
            $data = stream_get_contents($stream, Packet::LIMIT + 1);
            if (!preg_match('~^HTTP/1\.[01] ([0-9]{3}) ~', $info['wrapper_data'][0] ?? '', $match) || $data === false
                || strlen($data) > Packet::LIMIT || stream_get_meta_data($stream)['timed_out']) {
                throw new RuntimeException('The local MQTT transport process stopped responding.');
            }
            return [(int) $match[1], $data];
        } finally {
            fclose($stream);
        }
    }

    private static function command(string $kernelDirectory): array
    {
        $architecture = strtolower(php_uname('m'));
        if (PHP_OS_FAMILY === 'Windows' && in_array($architecture, ['amd64', 'x86_64'], true)) {
            $binary = __DIR__ . '/runtime/windows-amd64.exe';
            if (is_file($binary)) {
                return [self::windowsCopy($binary, $kernelDirectory)];
            }
        }
        if (PHP_OS_FAMILY === 'Linux') {
            $name = match ($architecture) {
                'x86_64'            => 'linux-amd64',
                'aarch64', 'arm64'  => PHP_INT_SIZE === 8 ? 'linux-arm64' : 'linux-arm',
                'armv7l', 'armv8l'  => 'linux-arm',
                default             => ''
            };
            $binary = __DIR__ . '/runtime/' . $name;
            if ($name !== '' && is_file($binary) && (is_executable($binary) || @chmod($binary, 0755))) {
                // PHP's process launch can inherit open Symcon descriptors on Linux.
                $shell = is_executable('/bin/bash') ? ['/bin/bash', '-p'] : ['/bin/sh'];
                return [...$shell, '-c', <<<'SH'
for entry in /proc/self/fd/*; do
    fd=${entry##*/}
    case "$fd" in
        0|1|2) ;;
        ''|*[!0-9]*) exit 1 ;;
        *) eval "exec $fd>&-" || exit 1 ;;
    esac
done
exec "$@"
SH,
                    'mqtt5-transport', $binary
                ];
            }
        }
        throw new RuntimeException('The MQTT transport executable is unavailable for this platform.');
    }

    private static function windowsCopy(string $binary, string $kernelDirectory): string
    {
        // Windows locks an executable while it runs. Leave the Module Store copy replaceable.
        $directory = rtrim($kernelDirectory, '/\\') . '/cache/Mqtt5Socket';
        $hash = hash_file('sha256', $binary);
        if ($hash === false || (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory))) {
            throw new RuntimeException(self::FAILURE);
        }
        $cached = $directory . '/mqtt5-' . $hash . '.exe';
        if (@hash_file('sha256', $cached) !== $hash) {
            $temporary = $directory . '/.new-' . bin2hex(random_bytes(16));
            try {
                if (!@copy($binary, $temporary) || hash_file('sha256', $temporary) !== $hash) {
                    throw new RuntimeException(self::FAILURE);
                }
                if (!@rename($temporary, $cached) && @hash_file('sha256', $cached) !== $hash) {
                    throw new RuntimeException(self::FAILURE);
                }
            } finally {
                if (is_file($temporary)) {
                    @unlink($temporary);
                }
            }
        }
        foreach (glob($directory . '/mqtt5-*.exe') ?: [] as $older) {
            if ($older !== $cached && preg_match('~^mqtt5-[0-9a-f]{64}\.exe$~', basename($older))) {
                @unlink($older);
            }
        }
        return $cached;
    }
}
