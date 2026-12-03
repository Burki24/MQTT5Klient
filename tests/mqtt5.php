<?php

declare(strict_types=1);

use Burki24\MosquittoBroker\BridgeConfiguration;
use Burki24\MosquittoBroker\Mqtt5\BrokerEndpoint;
use Burki24\MosquittoBroker\Mqtt5\DataFlow;
use Burki24\MosquittoBroker\Mqtt5\Packet;
use Burki24\MosquittoBroker\Mqtt5\ProtocolError;
use Burki24\MosquittoBroker\Mqtt5\ScramSha256;
use Burki24\MosquittoBroker\Mqtt5\Session;
use Burki24\MosquittoBroker\Mqtt5\Transport;
use Burki24\MosquittoBroker\Mqtt5\TransportRequirement;

require_once __DIR__ . '/../libs/Mqtt5DataFlow.php';
require_once __DIR__ . '/../Mqtt5Client/Packet.php';
require_once __DIR__ . '/../Mqtt5Client/Session.php';
require_once __DIR__ . '/../Mqtt5Socket/BrokerEndpoint.php';
require_once __DIR__ . '/../Mqtt5Socket/Transport.php';

function checkMqtt5Transport(): void
{
    check(stream_wrapper_unregister('http'), 'The test could not disable PHP HTTP streams.');
    try {
        Transport::checkRequirements();
        check(false, 'The transport must detect a missing HTTP stream wrapper before starting.');
    } catch (TransportRequirement $error) {
        check($error->getCode() === TransportRequirement::HTTP_STREAMS, 'The missing HTTP stream wrapper must produce its own diagnostic.');
    } finally {
        stream_wrapper_restore('http');
    }

    [$listener, $port] = availablePort();
    $worker = null;
    $peer = null;
    try {
        $worker = Transport::start('127.0.0.1:' . $port, null, IPS_GetKernelDir());
        $peer = stream_socket_accept($listener, 3);
        check(is_resource($peer), 'The independent MQTT worker did not connect.');
        stream_set_timeout($peer, 3);
        $unauthorized = ['Token' => str_repeat('0', 64)] + $worker;
        check(Transport::request($unauthorized, '/poll')[0] === 403, 'The control socket must require the startup token.');

        $ping = "\xc0\x00";
        check(Transport::request($worker, '/send', $ping)[0] === 204 && fread($peer, 2) === $ping, 'The worker did not forward outgoing packets.');
        $wire = Packet::frame(0x34, str_repeat("\0\xff", 450 * 1024));
        fwrite($peer, substr($wire, 0, 3));
        check(Transport::request($worker, '/poll')[0] === 204, 'The worker exposed a partial MQTT packet.');
        $rest = substr($wire, 3);
        while ($rest !== '') {
            $written = fwrite($peer, $rest);
            check($written > 0, 'Could not deliver the test packet to the worker.');
            $rest = substr($rest, $written);
        }
        $await = static function (int $expected) use ($worker): array
        {
            $deadline = microtime(true) + 3;
            do {
                $response = Transport::request($worker, '/poll');
                if ($response[0] === $expected) {
                    return $response;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            return $response;
        };
        check($await(200) === [200, $wire], 'A large, fragmented packet was changed by the worker.');
        check(Transport::request($worker, '/hold?id=1')[0] === 204, 'The worker did not retain the incoming QoS 2 frame.');
        check(Transport::request($worker, '/release?id=1&deliver=1') === [200, $wire], 'The worker altered the retained QoS 2 frame.');
        fclose($peer);
        $peer = null;
        check($await(502) === [502, 'tcp-closed'], 'The worker did not report the disconnected broker.');
    } finally {
        if (is_resource($peer)) {
            fclose($peer);
        }
        fclose($listener);
        if ($worker !== null) {
            try {
                Transport::request($worker, '/stop');
            } catch (RuntimeException) {
                // The worker may close its listener before the final response reaches the test.
            }
        }
    }
}

function checkMqtt5ReceiveWindowTransport(): void
{
    [$listener, $port] = availablePort();
    $worker = null;
    $peer = null;
    try {
        $worker = Transport::start('127.0.0.1:' . $port, null, IPS_GetKernelDir());
        $peer = stream_socket_accept($listener, 3);
        check(is_resource($peer), 'The receive-window test peer did not connect.');
        stream_set_timeout($peer, 3);
        $publish = static function (int $header, int $id) use ($peer, $worker): array
        {
            $identifier = $id === 0 ? '' : pack('n', $id);
            sendPacket($peer, $header, mqttString('fixture') . $identifier . "\0payload");
            $deadline = microtime(true) + 3;
            do {
                $response = Transport::request($worker, '/poll');
                if ($response[0] !== 202 && $response[0] !== 204) {
                    return $response;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            return $response;
        };
        $limit = Packet::RECEIVE_MAXIMUM;
        for ($id = 1; $id < $limit; $id++) {
            check($publish(0x34, $id)[0] === 200, 'A QoS 2 packet did not fit in the receive window.');
        }
        check($publish(0x32, $limit)[0] === 200, 'QoS 1 must be accepted in the last free slot.');
        $packetId = pack('n', $limit);
        $ack = Packet::frame(0x40, $packetId) . "\xc0\0";
        check(Transport::request($worker, '/send', $ack)[0] === 204 && readPacket($peer) === [0x40, $packetId]
            && readPacket($peer) === [0xc0, ''], 'The worker must send the PUBACK and the following control frame in order.');
        check($publish(0x34, $limit + 1)[0] === 200, 'A PUBACK must free a slot for QoS 2.');
        check($publish(0x3c, $limit + 1)[0] === 200, 'A repeated QoS 2 Packet Identifier must not consume another slot.');
        check($publish(0x30, 0)[0] === 200, 'QoS 0 must remain outside the receive window.');
        check($publish(0x32, $limit + 2) === [502, 'receive-maximum'], 'A QoS 1 packet must not bypass the full QoS 2 receive window.');
    } finally {
        if ($worker !== null) {
            try {
                Transport::request($worker, '/stop');
            } catch (RuntimeException) {
                // The worker may close its listener before the final response reaches the test.
            }
        }
        if (is_resource($peer)) {
            fclose($peer);
        }
        fclose($listener);
    }
}

function checkMqtt5Protocol(): void
{
    $session = new Session([
        'phase'  => 'connecting', 'identifier' => 0, 'keepAlive' => 30,
        'limits' => [], 'subscribe' => [], 'incoming' => [], 'outgoing' => []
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
    check($ack === ['hold' => $id, 'duplicate' => false, 'reply' => "\x50\x02" . pack('n', $id)], 'Incoming QoS 2 must wait for PUBREL.');
    $ack = $session->receive(0x50, new Packet(pack('n', $id)));
    check($ack === ['reply' => "\x62\x02" . pack('n', $id)], 'Outgoing QoS 2 did not advance to PUBREL.');
    $release = $session->receive(0x62, new Packet(pack('n', $id)));
    check($release['deliver'] && $release['release'] === $id, 'PUBREL must release the cached publication.');
    [, $message] = Session::readPublication(...Packet::takeFrame($packet));
    check(
        $message['Payload'] === $payload
        && $message['Properties']['CorrelationData'] === 'AP8='
        && $message['Properties']['UserProperties'] === [['name', 'first'], ['name', 'second']],
        'The MQTT payload or properties were altered.'
    );
    check(!$session->receive(0x62, new Packet(pack('n', $id)))['deliver'], 'Repeated PUBREL delivered the same publication twice.');
    check($session->receive(0x70, new Packet(pack('n', $id))) === ['publication' => ['PacketId' => $id, 'ReasonCode' => 0]], 'The QoS 2 completion was not reported.');

    $session->state['phase'] = 'connecting';
    try {
        $session->receive(0x20, new Packet("\x00\x87\x00"));
        check(false, 'A rejected MQTT 5 login was treated as successful.');
    } catch (RuntimeException $error) {
        check($error->getCode() === 0x87, 'The MQTT 5 login reason code was discarded.');
    }
}

function checkMqtt5InboundValidation(): void
{
    $state = [
        'phase'  => 'connecting', 'identifier' => 0, 'keepAlive' => 30, 'ping' => 0,
        'limits' => [], 'subscribe' => [], 'incoming' => [], 'outgoing' => []
    ];
    $reject = static function (Session $session, int $header, string $body, int $reason, string $label): void
    {
        try {
            $session->receive($header, new Packet($body));
            check(false, 'The client accepted ' . $label . '.');
        } catch (ProtocolError $error) {
            check($error->getCode() === $reason, 'Unexpected protocol reason for ' . $label . '.');
        }
    };
    foreach ([
        "\0\0\x02\x24\x02", "\0\0\x02\x28\x02", "\0\0\x02\x25\xff",
        "\0\0\x02\x29\x02", "\0\0\x02\x2a\x02", "\0\0\x03\x21\0\0", "\0\x01\0"
    ] as $body) {
        $reject(new Session($state), 0x20, $body, 0x82, 'an invalid CONNACK value');
    }
    $session = new Session($state);
    $reference = "\x1c" . Packet::field('next-broker.example:2883', true);
    $properties = chr(strlen($reference)) . $reference;
    check(
        $session->receive(0x20, new Packet("\0\x9c" . $properties)) === ['redirect' => ['Reason' => 0x9c, 'Reference' => 'next-broker.example:2883']],
        'A temporary CONNACK redirect must pass the reference to the transport.'
    );
    $session->receive(0x20, new Packet("\0\0\0"));
    check(
        $session->receive(0xe0, new Packet("\x9d" . $properties)) === ['redirect' => ['Reason' => 0x9d, 'Reference' => 'next-broker.example:2883']],
        'A permanent DISCONNECT redirect must pass the reference to the transport.'
    );
    check(
        $session->receive(0xe0, new Packet("\x9c")) === ['redirect' => ['Reason' => 0x9c, 'Reference' => '']],
        'A valid redirect without a reference must be handled without a target.'
    );
    check(BrokerEndpoint::fromReference('Other.Example', 8883)['Address'] === 'other.example:8883', 'A hostname reference must use the current port if absent.');
    check(BrokerEndpoint::fromReference('[2001:0db8::1]:2883', 1883)['Address'] === '[2001:db8::1]:2883', 'A bracketed IPv6 reference must preserve its explicit port.');
    check(BrokerEndpoint::fromReference('2001:db8::1', 1883)['Address'] === '[2001:db8::1]:1883', 'An IPv6 reference without a port must use the current port.');
    foreach (['mqtt://other.example', 'user@other.example', 'other.example:65536', 'other.example:0', '[1.2.3.4]:1883', 'host/extra'] as $invalid) {
        check(BrokerEndpoint::fromReference($invalid, 1883) === null, 'An unsupported or invalid reference must be rejected.');
    }
    $session->subscribe([['Topic' => 'exact', 'QoS' => 0]]);
    $session->unsubscribe(['exact']);
    $session->publish('exact', '', 1, false, []);
    foreach ([
        [0x90, "\0\x01\0\x01", 0x82, 'a SUBACK above the requested QoS'],
        [0x90, "\0\x01\0\x11", 0x82, 'an UNSUBACK-only reason in SUBACK'],
        [0x90, "\0\x01\0\0\0", 0x82, 'a SUBACK with too many results'],
        [0xb0, "\0\x02\0\x97", 0x82, 'a reason not defined for UNSUBACK'],
        [0x40, "\0\x03\x92", 0x82, 'a PUBCOMP-only reason in PUBACK'],
        [0x40, "\0\x03\0\0\0", 0x82, 'trailing bytes in a PUBACK'],
        [0x40, "\0\0", 0x82, 'a zero Packet Identifier'],
        [0x50, "\0\x03", 0x82, 'a QoS 2 acknowledgement for a QoS 1 publication'],
        [0x40, "\0\x04", 0x82, 'an acknowledgement for an unknown publication'],
        [0x62, "\0\x04\x87", 0x82, 'a reason not defined for PUBREL'],
        [0x70, "\0\x03\x10", 0x82, 'a PUBREC-only reason in PUBCOMP'],
        [0xe0, "\x04", 0x82, 'a client-only DISCONNECT reason'],
        [0xe0, "\0\x05\x11\0\0\0\x01", 0x82, 'a server DISCONNECT carrying Session Expiry Interval'],
        [0xd1, '', 0x81, 'fixed header flags on PINGRESP'],
        [0x3e, '', 0x81, 'reserved QoS in PUBLISH'],
        [0x30, "\0\x01t\x02\x01\x02", 0x82, 'a Payload Format Indicator outside 0 and 1'],
        [0x30, "\0\x01t\x02\x0b\0", 0x82, 'a zero Subscription Identifier'],
        [0x30, "\0\x01t\x02\x01\x01\xff", 0x99, 'binary payload advertised as UTF-8'],
        [0x30, "\0\x01t\x03\x23\0\x01", 0x94, 'a Topic Alias when none was negotiated'],
        [0x30, "\0\x01\0\0", 0x81, 'a zero byte in the Topic Name']
    ] as [$header, $body, $reason, $label]) {
        $reject($session, $header, $body, $reason, $label);
    }
    check(
        $session->receive(0x90, new Packet("\0\x01\0\0"))['subscriptions'] === [['Topic' => 'exact', 'ReasonCode' => 0]],
        'An invalid response must not consume the pending subscription.'
    );
    check(
        $session->receive(0xb0, new Packet("\0\x02\0\x11"))['subscriptions'] === [['Topic' => 'exact', 'ReasonCode' => 0x11]],
        'No subscription existed is valid only for UNSUBACK.'
    );
    check(
        $session->receive(0x40, new Packet("\0\x03\x97"))['publication']['ReasonCode'] === 0x97,
        'A valid negative PUBACK must remain a per-message rejection.'
    );
}

function checkMqtt5Scram(): void
{
    // RFC 7677, section 3.
    $nonce = 'rOprNGfwEbeRWgbNEkqO';
    $exchange = ['nonce' => $nonce, 'first' => 'n=user,r=' . $nonce];
    $challenge = 'r=rOprNGfwEbeRWgbNEkqO%hvYDpWUa2RaTCAfuxFIlj)hNlF$k0,s=W22ZaJ0SNY7soEsUEjb6gQ==,i=4096';
    [$answer, $signature] = ScramSha256::answer($exchange, $challenge, 'pencil');
    check(str_ends_with($answer, ',p=dHzbZapWIk4jUhN+Ute9ytag9zjfMHgsqmmiz7AndVQ='), 'The SCRAM client proof must match the RFC 7677 vector.');
    check($signature === '6rriTRBi23WpRR/wtup+mMhUZUn/dB5nLTJRsjl95G4=', 'The SCRAM server verifier must match the RFC 7677 vector.');
    ScramSha256::verify($signature, 'v=' . $signature);
    check(str_starts_with(ScramSha256::firstMessage(ScramSha256::start('comma,equals=', 'fixture')), 'n,,n=comma=2Cequals=3D,r='), 'SCRAM must quote commas and equals signs in usernames.');
    foreach ([
        'r=wrong,s=W22ZaJ0SNY7soEsUEjb6gQ==,i=4096',
        $challenge . ',r=second',
        'm=unknown,' . $challenge,
        str_replace('4096', '1000001', $challenge),
        str_replace('i=4096', 'i=0', $challenge)
    ] as $invalid) {
        try {
            ScramSha256::answer($exchange, $invalid, 'pencil');
            check(false, 'An invalid or excessive SCRAM challenge must fail.');
        } catch (ProtocolError $error) {
            check($error->getCode() === 0x82, 'An invalid SCRAM challenge must report Protocol Error.');
        }
    }
}

function checkMqtt5TopicAliases(): void
{
    $state = [
        'phase'  => 'connecting', 'identifier' => 0, 'keepAlive' => 30, 'receiveTopicAliasMaximum' => 2,
        'limits' => [], 'subscribe' => [], 'incoming' => [], 'outgoing' => []
    ];
    $session = new Session($state);
    $session->receive(0x20, new Packet("\0\0\x03\x22\0\x01"));
    [, $first, $plain] = $session->publish('send/alpha', '1', 0, false, []);
    [, $second] = $session->publish('send/alpha', '2', 0, false, []);
    [, $without] = $session->publish('send/beta', '3', 0, false, []);
    check($first === Packet::frame(0x30, Packet::field('send/alpha', true) . "\x03\x23\0\x01" . '1'), 'The first publication must register the alias with its full topic.');
    check($second === Packet::frame(0x30, "\0\0\x03\x23\0\x01" . '2'), 'The second publication must use the established alias and an empty topic.');
    check($plain === Packet::frame(0x30, Packet::field('send/alpha', true) . "\0" . '1')
        && $without === Packet::frame(0x30, Packet::field('send/beta', true) . "\0" . '3'), 'The ordinary publication must be available when aliases cannot be used.');
    $limit = strlen($plain);
    $fallback = new Session($state);
    $fallback->receive(0x20, new Packet("\0\0\x08\x22\0\x01\x27" . pack('N', $limit)));
    check($fallback->publish('send/alpha', '1', 0, false, [])[1] === $plain && $fallback->outgoingAliases === [], 'Alias registration must fall back when its property would exceed Maximum Packet Size.');

    $registered = $session->receive(0x30, new Packet(Packet::field('receive/alpha', true) . "\x03\x23\0\x01" . 'a'));
    $resolved = $session->receive(0x30, new Packet("\0\0\x03\x23\0\x01" . 'b'));
    check($registered['message']['Topic'] === 'receive/alpha' && $resolved['message']['Topic'] === 'receive/alpha'
        && $resolved['message']['Payload'] === 'b' && $session->outgoingAliases[1] === 'send/alpha', 'Alias tables must be independent and preserve the original payload.');
    $session->receive(0x30, new Packet(Packet::field('receive/beta', true) . "\x03\x23\0\x02"));
    check($session->receive(0x30, new Packet("\0\0\x03\x23\0\x02"))['message']['Topic'] === 'receive/beta', 'The receiver must accept its announced maximum alias.');
    foreach ([0, 3] as $alias) {
        try {
            $session->receive(0x30, new Packet("\0\0\x03\x23" . pack('n', $alias)));
            check(false, 'An out-of-range incoming alias must fail.');
        } catch (ProtocolError $error) {
            check($error->getCode() === 0x94, 'An out-of-range alias must report Topic Alias invalid.');
        }
    }
}

function checkMqtt5PacketLimits(): void
{
    $connect = static function (int $limit): Session
    {
        $session = new Session([
            'phase'    => 'connecting', 'identifier' => 0, 'keepAlive' => 30,
            'incoming' => [], 'outgoing' => [], 'subscribe' => [], 'unsubscribe' => []
        ]);
        $session->receive(0x20, new Packet("\0\0\x05\x27" . pack('N', $limit)));
        return $session;
    };
    $reject = static function (callable $send, string $type): void
    {
        try {
            $send();
        } catch (RuntimeException $error) {
            check($error->getMessage() === 'The packet exceeds the MQTT broker size limit.', "$type reported the wrong error.");
            return;
        }
        throw new RuntimeException("$type exceeded the broker packet limit.");
    };
    $id = "\0\x01";
    $reject(static fn () => $connect(4)->receive(0x62, new Packet($id)), 'PUBCOMP with reason code');
    check($connect(5)->receive(0x62, new Packet($id))['reply'] === "\x70\x03" . $id . "\x92", 'PUBCOMP must keep its reason code when it fits.');
    check($connect(-1)->receive(0x62, new Packet($id))['reply'] === "\x70\x03" . $id . "\x92", 'The largest unsigned broker limit must allow a short packet.');
    foreach ([0x32 => 0x40, 0x34 => 0x50] as $publish => $ack) {
        $incoming = static fn (): Packet => new Packet("\0\x01t" . $id . "\0");
        $reject(static fn () => $connect(3)->receive($publish, $incoming()), 'PUBLISH acknowledgement');
        check($connect(4)->receive($publish, $incoming())['reply'] === chr($ack) . "\x02" . $id, 'A four-byte acknowledgement must fit exactly.');
    }
    $pending = $connect(4);
    $pending->receive(0x34, new Packet("\0\x01t" . $id . "\0"));
    check($pending->receive(0x62, new Packet($id))['reply'] === "\x70\x02" . $id, 'PUBCOMP without a reason code must fit in four bytes.');
    foreach ([3, 4] as $limit) {
        $session = $connect($limit);
        $session->state['outgoing'][1] = ['expected' => 'PUBREC'];
        $reply = static fn (): string => $session->receive(0x50, new Packet($id))['reply'];
        if ($limit === 3) {
            $reject($reply, 'PUBREL');
        } else {
            check($reply() === "\x62\x02" . $id, 'PUBREL must fit exactly.');
        }
    }
    foreach ([
        'PUBLISH'     => [6, static fn (Session $session): string => $session->publish('t', '', 0, false, [])[1]],
        'SUBSCRIBE'   => [9, static fn (Session $session): string => $session->subscribe([['Topic' => 't', 'QoS' => 0]])],
        'UNSUBSCRIBE' => [8, static fn (Session $session): string => $session->unsubscribe(['t'])]
    ] as $type => [$size, $send]) {
        check(strlen($send($connect($size))) === $size, "$type must fit exactly.");
        $reject(static fn () => $send($connect($size - 1)), $type);
    }
}

function checkMqtt5Debug(string $modulePath, string $libraryId): void
{
    $module = json_decode(file_get_contents($modulePath . '/module.json'), true, flags: JSON_THROW_ON_ERROR);
    IPS\ModuleLoader::loadSingleModule($modulePath, $libraryId);
    require_once __DIR__ . '/Mqtt5DebugTestClient.php';
    $definition = IPS\ModuleLoader::getModule($module['id']);
    $definition['Class'] = Mqtt5DebugTestClient::class;
    $instance = IPS\ObjectManager::registerObject(1);
    IPS\InstanceManager::createInstance($instance, $definition);
    $client = IPS\InstanceManager::getInstanceInterface($instance);
    $secret = 'mqtt-private-fixture-unique';
    $credential = 'mqtt-fixture-credential-never';
    IPS_SetProperty($instance, 'Host', 'private-broker.invalid');
    IPS_SetProperty($instance, 'Username', $credential);
    IPS_SetProperty($instance, 'Password', $credential);
    IPS_SetProperty($instance, 'Subscriptions', json_encode([['Topic' => $secret . '/#', 'QoS' => 1]], JSON_THROW_ON_ERROR));
    IPS_SetProperty($instance, 'Enabled', true);
    $client->MessageSink(0, 0, IPS_KERNELSTARTED, [$secret]);
    $getBuffer = new ReflectionMethod(IPSModuleStrict::class, 'GetBuffer');
    $transport = static function (string $event, string $wire = '', string $token = 'fixture-token') use ($client): array
    {
        $reply = $client->ReceiveData(json_encode([
            'DataID' => DataFlow::RX, 'Event' => $event, 'Token' => $token, 'Buffer' => bin2hex($wire)
        ], JSON_THROW_ON_ERROR));
        return $reply === '' ? [] : json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
    };
    check(($transport('Probe')['Ready'] ?? false), 'The configured client must respond to its I/O.');
    check(str_starts_with(hex2bin($transport('Open')['Buffer']), "\x10"), 'An opened socket must return an MQTT CONNECT.');
    $transport('Frame', "\x20\x03\x00\x87\x00");
    check(statusIs($instance, IS_INACTIVE), 'A denied login must still deactivate the client.');
    check($client->GetBrokerCapabilities() === [], 'Disconnected clients must expose no broker limits.');
    $transport('Open');
    $limits = "\x24\x01\x27" . pack('N', 8192) . "\x21\x00\x04\x25\x00";
    $transport('Frame', Packet::frame(0x20, "\0\0" . chr(strlen($limits)) . $limits));
    check($client->GetBrokerCapabilities() === [
        'MaximumQoS' => 1, 'MaximumPacketSize' => 8192, 'ReceiveMaximum' => 4, 'RetainAvailable' => false
    ], 'The capability API must expose the current CONNACK limits.');
    $transport('Open');
    $transport('Frame', "\x20\x03\x00\x00\x00");
    $transport('Frame', "\x90\x04\x00\x01\x00\x01");
    check(statusIs($instance, IS_ACTIVE), 'An accepted CONNACK must still activate the client.');
    check($client->GetBrokerCapabilities() === [
        'MaximumQoS' => 2, 'MaximumPacketSize' => null, 'ReceiveMaximum' => 65535, 'RetainAvailable' => true
    ], 'A new connection must use protocol defaults for omitted broker limits.');
    check(
        $transport('Tick', '', 'obsolete-token') === ['Close' => true] && statusIs($instance, IS_ACTIVE),
        'An obsolete transport must not modify the active MQTT session.'
    );

    $properties = json_encode(['UserProperties' => [['password', $secret]]], JSON_THROW_ON_ERROR);
    $client->acceptPublication = false;
    try {
        $client->Publish($secret . '/out', $secret, 1, false, $properties);
        check(false, 'A refused I/O write must fail explicitly.');
    } catch (RuntimeException $error) {
        check($error->getMessage() === 'The MQTT transport did not accept the packet.', 'The I/O must return an understandable rejection.');
    }
    $client->acceptPublication = true;
    $publication = $client->Publish($secret . '/out', $secret, 1, false, $properties);
    check($publication === 2, 'The publish method must return the packet identifier without consuming one on rejected writes.');
    $transport('Frame', Packet::frame(0x40, pack('n', $publication) . "\x87\0"));
    $accepted = $client->PublishTracked('fixture/accepted', '', 2, false, '{}');
    $denied = $client->PublishTracked('fixture/denied', '', 1, false, '{}');
    check($accepted !== $denied && $client->GetPublishConfirmation($accepted) === [], 'Pending tracked publications must have distinct references.');
    check($client->GetPublishStatus($accepted) === ['Status' => 'pending', 'PacketId' => 3]
        && $client->GetPublishStatus($denied) === ['Status' => 'pending', 'PacketId' => 4], 'Both QoS levels must report pending until acknowledged.');
    check($client->GetPublishStatus(str_repeat('0', 32)) === ['Status' => 'unknown'], 'An unrecognized reference must report unknown.');
    $transport('Frame', Packet::frame(0x40, pack('n', 4) . "\x87\0"));
    $transport('Frame', Packet::frame(0x50, pack('n', 3) . "\x10\0"));
    check($client->GetPublishConfirmation($accepted) === [] && $client->GetPublishStatus($accepted)['Status'] === 'pending', 'QoS 2 must wait for PUBCOMP.');
    $transport('Frame', Packet::frame(0x70, pack('n', 3)));
    check($client->GetPublishConfirmation($accepted) === ['PacketId' => 3, 'ReasonCode' => 0x10], 'PUBCOMP must preserve a no-subscribers result from PUBREC.');
    check($client->GetPublishConfirmation($denied) === ['PacketId' => 4, 'ReasonCode' => 0x87], 'A separate acknowledgement must not overwrite the denial.');
    check($client->GetPublishStatus($accepted) === ['Status' => 'confirmed', 'PacketId' => 3, 'ReasonCode' => 0x10], 'No matching subscribers is a successful MQTT acknowledgement.');
    check($client->GetPublishStatus($denied) === ['Status' => 'rejected', 'PacketId' => 4, 'ReasonCode' => 0x87], 'A negative broker acknowledgement must report rejected.');
    $transport('Frame', Packet::frame(0x30, Packet::field($secret . '/in', true) . "\0" . $secret));
    $lastMessage = IPS_GetObjectIDByIdent('LastMessage', $instance);
    $last = json_decode(GetValue($lastMessage), true, flags: JSON_THROW_ON_ERROR);
    check($last['Payload'] === $secret && !isset($last['PayloadBase64']), 'Text must be preserved without Base64.');
    check(end($client->notifications)['DataID'] === DataFlow::NATIVE_RX
        && hex2bin(end($client->notifications)['Payload']) === $secret, 'Native receivers require a HEX PUBLISH envelope.');

    foreach ([0 => 320, 2 => 900] as $qos => $kib) {
        $largePayload = str_repeat('A', $kib * 1024);
        $topic = 'fixture/large';
        $id = 42;
        $packetId = $qos === 0 ? '' : pack('n', $id);
        $wire = Packet::frame(0x31 | ($qos << 1), Packet::field($topic, true) . $packetId . "\0" . $largePayload);
        $previous = GetValue($lastMessage);
        $buffer = '';
        $reply = [];
        foreach (str_split($wire, 65536) as $fragment) {
            $buffer .= $fragment;
            if (($frame = Packet::takeFrameBytes($buffer)) !== null) {
                $reply = $transport('Frame', $frame);
            }
        }
        check($buffer === '' && statusIs($instance, IS_ACTIVE), 'A large fragmented packet must not reset the session.');
        if ($qos === 2) {
            check(($reply['Hold'] ?? null) === $id && GetValue($lastMessage) === $previous
                && strlen($getBuffer->invoke($client, 'Session')) < 1024, 'QoS 2 must wait for PUBREL outside the Symcon session buffer.');
            $released = $transport('Frame', Packet::frame(0x62, $packetId));
            check(($released['Deliver'] ?? false) && $released['Release'] === $id, 'PUBREL must request delivery from the transport.');
            $transport('Deliver', $wire);
        }
        $last = json_decode(GetValue($lastMessage), true, flags: JSON_THROW_ON_ERROR);
        check($last['QoS'] === $qos && $last['Payload'] === $largePayload, 'The large payload must be delivered byte-for-byte.');
    }
    $previous = GetValue($lastMessage);
    $binary = str_repeat("\0\xff", 450 * 1024);
    $transport('Frame', Packet::frame(0x30, Packet::field('fixture/large', true) . "\0" . $binary));
    check(GetValue($lastMessage) === $previous && hex2bin(end($client->notifications)['Payload']) === $binary
        && statusIs($instance, IS_ACTIVE), 'Oversized status values must still reach children without closing the session.');

    try {
        $client->RequestAction('Publish', $secret);
        check(false, 'An invalid publish action must still be rejected.');
    } catch (RuntimeException $error) {
        check($error->getMessage() === 'Enter a valid publish topic and QoS.', 'The original publish action error was changed.');
    }

    $logs = IPS\DebugServer::getDebugMessages($instance);
    $starts = [];
    $ends = [];
    $payloadParts = [];
    foreach ($logs as $log) {
        if (preg_match('/\| MQTT-Daten (\S+) (\d+)\/(\d+)$/', $log['Message'], $parts)) {
            $payloadParts[$parts[1]][(int) $parts[2]] = $log['Data'];
            continue;
        }
        $data = json_decode($log['Data'], true, flags: JSON_THROW_ON_ERROR);
        check(array_keys($data) === ['Instanz', 'Vorgang', 'Aufruf', 'Meldung', 'Bezug'], 'Debug must use the shared envelope.');
        $call = $data['Vorgang'] . '/' . $data['Aufruf'];
        if (str_contains($log['Message'], ' | START | ')) {
            $starts[$call] = $log['Message'];
        }
        if (str_contains($log['Message'], ' | ENDE | ')) {
            $ends[$call] = $log['Message'];
        }
    }
    check($starts !== [] && array_diff_key($starts, $ends) === [] && array_diff_key($ends, $starts) === [], 'Debug starts and ends must be paired.');
    $messageSink = array_search(true, array_map(static fn (string $message): bool => str_contains($message, ' | MessageSink:'), $starts), true);
    check(is_string($messageSink), 'The kernel start must be traced.');
    $operation = strstr($messageSink, '/', true);
    $nested = array_filter($starts, static fn (string $message, string $call): bool => str_starts_with($call, $operation . '/')
        && $call !== $messageSink && str_contains($message, ' | ApplyChanges:'), ARRAY_FILTER_USE_BOTH);
    check(count($nested) === 1, 'Nested calls must share their operation, with distinct call numbers.');
    $text = implode("\n", array_column($logs, 'Data'));
    foreach ([$credential, base64_encode($credential), bin2hex($credential), 'private-broker.invalid'] as $privateData) {
        check(!str_contains($text, $privateData), 'Debug must exclude transport credentials and endpoint details.');
    }
    $messages = array_map(static function (array $parts): array
    {
        ksort($parts);
        return json_decode(implode('', $parts), true, flags: JSON_THROW_ON_ERROR);
    }, $payloadParts);
    check(
        count(array_filter($messages, static fn (array $row): bool => $row['Topic'] === $secret . '/out'
        && ($row['Payload'] ?? '') === $secret && $row['Properties']['UserProperties'] === [['password', $secret]])) === 1,
        'Application debug must contain the complete MQTT topic, data and user properties.'
    );
    check(
        count(array_filter($messages, static fn (array $row): bool => ($row['PayloadHex'] ?? '') === bin2hex($binary))) === 1,
        'All parts of an oversized binary MQTT message must be recorded losslessly.'
    );
    check(str_contains($text, 'Der MQTT-Broker hat die Anmeldung abgelehnt.')
        && str_contains($text, 'Der Broker hat die Abonnements bestätigt.')
        && str_contains($text, 'Der Broker hat die Veröffentlichung abgelehnt.')
        && str_contains($text, '"Ziel":"LastMessage"')
        && str_contains($text, 'Durch Ausnahme abgebrochen.'), 'Debug must expose accepted and rejected broker results and the received status.');

    $client->failDebug = true;
    $queued = count($client->outbound);
    check($client->Publish($secret . '/out', $secret, 0, false, '{}') === 0, 'A broken debug channel must not change publication behavior.');
    check(count($client->outbound) === $queued + 1, 'A broken debug channel must not prevent queuing.');

    $interruptionTime = IPS_GetObjectIDByIdent('LastInterruptionAt', $instance);
    $interruptionReason = IPS_GetObjectIDByIdent('LastInterruptionReason', $instance);
    check(GetValue($interruptionTime) === 0, 'A rejected login is not an interruption of an established session.');
    $pending = $client->PublishTracked('fixture/pending', '', 1, false, '{}');
    $pendingQos2 = $client->PublishTracked('fixture/pending-qos2', '', 2, false, '{}');
    $transport('Frame', Packet::frame(0x50, pack('n', 6)));
    $transport('Frame', "\xe0\x01\x8e");
    check($client->GetPublishStatus($pending) === ['Status' => 'aborted', 'PacketId' => 5]
        && $client->GetPublishStatus($pendingQos2) === ['Status' => 'aborted', 'PacketId' => 6], 'Session loss must abort both unconfirmed QoS levels, including QoS 2 after PUBREC.');
    $time = GetValue($interruptionTime);
    $reason = GetValue($interruptionReason);
    check($time >= time() - 3 && str_contains($reason, '0x8E'), 'The interrupted session must retain its time and MQTT reason code.');
    $transport('Open');
    $transport('Frame', "\x20\x03\x00\x00\x00");
    check(statusIs($instance, IS_ACTIVE) && GetValue($interruptionTime) === $time
        && GetValue($interruptionReason) === $reason, 'Reconnection must preserve the last interruption.');
    foreach ([2, 3, 4, 5] as $packetID) {
        $afterReconnect = $client->PublishTracked('fixture/reconnected', '', 1, false, '{}');
        $transport('Frame', Packet::frame(0x40, pack('n', $packetID)));
        check($client->GetPublishConfirmation($afterReconnect) === ['PacketId' => $packetID, 'ReasonCode' => 0], 'A reused packet ID must have a new reference after reconnect.');
        check($client->GetPublishStatus($afterReconnect) === ['Status' => 'confirmed', 'PacketId' => $packetID, 'ReasonCode' => 0], 'A successful QoS 1 result must be linked to the new reference.');
    }
    check($client->GetPublishConfirmation($denied)['ReasonCode'] === 0x87, 'Reconnect must not relabel an already confirmed publication.');
    check($client->GetPublishConfirmation($pending) === [] && $client->GetPublishStatus($pending) === ['Status' => 'aborted', 'PacketId' => 5], 'A new acknowledgement with the same packet ID must not complete an aborted publication.');

    $bridgeState = static function (string $topic, string $payload, string $properties = "\0") use ($transport): void
    {
        $transport('Frame', Packet::frame(0x31, Packet::field($topic, true) . $properties . $payload));
    };
    $bridgeState('first/bridge/state', '{"state":"online"}');
    $bridgeState('second/bridge/state', '{"state":"online"}');
    $bridgeState('irrelevant/state', '{"state":"online"}');
    $bridgeState('expired/bridge/state', '{"state":"online"}', "\x05\x02\0\0\0\0");
    check($client->GetZigbeeBridgeTopics() === ['first', 'second'], 'Discovery must expose only live Zigbee2MQTT base topics.');
    $bridgeState('first/bridge/state', '{"state":"offline"}');
    check($client->GetZigbeeBridgeTopics() === ['second'], 'An offline bridge must disappear even when its state is seen during the session.');
    $bridgeState('second/bridge/state', '');
    check($client->GetZigbeeBridgeTopics() === [], 'Deleting a retained state must remove the bridge.');
    $bridgeState('first/bridge/state', '{"state":"online"}');
    $transport('Open');
    $transport('Frame', "\x20\x03\x00\x00\x00");
    check($client->GetZigbeeBridgeTopics() === [], 'A new session must not expose stale bridge states.');
    $bridgeState('first/bridge/state', '{"state":"online"}');
    check($client->GetZigbeeBridgeTopics() === ['first'], 'Retained bridge states must repopulate discovery after reconnect.');

    $setBuffer = new ReflectionMethod(IPSModuleStrict::class, 'SetBuffer');
    foreach (['PublishConfirmations' => $denied, 'AbortedPublications' => $pending] as $buffer => $reference) {
        $entries = json_decode($getBuffer->invoke($client, $buffer), true, flags: JSON_THROW_ON_ERROR);
        $entries[$reference]['expiresAt'] = time() - 1;
        $setBuffer->invoke($client, $buffer, json_encode($entries, JSON_THROW_ON_ERROR));
        check($client->GetPublishConfirmation($reference) === [] && $client->GetPublishStatus($reference) === ['Status' => 'expired'], 'A retained reference with an expired result must report expired.');
    }

    IPS_SetProperty($instance, 'Subscriptions', '[]');
    $client->ApplyChanges();
    foreach ([1 => false, 2 => true] as $limit => $fits) {
        $token = 'size-' . $limit;
        $connack = "\x20\x08\0\0\x05\x27" . pack('N', $limit);
        $transport('Open', token: $token);
        $transport('Frame', $connack, $token);
        check($transport('Disconnect', token: $token) === ['Graceful' => $fits], 'Socket shutdown must check the broker limit before sending MQTT DISCONNECT.');
        $client->ApplyChanges();
        check($transport('Disconnect', token: $token) === ['Graceful' => $fits]
            && $transport('Tick', token: $token) === ['Close' => true, 'Graceful' => $fits], 'Applying settings must retain the outgoing size decision for the old connection.');

        $transport('Open', token: $token);
        $transport('Frame', $connack, $token);
        $state = json_decode($getBuffer->invoke($client, 'Session'), true, flags: JSON_THROW_ON_ERROR);
        $state['lastSentAt'] = hrtime(true) / 1e9 - $state['keepAlive'];
        $setBuffer->invoke($client, 'Session', json_encode($state, JSON_THROW_ON_ERROR));
        $response = $transport('Tick', token: $token);
        check(
            $fits ? ($response['Buffer'] ?? '') === 'c000' : ($response['Close'] ?? false) && !isset($response['Buffer']),
            'The keepalive must send PINGREQ only if both bytes fit.'
        );
    }

    foreach ([0, 1, 2] as $keepAlive) {
        $token = 'keepalive-' . $keepAlive;
        $transport('Open', token: $token);
        $connack = Packet::frame(0x20, "\0\0\x03\x13" . pack('n', $keepAlive));
        $response = $transport('Frame', $connack, $token);
        check(($response['FastKeepAlive'] ?? false) === ($keepAlive === 1), 'Only a one-second Server Keep Alive needs the fast transport tick.');

        $state = json_decode($getBuffer->invoke($client, 'Session'), true, flags: JSON_THROW_ON_ERROR);
        $state['lastSentAt'] = hrtime(true) / 1e9 - 0.1;
        $setBuffer->invoke($client, 'Session', json_encode($state, JSON_THROW_ON_ERROR));
        check($transport('Tick', token: $token)['Buffer'] === '', 'The client must allow some idle time before sending PINGREQ.');

        $state['lastSentAt'] = hrtime(true) / 1e9 - ($keepAlive === 1 ? 0.75 : 0.5);
        $setBuffer->invoke($client, 'Session', json_encode($state, JSON_THROW_ON_ERROR));
        $response = $transport('Tick', token: $token);
        check($response['Buffer'] === ($keepAlive === 1 ? 'c000' : ''), 'The one-second keepalive needs a PINGREQ before the full second elapses.');
        if ($keepAlive === 1) {
            $transport('Frame', "\xd0\0", $token);
            check($transport('Tick', token: $token)['Buffer'] === '', 'PINGRESP must clear the pending ping without immediately sending another PINGREQ.');
        }
    }

    $token = 'keepalive-delayed-replies';
    $transport('Open', token: $token);
    $transport('Frame', "\x20\x06\0\0\x03\x13\0\x01", $token);
    for ($ping = 0; $ping < 2; $ping++) {
        $state = json_decode($getBuffer->invoke($client, 'Session'), true, flags: JSON_THROW_ON_ERROR);
        $state['lastSentAt'] = hrtime(true) / 1e9 - 0.75;
        $setBuffer->invoke($client, 'Session', json_encode($state, JSON_THROW_ON_ERROR));
        check($transport('Tick', token: $token)['Buffer'] === 'c000', 'A delayed PINGRESP must not prevent the next keepalive request.');
    }
    check(!isset($transport('Frame', "\xd0\0", $token)['Close']), 'An answer to the oldest pending ping must keep the connection open.');
    $state = json_decode($getBuffer->invoke($client, 'Session'), true, flags: JSON_THROW_ON_ERROR);
    check(count($state['pendingPings']) === 1, 'One PINGRESP must leave the later request pending.');
    $state['pendingPings'][0] = hrtime(true) / 1e9 - 11;
    $setBuffer->invoke($client, 'Session', json_encode($state, JSON_THROW_ON_ERROR));
    check($transport('Tick', token: $token) === ['Close' => true], 'An unanswered ping must time out even after an earlier response arrived.');

    $transport('Open', token: $token);
    $transport('Frame', "\x20\x06\0\0\x03\x13\0\x01", $token);
    $state = json_decode($getBuffer->invoke($client, 'Session'), true, flags: JSON_THROW_ON_ERROR);
    unset($state['pendingPings']);
    $state['ping'] = time();
    $setBuffer->invoke($client, 'Session', json_encode($state, JSON_THROW_ON_ERROR));
    check(!isset($transport('Frame', "\xd0\0", $token)['Close']), 'An in-flight ping from the previous module version must still accept its answer.');
    check($transport('Frame', "\xd0\0", $token)['DisconnectPacket'] === 'e00182', 'A second PINGRESP without a request must remain a protocol error.');

    IPS_SetProperty($instance, 'Subscriptions', '[{"Topic":"exact","QoS":2},{"Topic":"wild/#","QoS":1},{"Topic":"$share/team/shared","QoS":0}]');
    $client->ApplyChanges();
    $transport('Open', token: 'capabilities');
    $limitedConnack = Packet::frame(0x20, "\0\0\x06\x24\0\x28\0\x2a\0");
    $response = $transport('Frame', $limitedConnack, 'capabilities');
    $expected = Packet::frame(0x82, "\0\x01\0" . Packet::field('exact', true) . "\x02");
    check(
        ($response['Buffer'] ?? '') === bin2hex($expected) && statusIs($instance, IS_ACTIVE),
        'The client must subscribe to the exact filter without sending unsupported filters or lowering the requested QoS.'
    );
    $transport('Frame', "\x90\x04\0\x01\0\0", 'capabilities');
    $subscriptionResult = IPS_GetObjectIDByIdent('SubscriptionsResult', $instance);
    check(json_decode(GetValue($subscriptionResult), true) === [
        ['Topic' => 'wild/#', 'ReasonCode' => 0xa2],
        ['Topic' => '$share/team/shared', 'ReasonCode' => 0x9e],
        ['Topic' => 'exact', 'ReasonCode' => 0]
    ], 'Skipped filters and successful broker acknowledgements must both be visible.');
    foreach (['wild/+' => 0xa2, '$share/team/runtime' => 0x9e] as $topic => $reason) {
        $count = count($client->outbound);
        try {
            $client->Subscribe($topic, 1);
            check(false, 'An unsupported script subscription must fail before transmission.');
        } catch (RuntimeException $error) {
            check(
                $error->getCode() === $reason && count($client->outbound) === $count && statusIs($instance, IS_ACTIVE),
                'An unsupported filter must return its reason and preserve the connection.'
            );
        }
    }
    $runtime = $client->Subscribe('runtime/exact', 0);
    $reply = $transport('Frame', Packet::frame(0x90, pack('n', $runtime) . "\0\x01"), 'capabilities');
    check(
        $reply === ['Close' => true, 'DisconnectPacket' => 'e00182']
        && $client->GetSubscriptionConfirmation($runtime) === [] && statusIs($instance, IS_INACTIVE),
        'An invalid SUBACK must disconnect with Protocol Error and must not confirm the requested subscription.'
    );

    IPS_SetProperty($instance, 'Subscriptions', '[]');
    $client->ApplyChanges();
    $transport('Open', token: 'protocol-limit');
    $transport('Frame', "\x20\x08\0\0\x05\x27\0\0\0\x02", 'protocol-limit');
    check(
        $transport('Frame', "\xd1\0", 'protocol-limit') === ['Close' => true],
        'The protocol error reply must respect the broker packet size limit.'
    );

    IPS_SetProperty($instance, 'Subscriptions', '[{"Topic":"identified","QoS":1,"SubscriptionIdentifier":321,"RetainAsPublished":true,"RetainHandling":2},{"Topic":"legacy","QoS":0}]');
    IPS_SetProperty($instance, 'Username', '');
    IPS_SetProperty($instance, 'Password', '');
    IPS_SetProperty($instance, 'WillEnabled', true);
    IPS_SetProperty($instance, 'WillTopic', 'will/topic');
    IPS_SetProperty($instance, 'WillPayload', 'offline');
    IPS_SetProperty($instance, 'WillDelay', 3);
    IPS_SetProperty($instance, 'WillPayloadFormat', 1);
    IPS_SetProperty($instance, 'WillMessageExpiry', '4294967295');
    IPS_SetProperty($instance, 'WillContentType', 'text/plain');
    IPS_SetProperty($instance, 'WillResponseTopic', 'will/reply');
    IPS_SetProperty($instance, 'WillCorrelationData', '00ff');
    IPS_SetProperty($instance, 'WillUserProperties', '[{"Name":"tag","Value":"one"},{"Name":"tag","Value":"two"}]');
    $client->ApplyChanges();
    $wire = hex2bin($transport('Open', token: 'options')['Buffer']);
    [, $connect] = Packet::takeFrame($wire);
    $connect->readField(true);
    check($connect->byte() === 5 && ($connect->byte() & 4) !== 0, 'CONNECT must announce MQTT 5 and a Will.');
    $connect->short();
    $connectProperties = $connect->readProperties(['MaximumPacketSize', 'ReceiveMaximum', 'TopicAliasMaximum']);
    check($connectProperties['TopicAliasMaximum'] === Packet::TOPIC_ALIAS_LIMIT, 'CONNECT must announce the receiver alias limit.');
    $connect->readField(true);
    $will = $connect->readProperties(['WillDelayInterval', ...Packet::PUBLISH_PROPERTIES]);
    $expiry = $will['MessageExpiryInterval'];
    check($expiry === (PHP_INT_SIZE === 4 ? -1 : 4294967295), 'Will message expiry must use all four unsigned bytes.');
    unset($will['MessageExpiryInterval']);
    check(
        $will === [
            'WillDelayInterval' => 3, 'PayloadFormatIndicator' => 1, 'ContentType' => 'text/plain', 'ResponseTopic' => 'will/reply',
            'CorrelationData'   => "\0\xff", 'UserProperties' => [['tag', 'one'], ['tag', 'two']]
        ] && $connect->readField(true) === 'will/topic' && $connect->readField(false) === 'offline' && $connect->empty(),
        'The configured Will properties must precede the unchanged Will topic and payload.'
    );
    $response = $transport('Frame', "\x20\x03\0\0\0", 'options');
    $expected = Packet::frame(0x82, "\0\x01\x03\x0b\xc1\x02" . Packet::field('identified', true) . "\x29")
        . Packet::frame(0x82, "\0\x02\0" . Packet::field('legacy', true) . "\0");
    check($response['Buffer'] === bin2hex($expected), 'Each SUBSCRIBE group must have one identifier and the requested retain flags.');
    $transport('Frame', "\x90\x04\0\x01\0\x01", 'options');
    $transport('Frame', "\x90\x04\0\x02\0\0", 'options');
    check(count(json_decode(GetValue($subscriptionResult), true)) === 2, 'The results of grouped subscriptions must stay visible together.');
    $runtime = $client->SubscribeWithOptions('runtime/options', 0, false, true, 1, 268435455);
    $expected = Packet::frame(0x82, pack('n', $runtime) . "\x05\x0b\xff\xff\xff\x7f" . Packet::field('runtime/options', true) . "\x18");
    check(end($client->outbound)['Buffer'] === bin2hex($expected), 'The script API must send the requested retention options and full subscription identifier.');
    $incoming = Packet::frame(0x31, Packet::field('identified', true) . "\x06\x0b\xc1\x02\x0b\xc1\x02data");
    $transport('Frame', $incoming, 'options');
    $message = json_decode(GetValue($lastMessage), true);
    check($message['Retain'] && $message['Properties']['SubscriptionIdentifiers'] === [321, 321], 'The received retain flag and all identifiers must reach Symcon.');

    $transport('Open', token: 'identifier-unavailable');
    $response = $transport('Frame', "\x20\x05\0\0\x02\x29\0", 'identifier-unavailable');
    $expected = Packet::frame(0x82, "\0\x01\0" . Packet::field('legacy', true) . "\0");
    check($response['Buffer'] === bin2hex($expected), 'A broker without identifiers must still receive subscriptions without an identifier.');
    $results = json_decode(GetValue($subscriptionResult), true);
    check(
        $results === [['Topic' => 'identified', 'ReasonCode' => 0xa1], ['Topic' => 'runtime/options', 'ReasonCode' => 0xa1]],
        'The configured and runtime identifiers must be reported if the new broker connection does not support them.'
    );
    try {
        $client->SubscribeWithOptions('runtime/reject', 0, false, false, 0, 1);
        check(false, 'An unsupported identifier must fail before transmission.');
    } catch (RuntimeException $error) {
        check($error->getCode() === 0xa1, 'The script API must report that the broker does not support identifiers.');
    }

    IPS_SetProperty($instance, 'Subscriptions', '[]');
    IPS_SetProperty($instance, 'SessionExpiryInterval', 60);
    IPS_SetProperty($instance, 'WillEnabled', false);
    IPS_SetProperty($instance, 'ReceiveTopicAliasMaximum', 2);
    $client->ApplyChanges();
    $transport('Open', token: 'alias-first');
    $limits = "\x20\x06\0\0\x03\x22\0\x01";
    $transport('Frame', $limits, 'alias-first');
    $client->Publish('send/original', 'register', 0, false, '{}');
    $pending = $client->PublishTracked('send/original', 'replay', 1, false, '{}');
    $publishedWire = hex2bin(end($client->outbound)['Buffer']);
    [, $message] = Session::readPublication(...Packet::takeFrame($publishedWire));
    check($message['Topic'] === '' && $message['Properties']['TopicAlias'] === 1, 'A pending QoS 1 publication must use the active outgoing alias.');

    $inbound = static fn (int $header, string $topic, string $identifier, string $payload): string => Packet::frame($header, Packet::field($topic, true) . $identifier . "\x03\x23\0\x01" . $payload);
    $transport('Frame', $inbound(0x30, 'receive/original', '', 'register'), 'alias-first');
    $qos2 = $transport('Frame', $inbound(0x34, '', "\0\x2a", 'pending'), 'alias-first');
    check($qos2 === ['Buffer' => '5002002a'], 'An alias-only QoS 2 publication must be cached before PUBREC.');
    $transport('Frame', $inbound(0x30, 'receive/changed', '', 'rebind'), 'alias-first');
    $transport('Close', token: 'alias-first');
    $transport('Open', token: 'alias-resumed');
    $resumed = hex2bin($transport('Frame', "\x20\x03\x01\0\0", 'alias-resumed')['Buffer']);
    check(
        $resumed === Packet::frame(0x3a, Packet::field('send/original', true) . "\0\x01\0replay"),
        'The retry must use the original full topic and packet identifier without the previous alias.'
    );
    $transport('Frame', "\x40\x02\0\x01", 'alias-resumed');
    check($client->GetPublishStatus($pending)['Status'] === 'confirmed', 'The replay must preserve the tracked publication.');
    $transport('Frame', "\x62\x02\0\x2a", 'alias-resumed');
    $oldPublication = json_decode(GetValue($lastMessage), true);
    check($oldPublication['Topic'] === 'receive/original' && $oldPublication['Payload'] === 'pending', 'An alias-only QoS 2 publication must keep its original topic after rebinding and resumption.');
    check(
        $transport('Frame', $inbound(0x30, '', '', 'unknown'), 'alias-resumed') === ['Close' => true, 'DisconnectPacket' => 'e00182'],
        'A new connection must reject an alias-only packet with no assignment.'
    );

    IPS_SetProperty($instance, 'SessionExpiryInterval', 0);
    $client->ApplyChanges();
    $transport('Open', token: 'alias-ephemeral');
    $transport('Frame', $limits, 'alias-ephemeral');
    $transport('Frame', $inbound(0x30, 'receive/ephemeral', '', 'register'), 'alias-ephemeral');
    $transport('Frame', $inbound(0x34, '', "\0\x2a", 'pending'), 'alias-ephemeral');
    $transport('Frame', $inbound(0x30, 'receive/changed', '', 'rebind'), 'alias-ephemeral');
    $transport('Frame', "\x62\x02\0\x2a", 'alias-ephemeral');
    $message = json_decode(GetValue($lastMessage), true);
    check($message['Topic'] === 'receive/ephemeral' && $message['Payload'] === 'pending', 'Alias-only QoS 2 must preserve the resolved topic even without session persistence.');

    $password = 'scram-suite-fixture';
    IPS_SetProperty($instance, 'Username', 'scram-user');
    IPS_SetProperty($instance, 'Password', $password);
    IPS_SetProperty($instance, 'AuthenticationMethod', ScramSha256::METHOD);
    $client->ApplyChanges();
    $authPacket = static fn (int $reason, string $data): string => Packet::frame(0xf0, chr($reason) . Packet::properties(Packet::authenticationProperties(ScramSha256::METHOD, $data), Packet::AUTHENTICATION_PROPERTIES));
    $peer = static function (string $hello) use ($password, $authPacket): array
    {
        check(str_starts_with($hello, 'n,,n=scram-user,r='), 'The transmitted SCRAM identity must match the configured user.');
        $first = substr($hello, 3);
        $nonce = explode(',r=', $first, 2)[1];
        $challenge = 'r=' . $nonce . '-server,s=c2FsdC1maXh0dXJl,i=4096';
        [$proof, $signature] = ScramSha256::answer(['first' => $first, 'nonce' => $nonce], $challenge, $password);
        return [$authPacket(0x18, $challenge), $authPacket(0x18, $proof), 'v=' . $signature];
    };
    $token = 'scram';
    $wire = hex2bin($transport('Open', token: $token)['Buffer']);
    [, $connect] = Packet::takeFrame($wire);
    $connect->readField(true);
    check($connect->byte() === 5 && ($connect->byte() & 0x40) === 0, 'Enhanced authentication must omit the CONNECT password.');
    $connect->short();
    $properties = $connect->readProperties(['MaximumPacketSize', 'ReceiveMaximum', 'TopicAliasMaximum', ...Packet::AUTHENTICATION_PROPERTIES]);
    $initial = $properties['AuthenticationData'];
    check($properties['AuthenticationMethod'] === ScramSha256::METHOD && statusIs($instance, IS_INACTIVE), 'The client must await the SCRAM result before becoming active.');
    [$challenge, $proof, $signature] = $peer($initial);
    check($transport('Frame', $challenge, $token)['Buffer'] === bin2hex($proof), 'The initial SCRAM response must use AUTH Continue.');
    $connack = Packet::frame(0x20, "\0\0" . Packet::properties(Packet::authenticationProperties(ScramSha256::METHOD, $signature), Packet::AUTHENTICATION_PROPERTIES));
    $transport('Frame', $connack, $token);
    check(statusIs($instance, IS_ACTIVE), 'A verified SCRAM exchange must activate the client.');

    check($client->Reauthenticate(), 'The enhanced session must accept a request to re-authenticate.');
    $wire = hex2bin(end($client->outbound)['Buffer']);
    [$header, $auth] = Packet::takeFrame($wire);
    check($header === 0xf0 && $auth->byte() === 0x19, 'Re-authentication must start with AUTH reason 0x19.');
    $fresh = $auth->readProperties(Packet::AUTHENTICATION_PROPERTIES)['AuthenticationData'];
    check($fresh !== $initial, 'A new SCRAM exchange must use a fresh nonce.');
    try {
        $client->Reauthenticate();
        check(false, 'An authentication exchange must not be replaced while it is active.');
    } catch (RuntimeException $error) {
        check(str_contains($error->getMessage(), 'already in progress'), 'An overlapping exchange must be reported.');
    }
    $transport('Frame', Packet::frame(0x30, Packet::field('auth/traffic', true) . "\0online"), $token);
    check(json_decode(GetValue($lastMessage), true)['Payload'] === 'online', 'MQTT traffic must continue during re-authentication.');
    [$challenge, $proof, $signature] = $peer($fresh);
    check($transport('Frame', $challenge, $token)['Buffer'] === bin2hex($proof), 'The re-authentication challenge must receive a client proof.');
    $transport('Frame', $authPacket(0, $signature), $token);
    check(statusIs($instance, IS_ACTIVE) && str_contains(GetValue(IPS_GetObjectIDByIdent('Connection', $instance)), 'succeeded'), 'AUTH Success must keep the original connection active.');

    $client->RequestAction('Reauthenticate', 0);
    $wire = hex2bin(end($client->outbound)['Buffer']);
    [, $auth] = Packet::takeFrame($wire);
    $auth->byte();
    [$challenge] = $peer($auth->readProperties(Packet::AUTHENTICATION_PROPERTIES)['AuthenticationData']);
    $transport('Frame', $challenge, $token);
    check($transport('Frame', $authPacket(0, 'v=' . str_repeat('A', 43) . '='), $token) === ['Close' => true, 'DisconnectPacket' => 'e00180']
        && statusIs($instance, IS_INACTIVE), 'A false server proof must close the re-authenticated connection.');
    $transport('Open', token: 'scram-premature');
    check(
        $transport('Frame', "\x20\x03\0\0\0", 'scram-premature') === ['Close' => true, 'DisconnectPacket' => 'e00182'],
        'An initial CONNACK without the required authentication result must not establish a session.'
    );
    $transport('Open', token: 'scram-timeout');
    $state = json_decode($getBuffer->invoke($client, 'Session'), true, flags: JSON_THROW_ON_ERROR);
    $state['authentication']['started'] = time() - 11;
    $setBuffer->invoke($client, 'Session', json_encode($state, JSON_THROW_ON_ERROR));
    check(
        $transport('Tick', token: 'scram-timeout') === ['Close' => true, 'DisconnectPacket' => 'e00180'],
        'An authentication exchange that exceeds the connection timeout must be stopped.'
    );
}

function checkMqtt5PersistentSession(string $modulePath, string $libraryId): void
{
    $module = json_decode(file_get_contents($modulePath . '/module.json'), true, flags: JSON_THROW_ON_ERROR);
    IPS\ModuleLoader::loadSingleModule($modulePath, $libraryId);
    $definition = IPS\ModuleLoader::getModule($module['id']);
    $definition['Class'] = Mqtt5DebugTestClient::class;
    $instance = IPS\ObjectManager::registerObject(1);
    IPS\InstanceManager::createInstance($instance, $definition);
    $client = IPS\InstanceManager::getInstanceInterface($instance);
    IPS_SetProperty($instance, 'SessionExpiryInterval', 60);
    IPS_SetProperty($instance, 'Subscriptions', '[{"Topic":"fixture/#","QoS":2}]');
    IPS_SetProperty($instance, 'Enabled', true);
    $client->ApplyChanges();
    $transport = static function (string $event, string $token, string $wire = '', int $socket = 10001) use ($client): string
    {
        $reply = $client->ReceiveData(json_encode([
            'DataID' => DataFlow::RX, 'Event' => $event, 'Token' => $token, 'Socket' => $socket, 'Buffer' => bin2hex($wire)
        ], JSON_THROW_ON_ERROR));
        return hex2bin(json_decode($reply, true)['Buffer'] ?? '');
    };

    $connect = $transport('Open', 'first');
    check(str_contains($connect, "\x00\x04MQTT\x05\x02") && str_contains($connect, "\x11" . pack('N', 60)), 'Clean Start must request the configured session expiry.');
    check(str_starts_with($transport('Frame', 'first', "\x20\x03\x00\x00\x00"), "\x82"), 'A new session must subscribe.');
    $transport('Frame', 'first', "\x90\x04\x00\x01\x00\x02");
    $first = $client->PublishTracked('fixture/send', 'qos-1', 1, false, '{}');
    $second = $client->PublishTracked('fixture/send', 'qos-2', 2, false, '{}');
    $third = $client->PublishTracked('fixture/send', 'qos-2-pending', 2, false, '{}');
    $fourth = $client->PublishTracked('fixture/send', 'second-qos-1', 1, false, '{}');
    $sent = $client->outbound;
    check($transport('Frame', 'first', "\x50\x02\x00\x03") === "\x62\x02\x00\x03", 'QoS 2 must advance before the interrupted PUBREL.');
    $payload = str_repeat("\x00\xff", 310 * 1024);
    $inbound = Packet::frame(0x34, Packet::field('fixture/receive', true) . "\x00\x0f\x00" . $payload);
    check($transport('Frame', 'first', $inbound) === "\x50\x02\x00\x0f" && $client->notifications === [], 'Received QoS 2 must remain deferred.');
    $transport('Close', 'first');
    check($client->GetPublishStatus($first)['Status'] === 'pending' && $client->GetPublishStatus($second)['Status'] === 'pending', 'TCP loss must retain the tracked publications.');
    $transport('Error', '');
    check(str_contains($transport('Open', 'second'), "\x00\x04MQTT\x05\x00"), 'Reconnect must request the previous session.');

    $resend = $transport('Frame', 'second', "\x20\x06\x01\x00\x03\x21\x00\x01");
    $original = hex2bin($sent[0]['Buffer']);
    $original[0] = "\x3a";
    check($resend === "\x62\x02\x00\x03" . $original, 'A resumed session must replay the pending PUBREL before the original QoS 1 PUBLISH, honoring a reduced Receive Maximum.');
    check($transport('Frame', 'second', "\x40\x02\x00\x02") === '', 'The reduced receive window must hold the next PUBLISH until credit becomes available.');
    $original = hex2bin($sent[2]['Buffer']);
    $original[0] = "\x3c";
    check($transport('Frame', 'second', "\x70\x02\x00\x03") === $original, 'QoS 2 awaiting PUBREC must replay its PUBLISH with DUP and the original packet ID.');
    check($client->GetPublishStatus($first)['Status'] === 'confirmed' && $client->GetPublishStatus($second)['Status'] === 'confirmed', 'Replay acknowledgements must complete the original references.');
    check($transport('Frame', 'second', "\x50\x02\x00\x04") === "\x62\x02\x00\x04", 'PUBREC must advance the replayed QoS 2 message.');
    $original = hex2bin($sent[3]['Buffer']);
    $original[0] = "\x3a";
    check($transport('Frame', 'second', "\x70\x02\x00\x04") === $original && $client->GetPublishStatus($third)['Status'] === 'confirmed', 'A completed replay must release the next publication.');
    check($transport('Frame', 'second', "\x62\x02\x00\x0f") === "\x70\x02\x00\x0f", 'A PUBREL on the new transport must release the original incoming PUBLISH.');
    $transport('Frame', 'second', "\x62\x02\x00\x0f");
    check(count($client->notifications) === 2 && hex2bin($client->notifications[0]['PayloadHex']) === $payload, 'Resumed incoming QoS 2 must deliver even a large binary payload exactly once.');

    $transport('Close', 'second');
    $transport('Open', 'third');
    check(str_starts_with($transport('Frame', 'third', "\x20\x03\x00\x00\x00"), "\x82"), 'A missing broker-side session must cause a fresh subscription.');
    check($client->GetPublishStatus($fourth)['Status'] === 'aborted', 'A lost broker-side session must abort its outstanding publication.');
    $transport('Frame', 'third', "\x90\x04\x00\x01\x00\x02");
    $expired = $client->PublishTracked('fixture/send', 'expiry', 1, false, '{}');
    $transport('Close', 'third');
    $getBuffer = new ReflectionMethod(IPSModuleStrict::class, 'GetBuffer');
    $setBuffer = new ReflectionMethod(IPSModuleStrict::class, 'SetBuffer');
    $state = json_decode($getBuffer->invoke($client, 'Session'), true, flags: JSON_THROW_ON_ERROR);
    $state['closedAt'] = time() - 61;
    $setBuffer->invoke($client, 'Session', json_encode($state, JSON_THROW_ON_ERROR));
    check($client->GetPublishStatus($expired)['Status'] === 'aborted', 'An expired session must terminate pending tracked publications.');
    check(str_contains($transport('Open', 'fourth'), "\x00\x04MQTT\x05\x02"), 'After expiry the client must start clean.');
    $transport('Frame', 'fourth', "\x20\x03\x00\x00\x00");
    $transport('Close', 'fourth');
    check(str_contains($transport('Open', 'fifth', '', 10002), "\x00\x04MQTT\x05\x02"), 'Changing sockets must start a clean session.');
    $transport('Frame', 'fifth', "\x20\x08\x00\x00\x05\x11\x00\x00\x00\x02", 10002);
    $transport('Close', 'fifth', '', 10002);
    $transport('Open', 'sixth', '', 10002);
    $subscribe = $transport('Frame', 'sixth', "\x20\x08\x01\x00\x05\x11\x00\x00\x00\x02", 10002);
    check(str_starts_with($subscribe, "\x82") && str_ends_with($subscribe, "\x12"), 'An interrupted SUBSCRIBE must be repeated without requesting retained values for existing subscriptions.');
    $shortened = $client->PublishTracked('fixture/send', 'broker-expiry', 1, false, '{}');
    $transport('Close', 'sixth', '', 10002);
    $state = json_decode($getBuffer->invoke($client, 'Session'), true, flags: JSON_THROW_ON_ERROR);
    $state['closedAt'] = microtime(true) - 3;
    $setBuffer->invoke($client, 'Session', json_encode($state, JSON_THROW_ON_ERROR));
    check($client->GetPublishStatus($shortened)['Status'] === 'aborted', 'The broker-negotiated session expiry must override the configured interval.');
    $transport('Open', 'seventh', '', 10002);
    $transport('Frame', 'seventh', "\x20\x03\x00\x00\x00", 10002);
    $transport('Frame', 'seventh', "\x90\x04\x00\x01\x00\x02", 10002);
    $added = $client->Subscribe('runtime/#', 1);
    $transport('Frame', 'seventh', Packet::frame(0x90, pack('n', $added) . "\x00\x01"), 10002);
    check($client->GetSubscriptionConfirmation($added) === ['PacketId' => $added, 'Operation' => 'subscribe', 'Topic' => 'runtime/#', 'ReasonCode' => 1], 'A script must be able to read its SUBACK.');
    $removed = $client->Unsubscribe('fixture/#');
    $transport('Frame', 'seventh', Packet::frame(0xb0, pack('n', $removed) . "\x00\x00"), 10002);
    check($client->GetSubscriptionConfirmation($removed) === ['PacketId' => $removed, 'Operation' => 'unsubscribe', 'Topic' => 'fixture/#', 'ReasonCode' => 0], 'A script must be able to read its UNSUBACK.');
    $transport('Close', 'seventh', '', 10002);
    $transport('Open', 'eighth', '', 10002);
    $restored = $transport('Frame', 'eighth', "\x20\x03\x00\x00\x00", 10002);
    check(str_contains($restored, 'runtime/#') && !str_contains($restored, 'fixture/#'), 'A fresh broker session must restore runtime subscriptions and removals.');
    $client->ApplyChanges();
    $transport('Open', 'ninth', '', 10002);
    $restored = $transport('Frame', 'ninth', "\x20\x03\x00\x00\x00", 10002);
    check(!str_contains($restored, 'runtime/#') && str_contains($restored, 'fixture/#'), 'Applying the configuration must restore configured subscriptions as the sole source.');
    $transport('Frame', 'ninth', "\x90\x04\x00\x01\x00\x02", 10002);
    $releaseIds = [];
    for ($index = 0; $index < 2; $index++) {
        $id = $client->Publish('fixture/replay', 'pending release', 2, false, '{}');
        $releaseIds[] = pack('n', $id);
    }
    $receiptOrder = array_reverse($releaseIds);
    foreach ([...$receiptOrder, $receiptOrder[0]] as $id) {
        check($transport('Frame', 'ninth', Packet::frame(0x50, $id), 10002) === "\x62\x02" . $id, 'PUBREL must answer each PUBREC with the same packet ID.');
    }
    $transport('Close', 'ninth', '', 10002);
    $transport('Open', 'tenth', '', 10002);
    $smallLimit = "\x20\x08\x01\0\x05\x27\0\0\0\x04";
    check(
        $transport('Frame', 'tenth', $smallLimit, 10002) === "\x62\x02" . implode("\x62\x02", $receiptOrder),
        'Each replayed PUBREL must fit the packet limit and retain the original PUBREC order after a duplicate.'
    );
    $transport('Close', 'tenth', '', 10002);
    $transport('Open', 'eleventh', '', 10002);
    $transport('Frame', 'eleventh', "\x20\x03\x00\x00\x00", 10002);
    $transport('Frame', 'eleventh', "\x90\x04\x00\x01\x00\x02", 10002);
    $tooLarge = $client->PublishTracked('fixture/replay', 'pending', 1, false, '{}');
    $transport('Close', 'eleventh', '', 10002);
    $connect = $transport('Open', 'twelfth', '', 10002);
    check(strlen($connect) > 4, 'CONNECT must use the protocol defaults before receiving the new broker limit.');
    check(
        $transport('Frame', 'twelfth', $smallLimit, 10002) === '',
        'A resumed publication exceeding the new limit must stay off the wire.'
    );
    check($client->GetPublishStatus($tooLarge)['Status'] === 'aborted', 'A publication that cannot resume must report its abort.');

    IPS_SetProperty($instance, 'SessionExpiryInterval', 0);
    $client->ApplyChanges();
    $transport('Open', 'broker-keeps');
    $transport('Frame', 'broker-keeps', "\x20\x08\x00\x00\x05\x11\xff\xff\xff\xff");
    $transport('Frame', 'broker-keeps', "\x90\x04\x00\x01\x00\x02");
    $outgoing = $client->PublishTracked('fixture/send', 'broker-selected lifetime', 1, false, '{}');
    $sent = hex2bin($client->outbound[array_key_last($client->outbound)]['Buffer']);
    $sent[0] = "\x3a";
    check($transport('Frame', 'broker-keeps', $inbound) === "\x50\x02\x00\x0f", 'The broker-negotiated session must accept incoming QoS 2 using the session cache.');
    $transport('Close', 'broker-keeps');
    check($client->GetPublishStatus($outgoing)['Status'] === 'pending', 'A positive broker expiry must preserve outgoing QoS even when the configuration requested zero.');
    $state = json_decode($getBuffer->invoke($client, 'Session'), true, flags: JSON_THROW_ON_ERROR);
    check($state['expiry'] == 4294967295, 'The full unsigned session expiry must mean no expiry.');
    check(str_contains($transport('Open', 'broker-resumes'), "\x00\x04MQTT\x05\x00"), 'The client must request the session that the broker kept.');
    check($transport('Frame', 'broker-resumes', "\x20\x03\x01\x00\x00") === $sent, 'A resumed session must replay the original publication with DUP.');
    $notificationsBefore = count($client->notifications);
    check(
        $transport('Frame', 'broker-resumes', "\x62\x02\x00\x0f") === "\x70\x02\x00\x0f"
        && count($client->notifications) === $notificationsBefore + 2
        && hex2bin($client->notifications[$notificationsBefore]['PayloadHex']) === $payload,
        'When the resumed connection falls back to expiry zero, previously cached incoming QoS 2 must still be delivered.'
    );
    $transport('Close', 'broker-resumes');
    check($client->GetPublishStatus($outgoing)['Status'] === 'aborted', 'An omitted CONNACK expiry must use the current CONNECT request of zero.');
    check(str_contains($transport('Open', 'broker-cleared'), "\x00\x04MQTT\x05\x02"), 'The next connection must start clean after expiry zero.');
    $client->Destroy();
}

function checkBrokerLastWill(int $port, #[SensitiveParameter] string $password): void
{
    $watch = mqttConnect($port, 5, 'mqtt-test', $password);
    stream_set_timeout($watch, 6);
    $topic = 'will-fixture/' . bin2hex(random_bytes(5));
    sendPacket($watch, 0x82, "\0\x01\0" . mqttString($topic . '/#') . "\0");
    check(readPacket($watch)[0] === 0x90, 'The Will subscriber must be ready.');
    $worker = Transport::start('127.0.0.1:' . $port, null, IPS_GetKernelDir());
    try {
        foreach ([false, true] as $graceful) {
            $connection = $graceful ? null : stream_socket_client('tcp://127.0.0.1:' . $port);
            $willTopic = $topic . ($graceful ? '/graceful' : '/abrupt');
            $wire = Packet::connect('will-' . bin2hex(random_bytes(4)), 'mqtt-test', $password, 20, 10, false, [
                'topic'      => $willTopic, 'payload' => 'offline', 'qos' => 1, 'retain' => true, 'delay' => 2,
                'properties' => [
                    'PayloadFormatIndicator' => 1, 'MessageExpiryInterval' => 60, 'ContentType' => 'text/plain',
                    'ResponseTopic'          => $topic . '/response', 'CorrelationData' => 'AP8=', 'UserProperties' => [['tag', 'first'], ['tag', 'second']]
                ]
            ]);
            if ($graceful) {
                check(Transport::request($worker, '/send', $wire)[0] === 204, 'The worker must send CONNECT with the Will.');
                $deadline = microtime(true) + 4;
                do {
                    $response = Transport::request($worker, '/poll');
                    if ($response[0] === 200) {
                        break;
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                check($response[0] === 200 && str_starts_with($response[1], "\x20"), 'The Will connection was not established.');
                check(Transport::request($worker, '/stop', "\xe0\x00")[0] === 204, 'The worker must write a normal MQTT DISCONNECT before stopping.');
            } else {
                fwrite($connection, $wire);
                check(readPacket($connection)[0] === 0x20, 'The Will connection was not established.');
                fclose($connection);
            }
            $read = [$watch];
            $write = $error = null;
            check(stream_select($read, $write, $error, $graceful ? 3 : 0, $graceful ? 0 : 200000) === 0, 'Last Will must honor the delay and be suppressed on orderly disconnect.');
            if (!$graceful) {
                [$header, $body] = readPacket($watch);
                [, $will] = Session::readPublication($header, new Packet($body));
                $properties = $will['Properties'];
                check($will['Topic'] === $willTopic && $will['Payload'] === 'offline', 'The delayed Will must be sent after an abrupt disconnect.');
                check(
                    ($properties['PayloadFormatIndicator'] ?? null) === 1 && ($properties['ContentType'] ?? null) === 'text/plain'
                    && ($properties['MessageExpiryInterval'] ?? 0) > 0 && $properties['MessageExpiryInterval'] <= 60
                    && ($properties['ResponseTopic'] ?? null) === $topic . '/response' && ($properties['CorrelationData'] ?? null) === 'AP8='
                    && ($properties['UserProperties'] ?? null) === [['tag', 'first'], ['tag', 'second']],
                    'Mosquitto must forward the configured Will properties with the delayed message.'
                );
            }
        }
    } finally {
        fclose($watch);
        try {
            Transport::request($worker, '/stop');
        } catch (RuntimeException) {
            // The graceful stop already closed the control socket.
        }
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
    [$testPortSocket, $secondPort] = availablePort(brokerListener: true);
    fclose($testPortSocket);
    $second = IPS\ObjectManager::registerObject(1);
    IPS\InstanceManager::createInstance($second, $definition);
    $directory = rtrim(IPS_GetKernelDir(), '/\\') . '/MosquittoBroker/' . $second;
    try {
        IPS_SetProperty($second, 'Port', $secondPort);
        IPS_ApplyChanges($second);
        IPS_RequestAction($second, 'InstallAndStart', 0);
        IPS_RequestAction($second, 'RunInstall', 0);
        $operationMessage = IPS\InstanceManager::getInstanceInterface($second)->formUpdates['OperationMessage']['caption'] ?? '';
        check(statusIs($second, IS_ACTIVE), "The second broker did not become active on port $secondPort: $operationMessage");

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
        $online = awaitBridgeStatus($second, 'peer', 'Connected', '–');
        IPS_RequestAction($second, 'SaveBridgeCredentials', json_encode(['name' => 'peer', 'username' => 'mqtt-test', 'password' => 'wrong-bridge-test'], JSON_THROW_ON_ERROR));
        IPS_RequestAction($second, 'Start', 0);
        $rejected = awaitBridgeStatus($second, 'peer', 'Disconnected', 'The target broker rejected the bridge login.');
        check($online['since'] !== '–' && $rejected['since'] !== '–', 'The last actual state transition must be dated.');
        IPS_RequestAction($second, 'SaveBridgeCredentials', json_encode(['name' => 'peer', 'username' => 'mqtt-test', 'password' => $password], JSON_THROW_ON_ERROR));
        checkBrokerTls($first, $firstPort, $second, $secondPort, $directory, $password);
        checkImportedProfile($first, $firstPort, $second, $secondPort, $directory, $password);
    } finally {
        IPS_RequestAction($second, 'Stop', 0);
        IPS_DeleteInstance($second);
        resetTestDirectory($directory);
    }
}

function checkBrokerAccounts(int $instance, int $port, string $directory, #[SensitiveParameter] string $password): void
{
    $bob = bin2hex(random_bytes(12));
    $before = file_get_contents($directory . '/credentials');
    IPS_RequestAction($instance, 'SaveCredentials', json_encode(['username' => 'reader', 'password' => $bob], JSON_THROW_ON_ERROR));
    $credentials = file_get_contents($directory . '/credentials');
    check(str_contains($credentials, trim($before)) && str_contains($credentials, 'reader:$'), 'Adding an account must keep the original password hash.');
    IPS_SetProperty($instance, 'TopicRules', json_encode([
        ['User' => 'mqtt-test', 'Topic' => 'acl/allowed/#', 'Access' => 'readwrite'],
        ['User' => 'reader', 'Topic' => 'acl/allowed/#', 'Access' => 'read']
    ], JSON_THROW_ON_ERROR));
    IPS_SetProperty($instance, 'UseTopicAcl', true);
    IPS_ApplyChanges($instance);
    $sourceAcl = $directory . '/source-acl.txt';
    file_put_contents($sourceAcl, "# Source ACL\r\nuser mqtt-test\r\ntopic acl/allowed/#\r\ntopic deny acl/allowed/private\r\n"
        . "user reader\r\ntopic read acl/allowed/#\r\npattern write acl/personal/%u\r\n");
    IPS_RequestAction($instance, 'ImportTopicAcl', $sourceAcl);
    $imported = IPS_GetProperty($instance, 'TopicRules');
    check(count(json_decode($imported, true, flags: JSON_THROW_ON_ERROR)) === 4, 'The ACL import must populate editable topic and pattern rules.');
    file_put_contents($sourceAcl, "topic read example\nunknown rule\n");
    ob_start();
    try {
        IPS_RequestAction($instance, 'ImportTopicAcl', $sourceAcl);
        $problem = (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }
    check(str_contains($problem, 'line 2') && IPS_GetProperty($instance, 'TopicRules') === $imported, 'A rejected ACL import must identify the line and keep all saved rules.');
    unlink($sourceAcl);
    IPS_RequestAction($instance, 'Start', 0);
    $configuration = file_get_contents($directory . '/mosquitto.conf');
    check(preg_match('/^certfile (tls-[0-9a-f]{64}\.pem)$/m', $configuration, $cert) === 1
        && preg_match('/^acl_file (acl-[0-9a-f]{64}\.conf)$/m', $configuration, $acl) === 1, 'The applied configuration must use the ACL and TLS files.');
    $ca = $directory . '/' . $cert[1];
    $file = $directory . '/' . $acl[1];
    $savedAcl = file_get_contents($file);
    $reader = mqttConnect($port, 5, 'reader', $bob, caFile: $ca);
    $publisher = mqttConnect($port, 5, 'mqtt-test', $password, caFile: $ca);
    try {
        $topic = 'acl/allowed/example';
        sendPacket($reader, 0x82, "\0\x01\0" . mqttString($topic) . "\0");
        check(readPacket($reader)[0] === 0x90, 'The read-only account must subscribe.');
        sendPacket($publisher, 0x30, mqttString($topic) . "\0permitted");
        check(readPacket($reader)[1] === mqttString($topic) . "\0permitted", 'The account must be able to read a permitted topic.');
        sendPacket($reader, 0x32, mqttString($topic) . "\0\x02\0denied");
        $ack = readPacket($reader);
        check($ack[0] === 0x40 && ($ack[1][2] ?? '') === "\x87", 'The read-only account must be denied publishing.');
        sendPacket($reader, 0x32, mqttString('acl/personal/reader') . "\0\x03\0allowed");
        $ack = readPacket($reader);
        check($ack[0] === 0x40 && in_array($ack[1][2] ?? "\0", ["\0", "\x10"], true), 'The global %u pattern must permit the matching account to publish.');
        sendPacket($publisher, 0x32, mqttString('acl/allowed/private') . "\0\x04\0denied");
        $ack = readPacket($publisher);
        check($ack[0] === 0x40 && ($ack[1][2] ?? '') === "\x87", 'The imported deny rule must take precedence over a broader grant.');
    } finally {
        fclose($reader);
        fclose($publisher);
    }
    IPS_RequestAction($instance, 'Stop', 0);
    IPS_RequestAction($instance, 'DeleteCredentials', 'reader');
    $after = file_get_contents($directory . '/credentials');
    check(!str_contains($after, 'reader:') && str_contains($after, trim($before)), 'Deleting one account must preserve the other account.');
    file_put_contents($directory . '/credentials', $credentials);
    file_put_contents($file, $savedAcl);
    IPS_RequestAction($instance, 'StartOnBoot', 0);
    check(statusIs($instance, IS_ACTIVE) && mqttConnectionTest($instance, 'reader', $bob) === 'MQTT connection successful.', 'Restored account and ACL files must remain usable at autostart.');
}

function checkImportedProfile(int $first, int $firstPort, int $second, int $secondPort, string $directory, #[SensitiveParameter] string $password): void
{
    [$reservation, $extra] = availablePort(brokerListener: true);
    fclose($reservation);
    $tls = createTlsFixture($directory, 'imported');
    $firstDirectory = rtrim(IPS_GetKernelDir(), '/\\') . '/MosquittoBroker/' . $first;
    $firstConfig = file_get_contents($firstDirectory . '/mosquitto.conf');
    preg_match('/^certfile (tls-[0-9a-f]{64}\.pem)$/m', $firstConfig, $match);
    $configuration = "listener $secondPort 127.0.0.1\nlistener $extra 127.0.0.1\ncertfile {$tls['certificate']}\nkeyfile {$tls['key']}\n"
        . "connection imported\naddress 127.0.0.1:$firstPort\nremote_clientid original-fixture-id\nbridge_protocol_version mqttv50\n"
        . "bridge_cafile $firstDirectory/{$match[1]}\nremote_username mqtt-test\nremote_password $password\ntopic import-fixture/# out 1\n";
    [, $profile] = \Burki24\MosquittoBroker\AdoptionProfile::split($configuration);
    $profile = \Burki24\MosquittoBroker\AdoptionProfile::snapshot($profile, static fn (string $path): string => $path);
    $parent = IPS\InstanceManager::getInstanceInterface($second);
    $broker = new ReflectionMethod($parent, 'broker')->invoke($parent);
    $acl = \Burki24\MosquittoBroker\TopicAcl::snapshot("user import-user\ntopic import-fixture/#\n");
    new ReflectionMethod($broker, 'saveAdoptionProfile')->invoke($broker, ['profile' => $profile, 'acl' => $acl]);
    $account = bin2hex(random_bytes(12));
    IPS_RequestAction($second, 'SaveCredentials', json_encode(['username' => 'import-user', 'password' => $account], JSON_THROW_ON_ERROR));
    IPS_SetProperty($second, 'Bridges', '[]');
    IPS_ApplyChanges($second);
    IPS_RequestAction($second, 'Start', 0);
    check(statusIs($second, IS_ACTIVE), 'The adopted TLS profile with a second listener and outgoing bridge must start.');
    check(str_contains($broker->appliedConfiguration(), "\nacl_file acl-"), 'The adopted rules must apply on the first start.');
    fclose(mqttConnect($secondPort, 5, 'import-user', $account));
    fclose(mqttConnect($extra, 5, 'import-user', $account, caFile: $tls['certificate']));
    awaitBridgeStatus($second, 'imported', 'Connected', '–');
    IPS_RequestAction($second, 'Stop', 0);
    rename($tls['key'], $tls['key'] . '.retired');
    IPS_RequestAction($second, 'Start', 0);
    check(statusIs($second, IS_ACTIVE), 'The adopted listeners must start with the managed key when the source path is gone.');
    IPS_RequestAction($second, 'EditAdoptedTopicAcl', 0);
    check(
        IPS_GetProperty($second, 'UseTopicAcl') && json_decode(IPS_GetProperty($second, 'TopicRules'), true) === $acl['rules'],
        'The adopted ACL must be editable without the original source file.'
    );
}

function awaitBridgeStatus(int $instance, string $name, string $state, string $error): array
{
    $module = IPS\InstanceManager::getInstanceInterface($instance);
    $last = [];
    $deadline = microtime(true) + 10;
    do {
        IPS_RequestAction($instance, 'CheckBroker', 0);
        $form = json_decode($module->GetConfigurationForm(), true, flags: JSON_THROW_ON_ERROR);
        foreach ($form['actions'] as $action) {
            if (($action['name'] ?? '') !== 'BridgeStatusPanel') {
                continue;
            }
            foreach ($action['items'][0]['values'] as $row) {
                if ($row['name'] === $name) {
                    $last = $row;
                }
            }
        }
        if (($last['state'] ?? '') === $state && ($last['error'] ?? '') === $error) {
            return $last;
        }
        usleep(250000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Unexpected bridge status: ' . json_encode($last, JSON_THROW_ON_ERROR));
}

function createTlsFixture(string $directory, string $name): array
{
    $config = $directory . '/' . $name . '.cnf';
    file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[extensions]\nsubjectAltName=IP:127.0.0.1\n");
    $options = ['config' => $config, 'private_key_bits' => 2048, 'digest_alg' => 'sha256', 'x509_extensions' => 'extensions'];
    $key = openssl_pkey_new($options);
    check($key !== false, 'The fixture TLS private key could not be generated.');
    $request = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
    check($request !== false, 'The fixture TLS certificate request failed.');
    $certificate = openssl_csr_sign($request, null, $key, 1, $options, random_int(1, PHP_INT_MAX));
    check($certificate !== false, 'The fixture TLS certificate could not be signed.');
    $paths = ['certificate' => $directory . '/' . $name . '.crt', 'key' => $directory . '/' . $name . '.key'];
    check(openssl_pkey_export_to_file($key, $paths['key'], null, $options) && openssl_x509_export_to_file($certificate, $paths['certificate']), 'The fixture TLS files could not be written.');
    return $paths;
}

function checkBrokerTls(int $first, int $firstPort, int $second, int $secondPort, string $directory, #[SensitiveParameter] string $password): void
{
    $server = createTlsFixture($directory, 'server');
    $untrusted = createTlsFixture($directory, 'untrusted');
    $firstDirectory = rtrim(IPS_GetKernelDir(), '/\\') . '/MosquittoBroker/' . $first;
    $action = static function (int $instance, string $name, array $value): void
    {
        IPS_RequestAction($instance, $name, json_encode($value, JSON_THROW_ON_ERROR));
    };
    $action($first, 'ImportListenerTls', $server);
    IPS_SetProperty($first, 'UseTLS', true);
    IPS_ApplyChanges($first);
    IPS_RequestAction($first, 'Start', 0);
    check(statusIs($first, IS_ACTIVE), 'The TLS listener did not start.');
    check(mqttConnectionTest($first, 'mqtt-test', $password) === 'MQTT connection successful.', 'The console must test the active TLS listener.');
    check(mqttConnectionTest($first, 'mqtt-test', 'wrong-test-password') === 'The MQTT port is reachable, but the broker rejected the login.', 'TLS test must distinguish an authentication rejection.');
    $applied = file_get_contents($firstDirectory . '/mosquitto.conf');
    check(!str_contains($applied, $server['key']) && strlen($applied) > 0, 'The applied configuration must use the managed certificate and key, independent of the import source.');

    $firstSocket = mqttConnect($firstPort, 5, 'mqtt-test', $password, caFile: $server['certificate']);
    $secondSocket = null;
    try {
        $topic = 'tls-bridge/' . bin2hex(random_bytes(5));
        $route = ['Name' => 'peer', 'Host' => '127.0.0.1', 'Port' => $firstPort, 'Direction' => 'out', 'QoS' => 1, 'Topic' => $topic . '/#'];
        IPS_SetProperty($second, 'Bridges', json_encode([$route], JSON_THROW_ON_ERROR));
        IPS_ApplyChanges($second);
        $action($second, 'ImportBridgeTls', ['name' => 'peer', 'ca' => $untrusted['certificate']]);
        IPS_RequestAction($second, 'Start', 0);
        check(statusIs($second, IS_ACTIVE), 'A bridge handshake error must leave the local listener available.');
        awaitBridgeStatus($second, 'peer', 'Disconnected', 'TLS connection or certificate verification failed.');
        sendPacket($firstSocket, 0x82, "\0\x01\0" . mqttString($topic . '/#') . "\0");
        check(readPacket($firstSocket)[0] === 0x90, 'The TLS subscriber did not subscribe.');
        $secondSocket = mqttConnect($secondPort, 5);
        sendPacket($secondSocket, 0x30, mqttString($topic . '/untrusted') . "\0untrusted");
        $read = [$firstSocket];
        $write = $errors = null;
        check(stream_select($read, $write, $errors, 2) === 0, 'A bridge must reject a server whose certificate is not trusted.');
        fclose($secondSocket);
        $secondSocket = null;
        $action($second, 'ImportBridgeTls', ['name' => 'peer', 'ca' => $server['certificate'], ...$untrusted]);
        IPS_RequestAction($second, 'Start', 0);
        check(statusIs($second, IS_ACTIVE), 'A bridge with an imported CA and certificate pair failed to start.');
        $secondSocket = mqttConnect($secondPort, 5);
        $published = false;
        $deadline = microtime(true) + 10;
        do {
            sendPacket($secondSocket, 0x30, mqttString($topic . '/trusted') . "\0trusted");
            $read = [$firstSocket];
            $write = $errors = null;
            if (stream_select($read, $write, $errors, 0, 250000) === 1) {
                $published = readPacket($firstSocket)[1] === mqttString($topic . '/trusted') . "\0trusted";
            }
        } while (!$published && microtime(true) < $deadline);
        check($published, 'The TLS bridge did not deliver the authenticated publication.');
        awaitBridgeStatus($second, 'peer', 'Connected', 'TLS connection or certificate verification failed.');
        IPS_SetProperty($second, 'Bridges', json_encode([['Host' => 'localhost'] + $route], JSON_THROW_ON_ERROR));
        IPS_ApplyChanges($second);
        check(statusIs($second, 204), 'Changing a TLS bridge target must require a new import and must not downgrade the active route to TCP.');
    } finally {
        fclose($firstSocket);
        if (is_resource($secondSocket)) {
            fclose($secondSocket);
        }
    }

    ob_start();
    $action($first, 'ImportListenerTls', ['certificate' => $server['certificate'], 'key' => $untrusted['key']]);
    $message = ob_get_clean();
    check(str_contains($message, 'must match') && file_get_contents($firstDirectory . '/mosquitto.conf') === $applied, 'The mismatched key must be rejected before the active TLS settings are touched.');
    check(mqttConnectionTest($first, 'mqtt-test', $password) === 'MQTT connection successful.', 'The former TLS listener must remain available after an invalid import.');
}
