<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker;

use Burki24\MosquittoBroker\Mqtt5\Packet;
use Burki24\MosquittoBroker\Mqtt5\Transport;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/BridgeConfiguration.php';
require_once __DIR__ . '/TlsConfiguration.php';
require_once __DIR__ . '/AdoptionProfile.php';
require_once __DIR__ . '/../Mqtt5Client/Packet.php';
require_once __DIR__ . '/../Mqtt5Socket/Transport.php';

abstract class Broker
{
    public const VERSION = '2.1.4';
    private const BRIDGE_MONITOR = 'bridge-monitor.json';
    private const ADOPTED_PROFILE = 'adoption-profile.json';
    private const BRIDGE_MONITOR_FAILED = 'The bridge monitoring process could not start.';

    public function __construct(
        protected readonly string $directory,
        private readonly string $bridges = '[]',
        #[\SensitiveParameter]
        private readonly string $bridgeCredentials = '{}',
        private readonly array $tls = [],
        private readonly ?string $topicRules = null,
        private readonly bool $useAdoptedProfile = true
    ) {
    }

    abstract public function isRunning(): bool;

    abstract public function stop(): void;

    public function isInstalled(): bool
    {
        return $this->installedVersion() !== null;
    }

    public function installedVersion(): ?string
    {
        clearstatcache();
        $runtime = $this->directory . '/' . $this->runtimeName();
        $version = @file_get_contents($runtime . '/version');
        if ($version === false || preg_match('/\A\d+\.\d+\.\d+\z/', $version) !== 1) {
            return null;
        }
        // Older managed packages may contain different versioned libraries.
        if ($version !== self::VERSION) {
            $command = $this->brokerCommand($runtime);
            return is_file(end($command)) ? $version : null;
        }
        foreach ($this->runtimeFiles() as $file) {
            if (!is_file($runtime . '/' . $file)) {
                return null;
            }
        }
        return $version;
    }

    public function hasRuntime(): bool
    {
        return $this->directoryExists($this->directory . '/' . $this->runtimeName());
    }

    public function adoptionAvailable(): bool
    {
        foreach ([
            $this->directory . '/' . $this->runtimeName(),
            $this->directory . '/credentials',
            $this->directory . '/mosquitto.conf',
            $this->persistenceFile(),
            $this->directory . '/adoption-pending.json',
            $this->directory . '/adopted.json',
            $this->directory . '/' . self::ADOPTED_PROFILE
        ] as $path) {
            if (file_exists($path) || is_link($path)) {
                return false;
            }
        }
        return true;
    }

    public function hasPendingAdoption(): bool
    {
        return is_file($this->directory . '/adoption-pending.json');
    }

    public function canRepair(?string $installedVersion): bool
    {
        return ($installedVersion === null || $installedVersion === self::VERSION) && $this->hasRuntime();
    }

    public function canUpdate(?string $installedVersion): bool
    {
        return $installedVersion !== null && version_compare($installedVersion, self::VERSION, '<');
    }

    public function install(): void
    {
        if ($this->isInstalled()) {
            return;
        }
        if (!$this->directoryExists($this->directory)) {
            $this->makeDirectory($this->directory);
        }
        $this->prepareDirectory();
        $destination = $this->directory . '/' . $this->runtimeName();
        if (file_exists($destination)) {
            throw new RuntimeException('The existing broker installation is incomplete.');
        }

        $work = $this->directory . '/install-' . bin2hex(random_bytes(8));
        $this->makeDirectory($work);
        try {
            if (!@rename($this->stageRuntime($work), $destination)) {
                throw new RuntimeException('The broker files could not be installed.');
            }
        } finally {
            $this->removeWorkDirectory($work);
        }
    }

    public function maintain(bool $update, int $port, bool $allowLan): void
    {
        $this->recoverMaintenance();
        $version = $this->installedVersion();
        if ($update && !$this->canUpdate($version)) {
            throw new RuntimeException('No newer broker version is available in this module.');
        }
        if (!$this->hasRuntime()) {
            throw new RuntimeException('Install Mosquitto before running maintenance.');
        }
        if (!$update && !$this->canRepair($version)) {
            throw new RuntimeException('Repair is available for the broker version provided by this module.');
        }

        $running = $this->isRunning();
        $trialConfig = $running || $update ? $this->appliedConfiguration() : null;
        if ($update && !$running && $trialConfig === null) {
            $trialConfig = $this->configuration($port, $allowLan);
            $this->saveTopicAcl();
        }
        $listener = $this->configurationListener($trialConfig);
        if (($running || $update) && $listener === null) {
            throw new RuntimeException('The broker configuration could not be read for maintenance.');
        }
        if ($update && !$running) {
            $this->checkPort($listener['port'], $listener['address'] === '0.0.0.0');
        }

        $work = $this->directory . '/install-' . bin2hex(random_bytes(8));
        $this->makeDirectory($work);
        try {
            $candidate = $this->stageRuntime($work);
            $this->replaceRuntime($work, $candidate, $running, $trialConfig, $listener['port'] ?? null);
        } finally {
            $this->removeWorkDirectory($work);
        }
    }

