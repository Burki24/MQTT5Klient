<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\BridgeConfiguration;
use Burki24\MosquittoBroker\Mqtt5\Packet;
use Burki24\MosquittoBroker\Mqtt5\Session;

require_once __DIR__ . '/../Mqtt5Client/Packet.php';
require_once __DIR__ . '/../Mqtt5Client/Session.php';

function checkMqtt5Protocol(): void
{
    $session = new Session([
        'phase'  => 'connecting', 'identifier' => 0, 'keepAlive' => 30,
        'limits' => [], 'subscribe' => [], 'outgoing' => [], 'incoming' => []
    ]);
    $connection = Packet::connect('test', 'user', 'password', 30);
    check(str_contains($connection, "\x00\x04MQTT\x05\xc2"), 'CONNECT must select MQTT 5 with authentication and Clean Start.');
    $response = "\x20\x03\x00\x00\x00";
    check($session->receive(...Packet::takeFrame($response)) === ['connected' => true], 'A valid CONNACK did not establish the session.');

    $payload = str_repeat("\x00\xff", 70);
    [$id, $packet] = $session->publish('test/topic', $payload, 2, true, [
        'ContentType'     => 'application/octet-stream',
        'CorrelationData' => 'AP8=',
        'UserProperties'  => [['name', 'first'], ['name', 'second']]
    ]);
    $buffer = substr($packet, 0, 2);
    check(Packet::takeFrame($buffer) === null, 'A fragmented variable-length header must be buffered.');
    $buffer .= substr($packet, 2) . "\xd0\x00";
    [$header, $publish] = Packet::takeFrame($buffer);
    check($header === 0x35 && $buffer === "\xd0\x00", 'The parser must preserve a coalesced second frame.');
    $ack = $session->receive($header, $publish);
    check($ack === ['reply' => "\x50\x02" . pack('n', $id)], 'Incoming QoS 2 must wait for PUBREL.');
    $ack = $session->receive(0x50, new Packet(pack('n', $id)));
    check($ack === ['reply' => "\x62\x02" . pack('n', $id)], 'Outgoing QoS 2 did not advance to PUBREL.');
    $message = $session->receive(0x62, new Packet(pack('n', $id)));
    check(
        base64_decode($message['message']['PayloadBase64'], true) === $payload
        && $message['message']['Properties']['CorrelationData'] === 'AP8='
        && $message['message']['Properties']['UserProperties'] === [['name', 'first'], ['name', 'second']],
        'The MQTT payload or properties were altered.'
    );
    check($session->receive(0x62, new Packet(pack('n', $id)))['message'] === null, 'Repeated PUBREL delivered the same publication twice.');
    check($session->receive(0x70, new Packet(pack('n', $id))) === ['publication' => ['PacketId' => $id, 'ReasonCode' => 0]], 'The QoS 2 completion was not reported.');

    $session->state['phase'] = 'connecting';
    try {
        $session->receive(0x20, new Packet("\x00\x87\x00"));
        check(false, 'A rejected MQTT 5 login was treated as successful.');
    } catch (RuntimeException $error) {
        check($error->getCode() === 0x87, 'The MQTT 5 login reason code was discarded.');
    }
}

function checkBridgeConfiguration(): void
{
    $routes = [
        ['Name' => 'peer', 'Host' => '127.0.0.1', 'Port' => 1884, 'Direction' => 'both', 'QoS' => 1, 'Topic' => 'mesh/#', 'LocalPrefix' => 'a/'],
        ['Name' => 'peer', 'Host' => '127.0.0.1', 'Port' => 1884, 'Direction' => 'out', 'QoS' => 0, 'Topic' => 'telemetry/+']
    ];
    $config = BridgeConfiguration::render(json_encode($routes, JSON_THROW_ON_ERROR), '{}', 1883, 'test');
    check(
        substr_count($config, "connection peer\n") === 1 && str_contains($config, "bridge_protocol_version mqttv50\n")
        && str_contains($config, "topic mesh/# both 1 a/ \"\"\n") && str_contains($config, "topic telemetry/+ out 0\n"),
        'Bridge rules must share the MQTT 5 connection and preserve the prefixes and direction.'
    );
    $login = '{"peer":{"target":"127.0.0.1:1885","username":"test","password":"test-password"}}';
    $config = BridgeConfiguration::render(json_encode($routes, JSON_THROW_ON_ERROR), $login, 1883, 'test');
    check(!str_contains($config, 'remote_password'), 'Bridge credentials must not be sent to a changed destination.');
    foreach (['Port' => 1883, 'Host' => "broker\nlistener 9999", 'Topic' => 'mesh/#/unexpected'] as $field => $invalid) {
        $invalidRoute = [[$field => $invalid] + $routes[0]];
        try {
            BridgeConfiguration::render(json_encode($invalidRoute, JSON_THROW_ON_ERROR), '{}', 1883, 'test');
        } catch (RuntimeException) {
            continue;
        }
        check(false, 'An invalid bridge rule was accepted.');
    }
}

