<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker\Mqtt5;

use RuntimeException;

final class Session
{
    public const PROBLEM_PROPERTIES = ['ReasonString', 'UserProperties'];

    public function __construct(public array $state)
    {
    }

    public function receive(int $header, Packet $packet): array
    {
        if ($this->state['phase'] === 'connecting' && $header !== 0x20) {
            throw new RuntimeException('The broker did not return an MQTT 5 CONNACK.');
        }
        return match (true) {
            $header === 0x20           => $this->connected($packet),
            ($header & 0xf0) === 0x30  => $this->incomingPublish($header, $packet),
            $header === 0x40           => $this->acknowledge($packet, 'PUBACK'),
            $header === 0x50           => $this->acknowledge($packet, 'PUBREC'),
            $header === 0x62           => $this->releaseMessage($packet),
            $header === 0x70           => $this->acknowledge($packet, 'PUBCOMP'),
            $header === 0x90           => $this->subscriptionResult($packet),
            $header === 0xb0           => $this->subscriptionResult($packet, true),
            $header === 0xd0           => $this->pong($packet),
            $header === 0xe0           => $this->disconnected($packet),
            default                    => throw new RuntimeException('The broker returned an unexpected MQTT 5 packet.')
        };
    }

    public function subscribe(array $subscriptions, bool $retainedOnlyForNew = false): string
    {
        $body = '';
        foreach ($subscriptions as $row) {
            $topic = $row['Topic'] ?? null;
            $qos = $row['QoS'] ?? null;
            $noLocal = $row['NoLocal'] ?? false;
            if (!is_string($topic) || !Packet::isTopic($topic, true) || !in_array($qos, [0, 1, 2], true)
                || !is_bool($noLocal) || ($noLocal && str_starts_with($topic, '$share/'))) {
                throw new RuntimeException('Enter a valid subscription topic filter and QoS.');
            }
            $body .= Packet::field($topic, true) . chr($qos | ($noLocal ? 4 : 0) | ($retainedOnlyForNew ? 0x10 : 0));
        }
        if ($body === '') {
            return '';
        }
        $id = $this->nextIdentifier();
        $packet = $this->outgoing(0x82, pack('n', $id) . "\0" . $body);
        $this->state['subscribe'][$id] = array_column($subscriptions, 'Topic');
        return $packet;
    }

    public function publish(string $topic, string $payload, int $qos, bool $retain, array $properties): array
    {
        if (!Packet::isTopic($topic, false) || $qos < 0 || $qos > 2) {
            throw new RuntimeException('Enter a valid publish topic and QoS.');
        }
        if (($properties['PayloadFormatIndicator'] ?? 0) === 1 && !mb_check_encoding($payload, 'UTF-8')) {
            throw new RuntimeException('The message payload must be valid UTF-8.');
        }
        $limits = $this->state['limits'];
        if ($qos > ($limits['MaximumQoS'] ?? 2) || ($retain && ($limits['RetainAvailable'] ?? 1) === 0)) {
            throw new RuntimeException('The broker does not support the selected QoS or retained messages.');
        }
        if ($qos > 0 && count($this->state['outgoing']) >= min(32, $limits['ReceiveMaximum'] ?? 65535)) {
            throw new RuntimeException('Too many MQTT messages are awaiting confirmation.');
        }
        $id = $qos === 0 ? 0 : $this->nextIdentifier();
        $body = Packet::field($topic, true) . ($id === 0 ? '' : pack('n', $id));
        $body .= Packet::properties($properties, Packet::PUBLISH_PROPERTIES) . $payload;
        $frame = $this->outgoing(0x30 | ($qos << 1) | (int) $retain, $body);
        if ($id !== 0) {
            $this->state['outgoing'][$id] = ['expected' => $qos === 1 ? 'PUBACK' : 'PUBREC', 'since' => time()];
        }
        return [$id, $frame];
    }

    public function unsubscribe(array $topics): string
    {
        if ($topics === []) {
            return '';
        }
        foreach ($topics as $topic) {
            if (!Packet::isTopic($topic, true)) {
                throw new RuntimeException('Enter a valid subscription topic filter and QoS.');
            }
        }
        $id = $this->nextIdentifier();
        $packet = $this->outgoing(0xa2, pack('n', $id) . "\0" . implode('', array_map(static fn (string $topic): string => Packet::field($topic, true), $topics)));
        $this->state['unsubscribe'][$id] = $topics;
        return $packet;
    }

