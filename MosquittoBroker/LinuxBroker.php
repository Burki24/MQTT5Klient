<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker;

use RuntimeException;

require_once __DIR__ . '/Broker.php';

final class LinuxBroker extends Broker
{
    // The first two layers of the official eclipse-mosquitto:2.1.4-alpine image for each architecture.
    private const PACKAGES = [
        'arm64' => [
            'aarch64',
            'b90627b8f4292fd3cb63f0f27f0b11c37f04ba88ef3b78d4948ea0ace18c85e9',
            '0e4b79315da2fcd649ba22d0481aee77ebe7092b8a22ee3de7bb4898c7ffe3d0'
        ],
        'armhf' => [
            'armhf',
            'bbbd9a2247710d6d877faf0dc146019901aef9271f5acb2dfc6fd59a9f3d0916',
            'bb0bcb2072ad62a480dbe91a5db882ba96e4d5f24853808ffddd5d5871d134b8'
        ]
    ];

    private const LIBRARIES = [
        'libbrotlicommon.so.1' => 'libbrotlicommon.so.1.2.1',
        'libbrotlidec.so.1'    => 'libbrotlidec.so.1.2.1',
        'libbrotlienc.so.1'    => 'libbrotlienc.so.1.2.1',
        'libcjson.so.1'        => 'libcjson.so.1.7.19',
        'libffi.so.8'          => 'libffi.so.8.2.0',
        'libgmp.so.10'         => 'libgmp.so.10.5.0',
        'libgnutls.so.30'      => 'libgnutls.so.30.42.0',
        'libhogweed.so.6'      => 'libhogweed.so.6.11',
        'libidn2.so.0'         => 'libidn2.so.0.4.0',
        'libmicrohttpd.so.12'  => 'libmicrohttpd.so.12.62.3',
        'libnettle.so.8'       => 'libnettle.so.8.11',
        'libp11-kit.so.0'      => 'libp11-kit.so.0.4.8',
        'libtasn1.so.6'        => 'libtasn1.so.6.6.5',
        'libunistring.so.5'    => 'libunistring.so.5.2.1',
        'libz.so.1'            => 'libz.so.1.4',
        'libzstd.so.1'         => 'libzstd.so.1.5.7'
    ];

    public function __construct(
        string $directory,
        private readonly string $architecture,
        string $bridges = '[]',
        #[\SensitiveParameter]
        string $bridgeCredentials = '{}'
    ) {
        parent::__construct($directory, $bridges, $bridgeCredentials);
    }

    public static function isSupported(string $platform, string $architecture): bool
    {
        return match ($platform) {
            'Raspberry Pi' => isset(self::PACKAGES[$architecture]),
            'SymBox'       => $architecture === 'arm64',
            default        => false
        };
    }

    public function isRunning(): bool
    {
        return $this->processId() !== null;
    }

