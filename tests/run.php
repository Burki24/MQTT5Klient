<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\Broker;
use Burki24\MosquittoBroker\LinuxBroker;
use Burki24\MosquittoBroker\WindowsBroker;

require_once __DIR__ . '/stubs/autoload.php';

function check(bool $result, string $description): void
{
    if (!$result) {
        throw new RuntimeException($description);
    }
}

function statusIs(int $instance, int $status): bool
{
    return IPS_GetInstance($instance)['InstanceStatus'] === $status;
}

function availablePort(): array
{
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    check(is_resource($listener), 'An isolated test port could not be allocated.');
    $port = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
    return [$listener, $port];
}

function mqttString(string $value): string
{
    return pack('n', strlen($value)) . $value;
}

function sendPacket($socket, int $type, string $body): void
{
    check(strlen($body) < 128, 'The test packet is too large.');
    $packet = chr($type) . chr(strlen($body)) . $body;
    check(fwrite($socket, $packet) === strlen($packet), 'The MQTT packet could not be sent.');
}

function readPacket($socket): array
{
    $header = stream_get_contents($socket, 2);
    check(strlen($header) === 2 && ord($header[1]) < 128, 'The test MQTT response has an unexpected header.');
    $length = ord($header[1]);
    $body = stream_get_contents($socket, $length);
    check(strlen($body) === $length, 'The test MQTT response was incomplete.');
    return [ord($header[0]), $body];
}

function mqttConnect(int $port, int $version, string $user = '', string $password = '', bool $accepted = true)
{
    $socket = stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 2);
    check(is_resource($socket), 'The MQTT broker could not be reached.');
    stream_set_timeout($socket, 3);
    $flags = $user === '' ? 0x02 : 0xc2;
    $body = mqttString('MQTT') . chr($version) . chr($flags) . pack('n', 20);
    $body .= $version === 5 ? "\0" : '';
    $body .= mqttString('test-' . bin2hex(random_bytes(4)));
    if ($user !== '') {
        $body .= mqttString($user) . mqttString($password);
    }
    sendPacket($socket, 0x10, $body);
    [$type, $response] = readPacket($socket);
    $reason = ord($response[1] ?? "\xff");
    check($type === 0x20, 'The broker did not return CONNACK.');
    check($accepted ? $reason === 0 : in_array($reason, [0x86, 0x87], true), 'The broker returned an unexpected authentication result.');
    return $socket;
}