    public function outgoing(int $header, string $body = ''): string
    {
        $packet = Packet::frame($header, $body);
        if (!$this->permitsPacketSize(strlen($packet))) {
            throw new RuntimeException('The packet exceeds the MQTT broker size limit.');
        }
        return $packet;
    }

    public function permitsPacketSize(int $bytes): bool
    {
        $limit = $this->state['limits']['MaximumPacketSize'] ?? Packet::LIMIT;
        // On 32-bit PHP an unsigned limit above PHP_INT_MAX unpacks as a negative integer.
        return $bytes <= Packet::LIMIT && ($limit < 0 || $bytes <= $limit);
    }

    public static function readPublication(int $header, Packet $packet): array
    {
        $qos = ($header >> 1) & 3;
        $topic = $packet->readField(true);
        $id = $qos === 0 ? 0 : self::packetIdentifier($packet);
        if (($header & 0xf0) !== 0x30 || $qos === 3 || ($qos === 0 && ($header & 8) !== 0) || !Packet::isTopic($topic, false)) {
            throw new RuntimeException('The broker returned an invalid MQTT publication.');
        }
        $properties = $packet->readProperties([...Packet::PUBLISH_PROPERTIES, 'SubscriptionIdentifiers']);
        if (isset($properties['CorrelationData'])) {
            $properties['CorrelationData'] = base64_encode($properties['CorrelationData']);
        }
        return [$id, [
            'Topic'      => $topic,
            'Payload'    => $packet->rest(),
            'QoS'        => $qos,
            'Retain'     => ($header & 1) !== 0,
            'Duplicate'  => ($header & 8) !== 0,
            'Properties' => $properties
        ]];
    }

    private function connected(Packet $packet): array
    {
        $flags = $packet->byte();
        $reason = $packet->byte();
        $properties = $packet->readProperties(Packet::CONNACK_PROPERTIES);
        if ($this->state['phase'] !== 'connecting' || $flags > 1 || ($flags === 1 && ($reason !== 0 || ($this->state['expiry'] ?? 0) === 0)) || !$packet->empty()
            || ($properties['ReceiveMaximum'] ?? 1) === 0 || ($properties['MaximumPacketSize'] ?? 1) === 0) {
            throw new RuntimeException('The broker returned an invalid MQTT 5 CONNACK.');
        }
        if ($reason === 0x86 || $reason === 0x87) {
            throw new RuntimeException('The MQTT broker rejected the login.', $reason);
        }
        if ($reason !== 0) {
            throw new RuntimeException('The MQTT broker refused the MQTT 5 connection.', $reason);
        }
        $this->state['phase'] = 'online';
        $this->state['keepAlive'] = $properties['ServerKeepAlive'] ?? $this->state['keepAlive'];
        $this->state['limits'] = $properties;
        return $flags === 1 ? ['connected' => true, 'resumed' => true] : ['connected' => true];
    }

    private function incomingPublish(int $header, Packet $packet): array
    {
        [$id, $message] = self::readPublication($header, $packet);
        $qos = $message['QoS'];
        if ($qos === 2) {
            if (!isset($this->state['incoming'][$id]) && count($this->state['incoming']) >= Packet::RECEIVE_MAXIMUM) {
                throw new RuntimeException('Too many MQTT messages are awaiting confirmation.');
            }
            $duplicate = isset($this->state['incoming'][$id]);
            $reply = $this->outgoing(0x50, pack('n', $id));
            $this->state['incoming'][$id] = true;
            return ['hold' => $id, 'duplicate' => $duplicate, 'reply' => $reply];
        }
        return ['message' => $message, 'reply' => $qos === 1 ? $this->outgoing(0x40, pack('n', $id)) : ''];
    }

    private function releaseMessage(Packet $packet): array
    {
        [$id, $reason] = $this->readAcknowledgement($packet);
        $pending = isset($this->state['incoming'][$id]);
        $reply = $this->outgoing(0x70, pack('n', $id) . ($pending ? '' : "\x92"));
        unset($this->state['incoming'][$id]);
        return [
            'release' => $id,
            'deliver' => $pending && $reason < 0x80,
            'reply'   => $reply
        ];
    }