    public function recoverMaintenance(): void
    {
        $journal = $this->maintenanceDirectory();
        if (!file_exists($journal)) {
            return;
        }
        if (!$this->directoryExists($journal)) {
            throw new RuntimeException('The broker maintenance could not be finalized.');
        }
        $runtime = $this->directory . '/' . $this->runtimeName();
        $previous = $journal . '/runtime';
        if (is_dir($previous)) {
            $this->stop();
            foreach ($this->maintenanceFiles() as $name => $path) {
                $this->restoreMaintenanceFile($journal . '/' . $name, $path);
            }
            if ((is_dir($runtime) && !@rename($runtime, $journal . '/rejected')) || !@rename($previous, $runtime)) {
                throw new RuntimeException('The previous broker runtime could not be restored.');
            }
        }
        $retired = $this->directory . '/maintenance-clean-' . bin2hex(random_bytes(8));
        if (!@rename($journal, $retired)) {
            throw new RuntimeException('The broker maintenance could not be finalized.');
        }
        $this->removeWorkDirectory($retired);
    }

    public function hasCredentials(): bool
    {
        return is_file($this->directory . '/credentials');
    }

    public function restoreDataPermissions(): void
    {
        if (is_dir($this->directory)) {
            $this->prepareDirectory();
        }
    }

    public function hasTlsFiles(): bool
    {
        return $this->tlsFiles() !== [];
    }

    public function hasAdoptedProfile(): bool
    {
        return is_file($this->directory . '/' . self::ADOPTED_PROFILE);
    }

    public function importTls(array $paths, bool $bridge): array
    {
        $files = TlsConfiguration::import($paths, $bridge);
        if (!$this->directoryExists($this->directory)) {
            $this->makeDirectory($this->directory);
        }
        $this->prepareDirectory();
        $profile = [];
        foreach ($files as $type => $contents) {
            $name = TlsConfiguration::fileName($contents);
            $path = $this->directory . '/' . $name;
            if (is_link($path)) {
                throw new RuntimeException('The broker configuration could not be protected.');
            }
            if (!is_file($path) || @hash_file('sha256', $path) !== hash('sha256', $contents)) {
                $this->writeFile($path, $contents);
            }
            $profile[$type] = $name;
        }
        return $profile;
    }

    public function pruneTlsFiles(): void
    {
        // The maintenance journal can still refer to the former configuration until recovery completes.
        if (file_exists($this->maintenanceDirectory())) {
            return;
        }
        $applied = $this->appliedConfiguration();
        if ($applied === null && file_exists($this->directory . '/mosquitto.conf')) {
            return;
        }
        $used = TlsConfiguration::namesInConfiguration($applied ?? '');
        $profile = $this->adoptionProfile();
        foreach (['listeners', 'bridges'] as $group) {
            foreach ($profile[$group] ?? [] as $entry) {
                foreach ($entry['tls'] as $name) {
                    $used[] = $name;
                }
            }
        }
        foreach ([$this->tls['listener'] ?? [], ...array_values($this->tls['bridges'] ?? [])] as $profile) {
            if (!is_array($profile)) {
                return;
            }
            foreach ($profile as $name) {
                if (TlsConfiguration::isFileName($name)) {
                    $used[] = $name;
                }
            }
        }
        foreach ($this->tlsFiles() as $path) {
            if (!in_array(basename($path), $used, true)) {
                @unlink($path);
            }
        }
    }