    public function stop(): void
    {
        $pid = $this->processId();
        if ($pid === null) {
            return;
        }
        try {
            $this->run(['/bin/kill', '-TERM', $pid], 5, false, '', 'The broker could not be stopped.');
        } catch (RuntimeException $error) {
            if ($this->processId() === $pid) {
                throw $error;
            }
        }
        $deadline = microtime(true) + 6.5;
        do {
            if ($this->processId() !== $pid) {
                @unlink($this->directory . '/broker.pid');
                return;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('The broker could not be stopped.');
    }

    protected function runtimeFiles(): array
    {
        return [...$this->baseFiles(), ...$this->brokerFiles()];
    }

    protected function runtimeName(): string
    {
        return 'runtime-' . $this->architecture;
    }

    protected function prepareDirectory(): void
    {
        $data = $this->directory . '/data';
        if (is_link($data)) {
            throw new RuntimeException('The broker data directory could not be prepared.');
        }
        if (!is_dir($data)) {
            $this->makeDirectory($data);
        }
        if ($this->runsAsRoot()) {
            // The bundled musl runtime also resolves the account against the local passwd file.
            $accounts = @file_get_contents('/etc/passwd');
            if ($accounts === false || preg_match('/^nobody:[^:\r\n]*:([1-9][0-9]*):([1-9][0-9]*):/m', $accounts, $account) !== 1) {
                throw new RuntimeException('The Linux account nobody is unavailable.');
            }
            $uid = (int) $account[1];
            $gid = (int) $account[2];
            if (!@chgrp($this->directory, $gid) || !@chmod($this->directory, 0750)
                || !@chgrp($data, $gid) || !@chown($data, $uid)) {
                throw new RuntimeException('The broker data directory could not be prepared.');
            }
            $database = $this->persistenceFile();
            if (is_link($database) || (file_exists($database) && (
                !is_file($database) || !@lchown($database, $uid) || !@lchgrp($database, $gid)
            ))) {
                throw new RuntimeException('The broker data directory could not be prepared.');
            }
        }
        if (!@chmod($data, 0700)) {
            throw new RuntimeException('The broker data directory could not be prepared.');
        }
        if ($this->hasCredentials()) {
            $this->protectCredentials($this->directory . '/credentials');
        }
        if (file_exists($this->directory . '/mosquitto.conf')) {
            $this->protectConfiguration($this->directory . '/mosquitto.conf');
        }
    }

    protected function extractRuntime(string $work, string $runtime): void
    {
        $this->makeDirectory($runtime);
        $repository = 'library/eclipse-mosquitto';
        $curl = $this->httpsRequest('https://auth.docker.io/token?service=registry.docker.io&scope=repository%3A' . $repository . '%3Apull');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_MAXFILESIZE => 65536]);
        $response = curl_exec($curl);
        $token = is_string($response) ? (json_decode($response, true)['token'] ?? null) : null;
        if (!is_string($token) || preg_match('/\A[A-Za-z0-9._~-]+\z/D', $token) !== 1) {
            throw new RuntimeException('The Mosquitto package registry could not be reached.');
        }

        [, $baseHash, $brokerHash] = self::PACKAGES[$this->architecture];
        foreach ([[$baseHash, $this->baseFiles()], [$brokerHash, $this->brokerFiles()]] as [$hash, $files]) {
            $compressed = $work . '/layer.tar.gz';
            $archive = $work . '/layer.tar';
            $this->download('https://registry-1.docker.io/v2/' . $repository . '/blobs/sha256:' . $hash, $hash, $compressed, ['Authorization: Bearer ' . $token]);
            // The SymOS tar applet is built without gzip support.
            if (!@copy('compress.zlib://' . $compressed, $archive)) {
                throw new RuntimeException('The Linux broker package could not be extracted.');
            }
            $this->run([
                '/bin/tar', '--extract', '--no-same-owner', '--no-same-permissions',
                '--file', $archive, '--directory', $runtime, '--', ...$files
            ], 45, false, '', 'The Linux broker package could not be extracted.');
            if (!@unlink($compressed) || !@unlink($archive)) {
                throw new RuntimeException('The broker files could not be installed.');
            }
        }

        // Only the service account can replace installed code. The broker needs read access after dropping root.
        foreach (['', 'lib', 'usr', 'usr/bin', 'usr/lib', 'usr/sbin', 'usr/share', 'usr/share/licenses', 'usr/share/licenses/mosquitto'] as $part) {
            if (!@chmod($runtime . '/' . $part, 0755)) {
                throw new RuntimeException('The broker files could not be installed.');
            }
        }
        foreach ($this->runtimeFiles() as $file) {
            $path = $runtime . '/' . $file;
            $executable = str_starts_with($file, 'lib/ld-musl-') || str_starts_with($file, 'usr/bin/') || str_starts_with($file, 'usr/sbin/');
            if (!is_link($path) && !@chmod($path, $executable ? 0755 : 0644)) {
                throw new RuntimeException('The broker files could not be installed.');
            }
        }
    }

    protected function brokerCommand(string $runtime): array
    {
        return $this->toolCommand($runtime, 'usr/sbin/mosquitto');
    }

    protected function passwordCommand(string $runtime): array
    {
        return $this->toolCommand($runtime, 'usr/bin/mosquitto_passwd');
    }

    protected function passwordPlugin(): string
    {
        return $this->runtimeName() . '/usr/lib/mosquitto_password_file.so';
    }

    protected function validatePort(int $port): void
    {
        if ($port < 1024 || $port > 65535) {
            throw new RuntimeException('Enter an MQTT port between 1024 and 65535 on Linux.');
        }
    }