    private function acknowledge(Packet $packet, string $type): array
    {
        [$id, $reason] = $this->readAcknowledgement($packet);
        $publication = $this->state['outgoing'][$id] ?? [];
        $expected = $publication['expected'] ?? '';
        if ($type === 'PUBREC' && $reason < 0x80 && in_array($expected, ['PUBREC', 'PUBCOMP'], true)) {
            if ($expected === 'PUBCOMP' && $publication['since'] === 0) {
                return [];
            }
            $reply = $this->outgoing(0x62, pack('n', $id));
            if ($expected === 'PUBREC') {
                // Die Wiedergabe folgt der Reihenfolge der ersten erfolgreichen PUBREC.
                unset($this->state['outgoing'][$id]);
            }
            $publication['expected'] = 'PUBCOMP';
            $publication['since'] = time();
            $publication['receivedReason'] ??= $reason;
            $this->state['outgoing'][$id] = $publication;
            return ['reply' => $reply];
        }
        if ($expected !== $type) {
            throw new RuntimeException('The broker sent an unexpected MQTT publication confirmation.');
        }
        unset($this->state['outgoing'][$id]);
        $result = ['publication' => ['PacketId' => $id, 'ReasonCode' => $reason === 0 ? ($publication['receivedReason'] ?? 0) : $reason]];
        if (isset($publication['confirmation'])) {
            $result['confirmation'] = $publication['confirmation'];
        }
        return $result;
    }

    private function subscriptionResult(Packet $packet, bool $remove = false): array
    {
        $id = $this->packetIdentifier($packet);
        $packet->readProperties(self::PROBLEM_PROPERTIES);
        $reasons = array_values(unpack('C*', $packet->rest()));
        $operation = $remove ? 'unsubscribe' : 'subscribe';
        $topics = $this->state[$operation][$id] ?? null;
        if ($topics === null || $reasons === [] || count($topics) !== count($reasons)) {
            throw new RuntimeException('The broker returned an invalid MQTT subscription confirmation.');
        }
        unset($this->state[$operation][$id]);
        return ['subscriptionId' => $id, 'operation' => $operation, 'subscriptions' => array_map(static fn (string $topic, int $reason): array => [
            'Topic' => $topic, 'ReasonCode' => $reason
        ], $topics, $reasons)];
    }

    private function pong(Packet $packet): array
    {
        if (!$packet->empty() || $this->state['ping'] === 0) {
            throw new RuntimeException('The broker returned an unexpected MQTT keepalive reply.');
        }
        $this->state['ping'] = 0;
        return [];
    }

    private function disconnected(Packet $packet): never
    {
        $reason = $packet->empty() ? 0 : $packet->byte();
        if (!$packet->empty()) {
            $packet->readProperties(['SessionExpiryInterval', 'ServerReference', ...self::PROBLEM_PROPERTIES]);
        }
        if (!$packet->empty()) {
            throw new RuntimeException('The broker returned an invalid MQTT disconnect packet.');
        }
        throw new RuntimeException('The broker closed the MQTT 5 session.', $reason);
    }

    private function readAcknowledgement(Packet $packet): array
    {
        $id = $this->packetIdentifier($packet);
        $reason = $packet->empty() ? 0 : $packet->byte();
        if (!$packet->empty()) {
            $packet->readProperties(self::PROBLEM_PROPERTIES);
        }
        if (!$packet->empty()) {
            throw new RuntimeException('The broker returned an invalid MQTT confirmation.');
        }
        return [$id, $reason];
    }

    private static function packetIdentifier(Packet $packet): int
    {
        $id = $packet->short();
        if ($id === 0) {
            throw new RuntimeException('The broker returned an invalid MQTT packet identifier.');
        }
        return $id;
    }

    private function nextIdentifier(): int
    {
        do {
            $id = $this->state['identifier'] % 65535 + 1;
            $this->state['identifier'] = $id;
        } while (isset($this->state['outgoing'][$id]) || isset($this->state['subscribe'][$id]) || isset($this->state['unsubscribe'][$id]));
        return $id;
    }
}