    public function saveCredentials(string $username, #[\SensitiveParameter] string $password): void
    {
        if (!$this->isInstalled()) {
            throw new RuntimeException('Install Mosquitto before setting credentials.');
        }
        // Restrict the input to bytes that mosquitto_passwd reads consistently on Windows.
        if (!self::validAccount($username)
            || preg_match('/\A[!-~][ -~]{10,126}[!-~]\z/D', $password) !== 1) {
            throw new RuntimeException('Enter a valid account name and 12 to 128 printable ASCII password characters without leading or trailing spaces.');
        }

        $this->changeCredentials($username, $password);
    }

    public function deleteCredentials(string $username): void
    {
        if (!self::validAccount($username) || !in_array($username, $this->accounts(), true) || !$this->isInstalled()) {
            throw new RuntimeException('Select an existing MQTT account.');
        }
        $this->changeCredentials($username, null);
    }

    public function accounts(): array
    {
        if (!$this->hasCredentials()) {
            return [];
        }
        return $this->accountNames($this->directory . '/credentials');
    }

    public function configuration(int $port, bool $allowLan): string
    {
        $this->validatePort($port);
        if (isset($this->tls['invalid'])) {
            throw new RuntimeException('The saved TLS settings could not be read.');
        }

        $credentials = $this->hasCredentials() ? @hash_file('sha256', $this->directory . '/credentials') : null;
        if ($credentials === false) {
            throw new RuntimeException('The MQTT credentials could not be read.');
        }
        if ($allowLan && $credentials === null) {
            throw new RuntimeException('Save MQTT credentials before enabling access from the local network.');
        }

        $profile = $this->useAdoptedProfile ? $this->adoptionProfile() : [];
        $bridges = BridgeConfiguration::render(
            $this->bridges,
            $this->bridgeCredentials,
            $port,
            basename($this->directory),
            $this->tls['bridges'] ?? [],
            $this->directory
        );
        $managedBridges = BridgeConfiguration::applied($bridges);
        $importedBridges = AdoptionProfile::renderBridges($profile['bridges'] ?? [], $this->directory);
        $importedIdentities = BridgeConfiguration::applied($importedBridges);
        if (array_intersect_key($managedBridges, $importedIdentities) !== []
            || array_intersect(array_column($managedBridges, 'name'), array_column($importedIdentities, 'name')) !== []) {
            throw new RuntimeException('An imported bridge already uses this name or local client ID.');
        }
        $listeners = [$port, ...array_column(array_slice($profile['listeners'] ?? [], 1), 'port')];
        foreach (array_merge($managedBridges, $importedIdentities) as $bridge) {
            [$host, $targetPort] = explode(':', $bridge['target']);
            if (in_array((int) $targetPort, $listeners, true) && (str_starts_with($host, '127.') || rtrim($host, '.') === 'localhost')) {
                throw new RuntimeException('A bridge must not connect to a listener of its own broker.');
            }
        }
        $bridges .= $importedBridges;
        $address = $allowLan ? '0.0.0.0' : '127.0.0.1';
        $log = $bridges === '' ? "log_dest none\n" : "log_dest stderr\nlog_type error\nlog_type notice\nlog_type debug\n";
        $config = "listener $port $address\nprotocol mqtt\npersistence true\n" . $log . $this->platformConfiguration();
        $config .= $credentials === null ? "allow_anonymous true\n" : "allow_anonymous false\n"
            . $this->passwordConfiguration()
            . "# Credentials SHA-256: $credentials\n";
        [$acl] = $this->topicAcl();
        if ($acl !== '') {
            $config .= "acl_file $acl\n";
        }
        $primaryTls = ($this->tls['enabled'] ?? false) ? ($this->tls['listener'] ?? []) : ($profile['listeners'][0]['tls'] ?? null);
        if ($primaryTls !== null && ($primaryTls !== [] || ($this->tls['enabled'] ?? false))) {
            if (!extension_loaded('openssl')) {
                throw new RuntimeException('TLS setup and verification require the PHP OpenSSL extension.');
            }
            $config .= TlsConfiguration::listener($primaryTls, $this->directory);
            $version = $profile['listeners'][0]['version'] ?? '';
            $config .= $version === '' ? '' : "tls_version $version\n";
        }
        foreach (array_slice($profile['listeners'] ?? [], 1) as $listener) {
            $address = $listener['address'];
            if ($listener['port'] === $port || ($address === '0.0.0.0' && $credentials === null)) {
                throw new RuntimeException('The imported listeners need distinct ports and authentication for LAN access.');
            }
            $config .= "listener {$listener['port']} $address\nprotocol mqtt\n";
            if ($listener['tls'] !== []) {
                $config .= TlsConfiguration::listener($listener['tls'], $this->directory);
                $config .= $listener['version'] === '' ? '' : "tls_version {$listener['version']}\n";
            }
        }
        return $config . $bridges;
    }

    public function appliedConfiguration(): ?string
    {
        $config = @file_get_contents($this->directory . '/mosquitto.conf');
        return $config === false ? null : $config;
    }

    public function appliedListener(): ?array
    {
        return $this->configurationListener($this->appliedConfiguration());
    }

    public function appliedListeners(): array
    {
        return $this->configurationListeners($this->appliedConfiguration());
    }

    public function bridgeDiagnostics(bool $running): array
    {
        $bridges = BridgeConfiguration::applied($this->appliedConfiguration() ?? '');
        if ($bridges === []) {
            return [];
        }
        $states = [];
        if ($running) {
            $worker = json_decode((string) @file_get_contents($this->directory . '/' . self::BRIDGE_MONITOR, false, null, 0, 256), true);
            if (is_int($worker['Port'] ?? null) && $worker['Port'] > 0 && $worker['Port'] <= 65535
                && is_string($worker['Token'] ?? null) && preg_match('/\A[0-9a-f]{64}\z/', $worker['Token']) === 1) {
                try {
                    [$status, $wire] = Transport::request($worker, '/status');
                    $states = $status === 200 ? json_decode($wire, true) ?? [] : [];
                } catch (RuntimeException) {
                    // Report that diagnostics are unavailable while the broker stays independent of the form.
                }
            }
        }
        foreach ($bridges as $id => &$bridge) {
            $state = $states[$id] ?? [];
            $bridge += [
                'state' => $running ? ($state['state'] ?? 'unknown') : 'stopped',
                'since' => $state['since'] ?? 0,
                'error' => $state['error'] ?? ''
            ];
        }
        return array_values($bridges);
    }

    public function checkPort(int $port, bool $allowLan): bool
    {
        $this->validatePort($port);
        if (in_array($port, array_column($this->appliedListeners(), 'port'), true) && $this->isRunning()) {
            return true;
        }
        $this->requireAvailablePort($port, $allowLan);
        return false;
    }

    public function testConnection(string $username, #[\SensitiveParameter] string $password): string
    {
        if (strlen($username) > 64 || !mb_check_encoding($username, 'UTF-8') || str_contains($username, "\0")
            || strlen($password) > 128 || ($username === '' && $password !== '')) {
            throw new RuntimeException('Enter valid MQTT test credentials or leave both fields empty.');
        }
        $listener = $this->appliedListener();
        if ($listener === null || !$this->isRunning()) {
            return 'The MQTT port of this broker is unreachable.';
        }
        [$socket, $failure] = $this->openListener($listener);
        if ($socket === null) {
            return $failure;
        }
        try {
            $packet = $this->connectionTestPacket($username, $password);
            $response = @fwrite($socket, $packet) === strlen($packet) ? @stream_get_contents($socket, 4) : false;
            if ($response === false || strlen($response) !== 4 || !str_starts_with($response, "\x20\x02\x00")) {
                return 'The port is reachable, but no valid MQTT response was received.';
            }
            if ($response[3] === "\x00") {
                @fwrite($socket, "\xe0\x00");
                return 'MQTT connection successful.';
            }
            return match (ord($response[3])) {
                4, 5    => 'The MQTT port is reachable, but the broker rejected the login.',
                1, 2, 3 => 'The MQTT port is reachable, but the broker refused the connection.',
                default => 'The port is reachable, but no valid MQTT response was received.'
            };
        } finally {
            fclose($socket);
        }
    }

    public function start(int $port, bool $allowLan): void
    {
        if (!$this->isInstalled()) {
            throw new RuntimeException('Install Mosquitto before starting the broker.');
        }
        $config = $this->configuration($port, $allowLan);
        $this->saveTopicAcl();
        $previous = $this->appliedConfiguration();
        $running = $this->isRunning();
        if ($running && $previous === null) {
            throw new RuntimeException('The active broker configuration could not be read before applying the changes.');
        }
        if ($running && $config === $previous) {
            return;
        }
        $previousPort = $this->configurationListener($previous)['port'] ?? null;
        $currentPorts = $running ? array_column($this->configurationListeners($previous), 'port') : [];
        foreach ($this->configurationListeners($config) as $listener) {
            if (!in_array($listener['port'], $currentPorts, true)) {
                $this->requireAvailablePort($listener['port'], $listener['address'] === '0.0.0.0');
            }
        }

        if ($running) {
            $this->stop();
        }
        try {
            $this->writeFile($this->directory . '/mosquitto.conf', $config);
            $this->launchConfigured($config, $port);
        } catch (RuntimeException $error) {
            $this->stop();
            if ($running && $previous !== null && $previousPort !== null) {
                try {
                    $this->writeFile($this->directory . '/mosquitto.conf', $previous);
                    $this->launchConfigured($previous, $previousPort);
                } catch (RuntimeException) {
                    throw new RuntimeException('The new configuration failed and the previous broker could not be restarted.');
                }
            }
            throw $error;
        }
        $this->pruneTlsFiles();
    }

    abstract protected function runtimeFiles(): array;

    abstract protected function prepareDirectory(): void;

    protected function saveAdoptionProfile(#[\SensitiveParameter] array $source): void
    {
        if (!isset($source['profile'])) {
            return;
        }
        if (!$this->useAdoptedProfile) {
            throw new RuntimeException('Enable the imported broker profile before confirming adoption.');
        }
        $profile = AdoptionProfile::mapTls($source['profile'], function (array $files, bool $bridge): array
        {
            $imported = $this->importTls($files['paths'], $bridge);
            if ($imported !== $files['files']) {
                throw new RuntimeException('The source TLS files have changed. Check the broker again before adopting it.');
            }
            return $imported;
        });
        $this->writeFile($this->directory . '/' . self::ADOPTED_PROFILE, json_encode($profile, JSON_THROW_ON_ERROR));
    }

    protected function removeAdoptionProfile(): void
    {
        $path = $this->directory . '/' . self::ADOPTED_PROFILE;
        if ((is_file($path) || is_link($path)) && !@unlink($path)) {
            throw new RuntimeException('The imported files could not be removed.');
        }
        $this->pruneTlsFiles();
    }

    protected function tlsFiles(): array
    {
        if (!$this->directoryExists($this->directory)) {
            return [];
        }
        $files = [];
        foreach (new FilesystemIterator($this->directory) as $entry) {
            if (TlsConfiguration::isFileName($entry->getFilename())) {
                $files[] = $entry->getPathname();
            }
        }
        return $files;
    }

    protected function aclFiles(): array
    {
        if (!$this->directoryExists($this->directory)) {
            return [];
        }
        $files = [];
        foreach (new FilesystemIterator($this->directory) as $entry) {
            if (preg_match('/\Aacl-[0-9a-f]{64}\.conf\z/', $entry->getFilename()) === 1) {
                $files[] = $entry->getPathname();
            }
        }
        return $files;
    }

    abstract protected function extractRuntime(string $work, string $runtime): void;

    abstract protected function brokerCommand(string $runtime): array;

    abstract protected function passwordCommand(string $runtime): array;

    abstract protected function passwordPlugin(): string;

    protected function passwordConfiguration(): string
    {
        return 'global_plugin ' . $this->passwordPlugin() . "\nplugin_opt_password_file credentials\n";
    }

    abstract protected function launch(int $port): void;

    protected function launchBridgeMonitor(array $command, bool $recordPid = false): ?int
    {
        $path = $this->directory . '/' . self::BRIDGE_MONITOR;
        $this->clearBridgeMonitor();
        $configuration = $this->appliedConfiguration() ?? '';
        if (!str_contains($configuration, "\nlog_dest stderr\n")) {
            return null;
        }
        $bridges = array_map(static fn (array $bridge): string => $bridge['name'], BridgeConfiguration::applied($configuration));
        if ($bridges === []) {
            return null;
        }
        try {
            $launcher = Transport::workerCommand(dirname($this->directory, 2));
        } catch (RuntimeException) {
            // A missing diagnostics prerequisite must not prevent the broker from running.
            return null;
        }
        $token = bin2hex(random_bytes(32));
        $input = json_encode(['Token' => $token, 'Command' => $command, 'Bridges' => $bridges], JSON_THROW_ON_ERROR);
        $started = $this->run([...$launcher, 'broker'], 5, true, $input, self::BRIDGE_MONITOR_FAILED);
        if (preg_match('/\A([1-9][0-9]*) ([1-9][0-9]{0,4})\z/', trim($started), $match) !== 1 || (int) $match[2] > 65535) {
            throw new RuntimeException(self::BRIDGE_MONITOR_FAILED);
        }
        $worker = ['Port' => (int) $match[2], 'Token' => $token];
        try {
            if ($recordPid) {
                $this->writeFile($this->directory . '/broker.pid', $match[1] . "\n");
            }
            $this->writeFile($path, json_encode($worker, JSON_THROW_ON_ERROR));
        } catch (RuntimeException $error) {
            try {
                Transport::request($worker, '/stop');
            } catch (RuntimeException) {
                // Start rollback also stops a broker whose PID was recorded.
            }
            throw $error;
        }
        return (int) $match[1];
    }

    protected function clearBridgeMonitor(): void
    {
        @unlink($this->directory . '/' . self::BRIDGE_MONITOR);
    }

    protected function runtimeName(): string
    {
        return 'runtime';
    }

    protected function validatePort(int $port): void
    {
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('Enter an MQTT port between 1 and 65535.');
        }
    }

    protected function platformConfiguration(): string
    {
        return '';
    }

    protected function persistenceFile(): string
    {
        return $this->directory . '/mosquitto.db';
    }

    protected function protectCredentials(string $path): void
    {
    }

    protected function firstAvailablePort(string $address, array $ports): ?int
    {
        foreach ($ports as $port) {
            $socket = @stream_socket_server("tcp://$address:$port");
            if ($socket !== false) {
                $endpoint = stream_socket_get_name($socket, false);
                fclose($socket);
                if ($endpoint !== false) {
                    return (int) substr(strrchr($endpoint, ':'), 1);
                }
            }
        }
        return null;
    }

    protected function run(
        array $command,
        int $timeout,
        bool $capture = false,
        #[\SensitiveParameter]
        string $input = '',
        string $error = 'A broker tool could not be executed.',
        ?string $workingDirectory = null
    ): string {
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = @proc_open($command, [
            0 => $input === '' ? ['file', $null, 'r'] : ['pipe', 'r'],
            1 => $capture ? ['pipe', 'w'] : ['file', $null, 'w'],
            2 => ['file', $null, 'w']
        ], $pipes, $workingDirectory ?? $this->directory, null, ['bypass_shell' => true, 'create_no_window' => true]);
        if (!is_resource($process)) {
            throw new RuntimeException($error);
        }

        $deadline = hrtime(true) + ($timeout * 1_000_000_000);
        try {
            if (isset($pipes[0])) {
                $written = @fwrite($pipes[0], $input);
                fclose($pipes[0]);
                unset($pipes[0]);
                if ($written !== strlen($input)) {
                    throw new RuntimeException($error);
                }
            }
            do {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    if ($status['exitcode'] !== 0) {
                        throw new RuntimeException($error);
                    }
                    return $capture ? trim((string) stream_get_contents($pipes[1])) : '';
                }
                usleep(25000);
            } while (hrtime(true) < $deadline);
            throw new RuntimeException($error);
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

    protected function download(string $url, string $expectedHash, string $path, array $headers = []): void
    {
        $file = @fopen($path, 'xb');
        if ($file === false) {
            throw new RuntimeException('The download directory is not writable.');
        }
        $curl = $this->httpsRequest($url, $headers);
        try {
            curl_setopt($curl, CURLOPT_FILE, $file);
            $downloaded = curl_exec($curl) === true && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200;
        } finally {
            fclose($file);
        }
        if (!$downloaded || @hash_file('sha256', $path) !== $expectedHash) {
            throw new RuntimeException('A download failed or did not match its expected SHA-256 checksum.');
        }
    }

    protected function httpsRequest(string $url, array $headers = []): \CurlHandle
    {
        $curl = curl_init($url);
        if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
            curl_setopt($curl, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION      => true,
            CURLOPT_MAXREDIRS           => 4,
            CURLOPT_PROTOCOLS_STR       => 'HTTPS',
            CURLOPT_REDIR_PROTOCOLS_STR => 'HTTPS',
            CURLOPT_CONNECTTIMEOUT      => 10,
            CURLOPT_TIMEOUT             => 75,
            CURLOPT_MAXFILESIZE         => 32_000_000,
            CURLOPT_USERAGENT           => 'MosquittoBroker-Symcon',
            CURLOPT_FAILONERROR         => true,
            CURLOPT_HTTPHEADER          => $headers
        ]);
        return $curl;
    }

    protected function makeDirectory(string $path): void
    {
        if (!@mkdir($path, 0700, true)) {
            throw new RuntimeException('The broker data directory could not be created.');
        }
    }

    protected function protectConfiguration(string $path): void
    {
        if (PHP_OS_FAMILY !== 'Windows' && (is_link($path) || !@chmod($path, 0600))) {
            throw new RuntimeException('The broker configuration could not be protected.');
        }
    }

    protected function writeFile(string $path, #[\SensitiveParameter] string $contents): void
    {
        $temporary = $path . '.' . bin2hex(random_bytes(8));
        try {
            if (@file_put_contents($temporary, $contents) !== strlen($contents)) {
                throw new RuntimeException('A broker configuration file could not be saved.');
            }
            if (in_array(basename($path), ['mosquitto.conf', self::BRIDGE_MONITOR, self::ADOPTED_PROFILE], true) || TlsConfiguration::isFileName(basename($path))
                || preg_match('/\Aacl-[0-9a-f]{64}\.conf\z/', basename($path)) === 1) {
                $this->protectConfiguration($temporary);
            }
            if (!@rename($temporary, $path)) {
                throw new RuntimeException('A broker configuration file could not be saved.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    protected function removeWorkDirectory(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file->isDir() && !$file->isLink()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($directory);
    }

    private function accountNames(string $path): array
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new RuntimeException('The MQTT credentials could not be read.');
        }
        $names = [];
        try {
            while (($line = fgets($file)) !== false) {
                $parts = explode(':', $line, 2);
                if (isset($parts[1]) && !str_starts_with($parts[0], '#')) {
                    $names[] = $parts[0];
                }
            }
        } finally {
            fclose($file);
        }
        return $names;
    }

    private function changeCredentials(string $username, #[\SensitiveParameter] ?string $password): void
    {
        $path = $this->directory . '/credentials';
        $temporary = $path . '-' . bin2hex(random_bytes(8));
        $existing = $this->hasCredentials();
        try {
            if ($existing && !@copy($path, $temporary)) {
                throw new RuntimeException('The MQTT credentials could not be saved.');
            }
            $options = $password === null ? ['-D'] : ($existing ? [] : ['-c']);
            $this->run([
                ...$this->passwordCommand($this->directory . '/' . $this->runtimeName()), ...$options, $temporary, $username
            ], 10, false, $password === null ? '' : $password . "\n" . $password . "\n");
            $names = $this->accountNames($temporary);
            if (in_array($username, $names, true) !== ($password !== null)) {
                throw new RuntimeException('The MQTT credentials could not be saved.');
            }
            $this->protectCredentials($temporary);
            if (!@rename($temporary, $this->directory . '/credentials')) {
                throw new RuntimeException('The MQTT credentials could not be saved.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private static function validAccount(string $username): bool
    {
        return preg_match('/\A[A-Za-z0-9_.@][A-Za-z0-9_.@-]{0,63}\z/D', $username) === 1;
    }

    private function topicAcl(): array
    {
        if ($this->topicRules === null) {
            return ['', ''];
        }
        $rules = json_decode($this->topicRules, true);
        if (!is_array($rules) || !array_is_list($rules) || !$this->hasCredentials()) {
            throw new RuntimeException('Topic permissions require saved MQTT accounts and valid rules.');
        }
        $users = [];
        foreach ($rules as $rule) {
            $user = $rule['User'] ?? null;
            $topic = $rule['Topic'] ?? null;
            $access = $rule['Access'] ?? null;
            if (!is_string($user) || !self::validAccount($user) || !is_string($topic) || !Packet::isTopic($topic, true)
                || trim($topic) !== $topic || preg_match('/[\x00-\x1f\x7f]/', $topic) === 1
                || !in_array($access, ['read', 'write', 'readwrite', 'deny'], true)) {
                throw new RuntimeException('Topic permissions require saved MQTT accounts and valid rules.');
            }
            $users[$user][] = "topic $access $topic\n";
        }
        $contents = "# MQTT topic permissions\n";
        foreach ($users as $user => $entries) {
            $contents .= "user $user\n" . implode('', $entries);
        }
        return ['acl-' . hash('sha256', $contents) . '.conf', $contents];
    }

    private function saveTopicAcl(): void
    {
        [$name, $contents] = $this->topicAcl();
        if ($name !== '' && @hash_file('sha256', $this->directory . '/' . $name) !== hash('sha256', $contents)) {
            $this->writeFile($this->directory . '/' . $name, $contents);
        }
    }

    private function adoptionProfile(): array
    {
        $path = $this->directory . '/' . self::ADOPTED_PROFILE;
        if (!is_file($path)) {
            return [];
        }
        $profile = json_decode((string) @file_get_contents($path), true);
        if (!is_array($profile) || !is_array($profile['listeners'] ?? null) || !is_array($profile['bridges'] ?? null)) {
            throw new RuntimeException('The imported broker profile could not be read.');
        }
        return $profile;
    }

    private function stageRuntime(string $work): string
    {
        $runtime = $work . '/runtime';
        $this->extractRuntime($work, $runtime);
        foreach ($this->runtimeFiles() as $file) {
            if (!is_file($runtime . '/' . $file) || filesize($runtime . '/' . $file) === 0) {
                throw new RuntimeException('The downloaded broker package is incomplete.');
            }
        }
        $version = $this->run([...$this->brokerCommand($runtime), '-h'], 10, true);
        if (preg_match('/^mosquitto version ' . preg_quote(self::VERSION, '/') . '(?:\s|$)/m', $version) !== 1) {
            throw new RuntimeException('The extracted broker version is unexpected.');
        }
        $this->writeFile($runtime . '/version', self::VERSION);
        return $runtime;
    }

    private function replaceRuntime(string $work, string $candidate, bool $running, ?string $config, ?int $port): void
    {
        $journal = $this->maintenanceDirectory();
        $runtime = $this->directory . '/' . $this->runtimeName();
        if ($running) {
            $this->stop();
        }
        $swapped = false;
        try {
            $snapshot = $work . '/rollback';
            $this->makeDirectory($snapshot);
            foreach ($this->maintenanceFiles() as $name => $path) {
                if (file_exists($path) || is_link($path)) {
                    $this->copyMaintenanceFile($path, $snapshot . '/' . $name);
                } else {
                    $this->writeFile($snapshot . '/' . $name . '.absent', '');
                }
            }
            // Publish the complete snapshot before moving the old runtime.
            if (!@rename($snapshot, $journal) || !@rename($runtime, $journal . '/runtime') || !@rename($candidate, $runtime)) {
                throw new RuntimeException('The broker files could not be replaced.');
            }
            $swapped = true;
            if ($config !== null && $port !== null) {
                $this->writeFile($this->directory . '/mosquitto.conf', $config);
                $this->launchConfigured($config, $port);
            }
            // Moving the journal out of its fixed location commits the replacement.
            if (!@rename($journal, $work . '/completed')) {
                throw new RuntimeException('The broker maintenance could not be finalized.');
            }
        } catch (Throwable $error) {
            $restart = $running || ($swapped && $config !== null);
            try {
                $this->recoverMaintenance();
                if ($restart && $port !== null && $config !== null && !$this->isRunning()) {
                    if ($this->appliedConfiguration() === null) {
                        $this->writeFile($this->directory . '/mosquitto.conf', $config);
                    }
                    $this->launchConfigured($this->appliedConfiguration() ?? $config, $port);
                }
            } catch (Throwable $recoveryError) {
                throw new RuntimeException('Broker maintenance failed and the previous broker could not be restored or started.', 0, $recoveryError);
            }
            throw new RuntimeException(
                $restart ? 'Broker maintenance failed. The previous broker is running again.' : 'Broker maintenance failed. The previous installation was restored.',
                0,
                $error
            );
        }
    }

    private function maintenanceDirectory(): string
    {
        return $this->directory . '/' . $this->runtimeName() . '-maintenance';
    }

    private function maintenanceFiles(): array
    {
        return ['configuration' => $this->directory . '/mosquitto.conf', 'database' => $this->persistenceFile()];
    }

    private function copyMaintenanceFile(string $source, string $destination): void
    {
        $message = 'The broker configuration or MQTT database could not be preserved.';
        if (is_link($source) || !is_file($source) || !@copy($source, $destination)) {
            throw new RuntimeException($message);
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            $owner = fileowner($source);
            $group = filegroup($source);
            $mode = fileperms($source);
            if ($owner === false || $group === false || $mode === false
                || ($owner !== fileowner($destination) && !@chown($destination, $owner))
                || ($group !== filegroup($destination) && !@chgrp($destination, $group))
                || !@chmod($destination, $mode & 0777)) {
                throw new RuntimeException($message);
            }
        }
    }

    private function restoreMaintenanceFile(string $backup, string $destination): void
    {
        $message = 'The previous broker configuration or MQTT database could not be restored.';
        if (!is_file($backup)) {
            if (!is_file($backup . '.absent') || ((file_exists($destination) || is_link($destination)) && !@unlink($destination))) {
                throw new RuntimeException($message);
            }
            return;
        }
        $temporary = $destination . '.' . bin2hex(random_bytes(8));
        try {
            $this->copyMaintenanceFile($backup, $temporary);
            if (!@rename($temporary, $destination)) {
                throw new RuntimeException($message);
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function requireAvailablePort(int $port, bool $allowLan): void
    {
        $address = $allowLan ? '0.0.0.0' : '127.0.0.1';
        $available = $this->firstAvailablePort($address, [...range($port, min($port + 10, 65535)), 0]);
        if ($available !== $port) {
            throw new PortUnavailableException($port, $available);
        }
    }

    private function configurationListener(?string $configuration): ?array
    {
        return $this->configurationListeners($configuration)[0] ?? null;
    }

    private function configurationListeners(?string $configuration): array
    {
        $blocks = preg_split('/(?=^listener |^connection )/m', $configuration ?? '');
        $listeners = [];
        foreach ($blocks as $block) {
            if (preg_match('/\Alistener (\d+) (127\.0\.0\.1|0\.0\.0\.0)(?:\r?\n|\z)/', $block, $match) === 1) {
                $listeners[] = ['port' => (int) $match[1], 'address' => $match[2], 'certificate' => TlsConfiguration::listenerCertificate($block)];
            }
        }
        return $listeners;
    }

    private function launchConfigured(string $configuration, int $port): void
    {
        if (TlsConfiguration::namesInConfiguration($configuration) !== []) {
            $this->prepareDirectory();
        }
        $this->launch($port);
        foreach ($this->configurationListeners($configuration) as $index => $listener) {
            if ($index === 0 && $listener['certificate'] === null) {
                continue;
            }
            [$socket, $failure] = $this->openListener($listener);
            if ($socket === null) {
                throw new RuntimeException($failure);
            }
            fclose($socket);
        }
    }

    private function openListener(array $listener): array
    {
        $certificate = $listener['certificate'];
        $context = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false]]);
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $listener['port'], $code, $error, 1.0, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            return [null, 'The MQTT port of this broker is unreachable.'];
        }
        stream_set_timeout($socket, 2);
        if ($certificate !== null) {
            // The console probe pins the active imported certificate before it sends credentials.
            try {
                $expected = TlsConfiguration::fingerprint($certificate, $this->directory);
                if ($expected !== false && @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) === true) {
                    $peer = stream_context_get_options($socket)['ssl']['peer_certificate'] ?? null;
                    $received = $peer === null ? false : @openssl_x509_fingerprint($peer, 'sha256');
                    if ($received !== false && hash_equals($expected, $received)) {
                        return [$socket, null];
                    }
                }
            } catch (RuntimeException) {
                // Missing or damaged local certificate data cannot authenticate the connection.
            }
            fclose($socket);
            return [null, 'The MQTT port is reachable, but the TLS handshake or certificate verification failed.'];
        }
        return [$socket, null];
    }

    private function connectionTestPacket(string $username, #[\SensitiveParameter] string $password): string
    {
        // MQTT 3.1.1 CONNECT with Clean Session and a dedicated random client ID.
        $clientId = 'symcontest' . bin2hex(random_bytes(6));
        $flags = $username === '' ? "\x02" : "\xc2";
        $body = "\x00\x04MQTT\x04" . $flags . "\x00\x05" . pack('n', strlen($clientId)) . $clientId;
        if ($username !== '') {
            $body .= pack('n', strlen($username)) . $username . pack('n', strlen($password)) . $password;
        }
        $length = strlen($body);
        $encodedLength = $length < 128 ? chr($length) : chr(($length & 127) | 128) . chr($length >> 7);
        return "\x10" . $encodedLength . $body;
    }

    private function directoryExists(string $path): bool
    {
        return is_dir($path) && !is_link($path);
    }
}

final class PortUnavailableException extends RuntimeException
{
    public function __construct(public readonly int $port, public readonly ?int $suggestedPort)
    {
        parent::__construct('The configured MQTT port could not be opened. Check whether it is already in use.');
    }
}
