<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\Broker;
use Burki24\MosquittoBroker\LinuxBroker;
use Burki24\MosquittoBroker\RaspberryPiAdoptionConfiguration;
use Burki24\MosquittoBroker\SymOsAdoptionSource;
use Burki24\MosquittoBroker\WindowsAdoptionConfiguration;
use Burki24\MosquittoBroker\WindowsBroker;

require_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/mqtt5.php';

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

function checkWindowsAdoptionConfiguration(): void
{
    $configuration = <<<'CONF'
# Settings from the existing Windows service.
listener 1884 0.0.0.0
protocol mqtt
allow_anonymous false
plugin C:\Program Files\mosquitto\mosquitto_password_file.dll
plugin_opt_password_file C:\ProgramData\Mosquitto\data\users.txt
persistence true
persistence_location C:\ProgramData\Mosquitto\data\
persistence_file state.db
CONF;
    $sourceDirectory = 'C:/Program Files/mosquitto';
    check(WindowsAdoptionConfiguration::read($configuration, $sourceDirectory) === [
        'port'        => 1884,
        'allowLan'    => true,
        'database'    => 'C:/ProgramData/Mosquitto/data/state.db',
        'credentials' => 'C:/ProgramData/Mosquitto/data/users.txt'
    ], 'The Windows service configuration did not preserve the listener, credentials and database.');
    $expanded = WindowsAdoptionConfiguration::read($configuration . "\nlistener 1885 127.0.0.1\ncertfile server.crt\nkeyfile server.key\nconnection old\naddress 127.0.0.1:29999\ntopic archive/# out 1", $sourceDirectory);
    check(count($expanded['profile']['listeners']) === 2 && isset($expanded['profile']['bridges']['old']), 'The Windows preview must include extra listeners and native bridges.');
    check(
        WindowsAdoptionConfiguration::read($configuration . "\nacl_file acl.txt", $sourceDirectory)['aclPath'] === "$sourceDirectory/acl.txt",
        'The Windows source ACL must be resolved from the service installation.'
    );
    foreach ([
        $configuration . "\nlistener 1884 127.0.0.1",
        $configuration . "\ninclude_dir C:\\custom",
        $configuration . "\nper_listener_settings true\nacl_file acl.txt",
        str_replace('C:\Program Files\mosquitto', 'C:\Other', $configuration),
        str_replace('allow_anonymous false', 'allow_anonymous true', $configuration),
        str_replace('state.db', 'NUL.txt', $configuration),
        str_replace('persistence true', 'persistence false', $configuration),
        str_replace('C:\ProgramData\Mosquitto\data', '//server/share', $configuration)
    ] as $unsupported) {
        try {
            WindowsAdoptionConfiguration::read($unsupported, $sourceDirectory);
        } catch (RuntimeException) {
            continue;
        }
        check(false, 'An unsupported Windows broker configuration was accepted.');
    }
}

function checkRaspberryPiAdoptionConfiguration(): void
{
    $main = <<<'CONF'
pid_file /run/mosquitto/mosquitto.pid
persistence true
persistence_location /var/lib/mosquitto/
log_dest file /var/log/mosquitto/mosquitto.log
include_dir /etc/mosquitto/conf.d
CONF;
    $listener = "listener 18844\nsocket_domain ipv4\nallow_anonymous false\npassword_file /etc/mosquitto/passwd";
    check(RaspberryPiAdoptionConfiguration::parse($main, [$listener]) === [
        'port'        => 18844,
        'allowLan'    => true,
        'database'    => '/var/lib/mosquitto/mosquitto.db',
        'credentials' => '/etc/mosquitto/passwd'
    ], 'The Raspberry Pi configuration did not preserve its listener, credentials and database.');
    check(
        RaspberryPiAdoptionConfiguration::parse($main, ["listener 18845 127.0.0.1\nallow_anonymous true"])['allowLan'] === false,
        'A local anonymous Raspberry Pi listener must remain loopback-only.'
    );
    $expanded = RaspberryPiAdoptionConfiguration::parse($main, [$listener . "\nlistener 18845 127.0.0.1\ncertfile /etc/mosquitto/test.crt\nkeyfile /etc/mosquitto/test.key"]);
    check(($expanded['profile']['listeners'][1]['tls']['certificate'] ?? '') === '/etc/mosquitto/test.crt', 'The Raspberry Pi preview must include its TLS listener.');
    check(
        RaspberryPiAdoptionConfiguration::parse($main, [$listener, 'acl_file /etc/mosquitto/acl'])['aclPath'] === '/etc/mosquitto/acl',
        'The Raspberry Pi config.d may provide the broker-wide ACL path.'
    );
    foreach ([
        $listener . "\nlistener 18844 127.0.0.1",
        $listener . "\ninclude_dir /tmp",
        $listener . "\ncertfile /etc/mosquitto/other.crt",
        str_replace('/etc/mosquitto/passwd', '/etc/shadow', $listener),
        str_replace('allow_anonymous false', 'allow_anonymous true', $listener),
        str_replace('socket_domain ipv4', 'socket_domain ipv6', $listener)
    ] as $unsupported) {
        try {
            RaspberryPiAdoptionConfiguration::parse($main, [$unsupported]);
        } catch (RuntimeException) {
            continue;
        }
        check(false, 'An unsupported Raspberry Pi broker configuration was accepted.');
    }
}

