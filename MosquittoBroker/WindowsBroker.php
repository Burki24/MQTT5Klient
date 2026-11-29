<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker;

use RuntimeException;

require_once __DIR__ . '/Broker.php';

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
        $this->restoreDataPermissions();
    }

    public function restoreDataPermissions(): void
    {
        if (is_dir($this->directory)) {
            $this->prepareDirectory();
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
foreach ($name in 'credentials', 'mosquitto.db', 'mosquitto.conf') {
    $path = Join-Path $brokerDirectory $name
    if (Test-Path -LiteralPath $path) {
        $item = Get-Item -LiteralPath $path -Force
        if ($item.PSIsContainer) { throw 'Unexpected broker file type' }
        Set-BrokerAccess $item
    }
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
        $processId = $this->powershell(<<<'PS'
if ($broker) { throw 'Broker is already running' }
$process = Start-Process -FilePath $executable -ArgumentList '-c mosquitto.conf' -WorkingDirectory $brokerDirectory -WindowStyle Hidden -PassThru
if ($process.WaitForExit(350)) { throw 'Broker exited at startup' }
$process.Id
PS, true, 'Mosquitto could not start with the saved configuration.');
        if (!ctype_digit($processId)) {
            throw new RuntimeException('Mosquitto did not return a process ID.');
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

    private function powershell(
        string $script,
        bool $capture = false,
        string $error = 'Windows could not manage the broker process.'
    ): string {
        $directory = str_replace("'", "''", str_replace('/', '\\', $this->directory));
        $bootstrap = <<<'PS'
$executable = [IO.Path]::GetFullPath((Join-Path $brokerDirectory 'runtime/mosquitto.exe'))
$broker = @(Get-Process -Name mosquitto -ErrorAction SilentlyContinue | Where-Object { $_.Path -ieq $executable })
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
