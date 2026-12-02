<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker;

use RuntimeException;
use Throwable;

require_once __DIR__ . '/Broker.php';
require_once __DIR__ . '/WindowsAdoptionConfiguration.php';

final class WindowsBroker extends Broker
{
    private const DOWNLOADS = [
        '7zr.exe' => [
            'https://github.com/ip7z/7zip/releases/download/26.06/7zr.exe',
            'e80db2dad715a6c5adabe292d31ed54e11f4e9b99ca349827b50573b175891bc'
        ],
        '7zip.exe' => [
            'https://github.com/ip7z/7zip/releases/download/26.06/7z2606-x64.exe',
            '9b697f65ecc2d9b0152f5ee96d72dde522a7827690349d9307935dacf40f42ec'
        ],
        'mosquitto-installer.exe' => [
            'https://mosquitto.org/files/binary/win64/mosquitto-' . self::VERSION . '-install-windows-x64.exe',
            '034017c8f8e3b5b86bdbd971f6c5184370311058e4de7b96a0f10204bbb9e7c8'
        ]
    ];

    private const RUNTIME_FILES = [
        'mosquitto.exe', 'mosquitto_passwd.exe', 'mosquitto_signal.exe', 'mosquitto_password_file.dll',
        'mosquitto_common.dll', 'mosquitto.dll', 'cjson.dll', 'libcrypto-3-x64.dll',
        'libmicrohttpd-dll.dll', 'libssl-3-x64.dll', 'pthreadVC3.dll', 'sqlite3.dll',
        'NOTICE.md', 'epl-v20', 'edl-v10'
    ];

    private const MANAGE_ACCESS = <<<'PS'
$identities = @([System.Security.Principal.WindowsIdentity]::GetCurrent().User.Value, 'S-1-5-18', 'S-1-5-32-544') | Select-Object -Unique
function Set-BrokerAccess($item) {
    if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Unexpected broker file type' }
    if ($item.PSIsContainer) {
        $security = New-Object System.Security.AccessControl.DirectorySecurity
        $inheritance = 'ContainerInherit, ObjectInherit'
    } else {
        $security = New-Object System.Security.AccessControl.FileSecurity
        $inheritance = 'None'
    }
    $security.SetAccessRuleProtection($true, $false)
    foreach ($identity in $identities) {
        $sid = New-Object System.Security.Principal.SecurityIdentifier($identity)
        $rule = New-Object System.Security.AccessControl.FileSystemAccessRule($sid, 'FullControl', $inheritance, 'None', 'Allow')
        $security.AddAccessRule($rule)
    }
    $item.SetAccessControl($security)
}
PS;

    public static function isSupported(): bool
    {
        return PHP_OS_FAMILY === 'Windows'
            && in_array(strtolower(php_uname('m')), ['amd64', 'x86_64'], true);
    }

    public function isRunning(): bool
    {
        if (!is_file($this->directory . '/runtime/mosquitto.exe')) {
            return false;
        }
        return $this->powershell("if (\$broker) { 'running' }", true) === 'running';
    }

    public function stop(): void
    {
        if (is_file($this->directory . '/runtime/mosquitto.exe')) {
            $this->powershell(<<<'PS'
if ($broker) {
    & (Join-Path $brokerDirectory 'runtime/mosquitto_signal.exe') -p $broker.Id shutdown
    if ($LASTEXITCODE -ne 0 -or !$broker.WaitForExit(6500)) { throw 'Shutdown failed' }
}
PS, false, 'The broker could not be stopped.');
        }
        // Mosquitto writes the database with a private ACL when it stops.
        $this->clearBridgeMonitor();
        $this->restoreDataPermissions();
    }