function checkSymOsAdoptionConfiguration(): void
{
    $config = <<<'CONF'
listener 18884 127.0.0.1
protocol mqtt
persistence true
persistence_location data/
allow_anonymous false
plugin runtime-arm64/usr/lib/mosquitto_password_file.so
plugin_opt_password_file credentials
CONF;
    check(SymOsAdoptionSource::parse($config) === [
        'port' => 18884, 'allowLan' => false, 'database' => 'data/mosquitto.db', 'credentials' => 'credentials'
    ], 'The SymOS broker settings were not preserved.');
    $expanded = SymOsAdoptionSource::parse($config . "\nlistener 18885 127.0.0.1\nconnection native\naddress 127.0.0.1:29999\nremote_clientid original-id\ntopic fixture");
    check(($expanded['profile']['bridges']['native']['options']['remote_clientid'] ?? '') === 'original-id', 'The portable SymOS preview must preserve a configured bridge ID.');
    check(SymOsAdoptionSource::parse($config . "\nacl_file data/acl")['aclPath'] === 'data/acl', 'The SymOS preview must accept a source-relative ACL.');
    foreach ([
        $config . "\nlistener 18884 127.0.0.1",
        $config . "\ninclude_dir ./config",
        str_replace('data/', '../data/', $config),
        str_replace('plugin_opt_password_file credentials', 'plugin_opt_password_file /etc/shadow', $config),
        str_replace('mosquitto_password_file.so', 'different.so', $config)
    ] as $unsupported) {
        try {
            SymOsAdoptionSource::parse($unsupported);
        } catch (RuntimeException) {
            continue;
        }
        check(false, 'An unsupported SymOS broker configuration was accepted.');
    }
}