    protected function platformConfiguration(): string
    {
        return "persistence_location data/\n" . ($this->runsAsRoot() ? "user nobody\n" : '');
    }

    protected function persistenceFile(): string
    {
        return $this->directory . '/data/mosquitto.db';
    }

    protected function protectCredentials(string $path): void
    {
        $root = $this->runsAsRoot();
        $group = $root ? @filegroup($this->directory) : null;
        if (is_link($path) || !@chmod($path, $root ? 0640 : 0600) || ($root && (!is_int($group) || !@chgrp($path, $group)))) {
            throw new RuntimeException('The MQTT credentials could not be saved.');
        }
    }

    protected function launch(int $port): void
    {
        // A ZIP backup can restore files under the account that extracted it.
        $this->prepareDirectory();
        // The shell records the child PID before returning. All command arguments are passed separately.
        $this->run([
            '/bin/sh', '-c', <<<'SH'
umask 077
"$@" </dev/null >/dev/null 2>&1 &
pid=$!
if ! printf '%s\n' "$pid" > broker.pid; then
    kill -TERM "$pid"
    exit 1
fi
SH,
            'mosquitto-launcher', ...$this->runningCommand()
        ], 5, false, '', 'Mosquitto could not start with the saved configuration.');

        $deadline = microtime(true) + 6;
        do {
            $socket = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $error, 0.15);
            if ($socket !== false) {
                fclose($socket);
                // After a failed bind Mosquitto exits quickly. Verify that our process still exists after the probe.
                usleep(250000);
                if ($this->isRunning()) {
                    return;
                }
            }
            usleep(50000);
        } while ($this->isRunning() && microtime(true) < $deadline);
        throw new RuntimeException('Mosquitto did not open its MQTT listener.');
    }

    private function baseFiles(): array
    {
        $musl = self::PACKAGES[$this->architecture][0];
        return [
            "lib/ld-musl-$musl.so.1", "lib/libc.musl-$musl.so.1",
            'usr/lib/libcrypto.so.3', 'usr/lib/libssl.so.3'
        ];
    }

    private function brokerFiles(): array
    {
        $libraries = [...array_keys(self::LIBRARIES), ...array_values(self::LIBRARIES)];
        if ($this->architecture === 'armhf') {
            $libraries[] = 'libgcc_s.so.1';
        }
        return [
            'usr/sbin/mosquitto', 'usr/bin/mosquitto_passwd', 'usr/lib/mosquitto_password_file.so',
            'usr/share/licenses/mosquitto/edl-v10', 'usr/share/licenses/mosquitto/epl-v20',
            ...array_map(static fn (string $library): string => 'usr/lib/' . $library, $libraries)
        ];
    }

    private function toolCommand(string $runtime, string $executable): array
    {
        $musl = self::PACKAGES[$this->architecture][0];
        return [
            "$runtime/lib/ld-musl-$musl.so.1", '--library-path',
            "$runtime/usr/lib:$runtime/lib", "$runtime/$executable"
        ];
    }

    private function runningCommand(): array
    {
        // Resolve libraries and configuration relative to the already-open working directory.
        // This keeps them accessible after Mosquitto drops root, even if a parent directory is private.
        $runtime = $this->runtimeName();
        $command = $this->brokerCommand($this->directory . '/' . $runtime);
        $command[2] = "$runtime/usr/lib:$runtime/lib";
        return [...$command, '-c', 'mosquitto.conf'];
    }

    private function processId(): ?string
    {
        $pid = trim((string) @file_get_contents($this->directory . '/broker.pid'));
        if (preg_match('/\A[1-9][0-9]*\z/', $pid) !== 1 || (int) $pid < 2) {
            return null;
        }
        $command = @file_get_contents('/proc/' . $pid . '/cmdline');
        // The command includes the absolute path to this instance's broker executable.
        return $command === implode("\0", $this->runningCommand()) . "\0" ? $pid : null;
    }

    private function runsAsRoot(): bool
    {
        $status = @file_get_contents('/proc/self/status');
        if (!is_string($status) || preg_match('/^Uid:\s+\d+\s+(\d+)/m', $status, $matches) !== 1) {
            throw new RuntimeException('The Linux service identity could not be determined.');
        }
        return $matches[1] === '0';
    }
}
