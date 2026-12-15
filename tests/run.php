<?php

declare(strict_types=1);

require_once __DIR__ . '/stubs/autoload.php';
require_once __DIR__ . '/mqtt5.php';
require_once __DIR__ . '/TopicObserverTest.php';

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

$root = dirname(__DIR__);
checkMqtt5Protocol();
checkMqtt5InboundValidation();
checkMqtt5Scram();
checkMqtt5TopicAliases();
checkMqtt5PacketLimits();
$library = json_decode(file_get_contents($root . '/library.json'), true, 512, JSON_THROW_ON_ERROR);
IPS\Kernel::reset();
checkMqtt5Debug($root . '/Mqtt5Client', $library['id']);
checkMqtt5PersistentSession($root . '/Mqtt5Client', $library['id']);
checkTopicObservers();
if ((PHP_OS_FAMILY === 'Windows' && strtolower(php_uname('m')) === 'amd64')
    || (PHP_OS_FAMILY === 'Linux' && in_array(strtolower(php_uname('m')), ['x86_64', 'aarch64', 'arm64', 'armv7l', 'armv8l'], true))) {
    checkMqtt5Transport();
    checkMqtt5GracefulTransport();
    checkMqtt5ReceiveWindowTransport();
}

echo "MQTT 5 client and socket checks passed.\n";