    public function inspectAdoption(): array
    {
        if (!$this->adoptionAvailable()) {
            throw new RuntimeException('Adoption requires a fresh Mosquitto Broker instance.');
        }
        $result = $this->runPowerShell(<<<'PS'
[Console]::OutputEncoding = New-Object System.Text.UTF8Encoding($false)
$service = Get-CimInstance Win32_Service -Filter "Name='mosquitto'"
if (!$service -or $service.StartMode -notin 'Auto','Manual' -or $service.State -notin 'Running','Stopped') { throw 'No eligible service' }
$sourceDirectory = Join-Path $env:ProgramFiles 'mosquitto'
$sourceExecutable = Join-Path $sourceDirectory 'mosquitto.exe'
$sourceImage = '"' + $sourceExecutable + '" run'
$configurationDir = [Environment]::GetEnvironmentVariable('MOSQUITTO_DIR', 'Machine')
if ($service.PathName -ine $sourceImage -or !$configurationDir -or $configurationDir.TrimEnd('\','/') -ine $sourceDirectory) { throw 'Unexpected service layout' }
$serviceEnvironment = (Get-ItemProperty -LiteralPath 'HKLM:\SYSTEM\CurrentControlSet\Services\mosquitto' -Name Environment -ErrorAction SilentlyContinue).Environment
foreach ($entry in $serviceEnvironment) {
    if ($entry -imatch '^MOSQUITTO_DIR=' -and $entry.Substring(14).TrimEnd('\','/') -ine $sourceDirectory) { throw 'Unexpected service configuration' }
}
$listeners = @()
if ($service.State -eq 'Running') {
    $listeners = @(Get-NetTCPConnection -State Listen -OwningProcess $service.ProcessId -ErrorAction SilentlyContinue | ForEach-Object { "$($_.LocalAddress):$($_.LocalPort)" })
}
[ordered]@{
    directory = $sourceDirectory.Replace('\', '/')
    image = $service.PathName
    mode = $service.StartMode
    delayed = [bool]$service.DelayedAutoStart
    running = $service.State -eq 'Running'
    listeners = $listeners
} | ConvertTo-Json -Compress
PS, true, 'No supported Windows Mosquitto service was found.', false);
        $source = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
        $directory = $source['directory'];
        $paths = array_map(static fn (string $name): string => "$directory/$name", [...self::RUNTIME_FILES, 'mosquitto.conf']);
        $this->validateAdoptionPaths($paths, null);
        $header = @file_get_contents("$directory/mosquitto.exe", false, null, 0, 4096);
        if ($header === false || strlen($header) < 64 || !str_starts_with($header, 'MZ')
            || substr($header, unpack('V', $header, 60)[1], 6) !== "PE\0\0\x64\x86") {
            throw new RuntimeException('Adoption requires the official Mosquitto 2.1 Windows x64 runtime.');
        }
        $configuration = @file_get_contents("$directory/mosquitto.conf", false, null, 0, 262145);
        if ($configuration === false || strlen($configuration) > 262144) {
            throw new RuntimeException('The Windows broker configuration could not be read.');
        }
        $settings = WindowsAdoptionConfiguration::read($configuration, $directory);
        $listeners = $source['listeners'];
        sort($listeners);
        if ($source['running'] && $listeners !== AdoptionProfile::listenerAddresses($settings)) {
            throw new RuntimeException('The Windows service listener does not match its configuration.');
        }
        $this->validateAdoptionPaths($settings['credentials'] === null ? [] : [$settings['credentials']], $settings['database']);
        if (isset($settings['aclPath'])) {
            $this->validateAdoptionPaths([$settings['aclPath']], null);
            $settings['acl'] = TopicAcl::read($settings['aclPath']);
        }
        if (isset($settings['profile'])) {
            $settings['profile'] = AdoptionProfile::snapshot($settings['profile'], function (string $path) use ($directory): string
            {
                $absolute = WindowsAdoptionConfiguration::absolutePath(preg_match('/\A[A-Za-z]:/', $path) === 1 ? $path : "$directory/$path");
                $this->validateAdoptionPaths([$absolute], null);
                return $absolute;
            });
        }
        $help = $this->run(["$directory/mosquitto.exe", '-h'], 10, true, '', 'The Windows broker version could not be determined.', $directory);
        if (preg_match('/^mosquitto version (2\.1\.\d+)(?:\s|$)/m', $help, $version) !== 1) {
            throw new RuntimeException('Adoption requires the official Mosquitto 2.1 Windows x64 runtime.');
        }
        $source['version'] = $version[1];
        $source['configurationHash'] = hash('sha256', $configuration);
        $source += $settings;
        $source['token'] = hash('sha256', json_encode($source, JSON_THROW_ON_ERROR));
        return $source;
    }

    public function adopt(string $token, int $port, bool $allowLan, bool $autoStart): void
    {
        $source = $this->inspectAdoption();
        if (!hash_equals($source['token'], $token)) {
            throw new RuntimeException('The Windows service has changed. Check it again before adopting it.');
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
            foreach (self::RUNTIME_FILES as $name) {
                $this->copyAdoptionFile($source['directory'] . '/' . $name, "$stage/$name");
            }
            $this->writeFile($stage . '/version', $source['version']);
            if (@hash_file('sha256', $source['directory'] . '/mosquitto.conf') !== $source['configurationHash']) {
                throw new RuntimeException('The Windows service has changed. Check it again before adopting it.');
            }
            // Publish the rollback instructions before changing the original service.
            $this->writeFile($pending, json_encode(array_intersect_key($source, array_flip(['image', 'mode', 'delayed', 'running'])), JSON_THROW_ON_ERROR));
            $this->saveAdoptionProfile($source);
            $this->changeAdoptionService($source, false);
            $this->validateAdoptionPaths($source['credentials'] === null ? [] : [$source['credentials']], $source['database']);
            if ($source['running'] || is_file($source['database'])) {
                $this->copyAdoptionFile($source['database'], $this->directory . '/mosquitto.db');
            }
            if ($source['credentials'] !== null) {
                $this->copyAdoptionFile($source['credentials'], $this->directory . '/credentials');
            }
            if (!@rename($stage, $this->directory . '/runtime')) {
                throw new RuntimeException('The Windows broker files could not be imported.');
            }
            $this->prepareDirectory();
            $this->start($port, $allowLan);
            $expected = $source['credentials'] === null
                ? 'MQTT connection successful.'
                : 'The MQTT port is reachable, but the broker rejected the login.';
            if ($this->testConnection('', '') !== $expected) {
                throw new RuntimeException('The imported broker did not pass its MQTT connection test.');
            }
            if (!@rename($pending, $this->directory . '/adopted.json')) {
                throw new RuntimeException('The Windows broker adoption could not be finalized.');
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
        $pending = $this->directory . '/adoption-pending.json';
        if (!$this->hasPendingAdoption()) {
            return;
        }
        try {
            $this->prepareDirectory();
            $source = json_decode(file_get_contents($pending), true, 512, JSON_THROW_ON_ERROR);
            $this->stop();
            $this->changeAdoptionService($source, true);
            foreach (['credentials', 'mosquitto.conf', 'mosquitto.db', 'mosquitto.db.new'] as $name) {
                $path = $this->directory . '/' . $name;
                if ((file_exists($path) || is_link($path)) && !@unlink($path)) {
                    throw new RuntimeException('The imported files could not be removed.');
                }
            }
            $this->removeWorkDirectory($this->directory . '/runtime');
            $this->removeWorkDirectory($this->directory . '/adoption-files');
            $this->removeAdoptionProfile();
            if ($this->hasRuntime() || !@unlink($pending)) {
                throw new RuntimeException('The imported files could not be removed.');
            }
        } catch (Throwable $error) {
            throw new RuntimeException('The previous Windows broker could not be restored after adoption.', 0, $error);
        }
    }

    protected function runtimeFiles(): array
    {
        return self::RUNTIME_FILES;
    }

    protected function firstAvailablePort(string $address, array $ports): ?int
    {
        // PHP streams use SO_REUSEADDR, which can bind to an occupied port on Windows.
        $candidates = implode(',', $ports);
        $script = <<<'PS'
foreach ($port in $ports) {
    $probe = New-Object System.Net.Sockets.TcpListener -ArgumentList $address, $port
    $probe.ExclusiveAddressUse = $true
    try {
        $probe.Start()
        $probe.LocalEndpoint.Port
        break
    } catch [Net.Sockets.SocketException] {
        continue
    } finally {
        $probe.Stop()
    }
}
PS;
        $result = $this->runPowerShell(
            "\$address = [Net.IPAddress]::Parse('$address')\n\$ports = @($candidates)\n$script",
            true,
            'Windows could not check MQTT port availability.',
            false
        );
        return $result === '' ? null : (int) $result;
    }

    protected function prepareDirectory(): void
    {
        $this->powershell(self::MANAGE_ACCESS . "\n" . <<<'PS'
Set-BrokerAccess (Get-Item -LiteralPath $brokerDirectory -Force)
foreach ($name in 'credentials', 'mosquitto.db', 'mosquitto.conf', 'adoption-pending.json', 'adopted.json', 'adoption-profile.json', 'bridge-monitor.json') {
    $path = Join-Path $brokerDirectory $name
    if (Test-Path -LiteralPath $path) {
        $item = Get-Item -LiteralPath $path -Force
        if ($item.PSIsContainer) { throw 'Unexpected broker file type' }
        Set-BrokerAccess $item
    }
}
Get-ChildItem -LiteralPath $brokerDirectory -Force | Where-Object Name -cmatch '^(tls-[0-9a-f]{64}\.pem|acl-[0-9a-f]{64}\.conf)$' | ForEach-Object {
    if ($_.PSIsContainer) { throw 'Unexpected broker file type' }
    Set-BrokerAccess $_
}
PS, false, 'Windows could not set broker file permissions.');
    }

    protected function protectCredentials(string $path): void
    {
        $name = str_replace("'", "''", basename($path));
        $this->powershell(
            self::MANAGE_ACCESS . "\nSet-BrokerAccess (Get-Item -LiteralPath (Join-Path \$brokerDirectory '$name') -Force)",
            false,
            'The MQTT credentials could not be saved.'
        );
    }

    protected function protectConfiguration(string $path): void
    {
        $this->protectCredentials($path);
    }

    protected function extractRuntime(string $work, string $runtime): void
    {
        foreach (self::DOWNLOADS as $name => [$url, $expectedHash]) {
            $this->download($url, $expectedHash, $work . '/' . $name);
        }
        $tools = $work . '/tools';
        $this->run([$work . '/7zr.exe', 'e', '-y', '-o' . $tools, $work . '/7zip.exe', '7z.exe', '7z.dll'], 30);
        $this->run([
            $tools . '/7z.exe', 'e', '-y', '-o' . $runtime, $work . '/mosquitto-installer.exe',
            ...self::RUNTIME_FILES
        ], 45);
    }

    protected function brokerCommand(string $runtime): array
    {
        return [$runtime . '/mosquitto.exe'];
    }

    protected function passwordCommand(string $runtime): array
    {
        return [$runtime . '/mosquitto_passwd.exe'];
    }

    protected function passwordPlugin(): string
    {
        return 'runtime/mosquitto_password_file.dll';
    }

    protected function launch(int $port): void
    {
        $processId = $this->launchBridgeMonitor([$this->directory . '/runtime/mosquitto.exe', '-c', 'mosquitto.conf']);
        if ($processId === null) {
            $processId = $this->powershell(<<<'PS'
if ($broker) { throw 'Broker is already running' }
$process = Start-Process -FilePath $executable -ArgumentList '-c mosquitto.conf' -WorkingDirectory $brokerDirectory -WindowStyle Hidden -PassThru
if ($process.WaitForExit(350)) { throw 'Broker exited at startup' }
$process.Id
PS, true, 'Mosquitto could not start with the saved configuration.');
            if (!ctype_digit($processId)) {
                throw new RuntimeException('Mosquitto did not return a process ID.');
            }
        }

        for ($attempt = 0; $attempt < 20; $attempt++) {
            $socket = @stream_socket_client("tcp://127.0.0.1:$port", $errno, $error, 0.15);
            if ($socket !== false) {
                fclose($socket);
                // Confirm that the responding port belongs to this broker, even if a competing service won the bind.
                $this->powershell(
                    "if (!\$broker -or \$broker.Id -ne $processId -or !(Get-NetTCPConnection -LocalPort $port -OwningProcess $processId -State Listen -ErrorAction SilentlyContinue)) { throw 'Broker listener not found' }",
                    false,
                    'Mosquitto did not open its MQTT listener.'
                );
                return;
            }
            usleep(50000);
        }
        throw new RuntimeException('Mosquitto did not open its MQTT listener.');
    }

    private function changeAdoptionService(array $source, bool $restore): void
    {
        if (!in_array($source['mode'], ['Auto', 'Manual'], true)) {
            throw new RuntimeException('The original Windows Mosquitto service could not be changed.');
        }
        $image = str_replace("'", "''", $source['image']);
        $mode = $source['mode'] === 'Auto' ? ($source['delayed'] ? 'delayed-auto' : 'auto') : 'demand';
        $script = <<<'PS'
$service = Get-CimInstance Win32_Service -Filter "Name='mosquitto'"
if (!$service -or $service.PathName -ine $expectedImage) { throw 'The service changed' }
PS;
        if ($restore) {
            $script .= "\nif (\$service.StartMode -notin 'Disabled',\$expectedMode) { throw 'The service changed' }\n"
                . "& (Join-Path \$env:SystemRoot 'System32\\sc.exe') config mosquitto start= $mode\n"
                . "if (\$LASTEXITCODE -ne 0) { throw 'Service configuration failed' }\n";
            if ($source['running']) {
                $script .= "Start-Service -Name mosquitto\n";
            }
        } else {
            $script .= <<<'PS'

if ($service.StartMode -ne $expectedMode -or $service.State -ne $expectedState) { throw 'The service changed' }
Set-Service -Name mosquitto -StartupType Disabled
if ($service.State -eq 'Running') {
    $process = Get-Process -Id $service.ProcessId
    Stop-Service -Name mosquitto
    if (!$process.WaitForExit(7500)) { throw 'The service process did not exit' }
}
PS;
        }
        $state = $source['running'] ? 'Running' : 'Stopped';
        $this->runPowerShell(
            "\$expectedImage = '$image'\n\$expectedMode = '{$source['mode']}'\n\$expectedState = '$state'\n$script",
            false,
            'The original Windows Mosquitto service could not be changed.',
            false
        );
    }

    private function validateAdoptionPaths(array $files, ?string $database): void
    {
        $input = base64_encode(json_encode(['files' => $files, 'database' => $database], JSON_THROW_ON_ERROR));
        $script = <<<'PS'
function Check-SourcePath($path, $isDirectory) {
    $item = Get-Item -LiteralPath $path -Force
    if ($item.PSIsContainer -ne $isDirectory) { throw 'Unexpected source file type' }
    if (!$item.PSIsContainer) {
        if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Unexpected source link' }
        $item = $item.Directory
    }
    while ($item) {
        if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Unexpected source link' }
        $item = $item.Parent
    }
}
$source = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($sourceInput)) | ConvertFrom-Json
foreach ($file in $source.files) { Check-SourcePath $file $false }
if ($source.database) {
    Check-SourcePath (Split-Path -Parent $source.database) $true
    if (Test-Path -LiteralPath $source.database) { Check-SourcePath $source.database $false }
}
PS;
        $this->runPowerShell("\$sourceInput = '$input'\n$script", false, 'The Windows broker files could not be read safely.', false);
    }

    private function copyAdoptionFile(string $source, string $destination): void
    {
        if (!is_file($source) || is_link($source) || !@copy($source, $destination)) {
            throw new RuntimeException('The Windows broker files could not be imported.');
        }
    }

    private function powershell(
        string $script,
        bool $capture = false,
        string $error = 'Windows could not manage the broker process.'
    ): string {
        $directory = str_replace("'", "''", str_replace('/', '\\', $this->directory));
        $bootstrap = <<<'PS'
$executable = [IO.Path]::GetFullPath((Join-Path $brokerDirectory 'runtime/mosquitto.exe'))
$broker = @(Get-Process -Name mosquitto -ErrorAction SilentlyContinue | Where-Object {
    $processPath = $_.Path
    $processPath -and ([IO.Path]::GetFullPath($processPath) -ieq $executable)
})
if ($broker.Count -gt 1) { throw 'Multiple processes use the same broker executable' }
$broker = $broker | Select-Object -First 1
PS;
        return $this->runPowerShell("\$brokerDirectory = '$directory'\n$bootstrap\n$script", $capture, $error);
    }

    private function runPowerShell(string $script, bool $capture, string $error, bool $useBrokerDirectory = true): string
    {
        $bootstrap = <<<'PS'
$ErrorActionPreference = 'Stop'
$env:PSModulePath = Join-Path $PSHOME 'Modules'
PS;
        $encoded = base64_encode(mb_convert_encoding("$bootstrap\n$script", 'UTF-16LE', 'UTF-8'));
        $systemRoot = getenv('SystemRoot') ?: 'C:\\Windows';
        return $this->run([
            $systemRoot . '/System32/WindowsPowerShell/v1.0/powershell.exe',
            '-NoProfile', '-NonInteractive', '-EncodedCommand', $encoded
        ], 15, $capture, '', $error, $useBrokerDirectory ? $this->directory : $systemRoot);
    }
}