function mqttConnectionTest(int $instance, string $username = '', #[SensitiveParameter] string $password = ''): string
{
    ob_start();
    try {
        IPS_RequestAction($instance, 'TestConnection', json_encode(['username' => $username, 'password' => $password], JSON_THROW_ON_ERROR));
        return (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

function availablePort(bool $brokerListener = false): array
{
    // Keep Windows broker listeners outside the default dynamic port range.
    $chooseBrokerPort = $brokerListener && PHP_OS_FAMILY === 'Windows';
    for ($attempt = 0; $attempt < ($chooseBrokerPort ? 16 : 1); ++$attempt) {
        $requested = $chooseBrokerPort ? random_int(20000, 29989) : 0;
        $listener = @stream_socket_server('tcp://127.0.0.1:' . $requested);
        if (is_resource($listener)) {
            $port = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
            return [$listener, $port];
        }
    }
    throw new RuntimeException('An isolated test port could not be allocated.');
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

function mqttConnect(int $port, int $version, string $user = '', string $password = '', bool $accepted = true, ?string $caFile = null)
{
    $context = stream_context_create($caFile === null ? [] : ['ssl' => ['cafile' => $caFile, 'peer_name' => '127.0.0.1']]);
    $socket = stream_socket_client(($caFile === null ? 'tcp' : 'tls') . '://127.0.0.1:' . $port, $errno, $error, 2, STREAM_CLIENT_CONNECT, $context);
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
require_once $modulePath . '/BridgeConfiguration.php';
require_once $modulePath . '/AdoptionProfile.php';
require_once $modulePath . '/WindowsAdoptionConfiguration.php';
require_once $modulePath . '/RaspberryPiAdoptionConfiguration.php';
require_once $modulePath . '/SymOsAdoptionSource.php';
checkMqtt5Protocol();
checkMqtt5InboundValidation();
checkMqtt5Scram();
checkMqtt5TopicAliases();
checkMqtt5PacketLimits();
checkBridgeConfiguration();
checkWindowsAdoptionConfiguration();
checkRaspberryPiAdoptionConfiguration();
checkSymOsAdoptionConfiguration();
$library = json_decode(file_get_contents($root . '/library.json'), true, 512, JSON_THROW_ON_ERROR);
IPS\Kernel::reset();
checkMqtt5Debug($root . '/Mqtt5Client', $library['id']);
checkMqtt5PersistentSession($root . '/Mqtt5Client', $library['id']);
if ((PHP_OS_FAMILY === 'Windows' && strtolower(php_uname('m')) === 'amd64')
    || (PHP_OS_FAMILY === 'Linux' && in_array(strtolower(php_uname('m')), ['x86_64', 'aarch64', 'arm64', 'armv7l', 'armv8l'], true))) {
    checkMqtt5Transport();
    checkMqtt5ReceiveWindowTransport();
}
IPS\Kernel::reset();
IPS\ModuleLoader::loadSingleModule($modulePath, $library['id']);

class FailingMaintenanceBroker extends Broker
{
    private bool $running = true;

    public function isRunning(): bool
    {
        return $this->running;
    }

    public function stop(): void
    {
        $this->running = false;
    }

    protected function runtimeFiles(): array
    {
        return ['broker.php'];
    }

    protected function prepareDirectory(): void
    {
    }

    protected function extractRuntime(string $work, string $runtime): void
    {
        mkdir($runtime);
        file_put_contents($runtime . '/broker.php', "<?php echo 'mosquitto version " . self::VERSION . "';");
    }

    protected function brokerCommand(string $runtime): array
    {
        return [PHP_BINARY, $runtime . '/broker.php'];
    }

    protected function passwordCommand(string $runtime): array
    {
        return $this->brokerCommand($runtime);
    }

    protected function passwordPlugin(): string
    {
        return 'unused';
    }

    protected function launch(int $port): void
    {
        if ($this->installedVersion() === self::VERSION) {
            file_put_contents($this->directory . '/mosquitto.db', 'database written by failed candidate');
            throw new RuntimeException('Simulated startup failure after writing MQTT data.');
        }
        check($port === 1883, 'Rollback must restart the original listener.');
        check(file_get_contents($this->directory . '/mosquitto.db') === 'previous database', 'Rollback must restore the database before restart.');
        $this->running = true;
    }
}

$fixture = sys_get_temp_dir() . '/mosquitto-rollback-' . bin2hex(random_bytes(8));
mkdir($fixture . '/runtime', 0700, true);
try {
    $previousConfig = "listener 1883 127.0.0.1\n";
    file_put_contents($fixture . '/runtime/broker.php', '<?php /* Previous runtime fixture. */');
    file_put_contents($fixture . '/runtime/version', '2.1.3');
    file_put_contents($fixture . '/mosquitto.conf', $previousConfig);
    file_put_contents($fixture . '/credentials', 'previous credentials');
    file_put_contents($fixture . '/mosquitto.db', 'previous database');
    $failingBroker = new FailingMaintenanceBroker($fixture);
    $failed = false;
    try {
        $failingBroker->maintain(true, 1884, false);
    } catch (RuntimeException $error) {
        $failed = $error->getMessage() === 'Broker maintenance failed. The previous broker is running again.';
    }
    check($failed && $failingBroker->isRunning() && $failingBroker->installedVersion() === '2.1.3', 'A failed update must restore and restart the previous broker.');
    check($failingBroker->appliedConfiguration() === $previousConfig && file_get_contents($fixture . '/credentials') === 'previous credentials', 'Rollback must preserve the previous configuration and credentials.');
    check(!file_exists($fixture . '/runtime-maintenance'), 'The rolled back transaction must be finalized.');
    $journal = $fixture . '/runtime-maintenance';
    mkdir($journal);
    rename($fixture . '/runtime', $journal . '/runtime');
    file_put_contents($journal . '/database', 'previous database');
    file_put_contents($journal . '/configuration', $previousConfig);
    file_put_contents($fixture . '/mosquitto.db', 'uncommitted database');
    $failingBroker->recoverMaintenance();
    check($failingBroker->installedVersion() === '2.1.3' && file_get_contents($fixture . '/mosquitto.db') === 'previous database', 'An interrupted runtime swap must recover the saved runtime and MQTT database.');
} finally {
    resetTestDirectory($fixture);
}

class MosquittoBrokerWithTestPlatform extends MosquittoBroker
{
    public array $formUpdates = [];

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

    protected function UpdateFormField(string $Field, string $Parameter, mixed $Value): bool
    {
        $this->formUpdates[$Field][$Parameter] = $Value;
        return parent::UpdateFormField($Field, $Parameter, $Value);
    }
}

// SymconStubs derives the kernel data path from PHP's process-specific sys_temp_dir.
$instance = IPS\ObjectManager::registerObject(1);
$definition = IPS\ModuleLoader::getModule($module['id']);
$definition['Class'] = MosquittoBrokerWithTestPlatform::class;
IPS\InstanceManager::createInstance($instance, $definition);
$interface = IPS\InstanceManager::getInstanceInterface($instance);
check($interface instanceof IPSModuleStrict, 'The broker is not a Strict module.');
$formFields = static fn (): array => array_column(
    json_decode($interface->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR)['elements'],
    null,
    'name'
);
$initialForm = $formFields();
$historyRows = static fn (): array => array_column(
    json_decode($interface->GetConfigurationForm(), true, 512, JSON_THROW_ON_ERROR)['actions'],
    null,
    'name'
)['ErrorHistoryPanel']['items'][0]['values'];
check($historyRows() === [], 'A new instance must have an empty error history.');
check($initialForm['BrokerOverview']['caption'] === 'Mosquitto is not installed. · Autostart off', 'The initial overview must show the installation and autostart state.');
check($initialForm['ActiveConnection']['caption'] === 'No active MQTT connection.', 'A fresh instance must show that it has no active connection.');
check(isset($initialForm['Port'], $initialForm['AllowLan'], $initialForm['CheckPortButton'], $initialForm['InstallAndStartButton']), 'The port settings and their buttons must share one Symcon form scope.');
check(
    $initialForm['AdoptionPanel']['visible'] === (WindowsBroker::isSupported() || in_array($interface->linuxTarget()[0], ['Raspberry Pi', 'SymBox'], true)),
    'Broker adoption must be offered on supported Windows, Raspberry Pi and SymBox platforms.'
);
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
    ob_start();
    IPS_RequestAction($instance, 'Start', 0);
    IPS_RequestAction($instance, 'Start', 0);
    ob_end_clean();
    $history = $historyRows();
    check(count($history) === 1 && $history[0]['message'] === 'Install Mosquitto before starting the broker.', 'Repeated identical failures must share one entry.');
    ob_start();
    for ($attempt = 0; $attempt < 12; $attempt++) {
        IPS_RequestAction($instance, $attempt % 2 === 0 ? 'Repair' : 'Start', 0);
    }
    $secret = bin2hex(random_bytes(12));
    IPS_RequestAction($instance, 'SaveCredentials', ['username' => 'mqtt-test', 'password' => $secret]);
    ob_end_clean();
    $history = $historyRows();
    check(count($history) === 10 && $history[0]['action'] === 'Save credentials', 'The history must retain the ten latest entries in descending order.');
    check(!str_contains(json_encode($history), $secret), 'The error history must not contain passwords.');
    check(json_decode($interface->formUpdates['ErrorHistory']['values'], true) === $history, 'The open and reopened forms must show the same history.');
    IPS_RequestAction($instance, 'CheckBroker', 0);
    check($initialForm['InstallAndStartButton']['visible'], 'A new instance must offer the combined install and start action.');
    if ($architecture !== '') {
        mkdir($runtimeDirectory . '/runtime', 0700, true);
        file_put_contents($runtimeDirectory . '/runtime/version', Broker::VERSION);
        check(!$broker->isInstalled(), 'A Windows runtime marker satisfied the Linux installation check.');
    }
    [$occupied, $occupiedPort] = availablePort(brokerListener: true);
    $occupiedSettings = ['port' => $occupiedPort, 'allowLan' => false];
    IPS_RequestAction($instance, 'CheckPort', $occupiedSettings);
    $portMessage = $interface->formUpdates['PortMessage']['caption'];
    check(preg_match('/^MQTT port ' . $occupiedPort . ' is unavailable\. Try port (\d+)\.$/', $portMessage, $suggestion) === 1, 'Checking a busy port must return a concrete suggestion.');
    check($occupiedPort !== (int) $suggestion[1] && IPS_GetProperty($instance, 'Port') === 1883 && statusIs($instance, 202), 'The port check must preserve the saved settings and instance status.');
    $available = stream_socket_server('tcp://127.0.0.1:' . $suggestion[1]);
    check(is_resource($available), 'The suggested port could not be bound.');
    fclose($available);

    IPS_RequestAction($instance, 'InstallAndStart', $occupiedSettings);
    check(statusIs($instance, 202) && str_contains($interface->formUpdates['OperationMessage']['caption'], 'Save the changed MQTT settings'), 'The combined action must ask the user to save edited settings before starting.');
    IPS_SetProperty($instance, 'Port', $occupiedPort);
    IPS_ApplyChanges($instance);
    ob_start();
    IPS_RequestAction($instance, 'InstallAndStart', $occupiedSettings);
    $operation = ob_get_clean();
    check(statusIs($instance, 206) && str_contains($operation, 'Try port ') && !$broker->isInstalled(), 'A busy port must prevent installation and offer an alternative.');
    fclose($occupied);

    IPS_SetProperty($instance, 'Port', (int) $suggestion[1]);
    IPS_ApplyChanges($instance);
    $settings = ['port' => (int) $suggestion[1], 'allowLan' => false];
    IPS_RequestAction($instance, 'CheckPort', json_encode($settings, JSON_THROW_ON_ERROR));
    $portMessage = $interface->formUpdates['PortMessage']['caption'];
    check($portMessage === "MQTT port {$settings['port']} is available.", "The port check rejected port {$settings['port']}: $portMessage");
    IPS_RequestAction($instance, 'InstallAndStart', json_encode($settings, JSON_THROW_ON_ERROR));
    $operationMessage = $interface->formUpdates['OperationMessage']['caption'] ?? '';
    check(statusIs($instance, 203), "The combined action did not queue installation on port {$settings['port']}: $operationMessage");
    IPS_RequestAction($instance, 'RunInstall', 0);
    $port = $settings['port'];
    $operationMessage = $interface->formUpdates['OperationMessage']['caption'] ?? '';
    check($broker->isInstalled(), "The installation timer did not install the broker for port $port: $operationMessage");
    check(statusIs($instance, IS_ACTIVE), "The installed broker did not become active on port $port: $operationMessage");
    check($interface->formUpdates['ActiveConnection']['caption'] === "Active MQTT connections: 127.0.0.1:$port", 'The open form must display the active listener after installation.');
    $runningForm = $formFields();
    $overview = 'Mosquitto version ' . Broker::VERSION;
    check($runningForm['BrokerOverview']['caption'] === "$overview · Autostart off" && $interface->formUpdates['BrokerOverview']['caption'] === "$overview · Autostart off", 'The open and reopened forms must show the installed version.');
    check($runningForm['ActiveConnection']['caption'] === "Active MQTT connections: 127.0.0.1:$port" && !$runningForm['InstallAndStartButton']['visible'], 'The reopened form must display the active listener and hide the completed installation action.');
    IPS_RequestAction($instance, 'CheckPort', $settings);
    check($interface->formUpdates['PortMessage']['caption'] === "MQTT port $port is in use by this broker.", 'The broker must recognize its own listener when checking a port.');
    if ($architecture !== '') {
        check(is_file($runtimeDirectory . '/runtime-' . $architecture . '/usr/sbin/mosquitto'), 'The Linux package used the wrong runtime directory.');
        check(file_get_contents($runtimeDirectory . '/runtime/version') === Broker::VERSION, 'Installing on Linux changed the Windows runtime marker.');
    }
    IPS_RequestAction($instance, 'Install', 0);
    check(statusIs($instance, IS_ACTIVE), 'An already installed broker must stay active.');

    IPS_SetProperty($instance, 'AllowLan', true);
    IPS_ApplyChanges($instance);
    check(statusIs($instance, 204), 'A LAN listener must require saved credentials.');
    IPS_SetProperty($instance, 'AllowLan', false);
    if ($architecture !== '') {
        IPS_SetProperty($instance, 'Port', 188);
        IPS_ApplyChanges($instance);
        check(statusIs($instance, 204), 'The Linux broker must reject reserved ports.');
    }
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
    check($formFields()['ActiveConnection']['caption'] === "Active MQTT connections: 127.0.0.1:$port", 'The form must keep displaying the running port while a saved change is pending.');
    check(mqttConnectionTest($instance) === 'MQTT connection successful.' && statusIs($instance, 205), 'The anonymous connection test must use the active port and preserve the pending status.');
    ob_start();
    IPS_RequestAction($instance, 'Start', 0);
    $operation = ob_get_clean();
    check(statusIs($instance, 206) && str_contains($operation, 'Try port '), 'A busy port must produce an actionable failure.');
    check($interface->formUpdates['ActiveConnection']['caption'] === "Active MQTT connections: 127.0.0.1:$port", 'A rejected port change must keep displaying the running listener.');
    fclose(mqttConnect($port, 5));
    fclose($occupied);
    IPS_RequestAction($instance, 'Start', 0);
    $port = $occupiedPort;
    check(statusIs($instance, IS_ACTIVE) && $interface->formUpdates['ActiveConnection']['caption'] === "Active MQTT connections: 127.0.0.1:$port", 'A successful port change must update the displayed listener.');
    fclose(mqttConnect($port, 5));

    $password = bin2hex(random_bytes(42));
    IPS_RequestAction($instance, 'SaveCredentials', json_encode(['username' => 'mqtt-test', 'password' => $password], JSON_THROW_ON_ERROR));
    check($broker->hasCredentials() && statusIs($instance, 205), 'Saved credentials need to mark the running configuration as pending.');
    check(!str_contains(file_get_contents($runtimeDirectory . '/credentials'), $password), 'The password file contains plaintext.');
    check(!str_contains(IPS_GetConfiguration($instance), $password), 'The module properties contain the MQTT password.');
    IPS_RequestAction($instance, 'Start', 0);
    check(statusIs($instance, IS_ACTIVE), 'The broker did not restart with the saved credentials.');
    $rejected = 'The MQTT port is reachable, but the broker rejected the login.';
    check(mqttConnectionTest($instance) === $rejected && mqttConnectionTest($instance, 'mqtt-test', 'incorrect-test-password') === $rejected, 'The connection test must report rejected anonymous and incorrect logins.');
    check(mqttConnectionTest($instance, 'mqtt-test', $password) === 'MQTT connection successful.', 'The connection test must accept valid credentials with a multi-byte MQTT packet length.');
    check(statusIs($instance, IS_ACTIVE) && $interface->formUpdates['TestPassword']['value'] === '', 'The connection test must clear the password field and preserve the running status.');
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

    $runtime = $runtimeDirectory . ($architecture === '' ? '/runtime' : '/runtime-' . $architecture);
    $license = $runtime . ($architecture === '' ? '/epl-v20' : '/usr/share/licenses/mosquitto/epl-v20');
    $properties = IPS_GetConfiguration($instance);
    $credentials = file_get_contents($runtimeDirectory . '/credentials');
    unlink($license);
    IPS_RequestAction($instance, 'CheckBroker', 0);
    check(statusIs($instance, 208) && $interface->formUpdates['RepairButton']['enabled'], 'An incomplete installation must offer repair.');
    IPS_RequestAction($instance, 'Repair', 0);
    check(statusIs($instance, 207), 'Repair must run in the background.');
    IPS_RequestAction($instance, 'RunMaintenance', 0);
    check(is_file($license) && statusIs($instance, IS_ACTIVE), 'Repair must replace the missing files and restart the running broker.');
    check(!$interface->formUpdates['UpdateButton']['enabled'], 'The current version must not offer an update.');

    // Exercise the version transition with the pinned package in this repeatable integration test.
    IPS_RequestAction($instance, 'Stop', 0);
    check(statusIs($instance, IS_INACTIVE), 'The update test must begin with a stopped broker.');
    file_put_contents($runtime . '/version', '2.1.3');
    IPS_RequestAction($instance, 'CheckBroker', 0);
    check($interface->formUpdates['UpdateButton']['enabled'], 'An older managed version must offer an update.');
    IPS_RequestAction($instance, 'Update', 0);
    check(statusIs($instance, 207), 'The update must run in the background.');
    IPS_RequestAction($instance, 'RunMaintenance', 0);
    check($broker->installedVersion() === Broker::VERSION && statusIs($instance, IS_ACTIVE), 'The update must replace the old runtime and restart the broker.');
    check(IPS_GetConfiguration($instance) === $properties && file_get_contents($runtimeDirectory . '/credentials') === $credentials, 'Maintenance must preserve the saved settings and credentials.');

    IPS_RequestAction($instance, 'Stop', 0);
    check(statusIs($instance, IS_INACTIVE) && !$broker->isRunning(), 'The Stop action did not shut down the broker.');
    check($formFields()['ActiveConnection']['caption'] === 'No active MQTT connection.', 'A stopped instance must no longer display an active connection.');
    check(mqttConnectionTest($instance, 'mqtt-test', $password) === 'The MQTT port of this broker is unreachable.' && statusIs($instance, IS_INACTIVE), 'The connection test must distinguish a stopped broker from a rejected login.');
    if ($architecture !== '') {
        file_put_contents($runtimeDirectory . '/broker.pid', (string) getmypid());
        check(!$broker->isRunning(), 'The broker mistook a recycled PID for its running process.');
        IPS_RequestAction($instance, 'Stop', 0);
        check(statusIs($instance, IS_INACTIVE), 'A stale PID prevented the Stop action.');
    }
    IPS_SetProperty($instance, 'AutoStart', true);
    IPS_ApplyChanges($instance);
    check($formFields()['BrokerOverview']['caption'] === "$overview · Autostart on" && $interface->formUpdates['BrokerOverview']['caption'] === "$overview · Autostart on", 'Applying the autostart setting must update the overview.');
    $interface->MessageSink(time(), 0, IPS_KERNELSTARTED, []);
    check(statusIs($instance, IS_ACTIVE) && $broker->isRunning(), 'The kernel startup message did not autostart the installed broker.');
    $subscriber = mqttConnect($port, 5, 'mqtt-test', $password);
    sendPacket($subscriber, 0x82, pack('n', 3) . "\0" . mqttString($topic) . "\0");
    check(readPacket($subscriber)[0] === 0x90, 'The MQTT 5 client could not subscribe after the restart.');
    check(readPacket($subscriber) === [0x31, mqttString($topic) . "\0persisted payload"], 'The retained message did not survive the restart.');
    fclose($subscriber);
    checkBrokerLastWill($port, $password);
    checkBrokerBridge($definition, $instance, $port, $password);
    checkBrokerAccounts($instance, $port, $runtimeDirectory, $password);
    $interface->MessageSink(time(), 0, IPS_KERNELSHUTDOWN, []);
    check(!$broker->isRunning(), 'The kernel shutdown message did not stop the broker.');
    $target = $architecture === '' ? 'Windows x64' : "$platform ($architecture)";
    echo 'Symcon stub lifecycle and Mosquitto ' . Broker::VERSION . " for $target passed.\n";
} finally {
    $broker->stop();
    resetTestDirectory($runtimeDirectory);
}
