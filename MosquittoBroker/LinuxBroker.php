<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker;

use RuntimeException;
use Throwable;

require_once __DIR__ . '/Broker.php';
require_once __DIR__ . '/RaspberryPiAdoptionConfiguration.php';
require_once __DIR__ . '/SymOsAdoptionSource.php';

final class LinuxBroker extends Broker
{
    private const SYSTEMD_UNIT = 'mosquitto.service';
    private const DISTRIBUTION_TOOLS = ['usr/sbin/mosquitto', 'usr/bin/mosquitto_passwd'];
    private const PORTABLE_DIRECTORIES = ['', 'lib', 'usr', 'usr/bin', 'usr/lib', 'usr/sbin', 'usr/share', 'usr/share/licenses', 'usr/share/licenses/mosquitto'];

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
        string $bridgeCredentials = '{}',
        private readonly string $platform = '',
        array $tls = [],
        ?string $topicRules = null,
        bool $useAdoptedProfile = true,
        bool $useAdoptedTopicAcl = true
    ) {
        parent::__construct($directory, $bridges, $bridgeCredentials, $tls, $topicRules, $useAdoptedProfile, $useAdoptedTopicAcl);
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

    public function supportsAdoption(): bool
    {
        return in_array($this->platform, ['Raspberry Pi', 'SymBox'], true);
    }

    public function adoptsPortableBroker(): bool
    {
        return $this->platform === 'SymBox';
    }

    public function inspectAdoption(string $sourceName = ''): array
    {
        if (!$this->adoptionAvailable()) {
            throw new RuntimeException('Adoption requires a fresh Mosquitto Broker instance.');
        }
        if ($this->adoptsPortableBroker()) {
            return SymOsAdoptionSource::inspect(dirname($this->directory, 2), $sourceName, $this->serviceUid());
        }
        if (!$this->supportsAdoption() || !$this->runsAsRoot()) {
            throw new RuntimeException('Raspberry Pi broker adoption requires a Symcon service running as root.');
        }
        $service = $this->sourceService();
        if (($service['LoadState'] ?? '') !== 'loaded'
            || !in_array($service['FragmentPath'] ?? '', ['/lib/systemd/system/mosquitto.service', '/usr/lib/systemd/system/mosquitto.service'], true)
            || ($service['DropInPaths'] ?? null) !== ''
            || preg_match('~\bargv\[\]=/usr/sbin/mosquitto -c /etc/mosquitto/mosquitto\.conf\s*;~D', $service['ExecStart'] ?? '') !== 1
            || !in_array($service['UnitFileState'] ?? '', ['enabled', 'disabled'], true)
            || !in_array($service['ActiveState'] ?? '', ['active', 'inactive'], true)) {
            throw new RuntimeException('No supported Raspberry Pi Mosquitto service was found.');
        }
        foreach (self::DISTRIBUTION_TOOLS as $file) {
            $this->verifyDistributionTool('/' . $file);
        }
        $settings = RaspberryPiAdoptionConfiguration::read();
        if (isset($settings['aclPath'])) {
            $path = $settings['aclPath'];
            if (!str_starts_with($path, '/etc/mosquitto/') || realpath($path) !== $path) {
                throw new RuntimeException('The source ACL file must be inside /etc/mosquitto.');
            }
            $settings['acl'] = TopicAcl::read($path);
        }
        if (isset($settings['profile'])) {
            $settings['profile'] = AdoptionProfile::snapshot($settings['profile'], static function (string $path): string
            {
                if (!str_starts_with($path, '/etc/mosquitto/') || realpath($path) !== $path) {
                    throw new RuntimeException('Enter the absolute paths of readable PEM files on the Symcon host.');
                }
                return $path;
            });
        }
        $this->validateSourceData($settings);
        if ($service['ActiveState'] === 'active') {
            $this->checkDistributionListener($service['MainPID'] ?? '', $settings);
        }
        $package = $this->run([
            '/usr/bin/dpkg-query', '--show', '--showformat=${db:Status-Status}\n${Version}\n', 'mosquitto'
        ], 10, true, '', 'The Raspberry Pi broker version could not be determined.', '/');
        if (preg_match('/\Ainstalled\n(?:\d+:)?(2\.0\.\d+)(?:[-+~][^\r\n]+)?\z/D', $package, $version) !== 1) {
            throw new RuntimeException('Adoption requires the Raspberry Pi OS Mosquitto 2.0 package.');
        }
        $source = $settings + [
            'version'    => $version[1],
            'mode'       => $service['UnitFileState'] === 'enabled' ? 'Auto' : 'Manual',
            'running'    => $service['ActiveState'] === 'active',
            'fragment'   => $service['FragmentPath'],
            'pid'        => $service['MainPID'] ?? '0',
            'binaryHash' => hash_file('sha256', '/usr/sbin/mosquitto')
        ];
        $source['token'] = hash('sha256', json_encode($source, JSON_THROW_ON_ERROR));
        return $source;
    }

    public function adopt(string $token, int $port, bool $allowLan, bool $autoStart, string $sourceName = ''): void
    {
        if ($this->adoptsPortableBroker()) {
            $this->adoptSymOs($token, $port, $allowLan, $sourceName);
            return;
        }
        $source = $this->inspectAdoption();
        if (!hash_equals($source['token'], $token)) {
            throw new RuntimeException('The Raspberry Pi service has changed. Check it again before adopting it.');
        }
        if ($port !== $source['port'] || $allowLan !== $source['allowLan'] || $autoStart !== ($source['mode'] === 'Auto')) {
            throw new RuntimeException('Save the detected port, network access and autostart before adopting the broker.');
        }
        if (!is_dir($this->directory)) {
            $this->makeDirectory($this->directory);
        }
        $this->prepareDirectory();
        $stage = $this->directory . '/adoption-files';
        $pending = $this->directory . '/adoption-pending.json';
        $this->removeWorkDirectory($stage);
        $this->makeDirectory($stage);
        try {
            foreach (self::DISTRIBUTION_TOOLS as $tool) {
                $this->makeDirectory(dirname("$stage/$tool"));
                $this->copyAdoptedFile('/' . $tool, "$stage/$tool", 0755);
            }
            $this->writeFile($stage . '/version', $source['version']);
            $this->writeFile($stage . '/distribution', '');
            $service = $this->sourceService();
            if (RaspberryPiAdoptionConfiguration::read()['configurationHash'] !== $source['configurationHash']
                || hash_file('sha256', "$stage/usr/sbin/mosquitto") !== $source['binaryHash']
                || ($service['FragmentPath'] ?? '') !== $source['fragment']
                || ($service['DropInPaths'] ?? null) !== ''
                || ($service['UnitFileState'] ?? '') !== ($source['mode'] === 'Auto' ? 'enabled' : 'disabled')
                || ($service['ActiveState'] ?? '') !== ($source['running'] ? 'active' : 'inactive')
                || ($service['MainPID'] ?? '') !== $source['pid']) {
                throw new RuntimeException('The Raspberry Pi service has changed. Check it again before adopting it.');
            }
            // Recovery only needs the original unit identity and state.
            $this->writeFile($pending, json_encode(array_intersect_key($source, array_flip(['mode', 'running', 'fragment'])), JSON_THROW_ON_ERROR));
            $this->saveAdoptionProfile($source);
            clearstatcache(true, $source['database']);
            $previousDatabase = @fileinode($source['database']);
            $this->systemctl(['mask', '--now', self::SYSTEMD_UNIT]);
            $service = $this->sourceService();
            if (($service['LoadState'] ?? '') !== 'masked' || ($service['ActiveState'] ?? '') !== 'inactive') {
                throw new RuntimeException('The original Raspberry Pi Mosquitto service could not be changed.');
            }
            $this->validateSourceData($source);
            $database = @fileinode($source['database']);
            // Mosquitto atomically replaces the database when a persistent service stops.
            if ($source['running'] && ($database === false || $database === $previousDatabase)) {
                throw new RuntimeException('The Raspberry Pi broker did not flush the expected MQTT database.');
            }
            if ($source['running'] || is_file($source['database'])) {
                $this->copyAdoptedFile($source['database'], $this->persistenceFile(), 0600);
            }
            if ($source['credentials'] !== null) {
                $this->copyAdoptedFile($source['credentials'], $this->directory . '/credentials', 0600);
            }
            if (!@rename($stage, $this->directory . '/' . $this->runtimeName())) {
                throw new RuntimeException('The Raspberry Pi broker files could not be imported.');
            }
            $this->start($port, $allowLan);
            $expected = $source['credentials'] === null
                ? 'MQTT connection successful.'
                : 'The MQTT port is reachable, but the broker rejected the login.';
            if ($this->testConnection('', '') !== $expected) {
                throw new RuntimeException('The imported broker did not pass its MQTT connection test.');
            }
            if (!@rename($pending, $this->directory . '/adopted.json')) {
                throw new RuntimeException('The Raspberry Pi broker adoption could not be finalized.');
            }
        } catch (Throwable $error) {
            if ($this->hasPendingAdoption()) {
                $this->recoverAdoption();
            }
            throw $error;
        } finally {
            $this->removeWorkDirectory($stage);
        }
    }

    public function recoverAdoption(): void
    {
        if (!$this->supportsAdoption() || !$this->hasPendingAdoption()) {
            return;
        }
        $pending = $this->directory . '/adoption-pending.json';
        if ($this->adoptsPortableBroker()) {
            if (is_link($pending)) {
                throw new RuntimeException('The SymOS broker source is missing or has unsafe permissions.');
            }
            $this->stop();
            $this->removeAdoptionFiles($pending);
            return;
        }
        try {
            if (is_link($pending)) {
                throw new RuntimeException('An unexpected adoption file was found.');
            }
            $source = json_decode(file_get_contents($pending), true, 512, JSON_THROW_ON_ERROR);
            $this->stop();
            $unit = '/etc/systemd/system/' . self::SYSTEMD_UNIT;
            if (is_link($unit) && readlink($unit) === '/dev/null') {
                $this->systemctl(['unmask', self::SYSTEMD_UNIT]);
            }
            if (($this->sourceService()['FragmentPath'] ?? '') !== $source['fragment']) {
                throw new RuntimeException('The Raspberry Pi service has changed. Check it again before adopting it.');
            }
            $this->systemctl([$source['mode'] === 'Auto' ? 'enable' : 'disable', self::SYSTEMD_UNIT]);
            if ($source['running']) {
                $this->systemctl(['start', self::SYSTEMD_UNIT]);
            }
            $this->removeAdoptionFiles($pending);
        } catch (Throwable $error) {
            throw new RuntimeException('The previous Raspberry Pi broker could not be restored after adoption.', 0, $error);
        }
    }

    public function stop(): void
    {
        $pid = $this->processId();
        if ($pid === null) {
            $this->clearBridgeMonitor();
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
                $this->clearBridgeMonitor();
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
        if (file_exists($this->directory . '/bridge-monitor.json')) {
            $this->protectConfiguration($this->directory . '/bridge-monitor.json');
        }
        if (file_exists($this->directory . '/adoption-profile.json')) {
            $this->protectConfiguration($this->directory . '/adoption-profile.json');
        }
        foreach ([...$this->tlsFiles(), ...$this->aclFiles()] as $path) {
            if (!is_file($path)) {
                throw new RuntimeException('The broker configuration could not be protected.');
            }
            $this->protectCredentials($path);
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
        $this->preparePortableDirectories($runtime);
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

    protected function passwordConfiguration(): string
    {
        $runtime = $this->directory . '/' . $this->runtimeName();
        if (is_file($runtime . '/distribution') || (!$this->adoptsPortableBroker() && is_file($this->directory . '/adopted.json'))) {
            // The distribution broker needs password_file, which the managed 2.1 runtime also accepts.
            return "password_file credentials\n";
        }
        return parent::passwordConfiguration();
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
        if ($this->launchBridgeMonitor($this->runningCommand(), true) === null) {
            // Debian's dash only supports single-digit descriptors. BusyBox sh supports the full range.
            $shell = is_executable('/bin/bash') ? ['/bin/bash', '-p'] : ['/bin/sh'];
            // The shell records the child PID before returning. All command arguments are passed separately.
            $this->run([
                ...$shell, '-c', <<<'SH'
umask 077
(
    # Close inherited Symcon handles in the child, including server sockets.
    for entry in /proc/self/fd/*; do
        fd=${entry##*/}
        case "$fd" in
            0|1|2) ;;
            ''|*[!0-9]*) exit 1 ;;
            *) eval "exec $fd>&-" || exit 1 ;;
        esac
    done
    exec "$@"
) </dev/null >/dev/null 2>&1 &
pid=$!
if ! printf '%s\n' "$pid" > broker.pid; then
    kill -TERM "$pid"
    exit 1
fi
SH,
                'mosquitto-launcher', ...$this->runningCommand()
            ], 5, false, '', 'Mosquitto could not start with the saved configuration.');
        }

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

    private function adoptSymOs(string $token, int $port, bool $allowLan, string $sourceName): void
    {
        $source = $this->inspectAdoption($sourceName);
        if (!hash_equals($source['token'], $token)) {
            throw new RuntimeException('The SymOS broker source has changed. Check it again before adopting it.');
        }
        if ($port !== $source['port'] || $allowLan !== $source['allowLan']) {
            throw new RuntimeException('Save the detected port and network access before adopting the SymOS broker.');
        }
        $this->checkPort($port, $allowLan);
        if (!is_dir($this->directory)) {
            $this->makeDirectory($this->directory);
        }
        $this->prepareDirectory();
        $stage = $this->directory . '/adoption-files';
        $pending = $this->directory . '/adoption-pending.json';
        $this->removeWorkDirectory($stage);
        $this->makeDirectory($stage);
        try {
            foreach ($source['runtimeFiles'] as $file => $entry) {
                $path = "$stage/$file";
                if (!is_dir(dirname($path))) {
                    $this->makeDirectory(dirname($path));
                }
                $executable = in_array($file, ['lib/ld-musl-aarch64.so.1', ...self::DISTRIBUTION_TOOLS], true);
                $this->copyAdoptedFile($entry['path'], $path, $executable ? 0755 : 0644, $entry['hash']);
            }
            $this->preparePortableDirectories($stage);
            $help = $this->run([...$this->brokerCommand($stage), '-h'], 10, true, '', 'The portable SymOS broker could not be started.');
            if (preg_match('/^mosquitto version ' . preg_quote($source['version'], '/') . '(?:\s|$)/m', $help) !== 1) {
                throw new RuntimeException('The portable SymOS broker version does not match the source.');
            }
            $this->writeFile($stage . '/version', $source['version']);
            $this->writeFile($pending, json_encode(['source' => $sourceName, 'version' => $source['version']], JSON_THROW_ON_ERROR));
            $this->saveAdoptionProfile($source);
            $this->copyAdoptedFile($source['database'], $this->persistenceFile(), 0600, $source['databaseHash']);
            if ($source['credentials'] !== null) {
                $this->copyAdoptedFile($source['credentials'], $this->directory . '/credentials', 0600, $source['credentialsHash']);
            }
            if (!@rename($stage, $this->directory . '/' . $this->runtimeName())) {
                throw new RuntimeException('The SymOS broker files could not be imported.');
            }
            $this->start($port, $allowLan);
            $expected = $source['credentials'] === null
                ? 'MQTT connection successful.'
                : 'The MQTT port is reachable, but the broker rejected the login.';
            if ($this->testConnection('', '') !== $expected) {
                throw new RuntimeException('The imported broker did not pass its MQTT connection test.');
            }
            if (!@rename($pending, $this->directory . '/adopted.json')) {
                throw new RuntimeException('The SymOS broker adoption could not be finalized.');
            }
        } catch (Throwable $error) {
            if ($this->hasPendingAdoption()) {
                $this->recoverAdoption();
            }
            throw $error;
        } finally {
            $this->removeWorkDirectory($stage);
        }
    }

    private function removeAdoptionFiles(string $pending): void
    {
        foreach ([$this->directory . '/credentials', $this->directory . '/mosquitto.conf', $this->persistenceFile(), $this->persistenceFile() . '.new'] as $path) {
            if ((file_exists($path) || is_link($path)) && !@unlink($path)) {
                throw new RuntimeException('The imported files could not be removed.');
            }
        }
        $this->removeWorkDirectory($this->directory . '/' . $this->runtimeName());
        $this->removeWorkDirectory($this->directory . '/adoption-files');
        $this->removeAdoptionProfile();
        if ($this->hasRuntime() || !@unlink($pending)) {
            throw new RuntimeException('The imported files could not be removed.');
        }
    }

    private function sourceService(): array
    {
        $output = $this->systemctl([
            'show', self::SYSTEMD_UNIT, '--property=LoadState,FragmentPath,DropInPaths,ExecStart,UnitFileState,ActiveState,MainPID'
        ], true);
        $properties = [];
        foreach (explode("\n", $output) as $line) {
            [$key, $value] = explode('=', $line, 2) + [1 => ''];
            $properties[$key] = $value;
        }
        return $properties;
    }

    private function systemctl(array $arguments, bool $capture = false): string
    {
        return $this->run(['/usr/bin/systemctl', ...$arguments], 25, $capture, '', 'The original Raspberry Pi Mosquitto service could not be changed.', '/');
    }

    private function verifyDistributionTool(string $path): void
    {
        $header = realpath($path) === $path && is_executable($path) && fileowner($path) === 0
            && (fileperms($path) & 0022) === 0 ? @file_get_contents($path, false, null, 0, 20) : false;
        [$elfClass, $machine] = $this->architecture === 'arm64' ? ["\x02", "\xb7\x00"] : ["\x01", "\x28\x00"];
        if ($header === false || !str_starts_with($header, "\x7fELF" . $elfClass . "\x01") || substr($header, 18, 2) !== $machine) {
            throw new RuntimeException('The Raspberry Pi broker runtime does not match the Symcon architecture.');
        }
    }

    private function validateSourceData(array $settings): void
    {
        clearstatcache(true);
        $data = dirname($settings['database']);
        if (realpath($data) !== $data || !is_dir($data)) {
            throw new RuntimeException('The Raspberry Pi broker files could not be read safely.');
        }
        foreach ([$settings['credentials'], file_exists($settings['database']) || is_link($settings['database']) ? $settings['database'] : null] as $path) {
            if ($path !== null && (realpath($path) !== $path || !is_file($path) || !is_readable($path))) {
                throw new RuntimeException('The Raspberry Pi broker files could not be read safely.');
            }
        }
    }

    private function checkDistributionListener(string $pid, array $settings): void
    {
        $output = $this->run(['/usr/bin/ss', '-H', '-ltnp'], 10, true, '', 'The Raspberry Pi broker listener could not be checked.', '/');
        $pattern = '/\bpid=' . preg_quote($pid, '/') . '(?:,|\))/D';
        $listeners = [];
        foreach (explode("\n", $output) as $line) {
            if (preg_match($pattern, $line) === 1) {
                $listeners[] = preg_split('/\s+/', trim($line))[3] ?? '';
            }
        }
        sort($listeners);
        if ($listeners !== AdoptionProfile::listenerAddresses($settings)) {
            throw new RuntimeException('The Raspberry Pi service listener does not match its configuration.');
        }
    }

    private function copyAdoptedFile(string $source, string $destination, int $mode, ?string $expectedHash = null): void
    {
        if (realpath($source) !== $source || !is_file($source) || !@copy($source, $destination) || !@chmod($destination, $mode)
            || ($expectedHash !== null && @hash_file('sha256', $destination) !== $expectedHash)) {
            throw new RuntimeException($this->adoptsPortableBroker()
                ? 'The SymOS broker files could not be imported.'
                : 'The Raspberry Pi broker files could not be imported.');
        }
    }

    private function preparePortableDirectories(string $runtime): void
    {
        foreach (self::PORTABLE_DIRECTORIES as $part) {
            if (!@chmod($runtime . '/' . $part, 0755)) {
                throw new RuntimeException('The broker files could not be installed.');
            }
        }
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
        if (is_file($runtime . '/distribution')) {
            return ["$runtime/$executable"];
        }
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
        if (isset($command[2])) {
            $command[2] = "$runtime/usr/lib:$runtime/lib";
        }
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
        return $this->serviceUid() === 0;
    }

    private function serviceUid(): int
    {
        $status = @file_get_contents('/proc/self/status');
        if (!is_string($status) || preg_match('/^Uid:\s+\d+\s+(\d+)/m', $status, $matches) !== 1) {
            throw new RuntimeException('The Linux service identity could not be determined.');
        }
        return (int) $matches[1];
    }
}