function checkBrokerBridge(array $definition, int $first, int $firstPort, #[SensitiveParameter] string $password): void
{
    [$testPortSocket, $secondPort] = availablePort();
    fclose($testPortSocket);
    $second = IPS\ObjectManager::registerObject(1);
    IPS\InstanceManager::createInstance($second, $definition);
    $directory = rtrim(IPS_GetKernelDir(), '/\\') . '/MosquittoBroker/' . $second;
    try {
        IPS_SetProperty($second, 'Port', $secondPort);
        IPS_ApplyChanges($second);
        IPS_RequestAction($second, 'InstallAndStart', 0);
        IPS_RequestAction($second, 'RunInstall', 0);
        check(statusIs($second, IS_ACTIVE), 'The second broker did not start.');

        $topic = 'bridge-test/' . bin2hex(random_bytes(5));
        $routes = [
            ['Name'     => 'peer', 'Host' => '127.0.0.1', 'Port' => $firstPort, 'Direction' => 'both', 'QoS' => 1,
                'Topic' => $topic . '/#', 'LocalPrefix' => 'second/', 'RemotePrefix' => 'first/']
        ];
        IPS_SetProperty($second, 'Bridges', json_encode($routes, JSON_THROW_ON_ERROR));
        IPS_ApplyChanges($second);
        IPS_RequestAction($second, 'SaveBridgeCredentials', json_encode(['name' => 'peer', 'username' => 'mqtt-test', 'password' => $password], JSON_THROW_ON_ERROR));
        IPS_RequestAction($second, 'Start', 0);
        check(statusIs($second, IS_ACTIVE) && statusIs($first, IS_ACTIVE), 'The bridge configuration did not apply.');
        $firstSocket = mqttConnect($firstPort, 5, 'mqtt-test', $password);
        $secondSocket = mqttConnect($secondPort, 5);
        try {
            sendPacket($firstSocket, 0x82, "\0\x01\0" . mqttString("first/$topic/from-second") . "\0");
            sendPacket($secondSocket, 0x82, "\0\x01\0" . mqttString("second/$topic/from-first") . "\0");
            check(readPacket($firstSocket)[0] === 0x90 && readPacket($secondSocket)[0] === 0x90, 'The bridge test subscribers were not ready.');
            $fromFirst = null;
            $fromSecond = null;
            $deadline = microtime(true) + 8;
            do {
                $readable = [];
                if ($fromSecond === null) {
                    sendPacket($secondSocket, 0x31, mqttString("second/$topic/from-second") . "\0second");
                    $readable[] = $firstSocket;
                }
                if ($fromFirst === null) {
                    sendPacket($firstSocket, 0x31, mqttString("first/$topic/from-first") . "\0first");
                    $readable[] = $secondSocket;
                }
                $write = $errors = null;
                stream_select($readable, $write, $errors, 0, 300000);
                foreach ($readable as $socket) {
                    if ($socket === $firstSocket) {
                        $fromSecond = readPacket($socket);
                    } else {
                        $fromFirst = readPacket($socket);
                    }
                }
            } while (($fromFirst === null || $fromSecond === null) && microtime(true) < $deadline);
            [$header, $payload] = $fromSecond ?? [0, ''];
            check(($header & 0xfe) === 0x30 && $payload === mqttString("first/$topic/from-second") . "\0second", 'The authenticated bridge did not forward the outgoing publication.');
            [$header, $payload] = $fromFirst ?? [0, ''];
            check(($header & 0xfe) === 0x30 && $payload === mqttString("second/$topic/from-first") . "\0first", 'The authenticated bridge did not forward the incoming publication.');
        } finally {
            fclose($firstSocket);
            fclose($secondSocket);
        }
    } finally {
        IPS_RequestAction($second, 'Stop', 0);
        IPS_DeleteInstance($second);
        resetTestDirectory($directory);
    }
}
