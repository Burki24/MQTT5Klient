<?php

declare(strict_types=1);

namespace Burki24\MosquittoBroker\Mqtt5;

use RuntimeException;
use SensitiveParameter;

require_once __DIR__ . '/ScramSha256.php';

final class Session
{
    public const PROBLEM_PROPERTIES = ['ReasonString', 'UserProperties'];
    private const CONNECT_REASONS = [
        0x00, 0x80, 0x81, 0x82, 0x83, 0x84, 0x85, 0x86, 0x87, 0x88, 0x89, 0x8a, 0x8c, 0x90, 0x95, 0x97, 0x99, 0x9a, 0x9b, 0x9c, 0x9d, 0x9f
    ];
    private const DISCONNECT_REASONS = [
        0x00, 0x80, 0x81, 0x82, 0x83, 0x87, 0x89, 0x8b, 0x8d, 0x8e, 0x8f, 0x90, 0x93, 0x94, 0x95, 0x96, 0x97, 0x98, 0x99, 0x9a, 0x9b, 0x9c, 0x9d, 0x9e, 0x9f, 0xa0, 0xa1, 0xa2
    ];
    private const PUBLISH_REASONS = [0x00, 0x10, 0x80, 0x83, 0x87, 0x90, 0x91, 0x97, 0x99];
    private const RELEASE_REASONS = [0x00, 0x92];
    private const SUBSCRIBE_REASONS = [0x00, 0x01, 0x02, 0x80, 0x83, 0x87, 0x8f, 0x91, 0x97, 0x9e, 0xa1, 0xa2];
    private const UNSUBSCRIBE_REASONS = [0x00, 0x11, 0x80, 0x83, 0x87, 0x8f, 0x91];

    public readonly bool $upgradedKeepAlive;

    public function __construct(public array $state, public array $incomingAliases = [], public array $outgoingAliases = [])
    {
        // Ein beim Modulupdate ausstehender PINGREQ bleibt der Verbindung zugeordnet.
        $this->upgradedKeepAlive = isset($this->state['ping']);
        if ($this->upgradedKeepAlive) {
            $sentAt = $this->state['ping'];
            $this->state['pendingPings'] ??= $sentAt > 0 ? [hrtime(true) / 1e9 - max(0, time() - $sentAt)] : [];
            unset($this->state['ping']);
        }
    }