function resetTestDirectory(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        if ($file->isDir() && !$file->isLink()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($directory);
}

$root = dirname(__DIR__);
$modulePath = $root . '/MosquittoBroker';
$module = json_decode(file_get_contents($modulePath . '/module.json'), true, 512, JSON_THROW_ON_ERROR);
$library = json_decode(file_get_contents($root . '/library.json'), true, 512, JSON_THROW_ON_ERROR);
IPS\Kernel::reset();
IPS\ModuleLoader::loadSingleModule($modulePath, $library['id']);

class MosquittoBrokerWithTestPlatform extends MosquittoBroker
{
    public function linuxTarget(): array
    {
        $machine = strtolower(php_uname('m'));
        if (PHP_OS_FAMILY === 'Linux' && preg_match('/^(aarch64|arm)/', $machine) === 1) {
            $platform = in_array('--symbox', $_SERVER['argv'], true) ? 'SymBox' : 'Raspberry Pi';
            return [$platform, PHP_INT_SIZE === 8 ? 'arm64' : 'armhf'];
        }
        return ['Stubs', ''];
    }

    protected function getTime(): int
    {
        return time();
    }
}

// SymconStubs derives the kernel data path from PHP's process-specific sys_temp_dir.
$instance = IPS\ObjectManager::registerObject(1);
$definition = IPS\ModuleLoader::getModule($module['id']);
$definition['Class'] = MosquittoBrokerWithTestPlatform::class;
IPS\InstanceManager::createInstance($instance, $definition);
$interface = IPS\InstanceManager::getInstanceInterface($instance);
check($interface instanceof IPSModuleStrict, 'The broker is not a Strict module.');
check(IPS_GetProperty($instance, 'Port') === 1883, 'The default MQTT port is incorrect.');
check(!IPS_GetProperty($instance, 'AllowLan') && !IPS_GetProperty($instance, 'AutoStart'), 'LAN access or autostart is enabled by default.');

check(!LinuxBroker::isSupported('SymBox', 'armhf'), 'SymOS support must be restricted to arm64.');
check(!LinuxBroker::isSupported('Ubuntu', 'arm64'), 'An unlisted Linux platform must stay unsupported.');
[$platform, $architecture] = $interface->linuxTarget();
if (in_array('--symbox', $_SERVER['argv'], true)) {
    check($platform === 'SymBox' && $architecture === 'arm64', 'The SymBox integration test requires arm64 Linux.');
}
if (!WindowsBroker::isSupported() && $architecture === '') {
    check(statusIs($instance, 201), 'Unsupported platforms must still allow creating and configuring the instance.');
    echo "Symcon module checks passed. Broker integration requires Windows x64 or ARM Linux.\n";
    exit(0);
}

$runtimeDirectory = rtrim(IPS_GetKernelDir(), '/\\') . '/MosquittoBroker/' . $instance;
check(!file_exists($runtimeDirectory), 'The test requires a fresh, isolated broker data directory.');
$broker = $architecture === '' ? new WindowsBroker($runtimeDirectory) : new LinuxBroker($runtimeDirectory, $architecture);
try {
    check(statusIs($instance, 202), 'A new instance must report that Mosquitto is missing.');
    if ($architecture !== '') {
        mkdir($runtimeDirectory . '/runtime', 0700, true);
        file_put_contents($runtimeDirectory . '/runtime/version', Broker::VERSION);
        check(!$broker->isInstalled(), 'A Windows runtime marker satisfied the Linux installation check.');
    }
    IPS_RequestAction($instance, 'Install', 0);
    check(statusIs($instance, 203), 'The install button must queue the installation.');
    IPS_RequestAction($instance, 'RunInstall', 0);
    check($broker->isInstalled() && statusIs($instance, IS_INACTIVE), 'The official broker package was not installed correctly.');
    if ($architecture !== '') {
        check(is_file($runtimeDirectory . '/runtime-' . $architecture . '/usr/sbin/mosquitto'), 'The Linux package used the wrong runtime directory.');
        check(file_get_contents($runtimeDirectory . '/runtime/version') === Broker::VERSION, 'Installing on Linux changed the Windows runtime marker.');
    }
    IPS_RequestAction($instance, 'Install', 0);
    check(statusIs($instance, IS_INACTIVE), 'An already installed broker must stay installed.');

    IPS_SetProperty($instance, 'AllowLan', true);
    IPS_ApplyChanges($instance);
    check(statusIs($instance, 204), 'A LAN listener must require saved credentials.');
    IPS_SetProperty($instance, 'AllowLan', false);
    if ($architecture !== '') {
        IPS_SetProperty($instance, 'Port', 188);
        IPS_ApplyChanges($instance);
        check(statusIs($instance, 204), 'The Linux broker must reject reserved ports.');
    }
    [$reservation, $port] = availablePort();
    fclose($reservation);
    IPS_SetProperty($instance, 'Port', $port);
    IPS_ApplyChanges($instance);
    IPS_RequestAction($instance, 'Start', 0);
    check(statusIs($instance, IS_ACTIVE), 'The Start action did not start the broker.');
    if ($architecture !== '') {
        $pid = (int) file_get_contents($runtimeDirectory . '/broker.pid');
        $identity = file_get_contents('/proc/' . $pid . '/status');
        check(preg_match('/^Uid:\s+\d+\s+([1-9]\d*)/m', $identity) === 1, 'The Linux broker retained root privileges.');
    }

    $topic = 'local-test/retained';
    $publisher = mqttConnect($port, 4);
    $subscriber = mqttConnect($port, 5);
    sendPacket($subscriber, 0x82, pack('n', 1) . "\0" . mqttString($topic) . "\0");
    check(readPacket($subscriber)[0] === 0x90, 'The MQTT 5 client could not subscribe.');
    sendPacket($publisher, 0x30, mqttString($topic) . 'shared payload');
    check(readPacket($subscriber) === [0x30, mqttString($topic) . "\0shared payload"], 'MQTT 3.1.1 and MQTT 5 clients could not exchange a message.');
    fclose($publisher);
    fclose($subscriber);

    [$occupied, $occupiedPort] = availablePort();
    IPS_SetProperty($instance, 'Port', $occupiedPort);
    IPS_ApplyChanges($instance);
    check(statusIs($instance, 205), 'A saved port change must be indicated while the current broker is running.');
    ob_start();
    IPS_RequestAction($instance, 'Start', 0);
    $operation = ob_get_clean();
    check(statusIs($instance, 206) && $operation !== '', 'A busy port must produce an actionable failure.');
    fclose($occupied);
    fclose(mqttConnect($port, 5));
    IPS_SetProperty($instance, 'Port', $port);
    IPS_ApplyChanges($instance);

    $password = 'Local-test-' . bin2hex(random_bytes(12));
    IPS_RequestAction($instance, 'SaveCredentials', ['username' => 'mqtt-test', 'password' => $password]);
    check($broker->hasCredentials() && statusIs($instance, 205), 'Saved credentials need to mark the running configuration as pending.');
    check(!str_contains(file_get_contents($runtimeDirectory . '/credentials'), $password), 'The password file contains plaintext.');
    check(!str_contains(IPS_GetConfiguration($instance), $password), 'The module properties contain the MQTT password.');
    IPS_RequestAction($instance, 'Start', 0);
    check(statusIs($instance, IS_ACTIVE), 'The broker did not restart with the saved credentials.');
    fclose(mqttConnect($port, 5, '', '', false));
    fclose(mqttConnect($port, 5, 'mqtt-test', 'incorrect-test-password', false));
    $publisher = mqttConnect($port, 4, 'mqtt-test', $password);
    $subscriber = mqttConnect($port, 5, 'mqtt-test', $password);
    sendPacket($subscriber, 0x82, pack('n', 2) . "\0" . mqttString($topic) . "\0");
    check(readPacket($subscriber)[0] === 0x90, 'The authenticated MQTT 5 client could not subscribe.');
    sendPacket($publisher, 0x31, mqttString($topic) . 'persisted payload');
    check(readPacket($subscriber) === [0x30, mqttString($topic) . "\0persisted payload"], 'The authenticated retained publication did not arrive.');
    fclose($publisher);
    fclose($subscriber);

    IPS_RequestAction($instance, 'Stop', 0);
    check(statusIs($instance, IS_INACTIVE) && !$broker->isRunning(), 'The Stop action did not shut down the broker.');
    if ($architecture !== '') {
        file_put_contents($runtimeDirectory . '/broker.pid', (string) getmypid());
        check(!$broker->isRunning(), 'The broker mistook a recycled PID for its running process.');
        IPS_RequestAction($instance, 'Stop', 0);
        check(statusIs($instance, IS_INACTIVE), 'A stale PID prevented the Stop action.');
    }
    IPS_SetProperty($instance, 'AutoStart', true);
    IPS_ApplyChanges($instance);
    $interface->MessageSink(time(), 0, IPS_KERNELSTARTED, []);
    check(statusIs($instance, IS_ACTIVE) && $broker->isRunning(), 'The kernel startup message did not autostart the installed broker.');
    $subscriber = mqttConnect($port, 5, 'mqtt-test', $password);
    sendPacket($subscriber, 0x82, pack('n', 3) . "\0" . mqttString($topic) . "\0");
    check(readPacket($subscriber)[0] === 0x90, 'The MQTT 5 client could not subscribe after the restart.');
    check(readPacket($subscriber) === [0x31, mqttString($topic) . "\0persisted payload"], 'The retained message did not survive the restart.');
    fclose($subscriber);
    $interface->MessageSink(time(), 0, IPS_KERNELSHUTDOWN, []);
    check(!$broker->isRunning(), 'The kernel shutdown message did not stop the broker.');
    $target = $architecture === '' ? 'Windows x64' : "$platform ($architecture)";
    echo 'Symcon stub lifecycle and Mosquitto ' . Broker::VERSION . " for $target passed.\n";
} finally {
    $broker->stop();
    resetTestDirectory($runtimeDirectory);
}