    public function receive(int $header, Packet $packet, #[SensitiveParameter] ?string $password = null): array
    {
        $type = $header >> 4;
        if ($type === 0 || ($type !== 3 && ($header & 0x0f) !== (in_array($type, [6, 8, 10], true) ? 2 : 0))) {
            throw new ProtocolError('The broker returned an invalid MQTT fixed header.', 0x81);
        }
        if ($this->state['phase'] === 'connecting' && $header !== 0x20
            && !($header === 0xf0 && ($this->state['enhancedAuthentication'] ?? false))) {
            throw new ProtocolError('The broker did not return an MQTT 5 CONNACK.');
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
            $header === 0xf0           => $this->authenticate($packet, $password),
            default                    => throw new ProtocolError('The broker returned an unexpected MQTT 5 packet.')
        };
    }

    public function reauthenticate(#[SensitiveParameter] array $exchange): string
    {
        if ($this->state['phase'] !== 'online' || !($this->state['enhancedAuthentication'] ?? false)) {
            throw new RuntimeException('Connect with SCRAM-SHA-256 before re-authenticating.');
        }
        if (isset($this->state['authentication'])) {
            throw new RuntimeException('MQTT 5 re-authentication is already in progress.');
        }
        $packet = $this->authPacket(0x19, ScramSha256::firstMessage($exchange));
        $this->state['authentication'] = $exchange;
        return $packet;
    }

    public function subscribe(array $subscriptions, bool $retainedOnlyForNew = false): string
    {
        $groups = [];
        foreach ($subscriptions as $row) {
            $topic = $row['Topic'] ?? null;
            $qos = $row['QoS'] ?? null;
            $noLocal = $row['NoLocal'] ?? false;
            if (!is_string($topic) || !Packet::isTopic($topic, true) || !in_array($qos, [0, 1, 2], true)
                || !is_bool($noLocal) || ($noLocal && str_starts_with($topic, '$share/'))) {
                throw new RuntimeException('Enter a valid subscription topic filter and QoS.');
            }
            $identifier = $row['SubscriptionIdentifier'] ?? 0;
            $retainAsPublished = $row['RetainAsPublished'] ?? false;
            $retainHandling = $row['RetainHandling'] ?? -1;
            if (!is_int($identifier) || $identifier < 0 || $identifier > Packet::VARIABLE_BYTE_MAX
                || !is_bool($retainAsPublished) || !in_array($retainHandling, [-1, 0, 1, 2], true)) {
                throw new RuntimeException('Check the MQTT subscription options.');
            }
            $restriction = $this->subscriptionRestriction($topic, $identifier);
            if ($restriction !== 0) {
                throw new RuntimeException(match ($restriction) {
                    0x9e    => 'The broker does not support shared subscriptions.',
                    0xa1    => 'The broker does not support subscription identifiers.',
                    default => 'The broker does not support wildcard subscriptions.'
                }, $restriction);
            }
            $handling = $retainHandling === -1 ? (int) $retainedOnlyForNew : $retainHandling;
            $options = $qos | ($noLocal ? 4 : 0) | ($retainAsPublished ? 8 : 0) | ($handling << 4);
            $groups[$identifier] ??= ['body' => '', 'rows' => []];
            $groups[$identifier]['body'] .= Packet::field($topic, true) . chr($options);
            $groups[$identifier]['rows'][] = $row;
        }
        if ($groups === []) {
            return '';
        }
        if (count($groups) + count($this->state['outgoing']) + count($this->state['subscribe']) + count($this->state['unsubscribe'] ?? []) > 65535) {
            throw new RuntimeException('Too many MQTT messages are awaiting confirmation.');
        }
        $pending = clone $this;
        $packets = '';
        foreach ($groups as $identifier => $group) {
            $id = $pending->nextIdentifier();
            $properties = $identifier === 0 ? "\0" : Packet::properties(['SubscriptionIdentifiers' => $identifier], ['SubscriptionIdentifiers']);
            $packets .= $this->outgoing(0x82, pack('n', $id) . $properties . $group['body']);
            if (strlen($packets) > Packet::LIMIT) {
                throw new RuntimeException('The MQTT send queue is full.');
            }
            $pending->state['subscribe'][$id] = $group['rows'];
        }
        $this->state = $pending->state;
        return $packets;
    }

    public function subscriptionRestriction(string $topic, int $identifier = 0): int
    {
        $limits = $this->state['limits'];
        if (str_starts_with($topic, '$share/') && ($limits['SharedSubscriptionAvailable'] ?? 1) === 0) {
            return 0x9e;
        }
        if (strpbrk($topic, '+#') !== false && ($limits['WildcardSubscriptionAvailable'] ?? 1) === 0) {
            return 0xa2;
        }
        return $identifier > 0 && ($limits['SubscriptionIdentifierAvailable'] ?? 1) === 0 ? 0xa1 : 0;
    }

    public function publish(string $topic, string $payload, int $qos, bool $retain, array $properties, int $transportLimit = Packet::LIMIT): array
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
        $header = 0x30 | ($qos << 1) | (int) $retain;
        $identifier = $id === 0 ? '' : pack('n', $id);
        $plain = Packet::frame($header, Packet::field($topic, true) . $identifier . Packet::properties($properties, Packet::PUBLISH_PROPERTIES) . $payload);
        $frame = $this->aliasPublication($header, $topic, $identifier, $payload, $properties, $transportLimit) ?? $plain;
        if (!$this->permitsPacketSize(strlen($frame))) {
            throw new RuntimeException('The packet exceeds the MQTT broker size limit.');
        }
        if ($id !== 0) {
            $this->state['outgoing'][$id] = ['expected' => $qos === 1 ? 'PUBACK' : 'PUBREC', 'since' => time()];
        }
        return [$id, $frame, $plain];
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
        if (($header & 0xf0) !== 0x30 || $qos === 3 || ($qos === 0 && ($header & 8) !== 0)) {
            throw new ProtocolError('The broker returned an invalid MQTT publication.', 0x81);
        }
        $topic = $packet->readField(true);
        $id = $qos === 0 ? 0 : self::packetIdentifier($packet);
        $properties = $packet->readProperties([...Packet::PUBLISH_PROPERTIES, 'SubscriptionIdentifiers', 'TopicAlias']);
        if (($topic !== '' || !isset($properties['TopicAlias'])) && !Packet::isTopic($topic, false)) {
            throw new ProtocolError('The broker returned an invalid MQTT publication.');
        }
        $payload = $packet->rest();
        if (($properties['PayloadFormatIndicator'] ?? 0) === 1 && !mb_check_encoding($payload, 'UTF-8')) {
            throw new ProtocolError('The message payload must be valid UTF-8.', 0x99);
        }
        if (isset($properties['CorrelationData'])) {
            $properties['CorrelationData'] = base64_encode($properties['CorrelationData']);
        }
        return [$id, [
            'Topic'      => $topic,
            'Payload'    => $payload,
            'QoS'        => $qos,
            'Retain'     => ($header & 1) !== 0,
            'Duplicate'  => ($header & 8) !== 0,
            'Properties' => $properties
        ]];
    }

    private function aliasPublication(int $header, string $topic, string $identifier, string $payload, array $properties, int $transportLimit): ?string
    {
        $limit = min(Packet::TOPIC_ALIAS_LIMIT, $this->state['limits']['TopicAliasMaximum'] ?? 0);
        if ($limit === 0 || strlen($topic) <= 3) {
            return null;
        }
        $alias = array_search($topic, $this->outgoingAliases, true);
        $known = $alias !== false;
        if (!$known) {
            if (count($this->outgoingAliases) >= $limit) {
                return null;
            }
            $alias = count($this->outgoingAliases) + 1;
        }
        $body = Packet::field($known ? '' : $topic, true) . $identifier
            . Packet::properties($properties + ['TopicAlias' => $alias], [...Packet::PUBLISH_PROPERTIES, 'TopicAlias']) . $payload;
        try {
            $packet = $this->outgoing($header, $body);
        } catch (RuntimeException) {
            return null;
        }
        if (strlen($packet) > $transportLimit) {
            return null;
        }
        $this->outgoingAliases[$alias] = $topic;
        return $packet;
    }

    private function connected(Packet $packet): array
    {
        $flags = $packet->byte();
        $reason = $packet->byte();
        $properties = $packet->readProperties(Packet::CONNACK_PROPERTIES);
        $enhanced = $this->state['enhancedAuthentication'] ?? false;
        $method = $properties['AuthenticationMethod'] ?? null;
        if ($this->state['phase'] !== 'connecting' || $flags > 1 || ($flags === 1 && ($reason !== 0 || ($this->state['expiry'] ?? 0) === 0))
            || !$packet->empty() || !in_array($reason, self::CONNECT_REASONS, true)
            || ($method !== null && (!$enhanced || $method !== ScramSha256::METHOD))
            || ($method === null && isset($properties['AuthenticationData'])) || isset($properties['ResponseInformation'])) {
            throw new ProtocolError('The broker returned an invalid MQTT 5 CONNACK.');
        }
        if ($reason === Packet::USE_ANOTHER_SERVER || $reason === Packet::SERVER_MOVED) {
            return ['redirect' => ['Reason' => $reason, 'Reference' => $properties['ServerReference'] ?? '']];
        }
        if ($reason === 0x86 || $reason === 0x87) {
            throw new RuntimeException('The MQTT broker rejected the login.', $reason);
        }
        if ($reason !== 0) {
            throw new RuntimeException('The MQTT broker refused the MQTT 5 connection.', $reason);
        }
        if ($enhanced) {
            $this->completeAuthentication($this->authenticationData($properties));
            unset($properties['AuthenticationMethod'], $properties['AuthenticationData']);
        }
        $this->state['phase'] = 'online';
        $this->state['keepAlive'] = $properties['ServerKeepAlive'] ?? $this->state['keepAlive'];
        $this->state['limits'] = $properties;
        return $flags === 1 ? ['connected' => true, 'resumed' => true] : ['connected' => true];
    }

    private function authenticate(Packet $packet, #[SensitiveParameter] ?string $password): array
    {
        if (!isset($this->state['authentication'])) {
            throw new ProtocolError('The broker returned an unexpected MQTT 5 AUTH packet.');
        }
        $reason = $packet->empty() ? 0 : $packet->byte();
        $properties = $packet->empty() ? [] : $packet->readProperties([...Packet::AUTHENTICATION_PROPERTIES, ...self::PROBLEM_PROPERTIES]);
        $data = $this->authenticationData($properties);
        if (!$packet->empty()) {
            throw new ProtocolError('The broker returned an invalid MQTT 5 AUTH packet.');
        }
        if ($reason === 0 && $this->state['phase'] === 'online') {
            $this->completeAuthentication($data);
            return ['reauthenticated' => true];
        }
        if ($reason !== 0x18 || $password === null || isset($this->state['authentication']['signature'])) {
            throw new ProtocolError('The broker returned an unexpected MQTT 5 AUTH packet.');
        }
        [$answer, $signature] = ScramSha256::answer($this->state['authentication'], $data, $password);
        $reply = $this->authPacket(0x18, $answer);
        $this->state['authentication']['signature'] = $signature;
        return ['reply' => $reply];
    }

    private function authenticationData(#[SensitiveParameter] array $properties): string
    {
        if (($properties['AuthenticationMethod'] ?? null) !== ScramSha256::METHOD || !isset($properties['AuthenticationData'])) {
            throw new ProtocolError('The broker returned an invalid MQTT 5 authentication method or data.');
        }
        return $properties['AuthenticationData'];
    }

    private function completeAuthentication(#[SensitiveParameter] string $proof): void
    {
        $signature = $this->state['authentication']['signature'] ?? null;
        if ($signature === null) {
            throw new ProtocolError('The broker returned an unexpected MQTT 5 authentication result.');
        }
        ScramSha256::verify($signature, $proof);
        unset($this->state['authentication']);
    }

    private function authPacket(int $reason, #[SensitiveParameter] string $data): string
    {
        $properties = Packet::authenticationProperties(ScramSha256::METHOD, $data);
        return $this->outgoing(0xf0, chr($reason) . Packet::properties($properties, Packet::AUTHENTICATION_PROPERTIES));
    }

    private function incomingPublish(int $header, Packet $packet): array
    {
        [$id, $message] = self::readPublication($header, $packet);
        $aliasOnly = $message['Topic'] === '';
        $alias = $message['Properties']['TopicAlias'] ?? null;
        if ($alias !== null) {
            if ($alias === 0 || $alias > ($this->state['receiveTopicAliasMaximum'] ?? 0)) {
                throw new ProtocolError('The broker sent an invalid MQTT topic alias.', 0x94);
            }
            if ($aliasOnly) {
                $message['Topic'] = $this->incomingAliases[$alias] ?? throw new ProtocolError('The broker used an MQTT topic alias before assigning it.');
            } else {
                $this->incomingAliases[$alias] = $message['Topic'];
            }
        }
        $qos = $message['QoS'];
        if ($qos === 2) {
            $duplicate = isset($this->state['incoming'][$id]);
            $reply = $this->outgoing(0x50, pack('n', $id));
            $this->state['incoming'][$id] ??= $aliasOnly ? 'resolved' : true;
            $event = ['hold' => $id, 'duplicate' => $duplicate, 'reply' => $reply];
            if (!$duplicate && $aliasOnly) {
                $event['resolvedTopic'] = $message['Topic'];
            }
            return $event;
        }
        return ['message' => $message, 'reply' => $qos === 1 ? $this->outgoing(0x40, pack('n', $id)) : ''];
    }

    private function releaseMessage(Packet $packet): array
    {
        [$id, $reason] = $this->readAcknowledgement($packet, self::RELEASE_REASONS);
        $pending = isset($this->state['incoming'][$id]);
        $resolved = ($this->state['incoming'][$id] ?? null) === 'resolved';
        $reply = $this->outgoing(0x70, pack('n', $id) . ($pending ? '' : "\x92"));
        unset($this->state['incoming'][$id]);
        $event = [
            'release' => $id,
            'deliver' => $pending && $reason < 0x80,
            'reply'   => $reply
        ];
        if ($resolved) {
            $event['resolvedTopicCached'] = true;
        }
        return $event;
    }

    private function acknowledge(Packet $packet, string $type): array
    {
        [$id, $reason] = $this->readAcknowledgement($packet, $type === 'PUBCOMP' ? self::RELEASE_REASONS : self::PUBLISH_REASONS);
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
            throw new ProtocolError('The broker sent an unexpected MQTT publication confirmation.');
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
        $requests = $this->state[$operation][$id] ?? [];
        if ($reasons === [] || count($requests) !== count($reasons)) {
            throw new ProtocolError('The broker returned an invalid MQTT subscription confirmation.');
        }
        $allowed = $remove ? self::UNSUBSCRIBE_REASONS : self::SUBSCRIBE_REASONS;
        $results = [];
        foreach ($reasons as $index => $reason) {
            $request = $requests[$index];
            if (!in_array($reason, $allowed, true) || (!$remove && $reason < 0x80 && $reason > ($request['QoS'] ?? 2))) {
                throw new ProtocolError('The broker returned an invalid MQTT subscription confirmation.');
            }
            $results[] = ['Topic' => $request['Topic'] ?? $request, 'ReasonCode' => $reason];
        }
        unset($this->state[$operation][$id]);
        return ['subscriptionId' => $id, 'operation' => $operation, 'subscriptions' => $results];
    }

    private function pong(Packet $packet): array
    {
        if (!$packet->empty() || ($this->state['pendingPings'] ?? []) === []) {
            throw new ProtocolError('The broker returned an unexpected MQTT keepalive reply.');
        }
        array_shift($this->state['pendingPings']);
        return [];
    }

    private function disconnected(Packet $packet): array
    {
        $reason = $packet->empty() ? 0 : $packet->byte();
        $properties = $packet->empty() ? [] : $packet->readProperties(['ServerReference', ...self::PROBLEM_PROPERTIES]);
        if (!$packet->empty() || !in_array($reason, self::DISCONNECT_REASONS, true)) {
            throw new ProtocolError('The broker returned an invalid MQTT disconnect packet.');
        }
        if ($reason === Packet::USE_ANOTHER_SERVER || $reason === Packet::SERVER_MOVED) {
            return ['redirect' => ['Reason' => $reason, 'Reference' => $properties['ServerReference'] ?? '']];
        }
        throw new RuntimeException('The broker closed the MQTT 5 session.', $reason);
    }

    private function readAcknowledgement(Packet $packet, array $allowed): array
    {
        $id = $this->packetIdentifier($packet);
        $reason = $packet->empty() ? 0 : $packet->byte();
        if (!$packet->empty()) {
            $packet->readProperties(self::PROBLEM_PROPERTIES);
        }
        if (!$packet->empty() || !in_array($reason, $allowed, true)) {
            throw new ProtocolError('The broker returned an invalid MQTT confirmation.');
        }
        return [$id, $reason];
    }

    private static function packetIdentifier(Packet $packet): int
    {
        $id = $packet->short();
        if ($id === 0) {
            throw new ProtocolError('The broker returned an invalid MQTT packet identifier.');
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
